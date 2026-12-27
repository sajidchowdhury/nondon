<?php

/*
|--------------------------------------------------------------------------
| Projection / Ledger / Browser multi-way consistency — Session R3 (docs/16)
| + the Session 7.7 extension (docs/25 §Session 7.7)
|--------------------------------------------------------------------------
|
| docs/15 §F risk 2: the stock browser aggregated on the `garments` base
| table while the `garment_current_stock` projection is the system's
| fast-read mirror of the movement ledger. Session 7.7 EXECUTED that
| migration — the browser aggregate and
| StockProjectionService::getAvailableStockForBranch() now read the
| projection — and this file is the safety net that keeps the migration
| (and any future projection-relevant change) verifiable:
|
| after a realistic battery of committed operations (goods receipt, sale,
| reservation, dispatch, receive, damage, return, count freeze/release,
| missing-from-submission, recovery, write-off, location/status
| adjustments), for EVERY product×size×branch bucket the three sources
| must agree exactly:
|   A. CrossBranchStockBrowser::aggregateRows()  (projection-driven aggregate)
|   B. garment_current_stock grouped counts      (the projection)
|   C. inventory_movements latest-state counts   (the ledger — ground truth)
|
| and StockProjectionService::reconcile() must report zero drift.
|
| Session 7.7: the tracked statuses GAINED `frozen` and `missing` — the
| stock-control states Phase 7 introduced. The browser now counts them
| (the Frozen/Missing columns), and the battery below drives the REAL
| Phase 7 operations through their sanctioned services: a full count
| (freeze → release), a missing_report written by a count submission, an
| out-of-count recovery (WF-20), an in-count write-off and the
| location/status corrections (WF-19).
|
| Every status bucket is asserted individually — status mix-ups are the
| realistic failure mode, not just total-count drift. Dispatched
| (in_transit) garments group under their DESTINATION branch — all three
| sources key on the same current_branch_id, so the oracle is
| convention-independent.
|
| The battery drives InventoryMovementService::record() and the Phase 7
| services — the single sanctioned write paths (ADR-020) that update both
| ledger and projection in production. Guard rejections are covered by
| InventoryMovementValidationTest and the StockCount suites; here every
| transition is legal.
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
use App\Modules\Organization\Models\StockLocation;
use App\Modules\Returns\Models\ReturnItem;
use App\Modules\Returns\Services\ReturnService;
use App\Modules\Sales\Services\SaleService;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Models\StockCountLine;
use App\Modules\StockCount\Services\GarmentRecoveryService;
use App\Modules\StockCount\Services\StockAdjustmentService;
use App\Modules\StockCount\Services\StockCountService;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
 *
 * Session 7.7: the tracked statuses gained `frozen` and `missing` — the
 * browser counts them (the Frozen/Missing columns), the projection groups
 * them, and the ledger buckets them; the count-freeze and the
 * missing/recovery flows must keep all three in step.
 */
