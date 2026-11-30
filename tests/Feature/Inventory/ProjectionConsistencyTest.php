<?php

/*
|--------------------------------------------------------------------------
| Projection / Ledger / Browser three-way consistency — Session R3 (docs/16)
|--------------------------------------------------------------------------
|
| docs/15 §F risk 2: the stock browser aggregates on the `garments` base
| table while the `garment_current_stock` projection is the system's
| fast-read mirror of the movement ledger. Phase 7 will migrate the browser
| onto the projection; this test is the safety net that makes that
| migration (and any future projection-relevant change) verifiable:
|
| after a realistic battery of committed operations (goods receipt, sale,
| reservation, dispatch, receive, missing report), for EVERY
| product×size×branch bucket the three sources must agree exactly:
|   A. CrossBranchStockBrowser::aggregateRows()  (base-table aggregate)
|   B. garment_current_stock grouped counts      (the projection)
|   C. inventory_movements latest-state counts   (the ledger — ground truth)
|
| and StockProjectionService::reconcile() must report zero drift.
|
| Every status bucket (available / reserved / in_transit) is asserted
| individually — status mix-ups are the realistic failure mode, not just
| total-count drift. Dispatched (in_transit) garments group under their
| DESTINATION branch — all three sources key on the same
| current_branch_id, so the oracle is convention-independent.
|
| The battery drives InventoryMovementService::record() — the single
| sanctioned write path (ADR-020) that updates both ledger and projection
| in production. Guard rejections are covered by
| InventoryMovementValidationTest; here every transition is legal.
*/

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\DamagedStock\Services\DamageService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Http\Livewire\Stock\CrossBranchStockBrowser;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Inventory\Services\StockProjectionService;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Returns\Models\ReturnItem;
use App\Modules\Returns\Services\ReturnService;
use App\Modules\Sales\Services\SaleService;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

beforeEach(function () {
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    if (! auth()->check()) {
        auth()->login(User::factory()->create());
    }

    $this->movementService = app(InventoryMovementService::class);
    $this->projectionService = app(StockProjectionService::class);
    $this->main = Branch::where('code', 'M')->firstOrFail();
    $this->b1 = Branch::where('code', 'B1')->firstOrFail();
    $this->b2 = Branch::where('code', 'B2')->firstOrFail();
});

/**
 * The three-way oracle for one bucket signature
 * "productId|sizeId|branchId" → counts per tracked status.
 */
function consistencyOracles(): array
{
    $tracked = [Garment::STATUS_AVAILABLE, Garment::STATUS_RESERVED, Garment::STATUS_IN_TRANSIT];

    // A. Browser aggregate (base table — the source the UI renders today).
    $browser = app(CrossBranchStockBrowser::class)->aggregateRows()
        ->mapWithKeys(function ($row) {
            $key = implode('|', [$row->product_id, $row->product_size_id, $row->current_branch_id]);

            return [
                $key => [
                    Garment::STATUS_AVAILABLE => (int) $row->available_count,
                    Garment::STATUS_RESERVED => (int) $row->reserved_count,
                    Garment::STATUS_IN_TRANSIT => (int) $row->in_transit_count,
                ],
            ];
        })
        ->all();

    // B. The projection table, grouped exactly like the browser.
    $projection = GarmentCurrentStock::query()
        ->select(
            'garment_current_stock.current_branch_id',
            'garments.product_id',
            'garments.product_size_id',
            DB::raw("COUNT(*) FILTER (WHERE garment_current_stock.current_status = 'available') as available_count"),
            DB::raw("COUNT(*) FILTER (WHERE garment_current_stock.current_status = 'reserved') as reserved_count"),
            DB::raw("COUNT(*) FILTER (WHERE garment_current_stock.current_status = 'in_transit') as in_transit_count"),
        )
        ->join('garments', 'garments.id', '=', 'garment_current_stock.garment_id')
        ->whereIn('garment_current_stock.current_status', $tracked)
        ->groupBy('garment_current_stock.current_branch_id', 'garments.product_id', 'garments.product_size_id')
        ->get()
        ->mapWithKeys(function ($row) {
            $key = implode('|', [$row->product_id, $row->product_size_id, $row->current_branch_id]);

            return [
                $key => [
                    Garment::STATUS_AVAILABLE => (int) $row->available_count,
                    Garment::STATUS_RESERVED => (int) $row->reserved_count,
                    Garment::STATUS_IN_TRANSIT => (int) $row->in_transit_count,
                ],
            ];
        })
        ->all();

    // C. The ledger — ground truth. A garment's CURRENT state is the
    // to_status/to_branch_id of its latest movement row.
    $latestRows = DB::table('inventory_movements as m')
        ->join('garments as g', 'g.id', '=', 'm.garment_id')
        ->whereIn('m.id', function ($query) {
            $query->selectRaw('MAX(id)')->from('inventory_movements')->groupBy('garment_id');
        })
        ->select('m.to_status', 'm.to_branch_id', 'g.product_id', 'g.product_size_id')
        ->get();

    $ledger = [];
    foreach ($latestRows as $row) {
        if (! in_array($row->to_status, $tracked, true)) {
            continue; // sold / missing / disposed garments leave the tracked buckets
        }

        $key = implode('|', [$row->product_id, $row->product_size_id, $row->to_branch_id]);
        $ledger[$key][$row->to_status] = ($ledger[$key][$row->to_status] ?? 0) + 1;
    }

    return [$browser, $projection, $ledger];
}

