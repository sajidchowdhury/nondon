<?php

/*
|--------------------------------------------------------------------------
| Session 4.3 — Online Orders: Cancellation Before Dispatch & Manual
| Reservation Release Core
|--------------------------------------------------------------------------
|
| Every acceptance criterion of docs/17 §4.3 gets a named test here
| (service level; the real two-connection contention proofs live in
| tests/Concurrency/OnlineOrderConcurrencyTest.php — the same split
| Phase 3 and Session 4.2 use, because RefreshDatabase's outer transaction
| hides committed fixtures from a second connection):
|
|  - the per-state cancellation matrix, exactly as specified:
|      pending_confirmation → cancelled, items stay `pending`, ZERO stock
|      side effects (no reservation ever existed);
|      confirmed/transfers_pending → cancelled, EVERY item's transfer
|      cancelled through the ownership-checked Phase 3 engine
|      (TransferService::cancel, systemInitiated), garments `available`
|      again, `reservation_release` movements exist, ReservationBoard
|      counts drop, items keep `transfer_requested` (history preserved);
|      mixed transfers_pending (one transfer approved) → approved transfer
|      cancelled + released too;
|      a dispatched item BLOCKS with the blocking item NAMED and zero
|      partial release;
|      transfers_dispatched / transfers_received / courier_dispatched /
|      delivered → blocked with their named rules; cancelled →
|      idempotent-safe rejection;
|  - atomicity: a mid-transaction failure rolls back the WHOLE
|    cancellation — zero partial releases (mocked failure-injection
|    convention from Sessions 4.1/4.2);
|  - authorization (docs/17 §3.5): online team cancels OWN pre-confirmation
|    orders only; supervisor/admin any allowed state; physical-branch roles
|    forbidden; release is online_supervisor + admin ONLY;
|  - reason mandatory for BOTH cancel and release; every successful
|    action audited inside the transaction (actor + reason);
|    OnlineOrderCancelled fires exactly once AFTER commit and never on
|    failure;
|  - manual release (ADR-008's ONLY non-transfer-lifecycle release path):
|    one item's reservation released, garment available again, movement
|    exists, item flagged (reservation_released_at/_by/_reason), the
|    transfer request row UNTOUCHED, order keeps its status; releasing
|    another operation's reservation (tampered linkage to a PHYSICAL
|    branch's transfer) is structurally impossible; a second release of
|    the same reservation is rejected (exactly-one release).
|
| Actor conventions: confirmedCancellationOrder() creates the order with
| its own online_team member — tests therefore cancel with $order->staff
| (the creating team member, inside the policy's own-order scope) or with
| online_supervisor/admin (any allowed state). The dedicated authorization
| tests pin every other row of the matrix.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Http\Livewire\Stock\ReservationBoard;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Online\Events\OnlineOrderCancelled;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use RuntimeException;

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
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * A confirmed (transfers_pending) order with N items, each with its own
 * ADR-006 transfer-backed reservation, through the REAL 4.1 + 4.2 paths —
 * the starting point of every reservation-release test. The order belongs
 * to its own online_team member ($order->staff).
 */
function confirmedCancellationOrder(Product $product, int $unitCount = 1): OnlineOrder
{
    $staff = onlineTeamMember();

    $items = [];

    for ($i = 0; $i < $unitCount; $i++) {
        $items[] = ['product_id' => $product->id, 'final_price' => 1500.0];
    }

    $order = app(OnlineOrderService::class)->createOrder([
        'phone' => '01712000077',
        'customer_name' => 'Cancellation Test Customer',
        'payment_method' => 'cod',
        'items' => $items,
    ], $staff);

    return app(OnlineOrderService::class)->confirmOrder($order, $staff);
}

/*
|--------------------------------------------------------------------------
| The per-state cancellation matrix
|--------------------------------------------------------------------------
*/

describe('cancellation matrix — pending_confirmation', function () {
    it('cancels a pending_confirmation order: cancelled status, reason stored, items stay pending, ZERO stock/ledger side effects', function () {
        Event::fake([OnlineOrderCancelled::class]);

        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $product = Product::factory()->create();
        $garment = availableGarmentAtBranch($this->b1, $product); // untouched by a pre-confirm cancel

        $movementsBefore = InventoryMovement::count();
        $auditsBefore = AuditLog::count();

        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000078',
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'final_price' => 1500]],
        ], $staff);

        $cancelled = app(OnlineOrderService::class)->cancelOrder($order, $staff, 'Customer changed their mind');

        expect($cancelled->fresh()->status)->toBe(OnlineOrder::STATUS_CANCELLED);
        expect($cancelled->fresh()->cancellation_reason)->toBe('Customer changed their mind');

        // Documented decision: cancelled-before-confirm keeps items
        // `pending` under the cancelled order (history preserved; docs/03's
        // enum is not extended).
        $cancelled->fresh()->items->each(function (OnlineOrderItem $item) {
            expect($item->status)->toBe(OnlineOrderItem::STATUS_PENDING);
            expect($item->transfer_request_id)->toBeNull();
            expect($item->garment_id)->toBeNull();
        });

        // ZERO stock side effects — no reservation ever existed.
        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_AVAILABLE);
        expect(TransferRequest::count())->toBe(0);
        expect(InventoryMovement::count())->toBe($movementsBefore, 'zero movements for a pre-confirm cancellation');
        expect(GarmentCurrentStock::whereNotNull('reservation_reference_id')->count())->toBe(0);
        expect(AuditLog::count())->toBeGreaterThan($auditsBefore, 'the cancellation IS audited');

        Event::assertDispatchedTimes(OnlineOrderCancelled::class, 1);
        Event::assertDispatched(OnlineOrderCancelled::class, fn (OnlineOrderCancelled $e) => $e->orderId === $order->id && $e->itemCount === 1);
    });
});

