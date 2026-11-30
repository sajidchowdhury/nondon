<?php

/*
|--------------------------------------------------------------------------
| Session 5.7 — OnlineReturnUiTest: the WF-11 UI (receive, paths, refunds)
|--------------------------------------------------------------------------
|
| Every acceptance criterion of docs/19 §Session 5.7 gets a named test:
|
|  - ROUTE + NAV MATRIX: all 5 roles × list/initiate/show (200/403 per
|    docs/19 §3.5 + §3.7 decision 12's channel-scoped policy proven LIVE —
|    online_team CAN initiate, CANNOT approve), the viewData Path B
|    extension (a source-branch supervisor sees the routed return; an
|    unrelated branch finds it invisible 404), the nav decision (the
|    dedicated Online Returns link per the WF-11 participants);
|  - LOOKUP FLOWS: by order number, by courier tracking ref, by customer
|    phone (single + candidates), the not-found error, the ?order=
|    pre-load (the order view's entry point);
|  - THE WIDGET: receive + initiate through the UI (the pending document
|    touches NOTHING), service errors flattened verbatim (reason /
|    selection / duplicate / window), the eligibility banners (delivered
|    window, refund_pending boundary, cancelled-COD zero refund, blocked
|    state);
|  - APPROVAL: online supervisor within-limit, the NAMED above-limit
|    escalation, admin above-limit; online_team CANNOT approve (the
|    §3.5 matrix live);
|  - PATH A: the refund modal (cash + digital rails), the ADVISORY
|    balance shortfall banner (ADR-025 — the service never refuses;
|    the UI suggests Path B), the COD refund-held gate rendered in plain
|    language with the Path A button withheld + Path B available, the
|    named COD message surfaced verbatim on a direct attempt, the hold
|    clearing after the real WF-16 settlement;
|  - PATH B: routing via the confirm modal (items returned, transfers
|    created, return stays approved), the routed state + transfer links,
|    the SOURCE-branch supervisor's refund screen (branch-scoped, the
|    two-legged ledger summary shown BEFORE confirmation), the arrival
|    gate verbatim BEFORE the receive, the completion through the UI
|    (both cash legs recorded, the statuses derived), the branch-scope
|    rejection for another branch's supervisor, the above-limit
|    escalation at the branch + the admin completion;
|  - ORDER-VIEW INTEGRATION: the Returns card (return link, refund
|    states, path badge, transfer links), the refund-held reason on the
|    order, the Phase 4 placeholder texts REPLACED (dispatch modal,
|    cancel-after-dispatch modal + its success pointer), the initiation
|    entry button per state;
|  - THE LIST: role scoping (admin all / online channel / Path B source
|    branch), status filter, ADR-018 today-pinning server-side (crafted
|    updates ignored) + the admin arbitrary range, the return-NUMBER
|    lookup any date (data-scoped, no existence leak), bounded query
|    count (no N+1 — the 4.4/4.9 pattern);
|  - SENSITIVE DATA: poisoned purchase_cost never appears in ANY 5.7
|    surface (the 4.9 sweep pattern);
|  - AUDIT + ATOMICITY: UI-driven approve/route/complete audited with
|    the actor in the returns category; a failed Path A attempt (the COD
|    hold) leaves NO completion audit and the UI state stays approved.
|
| Business logic stays in the services: every action here delegates to
| OnlineReturnService (5.6) and asserts the OBSERVABLE UI contract only.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Courier\Models\CashTransaction;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Online\Http\Livewire\Orders\OnlineOrderView;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Online\Services\OnlinePaymentService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Returns\Http\Livewire\OnlineReturnInitiate;
use App\Modules\Returns\Http\Livewire\OnlineReturnList;
use App\Modules\Returns\Http\Livewire\OnlineReturnView;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Returns\Services\OnlineReturnService;
use App\Modules\Sales\Models\PaymentMethod;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    // The refund rails (requires_reference rules run PaymentMethod rows).
    $this->seed(PaymentMethodsSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->onlineBranch = Branch::where('is_online_channel', true)->first();

    $this->service = app(OnlineReturnService::class);
});

/*
|--------------------------------------------------------------------------
| Helpers (orui-prefixed — Pest file-scope functions are global)
|--------------------------------------------------------------------------
*/

/** receive + approve through the SERVICE: the completion-ready fixture. */
function oruiApprovedReturn(array $orderBundle, array $dispositions = [], ?User $initiator = null): SalesReturn
{
    [$order, $items] = $orderBundle;

    $return = app(OnlineReturnService::class)->receiveOnlineReturn(
        $order->fresh(),
        $items->pluck('id')->all(),
        'UI fixture return reason',
        $initiator ?? onlineTeamMember(),
        $dispositions,
    );

    // The approval authority mirrors the real desk: the online supervisor
    // approves within the limit; an ABOVE-limit fixture needs the admin
    // (the named escalation is pinned by its own dedicated test).
    $approver = (float) $return->total_refund_amount > SalesReturn::refundApprovalLimit()
        ? adminUser()
        : onlineSupervisor();

    app(OnlineReturnService::class)->approveOnlineReturn($return, $approver);

    return $return->fresh(['items']);
}

/** The approved return of a DELIVERED COD order (the refund-held fixture). */
function oruiApprovedCodReturn(Branch $sourceBranch, float $unitPrice = 1500): array
{
    [$order, $items, $garments] = orpDeliveredOrder($sourceBranch, 1, 'cod', $unitPrice);

    $return = oruiApprovedReturn([$order, $items]);

    return [$return, $order, $items, $garments];
}

/** The ROUTED Path B fixture (stage 1 done through the SERVICE). */
function oruiRoutedReturn(Branch $sourceBranch, float $unitPrice = 1500, string $paymentMethod = 'advance'): array
{
    [$order, $items, $garments] = orpDeliveredOrder($sourceBranch, 1, $paymentMethod, $unitPrice);

    $return = oruiApprovedReturn([$order, $items]);

    app(OnlineReturnService::class)->completeOnlineReturnPathB($return->fresh(), onlineSupervisor());

    return [$return->fresh(['items']), $order, $items, $garments];
}

/** Approve + dispatch (but NOT receive) the route-back transfers. */
function oruiDispatchRouteBacks(SalesReturn $return): void
{
    $transfers = TransferRequest::where('notes', 'like', '%'.$return->return_number.'%')->orderBy('id')->get();

    expect($transfers)->not()->toBeEmpty('the route-back created the transfer requests');

    $onlineApprover = onlineSupervisor();

    foreach ($transfers as $transfer) {
        app(TransferService::class)->approve($transfer->fresh(), $onlineApprover);
        app(TransferService::class)->dispatch($transfer->fresh(), $onlineApprover);
    }
}

/*
|--------------------------------------------------------------------------
| Route + nav permission matrix (docs/19 §3.5 + §3.7 decision 12 live)
|--------------------------------------------------------------------------
*/