/**
 * Assert all three sources agree on every bucket. The bucket set is the
 * UNION of keys across the three sources — a bucket present in one source
 * but missing from another is drift (asserted via the 0-vs-N comparison).
 */
function expectThreeWayAgreement(): void
{
    [$browser, $projection, $ledger] = consistencyOracles();

    $keys = collect($browser)->keys()
        ->merge(collect($projection)->keys())
        ->merge(collect($ledger)->keys())
        ->unique()
        ->values();

    foreach ($keys as $key) {
        foreach ([Garment::STATUS_AVAILABLE, Garment::STATUS_RESERVED, Garment::STATUS_IN_TRANSIT] as $status) {
            $browserCount = $browser[$key][$status] ?? 0;
            $projectionCount = $projection[$key][$status] ?? 0;
            $ledgerCount = $ledger[$key][$status] ?? 0;

            expect($browserCount)->toBe($ledgerCount, "browser vs ledger mismatch at bucket {$key} [{$status}]")
                ->and($projectionCount)->toBe($ledgerCount, "projection vs ledger mismatch at bucket {$key} [{$status}]");
        }
    }
}

test('empty system: three-way oracle agrees and the projection reports zero drift', function () {
    expectThreeWayAgreement();

    expect($this->projectionService->reconcile())->toBeArray()
        ->and($this->projectionService->reconcile())->toBeEmpty();
});

test('battery: receipt, sale, reservation, dispatch, receive, missing — three-way agreement holds', function () {
    $product = Product::factory()->create();
    $size = ProductSize::factory()->for($product)->create();
    $service = $this->movementService;

    // 3 garments received at Main, 2 at B1 (all available after receipt).
    $mainStock = collect(range(1, 3))->map(function () use ($product, $size, $service) {
        $garment = Garment::factory()->for($product)->for($size)->create(['current_branch_id' => $this->main->id]);
        $service->record($garment, InventoryMovement::TYPE_GOODS_RECEIPT, ['to_branch_id' => $this->main->id]);

        return $garment->fresh();
    });

    $b1Stock = collect(range(1, 2))->map(function () use ($product, $size, $service) {
        $garment = Garment::factory()->for($product)->for($size)->create(['current_branch_id' => $this->b1->id]);
        $service->record($garment, InventoryMovement::TYPE_GOODS_RECEIPT, ['to_branch_id' => $this->b1->id]);

        return $garment->fresh();
    });

    // One Main garment is SOLD (leaves the tracked buckets entirely).
    $service->record($mainStock[0], InventoryMovement::TYPE_SALE);

    // One Main garment is reserved, dispatched to B1, and received there.
    $service->record($mainStock[1], InventoryMovement::TYPE_RESERVATION, [
        'reference_type' => 'transfer_request',
        'reference_id' => 1,
    ]);
    $service->record($mainStock[1], InventoryMovement::TYPE_TRANSFER_DISPATCH, ['to_branch_id' => $this->b1->id]);
    $service->record($mainStock[1], InventoryMovement::TYPE_TRANSFER_RECEIVE, ['to_branch_id' => $this->b1->id]);

    // One B1 garment is reserved, dispatched toward B2, and reported
    // MISSING in transit (leaves the tracked buckets entirely).
    $service->record($b1Stock[0], InventoryMovement::TYPE_RESERVATION, [
        'reference_type' => 'transfer_request',
        'reference_id' => 2,
    ]);
    $service->record($b1Stock[0], InventoryMovement::TYPE_TRANSFER_DISPATCH, ['to_branch_id' => $this->b2->id]);
    $service->record($b1Stock[0], InventoryMovement::TYPE_MISSING_REPORT);

    // Expected tracked truth:
    //   Main: 1 available (3 received − 1 sold − 1 transferred away)
    //   B1:   2 available (1 remaining original + 1 received from Main)
    //   sold: 1, missing: 1, in_transit: 0
    expect(Garment::where('current_status', Garment::STATUS_AVAILABLE)->where('current_branch_id', $this->main->id)->count())->toBe(1)
        ->and(Garment::where('current_status', Garment::STATUS_AVAILABLE)->where('current_branch_id', $this->b1->id)->count())->toBe(2)
        ->and(Garment::where('current_status', Garment::STATUS_SOLD)->count())->toBe(1)
        ->and(Garment::where('current_status', Garment::STATUS_MISSING)->count())->toBe(1)
        ->and(Garment::where('current_status', Garment::STATUS_IN_TRANSIT)->count())->toBe(0);

    // The three-way oracle must agree on every bucket after the battery.
    expectThreeWayAgreement();

    // The projection mirror matches the ledger with zero drift.
    expect($this->projectionService->reconcile())->toBeEmpty();

    // The browser shows exactly the two non-empty tracked buckets.
    $rows = app(CrossBranchStockBrowser::class)->aggregateRows();
    $mainRow = $rows->firstWhere('current_branch_id', $this->main->id);
    $b1Row = $rows->firstWhere('current_branch_id', $this->b1->id);

    expect($rows)->toHaveCount(2)
        ->and((int) $mainRow->available_count)->toBe(1)
        ->and((int) $mainRow->reserved_count)->toBe(0)
        ->and((int) $mainRow->in_transit_count)->toBe(0)
        ->and((int) $b1Row->available_count)->toBe(2)
        ->and((int) $b1Row->reserved_count)->toBe(0)
        ->and((int) $b1Row->in_transit_count)->toBe(0);
});