describe('cancellation matrix — confirmed/transfers_pending (all transfers pending)', function () {
    it('cancels a transfers_pending order: every reservation released through the engine, garments available, reservation_release movements exist, items keep transfer_requested', function () {
        Event::fake([OnlineOrderCancelled::class]);

        $product = Product::factory()->create();
        $g1 = availableGarmentAtBranch($this->b1, $product);
        $g2 = availableGarmentAtBranch($this->b1, $product);

        $order = confirmedCancellationOrder($product, 2);
        $order->refresh()->items->each(fn (OnlineOrderItem $item) => expect($item->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_REQUESTED));

        // The board shows both reserved garments before the cancellation
        // (the component authorizes viewAny on Garment — act as a user with
        // inventory.view.all_branches).
        $this->actingAs(onlineSupervisor());
        Livewire::test(ReservationBoard::class)
            ->assertSee($g1->barcode)
            ->assertSee($g2->barcode);

        // The creating online_team member cancels their own order (policy
        // scope: online_team → own + pending_confirmation — a CONFIRMED
        // order is beyond them, so the any-state supervisor does it here).
        $actor = onlineSupervisor();
        $cancelled = app(OnlineOrderService::class)->cancelOrder($order, $actor, 'Customer cancelled after confirmation');

        expect($cancelled->fresh()->status)->toBe(OnlineOrder::STATUS_CANCELLED);
        expect($cancelled->fresh()->cancellation_reason)->toBe('Customer cancelled after confirmation');

        // Both garments are available again — the reservation release
        // flowed through the ownership-checked engine.
        expect(Garment::find($g1->id)->current_status)->toBe(Garment::STATUS_AVAILABLE);
        expect(Garment::find($g2->id)->current_status)->toBe(Garment::STATUS_AVAILABLE);

        // Projection rows agree (three-way consistency — R3 rails).
        foreach ([$g1, $g2] as $garment) {
            $projection = GarmentCurrentStock::find($garment->id);
            expect($projection->current_status)->toBe(Garment::STATUS_AVAILABLE);
            expect($projection->reservation_reference_id)->toBeNull('the projection no longer references a reservation');
        }

        // Ledger: one reservation_release movement PER ITEM, each
        // referencing its transfer request (ADR-006), performed by the
        // cancelling actor.
        $releaseMovements = InventoryMovement::where('movement_type', 'reservation_release')->orderBy('id')->get();
        expect($releaseMovements)->toHaveCount(2);

        $transferIds = $order->fresh()->items()->pluck('transfer_request_id')->all();
        $releaseMovements->each(function ($movement) use ($transferIds, $actor) {
            expect($movement->reference_type)->toBe('transfer_request');
            expect($transferIds)->toContain((int) $movement->reference_id);
            expect((int) $movement->performed_by)->toBe($actor->id);
            expect($movement->notes)->toContain('Cancelled:');
        });

        // Transfer rows keep history: cancelled with the reason.
        TransferRequest::whereIn('id', $transferIds)->get()->each(function (TransferRequest $transfer) {
            expect($transfer->status)->toBe(TransferRequest::STATUS_CANCELLED);
            expect($transfer->rejection_reason)->toBe('Customer cancelled after confirmation');
        });

        // Documented decision: items keep `transfer_requested` under the
        // cancelled order (the transfer rows carry the history).
        $cancelled->fresh()->items->each(function (OnlineOrderItem $item) {
            expect($item->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_REQUESTED);
            expect($item->transfer_request_id)->not()->toBeNull();
            // The release flags belong to the MANUAL path only — order
            // cancellation does NOT set them.
            expect($item->reservation_released_at)->toBeNull();
        });

        // ReservationBoard counts drop — the garments are gone from the
        // reserved set.
        Livewire::test(ReservationBoard::class)
            ->assertDontSee($g1->barcode)
            ->assertDontSee($g2->barcode);

        Event::assertDispatchedTimes(OnlineOrderCancelled::class, 1);
        Event::assertDispatched(OnlineOrderCancelled::class, fn (OnlineOrderCancelled $e) => $e->orderId === $order->id && $e->itemCount === 2);
    });

    it('cancels a mixed transfers_pending order (one transfer already approved): the approved transfer is cancelled + released too, per-item results asserted precisely', function () {
        Event::fake([OnlineOrderCancelled::class]);

        $product = Product::factory()->create();
        $g1 = availableGarmentAtBranch($this->b1, $product);
        $g2 = availableGarmentAtBranch($this->b1, $product);

        $order = confirmedCancellationOrder($product, 2);
        $items = $order->fresh()->items()->orderBy('id')->get();

        // Item 1's transfer is APPROVED (source-branch supervisor — the
        // real Phase 3 path); item 2's transfer stays pending.
        $transfer1 = TransferRequest::find($items[0]->transfer_request_id);
        app(TransferService::class)->approve($transfer1, supervisor($this->b1));
        expect(TransferRequest::find($transfer1->id)->status)->toBe(TransferRequest::STATUS_APPROVED);

        $cancelled = app(OnlineOrderService::class)->cancelOrder($order, onlineSupervisor(), 'Mixed-state cancellation');

        // Order cancelled; BOTH transfers cancelled (approved included —
        // TransferService allows cancelling pre-dispatch requests).
        expect($cancelled->fresh()->status)->toBe(OnlineOrder::STATUS_CANCELLED);
        TransferRequest::whereIn('id', $order->fresh()->items()->pluck('transfer_request_id'))
            ->get()
            ->each(fn (TransferRequest $transfer) => expect($transfer->status)->toBe(TransferRequest::STATUS_CANCELLED));

        // Both garments available; exactly two release movements.
        expect(Garment::find($g1->id)->current_status)->toBe(Garment::STATUS_AVAILABLE);
        expect(Garment::find($g2->id)->current_status)->toBe(Garment::STATUS_AVAILABLE);
        expect(InventoryMovement::where('movement_type', 'reservation_release')->count())->toBe(2);
        expect(GarmentCurrentStock::whereNotNull('reservation_reference_id')->count())->toBe(0);

        // Per-item results under the cancelled order: both items keep
        // transfer_requested (history), neither carries manual-release flags.
        $cancelled->fresh()->items()->orderBy('id')->get()->each(function (OnlineOrderItem $item) {
            expect($item->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_REQUESTED);
            expect($item->reservation_released_at)->toBeNull();
        });

        Event::assertDispatchedTimes(OnlineOrderCancelled::class, 1);
    });
});