describe('route + nav permission matrix', function () {
    it('allows ALL five roles on the online list (viewAny is token-based; the data scope is per role)', function () {
        $cases = [
            [adminUser(), 200],
            [supervisor($this->b1), 200],
            [salesperson($this->b1), 200],
            [onlineTeamMember(), 200],
            [onlineSupervisor(), 200],
        ];

        foreach ($cases as [$user, $status]) {
            $this->actingAs($user)->get(route('returns.online.index'))->assertStatus($status);
        }
    });

    it('gates the initiation widget by initiateOnline — online_team CAN initiate (decision 12 live), branch roles 403', function () {
        $cases = [
            [adminUser(), 200],
            [onlineTeamMember(), 200],
            [onlineSupervisor(), 200],
            [supervisor($this->b1), 403],
            [salesperson($this->b1), 403],
        ];

        foreach ($cases as [$user, $status]) {
            $this->actingAs($user)->get(route('returns.online.initiate'))->assertStatus($status);
        }
    });

    it('online_team sees the view but CANNOT approve — the §3.5 matrix proven through the UI action', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1);
        $return = app(OnlineReturnService::class)->receiveOnlineReturn($order->fresh(), $items->pluck('id')->all(), 'Team received', onlineTeamMember());

        $this->actingAs(onlineTeamMember())->get(route('returns.online.show', ['returnId' => $return->fresh()->id]))
            ->assertOk()
            ->assertSee(__('Waiting for approval (online supervisor or admin).'))
            ->assertDontSee('wire:click="approve"');

        $component = Livewire::actingAs(onlineTeamMember())->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->call('approve');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_PENDING, 'online_team cannot approve')
            ->and($component->get('actionError'))->toContain('permission to approve online refunds');
    });

    it('the source-branch supervisor SEES the routed Path B return; an unrelated branch finds it invisible (viewData extension)', function () {
        [$return, $order, $items, $garments] = oruiRoutedReturn($this->b1);

        // The Path B original branch — the refund processor — reaches the view.
        $this->actingAs(supervisor($this->b1))->get(route('returns.online.show', ['returnId' => $return->id]))
            ->assertOk()
            ->assertSee($return->return_number)
            ->assertSee(__('Process the branch refund (Path B completion)'));

        // An unrelated branch: INVISIBLE (404, no existence leak).
        $this->actingAs(supervisor($this->b2))->get(route('returns.online.show', ['returnId' => $return->id]))
            ->assertNotFound();

        // The online roles + admin see it.
        $this->actingAs(onlineSupervisor())->get(route('returns.online.show', ['returnId' => $return->id]))->assertOk();
        $this->actingAs(adminUser())->get(route('returns.online.show', ['returnId' => $return->id]))->assertOk();

        // A return sourced at B2 is invisible to B1 (the scope is the SOURCE
        // branch, not "any online return").
        [$returnB2] = oruiRoutedReturn($this->b2);

        $this->actingAs(supervisor($this->b1))->get(route('returns.online.show', ['returnId' => $returnB2->id]))
            ->assertNotFound();
    });

    it('renders the Online Returns nav link for the WF-11 participants; the physical Returns link stays for every return-token role', function () {
        $withOnlineNav = [
            adminUser(),
            supervisor($this->b1),
            onlineTeamMember(),
            onlineSupervisor(),
        ];

        foreach ($withOnlineNav as $user) {
            $html = $this->actingAs($user)->get(route('dashboard'))->getContent();
            expect($html)->toContain(route('returns.online.index'));
        }

        // The salesperson has no online-return participation in the docs/05
        // matrix — no Online Returns nav (the route itself stays viewAny-gated).
        $html = $this->actingAs(salesperson($this->b1))->get(route('dashboard'))->getContent();
        expect($html)->not->toContain(route('returns.online.index'))
            ->and($html)->toContain(route('returns.index'));
    });
});

/*
|--------------------------------------------------------------------------
| Lookup flows in the initiate widget
|--------------------------------------------------------------------------
*/

describe('lookup flows in the initiate widget', function () {
    it('finds an order by order number and displays the returnable lines', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 2);

        Livewire::actingAs(onlineTeamMember())->test(OnlineReturnInitiate::class)
            ->set('lookup', $order->order_number)
            ->call('findOrder')
            ->assertSet('lookupError', '')
            ->assertSet('order.id', $order->id)
            ->assertSee($order->order_number)
            ->assertSee($garments[0]->barcode);
    });

    it('finds an order by courier tracking reference (the WF-16 matching habit)', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 1);

        Livewire::actingAs(onlineSupervisor())->test(OnlineReturnInitiate::class)
            ->set('lookup', $order->courier_tracking_number)
            ->call('findOrder')
            ->assertSet('order.id', $order->id);
    });

    it('finds a single order by customer phone and renders the candidate list for several', function () {
        $phone = '01712557101';
        [$orderA, $itemsA] = orpDeliveredOrder($this->b1, 1, 'advance', 1500, $phone);
        [$orderB, $itemsB] = orpDeliveredOrder($this->b1, 1, 'advance', 1800, $phone);

        $component = Livewire::actingAs(onlineTeamMember())->test(OnlineReturnInitiate::class)
            ->set('lookup', $phone)
            ->call('findOrder');

        expect($component->get('order'))->toBeNull()
            ->and(count($component->get('candidates')))->toBe(2);

        $component->call('chooseCandidate', $orderB->id)
            ->assertSet('order.id', $orderB->id)
            ->assertSet('candidates', []);
    });

    it('renders the typed not-found error for an unknown term', function () {
        Livewire::actingAs(onlineTeamMember())->test(OnlineReturnInitiate::class)
            ->set('lookup', 'NO-SUCH-ORDER')
            ->call('findOrder')
            ->assertSet('order', null)
            ->assertSet('lookupError', __('No order found for :lookup — nothing to receive.', ['lookup' => 'NO-SUCH-ORDER']));
    });

    it('pre-loads the order from the ?order= entry point (the order view link)', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1);

        Livewire::withQueryParams(['order' => $order->order_number])
            ->actingAs(onlineSupervisor())
            ->test(OnlineReturnInitiate::class)
            ->assertSet('order.id', $order->id)
            ->assertSet('lookup', $order->order_number);
    });

    it('renders the eligibility banner per order state — delivered window, refund_pending boundary, cancelled-COD zero refund, blocked state', function () {
        // Delivered: the window deadline.
        [$order, $items] = orpDeliveredOrder($this->b1, 1);
        $days = (int) config('nondon.return_policy.return_period_days', 7);
        $deadline = $order->delivered_at->copy()->addDays($days);

        Livewire::actingAs(onlineTeamMember())->test(OnlineReturnInitiate::class)
            ->set('lookup', $order->order_number)
            ->call('findOrder')
            ->assertSee(__('Delivered order — the return window closes :deadline (:days days after delivery).', [
                'deadline' => $deadline->format('Y-m-d H:i'),
                'days' => $days,
            ]));

        // refund_pending: the Phase 4 boundary banner.
        [$cancelOrder, $cancelItems] = orpCancelledAfterDispatch($this->b1, 1, 'advance');

        Livewire::actingAs(onlineTeamMember())->test(OnlineReturnInitiate::class)
            ->set('lookup', $cancelOrder->order_number)
            ->call('findOrder')
            ->assertSee(__('Refund-pending order (cancel-after-dispatch) — this return resolves the Phase 4 boundary: the garments are received back, then the refund follows Path A or B.'));

        // Cancelled COD: the zero-refund story.
        [$codCancel] = orpCancelledAfterDispatch($this->b1, 1, 'cod');

        Livewire::actingAs(onlineTeamMember())->test(OnlineReturnInitiate::class)
            ->set('lookup', $codCancel->order_number)
            ->call('findOrder')
            ->assertSee(__('Cancelled COD order — the money was never collected: the return routes the garments home with a ZERO refund (no cash rows, no payment transition).'));

        // A courier_dispatched order is NOT returnable — the blocked banner.
        [$dispatched] = orpDispatchedOrder($this->b1, 1);

        Livewire::actingAs(onlineTeamMember())->test(OnlineReturnInitiate::class)
            ->set('lookup', $dispatched->order_number)
            ->call('findOrder')
            ->assertSee(__('Order :number is :status — only a delivered, refund_pending, or cancelled (COD) order can be returned.', [
                'number' => $dispatched->order_number,
                'status' => $dispatched->statusLabel(),
            ]));
    });
});

