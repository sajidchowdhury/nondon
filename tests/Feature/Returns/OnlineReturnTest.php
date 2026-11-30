<?php

/*
|--------------------------------------------------------------------------
| Session 5.6 — the WF-11 online-return core (service level)
|--------------------------------------------------------------------------
|
| The deliverable battery (docs/19 §Session 5.6 deliverable 4), over the
| REAL Phase 4 online lifecycle (fixtures are driven through the real
| services — create → confirm → transfer approve/dispatch/receive →
| courier dispatch → delivery; nothing is hand-flipped):
|
|   1. PATH A end-to-end: refund debited from the online-channel account
|      (balance_after exact), the payment-status exit THROUGH the
|      recordRefund authority (the map), items refunded, order returned,
|      garments restored at the online channel then transfer-requested
|      back per item (ADR-006), the full audit chain, events after commit.
|   2. PATH B end-to-end: garments routed back through the STANDARD
|      transfer engine (available at the original branch after receive),
|      the branch refund (the two-legged ledger asserted row-by-row), the
|      return completing AT the branch.
|   3. COD RULES: refund before cod_settled → named held rejection;
|      refund after the REAL settlement (WF-16 service) succeeds; the
|      cancel-after-dispatch COD order routes garments back with a
|      ZERO-REFUND return.
|   4. REFUND_PENDING RESOLUTION (the Phase 4 boundary, anchor #1).
|   5. PARTIAL RETURNS: partially_refunded + the derived order status;
|      the across-visits second return closing it out.
|   6. DUPLICATE PREVENTION: the friendly guard + the raw-SQL 23505
|      backstop.
|   7. DEFECTIVE COMPOSITION at the online channel + the Main-Branch
|      custody routing.
|   8. THE PERMISSION MATRIX at service level (the 5.6 grant-gap fix
|      live; the limit surfaces; the branch scopes).
|   9. FISCAL-YEAR boundary: RET serials; closed FY blocks completion.
|  10. THE CASH HAND-OFF GUARD extension (ADR-026): the exact type set
|      per path — {refund_disbursement} for Path A, {refund_disbursement,
|      advance_receipt} for Path B.
|
| purchase_cost never appears anywhere (rule 8) — the poisoned sweep is
| a UI-session concern; the service never reads the column by
| construction (no purchase_cost select exists in the Returns module).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Courier\Models\CashTransaction;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\DamagedStock\Services\DamageService;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Online\Services\OnlinePaymentService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Returns\Events\ReturnCompleted;
use App\Modules\Returns\Events\ReturnInitiated;
use App\Modules\Returns\Models\ReturnItem;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Returns\Services\OnlineReturnService;
use App\Modules\Transfers\Events\TransferRequested;
use App\Modules\Transfers\Models\TransferRequest;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    $this->online = Branch::where('is_online_channel', true)->first();
    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->service = app(OnlineReturnService::class);
    $this->paymentService = app(OnlinePaymentService::class);
});

/*
|--------------------------------------------------------------------------
| 1 — Path A end-to-end
|--------------------------------------------------------------------------
*/

