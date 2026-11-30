<?php

/*
|--------------------------------------------------------------------------
| Session 4.5 — Online Orders: Transfer Tracking & Receiving Sync
|--------------------------------------------------------------------------
|
| Every acceptance criterion of docs/17 §4.5 gets a named test here
| (service + view level; no two-connection contention cases in this
| session — the sync's serialization point is the locked order row,
| the same primitive the Session 4.2 battery contention-proved):
|
|  - the transfer lifecycle mirrors INTO the order through the REAL
|    events (TransferDispatched / TransferReceived fired by
|    TransferService AFTER commit) — no manual status writes anywhere;
|  - one-way, idempotent transitions (re-delivered events are no-ops);
|  - THE GATE: order reaches transfers_received exactly when EVERY item
|    is received_at_online (partial states keep it lower);
|  - shortage at online receiving (WF-7 discrepancy): the missing
|    garment's item stays transfer_dispatched, the order can never reach
|    the gate, the view derives the missing-at-online banner data with
|    the two resolution paths, and "cancel the order" (4.3) stays
|    available for the pure-shortage order — while a genuinely received
|    item still blocks (defensive anomaly coverage too);
|  - listener failures self-heal: the catch-and-log convention keeps
|    the transfer receive atomic, and resyncOrderStatus() re-derives
|    the drifted mirror (idempotent, band-guarded);
|  - TransferList shows the online-order linkage (deliverable 3)
|    without regressing the 3.12.8 branch-scope behavior.
|
| Authorization note: only the main-branch admin (or a user assigned to
| the destination branch WITH transfer.receive) may receive a transfer —
| online_team/online_supervisor do NOT hold transfer.receive in the
| Phase 1 permission matrix, so receives below use adminUser(). That is
| the permission reality this sync operates under, asserted by test too.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Inventory\Services\StockQueryService;
use App\Modules\Online\Http\Livewire\Orders\OnlineOrderView;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Online\Services\OnlineOrderNumberService;
use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Online\Services\OnlinePaymentService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Transfers\Events\TransferDispatched;
use App\Modules\Transfers\Events\TransferReceived;
use App\Modules\Transfers\Http\Livewire\Transfers\TransferList;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;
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
 * A confirmed (transfers_pending) order with $unitCount items — every
 * item one per-item transfer request through the REAL confirmation path
 * (ADR-006).
 */
function syncTestOrder(Product $product, int $unitCount = 1): OnlineOrder
{
    $staff = onlineTeamMember();

    $items = [];

    for ($i = 0; $i < $unitCount; $i++) {
        $items[] = ['product_id' => $product->id, 'final_price' => 1500.0];
    }

    $order = app(OnlineOrderService::class)->createOrder([
        'phone' => '01712000045',
        'customer_name' => 'Transfer Sync Customer',
        'payment_method' => 'cod',
        'items' => $items,
    ], $staff);

    return app(OnlineOrderService::class)->confirmOrder($order, $staff);
}

/**
 * Take ONE of the order's item transfers through the full pre-receive
 * lifecycle via the REAL Phase 3 service path (approve → dispatch).
 */
function approveAndDispatchTransfer(OnlineOrder $order, int $itemIndex, Branch $sourceBranch): TransferRequest
{
    $item = $order->fresh()->items()->orderBy('id')->get()->values()[$itemIndex];
    $transfer = TransferRequest::findOrFail($item->transfer_request_id);

    app(TransferService::class)->approve($transfer, supervisor($sourceBranch));
    $transfer = app(TransferService::class)->dispatch($transfer->fresh(), supervisor($sourceBranch));

    return $transfer->fresh();
}

/*
|--------------------------------------------------------------------------
| Dispatch sync — the lifecycle mirrors INTO the order
|--------------------------------------------------------------------------
*/

