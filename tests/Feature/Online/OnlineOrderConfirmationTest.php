<?php

/*
|--------------------------------------------------------------------------
| Session 4.2 — Online Orders: Confirmation & Multi-Branch Sourcing Core
|--------------------------------------------------------------------------
|
| Every acceptance criterion of docs/17 §4.2 gets a named test here
| (service level; the two-connection contention proofs live in
| tests/Concurrency/OnlineOrderConcurrencyTest.php — the same split
| Phase 3 uses, because RefreshDatabase's outer transaction hides
| committed fixtures from a second connection):
|
|  - confirmation is ONE atomic transaction: per-item transfer requests
|    created THROUGH TransferService::createRequest() (ADR-006), any
|    failure rolls back EVERYTHING (savepoint semantics proven with real
|    partial writes — the mocked TransferNumberService failure-injection
|    convention from Session 4.1);
|  - multi-branch sourcing: one order, 2+ source branches, per-item
|    transfers with correct source_branch_id (the roadmap's multi-branch
|    deliverable);
|  - live re-validation: the creation-time recommendation is a UI aid —
|    a stale B1 recommendation is ignored and live reality (B2) is used;
|  - per-item garment overrides (pin an exact garment) and their guards;
|  - zero-availability failure names product/size and leaves the order
|    untouched;
|  - re-confirm idempotency (state guard — no duplicate transfer requests);
|  - audit online_order.confirm inside the transaction; TransferRequested
|    (one per item) + OnlineOrderConfirmed exactly once AFTER commit,
|    nothing dispatched on failure (ADR-021 event orchestration);
|  - authorization: online team/supervisor/admin confirm; branch roles
|    are forbidden (docs/17 §3.5);
|  - reservation linkage: transfer_request-referenced projection rows
|    (ADR-006) and the ReservationBoard renders the counts;
|  - a closed fiscal year blocks confirmation.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Http\Livewire\Stock\ReservationBoard;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Online\Events\OnlineOrderConfirmed;
use App\Modules\Online\Events\OnlineOrderCreated;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Transfers\Events\TransferRequested;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferNumberService;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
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
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * A pending_confirmation order for one product via the real creation
 * service (Session 4.1 path) — the starting point of every confirmation.
 */
function confirmationTestOrder(Product $product, int $unitCount = 1, string $paymentMethod = 'cod'): OnlineOrder
{
    $staff = onlineTeamMember();

    $items = [];

    for ($i = 0; $i < $unitCount; $i++) {
        $items[] = ['product_id' => $product->id, 'final_price' => 1500.0];
    }

    return app(OnlineOrderService::class)->createOrder([
        'phone' => '01712000042',
        'customer_name' => 'Confirm Test Customer',
        'payment_method' => $paymentMethod,
        'items' => $items,
    ], $staff);
}

/*
|--------------------------------------------------------------------------
| Confirmation — WF-8 steps 2-3
|--------------------------------------------------------------------------
*/