describe('Path A — refund now, route back', function () {
    it('completes the delivered-advance happy path: the online-account debit is exact, the payment exit rides the authority, items refund, the order returns, the garments transfer-request back, and the audit chain is complete', function () {
        Event::fake([ReturnCompleted::class, ReturnInitiated::class, TransferRequested::class]);

        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 2, 'advance', 1500);
        $return = orpApprovedReturn([$order, $items]);
        $processor = onlineTeamMember();

        $account = orpOnlineAccount();
        orpFundAccount($account, 5000);

        $completed = $this->service->completeOnlineReturnPathA($return->fresh(), $processor, 'bkash', 'RF-BK-001');

        // THE RESTORE — sold → available AT the online branch (decision 1):
        // the movement trail carries the restore; the END state is
        // RESERVED because the route-back transfer (created inside the
        // SAME completion transaction) immediately reserves the restored
        // garment — the standard engine's implicit reservation.
        $restores = InventoryMovement::where('movement_type', InventoryMovement::TYPE_RETURN_FROM_CUSTOMER)
            ->where('reference_type', 'return')->where('reference_id', $return->id)
            ->orderBy('garment_id')->get();
        expect($restores)->toHaveCount(2)
            ->and($restores->every(fn ($m) => $m->from_status === Garment::STATUS_SOLD && $m->to_status === Garment::STATUS_AVAILABLE))->toBeTrue()
            ->and($restores->every(fn ($m) => $m->to_branch_id === $this->online->id))->toBeTrue('restored AT the online branch');

        // The route-back RESERVATIONS — the standard engine's implicit
        // reservation (available → reserved) referencing the transfer.
        // Scoped to the route-back leg (to_branch = the online channel —
        // the fixture's INBOUND transfers also reserved at the source).
        expect(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RESERVATION)->where('to_branch_id', $this->online->id)->count())->toBe(2)
            ->and(TransferRequest::where('from_branch_id', $this->online->id)->where('to_branch_id', $this->b1->id)->count())->toBe(2, 'per-item transfers (ADR-006)')
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_RESERVED, 'reserved by the route-back transfer')
            ->and($garments[0]->fresh()->current_branch_id)->toBe($this->online->id);

        // THE REFUND DEBIT: one append-only row on the ONLINE account.
        $cash = CashTransaction::where('transaction_type', CashTransaction::TYPE_REFUND_DISBURSEMENT)->first();
        expect($cash)->not()->toBeNull()
            ->and((float) $cash->amount)->toBe(-3000.0)
            ->and((float) $cash->balance_after)->toBe(2000.0)
            ->and($cash->reference_type)->toBe('return')
            ->and($cash->reference_id)->toBe($return->id)
            ->and((float) $account->fresh()->current_balance)->toBe(2000.0);

        // THE PAYMENT EXIT — through the authority (the map), derived.
        expect($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_REFUNDED)
            ->and((float) $order->fresh()->refund_amount)->toBe(3000.0, 'the cumulative refund on the order')
            ->and($order->fresh()->refund_method)->toBe('bkash')
            ->and($order->fresh()->refund_reference)->toBe('RF-BK-001')
            ->and($order->fresh()->refunded_at)->not()->toBeNull();

        // THE ITEMS + ORDER EXITS (decision 13's derivation).
        expect($items[0]->fresh()->status)->toBe(OnlineOrderItem::STATUS_REFUNDED)
            ->and($items[1]->fresh()->status)->toBe(OnlineOrderItem::STATUS_REFUNDED)
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_RETURNED);

        // THE COMPLETION STAMPS.
        expect($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($completed->completed_at)->not()->toBeNull()
            ->and($completed->refund_method)->toBe('bkash')
            ->and($completed->refund_reference)->toBe('RF-BK-001');

        // THE AUDIT CHAIN — initiate → approve → complete_path_a,
        // category returns, plus the authority's payment row.
        $actions = AuditLog::where('reference_type', 'return')->where('reference_id', $return->id)->orderBy('id')->pluck('action')->all();
        expect($actions)->toBe(['online_return.initiate', 'online_return.approve', 'online_return.complete_path_a']);

        $paymentAudit = AuditLog::where('action', 'online.payment.refund')->latest('id')->first();
        expect($paymentAudit)->not()->toBeNull()
            ->and($paymentAudit->category)->toBe('online')
            ->and($paymentAudit->new_values['payment_status'])->toBe(OnlineOrder::PAYMENT_STATUS_REFUNDED);

        // Events after commit, exactly once each. TransferRequested fires
        // FOUR times: the fixture's confirmation created the two INBOUND
        // transfers (the ADR-021 orchestration fires for them too), and
        // the completion added the two ROUTE-BACK transfers — the latter
        // named by the return reference.
        Event::assertDispatchedTimes(ReturnCompleted::class, 1);
        Event::assertDispatchedTimes(ReturnInitiated::class, 1);
        // EventFake::dispatched returns ARGUMENT LISTS — unwrap the event.
        $routeBackAnnounced = collect(Event::dispatched(TransferRequested::class))
            ->map(fn ($args) => $args[0])
            ->filter(fn (TransferRequested $e) => str_contains((string) $e->request->notes, $return->return_number));
        expect($routeBackAnnounced)->toHaveCount(2, 'the route-back transfers announce after OUR commit (ADR-021)');
    });

    it('keeps a pending return touching NOTHING (the receive step) — and the approve step too', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 1, 'advance', 1500);

        $return = $this->service->receiveOnlineReturn($order->fresh(), $items->pluck('id')->all(), 'Changed her mind', onlineTeamMember());

        expect($return->refund_status)->toBe(SalesReturn::REFUND_STATUS_PENDING)
            ->and($return->return_type)->toBe(SalesReturn::TYPE_ONLINE)
            ->and($return->branch_id)->toBe($this->online->id)
            ->and($return->total_refund_amount)->toBe('1500.00')
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_SOLD, 'a pending return changes nothing')
            ->and(InventoryMovement::count())->toBeGreaterThan(0)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RETURN_FROM_CUSTOMER)->count())->toBe(0)
            ->and(CashTransaction::count())->toBe(0);

        $this->service->approveOnlineReturn($return->fresh(), onlineSupervisor());

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED)
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_SOLD, 'approval is paper state')
            ->and(CashTransaction::count())->toBe(0);
    });

    it('rejects the direct payment-status write structurally — the evidence CHECK makes a half-written refund uncommittable', function () {
        [$order] = orpDeliveredOrder($this->b1, 1, 'advance', 1500);

        // A bare payment_status flip without the evidence triple is
        // structurally uncommittable (migration 000074's CHECK) — the map
        // is the single authority AND the DB enforces its evidence rule.
        DB::statement("update online_orders set payment_status = 'refunded' where id = {$order->id}");
    })->throws(QueryException::class, 'online_orders_refund_evidence_check');
});