test('status-mix bucket: one product/size/branch bucket holds available, reserved AND in_transit garments together', function () {
    $product = Product::factory()->create();
    $size = ProductSize::factory()->for($product)->create();
    $service = $this->movementService;

    // 4 garments in the SAME Main bucket: garments[0] stays reserved,
    // garments[1] is reserved then dispatched (in_transit at its
    // destination B1), garments[2..3] stay available.
    $garments = collect(range(1, 4))->map(function () use ($product, $size, $service) {
        $garment = Garment::factory()->for($product)->for($size)->create(['current_branch_id' => $this->main->id]);
        $service->record($garment, InventoryMovement::TYPE_GOODS_RECEIPT, ['to_branch_id' => $this->main->id]);

        return $garment->fresh();
    });

    $service->record($garments[0], InventoryMovement::TYPE_RESERVATION, [
        'reference_type' => 'transfer_request',
        'reference_id' => 10,
    ]);
    $service->record($garments[1], InventoryMovement::TYPE_RESERVATION, [
        'reference_type' => 'transfer_request',
        'reference_id' => 11,
    ]);
    $service->record($garments[1], InventoryMovement::TYPE_TRANSFER_DISPATCH, ['to_branch_id' => $this->b1->id]);

    $rows = app(CrossBranchStockBrowser::class)->aggregateRows();
    $mainRow = $rows->firstWhere('current_branch_id', $this->main->id);
    $b1Row = $rows->firstWhere('current_branch_id', $this->b1->id);

    expect((int) $mainRow->available_count)->toBe(2)
        ->and((int) $mainRow->reserved_count)->toBe(1)
        ->and((int) $mainRow->in_transit_count)->toBe(0)
        ->and((int) $b1Row->available_count)->toBe(0)
        ->and((int) $b1Row->reserved_count)->toBe(0)
        ->and((int) $b1Row->in_transit_count)->toBe(1);

    expectThreeWayAgreement();
    expect($this->projectionService->reconcile())->toBeEmpty();
});

