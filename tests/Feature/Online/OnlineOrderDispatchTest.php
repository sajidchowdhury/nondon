<?php

/*
|--------------------------------------------------------------------------
| Session 4.6 — Online Orders: Courier Dispatch, Delivery Confirmation &
| Cancel-After-Dispatch (WF-9)
|--------------------------------------------------------------------------
|
| Every acceptance criterion of docs/17 §4.6 gets a named test here:
|
|  - DISPATCH: the garments leave the stock world through the ONE
|    sanctioned path — `sale` movements with reference_type
|    'online_order' (no new movement type, §3.6 decision 3), items and
|    order move per the state machine, the projection agrees, the audit
|    is written inside the transaction with explicit actor attribution,
|    and OnlineOrderDispatched fires exactly once AFTER the commit;
|  - PAYMENT PRECONDITION MATRIX: unpaid advance dispatch REJECTED (the
|    named rule — protects the revenue-recognition + COD-reconciliation
|    invariant); COD dispatches from cod_pending OR unpaid (the 4.7
|    markCodPending-at-confirmation reality, documented rule-2
|    amendment); payment status NEVER auto-derives at dispatch or
|    delivery (the 4.7 independence contract);
|  - DELIVERY: courier_dispatched → delivered + delivered_at, items
|    mirror, COD stays cod_pending (settlement is WF-16/4.8), advance
|    stays advance_received;
|  - CANCEL-AFTER-DISPATCH (the Phase 5 boundary): advance ⇒
|    refund_pending, cod ⇒ cancelled; garments STAY sold (zero garment
|    mutation, zero movements), items keep courier_dispatched, payment
|    status untouched; delivered orders are NOT cancellable;
|  - ATOMICITY: a raced dispatch (garment no longer available at the
|    online channel) fails with the named item and rolls back
|    completely — zero sold-by-dispatch garments, zero item changes;
|  - SLIP: both formats render (order/customer/items/total/COD-collect
|    line/courier/signature), NO tax/VAT line (ADR-010) and no purchase
|    cost, post-dispatch states only, reprint allowed;
|  - PERMISSIONS: online_team/supervisor/admin (the §3.5 "Dispatch to
|    courier" row) 200; branch roles 403 — service AND slip route.
|
| Fixtures: orders are driven to `transfers_received` through the REAL
| service path only (create → confirm → approve → dispatch → receive —
| the 4.1-4.5 services; no fixture status writes except the documented
| legacy-payment-status presets). From Session 4.7 onward a COD order
| arrives from confirmation ALREADY cod_pending (markCodPending at
| confirmation — Appendix B-3) and an advance order is paid through the
| REAL OnlinePaymentService::recordAdvance path (advancePaidOrder below —
| the 4.6 "simulated 4.7 pre-set" is retired with 4.7's delivery);
| presetPaymentStatus('unpaid') remains ONLY for the documented legacy
| premise (orders confirmed before 4.7 started maintaining cod_pending
| — the dispatch precondition must keep accepting them).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Online\Events\OnlineOrderDispatched;
use App\Modules\Online\Http\Livewire\Orders\OnlineOrderView;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Online\Services\OnlinePaymentService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->onlineBranch = Branch::where('is_online_channel', true)->first();
    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
});

/*
|--------------------------------------------------------------------------
| Helpers (plain functions — never reference $this)
|--------------------------------------------------------------------------
*/

/**
 * Drive an order to `transfers_received` through the REAL Phase 4
 * service path: create (COD or advance) → confirm (auto-selection over
 * the fixtures' garments) → approve + dispatch every item's transfer →
 * receive at the online channel (admin — the permission reality the 4.5
 * sync operates under). One garment is created per item at the source
 * branch (one item = one garment, §3.6 decision 8).
 *
 * The order arrives with payment_status 'unpaid' — dispatch tests apply
 * the documented payment pre-set where the scenario needs it (simulating
 * what Session 4.7 establishes: cod_pending at confirmation — Appendix
 * B-3; advance_received via recordAdvance).
 *
 * @return array{order: OnlineOrder, items: Collection<int, OnlineOrderItem>, garments: Collection<int, Garment>}
 */
function dispatchReadyOrder(Branch $sourceBranch, Product $product, int $unitCount, string $paymentMethod, float $unitPrice = 1500.0): array
{
    foreach (range(1, $unitCount) as $i) {
        availableGarmentAtBranch($sourceBranch, $product);
    }

    $staff = onlineTeamMember();

    $items = [];

    for ($i = 0; $i < $unitCount; $i++) {
        $items[] = ['product_id' => $product->id, 'final_price' => $unitPrice];
    }

    $order = app(OnlineOrderService::class)->createOrder([
        'phone' => '01712000061',
        'customer_name' => 'Dispatch Test Customer',
        'customer_address' => 'House 12, Road 3, Dhanmondi, Dhaka',
        'payment_method' => $paymentMethod,
        'items' => $items,
    ], $staff);

    $order = app(OnlineOrderService::class)->confirmOrder($order, $staff);

    // The full transfer lifecycle per item (the 4.5 path).
    $sourceSupervisor = supervisor($sourceBranch);

    foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
        $transfer = TransferRequest::findOrFail($item->transfer_request_id);
        app(TransferService::class)->approve($transfer, $sourceSupervisor);
        app(TransferService::class)->dispatch($transfer->fresh(), $sourceSupervisor);
    }

    $receiver = adminUser();
    auth()->login($receiver);

    foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
        $transfer = TransferRequest::findOrFail($item->transfer_request_id);
        app(TransferService::class)->receive($transfer->fresh(), $receiver, [$item->garment_id]);
    }

    $fresh = $order->fresh();
    expect($fresh->status)->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED, 'fixture precondition — the 4.5 gate fired');

    $freshItems = $fresh->items()->orderBy('id')->get();

    return [
        'order' => $fresh,
        'items' => $freshItems,
        'garments' => $freshItems->map(fn ($item) => Garment::findOrFail($item->garment_id)),
    ];
}