/*
|--------------------------------------------------------------------------
| 2 — Path B end-to-end
|--------------------------------------------------------------------------
*/

describe('Path B — route back, the original branch refunds', function () {
    it('runs the full Path B story: the garments ride the STANDARD transfer engine home, the branch refund writes the two-legged ledger, the return completes AT the branch', function () {
        Event::fake([ReturnCompleted::class, TransferRequested::class]);

        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 1, 'advance', 2000);
        $return = orpApprovedReturn([$order, $items]);
        $processor = onlineTeamMember();

        $branchAccount = orpBranchAccount($this->b1->id);
        orpFundAccount($branchAccount, 10000);
        $onlineAccount = orpOnlineAccount();
        orpFundAccount($onlineAccount, 500);

        // Stage 1 — route back WITHOUT refunding (the return stays approved).
        $routed = $this->service->completeOnlineReturnPathB($return->fresh(), $processor);

        expect($routed->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED, 'the two-phase machine earning its keep')
            ->and($items[0]->fresh()->status)->toBe(OnlineOrderItem::STATUS_RETURNED, 'returned — NOT refunded yet')
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_RETURNED, 'every item returned → the order exits')
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED, 'no money moved')
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_RESERVED, 'reserved by the route-back transfer')
            ->and(CashTransaction::where('transaction_type', '!=', 'opening_balance')->count())->toBe(0);

        // Stage 2 — the STANDARD engine moves the garment home.
        orpRouteAndReceive($routed, $processor, $this->b1);

        expect($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE, 'received at the original branch — the standard engine')
            ->and($garments[0]->fresh()->current_branch_id)->toBe($this->b1->id);

        // Stage 3 — the branch refund (the two-legged entry, row-by-row).
        $completed = $this->service->processOriginalBranchRefund($routed->fresh(), supervisor($this->b1), 'cash');

        expect($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($completed->refund_method)->toBe('cash')
            ->and($items[0]->fresh()->status)->toBe(OnlineOrderItem::STATUS_REFUNDED)
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_REFUNDED, 'the exit through the authority');

        // THE TWO-LEGGED LEDGER, row-by-row (decision 4 / ADR-026):
        // branch debit + online credit, one shared reference, exact chain.
        $legs = CashTransaction::whereIn('transaction_type', [CashTransaction::TYPE_REFUND_DISBURSEMENT, CashTransaction::TYPE_ADVANCE_RECEIPT])
            ->where('reference_type', 'return')->where('reference_id', $return->id)
            ->orderBy('id')->get();

        expect($legs)->toHaveCount(2)
            ->and($legs[0]->transaction_type)->toBe(CashTransaction::TYPE_REFUND_DISBURSEMENT)
            ->and($legs[0]->cash_account_id)->toBe($branchAccount->id)
            ->and((float) $legs[0]->amount)->toBe(-2000.0)
            ->and((float) $legs[0]->balance_after)->toBe(8000.0)
            ->and($legs[1]->transaction_type)->toBe(CashTransaction::TYPE_ADVANCE_RECEIPT)
            ->and($legs[1]->cash_account_id)->toBe($onlineAccount->id)
            ->and((float) $legs[1]->amount)->toBe(2000.0)
            ->and((float) $legs[1]->balance_after)->toBe(2500.0)
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(8000.0)
            ->and((float) $onlineAccount->fresh()->current_balance)->toBe(2500.0, 'the online channel made whole');

        // The audit chain across the whole Path B story.
        $actions = AuditLog::where('reference_type', 'return')->where('reference_id', $return->id)->orderBy('id')->pluck('action')->all();
        expect($actions)->toBe(['online_return.initiate', 'online_return.approve', 'online_return.route_back', 'online_return.complete_path_b']);

        Event::assertDispatchedTimes(ReturnCompleted::class, 1, 'the completion event fires with the BRANCH refund, not the routing');
    });

    it('blocks the branch refund until the garment ARRIVES — the arrival gate holds the refund (named, zero side effects)', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 1, 'advance', 1500);
        $return = orpApprovedReturn([$order, $items]);
        $processor = onlineTeamMember();

        $this->service->completeOnlineReturnPathB($return->fresh(), $processor);

        // The garment is still reserved at the online channel — the
        // transfer has NOT been received yet.
        try {
            $this->service->processOriginalBranchRefund($return->fresh(), supervisor($this->b1), 'cash');
            $this->fail('the refund must wait for the arrival');
        } catch (ValidationException $e) {
            expect($e->errors()['garments'][0])->toContain('has not arrived');
        }

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED, 'the return stays approved — the refund is held')
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_RESERVED)
            ->and(CashTransaction::where('transaction_type', '!=', 'opening_balance')->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| 3 — the COD rules (decision 5 / ADR-026)
|--------------------------------------------------------------------------
*/

describe('COD refund timing — money must have landed before it can leave', function () {
    it('holds the refund BEFORE settlement with the named courier rejection — zero side effects, the return stays approved', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 1, 'cod', 1500);
        $return = orpApprovedReturn([$order, $items]);
        $processor = onlineTeamMember();

        expect($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING);

        try {
            $this->service->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');
            $this->fail('the COD gate must hold the refund before settlement');
        } catch (ValidationException $e) {
            expect($e->errors()['cod'][0])->toContain('with the courier');
        }

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED, 'held, not lost')
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_SOLD, 'nothing restored')
            ->and(CashTransaction::count())->toBe(0, 'no money moved')
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_DELIVERED);
    });

    it('completes the refund AFTER the REAL WF-16 settlement lands — the gate passes on settled money', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 1, 'cod', 1500);
        $return = orpApprovedReturn([$order, $items]);
        $processor = onlineTeamMember();

        $account = orpOnlineAccount();
        orpFundAccount($account, 1000);

        // The REAL settlement (createSettlement + confirmSettlement — the
        // WF-16 write): the COD lands on the online account.
        orpSettleCodOrder($order);

        expect($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_SETTLED)
            ->and((float) $account->fresh()->current_balance)->toBe(2500.0, '1000 opening + 1500 net COD');

        $completed = $this->service->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');

        expect($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_REFUNDED)
            ->and((float) $account->fresh()->current_balance)->toBe(1000.0, '2500 - 1500 refund — the settled money paid out');

        // The ledger chain: opening + settlement credit + refund debit.
        $chain = CashTransaction::orderBy('id')->get();
        expect($chain)->toHaveCount(3)
            ->and((float) $chain[2]->balance_after)->toBe(1000.0)
            ->and((float) $account->fresh()->current_balance)->toBe((float) $chain->sum('amount'), 'the mirror never drifts');
    });

    it('routes the cancel-after-dispatch COD order back with a ZERO-REFUND return — no cash rows, no payment transition', function () {
        [$order, $items, $garments] = orpCancelledAfterDispatch($this->b1, 1, 'cod', 1500);
        $processor = onlineTeamMember();

        $return = $this->service->resolveRefundPendingOrder($order->fresh(), $items->pluck('id')->all(), 'Cancelled after dispatch — routing the garments home', $processor);

        expect($return->total_refund_amount)->toBe('0.00', 'the money was never collected')
            ->and($return->return_type)->toBe(SalesReturn::TYPE_ONLINE)
            ->and($return->branch_id)->toBe($this->online->id);

        $this->service->approveOnlineReturn($return->fresh(), onlineSupervisor());
        $completed = $this->service->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');

        expect($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and(CashTransaction::count())->toBe(0, 'zero amount — no ledger row (the amount <> 0 CHECK)')
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_PENDING, 'no payment transition — nothing moved')
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_RETURNED)
            ->and($items[0]->fresh()->status)->toBe(OnlineOrderItem::STATUS_REFUNDED)
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_RESERVED, 'routed back through the standard engine')
            ->and(TransferRequest::where('to_branch_id', $this->b1->id)->where('notes', 'like', '%'.$return->return_number.'%')->count())->toBe(1);
    });
});