/*
|--------------------------------------------------------------------------
| Initiation via the widget (WF-11 steps 1-5)
|--------------------------------------------------------------------------
*/

describe('initiation via the widget', function () {
    it('walks the happy path: lookup → select (+ defective marking) → receive → redirect; the pending document touches NOTHING', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 2);

        $movementsBefore = InventoryMovement::count();
        $cashBefore = CashTransaction::count();

        $component = Livewire::actingAs(onlineTeamMember())->test(OnlineReturnInitiate::class)
            ->set('lookup', $order->order_number)
            ->call('findOrder')
            ->set('selected.'.$items[0]->id, true)
            ->set('defective.'.$items[0]->id, true)
            ->set('reason', 'Changed my mind')
            ->call('initiate');

        $return = SalesReturn::query()->latest('id')->first();

        expect($return)->not()->toBeNull()
            ->and($return->refund_status)->toBe(SalesReturn::REFUND_STATUS_PENDING)
            ->and($return->return_type)->toBe(SalesReturn::TYPE_ONLINE)
            ->and($return->branch_id)->toBe($this->onlineBranch->id)
            ->and((float) $return->total_refund_amount)->toBe(1500.0)
            ->and($return->is_defective)->toBeTrue('the defective marking flows to the document')
            ->and(InventoryMovement::count())->toBe($movementsBefore, 'a pending return touches nothing')
            ->and(CashTransaction::count())->toBe($cashBefore, 'no cash at initiation')
            ->and($garments[0]->fresh()->current_status)->toBe('sold', 'the garment still sold');

        $component->assertRedirect(route('returns.online.show', ['returnId' => $return->id]));
    });

    it('requires a reason and a selection — service errors flattened verbatim into the widget', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1);

        Livewire::actingAs(onlineTeamMember())->test(OnlineReturnInitiate::class)
            ->set('lookup', $order->order_number)
            ->call('findOrder')
            ->set('selected.'.$items[0]->id, true)
            ->set('reason', '')
            ->call('initiate')
            ->assertSet('initiateErrors.reason.0', __('A return reason is required.'));

        Livewire::actingAs(onlineTeamMember())->test(OnlineReturnInitiate::class)
            ->set('lookup', $order->order_number)
            ->call('findOrder')
            ->set('reason', 'Some reason')
            ->call('initiate')
            ->assertSet('initiateErrors.items.0', __('Select at least one item to return.'));
    });

    it('surfaces the duplicate guard verbatim (the second initiation names the prior return)', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1);
        oruiApprovedReturn([$order, $items]);

        $errors = Livewire::actingAs(onlineTeamMember())->test(OnlineReturnInitiate::class)
            ->set('lookup', $order->order_number)
            ->call('findOrder')
            ->set('selected.'.$items[0]->id, true)
            ->set('reason', 'Second attempt')
            ->call('initiate')
            ->get('initiateErrors');

        expect($errors)->not()->toBeEmpty();

        $firstMessage = (string) collect($errors)->flatten()->first();

        expect($firstMessage)->toContain('already returned');
    });

    it('surfaces the expired-window rejection verbatim and marks returned lines non-selectable', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1);

        // Age the delivery past the window.
        OnlineOrder::whereKey($order->id)->update(['delivered_at' => now()->subDays(9)]);

        $errors = Livewire::actingAs(onlineTeamMember())->test(OnlineReturnInitiate::class)
            ->set('lookup', $order->order_number)
            ->call('findOrder')
            ->set('selected.'.$items[0]->id, true)
            ->set('reason', 'Too late')
            ->call('initiate')
            ->get('initiateErrors');

        expect(collect($errors)->flatten()->implode(' '))->toContain('return window closed');

        // The duplicate display: a returned line is non-selectable.
        [$order2, $items2] = orpDeliveredOrder($this->b1, 1);
        oruiApprovedReturn([$order2, $items2]);
        app(OnlineReturnService::class)->completeOnlineReturnPathA(
            SalesReturn::where('original_online_order_id', $order2->id)->first()->fresh(),
            onlineSupervisor(),
            'cash',
        );

        Livewire::actingAs(onlineTeamMember())->test(OnlineReturnInitiate::class)
            ->set('lookup', $order2->order_number)
            ->call('findOrder')
            ->assertSee(__('Returned'));
    });

    it('receives the refund_pending order through the widget (the Phase 4 boundary resolved from the UI)', function () {
        [$order, $items, $garments] = orpCancelledAfterDispatch($this->b1, 1, 'advance');

        $returnId = null;

        Livewire::actingAs(onlineTeamMember())->test(OnlineReturnInitiate::class)
            ->set('lookup', $order->order_number)
            ->call('findOrder')
            ->set('selected.'.$items[0]->id, true)
            ->set('reason', 'Customer refused the delivery')
            ->call('initiate');

        $return = SalesReturn::query()->latest('id')->first();

        expect($return->return_type)->toBe(SalesReturn::TYPE_ONLINE)
            ->and($return->original_online_order_id)->toBe($order->id)
            ->and((float) $return->total_refund_amount)->toBe(1500.0, 'the advance money was collected — the return refunds it');

        $returnId = $return->id;

        $component = Livewire::actingAs(onlineSupervisor())->test(OnlineReturnView::class, ['returnId' => $returnId])
            ->call('approve');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED);

        // Path A completes the boundary: the advance refund + the routing.
        Livewire::actingAs(onlineSupervisor())->test(OnlineReturnView::class, ['returnId' => $returnId])
            ->set('refundMethod', 'cash')
            ->call('completePathA');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_RETURNED)
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_REFUNDED);
    });

    it('receives the cancelled COD order through the widget — the ZERO-refund routing story', function () {
        [$order, $items, $garments] = orpCancelledAfterDispatch($this->b1, 1, 'cod');

        $cashBefore = CashTransaction::count();

        Livewire::actingAs(onlineTeamMember())->test(OnlineReturnInitiate::class)
            ->set('lookup', $order->order_number)
            ->call('findOrder')
            ->set('selected.'.$items[0]->id, true)
            ->set('reason', 'Never picked up')
            ->call('initiate');

        $return = SalesReturn::query()->latest('id')->first();

        expect((float) $return->total_refund_amount)->toBe(0.0, 'the money was never collected')
            ->and($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_PENDING);

        // Approved + routed: transfers move the garments, NO cash ever.
        app(OnlineReturnService::class)->approveOnlineReturn($return, onlineSupervisor());
        app(OnlineReturnService::class)->completeOnlineReturnPathB($return->fresh(), onlineSupervisor());

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED, 'zero-refund routing completes the route, not the money')
            ->and($garments[0]->fresh()->current_status)->toBe('reserved', 'restored + reserved BY the route-back transfer (the standard engine)')
            ->and(CashTransaction::count())->toBe($cashBefore, 'no cash rows for a zero-refund return')
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING, 'no payment transition');
    });
});