function consistencyOracles(): array
{
    $tracked = [
        Garment::STATUS_AVAILABLE,
        Garment::STATUS_RESERVED,
        Garment::STATUS_IN_TRANSIT,
        Garment::STATUS_FROZEN,
        Garment::STATUS_MISSING,
    ];

    // A. Browser aggregate (projection-driven — the source the UI renders).
    $browser = app(CrossBranchStockBrowser::class)->aggregateRows()
        ->mapWithKeys(function ($row) {
            $key = implode('|', [$row->product_id, $row->product_size_id, $row->current_branch_id]);

            return [
                $key => [
                    Garment::STATUS_AVAILABLE => (int) $row->available_count,
                    Garment::STATUS_RESERVED => (int) $row->reserved_count,
                    Garment::STATUS_IN_TRANSIT => (int) $row->in_transit_count,
                    Garment::STATUS_FROZEN => (int) $row->frozen_count,
                    Garment::STATUS_MISSING => (int) $row->missing_count,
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
            DB::raw("COUNT(*) FILTER (WHERE garment_current_stock.current_status = 'frozen') as frozen_count"),
            DB::raw("COUNT(*) FILTER (WHERE garment_current_stock.current_status = 'missing') as missing_count"),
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
                    Garment::STATUS_FROZEN => (int) $row->frozen_count,
                    Garment::STATUS_MISSING => (int) $row->missing_count,
                ],
            ];
        })
        ->all();

    // C. The ledger — ground truth. A garment's CURRENT state is the
    //    to_status/to_branch_id of its latest movement row.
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
            continue; // sold / damaged / disposed / clearance / returned_to_supplier garments leave the tracked buckets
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
        foreach ([
            Garment::STATUS_AVAILABLE,
            Garment::STATUS_RESERVED,
            Garment::STATUS_IN_TRANSIT,
            Garment::STATUS_FROZEN,
            Garment::STATUS_MISSING,
        ] as $status) {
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
    // MISSING in transit — since Session 7.7 the missing garment STAYS
    // visible: it sits in the tracked missing bucket at the branch where
    // the dispatch left it (B2).
    $service->record($b1Stock[0], InventoryMovement::TYPE_RESERVATION, [
        'reference_type' => 'transfer_request',
        'reference_id' => 2,
    ]);
    $service->record($b1Stock[0], InventoryMovement::TYPE_TRANSFER_DISPATCH, ['to_branch_id' => $this->b2->id]);
    $service->record($b1Stock[0], InventoryMovement::TYPE_MISSING_REPORT);

    // Expected tracked truth:
    //   Main: 1 available (3 received − 1 sold − 1 transferred away)
    //   B1:   2 available (1 remaining original + 1 received from Main)
    //   B2:   1 MISSING (the in-transit loss — visible, findable, recoverable)
    //   sold: 1, in_transit: 0
    expect(Garment::where('current_status', Garment::STATUS_AVAILABLE)->where('current_branch_id', $this->main->id)->count())->toBe(1)
        ->and(Garment::where('current_status', Garment::STATUS_AVAILABLE)->where('current_branch_id', $this->b1->id)->count())->toBe(2)
        ->and(Garment::where('current_status', Garment::STATUS_SOLD)->count())->toBe(1)
        ->and(Garment::where('current_status', Garment::STATUS_MISSING)->count())->toBe(1)
        ->and(Garment::where('current_status', Garment::STATUS_MISSING)->value('current_branch_id'))->toBe($this->b2->id)
        ->and(Garment::where('current_status', Garment::STATUS_IN_TRANSIT)->count())->toBe(0);

    // The three-way oracle must agree on every bucket after the battery.
    expectThreeWayAgreement();

    // The projection mirror matches the ledger with zero drift.
    expect($this->projectionService->reconcile())->toBeEmpty();

    // The browser shows exactly the three non-empty tracked buckets — the
    // missing garment is VISIBLE now (Session 7.7), not erased.
    $rows = app(CrossBranchStockBrowser::class)->aggregateRows();
    $mainRow = $rows->firstWhere('current_branch_id', $this->main->id);
    $b1Row = $rows->firstWhere('current_branch_id', $this->b1->id);
    $b2Row = $rows->firstWhere('current_branch_id', $this->b2->id);

    expect($rows)->toHaveCount(3)
        ->and((int) $mainRow->available_count)->toBe(1)
        ->and((int) $mainRow->reserved_count)->toBe(0)
        ->and((int) $mainRow->in_transit_count)->toBe(0)
        ->and((int) $mainRow->missing_count)->toBe(0)
        ->and((int) $b1Row->available_count)->toBe(2)
        ->and((int) $b1Row->reserved_count)->toBe(0)
        ->and((int) $b1Row->in_transit_count)->toBe(0)
        ->and($b2Row)->not->toBeNull()
        ->and((int) $b2Row->missing_count)->toBe(1)
        ->and((int) $b2Row->available_count)->toBe(0);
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

/*
|--------------------------------------------------------------------------
| Session 7.7 — the stock-control operations enter the battery
|--------------------------------------------------------------------------
|
| docs/25 §Session 7.7 deliverable 1: the tracked statuses gain `frozen`
| and `missing`, and the operation battery gains the REAL Phase 7 flows —
| a full count (freeze → release), a missing_report written by a count
| submission, an out-of-count recovery (WF-20), an in-count write-off and
| the location/status corrections (WF-19). The three sources (browser ←
| projection ← ledger) must agree per product×size×branch×status bucket
| after every step: the stock-control states are now VISIBLE states, and
| the consistency oracle watches them like every other tracked state.
*/

test('stock-control battery: a full count freezes the sellable pair into the tracked frozen bucket and the approved finalize releases it — clearance comes back clearance', function () {
    // The count services authorize through policies.
    $this->seed(RolePermissionSeeder::class);

    $product = Product::factory()->create();
    $size = ProductSize::factory()->for($product)->create();
    $service = $this->movementService;
    $counts = app(StockCountService::class);

    // Floor stock at Main: 2 available + 1 clearance — the sellable pair a
    // full-branch freeze takes (the clearance placed through the sanctioned
    // simulated path, as the 5.2 case does).
    $garments = collect(range(1, 3))->map(function ($i) use ($product, $size, $service) {
        $garment = Garment::factory()->for($product)->for($size)->create(['current_branch_id' => $this->main->id]);
        $service->record($garment, InventoryMovement::TYPE_GOODS_RECEIPT, ['to_branch_id' => $this->main->id]);

        if ($i === 3) {
            $service->record($garment->fresh(), InventoryMovement::TYPE_STOCK_ADJUSTMENT, [
                'to_status' => Garment::STATUS_CLEARANCE,
                'notes' => 'test fixture: simulated clearance placement',
            ]);
        }

        return $garment->fresh();
    });

    // 1. THE COUNT — initiate with a full-branch freeze: available AND
    //    clearance garments go frozen (the tracked frozen bucket).
    $supervisor = supervisor($this->main);
    $count = $counts->initiate($supervisor, $this->main, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH);

    foreach ($garments as $garment) {
        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_FROZEN);
    }

    expectThreeWayAgreement();
    expect($this->projectionService->reconcile())->toBeEmpty();

    // The browser (projection-driven) shows the frozen bucket at Main.
    $mainRow = app(CrossBranchStockBrowser::class)->aggregateRows()->firstWhere('current_branch_id', $this->main->id);

    expect((int) $mainRow->frozen_count)->toBe(3)
        ->and((int) $mainRow->available_count)->toBe(0)
        ->and((int) $mainRow->missing_count)->toBe(0);

    // 2. The findings — every garment found; the count's own freeze is not
    //    a discrepancy (7.3's rule), so the completion reports zero drift.
    $counter = salesperson($this->main);
    foreach ($garments as $garment) {
        $counts->recordFinding($count->fresh(), $garment->barcode, $counter);
    }

    $count = $counts->complete($count->fresh(), $counter);

    expect($count->status)->toBe(StockCount::STATUS_COUNTED)
        ->and(StockCountLine::where('stock_count_id', $count->id)
            ->where('discrepancy_type', '<>', StockCountLine::DISCREPANCY_NONE)->count())->toBe(0);

    expectThreeWayAgreement();

    // 3. Submit (nothing discrepant — no reasons) and the admin approves:
    //    the release restores available AS available and clearance AS
    //    CLEARANCE (7.4's pinned rule); the frozen bucket empties.
    $submitted = $counts->submit($count->fresh(), $supervisor, []);
    $finalized = $counts->finalize($submitted->fresh(), adminUser(), StockCountService::DECISION_APPROVE);

    expect($finalized->status)->toBe(StockCount::STATUS_APPROVED)
        ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
        ->and($garments[1]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
        ->and($garments[2]->fresh()->current_status)->toBe(Garment::STATUS_CLEARANCE, 'clearance is released AS clearance');

    expectThreeWayAgreement();
    expect($this->projectionService->reconcile())->toBeEmpty();

    $mainRow = app(CrossBranchStockBrowser::class)->aggregateRows()->firstWhere('current_branch_id', $this->main->id);

    expect((int) $mainRow->available_count)->toBe(2)
        ->and((int) $mainRow->frozen_count)->toBe(0)
        ->and((int) $mainRow->missing_count)->toBe(0)
        ->and((int) $mainRow->reserved_count)->toBe(0)
        ->and((int) $mainRow->in_transit_count)->toBe(0);

    // getAvailableStockForBranch reads the SAME truth through the
    // projection (the migrated per-branch list read).
    $available = $this->projectionService->getAvailableStockForBranch($this->main);

    expect($available->pluck('id')->sort()->values()->all())->toBe(
        Garment::where('current_status', Garment::STATUS_AVAILABLE)
            ->where('current_branch_id', $this->main->id)->orderBy('id')->pluck('id')->all()
    );
});

test('stock-control battery: a count submission writes the missing reports, the write-off disposes one, the rejected line leaves the other to the out-of-count recovery', function () {
    $this->seed(RolePermissionSeeder::class);

    $product = Product::factory()->create();
    $size = ProductSize::factory()->for($product)->create();
    $service = $this->movementService;
    $counts = app(StockCountService::class);
    $adjustments = app(StockAdjustmentService::class);
    $recovery = app(GarmentRecoveryService::class);

    // 4 available garments at Main: 2 will be found, 2 will go missing.
    $garments = collect(range(1, 4))->map(function () use ($product, $size, $service) {
        $garment = Garment::factory()->for($product)->for($size)->create(['current_branch_id' => $this->main->id]);
        $service->record($garment, InventoryMovement::TYPE_GOODS_RECEIPT, ['to_branch_id' => $this->main->id]);

        return $garment->fresh();
    });

    $supervisor = supervisor($this->main);
    $count = $counts->initiate($supervisor, $this->main, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH);

    $counter = salesperson($this->main);
    foreach ([$garments[0], $garments[1]] as $found) {
        $counts->recordFinding($count->fresh(), $found->barcode, $counter);
    }

    $count = $counts->complete($count->fresh(), $counter);

    // 1. SUBMISSION — the two unscanned garments (frozen by the count's own
    //    freeze) get ONE missing_report movement each: frozen → missing AT
    //    the recorded branch. The missing buckets enter the tracked set.
    $reasons = StockCountLine::where('stock_count_id', $count->id)
        ->where('discrepancy_type', StockCountLine::DISCREPANCY_MISSING)
        ->pluck('id')
        ->mapWithKeys(fn ($id) => [(int) $id => 'Not found on the shelf — counted twice'])
        ->all();

    $counts->submit($count->fresh(), $supervisor, $reasons);

    expect($garments[2]->fresh()->current_status)->toBe(Garment::STATUS_MISSING)
        ->and($garments[3]->fresh()->current_status)->toBe(Garment::STATUS_MISSING)
        ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)->count())->toBe(2);

    expectThreeWayAgreement();
    expect($this->projectionService->reconcile())->toBeEmpty();

    $mainRow = app(CrossBranchStockBrowser::class)->aggregateRows()->firstWhere('current_branch_id', $this->main->id);

    expect((int) $mainRow->missing_count)->toBe(2)
        ->and((int) $mainRow->frozen_count)->toBe(2)
        ->and((int) $mainRow->available_count)->toBe(0);

    $goneLine = StockCountLine::where('stock_count_id', $count->id)->where('garment_id', $garments[2]->id)->firstOrFail();
    $foundLine = StockCountLine::where('stock_count_id', $count->id)->where('garment_id', $garments[3]->id)->firstOrFail();

    // 2. THE WRITE-OFF — the admin approves the first missing line with the
    //    default type: stock_adjustment missing → disposed (leaves the
    //    tracked buckets entirely).
    $adjustments->decide($goneLine->fresh(), adminUser(), 'approve');

    expect($garments[2]->fresh()->current_status)->toBe(Garment::STATUS_DISPOSED)
        ->and(InventoryMovement::where('garment_id', $garments[2]->id)
            ->where('movement_type', InventoryMovement::TYPE_STOCK_ADJUSTMENT)->count())->toBe(1);

    expectThreeWayAgreement();
    expect($this->projectionService->reconcile())->toBeEmpty();

    // 3. The admin REJECTS the second line with the reason — the garment
    //    STAYS missing (WF-19 step 4), still in its tracked bucket.
    $adjustments->decide($foundLine->fresh(), adminUser(), 'reject', [], 'The barcode cannot be traced — investigate before any disposal');

    expect($garments[3]->fresh()->current_status)->toBe(Garment::STATUS_MISSING);

    expectThreeWayAgreement();

    // 4. THE RECOVERY (WF-20, out of count) — the B1 supervisor physically
    //    verified the rejected missing garment at B1 and reports it; the
    //    admin approves: the recovery movement missing → available AT THE
    //    FOUND BRANCH, linked to the original missing report forever.
    $originalMissing = InventoryMovement::where('garment_id', $garments[3]->id)
        ->where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)->firstOrFail();

    $report = $recovery->report($garments[3]->fresh(), supervisor($this->b1), 'Physically verified on our B1 shelf — barcode and condition checked');

    expect($report->status)->toBe(StockAdjustment::STATUS_PENDING)
        ->and((int) $report->missing_movement_id)->toBe((int) $originalMissing->id);

    $recovery->decide($report->fresh(), adminUser(), 'approve');

    expect($garments[3]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
        ->and((int) $garments[3]->fresh()->current_branch_id)->toBe($this->b1->id)
        ->and(InventoryMovement::where('garment_id', $garments[3]->id)
            ->where('movement_type', InventoryMovement::TYPE_RECOVERY)->count())->toBe(1);

    expectThreeWayAgreement();
    expect($this->projectionService->reconcile())->toBeEmpty();

    // The browser: Main's missing bucket emptied, B1 gained the recovered
    // available garment — the ledger's missing → available story is visible.
    $rows = app(CrossBranchStockBrowser::class)->aggregateRows();
    $mainRow = $rows->firstWhere('current_branch_id', $this->main->id);
    $b1Row = $rows->firstWhere('current_branch_id', $this->b1->id);

    expect((int) $mainRow->missing_count)->toBe(0)
        ->and((int) $mainRow->frozen_count)->toBe(2)
        ->and($b1Row)->not->toBeNull()
        ->and((int) $b1Row->available_count)->toBe(1);
});