describe('cancellation matrix — blocked states (named rules, zero side effects)', function () {
    it('rejects cancelling a transfers_pending order containing a DISPATCHED item: the blocking item is NAMED and NOTHING is changed (no partial release)', function () {
        Event::fake([OnlineOrderCancelled::class]);

        $product = Product::factory()->create();
        $g1 = availableGarmentAtBranch($this->b1, $product);
        $g2 = availableGarmentAtBranch($this->b1, $product);

        $order = confirmedCancellationOrder($product, 2);
        $items = $order->fresh()->items()->orderBy('id')->get();

        // One item's transfer is approved AND dispatched through the real
        // Phase 3 lifecycle (the 4.5 order-status sync does not exist yet —
        // the order legitimately stays transfers_pending with one in-flight
        // item; this is exactly the mixed state the matrix must block).
        // The auto-selection mapping (item ↔ garment) is derived, never
        // assumed: whatever transfer this item holds is the one dispatched.
        $dispatchedTransfer = TransferRequest::find($items[0]->transfer_request_id);
        app(TransferService::class)->approve($dispatchedTransfer, supervisor($this->b1));
        app(TransferService::class)->dispatch($dispatchedTransfer->fresh(), supervisor($this->b1));

        $blockingItem = $order->fresh()->items()->firstWhere('transfer_request_id', $dispatchedTransfer->id);
        $siblingItem = $order->fresh()->items()->firstWhere('transfer_request_id', '!=', $dispatchedTransfer->id);

        $inTransitGarmentId = (int) $blockingItem->garment_id;
        $stillPendingGarmentId = (int) $siblingItem->garment_id;
        expect(Garment::find($inTransitGarmentId)->current_status)->toBe(Garment::STATUS_IN_TRANSIT);

        $movementsBefore = InventoryMovement::where('movement_type', 'reservation_release')->count();
        $transfersBefore = TransferRequest::where('status', TransferRequest::STATUS_PENDING)->count();

        try {
            app(OnlineOrderService::class)->cancelOrder($order, onlineSupervisor(), 'Trying to cancel with an in-transit garment');
            $this->fail('a mixed order with a dispatched item must NOT be cancellable');
        } catch (ValidationException $e) {
            $messages = collect($e->errors()['items']);
            $naming = $messages->first(fn (string $message) => str_contains($message, $dispatchedTransfer->request_number));

            // NOTE: Pest's toContain treats EVERY argument as a needle —
            // descriptions must stay out of the call.
            expect($naming)->not()->toBeNull('the blocking transfer is named');
            expect($naming)->toContain('already been dispatched');
            expect($naming)->toContain($product->code);
        }

        // NOTHING changed: no partial release, no cancelled transfers, no
        // order status change, no audit, no event.
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING);
        expect($order->fresh()->cancellation_reason)->toBeNull();

        expect(Garment::find($stillPendingGarmentId)->current_status)->toBe(Garment::STATUS_RESERVED, 'the still-pending item was NOT released');
        expect(TransferRequest::find($siblingItem->transfer_request_id)->status)->toBe(TransferRequest::STATUS_PENDING);
        expect(InventoryMovement::where('movement_type', 'reservation_release')->count())->toBe($movementsBefore, 'zero release movements');
        expect(TransferRequest::where('status', TransferRequest::STATUS_PENDING)->count())->toBe($transfersBefore, 'no transfer was cancelled');
        expect(AuditLog::where('action', 'online_order.cancel')->count())->toBe(0);
        Event::assertNotDispatched(OnlineOrderCancelled::class);
    });

    it('blocks cancelling a transfers_received order with the receipt rule, courier_dispatched with the 4.6 pointer, and delivered with the Phase 5 rule', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product); // the order's reservation
        $order = confirmedCancellationOrder($product, 1);

        // NOTE (Session 4.5): transfers_dispatched NO LONGER hard-blocks at
        // the state level (docs/17 §3.6 decision 9 — the shortage-order
        // resolution path). Per-item reality decides: a genuinely in-transit
        // garment still blocks with the named-item message (covered by the
        // mixed-state matrix test above), while a shorted order (nothing in
        // flight) cancels — tested in OnlineOrderTransferSyncTest. The
        // fixture here keeps only the three states that block REGARDLESS of
        // item reality. Fixture shortcut for states Session 4.5/4.6 set
        // through their own sync services (same convention as 4.2's writes).
        foreach ([
            OnlineOrder::STATUS_TRANSFERS_RECEIVED => 'received at the online channel',
            OnlineOrder::STATUS_COURIER_DISPATCHED => 'with the courier',
            OnlineOrder::STATUS_DELIVERED => 'delivered order cannot be cancelled',
        ] as $status => $fragment) {
            $order->update(['status' => $status]);

            try {
                app(OnlineOrderService::class)->cancelOrder($order->fresh(), onlineSupervisor(), 'Late cancellation attempt');
                $this->fail("cancelling a $status order must be blocked");
            } catch (ValidationException $e) {
                expect($e->errors()['status'][0])->toContain($fragment);
            }

            expect($order->fresh()->status)->toBe($status, 'blocked cancellation leaves the order untouched');
        }

        // Zero side effects across all four attempts.
        expect(InventoryMovement::where('movement_type', 'reservation_release')->count())->toBe(0);
        expect(AuditLog::where('action', 'online_order.cancel')->count())->toBe(0);
        expect(TransferRequest::where('status', '!=', TransferRequest::STATUS_PENDING)->count())->toBe(0);
    });

    it('rejects double-cancelling a cancelled order (idempotent-safe state guard)', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $product = Product::factory()->create();
        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000079',
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'final_price' => 1500]],
        ], $staff);

        app(OnlineOrderService::class)->cancelOrder($order, $staff, 'First cancellation');
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_CANCELLED);

        $auditsAfterFirst = AuditLog::where('action', 'online_order.cancel')->count();

        // The second attempt runs as a supervisor so the POLICY grants it
        // (online_team is policy-scoped to pending_confirmation and would
        // fail with AuthorizationException before the state guard) — the
        // state guard itself is what must reject here.
        try {
            app(OnlineOrderService::class)->cancelOrder($order->fresh(), onlineSupervisor(), 'Second cancellation');
            $this->fail('re-cancelling a cancelled order must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['status'][0])->toContain('already cancelled');
        }

        expect(AuditLog::where('action', 'online_order.cancel')->count())->toBe($auditsAfterFirst, 'the rejected attempt left no audit row');
        expect($order->fresh()->cancellation_reason)->toBe('First cancellation', 'the original reason is preserved');
    });
});