/*
|--------------------------------------------------------------------------
| 4 — the refund_pending resolution (the Phase 4 boundary, anchor #1)
|--------------------------------------------------------------------------
*/

describe('refund_pending resolution', function () {
    it('resolves the advance cancel-after-dispatch order through receive → Path A: refund_pending cleared, the money refunded', function () {
        [$order, $items, $garments] = orpCancelledAfterDispatch($this->b1, 1, 'advance', 1200);
        $processor = onlineTeamMember();

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_REFUND_PENDING)
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED);

        $account = orpOnlineAccount();
        orpFundAccount($account, 1200);

        $return = $this->service->resolveRefundPendingOrder($order->fresh(), $items->pluck('id')->all(), 'Advance cancel-after-dispatch — refunding', $processor);
        $this->service->approveOnlineReturn($return->fresh(), onlineSupervisor());
        $completed = $this->service->completeOnlineReturnPathA($return->fresh(), $processor, 'nagad', 'RF-NG-001');

        expect($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_RETURNED, 'refund_pending CLEARED')
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_REFUNDED)
            ->and($items[0]->fresh()->status)->toBe(OnlineOrderItem::STATUS_REFUNDED)
            ->and((float) $account->fresh()->current_balance)->toBe(0.0)
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_RESERVED);
    });

    it('refuses the resolver for a normal delivered order (the resolver is the boundary flow, not a bypass)', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 1500);

        try {
            $this->service->resolveRefundPendingOrder($order->fresh(), $items->pluck('id')->all(), 'wrong door', onlineTeamMember());
            $this->fail('delivered orders go through the normal receive flow');
        } catch (ValidationException $e) {
            expect($e->errors()['status'][0])->toContain('normal online-return flow');
        }
    });
});