describe('dispatch sync — item/order mirror', function () {
    it('mirrors a dispatched online-bound transfer: item transfer_dispatched, order transfers_dispatched when every item is dispatched', function () {
        $product = Product::factory()->create();
        $g1 = availableGarmentAtBranch($this->b1, $product);
        $g2 = availableGarmentAtBranch($this->b1, $product);

        $order = syncTestOrder($product, 2);
        expect($order->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING);

        // Dispatch BOTH items' transfers through the real lifecycle.
        approveAndDispatchTransfer($order, 0, $this->b1);
        approveAndDispatchTransfer($order, 1, $this->b1);

        $items = $order->fresh()->items()->orderBy('id')->get();
        expect($items->every(fn ($item) => $item->status === OnlineOrderItem::STATUS_TRANSFER_DISPATCHED))->toBeTrue(
            'both items mirrored automatically by the dispatch sync'
        );
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_DISPATCHED);

        // The garments are physically in transit (the transfer service did
        // that) — the sync wrote ONLY the mirror, never garment state.
        expect(Garment::find($g1->id)->current_status)->toBe(Garment::STATUS_IN_TRANSIT);
        expect(Garment::find($g2->id)->current_status)->toBe(Garment::STATUS_IN_TRANSIT);
    });

    it('keeps a PARTIALLY dispatched order at transfers_pending — mixed item states, the composite is exact', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);
        availableGarmentAtBranch($this->b1, $product);
        availableGarmentAtBranch($this->b1, $product);

        $order = syncTestOrder($product, 3);

        // One of three transfers dispatched.
        approveAndDispatchTransfer($order, 1, $this->b1);

        $items = $order->fresh()->items()->orderBy('id')->get()->values();
        expect($items[1]->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_DISPATCHED);
        expect($items[0]->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_REQUESTED);
        expect($items[2]->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_REQUESTED);

        expect($order->fresh()->status)->toBe(
            OnlineOrder::STATUS_TRANSFERS_PENDING,
            'the order stays below the dispatched state while ANY item is still transfer_requested'
        );
    });

    it('re-delivered dispatch events are a NO-OP (idempotent, one-way)', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);

        $order = syncTestOrder($product, 1);
        $transfer = approveAndDispatchTransfer($order, 0, $this->b1);

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_DISPATCHED);
        expect($order->fresh()->items()->first()->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_DISPATCHED);

        $updateAuditsBefore = AuditLog::where('action', 'online_order.update')->count();

        // Re-delivery of the SAME event (the mirror already agrees).
        event(new TransferDispatched($transfer));
        event(new TransferDispatched($transfer));

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_DISPATCHED);
        expect($order->fresh()->items()->first()->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_DISPATCHED);
        expect(AuditLog::where('action', 'online_order.update')->count())->toBe(
            $updateAuditsBefore,
            'the agreeing mirror wrote nothing — no duplicate audit rows'
        );
    });

    it('a REGULAR Phase 3 transfer (no online_order_id) syncs NOTHING', function () {
        $product = Product::factory()->create();
        $physicalGarment = availableGarmentAtBranch($this->b1, $product);
        $targetGarment = availableGarmentAtBranch($this->b2, $product);

        // A real physical transfer B2 → B1 — not online-bound.
        $physical = app(TransferService::class)->createRequest(
            supervisor($this->b2),
            $this->b2,
            $this->b1,
            [$targetGarment->id],
        );
        app(TransferService::class)->approve($physical, supervisor($this->b2));
        app(TransferService::class)->dispatch($physical->fresh(), supervisor($this->b2));
        expect($physical->fresh()->online_order_id)->toBeNull();

        // The dispatch event resolved no linked order — nothing crashed,
        // nothing mirrored. The unrelated order's own mirror is untouched.
        $product2 = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product2);
        $order = syncTestOrder($product2, 1);
        expect($order->fresh()->items()->first()->transfer_request_id)->not()->toBe($physical->id);
        expect($order->fresh()->items()->first()->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_REQUESTED);
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING);
        expect($physicalGarment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE);
    });
});

/*
|--------------------------------------------------------------------------
| Receiving sync + the ready-for-dispatch gate (WF-8 step 5)
|--------------------------------------------------------------------------
*/