/*
|--------------------------------------------------------------------------
| Atomicity
|--------------------------------------------------------------------------
*/

describe('atomicity — failed cancellations leave zero partial releases', function () {
    it('rolls back the WHOLE cancellation when a mid-transaction failure hits AFTER earlier items were released (savepoint semantics)', function () {
        Event::fake([OnlineOrderCancelled::class]);

        $product = Product::factory()->create();
        $g1 = availableGarmentAtBranch($this->b1, $product);
        $g2 = availableGarmentAtBranch($this->b1, $product);

        $order = confirmedCancellationOrder($product, 2);
        $items = $order->fresh()->items()->orderBy('id')->get();

        // Failure injection on the SECOND item's release: item 1's transfer
        // runs the FULL real cancel path (request row, release movement,
        // projection, transfer.cancel audit), then the transaction
        // explodes — the outer rollback must destroy EVERYTHING.
        $calls = 0;
        $this->mock(InventoryMovementService::class, function ($mock) use (&$calls) {
            $mock->shouldReceive('record')->andReturnUsing(function () use (&$calls) {
                $calls++;

                if ($calls === 2) {
                    throw new RuntimeException('simulated mid-cancellation failure');
                }

                // record() declares the InventoryMovement return type — the
                // in-flight first release must return a type-correct (unsaved)
                // instance; TransferService ignores the return value.
                return new InventoryMovement;
            });
        });

        expect(fn () => app(OnlineOrderService::class)->cancelOrder($order, onlineSupervisor(), 'Atomicity probe'))
            ->toThrow(RuntimeException::class);

        // Both transfers survive UN-cancelled; both garments still reserved.
        foreach ([$items[0]->transfer_request_id, $items[1]->transfer_request_id] as $transferId) {
            expect(TransferRequest::find($transferId)->status)->toBe(TransferRequest::STATUS_PENDING, 'item-level cancellation rolled back with the transaction');
        }
        expect(Garment::find($g1->id)->current_status)->toBe(Garment::STATUS_RESERVED);
        expect(Garment::find($g2->id)->current_status)->toBe(Garment::STATUS_RESERVED);
        expect(GarmentCurrentStock::find($g1->id)->reservation_reference_id)->not()->toBeNull('projection rows restored');
        expect(GarmentCurrentStock::find($g2->id)->reservation_reference_id)->not()->toBeNull();

        // The order is NOT cancelled; no audit rows survived.
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING);
        expect($order->fresh()->cancellation_reason)->toBeNull();
        expect(AuditLog::where('action', 'online_order.cancel')->count())->toBe(0);
        expect(AuditLog::where('action', 'transfer.cancel')->count())->toBe(0, 'engine audit rolled back too');
        Event::assertNotDispatched(OnlineOrderCancelled::class);
    });
});

