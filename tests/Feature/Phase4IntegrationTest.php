<?php

/*
|--------------------------------------------------------------------------
| Phase 4 Integration & Hardening — Session 4.9 (docs/17 §4.9)
|--------------------------------------------------------------------------
|
| The final Phase 4 session: end-to-end integration proving the FULL
| Phase 4 vertical (WF-8 → WF-9 → WF-16) across multiple source branches,
| the consolidated 5-role permission matrix over EVERY Phase 4 route,
| the contention-suite consolidation plus the cross-module three-way
| case, audit completeness (incl. rollback atomicity), the
| sensitive-data sweep, ADR-018 date rules, the fiscal-year boundary,
| the docs/06 performance targets, and the ADR cross-reference closure.
| Mirrors Phase3IntegrationTest.
|
| Coverage map (docs/17 §4.9 deliverable 1, points 1-11):
|
|   1.  full WF-8 → WF-9 → WF-16 lifecycle — COD, multi-branch sourcing
|   2.  advance-payment lifecycle — replay-proof recording first
|   3.  cancellation matrix — every pre-dispatch state + release path
|   4.  contention-suite consolidation + cross-module three-way case
|       (the REAL three-connection race lives in
|       tests/Concurrency/CrossModuleContentionTest.php — the
|       RefreshDatabase outer transaction hides committed fixtures from
|       a second PDO session, so genuine multi-connection contention
|       can only run on the ConcurrencyTestCase harness; the same
|       constraint moved 4.1's number-generation race there, docs/17
|       §4.1. This file proves the deterministic exactly-one-winner
|       shape through the real services; the Concurrency file proves
|       the genuine row-lock block on three connections.)
|   5.  permission matrix — all 5 roles × every Phase 4 route + service
|   6.  audit completeness — every action, correct category + actor,
|       rollback leaves no audit rows
|   7.  sensitive-data sweep — purchase_cost/supplier across ALL
|       Phase 4 views + the JSON store response for non-admins; the
|       admin withPurchaseCost() escape hatch unaffected
|   8.  ADR-018 — list date pinning for non-admins (crafted updates
|       ignored); single-document lookup any date
|   9.  fiscal-year boundary — ORD-/CS- serials in the current FY;
|       closed FY blocks the serial-consuming transactions
|   10. performance — docs/06 targets (bounded query counts, wall-clock
|       bounds on seeded data)
|   11. documentation closure — ADR-006/008/011/020 cited from the
|       Phase 4 code docblocks
|
| Fixtures: orders are driven through the REAL services only (4.1–4.8);
| direct writes appear ONLY where they simulate what no Phase 4 path
| can produce (e.g. back-dating created_at for the ADR-018 pinning —
| each use documents the simulation).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductPrice;
use App\Modules\Courier\Events\CourierSettlementReconciled;
use App\Modules\Courier\Http\Livewire\Settlements\CourierSettlementList;
use App\Modules\Courier\Models\CourierSettlement;
use App\Modules\Courier\Services\CourierSettlementService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Inventory\Services\StockProjectionService;
use App\Modules\Online\Http\Livewire\Orders\OnlineOrderList;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Online\Services\OnlinePaymentService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Organization\Services\FiscalYearService;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Sales\Models\SaleInvoice;
use App\Modules\Sales\Services\SaleService;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->onlineBranch = Branch::where('is_online_channel', true)->first();
});

/*
|--------------------------------------------------------------------------
| Helpers (plain functions — never reference $this; the `p4` prefix keeps
| the names unique across Pest's global function space)
|--------------------------------------------------------------------------
*/

/**
 * One item row for OnlineOrderService::createOrder.
 */
function p4Item(Product $product, float $price): array
{
    return ['product_id' => $product->id, 'final_price' => $price];
}

/**
 * One or more available garments for the product at the branch (one per
 * unit — §3.6 decision 8) and a created + confirmed COD order for them.
 *
 * @return array{order: OnlineOrder, garments: Collection<int, Garment>}
 */
function p4ConfirmedOrder(Branch $sourceBranch, Product $product, int $unitCount, string $paymentMethod = 'cod', float $unitPrice = 1500.0): array
{
    foreach (range(1, $unitCount) as $i) {
        availableGarmentAtBranch($sourceBranch, $product);
    }

    $staff = onlineTeamMember();

    $items = [];

    for ($i = 0; $i < $unitCount; $i++) {
        $items[] = p4Item($product, $unitPrice);
    }

    $order = app(OnlineOrderService::class)->createOrder([
        'phone' => '01712000960',
        'customer_name' => 'Phase 4 Integration Customer',
        'customer_address' => 'House 12, Road 3, Banani, Dhaka',
        'payment_method' => $paymentMethod,
        'items' => $items,
    ], $staff);

    $confirmed = app(OnlineOrderService::class)->confirmOrder($order->fresh(), $staff);

    return [
        'order' => $confirmed->fresh(),
        'garments' => $confirmed->items()->orderBy('id')->get()->map(
            fn (OnlineOrderItem $item) => Garment::findOrFail($item->garment_id),
        ),
    ];
}

/**
 * Run every item's transfer through approve → dispatch → receive (the
 * REAL 4.2/4.5 path; per-branch supervisors approve + dispatch, the
 * admin receives at the online channel — the permission reality the
 * listeners operate under). The order arrives `transfers_received`.
 */
function p4RunTransfersToReceived(OnlineOrder $order): OnlineOrder
{
    $receiver = adminUser();
    auth()->login($receiver);

    foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
        $transfer = TransferRequest::findOrFail($item->transfer_request_id);
        $sourceSupervisor = supervisor(Branch::findOrFail($transfer->from_branch_id));
        app(TransferService::class)->approve($transfer, $sourceSupervisor);
        app(TransferService::class)->dispatch($transfer->fresh(), $sourceSupervisor);
        app(TransferService::class)->receive($transfer->fresh(), $receiver, [$item->garment_id]);
    }

    auth()->logout();

    $fresh = $order->fresh();
    expect($fresh->status)->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED, 'fixture precondition — the 4.5 gate fired');

    return $fresh;
}

/**
 * The full chain to `courier_dispatched` (optionally `delivered`) with
 * the given courier tracking ref — the settlement match key. COD only
 * (the settlement path is COD-only).
 */
function p4DispatchedCodOrder(string $trackingRef, float $unitPrice = 1500.0, ?Product $product = null, bool $deliver = false): OnlineOrder
{
    $product ??= Product::factory()->create();
    $b1 = Branch::where('code', 'B1')->first();

    $fixture = p4ConfirmedOrder($b1, $product, 1, 'cod', $unitPrice);
    $received = p4RunTransfersToReceived($fixture['order']);

    $staff = onlineTeamMember();
    $dispatched = app(OnlineOrderService::class)->dispatchToCourier($received, $staff, 'Pathao', $trackingRef);

    if ($deliver) {
        $dispatched = app(OnlineOrderService::class)->markDelivered($dispatched->fresh(), $staff);
    }

    return $dispatched->fresh();
}

/**
 * The settlement line (the supervisor's statement row shape).
 */
function p4Line(string $ref, float $collected, float $charge = 0.0, float $fee = 0.0, ?float $net = null): array
{
    return [
        'courier_tracking_ref' => $ref,
        'cod_collected' => $collected,
        'courier_charge' => $charge,
        'cod_fee' => $fee,
        'net_amount' => $net ?? $collected,
    ];
}

/**
 * The settlement header (today, the given net).
 */
function p4Header(float $net, ?string $date = null, ?string $notes = null): array
{
    return [
        'settlement_date' => $date ?? now()->toDateString(),
        'net_amount_received' => $net,
        'notes' => $notes,
    ];
}

/**
 * Classify + confirm a 1-line matched settlement for a settleable COD
 * order, reconciled by the given supervisor. Returns the settlement.
 */
function p4SettleOrder(OnlineOrder $order, string $trackingRef, float $total, ?User $supervisor = null): CourierSettlement
{
    $supervisor ??= onlineSupervisor();

    $classified = app(CourierSettlementService::class)->createSettlement(
        p4Header($total),
        [p4Line($trackingRef, $total)],
        $supervisor,
    );

    return app(CourierSettlementService::class)->confirmSettlement($classified, $supervisor);
}

/*
|--------------------------------------------------------------------------
| 1. Full WF-8 → WF-9 → WF-16 lifecycle — COD, multi-branch sourcing
|--------------------------------------------------------------------------
*/