describe('confirmation — WF-8 steps 2-3', function () {
    it('confirms a single-source order: one transfer request per item, items transfer_requested, order transfers_pending', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $product = Product::factory()->create();
        $g1 = availableGarmentAtBranch($this->b1, $product);
        $g2 = availableGarmentAtBranch($this->b1, $product);

        $order = confirmationTestOrder($product, 2);

        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff);

        expect($confirmed->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING);

        $items = $confirmed->items()->orderBy('id')->get();
        expect($items->count())->toBe(2);

        // Two units of the same product = TWO items = TWO per-item transfer
        // requests (ADR-006), each claiming a DIFFERENT garment.
        expect(TransferRequest::count())->toBe(2, 'per-item transfer requests, never one bulk request');
        expect($items->pluck('garment_id')->unique()->count())->toBe(2, 'one item = one garment unit');

        $items->each(function (OnlineOrderItem $item) {
            expect($item->status)->toBe(OnlineOrderItem::STATUS_TRANSFER_REQUESTED);
            expect($item->transfer_request_id)->not()->toBeNull();

            $transfer = TransferRequest::find($item->transfer_request_id);
            expect($transfer->from_branch_id)->toBe($item->source_branch_id);
            expect($transfer->to_branch_id)->toBe($this->onlineBranch->id);
            expect($transfer->online_order_id)->toBe($item->online_order_id, 'reverse order↔transfer link for the 4.5 sync');
            expect($transfer->status)->toBe(TransferRequest::STATUS_PENDING);

            expect(Garment::find($item->garment_id)->current_status)->toBe(Garment::STATUS_RESERVED);
        });
    });

    it('sources ONE order across multiple branches: three items, two branches, three per-item transfer requests', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $productA = Product::factory()->create();
        $productB = Product::factory()->create();
        $ga1 = availableGarmentAtBranch($this->b1, $productA);
        $ga2 = availableGarmentAtBranch($this->b1, $productA);
        $gb = availableGarmentAtBranch($this->b2, $productB); // only stock of B is at B2

        $staffCreator = onlineTeamMember();
        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000043',
            'payment_method' => 'cod',
            'items' => [
                ['product_id' => $productA->id, 'final_price' => 1000],
                ['product_id' => $productA->id, 'final_price' => 1000],
                ['product_id' => $productB->id, 'final_price' => 2000],
            ],
        ], $staffCreator);

        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staffCreator);

        expect($confirmed->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING);
        expect(TransferRequest::count())->toBe(3, 'the multi-branch deliverable: 2+ source branches, one transfer per item');

        $items = $confirmed->items()->orderBy('id')->get();

        // Items 1-2 source from B1, item 3 from B2 — each transfer from the
        // item's LIVE source branch to the online channel.
        expect($items[0]->source_branch_id)->toBe($this->b1->id);
        expect($items[1]->source_branch_id)->toBe($this->b1->id);
        expect($items[2]->source_branch_id)->toBe($this->b2->id);

        foreach ([$ga1, $ga2, $gb] as $garment) {
            expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_RESERVED);
        }

        $fromBranches = $confirmed->items()->get()->map(
            fn (OnlineOrderItem $item) => TransferRequest::find($item->transfer_request_id)->from_branch_id,
        )->unique()->values();
        expect($fromBranches->count())->toBe(2, 'two distinct source branches served one order');
    });

    it('honors a per-item garment override (pins the exact garment)', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $product = Product::factory()->create();
        $gLow = availableGarmentAtBranch($this->b1, $product);
        $gHigh = availableGarmentAtBranch($this->b1, $product);
        expect($gHigh->id)->toBeGreaterThan($gLow->id);

        $order = confirmationTestOrder($product, 1);
        $itemId = $order->items()->first()->id;

        // Auto-selection would pick gHigh (highest id); the override pins gLow.
        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff, [$itemId => $gLow->id]);

        $item = $confirmed->items()->first();
        expect($item->garment_id)->toBe($gLow->id, 'the pinned garment wins over auto-selection');
        expect(Garment::find($gLow->id)->current_status)->toBe(Garment::STATUS_RESERVED);
        expect(Garment::find($gHigh->id)->current_status)->toBe(Garment::STATUS_AVAILABLE, 'the unpinned garment is untouched');
    });

    it('rejects invalid overrides: foreign product and online-channel garments, with the order untouched', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $product = Product::factory()->create();
        $otherProduct = Product::factory()->create();
        $foreignGarment = availableGarmentAtBranch($this->b1, $otherProduct);
        $onlineGarment = availableGarmentAtBranch($this->onlineBranch, $product);

        $order = confirmationTestOrder($product, 1);
        $itemId = $order->items()->first()->id;

        // Override of another product's garment — rejected before any write.
        try {
            app(OnlineOrderService::class)->confirmOrder($order, $staff, [$itemId => $foreignGarment->id]);
            $this->fail('a pinned garment from another product must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['items'][0])->toContain('different product/size');
        }

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION);
        expect(TransferRequest::count())->toBe(0);

        // Override of a garment sitting ON the online channel — sourcing
        // from the online channel to itself is impossible (from == to).
        try {
            app(OnlineOrderService::class)->confirmOrder($order, $staff, [$itemId => $onlineGarment->id]);
            $this->fail('a pinned garment at the online branch must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['items'][0])->toContain('online channel branch');
        }

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION);
        expect(TransferRequest::count())->toBe(0);
        expect(Garment::find($onlineGarment->id)->current_status)->toBe(Garment::STATUS_AVAILABLE);
    });

    it('re-validates live stock: a stale B1 recommendation is ignored and the B2 garment is sourced', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $product = Product::factory()->create();
        $mover = supervisor($this->b1);
        $b2Receiver = supervisor($this->b2);
        $garment = availableGarmentAtBranch($this->b1, $product);

        // Creation stores the B1 recommendation (the only stock at the time).
        $order = confirmationTestOrder($product, 1);
        expect($order->items()->first()->source_branch_id)->toBe($this->b1->id, 'precondition: B1 recommended at creation');

        // The garment physically moves B1 → B2 through the REAL transfer
        // lifecycle (request → approve → dispatch → receive) — no shortcuts.
        $transfer = app(TransferService::class)->createRequest($mover, $this->b1, $this->b2, [$garment->id]);
        app(TransferService::class)->approve($transfer->fresh(), $mover);
        app(TransferService::class)->dispatch($transfer->fresh(), $mover);
        app(TransferService::class)->receive($transfer->fresh(), $b2Receiver, [$garment->id]);

        expect(Garment::find($garment->id)->current_branch_id)->toBe($this->b2->id);

        // Confirmation must use LIVE reality: the stored recommendation is
        // never trusted at write time (docs/17 §3.6 decision 7).
        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff);

        $item = $confirmed->items()->first();
        expect($item->source_branch_id)->toBe($this->b2->id, 'live reality replaces the stale recommendation');

        $confirmTransfer = TransferRequest::find($item->transfer_request_id);
        expect($confirmTransfer->from_branch_id)->toBe($this->b2->id);
        expect($confirmTransfer->to_branch_id)->toBe($this->onlineBranch->id);
        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_RESERVED);
    });
});