/**
 * Apply the documented legacy payment-status pre-set. From Session 4.7
 * onward this is used ONLY for the legacy-unpaid-COD premise (orders
 * confirmed before 4.7 started establishing cod_pending at confirmation —
 * the dispatch precondition keeps accepting them); the advance_received
 * simulation is RETIRED — advance orders are paid through the REAL
 * recordAdvance path (advancePaidOrder below).
 */
function presetPaymentStatus(OnlineOrder $order, string $paymentStatus): OnlineOrder
{
    $order->forceFill(['payment_status' => $paymentStatus])->save();

    return $order->fresh();
}

/**
 * Pay an advance order through the REAL Session 4.7 service path (the
 * full advance: rule 22 fixed the amount at creation; this records the
 * evidence + flips the status — exactly what the pre-4.7 presets
 * simulated). The actor is an online supervisor (the §3.5 payment row).
 */
function advancePaidOrder(OnlineOrder $order, string $reference = 'TRX-DISPATCH-1'): OnlineOrder
{
    return app(OnlinePaymentService::class)->recordAdvance($order, onlineSupervisor(), 'bkash', $reference);
}

/*
|--------------------------------------------------------------------------
| Dispatch — the sanctioned sale path (WF-9 step 4)
|--------------------------------------------------------------------------
*/