/*
|--------------------------------------------------------------------------
| 5 — partial online returns (decision 13)
|--------------------------------------------------------------------------
*/

describe('partial online returns — partially_refunded and the derived order status', function () {
    it('refunds one of two items: partially_refunded payment status, the order stays delivered', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 2, 'advance', 1000);
        $processor = onlineTeamMember();

        $account = orpOnlineAccount();
        orpFundAccount($account, 3000);

        $return = $this->service->receiveOnlineReturn($order->fresh(), [$items[0]->id], 'One dress wrong', $processor);
        $this->service->approveOnlineReturn($return->fresh(), onlineSupervisor());
        $this->service->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');

        expect($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_PARTIALLY_REFUNDED, 'the derived partial exit')
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_DELIVERED, 'one item outstanding — the goods story is open')
            ->and((float) $order->fresh()->refund_amount)->toBe(1000.0, 'the cumulative refunded amount')
            ->and($items[0]->fresh()->status)->toBe(OnlineOrderItem::STATUS_REFUNDED)
            ->and($items[1]->fresh()->status)->toBe(OnlineOrderItem::STATUS_DELIVERED)
            ->and((float) $account->fresh()->current_balance)->toBe(2000.0);

        // The route-back ran for the ONE item only.
        expect(TransferRequest::where('from_branch_id', $this->online->id)->where('to_branch_id', $this->b1->id)->count())->toBe(1);
    });

    it('closes the refund across visits: the second return flips the order to returned and the payment to refunded', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 2, 'advance', 1000);
        $processor = onlineTeamMember();

        $account = orpOnlineAccount();
        orpFundAccount($account, 3000);

        $return1 = $this->service->receiveOnlineReturn($order->fresh(), [$items[0]->id], 'First visit', $processor);
        $this->service->approveOnlineReturn($return1->fresh(), onlineSupervisor());
        $this->service->completeOnlineReturnPathA($return1->fresh(), $processor, 'cash');

        expect($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_PARTIALLY_REFUNDED);

        $return2 = $this->service->receiveOnlineReturn($order->fresh(), [$items[1]->id], 'Second visit', $processor);
        $this->service->approveOnlineReturn($return2->fresh(), onlineSupervisor());
        $this->service->completeOnlineReturnPathA($return2->fresh(), $processor, 'cash');

        expect($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_REFUNDED, 'the partially_refunded → refunded edge (the map)')
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_RETURNED)
            ->and((float) $order->fresh()->refund_amount)->toBe(2000.0, 'the cumulative amount updated')
            ->and((float) $account->fresh()->current_balance)->toBe(1000.0);
    });
});