/*
|--------------------------------------------------------------------------
| Zero-availability failure + atomicity
|--------------------------------------------------------------------------
*/

describe('zero-availability failure + atomic rollback', function () {
    it('fails with a per-item message naming product/size when nothing is available anywhere — order untouched, zero writes', function () {
        Event::fake([OnlineOrderConfirmed::class, TransferRequested::class]);
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $product = Product::factory()->create();
        $sold = availableGarmentAtBranch($this->b1, $product);
        // The only unit of the product/size is sold BEFORE confirmation.
        $sold->update(['current_status' => Garment::STATUS_SOLD]);

        $order = confirmationTestOrder($product, 1);

        $auditsBefore = AuditLog::count();
        $transfersBefore = TransferRequest::count();
        $movementsBefore = InventoryMovement::count();

        try {
            app(OnlineOrderService::class)->confirmOrder($order, $staff);
            $this->fail('an item available nowhere must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['items'][0])->toContain('no available garment in any branch');
            expect($e->errors()['items'][0])->toContain((string) $product->code);
        }

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION);
        expect($order->fresh()->items()->first()->status)->toBe(OnlineOrderItem::STATUS_PENDING);
        expect($order->fresh()->items()->first()->garment_id)->toBeNull();
        expect(TransferRequest::count())->toBe($transfersBefore, 'zero transfer requests');
        expect(InventoryMovement::count())->toBe($movementsBefore, 'zero movements');
        expect(AuditLog::count())->toBe($auditsBefore, 'zero audit rows');
        Event::assertNotDispatched(OnlineOrderConfirmed::class);
        Event::assertNotDispatched(TransferRequested::class);
    });

    it('rolls back the WHOLE confirmation when a mid-transaction failure hits AFTER earlier items were reserved (savepoint semantics)', function () {
        Event::fake([OnlineOrderConfirmed::class, TransferRequested::class]);
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $productA = Product::factory()->create();
        $productB = Product::factory()->create();
        $ga = availableGarmentAtBranch($this->b1, $productA);
        $gb = availableGarmentAtBranch($this->b1, $productB);

        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000044',
            'payment_method' => 'cod',
            'items' => [
                ['product_id' => $productA->id, 'final_price' => 1000],
                ['product_id' => $productB->id, 'final_price' => 2000],
            ],
        ], onlineTeamMember());

        // Failure injection on the SECOND item's number generation: item 1
        // runs the FULL real path (transfer row + reservation movement +
        // projection + audit), then the transaction explodes — proving the
        // nested savepoint semantics of TransferService::createRequest
        // inside the outer confirmation transaction (docs/17 §3.6 decision 1;
        // same convention as Session 4.1's mid-transaction rollback test).
        $calls = 0;
        $this->mock(TransferNumberService::class, function ($mock) use (&$calls) {
            $mock->shouldReceive('generateNextRequestNumber')->andReturnUsing(function () use (&$calls) {
                $calls++;

                if ($calls === 2) {
                    throw new RuntimeException('simulated mid-confirmation failure');
                }

                return 'TR-25-9'.str_pad((string) $calls, 4, '0', STR_PAD_LEFT);
            });
        });

        expect(fn () => app(OnlineOrderService::class)->confirmOrder($order, $staff))
            ->toThrow(RuntimeException::class);

        // The whole confirmation is gone — not just the failed item.
        expect(TransferRequest::count())->toBe(0, 'item 1 transfer request destroyed by the outer rollback');
        expect(InventoryMovement::where('movement_type', 'reservation')->count())->toBe(0, 'item 1 reservation destroyed');
        expect(GarmentCurrentStock::whereNotNull('reservation_reference_id')->count())->toBe(0, 'projection rows restored');
        expect(Garment::find($ga->id)->current_status)->toBe(Garment::STATUS_AVAILABLE);
        expect(Garment::find($gb->id)->current_status)->toBe(Garment::STATUS_AVAILABLE);

        $fresh = $order->fresh();
        expect($fresh->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION, 'the transient confirmed state rolled back too');
        $fresh->items->each(function (OnlineOrderItem $item) {
            expect($item->status)->toBe(OnlineOrderItem::STATUS_PENDING);
            expect($item->transfer_request_id)->toBeNull();
            expect($item->garment_id)->toBeNull();
        });

        expect(AuditLog::where('action', 'online_order.confirm')->count())->toBe(0, 'action audit rolled back with the transaction');
        expect(AuditLog::where('action', 'transfer.request')->count())->toBe(0, 'engine audit rolled back too');
        Event::assertNotDispatched(OnlineOrderConfirmed::class);
        Event::assertNotDispatched(TransferRequested::class);
    });

    it('rejects re-confirmation of an already-confirmed order — no duplicate transfer requests, ever', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);
        availableGarmentAtBranch($this->b1, $product); // one unit per item

        $order = confirmationTestOrder($product, 2);
        app(OnlineOrderService::class)->confirmOrder($order, $staff);

        expect(TransferRequest::count())->toBe(2);

        try {
            app(OnlineOrderService::class)->confirmOrder($order->fresh(), $staff);
            $this->fail('re-confirming a transfers_pending order must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['status'][0])->toContain('pending_confirmation');
        }

        expect(TransferRequest::count())->toBe(2, 'no duplicate transfer requests');
        expect(InventoryMovement::where('movement_type', 'reservation')->count())->toBe(2, 'no duplicate reservations');
        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING);
    });

    it('rejects confirmation when the fiscal year is closed', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);

        $order = confirmationTestOrder($product, 1);

        FiscalYear::active()->first()->update(['is_closed' => true]);

        try {
            app(OnlineOrderService::class)->confirmOrder($order, $staff);
            $this->fail('a closed fiscal year must block confirmation');
        } catch (ValidationException $e) {
            expect($e->errors()['fiscal_year'][0])->toContain('active fiscal year');
        }

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION);
        expect(TransferRequest::count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Audit + event discipline (ADR-021)
|--------------------------------------------------------------------------
*/

describe('audit + event discipline (ADR-021)', function () {
    it('audits online_order.confirm inside the transaction and fires TransferRequested per item + OnlineOrderConfirmed exactly once after commit', function () {
        Event::fake([TransferRequested::class, OnlineOrderConfirmed::class, OnlineOrderCreated::class]);
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);
        availableGarmentAtBranch($this->b1, $product);

        $order = confirmationTestOrder($product, 2);

        Event::assertNotDispatched(OnlineOrderConfirmed::class);
        Event::assertDispatchedTimes(OnlineOrderCreated::class, 1);

        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff);

        // Action audit — written inside the transaction (it survived the
        // commit), category online, actor recorded.
        $audit = AuditLog::where('action', 'online_order.confirm')
            ->where('reference_type', 'online_order')
            ->where('reference_id', $confirmed->id)
            ->first();

        expect($audit)->not()->toBeNull('the explicit confirm audit exists');
        expect($audit->category)->toBe('online');
        expect($audit->user_id)->toBe($staff->id);
        expect($audit->previous_values['status'])->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION);
        expect($audit->new_values['status'])->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING);
        expect($audit->new_values['item_count'])->toBe(2);
        expect($audit->new_values['transfer_request_ids'])->toBeArray()->toHaveCount(2);

        // Domain events — exactly one TransferRequested PER ITEM (re-fired
        // after the outer commit; never dispatched inside the savepoints).
        Event::assertDispatchedTimes(TransferRequested::class, 2);

        $transferIds = $confirmed->items()->pluck('transfer_request_id')->all();
        $eventedIds = [];
        Event::assertDispatched(TransferRequested::class, function (TransferRequested $e) use (&$eventedIds) {
            $eventedIds[] = $e->request->id;

            return true;
        });
        expect($eventedIds)->toEqualCanonicalizing($transferIds, 'one event per created transfer request');

        Event::assertDispatchedTimes(OnlineOrderConfirmed::class, 1);
        Event::assertDispatched(OnlineOrderConfirmed::class, fn (OnlineOrderConfirmed $e) => $e->orderId === $confirmed->id
            && $e->itemCount === 2);
    });

    it('does not fire TransferRequested or OnlineOrderConfirmed when confirmation fails validation', function () {
        Event::fake([TransferRequested::class, OnlineOrderConfirmed::class]);
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $product = Product::factory()->create(); // no stock anywhere
        $order = confirmationTestOrder($product, 1);

        expect(fn () => app(OnlineOrderService::class)->confirmOrder($order, $staff))
            ->toThrow(ValidationException::class);

        Event::assertNotDispatched(TransferRequested::class);
        Event::assertNotDispatched(OnlineOrderConfirmed::class);
    });
});