describe('dispatch — the sanctioned sale path', function () {
    it('marks every garment sold through record(): sale movements with reference_type online_order, projection agrees, items and order move per the state machine', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 2, 'cod');
        $order = presetPaymentStatus($fixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);
        $garments = $fixture['garments'];
        $actor = onlineSupervisor();

        $dispatched = app(OnlineOrderService::class)->dispatchToCourier($order, $actor, 'Pathao', 'PTH-998877');

        // Garments: sold, at the online channel (a sale does not move).
        foreach ($garments as $garment) {
            $fresh = Garment::find($garment->id);
            expect($fresh->current_status)->toBe(Garment::STATUS_SOLD)
                ->and((int) $fresh->current_branch_id)->toBe((int) $this->onlineBranch->id);

            // The projection agrees (the three-way spot-check).
            expect(GarmentCurrentStock::find($garment->id)->current_status)->toBe(Garment::STATUS_SOLD);

            // The ledger: a standard `sale` movement — the SAME type POS
            // uses, no new movement type (§3.6 decision 3) — referencing
            // the order (WF-9 reference convention).
            $movement = InventoryMovement::where('garment_id', $garment->id)
                ->where('movement_type', InventoryMovement::TYPE_SALE)
                ->first();
            expect($movement)->not()->toBeNull('the dispatch wrote a sale movement')
                ->and($movement->reference_type)->toBe('online_order')
                ->and((int) $movement->reference_id)->toBe((int) $order->id)
                ->and($movement->from_status)->toBe(Garment::STATUS_AVAILABLE)
                ->and($movement->to_status)->toBe(Garment::STATUS_SOLD)
                ->and((int) $movement->performed_by)->toBe($actor->id, 'explicit actor attribution — the 3.12.5 pattern');
        }

        // Items: received_at_online → courier_dispatched.
        $dispatched->items()->orderBy('id')->get()->each(
            fn ($item) => expect($item->status)->toBe(OnlineOrderItem::STATUS_COURIER_DISPATCHED)
        );

        // Order: courier_dispatched + the ADR-011 free-text fields + timestamp.
        expect($dispatched->status)->toBe(OnlineOrder::STATUS_COURIER_DISPATCHED)
            ->and($dispatched->courier_name)->toBe('Pathao')
            ->and($dispatched->courier_tracking_number)->toBe('PTH-998877')
            ->and($dispatched->courier_dispatched_at)->not()->toBeNull();
    });

    it('audits online_order.dispatch inside the transaction with the actor + courier payload, and fires OnlineOrderDispatched exactly once AFTER the commit', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 1, 'cod');
        $order = presetPaymentStatus($fixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);
        $actor = onlineTeamMember();

        Event::fake([OnlineOrderDispatched::class]);

        app(OnlineOrderService::class)->dispatchToCourier($order, $actor, 'RedX', 'RX-001');

        // The dispatch audit — explicit actor attribution.
        $audit = AuditLog::where('action', 'online_order.dispatch')
            ->where('reference_type', 'online_order')
            ->where('reference_id', $order->id)
            ->first();
        expect($audit)->not()->toBeNull('the dispatch is audited')
            ->and((int) $audit->user_id)->toBe($actor->id)
            ->and($audit->previous_values['status'])->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED)
            ->and($audit->new_values['status'])->toBe(OnlineOrder::STATUS_COURIER_DISPATCHED)
            ->and($audit->new_values['courier_name'])->toBe('RedX')
            ->and($audit->new_values['courier_tracking_number'])->toBe('RX-001')
            ->and($audit->new_values['garments_sold'])->toBe(1);

        // The domain event — exactly once (no re-fired or duplicated event).
        Event::assertDispatched(OnlineOrderDispatched::class, 1);
        Event::assertDispatched(OnlineOrderDispatched::class, fn ($e) => $e->orderId === $order->id
            && $e->itemCount === 1
            && $e->courierName === 'RedX');
    });

    it('an unpaid COD order dispatches (the documented LEGACY premise — orders confirmed before 4.7) and its payment status stays unpaid — never auto-derived', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 1, 'cod');
        $order = $fixture['order'];

        // From 4.7 onward a confirmed COD order arrives cod_pending
        // (markCodPending at confirmation — Appendix B-3); the unpaid
        // premise is the LEGACY reality (rows confirmed before 4.7),
        // which the dispatch precondition must keep accepting.
        expect($order->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING);
        $order = presetPaymentStatus($order, OnlineOrder::PAYMENT_STATUS_UNPAID);

        $dispatched = app(OnlineOrderService::class)->dispatchToCourier($order, onlineSupervisor(), 'Sundarban', 'SB-555');

        expect($dispatched->status)->toBe(OnlineOrder::STATUS_COURIER_DISPATCHED)
            ->and($dispatched->payment_status)->toBe(
                OnlineOrder::PAYMENT_STATUS_UNPAID,
                'dispatch never auto-derives payment status — the 4.7 independence contract'
            );
    });

    it('a COD dispatch from cod_pending keeps cod_pending (WF-9: payment status remains) — the 4.7 matrix contract', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 1, 'cod');
        $order = presetPaymentStatus($fixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);

        $dispatched = app(OnlineOrderService::class)->dispatchToCourier($order, onlineSupervisor(), 'Pathao', 'PTH-1');

        expect($dispatched->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING);
    });

    it('REJECTS an unpaid ADVANCE order with the named rule and zero side effects — protects the revenue-recognition + COD-reconciliation invariant', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 2, 'advance');
        $order = $fixture['order'];
        $garments = $fixture['garments'];
        $itemsBefore = $order->fresh()->items()->orderBy('id')->get()->pluck('status')->implode('|');

        // Advance orders start unpaid — the recording service is 4.7.
        expect($order->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_UNPAID);

        try {
            app(OnlineOrderService::class)->dispatchToCourier($order, onlineSupervisor(), 'Pathao', 'PTH-X');
            $this->fail('an unpaid advance order must not dispatch');
        } catch (ValidationException $e) {
            expect($e->errors()['payment'][0])->toContain('advance payment is recorded');
        }

        // ZERO side effects: no garment sold, no item moved, no order
        // change, no dispatch audit.
        $order->fresh()->items()->orderBy('id')->get()->each(
            fn ($item) => expect($item->status)->toBe(OnlineOrderItem::STATUS_RECEIVED_AT_ONLINE)
        );
        expect($order->fresh()->items()->orderBy('id')->get()->pluck('status')->implode('|'))->toBe($itemsBefore);
        foreach ($garments as $garment) {
            expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_AVAILABLE);
            expect(InventoryMovement::where('garment_id', $garment->id)->where('movement_type', 'sale')->count())->toBe(0);
        }
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED)
            ->and($order->fresh()->courier_name)->toBeNull()
            ->and(AuditLog::where('action', 'online_order.dispatch')->count())->toBe(0);
    });

    it('an advance order dispatches from advance_received and keeps advance_received (the REAL 4.7 recordAdvance path)', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 1, 'advance');
        $order = advancePaidOrder($fixture['order'], 'TRX-ADV-KEEP');

        $dispatched = app(OnlineOrderService::class)->dispatchToCourier($order, onlineSupervisor(), 'RedX', 'RX-9');

        expect($dispatched->status)->toBe(OnlineOrder::STATUS_COURIER_DISPATCHED)
            ->and($dispatched->payment_status)->toBe(
                OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED,
                'the advance payment is already recorded — dispatch leaves it alone'
            );
    });

    it('validates the ADR-011 free-text fields: both mandatory, 100 chars max, trimmed', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 1, 'cod');
        $order = presetPaymentStatus($fixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);

        // Missing courier name.
        try {
            app(OnlineOrderService::class)->dispatchToCourier($order, onlineSupervisor(), '   ', 'TRK-1');
            $this->fail('missing courier name must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['courier_name'][0])->toContain('courier name is mandatory');
        }

        // Missing tracking number.
        try {
            app(OnlineOrderService::class)->dispatchToCourier($order, onlineSupervisor(), 'Pathao', '');
            $this->fail('missing tracking number must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['courier_tracking_number'][0])->toContain('tracking number is mandatory');
        }

        // Over-length (101 chars).
        try {
            app(OnlineOrderService::class)->dispatchToCourier($order, onlineSupervisor(), str_repeat('X', 101), 'TRK-1');
            $this->fail('over-length courier name must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['courier_name'][0])->toContain('100 characters or fewer');
        }

        try {
            app(OnlineOrderService::class)->dispatchToCourier($order, onlineSupervisor(), 'Pathao', str_repeat('Y', 101));
            $this->fail('over-length tracking must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['courier_tracking_number'][0])->toContain('100 characters or fewer');
        }

        // Zero side effects from every rejected attempt.
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED)
            ->and(AuditLog::where('action', 'online_order.dispatch')->count())->toBe(0);

        // Trim: values are stored trimmed (dispatch succeeds after the
        // rejections above — the state was never consumed).
        $dispatched = app(OnlineOrderService::class)->dispatchToCourier($order, onlineSupervisor(), '  Pathao  ', '  TRK-TRIM-9  ');
        expect($dispatched->courier_name)->toBe('Pathao')
            ->and($dispatched->courier_tracking_number)->toBe('TRK-TRIM-9');
    });

    it('blocks a double dispatch and any dispatch from a wrong state — the state machine is one-way', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 1, 'cod');
        $order = presetPaymentStatus($fixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);

        $service = app(OnlineOrderService::class);

        $dispatched = $service->dispatchToCourier($order, onlineSupervisor(), 'Pathao', 'PTH-1');
        expect($dispatched->status)->toBe(OnlineOrder::STATUS_COURIER_DISPATCHED);

        // Double dispatch — named rejection, zero new movements.
        try {
            $service->dispatchToCourier($dispatched, onlineSupervisor(), 'Pathao', 'PTH-1');
            $this->fail('a second dispatch must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['status'][0])->toContain('transfers_received');
        }

        expect(InventoryMovement::where('movement_type', 'sale')->count())->toBe(1, 'exactly one sale movement — no double sale')
            ->and(AuditLog::where('action', 'online_order.dispatch')->count())->toBe(1);

        // Wrong states are rejected with the rule named.
        $pendingProduct = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $pendingProduct);
        $pendingOrder = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000099',
            'payment_method' => 'cod',
            'items' => [['product_id' => $pendingProduct->id, 'final_price' => 1000]],
        ], onlineTeamMember());

        try {
            $service->dispatchToCourier($pendingOrder, onlineSupervisor(), 'Pathao', 'PTH-2');
            $this->fail('a pending_confirmation order must not dispatch');
        } catch (ValidationException $e) {
            expect($e->errors()['status'][0])->toContain('transfers_received');
        }
    });
});