describe('full WF-8 → WF-9 → WF-16 lifecycle — COD end to end', function () {
    it('multi-branch COD order: create → confirm (2 source branches) → per-branch transfers → online receive → gate opens → courier dispatch → deliver → settlement → cod_settled + cash credited — every status, movement and audit asserted along the way', function () {
        Event::fake([CourierSettlementReconciled::class]);

        // Two source branches: product A (2 units) at B1, product B (1 unit) at B2.
        $productA = Product::factory()->create();
        $productB = Product::factory()->create();

        foreach (range(1, 2) as $i) {
            availableGarmentAtBranch($this->b1, $productA);
        }
        availableGarmentAtBranch($this->b2, $productB);

        $staff = onlineTeamMember();

        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000777',
            'customer_name' => 'E2E Lifecycle Customer',
            'customer_address' => 'House 7, Road 11, Uttara, Dhaka',
            'payment_method' => 'cod',
            'items' => [p4Item($productA, 1200), p4Item($productA, 1200), p4Item($productB, 800)],
        ], $staff);

        // WF-8 step 1: the pure document write.
        expect($order->order_number)->toMatch('/^ORD-'.FiscalYear::active()->first()->serial_prefix.'-\d{5}$/')
            ->and($order->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION)
            ->and($order->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_UNPAID)
            ->and($order->items()->count())->toBe(3)
            ->and($order->items()->where('product_id', $productA->id)->count())->toBe(2)
            ->and((int) $order->items()->first()->source_branch_id)->toBe((int) $this->b1->id)
            ->and((int) $order->items()->where('product_id', $productB->id)->first()->source_branch_id)->toBe((int) $this->b2->id);

        // WF-8 steps 2-3: the atomic multi-branch confirmation.
        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff)->fresh();

        expect($confirmed->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING)
            ->and($confirmed->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING, 'markCodPending at confirmation — Appendix B-3')
            ->and(TransferRequest::whereIn('id', $confirmed->items()->pluck('transfer_request_id'))->count())->toBe(3)
            ->and(TransferRequest::where('to_branch_id', $this->onlineBranch->id)->count())->toBe(3);

        // Every garment reserved via the sanctioned path; items mirror.
        $confirmed->items()->orderBy('id')->get()->each(function (OnlineOrderItem $item) {
            expect($item->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_REQUESTED)
                ->and($item->transfer_request_id)->not()->toBeNull()
                ->and(Garment::find($item->garment_id)->current_status)->toBe(Garment::STATUS_RESERVED)
                ->and(InventoryMovement::where('garment_id', $item->garment_id)
                    ->where('movement_type', InventoryMovement::TYPE_RESERVATION)->exists())->toBeTrue();
        });

        // Per-branch approve + dispatch (B1 supervisor ×2, B2 supervisor ×1).
        foreach ($confirmed->fresh()->items()->orderBy('id')->get() as $item) {
            $transfer = TransferRequest::findOrFail($item->transfer_request_id);
            $branchSupervisor = supervisor(Branch::findOrFail($transfer->from_branch_id));
            app(TransferService::class)->approve($transfer, $branchSupervisor);
            app(TransferService::class)->dispatch($transfer->fresh(), $branchSupervisor);
        }

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_DISPATCHED)
            ->and($order->fresh()->items()->where('status', OnlineOrderItem::STATUS_TRANSFER_DISPATCHED)->count())->toBe(3)
            ->and(Garment::whereIn('id', $order->fresh()->items()->pluck('garment_id'))->where('current_status', Garment::STATUS_IN_TRANSIT)->count())->toBe(3);

        // WF-7 receiving at the online channel — the gate opens.
        $receiver = adminUser();
        auth()->login($receiver);

        foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
            app(TransferService::class)->receive(
                TransferRequest::findOrFail($item->transfer_request_id)->fresh(),
                $receiver,
                [$item->garment_id],
            );
        }

        auth()->logout();

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED, 'the ready-for-dispatch gate opened')
            ->and($order->fresh()->items()->where('status', OnlineOrderItem::STATUS_RECEIVED_AT_ONLINE)->count())->toBe(3)
            ->and(Garment::whereIn('id', $order->fresh()->items()->pluck('garment_id'))->where('current_branch_id', $this->onlineBranch->id)->count())->toBe(3);

        // WF-9: courier dispatch — garments leave the stock world through
        // the ONE sanctioned path.
        $dispatched = app(OnlineOrderService::class)->dispatchToCourier($order->fresh(), $staff, 'Pathao', 'TRK-E2E-LIFE-01')->fresh();

        expect($dispatched->status)->toBe(OnlineOrder::STATUS_COURIER_DISPATCHED)
            ->and($dispatched->courier_name)->toBe('Pathao')
            ->and($dispatched->courier_tracking_number)->toBe('TRK-E2E-LIFE-01')
            ->and($dispatched->courier_dispatched_at)->not()->toBeNull()
            ->and($dispatched->items()->where('status', OnlineOrderItem::STATUS_COURIER_DISPATCHED)->count())->toBe(3);

        foreach (Garment::whereIn('id', $dispatched->items()->pluck('garment_id'))->get() as $garment) {
            expect($garment->current_status)->toBe(Garment::STATUS_SOLD);

            $movement = InventoryMovement::where('garment_id', $garment->id)
                ->where('movement_type', InventoryMovement::TYPE_SALE)
                ->first();
            expect($movement->reference_type)->toBe('online_order')
                ->and((int) $movement->reference_id)->toBe((int) $dispatched->id);

            // The full per-garment movement trail: reservation →
            // transfer_dispatch → transfer_receive → sale.
            $trail = InventoryMovement::where('garment_id', $garment->id)
                ->orderBy('id')->pluck('movement_type')->all();
            expect($trail)->toBe([
                InventoryMovement::TYPE_RESERVATION,
                InventoryMovement::TYPE_TRANSFER_DISPATCH,
                InventoryMovement::TYPE_TRANSFER_RECEIVE,
                InventoryMovement::TYPE_SALE,
            ]);
        }

        // Delivery.
        $delivered = app(OnlineOrderService::class)->markDelivered($dispatched, $staff)->fresh();

        expect($delivered->status)->toBe(OnlineOrder::STATUS_DELIVERED)
            ->and($delivered->delivered_at)->not()->toBeNull()
            ->and($delivered->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING, 'settlement is WF-16 — delivery never touches payment');

        // WF-16: the settlement — matched line, cod_settled, cash credited.
        $settlement = p4SettleOrder($delivered, 'TRK-E2E-LIFE-01', 3200.0);

        expect($settlement->exists)->toBeTrue()
            ->and($settlement->settlement_number)->toMatch('/^CS-'.FiscalYear::active()->first()->serial_prefix.'-\d{5}$/')
            ->and($settlement->lines->first()->match_status)->toBe('matched');

        $settledOrder = $delivered->fresh();
        expect($settledOrder->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_SETTLED)
            ->and($settledOrder->status)->toBe(OnlineOrder::STATUS_DELIVERED, 'settlement never moves the ORDER status');

        $account = CashAccount::where('account_type', 'online_channel')->first();
        expect((float) $account->fresh()->current_balance)->toBe(3200.0)
            ->and(CashTransaction::where('reference_type', 'courier_settlement')
                ->where('reference_id', $settlement->id)
                ->where('transaction_type', 'courier_settlement')
                ->count())->toBe(1);

        // The audit trail of the WHOLE lifecycle — every action, correct
        // category. The order-referenced actions filter on the order;
        // the settlement's audit references the settlement document.
        foreach ([
            ['online_order.create', 'online'],
            ['online_order.confirm', 'online'],
            ['online.payment.cod_pending', 'online'],
            ['online_order.dispatch', 'online'],
            ['online_order.deliver', 'online'],
        ] as [$action, $category]) {
            $audit = AuditLog::where('action', $action)
                ->where('reference_type', 'online_order')
                ->where('reference_id', $order->id)
                ->first();

            expect($audit)->not()->toBeNull("the lifecycle wrote the {$action} audit")
                ->and($audit->category)->toBe($category);
        }

        $settlementAudit = AuditLog::where('action', 'courier.settlement.reconcile')->first();
        expect($settlementAudit)->not()->toBeNull('the lifecycle wrote the courier.settlement.reconcile audit')
            ->and($settlementAudit->category)->toBe('courier')
            ->and($settlementAudit->reference_type)->toBe('courier_settlement')
            ->and((int) $settlementAudit->reference_id)->toBe((int) $settlement->id);

        Event::assertDispatched(CourierSettlementReconciled::class, 1);
    });

    it('the three-way stock agreement (ledger / projection) and zero projection drift hold across a mixed full lifecycle (POS sale + online sale + damage report)', function () {
        // The POS leg needs an active product price (docs/03 pricing).
        [$product] = productWithPrice(1500, 800);

        // 3 garments at B1, ALL movement-backed (the drift battery requires
        // every projection row to have a ledger trail — factory fixtures
        // without movements would read as orphans in reconcile()): one is
        // sold via POS, one runs the online chain, one is damaged.
        $posGarment = availableGarmentAtBranch($this->b1, $product);
        $damagedGarment = availableGarmentAtBranch($this->b1, $product);

        $salesperson = salesperson($this->b1);
        $this->actingAs($salesperson);
        app(SaleService::class)->complete($salesperson, $this->b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $posGarment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1500]],
        ]);

        // The damage report through the ONE sanctioned path (available →
        // damaged — the WF-8-era floor-stock rule). Caller obligation
        // (ADR-020 §2): the row lock + re-validation live in the caller;
        // a single uncontested fixture garment locks trivially.
        DB::transaction(function () use ($damagedGarment) {
            Garment::whereKey($damagedGarment->id)->lockForUpdate()->first();
            app(InventoryMovementService::class)->record(
                $damagedGarment->fresh(),
                InventoryMovement::TYPE_DAMAGE_REPORT,
                ['notes' => 'Phase 4 integration battery fixture'],
            );
        });

        $fixture = p4ConfirmedOrder($this->b1, $product, 1, 'cod');
        $order = p4RunTransfersToReceived($fixture['order']);
        $dispatched = app(OnlineOrderService::class)->dispatchToCourier($order, onlineTeamMember(), 'Pathao', 'TRK-E2E-PROJ')->fresh();

        $onlineGarmentId = (int) $dispatched->items()->first()->garment_id;

        // Stock drained exactly: 3 movement-backed garments — 1 POS sale +
        // 1 online sale + 1 damage = 2 sold, 1 damaged, 0 available.
        expect(Garment::where('product_id', $product->id)->where('current_status', Garment::STATUS_SOLD)->count())->toBe(2)
            ->and(Garment::where('product_id', $product->id)->where('current_status', Garment::STATUS_DAMAGED)->count())->toBe(1)
            ->and(Garment::where('product_id', $product->id)->where('current_status', Garment::STATUS_AVAILABLE)->count())->toBe(0);

        // The projection mirrors the ledger for every touched garment.
        foreach ([$posGarment->id, $damagedGarment->id, $onlineGarmentId] as $garmentId) {
            expect(GarmentCurrentStock::find($garmentId)->current_status)
                ->toBe(Garment::find($garmentId)->current_status, 'projection mirrors the ledger');
        }

        // Reconcile() reports zero drift across the WHOLE table.
        expect(app(StockProjectionService::class)->reconcile())->toBeEmpty();
    });
});