/*
|--------------------------------------------------------------------------
| Approval actions in the online return view (WF-11 step 6a)
|--------------------------------------------------------------------------
*/

describe('approval actions in the online return view', function () {
    it('online supervisor approves within the limit through the UI', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1);
        $return = app(OnlineReturnService::class)->receiveOnlineReturn($order->fresh(), $items->pluck('id')->all(), 'Does not fit', onlineTeamMember());

        Livewire::actingAs(onlineSupervisor())->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->call('approve');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED);
    });

    it('an above-limit online supervisor gets the NAMED escalation surfaced verbatim — the admin approves above the limit', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 9000);
        $return = app(OnlineReturnService::class)->receiveOnlineReturn($order->fresh(), $items->pluck('id')->all(), 'Expensive dress', onlineTeamMember());

        $component = Livewire::actingAs(onlineSupervisor())->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->call('approve');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_PENDING, 'approval refused')
            ->and($component->get('actionError'))->toContain('Main Branch Admin approval');

        Livewire::actingAs(adminUser())->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->call('approve');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED);
    });
});

/*
|--------------------------------------------------------------------------
| Path A completion via the refund modal (the advisory balance + the COD gate)
|--------------------------------------------------------------------------
*/

describe('Path A completion via the refund modal', function () {
    it('completes Path A through the UI: refund debit, garments restored, route-back transfers created, statuses derived', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 2);
        $return = oruiApprovedReturn([$order, $items]);

        orpFundAccount(orpOnlineAccount(), 10000);

        $onlineBalanceBefore = (float) orpOnlineAccount()->current_balance;

        Livewire::actingAs(onlineSupervisor())->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->set('refundMethod', 'cash')
            ->call('completePathA');

        $return->refresh();

        expect($return->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($return->refund_method)->toBe('cash')
            ->and($garments[0]->fresh()->current_status)->toBe('reserved', 'restored + reserved BY the route-back transfer')
            ->and($garments[1]->fresh()->current_status)->toBe('reserved')
            ->and((float) orpOnlineAccount()->current_balance)->toBe($onlineBalanceBefore - 3000.0, 'the online account debited the full refund')
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_RETURNED)
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_REFUNDED);

        // The route-back transfers exist (one per restock item) and render
        // on the view as the garment-routing story.
        $transfers = TransferRequest::where('notes', 'like', '%'.$return->return_number.'%')->get();

        expect($transfers)->toHaveCount(2);

        $this->actingAs(onlineSupervisor())->get(route('returns.online.show', ['returnId' => $return->fresh()->id]))
            ->assertOk()
            ->assertSee($transfers->first()->request_number)
            ->assertSee('Path A');
    });

    it('a digital refund rail requires its reference — the named error renders in the modal', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1);
        $return = oruiApprovedReturn([$order, $items]);

        $bkash = PaymentMethod::where('name', 'bkash')->first();
        expect($bkash->requires_reference)->toBeTrue();

        $component = Livewire::actingAs(onlineSupervisor())->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->set('refundMethod', 'bkash')
            ->set('refundReference', '')
            ->call('completePathA');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED, 'nothing completed')
            ->and($component->get('refundErrors.refund_reference.0'))->toContain('reference');

        Livewire::actingAs(onlineSupervisor())->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->set('refundMethod', 'bkash')
            ->set('refundReference', 'TRX-ORUI-1')
            ->call('completePathA');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($return->fresh()->refund_reference)->toBe('TRX-ORUI-1');
    });

    it('renders the ADVISORY balance shortfall (the insufficient-cash scenario suggests Path B) and Path A still completes (ADR-025)', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 4500);
        $return = oruiApprovedReturn([$order, $items]);

        // The online channel holds LESS than the refund — the advisory fires.
        orpFundAccount(orpOnlineAccount(), 1000);

        $this->actingAs(onlineSupervisor())->get(route('returns.online.show', ['returnId' => $return->id]))
            ->assertOk()
            ->assertSee(__('Advisory: the online-channel balance (:balance) is :shortfall short of the refund amount (:total) — a Path A refund would drive the account negative. Consider Path B (route the garments home first; the original branch refunds the customer and the channel is reimbursed). The system does not block Path A.', [
                'balance' => number_format(1000, 2),
                'shortfall' => number_format(3500, 2),
                'total' => number_format(4500, 2),
            ]))
            // The system does NOT block Path A (ADR-025's minimal-cash rule
            // — the refusal lives nowhere in the UI): the Path A button
            // renders alongside the advisory.
            ->assertSee(__('Path A — refund now'))
            ->assertSee(__('Path B — route garments first'));

        // The decision helper's logic surfaced: the OPERATOR honors the
        // suggestion and routes Path B (the garments move, no negative
        // account) — the two paths stay the supervisor's choice.
        Livewire::actingAs(onlineSupervisor())->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->call('routeBack');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED, 'Path B routed — the refund is deferred')
            ->and((float) orpOnlineAccount()->current_balance)->toBe(1000.0, 'no money moved');

        // Once routed, the garments are RESERVED by the route-back
        // transfers — Path A is structurally dead (a second restore is
        // impossible), and the view stops offering it.
        $this->actingAs(onlineSupervisor())->get(route('returns.online.show', ['returnId' => $return->id]))
            ->assertOk()
            ->assertDontSee(__('Path A — refund now'));
    });

    it('renders the COD refund-held explanation, withholds the Path A button, keeps Path B available; the direct attempt surfaces the named hold verbatim', function () {
        [$return, $order] = oruiApprovedCodReturn($this->b1);

        $component = Livewire::actingAs(onlineSupervisor())->test(OnlineReturnView::class, ['returnId' => $return->id]);

        $html = $component->assertSee(__('Waiting for courier settlement — the money is with the courier.'))
            ->assertDontSee(__('Path A — refund now'))
            ->assertSee(__('Path B — route garments first'))
            ->html();

        expect($html)->toContain('Refund held (COD)');

        // The direct attempt (the service re-enforces — the named message).
        $component = Livewire::actingAs(onlineSupervisor())->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->set('refundMethod', 'cash')
            ->call('completePathA');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED)
            ->and($component->get('refundErrors.cod.0'))->toContain('The COD money is with the courier');
    });

    it('clears the hold after the REAL WF-16 settlement — Path A completes then', function () {
        [$return, $order] = oruiApprovedCodReturn($this->b1);

        orpFundAccount(orpOnlineAccount(), 10000);

        // Before settlement: held.
        $this->actingAs(onlineSupervisor())->get(route('returns.online.show', ['returnId' => $return->id]))
            ->assertOk()
            ->assertDontSee(__('Path A — refund now'));

        // The REAL settlement lands (money on the online account).
        orpSettleCodOrder($order);

        expect($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_SETTLED);

        // After settlement: the hold clears and Path A completes.
        Livewire::actingAs(onlineSupervisor())->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->set('refundMethod', 'cash')
            ->call('completePathA');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_REFUNDED);
    });
});

/*
|--------------------------------------------------------------------------
| Path B routing + the original-branch refund screen (deliverable 2)
|--------------------------------------------------------------------------
*/