/*
|--------------------------------------------------------------------------
| Delivery confirmation (WF-9)
|--------------------------------------------------------------------------
*/

describe('delivery confirmation', function () {
    it('moves courier_dispatched → delivered with delivered_at, mirrors the items, and audits online_order.deliver', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 2, 'cod');
        $order = presetPaymentStatus($fixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);
        $actor = onlineTeamMember();

        $service = app(OnlineOrderService::class);
        $dispatched = $service->dispatchToCourier($order, onlineSupervisor(), 'Pathao', 'PTH-77');
        $delivered = $service->markDelivered($dispatched, $actor);

        expect($delivered->status)->toBe(OnlineOrder::STATUS_DELIVERED)
            ->and($delivered->delivered_at)->not()->toBeNull();

        $delivered->items()->get()->each(
            fn ($item) => expect($item->status)->toBe(OnlineOrderItem::STATUS_DELIVERED, 'items mirror the delivery')
        );

        $audit = AuditLog::where('action', 'online_order.deliver')
            ->where('reference_id', $order->id)
            ->first();
        expect($audit)->not()->toBeNull()
            ->and((int) $audit->user_id)->toBe($actor->id)
            ->and($audit->previous_values['status'])->toBe(OnlineOrder::STATUS_COURIER_DISPATCHED)
            ->and($audit->new_values['status'])->toBe(OnlineOrder::STATUS_DELIVERED);
    });

    it('delivery NEVER touches payment status — COD stays cod_pending, advance stays advance_received (the 4.7 independence matrix)', function () {
        $product = Product::factory()->create();

        // COD path.
        $codFixture = dispatchReadyOrder($this->b1, $product, 1, 'cod');
        $codOrder = presetPaymentStatus($codFixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);
        $service = app(OnlineOrderService::class);
        $deliveredCod = $service->markDelivered(
            $service->dispatchToCourier($codOrder, onlineSupervisor(), 'Pathao', 'PTH-COD'),
            onlineTeamMember(),
        );
        expect($deliveredCod->payment_status)->toBe(
            OnlineOrder::PAYMENT_STATUS_COD_PENDING,
            'COD settlement is WF-16 / Session 4.8 — delivery does not touch it'
        );

        // Advance path (a second product keeps the fixtures independent).
        $product2 = Product::factory()->create();
        $advanceFixture = dispatchReadyOrder($this->b2, $product2, 1, 'advance');
        $advanceOrder = advancePaidOrder($advanceFixture['order'], 'TRX-DELIVER-A');
        $deliveredAdvance = $service->markDelivered(
            $service->dispatchToCourier($advanceOrder, onlineSupervisor(), 'RedX', 'RX-A'),
            onlineTeamMember(),
        );
        expect($deliveredAdvance->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED);
    });

    it('a delivered order cannot dispatch again and cannot cancel-after-dispatch (the Phase 5 pointer)', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 1, 'cod');
        $order = presetPaymentStatus($fixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);

        $service = app(OnlineOrderService::class);
        $delivered = $service->markDelivered(
            $service->dispatchToCourier($order, onlineSupervisor(), 'Pathao', 'PTH-D'),
            onlineTeamMember(),
        );

        try {
            $service->dispatchToCourier($delivered, onlineSupervisor(), 'Pathao', 'PTH-D2');
            $this->fail('a delivered order must not dispatch again');
        } catch (ValidationException $e) {
            expect($e->errors()['status'][0])->toContain('transfers_received');
        }

        try {
            $service->cancelDispatchedOrder($delivered, onlineSupervisor(), 'Too late');
            $this->fail('a delivered order must not be cancellable — returns are Phase 5');
        } catch (ValidationException $e) {
            expect($e->errors()['status'][0])->toContain('returns workflow');
        }
    });
});