/*
|--------------------------------------------------------------------------
| Audit + event discipline
|--------------------------------------------------------------------------
*/

describe('audit + event discipline', function () {
    it('audits online_order.cancel with actor + reason inside the transaction and fires OnlineOrderCancelled exactly once after commit', function () {
        Event::fake([OnlineOrderCancelled::class]);

        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);
        $order = confirmedCancellationOrder($product, 1);

        $actor = onlineSupervisor(); // any-state cancellation authority
        $cancelled = app(OnlineOrderService::class)->cancelOrder($order, $actor, 'Audit probe reason');

        $audit = AuditLog::where('action', 'online_order.cancel')
            ->where('reference_type', 'online_order')
            ->where('reference_id', $cancelled->id)
            ->first();

        expect($audit)->not()->toBeNull('the explicit cancel audit exists');
        expect($audit->category)->toBe('online');
        expect((int) $audit->user_id)->toBe($actor->id, 'the actor is attributed');
        expect($audit->previous_values['status'])->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING);
        expect($audit->new_values['status'])->toBe(OnlineOrder::STATUS_CANCELLED);
        expect($audit->new_values['cancelled_transfer_request_ids'])->toBeArray()->toHaveCount(1);
        expect($audit->reason)->toBe('Audit probe reason');

        // The engine's per-transfer audit exists too (Phase 3 convention —
        // atomic with the same transaction).
        expect(AuditLog::where('action', 'transfer.cancel')->count())->toBe(1);

        Event::assertDispatchedTimes(OnlineOrderCancelled::class, 1);
    });

    it('does NOT fire OnlineOrderCancelled when the cancellation fails validation', function () {
        Event::fake([OnlineOrderCancelled::class]);

        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);
        $order = confirmedCancellationOrder($product, 1);

        // Blocked attempt (missing reason) → no event.
        expect(fn () => app(OnlineOrderService::class)->cancelOrder($order, onlineSupervisor(), '   '))
            ->toThrow(ValidationException::class);

        Event::assertNotDispatched(OnlineOrderCancelled::class);
    });
});

/*
|--------------------------------------------------------------------------
| Authorization — docs/17 §3.5 matrix
|--------------------------------------------------------------------------
*/