describe('receiving sync — the ready-for-dispatch gate', function () {
    it('runs the FULL happy path: confirm → approve → dispatch → receive, and only the sync moves the mirror', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);
        availableGarmentAtBranch($this->b1, $product);
        availableGarmentAtBranch($this->b1, $product);

        $order = syncTestOrder($product, 3);

        // Dispatch all three (mixed dispatch states exercised on the way).
        approveAndDispatchTransfer($order, 0, $this->b1);
        approveAndDispatchTransfer($order, 1, $this->b1);
        approveAndDispatchTransfer($order, 2, $this->b1);
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_DISPATCHED);

        // Receive each at the online channel — the admin is the only role
        // holding transfer.receive for online-bound requests (permission
        // matrix reality, asserted in its own test below).
        $receiver = adminUser();
        $this->actingAs($receiver);

        foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
            $transfer = TransferRequest::findOrFail($item->transfer_request_id);
            app(TransferService::class)->receive($transfer, $receiver, [$item->garment_id]);
        }

        $fresh = $order->fresh();
        expect($fresh->status)->toBe(
            OnlineOrder::STATUS_TRANSFERS_RECEIVED,
            'every item received_at_online — the gate fires exactly here'
        );
        $fresh->items->each(
            fn ($item) => expect($item->status)->toBe(OnlineOrderItem::STATUS_RECEIVED_AT_ONLINE)
        );

        // The transfer rows settled in 'received' — the mirror is DERIVED
        // from them; nothing in the sync wrote a transfer row.
        $fresh->items->each(function ($item) {
            expect(TransferRequest::find($item->transfer_request_id)->status)->toBe(TransferRequest::STATUS_RECEIVED);
        });

        // The gate produced exactly one online_order.update audit row per
        // composite move (pending→dispatched, dispatched→received).
        expect(AuditLog::where('action', 'online_order.update')
            ->where('reference_id', $order->id)
            ->where(fn ($q) => $q->where('new_values->status', OnlineOrder::STATUS_TRANSFERS_DISPATCHED)
                ->orWhere('new_values->status', OnlineOrder::STATUS_TRANSFERS_RECEIVED))
            ->count())->toBe(2);
    });

    it('keeps a PARTIALLY received order at transfers_dispatched — the gate fires only when EVERY item arrived', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);
        availableGarmentAtBranch($this->b1, $product);

        $order = syncTestOrder($product, 2);

        $transfer1 = approveAndDispatchTransfer($order, 0, $this->b1);
        $transfer2 = approveAndDispatchTransfer($order, 1, $this->b1);

        $receiver = adminUser();
        $this->actingAs($receiver);

        $items = $order->fresh()->items()->orderBy('id')->get()->values();

        app(TransferService::class)->receive($transfer1, $receiver, [$items[0]->garment_id]);

        $items = $order->fresh()->items()->orderBy('id')->get()->values();
        expect($items[0]->status)->toBe(OnlineOrderItem::STATUS_RECEIVED_AT_ONLINE);
        expect($items[1]->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_DISPATCHED);
        expect($order->fresh()->status)->toBe(
            OnlineOrder::STATUS_TRANSFERS_DISPATCHED,
            'one arrived item is not the gate — the sibling is still in transit'
        );

        app(TransferService::class)->receive($transfer2->fresh(), $receiver, [$items[1]->garment_id]);
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED);
    });

    it('re-delivered receive events are a NO-OP — the gate fired EXACTLY once', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);

        $order = syncTestOrder($product, 1);
        $transfer = approveAndDispatchTransfer($order, 0, $this->b1);

        $receiver = adminUser();
        $this->actingAs($receiver);
        $item = $order->fresh()->items()->first();
        app(TransferService::class)->receive($transfer, $receiver, [$item->garment_id]);

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED);

        $updateAuditsBefore = AuditLog::where('action', 'online_order.update')->count();
        $itemStatusesBefore = $order->fresh()->items()->pluck('status')->implode('|');

        // Re-delivery of the SAME receive event.
        event(new TransferReceived($transfer->fresh()));
        event(new TransferReceived($transfer->fresh()));

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED);
        expect($order->fresh()->items()->pluck('status')->implode('|'))->toBe($itemStatusesBefore);
        expect(AuditLog::where('action', 'online_order.update')->count())->toBe($updateAuditsBefore);
    });

    it('the sync band NEVER moves a cancelled order — no resurrection', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);
        availableGarmentAtBranch($this->b1, $product);

        $order = syncTestOrder($product, 2);

        // Cancel BEFORE any dispatch (the 4.3 pre-dispatch path — releases
        // both reservations).
        $cancelled = app(OnlineOrderService::class)->cancelOrder($order, onlineSupervisor(), 'Customer changed mind');
        expect($cancelled->fresh()->status)->toBe(OnlineOrder::STATUS_CANCELLED);

        // Stale dispatch/receive events for the (now cancelled) transfers —
        // the listener runs, the band guard rejects the mirror.
        foreach ($cancelled->fresh()->items as $item) {
            $transfer = TransferRequest::find($item->transfer_request_id);
            expect($transfer->status)->toBe(TransferRequest::STATUS_CANCELLED);

            event(new TransferDispatched($transfer));
            event(new TransferReceived($transfer));
        }

        expect($cancelled->fresh()->status)->toBe(
            OnlineOrder::STATUS_CANCELLED,
            'a cancelled order is never resurrected by a stale event'
        );
        $cancelled->fresh()->items->each(
            fn ($item) => expect($item->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_REQUESTED)
        );
    });
});