/*
|--------------------------------------------------------------------------
| Cancel-after-dispatch — the Phase 5 boundary (§3.6 decision 6)
|--------------------------------------------------------------------------
*/

describe('cancel-after-dispatch — the Phase 5 boundary', function () {
    it('an ADVANCE dispatched order moves to refund_pending: garments stay sold with ZERO new movements, items keep courier_dispatched, payment status untouched, audit carries the reason', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 2, 'advance');
        $order = advancePaidOrder($fixture['order'], 'TRX-CANCEL-A');
        $garments = $fixture['garments'];

        $service = app(OnlineOrderService::class);
        $dispatched = $service->dispatchToCourier($order, onlineSupervisor(), 'RedX', 'RX-CANCEL');
        $soldMovementsBefore = InventoryMovement::where('movement_type', 'sale')->count();
        expect($soldMovementsBefore)->toBe(2);

        // The audit: canonical online_order.cancel action with the
        // transition + reason + actor.
        $actor = onlineSupervisor();
        $cancelled = $service->cancelDispatchedOrder($dispatched, $actor, 'Customer unreachable, parcel returning');

        expect($cancelled->status)->toBe(
            OnlineOrder::STATUS_REFUND_PENDING,
            'advance: the money was collected — the refund workflow (Phase 5) resolves it'
        )
            ->and($cancelled->cancellation_reason)->toBe('Customer unreachable, parcel returning')
            ->and($cancelled->payment_status)->toBe(
                OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED,
                'refunded/partially_refunded are Phase 5 transitions — Phase 4 records the order-level transition only'
            );

        // Garments stay sold — zero garment mutation, zero new movements.
        foreach ($garments as $garment) {
            expect(Garment::find($garment->id)->current_status)->toBe(
                Garment::STATUS_SOLD,
                'the WF-10 online return path routes them back in Phase 5 (@deferred)'
            );
        }
        expect(InventoryMovement::where('movement_type', 'sale')->count())->toBe($soldMovementsBefore)
            ->and(InventoryMovement::where('movement_type', 'reservation_release')->count())->toBe(0);

        // Items keep courier_dispatched (docs/03's item enum is not
        // extended — the ORDER status carries the cancellation).
        $cancelled->items()->get()->each(
            fn ($item) => expect($item->status)->toBe(OnlineOrderItem::STATUS_COURIER_DISPATCHED)
        );

        // The audit: canonical online_order.cancel action with the
        // transition + reason + actor.
        $audit = AuditLog::where('action', 'online_order.cancel')
            ->where('reference_id', $order->id)
            ->first();
        expect($audit)->not()->toBeNull()
            ->and($audit->previous_values['status'])->toBe(OnlineOrder::STATUS_COURIER_DISPATCHED)
            ->and($audit->new_values['status'])->toBe(OnlineOrder::STATUS_REFUND_PENDING)
            ->and($audit->reason)->toBe('Customer unreachable, parcel returning')
            ->and((int) $audit->user_id)->toBe($actor->id);
    });

    it('a COD dispatched order moves to cancelled: same order-level-only boundary, zero garment mutation', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 1, 'cod');
        $order = presetPaymentStatus($fixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);
        $garments = $fixture['garments'];

        $service = app(OnlineOrderService::class);
        $dispatched = $service->dispatchToCourier($order, onlineTeamMember(), 'Pathao', 'PTH-CANCEL');
        $soldMovementsBefore = InventoryMovement::where('movement_type', 'sale')->count();

        $cancelled = $service->cancelDispatchedOrder($dispatched, onlineSupervisor(), 'Customer refused the parcel');

        expect($cancelled->status)->toBe(
            OnlineOrder::STATUS_CANCELLED,
            'COD: the money was never collected — no refund pending, the parcel recall is the courier operation'
        )
            ->and($cancelled->cancellation_reason)->toBe('Customer refused the parcel')
            ->and($cancelled->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING, 'payment status untouched');

        foreach ($garments as $garment) {
            expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_SOLD);
        }
        expect(InventoryMovement::where('movement_type', 'sale')->count())->toBe($soldMovementsBefore);

        $cancelled->items()->get()->each(
            fn ($item) => expect($item->status)->toBe(OnlineOrderItem::STATUS_COURIER_DISPATCHED)
        );
    });

    it('enforces the mandatory reason and leaves zero side effects on rejection', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 1, 'cod');
        $order = presetPaymentStatus($fixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);

        $service = app(OnlineOrderService::class);
        $dispatched = $service->dispatchToCourier($order, onlineTeamMember(), 'Pathao', 'PTH-R');

        try {
            $service->cancelDispatchedOrder($dispatched, onlineSupervisor(), '   ');
            $this->fail('an empty reason must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['reason'][0])->toContain('reason is mandatory');
        }

        // Zero side effects from the rejected attempt.
        expect($dispatched->fresh()->status)->toBe(OnlineOrder::STATUS_COURIER_DISPATCHED)
            ->and(AuditLog::where('action', 'online_order.cancel')->where('reference_id', $order->id)->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Raced dispatch — atomic rollback (the 4.2 contract)
|--------------------------------------------------------------------------
*/

describe('raced dispatch — atomic rollback', function () {
    it('dispatching an order whose garment was consumed after receipt fails with the NAMED item and rolls back completely — zero sold-by-dispatch garments', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 2, 'cod');
        $order = presetPaymentStatus($fixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);
        $garments = $fixture['garments'];

        // The race: one garment is sold through the sanctioned path AFTER
        // receipt (a POS sale at the online channel — the realistic
        // competitor) and BEFORE the dispatch.
        $racedGarment = $garments[0];
        app(InventoryMovementService::class)->record($racedGarment, InventoryMovement::TYPE_SALE, [
            'performed_by' => adminUser()->id,
            'notes' => 'The competing POS sale',
        ]);
        expect(Garment::find($racedGarment->id)->current_status)->toBe(Garment::STATUS_SOLD);

        $itemsBefore = $order->fresh()->items()->orderBy('id')->get()->pluck('status')->implode('|');

        try {
            app(OnlineOrderService::class)->dispatchToCourier($order, onlineSupervisor(), 'Pathao', 'PTH-RACE');
            $this->fail('the dispatch must fail on the raced garment');
        } catch (ValidationException $e) {
            $message = $e->errors()['items'][0];
            expect($message)->toContain('no longer available')->toContain($racedGarment->barcode);
        }

        // ATOMIC rollback: the order never left transfers_received; the
        // items never moved; NO dispatch-side sale movement exists; no
        // dispatch audit row.
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED)
            ->and($order->fresh()->items()->orderBy('id')->get()->pluck('status')->implode('|'))->toBe($itemsBefore)
            ->and(InventoryMovement::where('movement_type', 'sale')->count())->toBe(1, 'only the racing sale — the dispatch wrote nothing')
            ->and(InventoryMovement::where('movement_type', 'sale')->where('reference_type', 'online_order')->count())->toBe(0)
            ->and($order->fresh()->courier_name)->toBeNull()
            ->and(AuditLog::where('action', 'online_order.dispatch')->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Permission matrix — docs/17 §3.5 row "Dispatch to courier"
|--------------------------------------------------------------------------
*/

describe('permission matrix — the WF-9 lifecycle', function () {
    it('online_team / online_supervisor / admin may dispatch, deliver and cancel-after-dispatch', function () {
        $service = app(OnlineOrderService::class);

        // Three separate ready orders — one per permitted role; the third
        // is an ADVANCE order (exercising the advance dispatch + the
        // refund_pending cancel mapping inside the same matrix).
        $ready = [];
        foreach (range(0, 1) as $i) {
            $p = Product::factory()->create();
            $ready[] = presetPaymentStatus(
                dispatchReadyOrder($this->b1, $p, 1, 'cod')['order'],
                OnlineOrder::PAYMENT_STATUS_COD_PENDING,
            );
        }

        $ready[] = advancePaidOrder(
            dispatchReadyOrder($this->b1, Product::factory()->create(), 1, 'advance')['order'],
            'TRX-MATRIX-A',
        );

        $service->dispatchToCourier($ready[0], onlineTeamMember(), 'Pathao', 'T-1');
        $service->dispatchToCourier($ready[1], onlineSupervisor(), 'RedX', 'T-2');
        $service->dispatchToCourier($ready[2], adminUser(), 'Sundarban', 'T-3');

        expect($ready[0]->fresh()->status)->toBe(OnlineOrder::STATUS_COURIER_DISPATCHED)
            ->and($ready[1]->fresh()->status)->toBe(OnlineOrder::STATUS_COURIER_DISPATCHED)
            ->and($ready[2]->fresh()->status)->toBe(OnlineOrder::STATUS_COURIER_DISPATCHED);

        // Deliver + cancel-after-dispatch: the same three roles, on the
        // dispatched orders.
        $service->markDelivered($ready[0]->fresh(), onlineTeamMember());
        expect($ready[0]->fresh()->status)->toBe(OnlineOrder::STATUS_DELIVERED);

        $service->cancelDispatchedOrder($ready[1]->fresh(), onlineSupervisor(), 'Returning — COD');
        expect($ready[1]->fresh()->status)->toBe(OnlineOrder::STATUS_CANCELLED);

        $service->cancelDispatchedOrder($ready[2]->fresh(), adminUser(), 'Returning — advance');
        expect($ready[2]->fresh()->status)->toBe(OnlineOrder::STATUS_REFUND_PENDING);
    });

    it('branch roles are refused by the policy on every WF-9 action — zero side effects', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 1, 'cod');
        $victim = presetPaymentStatus($fixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);
        $service = app(OnlineOrderService::class);

        foreach ([supervisor($this->b1), salesperson($this->b1)] as $roleUser) {
            try {
                $service->dispatchToCourier($victim, $roleUser, 'Pathao', 'T-4');
                $this->fail('branch roles must not dispatch');
            } catch (AuthorizationException $e) {
                expect($e->getMessage())->toContain('permission to dispatch');
            }

            try {
                $service->markDelivered($victim, $roleUser);
                $this->fail('branch roles must not deliver');
            } catch (AuthorizationException $e) {
                expect($e->getMessage())->toContain('permission');
            }

            try {
                $service->cancelDispatchedOrder($victim, $roleUser, 'reason');
                $this->fail('branch roles must not cancel-after-dispatch');
            } catch (AuthorizationException $e) {
                expect($e->getMessage())->toContain('permission');
            }
        }

        expect($victim->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED, 'zero side effects');
    });

    it('the slip route: 200 for the three online roles, 403 for branch roles', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 1, 'cod');
        $order = presetPaymentStatus($fixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);
        $dispatched = app(OnlineOrderService::class)->dispatchToCourier($order, onlineSupervisor(), 'Pathao Courier', 'PTH-SLIP-1');

        foreach ([
            'online_team' => onlineTeamMember(),
            'online_supervisor' => onlineSupervisor(),
            'main_branch_admin' => adminUser(),
        ] as $role => $user) {
            $this->actingAs($user)->get(route('online.orders.slip', ['order' => $dispatched, 'format' => 'a4']))
                ->assertStatus(200)
                ->assertSee($dispatched->order_number)
                ->assertSee('Pathao Courier')
                ->assertSee('PTH-SLIP-1');

            $this->actingAs($user)->get(route('online.orders.slip', ['order' => $dispatched, 'format' => '80mm']))
                ->assertStatus(200);
        }

        foreach ([supervisor($this->b1), salesperson($this->b1)] as $user) {
            $this->actingAs($user)->get(route('online.orders.slip', ['order' => $dispatched, 'format' => 'a4']))->assertForbidden();
            $this->actingAs($user)->get(route('online.orders.slip', ['order' => $dispatched, 'format' => '80mm']))->assertForbidden();
        }
    });
});