test("multiple products never bleed into each other's buckets", function () {
    $service = $this->movementService;

    $buckets = collect([1, 2])->map(function () {
        $product = Product::factory()->create();
        $size = ProductSize::factory()->for($product)->create();

        // 2 available garments per bucket, all at Main.
        foreach (range(1, 2) as $i) {
            $garment = Garment::factory()->for($product)->for($size)->create(['current_branch_id' => $this->main->id]);
            $this->movementService->record($garment, InventoryMovement::TYPE_GOODS_RECEIPT, ['to_branch_id' => $this->main->id]);
        }

        return ['product' => $product, 'size' => $size];
    });

    // One sale in bucket 1 only.
    $victim = Garment::where('product_id', $buckets[0]['product']->id)
        ->where('current_status', Garment::STATUS_AVAILABLE)
        ->first();
    $service->record($victim, InventoryMovement::TYPE_SALE);

    $rows = app(CrossBranchStockBrowser::class)->aggregateRows()->where('current_branch_id', $this->main->id);

    expect((int) $rows->firstWhere('product_id', $buckets[0]['product']->id)->available_count)->toBe(1)
        ->and((int) $rows->firstWhere('product_id', $buckets[1]['product']->id)->available_count)->toBe(2);

    expectThreeWayAgreement();
    expect($this->projectionService->reconcile())->toBeEmpty();
});

test('rejected operations leave no three-way drift (guards never half-write)', function () {
    $product = Product::factory()->create();
    $size = ProductSize::factory()->for($product)->create();
    $service = $this->movementService;

    $garment = Garment::factory()->for($product)->for($size)->create(['current_branch_id' => $this->main->id]);
    $service->record($garment, InventoryMovement::TYPE_GOODS_RECEIPT, ['to_branch_id' => $this->main->id]);

    // Rejected: dispatch of an available garment (never reserved).
    expect(fn () => $service->record($garment, InventoryMovement::TYPE_TRANSFER_DISPATCH, ['to_branch_id' => $this->b1->id]))
        ->toThrow(ValidationException::class);

    // Rejected: unknown movement type (Session R2 guard).
    expect(fn () => $service->record($garment, 'unknown_type_xyz'))
        ->toThrow(InvalidArgumentException::class);

    // The garment is untouched and all three sources still agree.
    expect($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE);

    expectThreeWayAgreement();
    expect($this->projectionService->reconcile())->toBeEmpty();
});

/*
|--------------------------------------------------------------------------
| Session 4.6 — the ONLINE-DISPATCH case (docs/17 §4.6 deliverable 6)
|--------------------------------------------------------------------------
|
| The new sale path (courier dispatch marks the online-channel garments
| sold through InventoryMovementService::record('sale', reference_type:
| 'online_order') — the ONE sanctioned path, ADR-020) must leave the
| three-way agreement EXACTLY intact: sold garments leave the tracked
| buckets, the source branch's available bucket drops by exactly the
| dispatched count, and the projection reports zero drift.
|
| Driven through the REAL Phase 4 lifecycle (create → confirm → approve
| → dispatch → receive → courier dispatch) so the whole WF-8→WF-9 chain
| is inside the consistency battery, not just the final write.
*/