/*
|--------------------------------------------------------------------------
| Shortage at online receiving (WF-7 discrepancy) — the gate blocks,
| resolution paths stay open
|--------------------------------------------------------------------------
*/

describe('shortage at online receiving — WF-7 discrepancy', function () {
    it('leaves the missing item below the gate: order NEVER reaches transfers_received', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);
        availableGarmentAtBranch($this->b1, $product);

        $order = syncTestOrder($product, 2);

        $transfer1 = approveAndDispatchTransfer($order, 0, $this->b1);
        $transfer2 = approveAndDispatchTransfer($order, 1, $this->b1);

        $receiver = adminUser();
        $this->actingAs($receiver);
        $items = $order->fresh()->items()->orderBy('id')->get()->values();

        // Item 1 arrives normally.
        app(TransferService::class)->receive($transfer1, $receiver, [$items[0]->garment_id]);

        // Item 2 arrives WITH SHORTAGE: the expected garment is NOT in the
        // received set — WF-7 flags it missing (sanctioned movement) and the
        // transfer settles in discrepancy.
        app(TransferService::class)->receive($transfer2->fresh(), $receiver, [], 'Not found in the courier box');

        $shortedTransfer = TransferRequest::find($items[1]->transfer_request_id);
        expect($shortedTransfer->status)->toBe(TransferRequest::STATUS_DISCREPANCY);
        expect(Garment::find($items[1]->garment_id)->current_status)->toBe(
            Garment::STATUS_MISSING,
            'the WF-7 receive flagged the garment missing through the sanctioned movement path'
        );

        // THE GATE: the shorted item stays transfer_dispatched (derived
        // missing_at_online), the order can NEVER reach transfers_received.
        $items = $order->fresh()->items()->orderBy('id')->get()->values();
        expect($items[0]->status)->toBe(OnlineOrderItem::STATUS_RECEIVED_AT_ONLINE);
        expect($items[1]->status)->toBe(
            OnlineOrderItem::STATUS_TRANSFER_DISPATCHED,
            'the missing garment never became received_at_online'
        );
        expect($order->fresh()->status)->toBe(
            OnlineOrder::STATUS_TRANSFERS_DISPATCHED,
            'a shortage order is stuck BELOW the ready-for-dispatch gate'
        );
    });

    it('the order VIEW shows the shortage banner, the derived missing-at-online badge, and NO gate banner', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);
        availableGarmentAtBranch($this->b1, $product);

        $order = syncTestOrder($product, 2);

        $transfer1 = approveAndDispatchTransfer($order, 0, $this->b1);
        $transfer2 = approveAndDispatchTransfer($order, 1, $this->b1);

        $receiver = adminUser();
        $this->actingAs($receiver);
        $items = $order->fresh()->items()->orderBy('id')->get()->values();

        app(TransferService::class)->receive($transfer1, $receiver, [$items[0]->garment_id]);
        app(TransferService::class)->receive($transfer2->fresh(), $receiver, [], 'Missing on arrival');

        Livewire::actingAs(onlineSupervisor())
            ->test(OnlineOrderView::class, ['order' => $order->fresh()])
            ->assertSee('Shortage at online receiving')
            ->assertSee('Missing at online')
            ->assertSee('cancel the order')
            ->assertSee('replacement transfer')
            ->assertDontSee('Ready for courier dispatch');
    });

    it('the view shows the READY-FOR-DISPATCH gate banner exactly at transfers_received — and nothing before', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);
        availableGarmentAtBranch($this->b1, $product);

        $order = syncTestOrder($product, 2);

        $staff = onlineTeamMember();
        Livewire::actingAs($staff)
            ->test(OnlineOrderView::class, ['order' => $order->fresh()])
            ->assertDontSee('Ready for courier dispatch');

        $transfer1 = approveAndDispatchTransfer($order, 0, $this->b1);
        $transfer2 = approveAndDispatchTransfer($order, 1, $this->b1);

        Livewire::actingAs($staff)
            ->test(OnlineOrderView::class, ['order' => $order->fresh()])
            ->assertDontSee('Ready for courier dispatch');

        $receiver = adminUser();
        $this->actingAs($receiver);
        $items = $order->fresh()->items()->orderBy('id')->get()->values();
        app(TransferService::class)->receive($transfer1, $receiver, [$items[0]->garment_id]);
        app(TransferService::class)->receive($transfer2->fresh(), $receiver, [$items[1]->garment_id]);

        Livewire::actingAs($staff)
            ->test(OnlineOrderView::class, ['order' => $order->fresh()])
            ->assertSee('Ready for courier dispatch');
    });

    it('a genuinely RECEIVED item still blocks cancellation — but the PURE shortage order cancels (the documented resolution path)', function () {
        $receiver = adminUser();
        $this->actingAs($receiver);

        // Part 1 — mixed shortage order: one received item + one missing.
        // The RECEIVED garment is genuinely arrived: it blocks (named item)
        // — the shortage exception covers the MISSING item only.
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);
        availableGarmentAtBranch($this->b1, $product);

        $mixedOrder = syncTestOrder($product, 2);
        $transfer1 = approveAndDispatchTransfer($mixedOrder, 0, $this->b1);
        $transfer2 = approveAndDispatchTransfer($mixedOrder, 1, $this->b1);

        $items = $mixedOrder->fresh()->items()->orderBy('id')->get()->values();
        app(TransferService::class)->receive($transfer1, $receiver, [$items[0]->garment_id]);
        app(TransferService::class)->receive($transfer2->fresh(), $receiver, [], 'Missing on arrival');

        try {
            app(OnlineOrderService::class)->cancelOrder($mixedOrder->fresh(), onlineSupervisor(), 'Shortage resolution attempt');
            $this->fail('a genuinely received garment must still block cancellation');
        } catch (ValidationException $e) {
            $messages = collect($e->errors()['items'] ?? $e->errors())->implode(' ');
            // The RECEIVED transfer's request number is the named blocker
            // (toContain is variadic — a message-style second arg would be
            // treated as another needle, so the intent lives here).
            expect($messages)->toContain($transfer1->request_number);
        }

        // Part 2 — the PURE shortage order: its single item's garment went
        // missing; nothing is in flight or received; "cancel the order" is
        // the documented resolution path and must WORK.
        $product2 = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product2);

        $shortedOrder = syncTestOrder($product2, 1);
        $shortedTransfer = approveAndDispatchTransfer($shortedOrder, 0, $this->b1);

        $shortedItem = $shortedOrder->fresh()->items()->first();
        app(TransferService::class)->receive($shortedTransfer, $receiver, [], 'The whole box went missing');

        expect($shortedOrder->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_DISPATCHED);
        expect(Garment::find($shortedItem->garment_id)->current_status)->toBe(Garment::STATUS_MISSING);

        $cancelled = app(OnlineOrderService::class)->cancelOrder($shortedOrder->fresh(), onlineSupervisor(), 'Shortage — customer will reorder');
        expect($cancelled->status)->toBe(
            OnlineOrder::STATUS_CANCELLED,
            'the shortage order cancels through the documented resolution path'
        );

        // The shorted item keeps its trail under the cancelled order; the
        // garment stays missing (a shortage release is NOT a cancellation —
        // the WF-7 disposition owns that garment).
        expect($cancelled->fresh()->items()->first()->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_DISPATCHED);
        expect(Garment::find($shortedItem->garment_id)->current_status)->toBe(Garment::STATUS_MISSING);
        expect(TransferRequest::find($shortedTransfer->id)->status)->toBe(TransferRequest::STATUS_DISCREPANCY);
    });

    it('a discrepancy transfer whose garment is NOT missing (data anomaly) still blocks cancellation defensively', function () {
        $receiver = adminUser();
        $this->actingAs($receiver);

        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);

        $order = syncTestOrder($product, 1);
        $transfer = approveAndDispatchTransfer($order, 0, $this->b1);

        $item = $order->fresh()->items()->first();
        app(TransferService::class)->receive($transfer, $receiver, [], 'Discrepancy for investigation');

        expect($transfer->fresh()->status)->toBe(TransferRequest::STATUS_DISCREPANCY);

        // DATA ANOMALY: the garment did not arrive but is NOT flagged
        // missing (fixture manipulation — simulating corrupted physical
        // state; tests may do what the sanctioned path never would).
        Garment::whereKey($item->garment_id)->update(['current_status' => Garment::STATUS_IN_TRANSIT]);

        try {
            app(OnlineOrderService::class)->cancelOrder($order->fresh(), onlineSupervisor(), 'Anomaly probe');
            $this->fail('an anomaly discrepancy (garment not missing) must still block');
        } catch (ValidationException $e) {
            $messages = collect($e->errors()['items'] ?? $e->errors())->implode(' ');
            expect($messages)->toContain($transfer->request_number);
        }

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_DISPATCHED, 'the order is untouched');
    });
});