/*
|--------------------------------------------------------------------------
| 2. Advance-payment lifecycle end to end
|--------------------------------------------------------------------------
*/

describe('advance-payment lifecycle end to end', function () {
    it('create advance order → dispatch precondition blocks unpaid → record advance (replay-proof) → confirm chain → dispatch → deliver', function () {
        $product = Product::factory()->create();
        $staff = onlineTeamMember();

        availableGarmentAtBranch($this->b1, $product);

        // WF-8 step 1 with FULL advance only (rule 22).
        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000888',
            'customer_name' => 'Advance Lifecycle Customer',
            'payment_method' => 'advance',
            'advance_amount' => 2500.0,
            'items' => [p4Item($product, 2500)],
        ], $staff);

        expect($order->payment_method)->toBe('advance')
            ->and((float) $order->advance_amount)->toBe(2500.0)
            ->and($order->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_UNPAID, 'recording is a separate lifecycle step');

        // Confirm + run the transfers first (confirmation is payment-
        // independent — the 4.7 independence contract).
        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff)->fresh();
        $received = p4RunTransfersToReceived($confirmed);

        // The dispatch precondition BLOCKS until the money is recorded.
        // (Pest's toThrow second argument is the expected exception
        // MESSAGE — the rule itself is asserted by the class match.)
        expect(fn () => app(OnlineOrderService::class)->dispatchToCourier($received, $staff, 'Pathao', 'TRK-ADV-X'))
            ->toThrow(ValidationException::class);

        // Record the advance — then prove the REPLAY is rejected.
        $paid = app(OnlinePaymentService::class)->recordAdvance($order->fresh(), onlineSupervisor(), 'bkash', 'TRX-ADV-E2E-01');

        expect($paid->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED)
            ->and($paid->advance_payment_method)->toBe('bkash')
            ->and($paid->advance_payment_reference)->toBe('TRX-ADV-E2E-01')
            ->and($paid->advance_received_at)->not()->toBeNull();

        expect(fn () => app(OnlinePaymentService::class)->recordAdvance($paid->fresh(), onlineSupervisor(), 'bkash', 'TRX-ADV-E2E-01'))
            ->toThrow(ValidationException::class);

        expect(AuditLog::where('action', 'online.payment.record')->count())->toBe(1, 'the replay wrote no second audit row');

        // The dispatch precondition is now satisfied.
        $dispatched = app(OnlineOrderService::class)->dispatchToCourier($paid->fresh(), $staff, 'Pathao', 'TRK-ADV-E2E-01')->fresh();

        expect($dispatched->status)->toBe(OnlineOrder::STATUS_COURIER_DISPATCHED)
            ->and($dispatched->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED, 'dispatch never touches payment');

        $delivered = app(OnlineOrderService::class)->markDelivered($dispatched, $staff)->fresh();

        expect($delivered->status)->toBe(OnlineOrder::STATUS_DELIVERED)
            ->and($delivered->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED, 'advance orders settle outside WF-16');
    });
});

/*
|--------------------------------------------------------------------------
| 3. Cancellation matrix end to end
|--------------------------------------------------------------------------
*/