test('online-order dispatch battery: garments sold via the sanctioned sale path leave the three-way agreement exactly intact', function () {
    // The online lifecycle needs the permission matrix (the services
    // authorize through policies).
    $this->seed(RolePermissionSeeder::class);

    $service = $this->movementService;

    $product = Product::factory()->create();
    $size = ProductSize::factory()->for($product)->create();

    // 3 garments received at B1 — the source branch for the online order.
    collect(range(1, 3))->each(function () use ($product, $size, $service) {
        $garment = Garment::factory()->for($product)->for($size)->create(['current_branch_id' => $this->b1->id]);
        $service->record($garment, InventoryMovement::TYPE_GOODS_RECEIPT, ['to_branch_id' => $this->b1->id]);
    });

    // One B1 garment sold by a plain POS-style sale (baseline churn — the
    // battery already covers it; kept so the online case runs on a mixed
    // bucket).
    $posVictim = Garment::where('product_id', $product->id)
        ->where('current_branch_id', $this->b1->id)
        ->where('current_status', Garment::STATUS_AVAILABLE)
        ->orderBy('id')
        ->first();
    $service->record($posVictim, InventoryMovement::TYPE_SALE);

    expect(Garment::where('product_id', $product->id)->where('current_branch_id', $this->b1->id)->where('current_status', Garment::STATUS_AVAILABLE)->count())->toBe(2);

    // The ONLINE path, through the real services: create → confirm →
    // approve → dispatch → receive → courier dispatch (2 items).
    $onlineBranch = Branch::where('is_online_channel', true)->firstOrFail();
    $staff = User::factory()->forBranch($onlineBranch)->onlineChannel()->create();
    $staff->assignRole('online_team');
    $staff = $staff->fresh();

    $items = [
        ['product_id' => $product->id, 'final_price' => 1200],
        ['product_id' => $product->id, 'final_price' => 1200],
    ];

    $order = app(OnlineOrderService::class)->createOrder([
        'phone' => '01712000077',
        'payment_method' => 'cod',
        'items' => $items,
    ], $staff);

    $order = app(OnlineOrderService::class)->confirmOrder($order, $staff);
    expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING);

    $supervisor = User::factory()->forBranch($this->b1)->create();
    $supervisor->assignRole('branch_supervisor');
    $supervisor = $supervisor->fresh();

    foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
        $transfer = TransferRequest::findOrFail($item->transfer_request_id);
        app(TransferService::class)->approve($transfer, $supervisor);
        app(TransferService::class)->dispatch($transfer->fresh(), $supervisor);
    }

    $receiver = User::factory()->create();
    $receiver->assignRole('main_branch_admin');
    $receiver = $receiver->fresh();
    auth()->login($receiver);

    foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
        $transfer = TransferRequest::findOrFail($item->transfer_request_id);
        app(TransferService::class)->receive($transfer->fresh(), $receiver, [$item->garment_id]);
    }

    expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED);

    $dispatched = app(OnlineOrderService::class)->dispatchToCourier(
        $order->fresh(),
        $staff->fresh(),
        'Pathao',
        'PTH-R3',
    );

    // WF-9 outcome: both garments sold via the sanctioned sale path with
    // the online_order reference.
    expect($dispatched->status)->toBe(OnlineOrder::STATUS_COURIER_DISPATCHED)
        ->and(Garment::where('current_status', Garment::STATUS_SOLD)->count())->toBe(3) // 1 POS + 2 online
        ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_SALE)
            ->where('reference_type', 'online_order')
            ->where('reference_id', $order->id)
            ->count())->toBe(2);

    // B1's available bucket dropped by EXACTLY the 2 dispatched garments
    // (3 received − 1 POS sale − 2 online dispatch = 0).
    expect(Garment::where('product_id', $product->id)
        ->where('current_branch_id', $this->b1->id)
        ->where('current_status', Garment::STATUS_AVAILABLE)
        ->count())->toBe(0);

    // THE ORACLE: the three sources agree on every bucket after the
    // online-dispatch case, and the projection reports zero drift — the
    // new sale path cannot drift the projection.
    expectThreeWayAgreement();
    expect($this->projectionService->reconcile())->toBeEmpty();
});

test('damage report case (Session 5.2, docs/20 §5.2): damage_report through the sanctioned DamageService path leaves all three views in agreement — floor stock AND the clearance widening', function () {
    // The sanctioned damage path needs a damage.report holder at the
    // reporting branch (the gate's §5.2 consistency-test extension).
    $this->seed(RolePermissionSeeder::class);
    $product = Product::factory()->create();
    $size = ProductSize::factory()->for($product)->create();
    $service = $this->movementService;

    // Floor stock at B1: two received garments, one reported damaged.
    $floorStock = collect(range(1, 2))->map(function () use ($product, $size, $service) {
        $garment = Garment::factory()->for($product)->for($size)->create(['current_branch_id' => $this->b1->id]);
        $service->record($garment, InventoryMovement::TYPE_GOODS_RECEIPT, ['to_branch_id' => $this->b1->id]);

        return $garment->fresh();
    });

    // A clearance garment at B2 (the widening's second from-status). The
    // simulation goes through the SANCTIONED movement path — a ledger row
    // must exist for every state the oracle compares (a bare garment update
    // would leave the ledger saying "available" while reality says
    // "clearance" — manufactured drift). `stock_adjustment` is the Phase 7
    // ungoverned type (passes unrestricted, context to_status) — this stays
    // forward-compatible when 5.3 governs clearance_mark; only 5.3's
    // clearance_mark movement produces the state for real.
    $clearanceStock = collect(range(1, 2))->map(function () use ($product, $size, $service) {
        $garment = Garment::factory()->for($product)->for($size)->create(['current_branch_id' => $this->b2->id]);
        $service->record($garment, InventoryMovement::TYPE_GOODS_RECEIPT, ['to_branch_id' => $this->b2->id]);
        $service->record($garment, InventoryMovement::TYPE_STOCK_ADJUSTMENT, [
            'to_status' => Garment::STATUS_CLEARANCE,
            'notes' => 'test fixture: simulated clearance placement',
        ]);

        return $garment->fresh();
    });

    $reporter = salesperson($this->b1);
    auth()->login($reporter);

    // The damage reports — through the REAL DamageService (report row +
    // widened damage_report movement + projection sync, one transaction).
    app(DamageService::class)->reportDamage($floorStock[0], $reporter, 'Floor damage: torn seam');
    app(DamageService::class)->reportDamage($clearanceStock[0], $reporter, 'Clearance damage: fabric run');

    // The damaged garments left the tracked buckets at BOTH branches; the
    // remaining floor/clearance stock is intact.
    expect($floorStock[0]->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
        ->and($clearanceStock[0]->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
        ->and(Garment::where('product_id', $product->id)->where('current_branch_id', $this->b1->id)->where('current_status', Garment::STATUS_AVAILABLE)->count())->toBe(1)
        ->and(Garment::where('product_id', $product->id)->where('current_branch_id', $this->b2->id)->where('current_status', Garment::STATUS_CLEARANCE)->count())->toBe(1)
        ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_DAMAGE_REPORT)
            ->where('reference_type', 'damage_report')->count())->toBe(2, 'one ledger row per damage report, both through the sanctioned path');

    // THE ORACLE: the three sources agree on every bucket after the
    // damage-report case, and the projection reports zero drift — the
    // damage path cannot drift the projection (floor stock and the
    // clearance widening alike).
    expectThreeWayAgreement();
    expect($this->projectionService->reconcile())->toBeEmpty();
});