/*
|--------------------------------------------------------------------------
| Dispatch slip (deliverable 4) — content + ADR-010 + reprint
|--------------------------------------------------------------------------
*/

describe('dispatch slip — content rules (ADR-010, no cost)', function () {
    it('renders the full COD slip: order, customer, items with barcodes, total, the Collect line, courier + tracking, signature — and NO tax/VAT line', function () {
        $product = Product::factory()->create(['code' => 'SLIP-PRD', 'name' => 'Slip Product']);
        $fixture = dispatchReadyOrder($this->b1, $product, 1, 'cod', 1800.0);
        $order = presetPaymentStatus($fixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);
        $barcode = $fixture['garments'][0]->barcode;

        $dispatched = app(OnlineOrderService::class)->dispatchToCourier($order, onlineSupervisor(), 'Pathao', 'PTH-SLIP-2');

        $this->actingAs(onlineTeamMember())
            ->get(route('online.orders.slip', ['order' => $dispatched, 'format' => 'a4']))
            ->assertStatus(200)
            ->assertSee($dispatched->order_number)
            ->assertSee('01712000061')
            ->assertSee('Slip Product')
            ->assertSee($barcode)
            ->assertSee('1,800.00')
            ->assertSee('Collect Tk 1,800.00 from customer on delivery')
            ->assertSee('Pathao')
            ->assertSee('PTH-SLIP-2')
            ->assertSee('customer signature')
            // ADR-010: no tax/VAT line anywhere on the slip.
            ->assertDontSee('VAT')
            ->assertDontSee('Tax')
            // Sensitive-data rule 8: purchase cost structurally absent.
            ->assertDontSee('Purchase cost')
            ->assertDontSee('purchase_cost');
    });

    it('the ADVANCE slip has NO Collect line (nothing to collect at the door)', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 1, 'advance');
        $order = advancePaidOrder($fixture['order'], 'TRX-SLIP-A');

        $dispatched = app(OnlineOrderService::class)->dispatchToCourier($order, onlineSupervisor(), 'RedX', 'RX-SLIP-3');

        $this->actingAs(onlineTeamMember())
            ->get(route('online.orders.slip', ['order' => $dispatched, 'format' => '80mm']))
            ->assertStatus(200)
            ->assertSee($dispatched->order_number)
            ->assertSee('RedX')
            ->assertDontSee('Collect Tk');
    });

    it('is blocked BEFORE dispatch (redirect) and reprintable AFTER (reprint allowed)', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 1, 'cod');
        $order = presetPaymentStatus($fixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);

        // Pre-dispatch: redirected to the order view with an explanatory error.
        $this->actingAs(onlineTeamMember())
            ->get(route('online.orders.slip', ['order' => $order, 'format' => 'a4']))
            ->assertRedirect(route('online.orders.show', $order));

        $dispatched = app(OnlineOrderService::class)->dispatchToCourier($order, onlineSupervisor(), 'Pathao', 'PTH-REPRINT');

        // Post-dispatch: printable repeatedly (reprint allowed).
        $this->actingAs(onlineTeamMember());
        $this->get(route('online.orders.slip', ['order' => $dispatched, 'format' => 'a4']))->assertStatus(200);
        $this->get(route('online.orders.slip', ['order' => $dispatched, 'format' => 'a4']))->assertStatus(200);
        $this->get(route('online.orders.slip', ['order' => $dispatched, 'format' => '80mm']))->assertStatus(200);

        // The cancel-after-dispatch state keeps its slip for reference.
        $cancelled = app(OnlineOrderService::class)->cancelDispatchedOrder($dispatched, onlineSupervisor(), 'Returning');
        expect($cancelled->status)->toBe(OnlineOrder::STATUS_CANCELLED);
        $this->get(route('online.orders.slip', ['order' => $cancelled, 'format' => 'a4']))->assertStatus(200);
    });
});