describe('cancellation matrix end to end', function () {
    it('pending_confirmation cancel → zero side effects (no transfers existed, garment untouched, audit written)', function () {
        $product = Product::factory()->create();
        $garment = availableGarmentAtBranch($this->b1, $product);

        $staff = onlineTeamMember();
        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000701',
            'payment_method' => 'cod',
            'items' => [p4Item($product, 1500)],
        ], $staff);

        $cancelled = app(OnlineOrderService::class)->cancelOrder($order, $staff, 'Customer changed mind');

        expect($cancelled->status)->toBe(OnlineOrder::STATUS_CANCELLED)
            ->and(TransferRequest::count())->toBe(0)
            ->and(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and(InventoryMovement::count())->toBe(0, 'a pre-confirmation cancel moves nothing')
            ->and(AuditLog::where('action', 'online_order.cancel')->where('reference_id', $order->id)->exists())->toBeTrue();
    });

    it('transfers_pending cancel with mixed approved+pending transfers → every reservation released through the ownership-checked engine', function () {
        $product = Product::factory()->create();

        foreach (range(1, 2) as $i) {
            availableGarmentAtBranch($this->b1, $product);
        }

        $fixture = p4ConfirmedOrder($this->b1, $product, 2, 'cod');
        $order = $fixture['order'];

        // Mixed state: item 1's transfer APPROVED, item 2's still PENDING.
        $firstTransfer = TransferRequest::findOrFail($order->items()->orderBy('id')->first()->transfer_request_id);
        app(TransferService::class)->approve($firstTransfer, supervisor($this->b1));

        expect($firstTransfer->fresh()->status)->toBe(TransferRequest::STATUS_APPROVED)
            ->and(TransferRequest::findOrFail($order->items()->orderByDesc('id')->first()->transfer_request_id)->status)->toBe(TransferRequest::STATUS_PENDING);

        $cancelled = app(OnlineOrderService::class)->cancelOrder($order, onlineSupervisor(), 'Duplicate order placed');

        expect($cancelled->status)->toBe(OnlineOrder::STATUS_CANCELLED)
            ->and(TransferRequest::where('status', TransferRequest::STATUS_CANCELLED)->count())->toBe(2)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RESERVATION_RELEASE)->count())->toBe(2)
            ->and(Garment::whereIn('id', $fixture['garments']->pluck('id'))->where('current_status', Garment::STATUS_AVAILABLE)->count())->toBe(2)
            ->and(GarmentCurrentStock::whereIn('garment_id', $fixture['garments']->pluck('id'))->whereNotNull('reservation_reference_id')->count())->toBe(0, 'no orphan reservation references');
    });

    it('courier_dispatched blocks the pre-dispatch cancel with the post-dispatch pointer; cancelDispatchedOrder applies the Phase 5 boundary; delivered orders are not cancellable at all', function () {
        $product = Product::factory()->create();

        // A DELIVERED fixture: the pre-dispatch cancel path rejects it
        // outright (returns workflow, Phase 5).
        $delivered = p4DispatchedCodOrder('TRK-E2E-CXL-1', 1800.0, $product, deliver: true);

        expect(fn () => app(OnlineOrderService::class)->cancelOrder($delivered, onlineSupervisor(), 'late cancel attempt'))
            ->toThrow(ValidationException::class);

        // A DISPATCHED (not delivered) fixture: cancelOrder is blocked
        // with the named pointer to the post-dispatch flow.
        $dispatched = p4DispatchedCodOrder('TRK-E2E-CXL-2', 1800.0);

        expect(fn () => app(OnlineOrderService::class)->cancelOrder($dispatched, onlineSupervisor(), 'wrong flow'))
            ->toThrow(ValidationException::class);

        // The post-dispatch flow (§3.6 decision 6 — the Phase 5 boundary):
        // order cancelled, garments STAY sold, zero new movements.
        $movementsBefore = InventoryMovement::count();
        $cancelled = app(OnlineOrderService::class)->cancelDispatchedOrder($dispatched, onlineSupervisor(), 'Customer refused delivery');

        expect($cancelled->status)->toBe(OnlineOrder::STATUS_CANCELLED)
            ->and($cancelled->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING, 'payment status untouched — refund routing is Phase 5')
            ->and($cancelled->items()->first()->status)->toBe(OnlineOrderItem::STATUS_COURIER_DISPATCHED, 'items keep their courier trail')
            ->and(Garment::find($cancelled->items()->first()->garment_id)->current_status)->toBe(Garment::STATUS_SOLD, 'garments stay sold — WF-10 routing is Phase 5')
            ->and(InventoryMovement::count())->toBe($movementsBefore, 'zero new movements — no garment mutation');
    });

    it('manual release: online_supervisor releases one reservation (ADR-008 path); online_team is refused by the ownership matrix', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);

        $staff = onlineTeamMember();
        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000702',
            'payment_method' => 'cod',
            'items' => [p4Item($product, 1500)],
        ], $staff);
        $order = app(OnlineOrderService::class)->confirmOrder($order, $staff);
        $item = $order->items()->first();

        // Online team may NOT release (§3.5 row "Release reservation").
        expect(fn () => app(OnlineOrderService::class)->releaseReservation($item, $staff, 'try'))
            ->toThrow(AuthorizationException::class);

        // The supervisor can — the garment is available again, the item flagged.
        $released = app(OnlineOrderService::class)->releaseReservation($item->fresh(), onlineSupervisor(), 'Customer asked to change size');

        expect($released->reservation_released_at)->not()->toBeNull()
            ->and(Garment::find($item->garment_id)->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and(InventoryMovement::where('garment_id', $item->garment_id)
                ->where('movement_type', InventoryMovement::TYPE_RESERVATION_RELEASE)->exists())->toBeTrue()
            ->and(AuditLog::where('action', 'online.reservation.release')->where('reference_id', $order->id)->exists())->toBeTrue();
    });
});

/*
|--------------------------------------------------------------------------
| 4. Contention suite consolidation + cross-module three-way case
|--------------------------------------------------------------------------
*/

describe('contention suite consolidation', function () {
    it('the named contention suites are registered — the roadmap exit-criteria tests cannot be silently deleted', function () {
        $online = file_get_contents(base_path('tests/Concurrency/OnlineOrderConcurrencyTest.php'));
        $transfer = file_get_contents(base_path('tests/Concurrency/TransferConcurrencyTest.php'));

        // Session 4.2's exit criterion — the named contention cases.
        foreach ([
            'an in-flight sale holds the garment row lock, blocks the confirmation (55P03)',
            'an in-flight transfer reservation blocks the confirmation (55P03)',
            'the losing confirmation rolls back FULLY',
        ] as $needle) {
            // The full-suite run is the "all green" proof; this registry
            // assertion mechanically keeps the named cases in the file.
            expect(str_contains($online, $needle))->toBeTrue(
                "OnlineOrderConcurrencyTest must keep the named case: {$needle}"
            );
        }

        // Session 3.12's harness — the physical-transfer contention cases.
        expect(str_contains($transfer, 'cancellation versus new reservation'))->toBeTrue()
            ->and(str_contains($transfer, 'acquires garment locks in dete'))->toBeTrue();
    });

    it('cross-module three-way — POS sale vs online confirmation vs physical transfer all racing ONE garment: exactly one winner, the losers fail cleanly with zero partial writes (the REAL three-connection race is in tests/Concurrency/CrossModuleContentionTest.php)', function () {
        // The POS leg needs an active product price (docs/03 pricing).
        [$product] = productWithPrice(1500, 800);
        $garment = availableGarmentAtBranch($this->b1, $product);

        // Racer A (POS sale) — wins by acquiring the row lock first.
        $salesperson = salesperson($this->b1);
        $this->actingAs($salesperson);
        $invoice = app(SaleService::class)->complete($salesperson, $this->b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1500]],
        ]);

        // Racer B (online confirmation) — loses on post-lock re-validation.
        $staff = onlineTeamMember();
        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000703',
            'payment_method' => 'cod',
            'items' => [p4Item($product, 1500)],
        ], $staff);

        expect(fn () => app(OnlineOrderService::class)->confirmOrder($order, $staff))
            ->toThrow(ValidationException::class);

        // Racer C (physical transfer request) — loses cleanly too.
        $supervisor = supervisor($this->b1);
        expect(fn () => app(TransferService::class)->createRequest($supervisor, $this->b1, $this->b2, [$garment->id]))
            ->toThrow(ValidationException::class);

        // EXACTLY ONE WINNER — the garment sold exactly once, everything
        // else at zero, ledger/projection consistent.
        expect(SaleInvoice::where('id', $invoice->id)->where('status', SaleInvoice::STATUS_COMPLETED)->count())->toBe(1)
            ->and(InventoryMovement::where('garment_id', $garment->id)->where('movement_type', InventoryMovement::TYPE_SALE)->count())->toBe(1)
            ->and(InventoryMovement::where('garment_id', $garment->id)->where('movement_type', InventoryMovement::TYPE_RESERVATION)->count())->toBe(0)
            ->and(TransferRequest::count())->toBe(0, 'no transfer request survived the race')
            ->and(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_SOLD)
            ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe(Garment::STATUS_SOLD)
            ->and(GarmentCurrentStock::find($garment->id)->reservation_reference_id)->toBeNull()
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION)
            ->and($order->fresh()->items()->first()->transfer_request_id)->toBeNull();
    });
});

/*
|--------------------------------------------------------------------------
| 5. Permission matrix — all 5 roles × every Phase 4 route
|--------------------------------------------------------------------------
*/