/*
|--------------------------------------------------------------------------
| Listener failure resilience — catch-and-log + resync self-heal
|--------------------------------------------------------------------------
*/

describe('listener failure resilience — resyncOrderStatus self-heal', function () {
    it('a failed receive sync does NOT corrupt the receive (atomic) — logged, then healed by resyncOrderStatus()', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);

        $order = syncTestOrder($product, 1);
        $transfer = approveAndDispatchTransfer($order, 0, $this->b1);

        $item = $order->fresh()->items()->first();
        $garmentId = (int) $item->garment_id;

        // Inject the failure INSIDE the sync: an anonymous subclass throws
        // only for syncFromTransferReceived — every other method (resync
        // below) runs the REAL rules, and the transfer receive itself is
        // untouched and stays atomic.
        $this->instance(
            OnlineOrderService::class,
            new class(app(CustomerService::class), app(StockQueryService::class), app(OnlineOrderNumberService::class), app(TransferService::class), app(InventoryMovementService::class), app(OnlinePaymentService::class)) extends OnlineOrderService
            {
                public function syncFromTransferReceived(TransferRequest $transfer): void
                {
                    throw new RuntimeException('injected sync failure');
                }
            },
        );

        Log::spy();

        $receiver = adminUser();
        $this->actingAs($receiver);

        // The receive must SUCCEED despite the listener failure —
        // catch-and-log (the audit-listener convention).
        $received = app(TransferService::class)->receive($transfer, $receiver, [$garmentId]);
        expect($received->status)->toBe(TransferRequest::STATUS_RECEIVED);
        expect(Garment::find($garmentId)->current_status)->toBe(Garment::STATUS_AVAILABLE, 'the receive landed at the online branch');

        // The failure was logged, not swallowed silently.
        Log::shouldHaveReceived('error')->times(1);

        // The mirror DRIFTED: the transfer is received but the item/order
        // were not updated (the sync threw before any write).
        expect($order->fresh()->items()->first()->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_DISPATCHED);
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_DISPATCHED);

        // SELF-HEAL: resyncOrderStatus re-derives from the committed
        // transfer state (no business write re-executed — the receive is
        // already durable).
        $service = app()->make(OnlineOrderService::class);
        $service->resyncOrderStatus($order->fresh());

        $fresh = $order->fresh();
        expect($fresh->items()->first()->status)->toBe(OnlineOrderItem::STATUS_RECEIVED_AT_ONLINE);
        expect($fresh->status)->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED);

        // The heal itself is idempotent: a second run writes nothing new.
        $auditsBefore = AuditLog::where('action', 'online_order.update')->count();
        $statusesBefore = $fresh->items()->pluck('status')->implode('|');
        $service->resyncOrderStatus($fresh);

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED);
        expect($order->fresh()->items()->pluck('status')->implode('|'))->toBe($statusesBefore);
        expect(AuditLog::where('action', 'online_order.update')->count())->toBe($auditsBefore);
    });

    it('resyncOrderStatus NEVER moves a cancelled order (band guard)', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);

        $order = syncTestOrder($product, 1);
        $cancelled = app(OnlineOrderService::class)->cancelOrder($order, onlineSupervisor(), 'Resync band probe');

        app(OnlineOrderService::class)->resyncOrderStatus($cancelled);

        expect($cancelled->fresh()->status)->toBe(OnlineOrder::STATUS_CANCELLED);
        $cancelled->fresh()->items->each(
            fn ($item) => expect($item->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_REQUESTED)
        );
    });
});