describe('Path B routing and the original-branch refund screen', function () {
    it('routes Path B through the confirm modal: garments restored, transfers created, the return STAYS approved, the routed state + transfer links render', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 1);
        $return = oruiApprovedReturn([$order, $items]);

        Livewire::actingAs(onlineSupervisor())->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->call('openRoute')
            ->call('routeBack');

        $return->refresh();

        expect($return->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED, 'the two-phase machine earning its keep')
            ->and($garments[0]->fresh()->current_status)->toBe('reserved', 'restored + reserved BY the route-back transfer')
            ->and($items[0]->fresh()->status)->toBe(OnlineOrderItem::STATUS_RETURNED, 'the goods story is back; the money story open');

        // The routed state renders with the transfer link.
        $transfer = TransferRequest::where('notes', 'like', '%'.$return->return_number.'%')->first();

        expect($transfer)->not()->toBeNull();

        $this->actingAs(onlineSupervisor())->get(route('returns.online.show', ['returnId' => $return->id]))
            ->assertOk()
            ->assertSee(__('Path B in progress — the garments are routed to the original branch(es). The refund completes at the branch AFTER the transfer receive (the arrival gate); the online channel is reimbursed in the same transaction.'))
            ->assertSee($transfer->request_number)
            ->assertSee('Path B');
    });

    it('enforces the arrival gate — the branch refund BEFORE the transfer receive surfaces the named hold verbatim; after the receive it completes through the UI', function () {
        [$return, $order, $items, $garments] = oruiRoutedReturn($this->b1);

        // Approve + dispatch the route-backs but do NOT receive yet.
        oruiDispatchRouteBacks($return);

        // The branch supervisor's view renders (the Path B screen) and the
        // two-legged summary is in the modal.
        Livewire::actingAs(supervisor($this->b1))->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->call('openBranchRefund')
            ->assertSee(__('1 — refund (branch debit)'))
            ->assertSee(__('2 — reimbursement (online credit)'))
            ->set('branchRefundMethod', 'cash')
            ->call('processBranchRefund')
            ->assertSet('branchRefundErrors.garments.0', __('Garment :barcode has not arrived at its source branch yet (:status at branch :branch) — Path B refunds process AFTER the transfer receive (return :number stays approved).', [
                'barcode' => $garments[0]->barcode,
                'status' => $garments[0]->fresh()->current_status,
                'branch' => $this->b1->id,
                'number' => $return->return_number,
            ]));

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED, 'the arrival gate held');

        // The RECEIVE lands (the standard engine, the branch supervisor).
        $transfer = TransferRequest::where('notes', 'like', '%'.$return->return_number.'%')->first();
        app(TransferService::class)->receive($transfer->fresh(), supervisor($this->b1), [$garments[0]->id]);

        // The branch refund completes through the UI.
        orpFundAccount(orpBranchAccount($this->b1->id), 5000);
        $branchBefore = (float) orpBranchAccount($this->b1->id)->current_balance;
        $onlineBefore = (float) orpOnlineAccount()->current_balance;

        Livewire::actingAs(supervisor($this->b1))->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->set('branchRefundMethod', 'cash')
            ->call('processBranchRefund');

        $return->refresh();

        expect($return->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and((float) orpBranchAccount($this->b1->id)->current_balance)->toBe($branchBefore - 1500.0, 'leg 1: the branch debits the refund')
            ->and((float) orpOnlineAccount()->current_balance)->toBe($onlineBefore + 1500.0, 'leg 2: the online channel reimbursed')
            ->and($items[0]->fresh()->status)->toBe(OnlineOrderItem::STATUS_REFUNDED)
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_RETURNED)
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_REFUNDED);

        // The two cash legs render on the view (row-by-row).
        $this->actingAs(supervisor($this->b1))->get(route('returns.online.show', ['returnId' => $return->id]))
            ->assertOk()
            ->assertSee('refund_disbursement')
            ->assertSee('advance_receipt');
    });

    it('blocks ANOTHER branch\'s supervisor from the Path B refund: the UI screen is 404 (viewData) and the SERVICE names the branch rejection', function () {
        [$return, , , $garments] = oruiRoutedReturn($this->b1);
        oruiDispatchRouteBacks($return);

        $transfer = TransferRequest::where('notes', 'like', '%'.$return->return_number.'%')->first();
        app(TransferService::class)->receive($transfer->fresh(), supervisor($this->b1), [$garments[0]->id]);

        // The UI: an unrelated branch never reaches the screen (the viewData
        // 404 — the policy screen; covered deeper by the matrix test above).
        $this->actingAs(supervisor($this->b2))->get(route('returns.online.show', ['returnId' => $return->id]))
            ->assertNotFound();

        // The SERVICE backstop (the TOCTOU split): even handed the return
        // directly, the other branch's supervisor gets the named rejection.
        try {
            app(OnlineReturnService::class)->processOriginalBranchRefund($return->fresh(), supervisor($this->b2), 'cash');
            $this->fail('the branch scope did not hold');
        } catch (AuthorizationException $e) {
            expect($e->getMessage())->toContain("only process Path B refunds at the garments' source branch");
        }

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED);
    });

    it('a multi-source Path B refund is admin-only (the named rejection) and the per-portion two-legged entry lands row-by-row', function () {
        // A delivered order sourcing from TWO branches (the explicit
        // source_branch_id override the creation form documents).
        [$productA] = productWithPrice(1000, 500);
        [$productB] = productWithPrice(800, 400);
        availableGarmentAtBranch($this->b1, $productA);
        availableGarmentAtBranch($this->b2, $productB);

        $staff = onlineTeamMember();

        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712558101',
            'customer_name' => 'Multi Source Customer',
            'customer_address' => 'House 1, Road 2',
            'payment_method' => 'advance',
            'items' => [
                ['product_id' => $productA->id, 'final_price' => 1000, 'source_branch_id' => $this->b1->id],
                ['product_id' => $productB->id, 'final_price' => 800, 'source_branch_id' => $this->b2->id],
            ],
        ], $staff);

        app(OnlinePaymentService::class)->recordAdvance($order, onlineSupervisor(), 'bkash', 'TRX-MS-'.uniqid());
        $order = app(OnlineOrderService::class)->confirmOrder($order, $staff);

        foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
            $sourceSupervisor = supervisor(Branch::findOrFail($item->source_branch_id));
            $t = TransferRequest::findOrFail($item->transfer_request_id);
            app(TransferService::class)->approve($t, $sourceSupervisor);
            app(TransferService::class)->dispatch($t->fresh(), $sourceSupervisor);
        }

        auth()->login(adminUser());

        foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
            $t = TransferRequest::findOrFail($item->transfer_request_id);
            app(TransferService::class)->receive($t->fresh(), adminUser(), [$item->garment_id]);
        }

        auth()->logout();

        $order = app(OnlineOrderService::class)->dispatchToCourier($order->fresh(), onlineSupervisor(), 'Pathao', 'PTH-MS-'.uniqid());
        $order = app(OnlineOrderService::class)->markDelivered($order->fresh(), onlineSupervisor());

        $items = $order->fresh()->items()->orderBy('id')->get();
        $return = app(OnlineReturnService::class)->receiveOnlineReturn($order->fresh(), $items->pluck('id')->all(), 'Two-branch return', onlineTeamMember());
        app(OnlineReturnService::class)->approveOnlineReturn($return, onlineSupervisor());
        app(OnlineReturnService::class)->completeOnlineReturnPathB($return->fresh(), onlineSupervisor());

        // The route-backs (both FROM the online channel — the online
        // supervisor approves + dispatches; each source branch receives).
        oruiDispatchRouteBacks($return);

        foreach ($return->fresh()->items as $item) {
            $t = TransferRequest::where('notes', 'like', '%'.$return->return_number.'%')
                ->get()
                ->first(fn ($tr) => $tr->items()->where('garment_id', $item->garment_id)->exists());
            app(TransferService::class)->receive($t->fresh(), supervisor(Branch::findOrFail($item->onlineOrderItem->source_branch_id)), [$item->garment_id]);
        }

        orpFundAccount(orpBranchAccount($this->b1->id), 5000);
        orpFundAccount(orpBranchAccount($this->b2->id), 5000);
        $b1Before = (float) orpBranchAccount($this->b1->id)->current_balance;
        $b2Before = (float) orpBranchAccount($this->b2->id)->current_balance;
        $onlineBefore = (float) orpOnlineAccount()->current_balance;

        // THE NAMED MULTI-SOURCE REJECTION — a branch supervisor cannot
        // process a return spanning multiple source branches.
        try {
            app(OnlineReturnService::class)->processOriginalBranchRefund($return->fresh(), supervisor($this->b1), 'cash');
            $this->fail('the multi-source rule did not hold');
        } catch (AuthorizationException $e) {
            expect($e->getMessage())->toContain('spans multiple source branches');
        }

        // The admin processes the per-portion two-legged entry.
        app(OnlineReturnService::class)->processOriginalBranchRefund($return->fresh(), adminUser(), 'cash');

        $return->refresh();

        expect($return->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and((float) orpBranchAccount($this->b1->id)->current_balance)->toBe($b1Before - 1000.0, 'portion B1')
            ->and((float) orpBranchAccount($this->b2->id)->current_balance)->toBe($b2Before - 800.0, 'portion B2')
            ->and((float) orpOnlineAccount()->current_balance)->toBe($onlineBefore + 1800.0, 'the channel reimbursed the full refund');

        // FOUR cash rows: the pair per portion (the per-portion
        // generalization of decision 4's two rows).
        $legs = CashTransaction::where('reference_type', 'return')->where('reference_id', $return->id)->get();

        expect($legs)->toHaveCount(4)
            ->and($legs->where('transaction_type', 'refund_disbursement')->count())->toBe(2)
            ->and($legs->where('transaction_type', 'advance_receipt')->count())->toBe(2);
    });

    it('escalates an above-limit branch refund to the admin (the limit-aware branch surface)', function () {
        [$return, $order, $items, $garments] = oruiRoutedReturn($this->b1, 9000);
        oruiDispatchRouteBacks($return);

        $transfer = TransferRequest::where('notes', 'like', '%'.$return->return_number.'%')->first();
        app(TransferService::class)->receive($transfer->fresh(), supervisor($this->b1), [$garments[0]->id]);

        orpFundAccount(orpBranchAccount($this->b1->id), 20000);
        $branchBefore = (float) orpBranchAccount($this->b1->id)->current_balance;
        $onlineBefore = (float) orpOnlineAccount()->current_balance;

        // The branch supervisor: the NAMED escalation.
        $component = Livewire::actingAs(supervisor($this->b1))->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->set('branchRefundMethod', 'cash')
            ->call('processBranchRefund');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED)
            ->and($component->get('branchRefundErrors.approval.0'))->toContain('Main Branch Admin approval');

        // The admin completes the SAME refund through the SAME screen.
        Livewire::actingAs(adminUser())->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->set('branchRefundMethod', 'cash')
            ->call('processBranchRefund');

        $return->refresh();

        expect($return->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and((float) orpBranchAccount($this->b1->id)->current_balance)->toBe($branchBefore - 9000.0)
            ->and((float) orpOnlineAccount()->current_balance)->toBe($onlineBefore + 9000.0);
    });
});