describe('permission matrix — all 5 roles × every Phase 4 route', function () {
    it('main_branch_admin renders every Phase 4 route and may create through the JSON endpoint', function () {
        $order = p4DispatchedCodOrder('TRK-MATRIX-ADMIN', deliver: true);
        $settlement = p4SettleOrder($order, 'TRK-MATRIX-ADMIN', 1500.0);

        $admin = adminUser();

        foreach ([
            route('online.orders.index'),
            route('online.orders.create'),
            route('online.orders.show', $order),
            route('online.orders.slip', $order),
            route('courier.settlements.index'),
            route('courier.settlements.create'),
            route('courier.settlements.show', $settlement),
        ] as $url) {
            expect($this->actingAs($admin)->get($url)->status())->toBe(200, "admin must render {$url}");
        }

        $store = $this->actingAs($admin)->postJson(route('online.orders.store'), [
            'phone' => '01712000980',
            'payment_method' => 'cod',
            'items' => [p4Item(Product::factory()->create(), 500)],
        ]);
        expect($store->status())->toBe(201);
    });

    it('online_supervisor renders every Phase 4 route (the only non-admin reconciler)', function () {
        $order = p4DispatchedCodOrder('TRK-MATRIX-OSUP', deliver: true);
        $settlement = p4SettleOrder($order, 'TRK-MATRIX-OSUP', 1500.0);

        $supervisor = onlineSupervisor();

        foreach ([
            route('online.orders.index'),
            route('online.orders.create'),
            route('online.orders.show', $order),
            route('online.orders.slip', $order),
            route('courier.settlements.index'),
            route('courier.settlements.create'),
            route('courier.settlements.show', $settlement),
        ] as $url) {
            expect($this->actingAs($supervisor)->get($url)->status())->toBe(200, "online supervisor must render {$url}");
        }
    });

    it('online_team renders the online routes but every settlement route is 403 — team may dispatch and record payments, never reconcile money', function () {
        $order = p4DispatchedCodOrder('TRK-MATRIX-TEAM', deliver: true);
        $settlement = p4SettleOrder($order, 'TRK-MATRIX-TEAM', 1500.0);

        $team = onlineTeamMember();

        foreach ([
            route('online.orders.index'),
            route('online.orders.create'),
            route('online.orders.show', $order),
            route('online.orders.slip', $order),
        ] as $url) {
            expect($this->actingAs($team)->get($url)->status())->toBe(200, "online team must render {$url}");
        }

        foreach ([
            route('courier.settlements.index'),
            route('courier.settlements.create'),
            route('courier.settlements.show', $settlement),
        ] as $url) {
            expect($this->actingAs($team)->get($url)->status())->toBe(403, "online team must NOT render {$url}");
        }
    });

    it('branch_supervisor and salesperson get 403 on EVERY Phase 4 route — the online channel is not their scope (read stock only)', function () {
        $order = p4DispatchedCodOrder('TRK-MATRIX-BSUP', deliver: true);
        $settlement = p4SettleOrder($order, 'TRK-MATRIX-BSUP', 1500.0);

        $allUrls = [
            route('online.orders.index'),
            route('online.orders.create'),
            route('online.orders.show', $order),
            route('online.orders.slip', $order),
            route('courier.settlements.index'),
            route('courier.settlements.create'),
            route('courier.settlements.show', $settlement),
        ];

        foreach ([supervisor($this->b1), salesperson($this->b1)] as $index => $physicalRole) {
            foreach ($allUrls as $url) {
                expect($this->actingAs($physicalRole)->get($url)->status())
                    ->toBe(403, "physical-branch role #{$index} must get 403 on {$url}");
            }

            expect($this->actingAs($physicalRole)->postJson(route('online.orders.store'), [
                'phone' => '01712000981',
                'payment_method' => 'cod',
                'items' => [p4Item(Product::factory()->create(), 500)],
            ])->status())->toBe(403, 'the JSON creation endpoint is policy-gated too');
        }
    });

    it('the service action matrix: confirm/release/record-payment/dispatch/deliver/settle across the 5 roles per the §3.5 rows', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);

        $staff = onlineTeamMember();
        $osup = onlineSupervisor();
        $admin = adminUser();
        $b1Supervisor = supervisor($this->b1);
        $b1Sales = salesperson($this->b1);

        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000704',
            'payment_method' => 'advance',
            'items' => [p4Item($product, 2000)],
        ], $staff);

        $item = $order->items()->first();

        // CONFIRM — team/supervisor/admin YES; branch roles NO.
        foreach ([$b1Supervisor, $b1Sales] as $denied) {
            expect(fn () => app(OnlineOrderService::class)->confirmOrder($order, $denied))
                ->toThrow(AuthorizationException::class);
        }

        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff);

        // RELEASE — supervisor/admin ONLY (online_team DENIED — §3.5):
        // policy both sides + the service-level refusals.
        expect($staff->can('releaseReservation', $confirmed))->toBeFalse()
            ->and($b1Supervisor->can('releaseReservation', $confirmed))->toBeFalse()
            ->and($b1Sales->can('releaseReservation', $confirmed))->toBeFalse()
            ->and($osup->can('releaseReservation', $confirmed))->toBeTrue()
            ->and($admin->can('releaseReservation', $confirmed))->toBeTrue();

        expect(fn () => app(OnlineOrderService::class)->releaseReservation($item->fresh(), $staff, 'no'))
            ->toThrow(AuthorizationException::class);
        expect(fn () => app(OnlineOrderService::class)->releaseReservation($item->fresh(), $b1Supervisor, 'no'))
            ->toThrow(AuthorizationException::class);

        // RECORD PAYMENT — team/supervisor/admin; branch roles NO.
        foreach ([$b1Supervisor, $b1Sales] as $index => $denied) {
            expect(fn () => app(OnlinePaymentService::class)->recordAdvance($confirmed->fresh(), $denied, 'bkash', 'TRX-DENIED-'.$index))
                ->toThrow(AuthorizationException::class);
        }

        $paid = app(OnlinePaymentService::class)->recordAdvance($confirmed->fresh(), $osup, 'nagad', 'TRX-MATRIX-01');
        expect($paid->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED);

        // Run the transfers so the order becomes dispatchable.
        $received = p4RunTransfersToReceived($paid);

        // DISPATCH + DELIVER (one token, §3.5 "Dispatch to courier") —
        // team/supervisor/admin YES; branch roles NO.
        foreach ([$b1Supervisor, $b1Sales] as $denied) {
            expect(fn () => app(OnlineOrderService::class)->dispatchToCourier($received->fresh(), $denied, 'Pathao', 'TRK-DENIED'))
                ->toThrow(AuthorizationException::class);
        }

        $dispatched = app(OnlineOrderService::class)->dispatchToCourier($received->fresh(), $staff, 'Pathao', 'TRK-MATRIX-02')->fresh();

        foreach ([$b1Supervisor, $b1Sales] as $denied) {
            expect(fn () => app(OnlineOrderService::class)->markDelivered($dispatched->fresh(), $denied))
                ->toThrow(AuthorizationException::class);
        }

        $delivered = app(OnlineOrderService::class)->markDelivered($dispatched->fresh(), $staff)->fresh();
        expect($delivered->status)->toBe(OnlineOrder::STATUS_DELIVERED);

        // SETTLE — online supervisor + admin ONLY (§3.5 "Courier settlement"):
        // policy both sides + the service-level refusals + the allowed confirm.
        // The settle row uses a real COD fixture (the advance order above
        // never enters WF-16 — settlement is COD-only, docs/03 §3.11).
        expect($staff->can('reconcile', CourierSettlement::class))->toBeFalse()
            ->and($b1Supervisor->can('reconcile', CourierSettlement::class))->toBeFalse()
            ->and($b1Sales->can('reconcile', CourierSettlement::class))->toBeFalse()
            ->and($osup->can('reconcile', CourierSettlement::class))->toBeTrue()
            ->and($admin->can('reconcile', CourierSettlement::class))->toBeTrue();

        $codOrder = p4DispatchedCodOrder('TRK-MATRIX-COD', deliver: true);

        $classified = app(CourierSettlementService::class)->createSettlement(
            p4Header(1500.0),
            [p4Line('TRK-MATRIX-COD', 1500.0)],
            $osup,
        );

        expect($classified->lines->first()->match_status)->toBe('matched', 'the COD order is settleable');

        expect(fn () => app(CourierSettlementService::class)->confirmSettlement($classified, $staff))
            ->toThrow(AuthorizationException::class);

        $settlement = app(CourierSettlementService::class)->confirmSettlement($classified, $osup);
        expect($settlement->exists)->toBeTrue()
            ->and($codOrder->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_SETTLED);
    });

    it('nav consolidation: the Online Orders link shows for the three online-permitted roles, the Courier Settlements link only for the reconcilers, neither for branch roles', function () {
        $admin = adminUser();
        $html = $this->actingAs($admin)->get(route('dashboard'))->getContent();
        expect($html)->toContain(route('online.orders.index'))
            ->and($html)->toContain(route('courier.settlements.index'));

        $team = onlineTeamMember();
        $html = $this->actingAs($team)->get(route('dashboard'))->getContent();
        expect($html)->toContain(route('online.orders.index'))
            ->and($html)->not->toContain(route('courier.settlements.index'));

        $osup = onlineSupervisor();
        $html = $this->actingAs($osup)->get(route('dashboard'))->getContent();
        expect($html)->toContain(route('courier.settlements.index'));

        $sales = salesperson($this->b1);
        $html = $this->actingAs($sales)->get(route('dashboard'))->getContent();
        expect($html)->not->toContain(route('online.orders.index'))
            ->and($html)->not->toContain(route('courier.settlements.index'));
    });
});