describe('authorization — docs/17 §3.5 matrix', function () {
    it('allows online team to cancel their OWN pre-confirmation order, but not another staff member’s and not their own confirmed order', function () {
        $product = Product::factory()->create();

        // Own pending_confirmation order — allowed.
        $ownStaff = onlineTeamMember();
        $this->actingAs($ownStaff);
        $own = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000081',
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'final_price' => 1500]],
        ], $ownStaff);
        $cancelled = app(OnlineOrderService::class)->cancelOrder($own, $ownStaff, 'Own pre-confirm cancel');
        expect($cancelled->fresh()->status)->toBe(OnlineOrder::STATUS_CANCELLED);

        // Another staff member's pending_confirmation order — forbidden.
        $otherStaff = onlineTeamMember();
        $others = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000082',
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'final_price' => 1500]],
        ], $otherStaff);

        expect(fn () => app(OnlineOrderService::class)->cancelOrder($others, $ownStaff, 'Not my order'))
            ->toThrow(AuthorizationException::class);
        expect($others->fresh()->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION);

        // Their OWN confirmed order — forbidden by the PRE-CONFIRMATION
        // scope. The policy owns token + ownership only (state rules on a
        // possibly-stale instance would be a TOCTOU bug), so the service
        // enforces the scope under the order row lock and rejects with the
        // named rule — the authoritative, race-free enforcement point.
        availableGarmentAtBranch($this->b1, $product);
        $ownConfirmed = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000083',
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'final_price' => 1500]],
        ], $ownStaff);
        app(OnlineOrderService::class)->confirmOrder($ownConfirmed, $ownStaff);

        try {
            app(OnlineOrderService::class)->cancelOrder($ownConfirmed, $ownStaff, 'Confirmed is beyond my scope');
            $this->fail('an online_team member must not cancel their own CONFIRMED order');
        } catch (ValidationException $e) {
            expect($e->errors()['status'][0])->toContain('pending confirmation');
        }

        expect($ownConfirmed->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING);
        expect(InventoryMovement::where('movement_type', 'reservation_release')->count())->toBe(0, 'no release by an unauthorized role');
    });

    it('allows online supervisor and main branch admin to cancel any allowed state; forbids physical-branch roles entirely', function () {
        $product = Product::factory()->create();

        // online_supervisor cancels a transfers_pending order.
        availableGarmentAtBranch($this->b1, $product);
        $orderA = confirmedCancellationOrder($product, 1);
        $cancelled = app(OnlineOrderService::class)->cancelOrder($orderA, onlineSupervisor(), 'Supervisor cancel');
        expect($cancelled->fresh()->status)->toBe(OnlineOrder::STATUS_CANCELLED);

        // main_branch_admin cancels a pending_confirmation order.
        $orderB = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000084',
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'final_price' => 1500]],
        ], onlineTeamMember());
        $cancelledB = app(OnlineOrderService::class)->cancelOrder($orderB, adminUser(), 'Admin cancel');
        expect($cancelledB->fresh()->status)->toBe(OnlineOrder::STATUS_CANCELLED);

        // Physical-branch roles hold NO online order permissions.
        foreach ([supervisor($this->b1), salesperson($this->b1)] as $outsider) {
            $order = app(OnlineOrderService::class)->createOrder([
                'phone' => '01712000085',
                'payment_method' => 'cod',
                'items' => [['product_id' => $product->id, 'final_price' => 1500]],
            ], onlineTeamMember());

            expect(fn () => app(OnlineOrderService::class)->cancelOrder($order, $outsider, 'Branch role attempt'))
                ->toThrow(AuthorizationException::class);
            expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION);
        }
    });
});

/*
|--------------------------------------------------------------------------
| Reason mandatory
|--------------------------------------------------------------------------
*/