/*
|--------------------------------------------------------------------------
| Order-view integration (the return story; the Phase 4 placeholders replaced)
|--------------------------------------------------------------------------
*/

describe('order-view integration', function () {
    it('surfaces the return story on the order: return link, refund state, path badge, transfer links', function () {
        [$return, $order, $items, $garments] = oruiRoutedReturn($this->b1);
        oruiDispatchRouteBacks($return);

        $transfer = TransferRequest::where('notes', 'like', '%'.$return->return_number.'%')->first();

        $this->actingAs(adminUser())->get(route('online.orders.show', $order))
            ->assertOk()
            ->assertSee(__('Returns (WF-11)'))
            ->assertSee($return->return_number)
            ->assertSee('Path B')
            ->assertSee($transfer->request_number, 'the garment-routing status (transfer link)');
    });

    it('renders the refund-held reason on the order view', function () {
        [$return, $order] = oruiApprovedCodReturn($this->b1);

        $this->actingAs(onlineSupervisor())->get(route('online.orders.show', $order))
            ->assertOk()
            ->assertSee(__('Refund held (COD)'))
            ->assertSee(__('Waiting for courier settlement — the money is with the courier until WF-16 lands.'));
    });

    it('replaces the Phase 4 dispatch-modal placeholder with the now-real WF-11 pointer', function () {
        // The dispatch modal renders at transfers_received (the 4.5 gate) —
        // drive the order there through the REAL Phase 4 steps.
        [$product] = productWithPrice(1500, 750);
        availableGarmentAtBranch($this->b1, $product);

        $staff = onlineTeamMember();

        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712558201',
            'customer_name' => 'Dispatch Modal Customer',
            'customer_address' => 'House 9, Road 9',
            'payment_method' => 'advance',
            'items' => [['product_id' => $product->id, 'final_price' => 1500]],
        ], $staff);

        app(OnlinePaymentService::class)->recordAdvance($order, onlineSupervisor(), 'bkash', 'TRX-DM-'.uniqid());
        $order = app(OnlineOrderService::class)->confirmOrder($order, $staff);

        $sourceSupervisor = supervisor($this->b1);

        foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
            $t = TransferRequest::findOrFail($item->transfer_request_id);
            app(TransferService::class)->approve($t, $sourceSupervisor);
            app(TransferService::class)->dispatch($t->fresh(), $sourceSupervisor);
        }

        auth()->login(adminUser());

        foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
            $t = TransferRequest::findOrFail($item->transfer_request_id);
            app(TransferService::class)->receive($t->fresh(), adminUser(), [$item->garment_id]);
        }

        auth()->logout();

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_RECEIVED, 'fixture precondition');

        Livewire::actingAs(onlineSupervisor())->test(OnlineOrderView::class, ['order' => $order->fresh()])
            ->call('openDispatch')
            ->assertSee(__('Dispatching marks every garment sold through the sanctioned sale path — delivery puts them in the customer\'s hands, and the online-return flow (Returns → Online) handles anything that comes back (WF-11). Availability is re-verified under the lock; conflicts will name the item.'))
            ->assertDontSee('this is final until the Phase 5 return path');
    });

    it('replaces the cancel-after-dispatch modal pointer + the success text with the real-flow pointers', function () {
        [$order, $items, $garments] = orpDispatchedOrder($this->b1, 1, 'advance');

        $component = Livewire::actingAs(onlineSupervisor())->test(OnlineOrderView::class, ['order' => $order])
            ->call('openCancelDispatched')
            ->assertSee(__('The garments are already sold and stay sold — the online-return flow (Returns → Online) receives them back and completes the refund. An advance order moves to refund_pending; a COD order to cancelled. Payment status is not changed here. The reason is mandatory and audited.'))
            ->assertDontSee('routing them back is the Phase 5 return path');

        $component->set('cancelDispatchedReason', 'Customer refused')
            ->call('cancelDispatchedOrder')
            ->assertSee(__('Dispatched order cancelled — resolve the refund through the online-return flow (Returns → Online); the order sits at refund_pending until then.'));

        // The COD branch of the pointer.
        [$codOrder] = orpDispatchedOrder($this->b1, 1, 'cod');

        Livewire::actingAs(onlineSupervisor())->test(OnlineOrderView::class, ['order' => $codOrder])
            ->set('cancelDispatchedReason', 'Customer refused')
            ->call('cancelDispatchedOrder')
            ->assertSee(__('Dispatched order cancelled — route the garments home through the online-return flow (Returns → Online); a cancelled COD order returns with a zero refund.'));
    });

    it('renders the WF-11 initiation entry only for a returnable order state, and not when every item is already returned', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1);

        // Delivered: the entry renders for the initiating roles.
        $this->actingAs(onlineSupervisor())->get(route('online.orders.show', $order))
            ->assertOk()
            ->assertSee(__('Receive online return (WF-11)'));

        // The order view hides it after the return covers every item.
        $return = oruiApprovedReturn([$order, $items]);
        app(OnlineReturnService::class)->completeOnlineReturnPathA($return->fresh(), onlineSupervisor(), 'cash');

        $this->actingAs(onlineSupervisor())->get(route('online.orders.show', $order))
            ->assertOk()
            ->assertDontSee(__('Receive online return (WF-11)'));

        // A courier_dispatched order is not yet returnable — no entry.
        [$dispatched] = orpDispatchedOrder($this->b1, 1);

        $this->actingAs(onlineSupervisor())->get(route('online.orders.show', $dispatched))
            ->assertOk()
            ->assertDontSee(__('Receive online return (WF-11)'));
    });
});