test('return case (Session 5.4, docs/20 §5.2): the WF-10 lifecycle through the real ReturnService leaves all three views in agreement — the restore re-enters the tracked buckets, the defective composition re-blocks, the reservation_reference clearing is asserted harmless', function () {
    // The WF-10 surfaces need the permission grants + payment methods.
    $this->seed(RolePermissionSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    // Three sold garments at B1 — via the REAL POS path (the sale is the
    // precondition of the return; the ledger must say `sold` before the
    // restore can be honest).
    [$product] = productWithPrice(1000, 500);
    $garments = collect([
        availableGarmentAtBranch($this->b1, $product),
        availableGarmentAtBranch($this->b1, $product),
        availableGarmentAtBranch($this->b1, $product),
    ]);

    $seller = salesperson($this->b1);
    auth()->login($seller);
    $invoice = app(SaleService::class)->complete($seller, $this->b1, [
        'sale_type' => 'retail',
        'items' => $garments->map(fn (Garment $g) => ['garment_id' => $g->id])->all(),
        'payments' => [['method' => 'cash', 'amount' => 3000]],
    ]);

    expect(Garment::where('current_status', Garment::STATUS_SOLD)->count())->toBe(3);

    // The full WF-10 chain through the REAL ReturnService: two items
    // restock, one item is defective-marked (the WF-10 → WF-12 junction —
    // the restore makes it available, the damage movement immediately
    // re-blocks it: two governed movements, never one custom transition).
    $returnService = app(ReturnService::class);
    $return = $returnService->initiatePhysicalReturn(
        $invoice,
        $garments->pluck('id')->all(),
        'Projection consistency return case',
        $seller,
        [$garments[2]->id => ReturnItem::DISPOSITION_DAMAGED],
    );
    $supervisor = supervisor($this->b1);
    $returnService->approveReturn($return, $supervisor);
    $returnService->completePhysicalReturn($return->fresh(), $seller, 'cash');

    // The post-state: two garments back in the tracked `available` bucket
    // at B1; the defective garment sits `damaged` (out of the buckets).
    expect($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
        ->and($garments[1]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
        ->and($garments[2]->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
        ->and(DamageReport::where('garment_id', $garments[2]->id)->count())->toBe(1, 'the auto-composed report')
        ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RETURN_FROM_CUSTOMER)
            ->where('reference_type', 'return')->where('reference_id', $return->id)->count())->toBe(3, 'one restore row per returned item');

    // The reservation_reference clearing semantics (§3.7 decision 1 note —
    // harmless by construction, ASSERTED): the restored garments' projection
    // rows carry NO reservation reference after the return restore.
    foreach ([$garments[0], $garments[1]] as $restocked) {
        $projection = GarmentCurrentStock::find($restocked->id);
        expect($projection->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($projection->reservation_reference_type)->toBeNull()
            ->and($projection->reservation_reference_id)->toBeNull();
    }

    // THE ORACLE: the three sources agree on every bucket after the
    // return case, and the projection reports zero drift — the restore
    // and the defective composition cannot drift the projection.
    expectThreeWayAgreement();
    expect($this->projectionService->reconcile())->toBeEmpty();
});