/*
|--------------------------------------------------------------------------
| Authorization — docs/17 §3.5 matrix
|--------------------------------------------------------------------------
*/

describe('authorization — docs/17 §3.5 matrix', function () {
    it('allows online team, online supervisor and main branch admin to confirm', function () {
        $product = Product::factory()->create();

        foreach ([
            onlineTeamMember(),
            onlineSupervisor(),
            adminUser(),
        ] as $actor) {
            availableGarmentAtBranch($this->b1, $product);
            $order = confirmationTestOrder($product, 1);

            $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $actor);

            expect($confirmed->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING);
        }

        expect(TransferRequest::count())->toBe(3);
    });

    it('forbids branch supervisors and salespersons (AuthorizationException), leaving the order untouched', function () {
        $product = Product::factory()->create();
        availableGarmentAtBranch($this->b1, $product);

        foreach ([supervisor($this->b1), salesperson($this->b1)] as $actor) {
            $order = confirmationTestOrder($product, 1);

            expect(fn () => app(OnlineOrderService::class)->confirmOrder($order, $actor))
                ->toThrow(AuthorizationException::class);

            expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION);
        }

        expect(TransferRequest::count())->toBe(0, 'no reservations by an unauthorized role');
        expect(InventoryMovement::where('movement_type', 'reservation')->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Reservation linkage — transfer-backed (ADR-006) + board
|--------------------------------------------------------------------------
*/

describe('reservation linkage — transfer-backed (ADR-006)', function () {
    it('reserves via transfer_request references — projection, ReservationBoard and ledger agree', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $product = Product::factory()->create();
        $garment = availableGarmentAtBranch($this->b1, $product);

        $order = confirmationTestOrder($product, 1);
        $confirmed = app(OnlineOrderService::class)->confirmOrder($order, $staff);

        $item = $confirmed->items()->first();
        $transfer = TransferRequest::find($item->transfer_request_id);

        // Projection: transfer_request-referenced (ADR-006 — there is NO
        // reservation_reference_type = 'online_order' row in this phase).
        $projection = GarmentCurrentStock::find($garment->id);
        expect($projection->reservation_reference_type)->toBe('transfer_request');
        expect((int) $projection->reservation_reference_id)->toBe($transfer->id);

        // Ledger: one reservation movement per garment, transfer-referenced.
        $movement = InventoryMovement::where('garment_id', $garment->id)
            ->where('movement_type', 'reservation')
            ->first();
        expect($movement->reference_type)->toBe('transfer_request');
        expect((int) $movement->reference_id)->toBe($transfer->id);
        expect((int) $movement->performed_by)->toBe($staff->id);

        // ReservationBoard — the Phase 3 board is forward-compatible WITHOUT
        // modification (docs/17 §3.3): it renders the reserved garment and
        // resolves the reference to the transfer request number.
        Livewire::test(ReservationBoard::class)
            ->assertSee($garment->barcode)
            ->assertSee($transfer->request_number);
    });
});