/*
|--------------------------------------------------------------------------
| 6 — duplicate prevention (the backstops)
|--------------------------------------------------------------------------
*/

describe('duplicate prevention — the friendly guard and the raw-SQL backstop', function () {
    it('names the prior return on a second receive of the same item', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 1500);
        $return = $this->service->receiveOnlineReturn($order->fresh(), $items->pluck('id')->all(), 'First', onlineTeamMember());

        try {
            $this->service->receiveOnlineReturn($order->fresh(), $items->pluck('id')->all(), 'Second', onlineTeamMember());
            $this->fail('the duplicate receive must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['items'][0])->toContain('already returned')
                ->and($e->errors()['items'][0])->toContain((string) $return->id);
        }

        expect(SalesReturn::count())->toBe(1);
    });

    it('proves the raw-SQL backstop — a second return_items row with the same online_order_item_id hits 23505', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 1500);
        $return = $this->service->receiveOnlineReturn($order->fresh(), $items->pluck('id')->all(), 'First', onlineTeamMember());
        $returnItem = $return->items()->first();

        DB::statement(
            'insert into return_items (return_id, garment_id, online_order_item_id, refund_amount, disposition, created_at) '
            ."values ({$return->id}, {$returnItem->garment_id}, {$returnItem->online_order_item_id}, 1500, 'restock', now())"
        );
    })->throws(QueryException::class, 'return_items_online_order_item_unique');
});

/*
|--------------------------------------------------------------------------
| 7 — the defective composition at the online channel
|--------------------------------------------------------------------------
*/

describe('defective online returns — the WF-11 → WF-12 junction', function () {
    it('composes restore → damage report at the online channel, and the damaged garment routes to Main Branch through the custody flow', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 1, 'advance', 1500);
        $processor = onlineTeamMember();
        $mainBranch = mainBranch();

        $return = $this->service->receiveOnlineReturn($order->fresh(), $items->pluck('id')->all(), 'Zip broken', $processor, [$items[0]->id => ReturnItem::DISPOSITION_DAMAGED]);

        expect($return->is_defective)->toBeTrue();

        $this->service->approveOnlineReturn($return->fresh(), onlineSupervisor());
        $this->service->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');

        // TWO governed movements: the restore, then the damage re-block.
        $movements = InventoryMovement::whereIn('movement_type', [InventoryMovement::TYPE_RETURN_FROM_CUSTOMER, InventoryMovement::TYPE_DAMAGE_REPORT])
            ->orderBy('id')->get();
        expect($movements)->toHaveCount(2)
            ->and($movements[0]->movement_type)->toBe(InventoryMovement::TYPE_RETURN_FROM_CUSTOMER)
            ->and($movements[1]->movement_type)->toBe(InventoryMovement::TYPE_DAMAGE_REPORT)
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and($garments[0]->fresh()->current_branch_id)->toBe($this->online->id, 'the report is AT the online channel');

        $report = DamageReport::first();
        expect($report)->not()->toBeNull()
            ->and($report->branch_id)->toBe($this->online->id)
            ->and($report->damage_description)->toContain($return->return_number);

        // THE DAMAGE CUSTODY ROUTING — verify + routeToMain (the 5.2/5.3
        // flow, admin-driven here: the online roles hold damage.report
        // only), then the Main-Branch inspection custody (5.3).
        $damageService = app(DamageService::class);
        $admin = adminUser();

        $damageService->verifyDamage($report->fresh(), $admin, 'Verified defective zip');
        $damageService->routeToMain($report->fresh(), $admin);

        expect($report->fresh()->disposition)->toBe('send_to_main')
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED, 'the honest-custody model: the garment stays damaged until Main confirms');
    });
});