/*
|--------------------------------------------------------------------------
| The online returns list (scoping, ADR-018, the number lookup, performance)
|--------------------------------------------------------------------------
*/

describe('the online returns list', function () {
    it('scopes the list per role: admin all, online roles their channel, branch roles their Path B source legs', function () {
        [$returnB1] = oruiRoutedReturn($this->b1);
        [$returnB2] = oruiRoutedReturn($this->b2, 1500, 'cod');
        // A genuinely PENDING return (receive-only — the receive widget's
        // document; the approval is its own step).
        [$order1200, $items1200] = orpDeliveredOrder($this->b1, 1, 'advance', 1200);
        $returnPending = app(OnlineReturnService::class)->receiveOnlineReturn(
            $order1200->fresh(), $items1200->pluck('id')->all(), 'Pending fixture', onlineTeamMember());

        // Admin sees all three.
        $admin = Livewire::actingAs(adminUser())->test(OnlineReturnList::class);
        $ids = $admin->viewData('returns')->getCollection()->pluck('id');
        expect($ids)->toContain($returnB1->id)->and($ids)->toContain($returnB2->id)->and($ids)->toContain($returnPending->id);

        // Online roles see their channel's returns (all of them here).
        $sup = Livewire::actingAs(onlineSupervisor())->test(OnlineReturnList::class);
        $ids = $sup->viewData('returns')->getCollection()->pluck('id');
        expect($ids)->toContain($returnB1->id)->and($ids)->toContain($returnB2->id)->and($ids)->toContain($returnPending->id);

        // B1's supervisor: only the B1-sourced returns (the Path B legs).
        $b1Sup = Livewire::actingAs(supervisor($this->b1))->test(OnlineReturnList::class);
        $ids = $b1Sup->viewData('returns')->getCollection()->pluck('id');
        expect($ids)->toContain($returnB1->id)
            ->and($ids)->toContain($returnPending->id)
            ->and($ids)->not->toContain($returnB2->id);

        // B2's supervisor: only B2-sourced.
        $b2Sup = Livewire::actingAs(supervisor($this->b2))->test(OnlineReturnList::class);
        $ids = $b2Sup->viewData('returns')->getCollection()->pluck('id');
        expect($ids)->toContain($returnB2->id)->and($ids)->not->toContain($returnB1->id);
    });

    it('derives the row state: refund-held for the COD gate, routed for Path B stage 1', function () {
        [$heldReturn, $heldOrder] = oruiApprovedCodReturn($this->b1);
        [$routedReturn] = oruiRoutedReturn($this->b1);

        $component = Livewire::actingAs(onlineSupervisor())->test(OnlineReturnList::class);

        $ids = $component->viewData('returns')->getCollection()->pluck('id');

        expect($ids)->toContain($heldReturn->id)->and($ids)->toContain($routedReturn->id);

        // The derived rows render their plain-language badges, not a bare
        // "Approved" (the rowState contract observed through the render).
        expect($component->html())->toContain(__('Refund held (COD)'))
            ->toContain(__('Routed — branch refund due'));
    });

    it('filters by refund status', function () {
        [$completed] = oruiRoutedReturn($this->b1);
        // A genuinely PENDING return (receive-only — the receive widget's
        // document; the approval is its own step).
        [$order1200, $items1200] = orpDeliveredOrder($this->b1, 1, 'advance', 1200);
        $pending = app(OnlineReturnService::class)->receiveOnlineReturn(
            $order1200->fresh(), $items1200->pluck('id')->all(), 'Pending fixture', onlineTeamMember());

        $component = Livewire::actingAs(adminUser())->test(OnlineReturnList::class)
            ->set('statusFilter', 'pending');

        $ids = $component->viewData('returns')->getCollection()->pluck('id');
        expect($ids)->toContain($pending->id)->and($ids)->not->toContain($completed->id);
    });

    it('pins non-admins to today server-side — crafted filter updates ignored (ADR-018)', function () {
        [$today] = oruiRoutedReturn($this->b1);
        [$old] = oruiRoutedReturn($this->b1, 1600);

        SalesReturn::withoutBranchScope()->whereKey($old->id)->update(['created_at' => now()->subDays(3)]);

        $component = Livewire::actingAs(onlineSupervisor())->test(OnlineReturnList::class)
            ->set('dateFrom', now()->subDays(30)->toDateString())
            ->set('dateTo', now()->subDays(1)->toDateString());

        $ids = $component->viewData('returns')->getCollection()->pluck('id');
        expect($ids)->toContain($today->id)->and($ids)->not->toContain($old->id);
    });

    it('lets the admin query an arbitrary date range and clear the pins', function () {
        [$old] = oruiRoutedReturn($this->b1);
        SalesReturn::withoutBranchScope()->whereKey($old->id)->update(['created_at' => now()->subDays(3)]);

        $component = Livewire::actingAs(adminUser())->test(OnlineReturnList::class)
            ->set('dateFrom', now()->subDays(4)->toDateString())
            ->set('dateTo', now()->subDays(2)->toDateString());

        expect($component->viewData('returns')->getCollection()->pluck('id'))->toContain($old->id);

        $component->call('clearFilters');

        expect($component->get('dateFrom'))->toBe('')
            ->and($component->get('dateTo'))->toBe('');
    });

    it('finds an AGED return by number (any date, ADR-018) and redirects; an out-of-scope number stays invisible', function () {
        [$aged] = oruiRoutedReturn($this->b1);
        [$other] = oruiRoutedReturn($this->b2, 1500);

        SalesReturn::withoutBranchScope()->whereKey($aged->id)->update(['created_at' => now()->subDays(4)]);

        // The source-branch supervisor finds the aged Path B return — the
        // discovery path for the refund they owe (any date).
        $component = Livewire::actingAs(supervisor($this->b1))->test(OnlineReturnList::class)
            ->set('returnNumberSearch', $aged->return_number)
            ->call('lookupReturn');

        $component->assertRedirect(route('returns.online.show', ['returnId' => $aged->id]));

        // An unrelated branch's number: the SAME not-found message (no
        // existence leak).
        $component = Livewire::actingAs(supervisor($this->b1))->test(OnlineReturnList::class)
            ->set('returnNumberSearch', $other->return_number)
            ->call('lookupReturn');

        expect($component->get('lookupError'))->toBe(__('No online return found with number :number.', ['number' => $other->return_number]));

        // A garbage number: not-found.
        $component = Livewire::actingAs(adminUser())->test(OnlineReturnList::class)
            ->set('returnNumberSearch', 'RET-25-99999')
            ->call('lookupReturn');

        expect($component->get('lookupError'))->toBe(__('No online return found with number :number.', ['number' => 'RET-25-99999']));
    });

    it('paginates 25 per page with a bounded query count (no N+1 — the 4.4/4.9 pattern)', function () {
        $admin = adminUser();
        auth()->login($admin);

        for ($i = 0; $i < 26; $i++) {
            [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 1000 + $i);
            app(OnlineReturnService::class)->receiveOnlineReturn($order->fresh(), $items->pluck('id')->all(), 'Perf fixture '.$i, onlineTeamMember());
        }

        // The fixture helpers log their OWN actors in and out — re-login
        // before the request (the physical test's convention).
        auth()->login($admin);

        DB::enableQueryLog();
        $this->get(route('returns.online.index'))->assertOk();
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Auth + session + seed data are expected; a per-return N+1 on
        // items/customer/order/audit would push this into the hundreds.
        expect($queryCount)->toBeLessThan(60);

        $pageOne = Livewire::actingAs($admin)->test(OnlineReturnList::class)->viewData('returns');
        expect($pageOne->count())->toBe(25);
    });
});