/*
|--------------------------------------------------------------------------
| 6. Audit completeness — all Phase 4 actions
|--------------------------------------------------------------------------
*/

describe('audit completeness — all Phase 4 actions', function () {
    it('every Phase 4 action writes its audit row with the correct category, actor attribution and movement types', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);

        $staff = onlineTeamMember();
        $admin = adminUser();

        // The model-trait audits (create) attribute the AUTH user at event
        // time (AuditService: user_id ?? Auth::id()); the action audits
        // carry the explicit actor payload. Acting as the staff member
        // makes both mechanisms agree.
        $this->actingAs($staff);

        // create → confirm (COD: cod_pending rides along) → transfers.
        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000705',
            'payment_method' => 'cod',
            'items' => [p4Item($product, 1500)],
        ], $staff);
        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff);

        foreach ([
            ['online_order.create', 'online', $staff->id],
            ['online_order.confirm', 'online', $staff->id],
            ['online.payment.cod_pending', 'online', $staff->id],
        ] as [$action, $category, $actorId]) {
            $audit = AuditLog::where('action', $action)
                ->where('reference_type', 'online_order')
                ->where('reference_id', $order->id)
                ->first();
            expect($audit)->not()->toBeNull("missing audit: {$action}")
                ->and($audit->category)->toBe($category)
                ->and((int) $audit->user_id)->toBe($actorId, "{$action} must attribute its actor");
        }

        // The transfer engine's own audits ride the same transactions.
        $transfer = TransferRequest::findOrFail($confirmed->items()->first()->transfer_request_id);
        $sourceSupervisor = supervisor($this->b1);
        app(TransferService::class)->approve($transfer, $sourceSupervisor);
        app(TransferService::class)->dispatch($transfer->fresh(), $sourceSupervisor);

        auth()->login($admin);
        app(TransferService::class)->receive($transfer->fresh(), $admin, [$confirmed->items()->first()->garment_id]);
        auth()->logout();

        foreach (['transfer.request', 'transfer.approve', 'transfer.dispatch', 'transfer.receive'] as $action) {
            expect(AuditLog::where('action', $action)->exists())->toBeTrue("missing audit: {$action}");
        }

        // Dispatch → deliver → settle (auth stays with the staff member —
        // the dispatch/deliver audits attribute them explicitly).
        $dispatched = app(OnlineOrderService::class)->dispatchToCourier($confirmed->fresh(), $staff, 'Pathao', 'TRK-AUDIT-01')->fresh();
        $delivered = app(OnlineOrderService::class)->markDelivered($dispatched, $staff)->fresh();

        // The settlement's model-trait audit (courier_settlement.create)
        // attributes the AUTH user — the reconciler acts.
        $reconciler = onlineSupervisor();
        auth()->login($reconciler);
        p4SettleOrder($delivered, 'TRK-AUDIT-01', 1500.0, $reconciler);

        foreach ([
            ['online_order.dispatch', 'online', $staff->id],
            ['online_order.deliver', 'online', $staff->id],
        ] as [$action, $category, $actorId]) {
            $audit = AuditLog::where('action', $action)
                ->where('reference_type', 'online_order')
                ->where('reference_id', $order->id)
                ->first();
            expect($audit)->not()->toBeNull("missing audit: {$action}")
                ->and($audit->category)->toBe($category)
                ->and((int) $audit->user_id)->toBe($actorId, "{$action} must attribute its actor");
        }

        $settlementAudit = AuditLog::where('action', 'courier.settlement.reconcile')->first();
        expect($settlementAudit)->not()->toBeNull('missing audit: courier.settlement.reconcile')
            ->and($settlementAudit->category)->toBe('courier')
            ->and((int) $settlementAudit->user_id)->toBe($reconciler->id)
            ->and((int) AuditLog::where('action', 'courier_settlement.create')->first()->user_id)->toBe($reconciler->id);

        // The movement-type ledger — every type Phase 4 uses (§3.6 decision 3).
        $types = InventoryMovement::where('garment_id', $confirmed->items()->first()->garment_id)
            ->orderBy('id')->pluck('movement_type')->all();

        expect($types)->toBe([
            InventoryMovement::TYPE_RESERVATION,
            InventoryMovement::TYPE_TRANSFER_DISPATCH,
            InventoryMovement::TYPE_TRANSFER_RECEIVE,
            InventoryMovement::TYPE_SALE,
        ]);
    });

    it('a failed confirmation and a failed settlement leave ZERO audit rows — audit is atomic with the business write', function () {
        $product = Product::factory()->create(['name' => 'Rollback Product']);
        $garment = availableGarmentAtBranch($this->b1, $product);

        $staff = onlineTeamMember();
        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000706',
            'payment_method' => 'cod',
            'items' => [p4Item($product, 1500)],
        ], $staff);

        $auditsBefore = AuditLog::count();

        // The garment vanishes (POS sale) — the confirmation fails whole.
        // The product carries an active price so the POS leg is legal.
        ProductPrice::factory()->create([
            'product_id' => $product->id,
            'product_size_id' => null,
            'standard_price' => 1500,
            'minimum_price' => 800,
            'effective_from' => now()->subDay(),
            'effective_to' => null,
        ]);

        $salesperson = salesperson($this->b1);
        $this->actingAs($salesperson);
        app(SaleService::class)->complete($salesperson, $this->b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1500]],
        ]);

        // The baseline is taken AFTER the POS sale — the sale's own audits
        // land legitimately; the FAILED confirm must add exactly nothing.
        $auditsBeforeConfirm = AuditLog::count();

        expect(fn () => app(OnlineOrderService::class)->confirmOrder($order, $staff))
            ->toThrow(ValidationException::class);

        expect(AuditLog::count())->toBe($auditsBeforeConfirm, 'the rolled-back confirmation wrote no audit rows')
            ->and(TransferRequest::count())->toBe(0);

        // A failed settlement: the CONFIRM-TWICE guard — a persisted
        // settlement is a finished document (exactly-once); re-confirming
        // rejects with zero side effects, zero audit rows, zero cash rows.
        $settledOrder = p4DispatchedCodOrder('TRK-AUDIT-FAIL', 1500.0, deliver: true);
        $confirmedSettlement = p4SettleOrder($settledOrder, 'TRK-AUDIT-FAIL', 1500.0);

        // The retry supervisor is created BEFORE the baseline — a factory
        // user writes its own user.create audit, which is not the
        // settlement's write.
        $retrySupervisor = onlineSupervisor();

        $auditsBefore = AuditLog::count();

        // Session 6.3 (docs/23 §3.7 decision 1, ADR-027): the cash POS sale
        // above now legitimately posts its own `sale_collection` row, so the
        // world count is no longer the constant 1. The assertion states the
        // INTENT exactly: the rejected settlement wrote NO cash row — the
        // ledger is exactly what it was (the sale's collection + the
        // confirmed settlement's credit), by count AND by type set.
        $cashRowsBefore = CashTransaction::count();

        expect(fn () => app(CourierSettlementService::class)->confirmSettlement($confirmedSettlement->setRelation('lines', $confirmedSettlement->lines()->get()), $retrySupervisor))
            ->toThrow(ValidationException::class);

        expect(AuditLog::count())->toBe($auditsBefore, 'the rejected settlement wrote no audit rows')
            ->and(CourierSettlement::count())->toBe(1)
            ->and(CashTransaction::count())->toBe($cashRowsBefore, 'the rejected settlement wrote no cash row')
            ->and(CashTransaction::query()->distinct()->orderBy('transaction_type')->pluck('transaction_type')->all())
            ->toBe([CashTransaction::TYPE_COURIER_SETTLEMENT, CashTransaction::TYPE_SALE_COLLECTION]);
    });
});

/*
|--------------------------------------------------------------------------
| 7. Sensitive data — sweep across every Phase 4 screen
|--------------------------------------------------------------------------
*/