/*
|--------------------------------------------------------------------------
| 8 — the permission matrix at service level (the 5.6 grant-gap fix)
|--------------------------------------------------------------------------
*/

describe('permissions — the grant-gap fix live, the limit surfaces, the scopes', function () {
    it('lets online_team initiate (the grant-gap fix) and online_supervisor approve within limit; salesperson 403 everywhere', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 1500);

        // THE GRANT-GAP FIX: online_team CAN initiate (the 5.6 correction).
        $return = $this->service->receiveOnlineReturn($order->fresh(), $items->pluck('id')->all(), 'reason', onlineTeamMember());
        expect($return)->toBeInstanceOf(SalesReturn::class);

        // The online supervisor approves within limit.
        $approved = $this->service->approveOnlineReturn($return->fresh(), onlineSupervisor());
        expect($approved->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED);

        // SALESPEOPLE 403 EVERYWHERE (physical staff is not the channel).
        foreach ([
            'receiveOnlineReturn' => fn (OnlineReturnService $s) => $s->receiveOnlineReturn($order->fresh(), $items->pluck('id')->all(), 'x', salesperson($this->b1)),
            'approveOnlineReturn' => fn (OnlineReturnService $s) => $s->approveOnlineReturn($return->fresh(), salesperson($this->b1)),
            'completeOnlineReturnPathA' => fn (OnlineReturnService $s) => $s->completeOnlineReturnPathA($return->fresh(), salesperson($this->b1), 'cash'),
        ] as $name => $call) {
            try {
                $call($this->service);
                $this->fail("{$name} must refuse physical staff");
            } catch (AuthorizationException $e) {
                expect($e->getMessage())->toBeTruthy();
            }
        }
    });

    it('escalates above-limit approvals to the admin with the NAMED error; admin approves any amount', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 9000);

        $return = $this->service->receiveOnlineReturn($order->fresh(), $items->pluck('id')->all(), 'expensive dress', onlineTeamMember());

        try {
            $this->service->approveOnlineReturn($return->fresh(), onlineSupervisor());
            $this->fail('above-limit approvals escalate to the admin');
        } catch (ValidationException $e) {
            expect($e->errors()['approval'][0])->toContain('requires Main Branch Admin approval');
        }

        $this->service->approveOnlineReturn($return->fresh(), adminUser());
        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED);
    });

    it('scopes Path A completion to the online channel — the branch supervisor completes Path B refunds, not Path A', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 1500);
        $return = orpApprovedReturn([$order, $items]);

        try {
            $this->service->completeOnlineReturnPathA($return->fresh(), supervisor($this->b1), 'cash');
            $this->fail('branch staff cannot complete Path A at the online channel');
        } catch (AuthorizationException $e) {
            expect($e->getMessage())->toContain('permission to process online returns');
        }

        // The branch supervisor CAN process the Path B refund (their own
        // branch context) — verified in the Path B battery; here the
        // token gate is proven: processBranchRefund passes for them.
        expect(supervisor($this->b1)->can('processBranchRefund', $return))->toBeTrue()
            ->and(onlineTeamMember()->can('processBranchRefund', $return))->toBeFalse('online team never pays out branch cash');
    });
});