/*
|--------------------------------------------------------------------------
| UI — the dispatch surface (deliverable 5)
|--------------------------------------------------------------------------
*/

describe('UI — dispatch, deliver, cancel-dispatched', function () {
    it('walks the dispatch happy path through the modal: fields validated by the service, success flips the view', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 1, 'cod');
        $order = presetPaymentStatus($fixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);

        Livewire::actingAs(onlineSupervisor())
            ->test(OnlineOrderView::class, ['order' => $order])
            ->assertSee('Dispatch to courier')
            ->call('openDispatch')
            ->assertSet('showDispatchModal', true)
            // Missing fields → the SERVICE validation errors render in the modal.
            ->call('dispatchOrder')
            ->assertSet('showDispatchModal', true)
            ->assertSee('courier name is mandatory')
            ->set('courierName', 'Pathao')
            ->set('courierTrackingNumber', 'PTH-UI-1')
            ->call('dispatchOrder')
            ->assertSet('showDispatchModal', false)
            ->assertSee('Order dispatched to the courier');

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_COURIER_DISPATCHED)
            ->and($order->fresh()->courier_name)->toBe('Pathao');
    });

    it('shows deliver and cancel-dispatched only at courier_dispatched and walks the cancel-dispatched flow', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 1, 'cod');
        $order = presetPaymentStatus($fixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);

        // At transfers_received: dispatch visible, deliver + cancel-dispatched hidden.
        Livewire::actingAs(onlineSupervisor())
            ->test(OnlineOrderView::class, ['order' => $order])
            ->assertSee('Dispatch to courier')
            ->assertDontSee('Mark delivered')
            ->assertDontSee('Cancel dispatched order');

        app(OnlineOrderService::class)->dispatchToCourier($order, onlineSupervisor(), 'Pathao', 'PTH-UI-2');

        // At courier_dispatched: deliver + cancel-dispatched visible,
        // dispatch gone; the print-slip links appear.
        Livewire::actingAs(onlineSupervisor())
            ->test(OnlineOrderView::class, ['order' => $order->fresh()])
            ->assertDontSee('Dispatch to courier')
            ->assertSee('Mark delivered')
            ->assertSee('Cancel dispatched order')
            ->assertSee('Print slip (A4)')
            ->assertSee('Print slip (80mm)')
            // The cancel-after-dispatch reason is mandatory.
            ->call('openCancelDispatched')
            ->assertSet('showCancelDispatchedModal', true)
            ->set('cancelDispatchedReason', ' ')
            ->call('cancelDispatchedOrder')
            ->assertSet('showCancelDispatchedModal', true)
            ->set('cancelDispatchedReason', 'Customer refused — sending back')
            ->call('cancelDispatchedOrder')
            ->assertSet('showCancelDispatchedModal', false)
            ->assertSee('Dispatched order cancelled');

        // COD ⇒ cancelled (the documented mapping).
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_CANCELLED);
    });

    it('walks mark-delivered through the UI', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 1, 'cod');
        $order = presetPaymentStatus($fixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);

        app(OnlineOrderService::class)->dispatchToCourier($order, onlineSupervisor(), 'Pathao', 'PTH-UI-3');

        Livewire::actingAs(onlineTeamMember())
            ->test(OnlineOrderView::class, ['order' => $order->fresh()])
            ->call('markDelivered')
            ->assertSee('Order marked delivered');

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_DELIVERED)
            ->and($order->fresh()->delivered_at)->not()->toBeNull()
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING, 'independence');
    });

    it('dispatch is hidden from branch roles even when the order is ready (presentation guard)', function () {
        $product = Product::factory()->create();
        $fixture = dispatchReadyOrder($this->b1, $product, 1, 'cod');
        $order = presetPaymentStatus($fixture['order'], OnlineOrder::PAYMENT_STATUS_COD_PENDING);

        // A branch supervisor cannot even view the order (route matrix);
        // the component-level guard asserts the same presentation rule.
        Livewire::actingAs(supervisor($this->b1))
            ->test(OnlineOrderView::class, ['order' => $order])
            ->assertForbidden();
    });
});