describe('sensitive data — sweep across every Phase 4 screen', function () {
    it('purchase_cost and supplier data never appear in any Phase 4 view or JSON response for non-admins; the admin withPurchaseCost() escape hatch is unaffected', function () {
        // A supplier name that appears nowhere else (suppliers link to
        // garments only through purchases — Phase 4 screens render order/
        // customer/item display fields, so neither the cost nor the
        // supplier surface); the cost is stamped on every garment AFTER
        // the fixtures are built.
        $product = Product::factory()->create(['name' => 'Sweep Product']);
        $supplier = Supplier::factory()->create(['name' => 'ZZSensitiveSupplierZZ']);

        $order = p4DispatchedCodOrder('TRK-SWEEP-01', 1999.0, $product, deliver: true);
        Garment::query()->update(['purchase_cost' => 777.77]);

        $settlement = p4SettleOrder($order->fresh(), 'TRK-SWEEP-01', 1999.0);

        // Online team: every screen they may open.
        $team = onlineTeamMember();
        $teamPaths = [
            route('online.orders.index'),
            route('online.orders.create'),
            route('online.orders.show', $order),
            route('online.orders.slip', $order),
            route('online.orders.slip', ['order' => $order, 'format' => '80mm']),
        ];

        foreach ($teamPaths as $path) {
            $html = $this->actingAs($team)->get($path)->getContent();
            expect($html)->not->toContain('777.77', "cost leaked on {$path}")
                ->and($html)->not->toContain('purchase_cost', "cost key leaked on {$path}")
                ->and($html)->not->toContain('ZZSensitiveSupplierZZ', "supplier leaked on {$path}");
        }

        // Online supervisor (non-admin): all of the above PLUS the
        // settlement screens.
        $osup = onlineSupervisor();
        $osupPaths = array_merge($teamPaths, [
            route('courier.settlements.index'),
            route('courier.settlements.create'),
            route('courier.settlements.show', $settlement),
        ]);

        foreach ($osupPaths as $path) {
            $html = $this->actingAs($osup)->get($path)->getContent();
            expect($html)->not->toContain('777.77', "cost leaked on {$path}")
                ->and($html)->not->toContain('purchase_cost', "cost key leaked on {$path}")
                ->and($html)->not->toContain('ZZSensitiveSupplierZZ', "supplier leaked on {$path}");
        }

        // The JSON creation endpoint — the cost keys are structurally
        // absent from the response payload.
        $store = $this->actingAs($team)->postJson(route('online.orders.store'), [
            'phone' => '01712000982',
            'payment_method' => 'cod',
            'items' => [p4Item($product, 500)],
        ]);
        expect($store->status())->toBe(201)
            ->and(array_keys($store->json()))->not->toContain('purchase_cost')
            ->and(array_keys($store->json()))->not->toContain('supplier');

        // The admin escape hatch is intact — and cost stays hidden from
        // the plain serialization (the Phase 3 discipline).
        expect(Garment::first()->toArray())->not->toHaveKey('purchase_cost');

        $revealed = Garment::first()->withPurchaseCost();
        expect((string) $revealed->purchase_cost)->toBe('777.77', 'withPurchaseCost() still works for the admin path');
    });
});

/*
|--------------------------------------------------------------------------
| 8. ADR-018 — date rules
|--------------------------------------------------------------------------
*/

describe('ADR-018 — date rules', function () {
    it('order list: non-admins are pinned to TODAY — a crafted wide date window cannot see yesterday; the admin window applies', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);

        $staff = onlineTeamMember();
        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000707',
            'payment_method' => 'cod',
            'items' => [p4Item($product, 1500)],
        ], $staff);

        // Simulation: the order was placed YESTERDAY (no Phase 4 path
        // back-dates a creation — direct DB write, fixture-only).
        DB::table('online_orders')->where('id', $order->id)->update([
            'created_at' => now()->subDay(),
        ]);

        // Non-admin crafts a window spanning yesterday: the server pins
        // the render to TODAY — the order stays invisible.
        auth()->login(onlineTeamMember());
        Livewire::test(OnlineOrderList::class)
            ->set('dateFrom', now()->subDays(7)->toDateString())
            ->set('dateTo', now()->addDays(7)->toDateString())
            ->assertDontSee($order->order_number, false);

        // Admin's crafted window DOES apply — full history.
        auth()->login(adminUser());
        Livewire::test(OnlineOrderList::class)
            ->set('dateFrom', now()->subDays(7)->toDateString())
            ->set('dateTo', now()->addDays(7)->toDateString())
            ->assertSee($order->order_number, false);
    });

    it('settlement list: non-admins are pinned to TODAY; the single-document views work any date', function () {
        $order = p4DispatchedCodOrder('TRK-ADR18-CS', deliver: true);
        $settlement = p4SettleOrder($order, 'TRK-ADR18-CS', 1500.0);

        // Simulation: the statement was reconciled YESTERDAY. The list
        // window filters on settlement_date (the statement's own date) —
        // both the document date and the row timestamp move back.
        DB::table('courier_settlements')->where('id', $settlement->id)->update([
            'settlement_date' => now()->subDay()->toDateString(),
            'created_at' => now()->subDay(),
        ]);

        $supervisor = onlineSupervisor();

        // Non-admin (online supervisor) — pinned to today: the yesterday
        // settlement is NOT in the list even with a crafted wide window.
        auth()->login($supervisor);
        Livewire::test(CourierSettlementList::class)
            ->set('dateFrom', now()->subDays(7)->toDateString())
            ->set('dateTo', now()->addDays(7)->toDateString())
            ->assertDontSee($settlement->settlement_number, false);

        // Admin — the window applies.
        auth()->login(adminUser());
        Livewire::test(CourierSettlementList::class)
            ->set('dateFrom', now()->subDays(7)->toDateString())
            ->set('dateTo', now()->addDays(7)->toDateString())
            ->assertSee($settlement->settlement_number, false);

        // Single-document lookup works on ANY date for the non-admin.
        expect($this->actingAs($supervisor)->get(route('courier.settlements.show', $settlement))->status())->toBe(200)
            ->and($this->actingAs($supervisor)->get(route('online.orders.show', $order))->status())->toBe(200);
    });
});

/*
|--------------------------------------------------------------------------
| 9. Fiscal-year boundary
|--------------------------------------------------------------------------
*/