/*
|--------------------------------------------------------------------------
| 9 — the fiscal-year boundary
|--------------------------------------------------------------------------
*/

describe('fiscal-year boundary — RET serials and the closed-FY gate', function () {
    it('generates RET serials in the current fiscal year and refuses completion into a closed one', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 1500);

        $return = $this->service->receiveOnlineReturn($order->fresh(), $items->pluck('id')->all(), 'reason', onlineTeamMember());
        expect($return->return_number)->toMatch('/^RET-\d{2}-\d{5}$/');

        $this->service->approveOnlineReturn($return->fresh(), onlineSupervisor());

        // Close the fiscal year — the movement + cash ledgers are
        // period-bound; completion refuses with a named rejection.
        FiscalYear::query()->update(['is_closed' => true]);

        try {
            $this->service->completeOnlineReturnPathA($return->fresh(), onlineTeamMember(), 'cash');
            $this->fail('a closed fiscal year blocks completion');
        } catch (ValidationException $e) {
            expect($e->errors()['fiscal_year'][0])->toContain('No active fiscal year');
        }

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED)
            ->and(CashTransaction::count())->toBe(0)
            ->and(Garment::find($items[0]->garment_id)->current_status)->toBe(Garment::STATUS_SOLD);
    });
});

/*
|--------------------------------------------------------------------------
| 10 — the cash hand-off guard extension (ADR-026)
|--------------------------------------------------------------------------
*/

describe('the cash hand-off guard — the exact sanctioned type set per path', function () {
    it('Path A writes ONLY refund_disbursement rows (query-level)', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 1500);
        $return = orpApprovedReturn([$order, $items]);
        $account = orpOnlineAccount();
        orpFundAccount($account, 5000);

        $this->service->completeOnlineReturnPathA($return->fresh(), onlineTeamMember(), 'bkash', 'RF-GUARD-A');

        $types = CashTransaction::distinct()->orderBy('transaction_type')->pluck('transaction_type')->all();
        expect($types)->toBe(['opening_balance', 'refund_disbursement'], 'Path A writes ONLY refund_disbursement (plus the fixture opening row)');

        $refundTypes = CashTransaction::where('reference_type', 'return')->distinct()->pluck('transaction_type')->all();
        expect($refundTypes)->toBe([CashTransaction::TYPE_REFUND_DISBURSEMENT]);
    });

    it('Path B writes ONLY refund_disbursement + advance_receipt (the ADR-026 pair set, query-level)', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 1500);
        $return = orpApprovedReturn([$order, $items]);

        $branchAccount = orpBranchAccount($this->b1->id);
        orpFundAccount($branchAccount, 10000);

        $this->service->completeOnlineReturnPathB($return->fresh(), onlineTeamMember());
        orpRouteAndReceive($return->fresh(), onlineTeamMember(), $this->b1);
        $this->service->processOriginalBranchRefund($return->fresh(), supervisor($this->b1), 'cash');

        $refundTypes = CashTransaction::where('reference_type', 'return')->distinct()->orderBy('transaction_type')->pluck('transaction_type')->all();
        expect($refundTypes)->toBe([CashTransaction::TYPE_ADVANCE_RECEIPT, CashTransaction::TYPE_REFUND_DISBURSEMENT], 'the exact ADR-026 type set — nothing else ever appears from a Path B refund');
    });
});

/*
|--------------------------------------------------------------------------
| The online window (WF-11 step 4)
|--------------------------------------------------------------------------
*/

describe('the 7-day window', function () {
    it('rejects a delivered order past the window with the named deadline', function () {
        [$order, $items] = orpDeliveredOrder($this->b1, 1, 'advance', 1500);

        // Age the delivery past the 7-day window.
        DB::table('online_orders')->where('id', $order->id)->update(['delivered_at' => now()->subDays(8)]);

        try {
            $this->service->receiveOnlineReturn($order->fresh(), $items->pluck('id')->all(), 'late', onlineTeamMember());
            $this->fail('the window must refuse late returns');
        } catch (ValidationException $e) {
            expect($e->errors()['window'][0])->toContain('return window closed');
        }

        expect(SalesReturn::count())->toBe(0);
    });
});