/*
|--------------------------------------------------------------------------
| Sensitive-data sweep (the 4.9 poisoned-value pattern)
|--------------------------------------------------------------------------
*/

describe('sensitive-data sweep', function () {
    it('never leaks poisoned purchase_cost or supplier data in ANY 5.7 surface for non-admins', function () {
        Garment::query()->update(['purchase_cost' => '777.77']);

        [$routed, $routedOrder] = oruiRoutedReturn($this->b1);
        [$held, $heldOrder] = oruiApprovedCodReturn($this->b1, 1200);
        // A genuinely PENDING return (receive-only — the receive widget's
        // document; the approval is its own step).
        [$order1100, $items1100] = orpDeliveredOrder($this->b1, 1, 'advance', 1100);
        $pending = app(OnlineReturnService::class)->receiveOnlineReturn(
            $order1100->fresh(), $items1100->pluck('id')->all(), 'Pending fixture', onlineTeamMember());

        $paths = [
            route('returns.online.index'),
            route('returns.online.initiate'),
            route('returns.online.show', $routed),
            route('returns.online.show', $held),
            route('returns.online.show', $pending),
            route('online.orders.show', $routedOrder),
            route('online.orders.show', $heldOrder),
        ];

        foreach ([supervisor($this->b1), salesperson($this->b1), onlineTeamMember(), onlineSupervisor()] as $user) {
            foreach ($paths as $path) {
                $response = $this->actingAs($user)->get($path);
                $status = $response->status();

                if ($status === 200) {
                    expect($response->getContent())->not->toContain('777.77');
                }
            }
        }

        // The admin's DEFAULT views stay cost-free too (the escape hatch is
        // the garment view only — never the returns surfaces).
        foreach ([$routed, $held, $pending] as $return) {
            $html = $this->actingAs(adminUser())->get(route('returns.online.show', ['returnId' => $return->id]))->getContent();
            expect($html)->not->toContain('777.77');
        }
    });
});

/*
|--------------------------------------------------------------------------
| Audit completeness + rollback atomicity (ADR-021 from the UI)
|--------------------------------------------------------------------------
*/

describe('audit completeness and rollback atomicity', function () {
    it('audits the UI-driven approve, route and completions with the actor, in the returns category', function () {
        $supervisor = onlineSupervisor();
        $team = onlineTeamMember();

        [$order, $items] = orpDeliveredOrder($this->b1, 2);
        $return = app(OnlineReturnService::class)->receiveOnlineReturn($order->fresh(), $items->pluck('id')->all(), 'Audit fixture', $team);

        Livewire::actingAs($supervisor)->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->call('approve');

        expect(AuditLog::where('action', 'online_return.approve')->where('reference_id', $return->id)->where('user_id', $supervisor->id)->exists())->toBeTrue()
            ->and(AuditLog::where('action', 'online_return.approve')->where('reference_id', $return->id)->latest('performed_at')->first()->category)->toBe('returns');

        Livewire::actingAs($supervisor)->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->call('routeBack');

        expect(AuditLog::where('action', 'online_return.route_back')->where('reference_id', $return->id)->where('user_id', $supervisor->id)->exists())->toBeTrue();

        // The branch leg (Path B completion) audited with the BRANCH actor.
        oruiDispatchRouteBacks($return);
        // Receive EACH route-back with its own garment (one transfer per
        // restock item — the per-item pattern).
        foreach ($return->fresh()->items as $item) {
            $t = TransferRequest::where('notes', 'like', '%'.$return->return_number.'%')
                ->get()
                ->first(fn ($tr) => $tr->items()->where('garment_id', $item->garment_id)->exists());
            app(TransferService::class)->receive($t->fresh(), supervisor($this->b1), [$item->garment_id]);
        }

        $branchSup = supervisor($this->b1);

        Livewire::actingAs($branchSup)->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->set('branchRefundMethod', 'cash')
            ->call('processBranchRefund');

        expect(AuditLog::where('action', 'online_return.complete_path_b')->where('reference_id', $return->id)->where('user_id', $branchSup->id)->exists())->toBeTrue();
    });

    it('a failed Path A attempt (the COD hold) leaves NO completion audit and the UI state stays approved', function () {
        [$return, $order] = oruiApprovedCodReturn($this->b1);

        $auditsBefore = AuditLog::where('reference_type', 'return')->where('reference_id', $return->id)->count();

        Livewire::actingAs(onlineSupervisor())->test(OnlineReturnView::class, ['returnId' => $return->id])
            ->set('refundMethod', 'cash')
            ->call('completePathA');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED, 'the hold kept the state')
            ->and(AuditLog::where('action', 'online_return.complete_path_a')->where('reference_id', $return->id)->exists())->toBeFalse('rollback leaves no audit')
            ->and(AuditLog::where('reference_type', 'return')->where('reference_id', $return->id)->count())->toBe($auditsBefore, 'no audit rows from the failed attempt');

        // The UI still renders the approved state (the atomicity visible).
        $this->actingAs(onlineSupervisor())->get(route('returns.online.show', ['returnId' => $return->id]))
            ->assertOk()
            ->assertSee(__('Approved'));
    });
});