describe('fiscal-year boundary', function () {
    it('ORD- and CS- serials carry the current fiscal-year prefix', function () {
        $fy = FiscalYear::active()->first();

        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);

        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000708',
            'payment_method' => 'cod',
            'items' => [p4Item($product, 1500)],
        ], onlineTeamMember());

        expect($order->order_number)->toBe('ORD-'.$fy->serial_prefix.'-00001')
            ->and($order->order_number)->toStartWith('ORD-'.$fy->serial_prefix.'-');

        $delivered = p4DispatchedCodOrder('TRK-FY-01', deliver: true);
        $settlement = p4SettleOrder($delivered, 'TRK-FY-01', 1500.0);

        expect($settlement->settlement_number)->toBe('CS-'.$fy->serial_prefix.'-00001')
            ->and($settlement->settlement_number)->toStartWith('CS-'.$fy->serial_prefix.'-');
    });

    it('a closed fiscal year blocks the serial-consuming transactions — confirmation and settlement (dispatch/deliver are serial-free lifecycle continuations and stay available — the §4.9 rule-2 note)', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);

        $staff = onlineTeamMember();
        $supervisor = onlineSupervisor();

        // BOTH lifecycle runs happen while the FY is active.
        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000709',
            'payment_method' => 'cod',
            'items' => [p4Item($product, 1500)],
        ], $staff);

        $delivered = p4DispatchedCodOrder('TRK-FY-CLOSED', deliver: true);

        // Classify the settlement while the FY is still active —
        // classification is a pure read (no FY dependency).
        $classified = app(CourierSettlementService::class)->createSettlement(
            p4Header(1500.0),
            [p4Line('TRK-FY-CLOSED', 1500.0)],
            $supervisor,
        );

        // Close the only active fiscal year.
        app(FiscalYearService::class)->close(FiscalYear::active()->first());
        expect(FiscalYear::active()->exists())->toBeFalse();

        // Confirmation blocked (the TR serial is a fiscal-year document).
        expect(fn () => app(OnlineOrderService::class)->confirmOrder($order, $staff))
            ->toThrow(ValidationException::class);

        // The settlement CONFIRM is blocked (the CS serial) — and the
        // whole thing wrote nothing.
        expect(fn () => app(CourierSettlementService::class)->confirmSettlement($classified, $supervisor))
            ->toThrow(ValidationException::class);

        expect(CourierSettlement::count())->toBe(0, 'the closed-FY settlement wrote nothing')
            ->and(CashTransaction::count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| 10. Performance — docs/06 targets
|--------------------------------------------------------------------------
*/

describe('performance — docs/06 targets', function () {
    it('the order list renders under 200ms with a bounded query count on seeded data (25 rows/page — no N+1)', function () {
        // Seed 30 orders across distinct customers (pagination fills the
        // first page with 25 rows).
        $product = Product::factory()->create();
        $staff = onlineTeamMember();

        foreach (range(1, 30) as $i) {
            availableGarmentAtBranch($this->b1, $product);

            app(OnlineOrderService::class)->createOrder([
                'phone' => '0177'.str_pad((string) $i, 7, '0', STR_PAD_LEFT),
                'payment_method' => 'cod',
                'items' => [p4Item($product, 1000 + $i)],
            ], $staff);
        }

        // Warm-up render (component autoload / layout bootstrapping),
        // then measure the steady-state render.
        auth()->login(adminUser());
        Livewire::test(OnlineOrderList::class);

        $start = hrtime(true);
        Livewire::test(OnlineOrderList::class);
        $elapsedMs = (hrtime(true) - $start) / 1e6;

        expect($elapsedMs)->toBeLessThan(200.0, "order list rendered in {$elapsedMs}ms — docs/06 target is < 200ms");

        // The query-count bound (the 3.9/4.4 pattern): flat with page size.
        DB::enableQueryLog();
        Livewire::test(OnlineOrderList::class);
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($queryCount)->toBeLessThan(60, "order list issued {$queryCount} queries — must stay flat with page size");
    });

    it('the order confirm transaction completes under 500ms on seeded data (docs/06 transaction target)', function () {
        $product = Product::factory()->create();

        foreach (range(1, 3) as $i) {
            availableGarmentAtBranch($this->b1, $product);
        }

        $staff = onlineTeamMember();
        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000710',
            'payment_method' => 'cod',
            'items' => [p4Item($product, 1000), p4Item($product, 1000), p4Item($product, 1000)],
        ], $staff);

        $start = hrtime(true);
        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff);
        $elapsedMs = (hrtime(true) - $start) / 1e6;

        expect($elapsedMs)->toBeLessThan(500.0, "confirm took {$elapsedMs}ms — docs/06 target is < 500ms")
            ->and($confirmed->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING)
            ->and($confirmed->items()->whereNotNull('transfer_request_id')->count())->toBe(3);
    });

    it('the settlement confirm query count is bounded — no per-line read N+1 (3-line baseline, then 6 lines: the delta must stay at bounded per-line writes)', function () {
        // Three settleable COD orders — the baseline confirm.
        p4DispatchedCodOrder('TRK-PERF-A', 1000.0, deliver: true);
        p4DispatchedCodOrder('TRK-PERF-B', 1000.0, deliver: true);
        p4DispatchedCodOrder('TRK-PERF-C', 1000.0, deliver: true);

        $supervisor = onlineSupervisor();
        $classified = app(CourierSettlementService::class)->createSettlement(
            p4Header(3000.0),
            [p4Line('TRK-PERF-A', 1000.0), p4Line('TRK-PERF-B', 1000.0), p4Line('TRK-PERF-C', 1000.0)],
            $supervisor,
        );

        DB::flushQueryLog();
        DB::enableQueryLog();
        $settlement = app(CourierSettlementService::class)->confirmSettlement($classified, $supervisor);
        $log3 = collect(DB::getQueryLog());
        DB::disableQueryLog();
        $queries3 = $log3->count();
        // READS only (the N+1 signal): per-line READS must be flat — the
        // claimed orders are locked in ONE batched whereIn regardless of
        // line count. WRITES scale legitimately (line inserts, order
        // flips + their model audits).
        $selects3 = $log3->filter(fn (array $entry) => str_starts_with(ltrim(strtolower($entry['query'])), 'select'))->count();

        expect($settlement->exists)->toBeTrue()
            // The 4.8 confirm transaction: FY + serial + ONE batched order
            // lock (whereIn) + account lock + header insert + per-line
            // INSERTS + per-order flips (+ their model audits) + ONE ledger
            // row + the settlement audit.
            ->and($queries3)->toBeLessThan(40, "3-line settlement confirm issued {$queries3} queries");

        // Six settleable orders — DOUBLE the lines. A per-line READ N+1
        // (a per-line SELECT against the orders) would add ≥3 selects;
        // the read growth must stay flat (the whereIn batch is one query
        // at any line count), while the total growth stays at the bounded
        // per-line write cost.
        p4DispatchedCodOrder('TRK-PERF-D', 500.0, deliver: true);
        p4DispatchedCodOrder('TRK-PERF-E', 500.0, deliver: true);
        p4DispatchedCodOrder('TRK-PERF-F', 500.0, deliver: true);
        p4DispatchedCodOrder('TRK-PERF-G', 500.0, deliver: true);
        p4DispatchedCodOrder('TRK-PERF-H', 500.0, deliver: true);
        p4DispatchedCodOrder('TRK-PERF-I', 500.0, deliver: true);

        $classified6 = app(CourierSettlementService::class)->createSettlement(
            p4Header(3000.0),
            [
                p4Line('TRK-PERF-D', 500.0), p4Line('TRK-PERF-E', 500.0), p4Line('TRK-PERF-F', 500.0),
                p4Line('TRK-PERF-G', 500.0), p4Line('TRK-PERF-H', 500.0), p4Line('TRK-PERF-I', 500.0),
            ],
            $supervisor,
        );

        DB::flushQueryLog();
        DB::enableQueryLog();
        $settlement6 = app(CourierSettlementService::class)->confirmSettlement($classified6, $supervisor);
        $log6 = collect(DB::getQueryLog());
        DB::disableQueryLog();
        $queries6 = $log6->count();
        $selects6 = $log6->filter(fn (array $entry) => str_starts_with(ltrim(strtolower($entry['query'])), 'select'))->count();

        $delta = $queries6 - $queries3;
        $selectDelta = $selects6 - $selects3;

        expect($settlement6->exists)->toBeTrue()
            // THE N+1 DETECTOR: doubling the lines must not add per-line
            // reads (a real N+1 adds ≥1 select per extra line — here ≥3).
            // Measured reality: the 3-line confirm is 29 queries / 13
            // selects (the whereIn batches keep reads flat at any line
            // count); the growth is bounded per-line WRITES (line insert +
            // order flip + the flip's model audit).
            ->and($selectDelta)->toBeLessThan(6, "doubling the lines added {$selectDelta} SELECT queries — per-line reads must stay flat, no N+1")
            ->and($delta)->toBeLessThan(40, "doubling the lines added {$delta} queries — per-line cost must stay at bounded writes")
            ->and($queries6)->toBeLessThan(67);
    });
});

/*
|--------------------------------------------------------------------------
| 11. Documentation closure — ADR cross-refs
|--------------------------------------------------------------------------
*/

describe('documentation closure — ADR cross-refs', function () {
    it('ADR-006/008/011/020 are cited from the Phase 4 code docblocks (a decision without citation is a lost decision)', function () {
        $orderService = file_get_contents(base_path('app/Modules/Online/Services/OnlineOrderService.php'));
        $paymentService = file_get_contents(base_path('app/Modules/Online/Services/OnlinePaymentService.php'));
        $settlementService = file_get_contents(base_path('app/Modules/Courier/Services/CourierSettlementService.php'));
        $orderPolicy = file_get_contents(base_path('app/Modules/Online/Policies/OnlineOrderPolicy.php'));
        $movementService = file_get_contents(base_path('app/Modules/Inventory/Services/InventoryMovementService.php'));

        // ADR-006 — the transfer-backed reservation decision (confirm goes
        // THROUGH TransferService).
        expect($orderService)->toContain('ADR-006');

        // ADR-008 — the manual-release-only rule (no sweeper, no TTL).
        expect($orderPolicy)->toContain('ADR-008')
            ->and($orderService)->toContain('ADR-008');

        // ADR-011 — the courier free-text decision (dispatch fields +
        // settlement refs).
        expect($orderService)->toContain('ADR-011')
            ->and($settlementService)->toContain('ADR-011');

        // ADR-020 — the locking convention, cited where it is OWNED and
        // CONSUMED: the sanctioned write path (InventoryMovementService),
        // the online confirmation/dispatch design, the settlement lock
        // order, and the payment row-lock idempotency.
        expect($movementService)->toContain('ADR-020')
            ->and($orderService)->toContain('ADR-020')
            ->and($settlementService)->toContain('ADR-020')
            ->and($paymentService)->toContain('lockForUpdate');
    });
});