describe('reason mandatory', function () {
    it('rejects a cancellation without a reason — zero side effects', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);
        $order = confirmedCancellationOrder($product, 1);

        foreach (['', '   '] as $blank) {
            expect(fn () => app(OnlineOrderService::class)->cancelOrder($order, onlineSupervisor(), $blank))
                ->toThrow(ValidationException::class);
        }

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING);
        expect(GarmentCurrentStock::find($order->fresh()->items()->first()->garment_id)->reservation_reference_id)->not()->toBeNull();
        expect(AuditLog::where('action', 'online_order.cancel')->count())->toBe(0);
    });

    it('rejects a manual release without a reason — zero side effects', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);
        $order = confirmedCancellationOrder($product, 1);
        $item = $order->fresh()->items()->first();

        foreach (['', '   '] as $blank) {
            expect(fn () => app(OnlineOrderService::class)->releaseReservation($item, onlineSupervisor(), $blank))
                ->toThrow(ValidationException::class);
        }

        expect(Garment::find($item->garment_id)->current_status)->toBe(Garment::STATUS_RESERVED);
        expect($item->fresh()->reservation_released_at)->toBeNull();
        expect(AuditLog::where('action', 'online.reservation.release')->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Manual reservation release — ADR-008's only non-transfer-lifecycle path
|--------------------------------------------------------------------------
*/

describe('manual reservation release (ADR-008)', function () {
    it('releases ONE item’s reservation: garment available again, movement exists, item flagged, transfer row UNTOUCHED, order keeps its status, audit actor-attributed', function () {
        Event::fake([OnlineOrderCancelled::class]);

        $product = Product::factory()->create();
        $garment = availableGarmentAtBranch($this->b1, $product);
        availableGarmentAtBranch($this->b1, $product); // second unit for the second item
        $order = confirmedCancellationOrder($product, 2);
        $items = $order->fresh()->items()->orderBy('id')->get();
        $supervisor = onlineSupervisor();

        $released = app(OnlineOrderService::class)->releaseReservation($items[0], $supervisor, 'Customer will reorder next week');

        // Auto-selection may hand EITHER physical garment to item 1 — the
        // released garment is derived from the item, never assumed.
        $releasedGarmentId = (int) $items[0]->garment_id;
        $siblingGarmentId = (int) $items[1]->garment_id;
        expect($releasedGarmentId)->not()->toBe($siblingGarmentId);

        // The garment is available again; the projection agrees.
        expect(Garment::find($releasedGarmentId)->current_status)->toBe(Garment::STATUS_AVAILABLE);
        $projection = GarmentCurrentStock::find($releasedGarmentId);
        expect($projection->current_status)->toBe(Garment::STATUS_AVAILABLE);
        expect($projection->reservation_reference_id)->toBeNull();

        // Ledger: exactly one manual release movement, referencing the
        // transfer request (ADR-006), performed by the supervisor.
        $movement = InventoryMovement::where('movement_type', 'reservation_release')->first();
        expect($movement)->not()->toBeNull();
        expect($movement->reference_type)->toBe('transfer_request');
        expect((int) $movement->reference_id)->toBe($items[0]->transfer_request_id);
        expect((int) $movement->performed_by)->toBe($supervisor->id);
        expect($movement->notes)->toContain('Manual release');
        expect($movement->notes)->toContain('Customer will reorder next week');

        // The item is flagged — the released marker the 4.4 view renders.
        expect($released->reservation_released_at)->not()->toBeNull();
        expect((int) $released->reservation_released_by)->toBe($supervisor->id);
        expect($released->reservation_release_reason)->toBe('Customer will reorder next week');
        expect($released->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_REQUESTED, 'the item status is deliberately unchanged');

        // The sibling item is untouched.
        expect(GarmentCurrentStock::find($items[1]->garment_id)->reservation_reference_id)->not()->toBeNull();
        expect($items[1]->fresh()->reservation_released_at)->toBeNull();

        // THE transfer-lifecycle boundary: the transfer request row is
        // NOT mutated by the manual release (it stays pending).
        expect(TransferRequest::find($items[0]->transfer_request_id)->status)->toBe(TransferRequest::STATUS_PENDING);

        // The order keeps its status (a fully-released order is
        // deliberately stuck — documented workflow).
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING);

        // Audit: actor-attributed (3.12.5 explicit-actor pattern).
        $audit = AuditLog::where('action', 'online.reservation.release')
            ->where('reference_type', 'online_order')
            ->where('reference_id', $order->id)
            ->first();
        expect($audit)->not()->toBeNull('the explicit release audit exists');
        expect($audit->category)->toBe('online');
        expect((int) $audit->user_id)->toBe($supervisor->id);
        expect($audit->reason)->toBe('Customer will reorder next week');
        expect($audit->new_values['garment_barcode'])->toBe(Garment::find($releasedGarmentId)->barcode);
        expect((int) $audit->new_values['transfer_request_id'])->toBe($items[0]->transfer_request_id);

        // The board no longer lists the released garment (the component
        // authorizes viewAny on Garment — act as the releasing supervisor).
        $this->actingAs($supervisor);
        Livewire::test(ReservationBoard::class)->assertDontSee(Garment::find($releasedGarmentId)->barcode);

        Event::assertNotDispatched(OnlineOrderCancelled::class);
    });

    it('releases the reservation of an APPROVED transfer too (transfers_pending mixed state)', function () {
        $product = Product::factory()->create();
        $garment = availableGarmentAtBranch($this->b1, $product);
        $order = confirmedCancellationOrder($product, 1);
        $item = $order->fresh()->items()->first();

        app(TransferService::class)->approve(
            TransferRequest::find($item->transfer_request_id),
            supervisor($this->b1),
        );

        app(OnlineOrderService::class)->releaseReservation($item, adminUser(), 'Stale reservation, order will be replaced');

        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_AVAILABLE);
        expect(TransferRequest::find($item->transfer_request_id)->status)->toBe(TransferRequest::STATUS_APPROVED, 'the transfer row keeps its lifecycle status');
    });

    it('forbids online_team from releasing (policy: online supervisor + admin ONLY) — 403 at the service boundary', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);
        $order = confirmedCancellationOrder($product, 1);
        $item = $order->fresh()->items()->first();

        foreach ([onlineTeamMember(), supervisor($this->b1), salesperson($this->b1)] as $forbidden) {
            expect(fn () => app(OnlineOrderService::class)->releaseReservation($item, $forbidden, 'Forbidden attempt'))
                ->toThrow(AuthorizationException::class);
        }

        expect(Garment::find($item->garment_id)->current_status)->toBe(Garment::STATUS_RESERVED, 'nothing released by forbidden roles');
        expect($item->fresh()->reservation_released_at)->toBeNull();
        expect(AuditLog::where('action', 'online.reservation.release')->count())->toBe(0);
    });

    it('makes releasing a PHYSICAL branch transfer’s reservation IMPOSSIBLE — the ownership chain rejects a tampered item→transfer linkage with zero side effects', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);
        $order = confirmedCancellationOrder($product, 1);
        $item = $order->fresh()->items()->first();

        // A PHYSICAL branch transfer (B1 → B2) reserving its own garment —
        // nothing to do with this order.
        $physicalGarment = availableGarmentAtBranch($this->b1, Product::factory()->create());
        $physicalTransfer = app(TransferService::class)->createRequest(
            supervisor($this->b1),
            $this->b1,
            $this->b2,
            [$physicalGarment->id],
        );
        expect((int) GarmentCurrentStock::find($physicalGarment->id)->reservation_reference_id)->toBe($physicalTransfer->id);

        // Simulated corruption/tampering: the item now POINTS at the
        // foreign transfer. The service must refuse — the ownership chain
        // (transfer.online_order_id === order.id) is enforced at the
        // service level, not just by schema accidents.
        OnlineOrderItem::whereKey($item->getKey())->update(['transfer_request_id' => $physicalTransfer->id]);

        try {
            app(OnlineOrderService::class)->releaseReservation($item->fresh(), onlineSupervisor(), 'Ownership bypass attempt');
            $this->fail('releasing another operation’s reservation must be structurally impossible');
        } catch (ValidationException $e) {
            expect($e->errors()['item'][0])->toContain('does not belong to order');
            expect($e->errors()['item'][0])->toContain($physicalTransfer->request_number);
        }

        // The physical transfer's reservation is untouched.
        expect(Garment::find($physicalGarment->id)->current_status)->toBe(Garment::STATUS_RESERVED);
        expect((int) GarmentCurrentStock::find($physicalGarment->id)->reservation_reference_id)->toBe($physicalTransfer->id);
        expect($item->fresh()->reservation_released_at)->toBeNull();
        expect(InventoryMovement::where('movement_type', 'reservation_release')->count())->toBe(0);
        expect(AuditLog::where('action', 'online.reservation.release')->count())->toBe(0);
    });

    it('rejects a SECOND release of the same reservation and a release after the reservation is gone (exactly-one release)', function () {
        $product = Product::factory()->create();
        $garment = availableGarmentAtBranch($this->b1, $product);
        $order = confirmedCancellationOrder($product, 1);
        $item = $order->fresh()->items()->first();
        $supervisor = onlineSupervisor();

        app(OnlineOrderService::class)->releaseReservation($item, $supervisor, 'First release');
        $firstReleasedAt = $item->fresh()->reservation_released_at;

        // Second release — the projection no longer references the
        // transfer: clean rejection, zero side effects.
        try {
            app(OnlineOrderService::class)->releaseReservation($item->fresh(), $supervisor, 'Double release');
            $this->fail('a second release of the same reservation must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['item'][0])->toContain('no longer held');
        }

        expect(InventoryMovement::where('movement_type', 'reservation_release')->count())->toBe(1, 'exactly one release movement');
        expect($item->fresh()->reservation_released_at)->toEqual($firstReleasedAt, 'the flag was not rewritten');
        expect(AuditLog::where('action', 'online.reservation.release')->count())->toBe(1, 'exactly one release audit');

        // A release after the reservation was consumed by the transfer
        // lifecycle (order cancellation released it) is rejected too.
        $order2 = confirmedCancellationOrder($product, 1);
        $item2 = $order2->fresh()->items()->first();
        app(OnlineOrderService::class)->cancelOrder($order2, onlineSupervisor(), 'Order cancelled first');

        try {
            app(OnlineOrderService::class)->releaseReservation($item2->fresh(), $supervisor, 'Too late');
            $this->fail('releasing a reservation the order cancellation already consumed must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['item'][0])->toContain('no longer held');
        }

        expect(InventoryMovement::where('movement_type', 'reservation_release')->count())->toBe(2, 'one manual + one engine release');
        expect($item2->fresh()->reservation_released_at)->toBeNull('order cancellation does not set the manual-release flags');
    });

    it('rejects releasing an item with no live reservation (pending item, in-transit item)', function () {
        $product = Product::factory()->create();
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        // A pending item (order never confirmed — no reservation exists).
        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000086',
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'final_price' => 1500]],
        ], $staff);
        $pendingItem = $order->fresh()->items()->first();

        try {
            app(OnlineOrderService::class)->releaseReservation($pendingItem, onlineSupervisor(), 'Nothing to release');
            $this->fail('a pending item has no reservation to release');
        } catch (ValidationException $e) {
            expect($e->errors()['item'][0])->toContain('no live reservation');
        }

        // An in-transit item (garment dispatched — the reservation was
        // consumed by the dispatch). SINCE SESSION 4.5 the dispatch sync
        // marks the item transfer_dispatched (docs/17 §4.5), so the
        // release guard's FIRST branch refuses — the item no longer holds
        // a live reservation because it is past the requested band, with
        // the item status named in the message. Pre-4.5 the item stayed
        // transfer_requested and the projection-ownership check refused
        // instead — same protection, clearer message, zero side effects.
        availableGarmentAtBranch($this->b1, $product);
        $confirmed = confirmedCancellationOrder($product, 1);
        $confirmedItem = $confirmed->fresh()->items()->first();
        $transfer = TransferRequest::find($confirmedItem->transfer_request_id);
        app(TransferService::class)->approve($transfer, supervisor($this->b1));
        app(TransferService::class)->dispatch($transfer->fresh(), supervisor($this->b1));

        expect($confirmedItem->fresh()->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_DISPATCHED, 'the 4.5 sync mirrored the dispatch');

        try {
            app(OnlineOrderService::class)->releaseReservation($confirmedItem->fresh(), onlineSupervisor(), 'In-transit release');
            $this->fail('an in-transit garment cannot be "released"');
        } catch (ValidationException $e) {
            expect($e->errors()['item'][0])->toContain('no live reservation');
            expect($e->errors()['item'][0])->toContain(OnlineOrderItem::STATUS_TRANSFER_DISPATCHED);
        }

        expect(InventoryMovement::where('movement_type', 'reservation_release')->count())->toBe(0);
    });
});