test('stock-control battery: the location and the status corrections (WF-19) ride the sanctioned stock_adjustment movement', function () {
    $this->seed(RolePermissionSeeder::class);

    $product = Product::factory()->create();
    $size = ProductSize::factory()->for($product)->create();
    $service = $this->movementService;
    $counts = app(StockCountService::class);
    $adjustments = app(StockAdjustmentService::class);

    // Two available garments at B1 + one shelf to scan onto.
    $garments = collect(range(1, 2))->map(function () use ($product, $size, $service) {
        $garment = Garment::factory()->for($product)->for($size)->create(['current_branch_id' => $this->b1->id]);
        $service->record($garment, InventoryMovement::TYPE_GOODS_RECEIPT, ['to_branch_id' => $this->b1->id]);

        return $garment->fresh();
    });

    $shelf = StockLocation::create(['branch_id' => $this->b1->id, 'code' => 'SHELF-77', 'name' => 'Branch 1 - Shelf 7.7', 'type' => 'retail', 'is_active' => true]);

    // A NONE-freeze count: the garments stay sellable while counted — the
    // damage flow can move a garment mid-count (the wrong_status source).
    $supervisor = supervisor($this->b1);
    $count = $counts->initiate($supervisor, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);

    $counter = salesperson($this->b1);

    // The location correction source: scanned onto a shelf the expected
    // snapshot does not name (the expected location is null).
    $counts->recordFinding($count->fresh(), $garments[0]->barcode, $counter, $shelf->id);

    // The status correction source: damage-reported MID-COUNT through the
    // sanctioned DamageService — available → damaged under the ledger.
    app(DamageService::class)->reportDamage($garments[1], $counter, 'Torn sleeve — found while counting');

    $counts->recordFinding($count->fresh(), $garments[1]->barcode, $counter);

    $count = $counts->complete($count->fresh(), $counter);

    $locationLine = StockCountLine::where('stock_count_id', $count->id)->where('garment_id', $garments[0]->id)->firstOrFail();
    $statusLine = StockCountLine::where('stock_count_id', $count->id)->where('garment_id', $garments[1]->id)->firstOrFail();

    expect($locationLine->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_WRONG_LOCATION)
        ->and($statusLine->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_WRONG_STATUS);

    $counts->submit($count->fresh(), $supervisor, [
        $locationLine->id => 'Scanned onto the wrong shelf',
        $statusLine->id => 'Damaged while we counted',
    ]);

    // The mid-count damage already left the tracked available bucket; the
    // three-way oracle agrees on the damaged garment's exit.
    expectThreeWayAgreement();
    expect($this->projectionService->reconcile())->toBeEmpty();

    // 1. The LOCATION correction: the garment stays available at B1, its
    //    location becomes the stated shelf (the projection mirrors it).
    $adjustments->decide($locationLine->fresh(), adminUser(), 'approve');

    expect($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
        ->and((int) $garments[0]->fresh()->current_location_id)->toBe((int) $shelf->id)
        ->and((int) GarmentCurrentStock::where('garment_id', $garments[0]->id)->value('current_location_id'))->toBe((int) $shelf->id);

    expectThreeWayAgreement();
    expect($this->projectionService->reconcile())->toBeEmpty();

    // 2. The STATUS correction: damaged → available (the tear was the tag,
    //    not the sleeve) — the garment re-enters the tracked available bucket.
    $adjustments->decide($statusLine->fresh(), adminUser(), 'approve', ['to_status' => Garment::STATUS_AVAILABLE]);

    expect($garments[1]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
        ->and((int) $garments[1]->fresh()->current_branch_id)->toBe($this->b1->id)
        ->and(InventoryMovement::where('garment_id', $garments[1]->id)
            ->where('movement_type', InventoryMovement::TYPE_STOCK_ADJUSTMENT)
            ->orderByDesc('id')->first()->to_status)->toBe(Garment::STATUS_AVAILABLE);

    expectThreeWayAgreement();
    expect($this->projectionService->reconcile())->toBeEmpty();

    $b1Row = app(CrossBranchStockBrowser::class)->aggregateRows()->firstWhere('current_branch_id', $this->b1->id);

    expect((int) $b1Row->available_count)->toBe(2)
        ->and((int) $b1Row->missing_count)->toBe(0);
});