/*
|--------------------------------------------------------------------------
| TransferList cross-reference (deliverable 3) + permission reality
|--------------------------------------------------------------------------
*/

describe('TransferList cross-reference + receive authorization reality', function () {
    it('shows the linked online order on the online-bound transfer row (admin view) — regular transfers show no badge', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);

        $order = syncTestOrder($product, 1);
        $item = $order->fresh()->items()->first();
        $onlineTransfer = TransferRequest::findOrFail($item->transfer_request_id);
        expect((int) $onlineTransfer->online_order_id)->toBe((int) $order->id, 'confirmation populated the FK (Session 4.2)');

        // A regular Phase 3 transfer with NO online order.
        $regularGarment = availableGarmentAtBranch($this->b2, Product::factory()->create());
        $regular = app(TransferService::class)->createRequest(
            supervisor($this->b2),
            $this->b2,
            $this->b1,
            [$regularGarment->id],
        );

        $component = Livewire::actingAs(adminUser())
            ->test(TransferList::class)
            ->assertSee($onlineTransfer->request_number)
            ->assertSee($order->order_number)
            ->assertSee($regular->request_number);

        // The badge renders exactly ONCE — the regular transfer row shows
        // no online-order badge (deliverable 3: linkage, not clutter).
        expect(substr_count($component->html(), 'This transfer sources an online order'))->toBe(1);
    });

    it('the branch-scope behavior from 3.12.8 is NOT regressed: a branch user still sees only own-branch transfers', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);

        // Online-bound transfer (online channel ← B1).
        $order = syncTestOrder($product, 1);
        $item = $order->fresh()->items()->first();
        $onlineTransfer = TransferRequest::findOrFail($item->transfer_request_id);

        // B2 supervisor sees neither (B1 → online does not involve B2).
        Livewire::actingAs(supervisor($this->b2))
            ->test(TransferList::class)
            ->assertDontSee($onlineTransfer->request_number)
            ->assertDontSee($order->order_number);

        // B1 supervisor sees the transfer row (outgoing) — and its badge.
        Livewire::actingAs(supervisor($this->b1))
            ->test(TransferList::class)
            ->assertSee($onlineTransfer->request_number)
            ->assertSee($order->order_number);
    });

    it('online-bound receives: online_team is refused (no transfer.receive); the online SUPERVISOR receives since Session 5.7 — and the sync mirrors the receive', function () {
        // Session 5.7 update (docs/19 §2 rule 7 — recorded in the commit):
        // the docs/05 §4.1 matrix grants the online supervisor transfer
        // approve/dispatch/receive (the WF-11 route-back actors — the 5.6
        // @deferred(5.7) promise, landed with the UI session that operates
        // them). ONLINE TEAM still holds no transfer tokens, so the refusal
        // pins stay for them; the supervisor's receive now SUCCEEDS — and
        // the 4.5 sync listener mirrors the receive exactly as for an
        // admin receive (the sync cares about the transfer, not the actor).
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);

        $order = syncTestOrder($product, 1);
        $transfer = approveAndDispatchTransfer($order, 0, $this->b1);
        $item = $order->fresh()->items()->first();

        // Online team: no transfer.receive → AuthorizationException.
        expect(fn () => app(TransferService::class)->receive($transfer, onlineTeamMember(), [$item->garment_id]))
            ->toThrow(AuthorizationException::class);

        // Nothing was mirrored — the receive never happened.
        expect($order->fresh()->items()->first()->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_DISPATCHED);
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_DISPATCHED);

        // The online supervisor receives (the 5.7 grant) — the sync runs.
        app(TransferService::class)->receive($transfer->fresh(), onlineSupervisor(), [$item->garment_id]);

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED)
            ->and($order->fresh()->items()->first()->status)->toBe(OnlineOrderItem::STATUS_RECEIVED_AT_ONLINE);
    });
});
