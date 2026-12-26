<?php

namespace App\Modules\Returns\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\DamagedStock\Events\DamageReported;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\DamagedStock\Services\DamageReportNumberService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Inventory\Support\FrozenGarmentRefusal;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Online\Services\OnlinePaymentService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Returns\Events\ReturnCompleted;
use App\Modules\Returns\Events\ReturnInitiated;
use App\Modules\Returns\Models\ReturnItem;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Sales\Models\PaymentMethod;
use App\Modules\Transfers\Events\TransferRequested;
use App\Modules\Transfers\Services\TransferService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * OnlineReturnService — the WF-11 online-return core (Session 5.6), the
 * orchestrator COMPOSING Session 5.4's primitives. Backend-only; the UI
 * is 5.7.
 *
 * THE WF-11 SHAPE (docs/04 WF-11; docs/19 §Session 5.6 deliverable 2;
 * docs/19 §3.7 decisions 1, 4, 5, 13):
 *
 *   The customer's garments come back to the ONLINE CHANNEL physically,
 *   but in the LEDGER they are still `sold` AT the online branch (courier
 *   dispatch marked them sold in Phase 4 — the sale movement's reference
 *   convention). The flow is therefore:
 *
 *     1. receiveOnlineReturn   — WF-11 steps 1-5: the pending document
 *                                (NO garment movement — the same
 *                                pending-touches-nothing rule as WF-10).
 *     2. approveOnlineReturn   — WF-11 step 6a: the SAME two-phase refund
 *                                machine and limit surface as physical
 *                                returns (BRD §11.3 "the same
 *                                configurable limit"), with the ONLINE
 *                                within-limit token
 *                                (online.refund.approve.limited).
 *     3. ONE OF THE TWO PATHS (the online supervisor's operational
 *        choice — the system never refuses a Path A debit for balance,
 *        ADR-025's minimal-cash rule; the 5.7 UI surfaces the advisory
 *        balance check):
 *
 *        Path A — completeOnlineReturnPathA: refund NOW from the
 *                online-channel account, THEN route the garments back.
 *                ONE transaction: restore (sold → available AT online)
 *                → refund debit → payment-status exit THROUGH
 *                OnlinePaymentService::recordRefund → order/items exit →
 *                route-back transfer requests THROUGH
 *                TransferService::createRequest (per item, the ADR-006
 *                pattern, system-initiated, the standard engine works
 *                UNCHANGED — decision 1).
 *
 *        Path B — completeOnlineReturnPathB: route the garments back
 *                WITHOUT refunding (return stays `approved` — the
 *                two-phase machine earning its keep), then
 *                processOriginalBranchRefund AT the original branch once
 *                the garments arrive: the branch refunds the customer
 *                (branch-account debit) and the online-channel account
 *                is made whole (the reimbursement credit) — the
 *                two-legged inter-account entry sharing the return
 *                reference (decision 4, ADR-026).
 *
 *     4. resolveRefundPendingOrder — the Phase 4 boundary (anchor #1):
 *        a `refund_pending` advance order (cancel-after-dispatch —
 *        garments sold, money collected) resolves THROUGH this same
 *        flow; a COD `cancelled` order (money never collected) gets the
 *        SAME garment-routing path with a ZERO-REFUND return
 *        (total_refund_amount = 0 — the return exists for the garment
 *        routing + audit story). NO new order statuses, NO direct
 *        status writes outside the documented services.
 *
 *     5. Defective online returns compose the damage flow EXACTLY like
 *        5.4 (restore → damage_report → auto-created DMG row at the
 *        ONLINE channel); the damaged garment then routes to Main Branch
 *        through 5.2/5.3's custody flow (verify → routeToMain →
 *        inspection) — WF-11 step 8 satisfied WITHOUT touching the
 *        transfer pipeline (decision 8).
 *
 * COD REFUND TIMING (decision 5, ADR-026): a COD order's refund is
 * payable ONLY after its COD was settled (payment_status = cod_settled)
 * — before settlement the money is with the courier and refunding would
 * spend money that never landed. A COD return sits `approved` with the
 * refund HELD until settlement lands (the 5.7 view surfaces the blocked
 * reason); the gate is re-verified under the ORDER row lock at every
 * completion attempt. Advance orders refund immediately (the money was
 * received at recordAdvance time). The refund-vs-settlement race is
 * contention-tested (OnlineReturnConcurrencyTest).
 *
 * Lock discipline (ADR-020 + the CourierSettlementService global
 * ordering): the RETURN row FIRST, the ORDER row SECOND (the payment
 * authority + the COD gate), garment rows THIRD (ascending id), the
 * cash-account rows LAST (ascending account id — decision 4's
 * "under both account locks (ascending account-id order)"). Every state
 * guard is re-verified AFTER its lock (the TOCTOU split). Garment
 * mutation happens ONLY through InventoryMovementService::record() —
 * this service is a CALLER of record(), never a garment writer (the
 * guard allow-list does not change — decision 14).
 *
 * The route-back transfer requests are created with
 * $systemInitiated = true + $fireDomainEvent = false INSIDE the
 * completion transaction (ADR-021: the TransferRequested events are
 * collected and re-fired ONLY after the OUTER commit — firing inside the
 * savepoint would announce transfers a rollback later discards). The
 * approve/dispatch/receive steps then proceed through the UNCHANGED
 * standard machinery — the transfer-actor seeder surface (the docs/05
 * matrix grants the online supervisor transfer approve/dispatch/receive)
 * landed in Session 5.7 with the screens that operate it (the
 *
 * @deferred(5.7) promise kept — the online supervisor drives the
 * route-back's approve + dispatch from the standard transfer UI).
 *
 * purchase_cost and supplier data are structurally absent from every
 * payload — the Returns module never reads them (rule 8).
 */
class OnlineReturnService
{
    public function __construct(
        protected InventoryMovementService $inventoryMovementService,
        protected ReturnNumberService $returnNumberService,
        protected DamageReportNumberService $damageReportNumberService,
        protected OnlinePaymentService $onlinePaymentService,
        protected TransferService $transferService,
    ) {}

    /*
    |--------------------------------------------------------------------------
    | WF-11 steps 1-5 — the receive/initiation (the pending document)
    |--------------------------------------------------------------------------
    */

    /**
     * Receive + initiate an online return (WF-11 steps 1-5) — the pending
     * document. NO garment movement, NO refund, NO cash: a pending return
     * changes NOTHING (asserted by test — the 5.4 rule).
     *
     * Eligibility (ALL named specifically):
     *  - the ORDER is `delivered` (items `delivered`) — the normal case;
     *  - OR `refund_pending` (items `courier_dispatched`) — the Phase 4
     *    cancel-after-dispatch output (anchor #1; the garments are sold
     *    and physically back at the online channel — the receive step
     *    records the physical fact);
     *  - OR `cancelled` on a COD order (items `courier_dispatched`) — the
     *    zero-refund garment-routing case (resolveRefundPendingOrder);
     *    an advance order can never be `cancelled` after dispatch (4.6
     *    maps advance → refund_pending), so a cancelled advance order is
     *    a named rejection;
     *  - the RETURN WINDOW (WF-11 step 4): 7 days from delivery —
     *    `config('nondon.return_policy.return_period_days')` (the same
     *    default the sale-time snapshot uses; online orders carry no
     *    snapshot column — docs/03 §3.8 defines none, the global policy
     *    IS the online policy). A never-delivered order (refund_pending /
     *    cancelled) has no window — the cancellation is its own story.
     *  - duplicate prevention: any return item already linked to one of
     *    the order items → named rejection with the prior return (the
     *    friendly guard; the partial-unique backstop
     *    return_items_online_order_item_unique is the race truth).
     *  - the garments are physically AT the online channel (their
     *    current branch — the return's processing branch — is an
     *    online-channel branch and all items agree).
     *
     * @param  array<int, int|string>  $itemIds  the online order items
     *                                           being returned (each MUST
     *                                           belong to the order;
     *                                           duplicates rejected)
     * @param  array<int, int|string, string>  $itemDispositions  optional
     *                                                            per-item disposition
     *                                                            map (item_id =>
     *                                                            'restock'|'damaged') —
     *                                                            the defective marking
     *                                                            that drives the WF-11
     *                                                            → WF-12 composition at
     *                                                            completion
     *
     * @throws AuthorizationException when $onlineStaff lacks the online-
     *                                initiation authority
     * @throws ValidationException on every named eligibility failure (zero
     *                             rows written on any path)
     */
    public function receiveOnlineReturn(
        OnlineOrder $order,
        array $itemIds,
        string $reason,
        User $onlineStaff,
        array $itemDispositions = [],
    ): SalesReturn {
        // ── Authorization (policy — return.initiate, online scope) ────────
        if (! $onlineStaff->can('initiateOnline', SalesReturn::class)) {
            throw new AuthorizationException(__('You do not have permission to initiate online returns.'));
        }

        // ── Input shape (before anything is written) ──────────────────────
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => __('A return reason is required.'),
            ]);
        }

        $itemIds = array_map(fn ($id) => (int) $id, $itemIds);

        if ($itemIds === []) {
            throw ValidationException::withMessages([
                'items' => __('Select at least one item to return.'),
            ]);
        }

        if (count($itemIds) !== count(array_unique($itemIds))) {
            throw ValidationException::withMessages([
                'items' => __('Each item may appear only once in a return.'),
            ]);
        }

        foreach ($itemDispositions as $disposition) {
            if (! in_array($disposition, ReturnService::INITIATION_DISPOSITIONS, true)) {
                throw ValidationException::withMessages([
                    'dispositions' => __('Invalid disposition ":disposition" (allowed: :allowed).', [
                        'disposition' => $disposition,
                        'allowed' => implode(', ', ReturnService::INITIATION_DISPOSITIONS),
                    ]),
                ]);
            }
        }

        $fiscalYear = FiscalYear::active()->first();

        if (! $fiscalYear) {
            throw ValidationException::withMessages([
                'fiscal_year' => __('No active fiscal year. Cannot initiate a return.'),
            ]);
        }

        $return = DB::transaction(function () use ($order, $itemIds, $reason, $onlineStaff, $itemDispositions, $fiscalYear) {
            // 1. Lock the ORDER row — the serialization point against a
            //    concurrent cancellation/settlement/return on the order.
            $lockedOrder = OnlineOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            // 2. THE ORDER-STATUS RULE (all named specifically).
            $zeroRefund = false;

            if ($lockedOrder->status === OnlineOrder::STATUS_DELIVERED) {
                // 3. THE RETURN WINDOW (WF-11 step 4) — 7 days from
                //    delivery, the online policy's global default (the
                //    same config the sale-time snapshot reads). A faked
                //    current config on a never-delivered order cannot
                //    apply — those orders skip this branch entirely.
                $returnPeriodDays = (int) config('nondon.return_policy.return_period_days', 7);
                $deadline = $lockedOrder->delivered_at->copy()->addDays($returnPeriodDays);

                if (now()->gt($deadline)) {
                    throw ValidationException::withMessages([
                        'window' => __('The return window closed :deadline (:days days after delivery) — this order can no longer be returned.', [
                            'deadline' => $deadline->format('Y-m-d H:i'),
                            'days' => $returnPeriodDays,
                        ]),
                    ]);
                }
            } elseif ($lockedOrder->status === OnlineOrder::STATUS_REFUND_PENDING) {
                // The Phase 4 cancel-after-dispatch output (anchor #1):
                // the advance money was collected — the return refunds it.
            } elseif ($lockedOrder->status === OnlineOrder::STATUS_CANCELLED) {
                // The zero-refund garment-routing case: COD orders only
                // (4.6 maps advance cancellations to refund_pending — a
                // cancelled advance order cannot exist; the named check
                // keeps the invariant local).
                if ($lockedOrder->payment_method !== OnlineOrder::PAYMENT_METHOD_COD) {
                    throw ValidationException::withMessages([
                        'status' => __('A cancelled ADVANCE order cannot be returned — the refund flow for cancelled advance orders is refund_pending, not cancelled.'),
                    ]);
                }

                $zeroRefund = true; // the money was never collected — routing + audit story only
            } else {
                throw ValidationException::withMessages([
                    'status' => __('Only a delivered, refund_pending, or cancelled (COD) order can be returned — order :number is :status.', [
                        'number' => $lockedOrder->order_number,
                        'status' => $lockedOrder->statusLabel(),
                    ]),
                ]);
            }

            // 4. The ITEMS — belong to the order, in the expected state
            //    (delivered for delivered orders; courier_dispatched for
            //    the cancel-after-dispatch cases), each requested once.
            $itemsById = $lockedOrder->items()->get()->keyBy('id');

            $requestedItems = [];

            foreach ($itemIds as $itemId) {
                $item = $itemsById->get($itemId);

                if (! $item) {
                    throw ValidationException::withMessages([
                        'items' => __('Item :id does not belong to order :number.', [
                            'id' => $itemId,
                            'number' => $lockedOrder->order_number,
                        ]),
                    ]);
                }

                $expectedStatus = $lockedOrder->status === OnlineOrder::STATUS_DELIVERED
                    ? OnlineOrderItem::STATUS_DELIVERED
                    : OnlineOrderItem::STATUS_COURIER_DISPATCHED;

                if ($item->status !== $expectedStatus) {
                    throw ValidationException::withMessages([
                        'items' => __('Item :id is :status — returnable items for a :order_status order must be :expected.', [
                            'id' => $itemId,
                            'status' => $item->status,
                            'order_status' => $lockedOrder->statusLabel(),
                            'expected' => $expectedStatus,
                        ]),
                    ]);
                }

                $requestedItems[$itemId] = $item;
            }

            // 5. Duplicate prevention — the FRIENDLY guard (the partial
            //    unique backstop is the race-proof truth below).
            $alreadyReturned = ReturnItem::query()
                ->whereIn('online_order_item_id', array_keys($requestedItems))
                ->get(['online_order_item_id', 'return_id'])
                ->keyBy('online_order_item_id');

            foreach ($requestedItems as $itemId => $item) {
                if ($alreadyReturned->has($itemId)) {
                    throw ValidationException::withMessages([
                        'items' => __('Item :id was already returned (return #:return) — an order item can be returned only once.', [
                            'id' => $itemId,
                            'return' => $alreadyReturned->get($itemId)->return_id,
                        ]),
                    ]);
                }
            }

            // 6. Lock the garment rows ascending id (ADR-020 rule 5 —
            //    initiation mutates NOTHING, but the deterministic order
            //    keeps every return-path actor in one global lock order).
            //    The garments must physically be AT the online channel —
            //    the return's processing branch is the garments' CURRENT
            //    branch, and all items must agree on it (one physical
            //    receipt point; WF-11 steps 1-2).
            $garments = Garment::whereIn('id', collect($requestedItems)->pluck('garment_id')->all())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $onlineBranchId = null;

            foreach ($requestedItems as $itemId => $item) {
                $garment = $garments->get($item->garment_id);

                if (! $garment) {
                    throw ValidationException::withMessages([
                        'items' => __('Garment :id no longer exists.', ['id' => $item->garment_id]),
                    ]);
                }

                // Session 7.2 (docs/25 §3.7 decision 16): the frozen copy is
                // named on every online-return garment check (WF-18 step 4).
                if ($garment->current_status !== Garment::STATUS_SOLD) {
                    throw ValidationException::withMessages([
                        'items' => FrozenGarmentRefusal::copy($garment, 'initiating an online return')
                            ?? __('Garment :barcode is not sold (status :status) — a return can only be initiated for a sold garment.', [
                                'barcode' => $garment->barcode,
                                'status' => $garment->current_status,
                            ]),
                    ]);
                }

                if ($onlineBranchId === null) {
                    $onlineBranchId = (int) $garment->current_branch_id;
                } elseif ((int) $garment->current_branch_id !== $onlineBranchId) {
                    throw ValidationException::withMessages([
                        'items' => __('The returned garments are not at one branch — an online return is received at ONE online-channel location.'),
                    ]);
                }
            }

            $onlineBranch = Branch::find($onlineBranchId);

            if (! $onlineBranch || ! $onlineBranch->is_online_channel) {
                throw ValidationException::withMessages([
                    'items' => __('The garments are not at the online channel — WF-11 returns are received at the online-channel branch.'),
                ]);
            }

            // 7. The RET-YY-NNNNN serial (advisory offset 9000005 + FY).
            //    A closed fiscal year throws INSIDE the transaction — the
            //    whole transaction rolls back and NO serial is consumed.
            $returnNumber = $this->returnNumberService->generateNextReturnNumber($fiscalYear);

            // 8. THE PENDING DOCUMENT — server-side totals only (the 4.8
            //    rule): the refund per item is the immutable item
            //    final_price (decision 14) — or ZERO for the cancelled-COD
            //    routing case (the money was never collected). NO stock
            //    movement, NO refund, NO cash.
            $itemRows = [];

            foreach ($requestedItems as $itemId => $item) {
                $itemRows[] = [
                    'garment_id' => $item->garment_id,
                    'online_order_item_id' => $item->id,
                    'refund_amount' => $zeroRefund ? 0 : (float) $item->final_price,
                    'disposition' => $itemDispositions[$itemId] ?? ReturnItem::DISPOSITION_RESTOCK,
                ];
            }

            $totalRefund = (float) array_reduce(
                $itemRows,
                fn ($carry, $row) => bcadd((string) $carry, (string) $row['refund_amount'], 2),
                '0'
            );

            $return = SalesReturn::create([
                'return_number' => $returnNumber,
                'return_type' => SalesReturn::TYPE_ONLINE,
                'original_online_order_id' => $lockedOrder->id,
                'branch_id' => $onlineBranchId,
                'processed_by' => $onlineStaff->id,
                'customer_id' => $lockedOrder->customer_id,
                'total_refund_amount' => $totalRefund,
                'refund_status' => SalesReturn::REFUND_STATUS_PENDING,
                'return_reason' => $reason,
                'is_defective' => in_array(ReturnItem::DISPOSITION_DAMAGED, array_column($itemRows, 'disposition'), true),
            ]);

            foreach ($itemRows as $row) {
                // returned_at = the PHYSICAL RECEIPT fact (WF-11 steps 1-2
                // — the garment came back to the online channel before
                // any refund decision; Path B receives days before the
                // refund completes — the 5.1 migration's documented
                // extension).
                $return->items()->create($row + ['returned_at' => now()]);
            }

            // 9. Audit INSIDE the transaction — atomic with the write.
            event(new AuditableEvent('online_return.initiate', [
                'category' => 'returns',
                'reference_type' => 'return',
                'reference_id' => $return->id,
                'new_values' => [
                    'return_number' => $returnNumber,
                    'return_type' => SalesReturn::TYPE_ONLINE,
                    'order_number' => $lockedOrder->order_number,
                    'order_status' => $lockedOrder->status,
                    'branch_id' => $return->branch_id,
                    'initiated_by' => $onlineStaff->id,
                    'total_refund_amount' => $totalRefund,
                    'zero_refund' => $zeroRefund,
                    'refund_status' => SalesReturn::REFUND_STATUS_PENDING,
                    'is_defective' => $return->is_defective,
                    'items' => collect($itemRows)->map(fn ($row) => [
                        'garment_id' => $row['garment_id'],
                        'online_order_item_id' => $row['online_order_item_id'],
                        'refund_amount' => (float) $row['refund_amount'],
                        'disposition' => $row['disposition'],
                    ])->all(),
                ],
                'reason' => $reason,
                'user_id' => $onlineStaff->id,
                'branch_id' => $return->branch_id,
            ]));

            return $return;
        });

        // ── ADR-021: the domain event fires ONLY after commit ─────────────
        event(new ReturnInitiated(
            returnId: $return->id,
            itemCount: $return->items()->count(),
            isDefective: $return->is_defective,
        ));

        return $return->fresh(['items']);
    }

    /*
    |--------------------------------------------------------------------------
    | The Phase 4 boundary (anchor #1) — refund_pending resolution
    |--------------------------------------------------------------------------
    */

    /**
     * Resolve a `refund_pending` order (or a cancelled COD order) through
     * the return flow — the Phase 4 boundary (docs/19 §3.8 anchor #1;
     * docs/19 §Session 5.6 deliverable 2).
     *
     * The Phase 4 cancel-after-dispatch flow parked its output states for
     * exactly this session:
     *  - ADVANCE order → `refund_pending` (money collected, garments
     *    sold): resolves as a NORMAL return (the refund follows Path A/B);
     *  - COD order → `cancelled` (money never collected, garments sold):
     *    gets the SAME garment-routing path with a ZERO-REFUND return
     *    (total_refund_amount = 0 — the return exists for the garment
     *    routing + audit story; no cash rows, no payment transition).
     *
     * NO new order statuses, NO direct status writes — everything through
     * the documented services (this method delegates to
     * receiveOnlineReturn, which owns the per-status eligibility rules and
     * the zero-refund semantics).
     *
     * @throws AuthorizationException|ValidationException (delegated —
     *                                                    receiveOnlineReturn's named surfaces)
     */
    public function resolveRefundPendingOrder(
        OnlineOrder $order,
        array $itemIds,
        string $reason,
        User $onlineStaff,
        array $itemDispositions = [],
    ): SalesReturn {
        // The named pre-check (a clearer rejection than the generic
        // status rule for the anchor flow this method exists for):
        // only the two Phase 4 outputs are resolvable here.
        if (! in_array($order->status, [OnlineOrder::STATUS_REFUND_PENDING, OnlineOrder::STATUS_CANCELLED], true)) {
            throw ValidationException::withMessages([
                'status' => __('Only a refund_pending (advance) or cancelled (COD) order resolves through the refund-pending flow — order :number is :status. Delivered orders return through the normal online-return flow.', [
                    'number' => $order->order_number,
                    'status' => $order->statusLabel(),
                ]),
            ]);
        }

        return $this->receiveOnlineReturn($order, $itemIds, $reason, $onlineStaff, $itemDispositions);
    }

    /*
    |--------------------------------------------------------------------------
    | WF-11 step 6a — the approval state machine (the online limit surface)
    |--------------------------------------------------------------------------
    */

    /**
     * Approve a pending ONLINE return — pending → approved, the SAME
     * two-phase machine as physical returns (decision 11) with the ONLINE
     * within-limit token (BRD §11.3 "the same configurable limit"):
     *
     *  - ≤ limit: online.refund.approve.limited (online supervisor) OR
     *    return.approve.unlimited (admin);
     *  - ABOVE limit: return.approve.unlimited (admin) ONLY — an online
     *    supervisor attempting an above-limit refund gets the NAMED
     *    escalation error ("requires Main Branch Admin approval"), never
     *    a silent 403.
     *
     * Branch scope: the return's branch (the online channel) — admin
     * exempt. Zero cash/stock side effects (asserted).
     *
     * @throws AuthorizationException when $approver lacks the authority
     *                                or is outside the branch (non-admin)
     * @throws ValidationException when the return is no longer pending
     */
    public function approveOnlineReturn(SalesReturn $return, User $approver): SalesReturn
    {
        // ── Authority (token + branch, before any lock) ───────────────────
        if (! $approver->can('online.refund.approve.limited') && ! $approver->can('return.approve.unlimited')) {
            throw new AuthorizationException(__('You do not have permission to approve online refunds.'));
        }

        if (! $approver->hasRole('main_branch_admin')
            && (int) $approver->assigned_branch_id !== (int) $return->branch_id) {
            throw new AuthorizationException(__('You can only approve returns at your own branch.'));
        }

        $return = DB::transaction(function () use ($return, $approver) {
            // WITHOUT the branch scope — the service re-lock is a
            // serialization point, not a data filter (the authority above
            // already pinned the actor to the return's branch; a scoped
            // re-lock would make the row INVISIBLE to the very actor the
            // authority named). Session 5.7 fix: the UI exposed this on the
            // Path B branch actor — regression-tested in OnlineReturnUiTest.
            $locked = SalesReturn::withoutBranchScope()->whereKey($return->id)->lockForUpdate()->first();

            if (! $locked) {
                throw ValidationException::withMessages([
                    'return' => __('Return :number no longer exists.', ['number' => $return->return_number]),
                ]);
            }

            if ($locked->refund_status !== SalesReturn::REFUND_STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'status' => __('Only a pending return can be approved (return :number is :status).', [
                        'number' => $locked->return_number,
                        'status' => $locked->refund_status,
                    ]),
                ]);
            }

            // THE LIMIT CHECK — the same limit surface as physical returns
            // (decision 7's system_settings key), inside the transaction
            // under the return-row lock.
            $limit = SalesReturn::refundApprovalLimit();
            $amount = (float) $locked->total_refund_amount;
            $aboveLimit = $amount > $limit;

            if ($aboveLimit && ! $approver->can('return.approve.unlimited')) {
                throw ValidationException::withMessages([
                    'approval' => __('Refund :amount exceeds the supervisor approval limit :limit — this return requires Main Branch Admin approval.', [
                        'amount' => number_format($amount, 2),
                        'limit' => number_format($limit, 2),
                    ]),
                ]);
            }

            if (! $aboveLimit && ! $approver->can('online.refund.approve.limited') && ! $approver->can('return.approve.unlimited')) {
                throw new AuthorizationException(__('You do not have permission to approve online refunds.'));
            }

            $locked->update([
                'refund_status' => SalesReturn::REFUND_STATUS_APPROVED,
                'approved_by' => $approver->id,
                'approved_at' => now(),
            ]);

            event(new AuditableEvent('online_return.approve', [
                'category' => 'returns',
                'reference_type' => 'return',
                'reference_id' => $locked->id,
                'previous_values' => [
                    'refund_status' => SalesReturn::REFUND_STATUS_PENDING,
                ],
                'new_values' => [
                    'refund_status' => SalesReturn::REFUND_STATUS_APPROVED,
                    'approved_by' => $approver->id,
                    'total_refund_amount' => $amount,
                    'approval_limit' => $limit,
                    'within_limit' => ! $aboveLimit,
                ],
                'user_id' => $approver->id,
                'branch_id' => $locked->branch_id,
            ]));

            return $locked;
        });

        return $return->fresh();
    }

    /*
    |--------------------------------------------------------------------------
    | WF-11 step 6 — Path A (refund now, route back)
    |--------------------------------------------------------------------------
    */

    /**
     * Complete an approved online return via PATH A (WF-11 step 6 Path A;
     * docs/19 §3.7 decisions 1, 4, 5) — refund NOW from the online-channel
     * account, garments route back through the UNCHANGED transfer engine.
     *
     * ONE transaction: re-lock + re-verify `approved`; the COD
     * settlement gate (money-owing orders only); the fiscal-year gate;
     * garments locked ascending + still-sold re-verified (data drift
     * fails the WHOLE return — zero partial); the restore movement per
     * garment (sold → available AT the online branch, reference =
     * return); the defective composition (restore → damage report — the
     * WF-11 → WF-12 junction, two governed movements); the refund debit
     * from the ONLINE-CHANNEL account under the account-row lock (locked
     * LAST); the payment-status exit THROUGH OnlinePaymentService::
     * recordRefund (the map's authority — direct status writes
     * impossible); items → refunded; the order → returned when every
     * item is refunded (decision 13's derivation, written by THIS
     * documented service); the route-back transfer requests THROUGH
     * TransferService::createRequest per item (system-initiated,
     * ADR-006's per-item pattern, the standard engine unchanged); the
     * completion stamps; the audit. Duplicate completion rejected.
     *
     * @param  string  $refundMethod  the refund rail (PaymentMethod name —
     *                                cash/bkash/nagad/bank_transfer/card)
     * @param  string|null  $reference  the rail's reference (REQUIRED
     *                                  when requires_reference)
     *
     * @throws AuthorizationException when $processor lacks the authority
     *                                or is outside the branch (non-admin)
     * @throws ValidationException on every named failure — the return not
     *                             approved / already completed, the COD
     *                             gate, the fiscal year closed, an invalid
     *                             refund method, a missing reference, a
     *                             garment no longer sold, a missing/
     *                             inactive online-channel account
     */
    public function completeOnlineReturnPathA(
        SalesReturn $return,
        User $processor,
        string $refundMethod,
        ?string $reference = null,
    ): SalesReturn {
        $this->assertOnlineCompletionAuthority($return, $processor);

        // ── Refund rail resolution (before the transaction — named) ───────
        $method = $this->resolveRefundRail($refundMethod, $reference);
        $reference = $reference !== null ? trim($reference) : null;

        // ── The one transaction ───────────────────────────────────────────
        [$return, $damageReportsForEvent, $transferRequestsForEvent] = DB::transaction(function () use ($return, $processor, $method, $reference) {
            // 1. Re-lock the RETURN row + re-verify approved (scope-free —
            //    see the approveOnlineReturn note).
            $locked = SalesReturn::withoutBranchScope()->whereKey($return->id)->lockForUpdate()->firstOrFail();

            $this->assertCompletable($locked);

            // 2. THE FISCAL-YEAR GATE (the movement + cash ledgers and the
            //    transfer serials are period-bound).
            $fiscalYear = FiscalYear::active()->first();

            if (! $fiscalYear) {
                throw ValidationException::withMessages([
                    'fiscal_year' => __('No active fiscal year — cannot complete a return (the movement and cash ledgers are period-bound).'),
                ]);
            }

            // 3. THE ORDER ROW (the payment authority + the COD gate) —
            //    locked after the return row, before the garments.
            $order = OnlineOrder::whereKey($locked->original_online_order_id)->lockForUpdate()->firstOrFail();

            $orderItemsById = $order->items()->get()->keyBy('id');

            $totalRefund = (float) $locked->total_refund_amount;

            // 4. THE COD SETTLEMENT GATE (decision 5 / ADR-026): refund
            //    money only after it landed. A zero-refund return moves no
            //    money and needs no gate (the money was never collected).
            if ($totalRefund > 0
                && $order->payment_method === OnlineOrder::PAYMENT_METHOD_COD
                && $order->payment_status !== OnlineOrder::PAYMENT_STATUS_COD_SETTLED) {
                throw ValidationException::withMessages([
                    'cod' => __('The COD money is with the courier until the settlement (WF-16) lands — the refund for return :number is HELD. Complete the courier settlement first, then complete the refund (the return stays approved in the meantime).', [
                        'number' => $locked->return_number,
                    ]),
                ]);
            }

            // 5. Garment rows locked ascending + re-verified still sold —
            //    one not sold → the WHOLE return fails (zero partial).
            $items = $locked->items()->orderBy('garment_id')->get();

            $lockedGarments = Garment::whereIn('id', $items->pluck('garment_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($items as $item) {
                $garment = $lockedGarments->get($item->garment_id);

                if (! $garment) {
                    throw ValidationException::withMessages([
                        'garments' => __('Garment :id no longer exists — return :number cannot be completed.', [
                            'id' => $item->garment_id,
                            'number' => $locked->return_number,
                        ]),
                    ]);
                }

                if ($garment->current_status !== Garment::STATUS_SOLD) {
                    throw ValidationException::withMessages([
                        'garments' => FrozenGarmentRefusal::copy($garment, 'completing an online return')
                            ?? __('Garment :barcode is no longer sold (status :status) — the whole return :number fails; nothing was restored, nothing was refunded.', [
                                'barcode' => $garment->barcode,
                                'status' => $garment->current_status,
                                'number' => $locked->return_number,
                            ]),
                    ]);
                }
            }

            // 6. THE RESTORE — per garment, referenced to the return:
            //    sold → available AT the online branch (the
            //    return_from_customer registration — decision 1).
            $restoredMovements = [];

            foreach ($items as $item) {
                $garment = $lockedGarments->get($item->garment_id);

                $restoredMovements[$item->garment_id] = $this->inventoryMovementService->record($garment, InventoryMovement::TYPE_RETURN_FROM_CUSTOMER, [
                    'reference_type' => 'return',
                    'reference_id' => $locked->id,
                    'performed_by' => $processor->id,
                    'notes' => 'Online return '.$locked->return_number.' (WF-11)',
                ]);
            }

            // 7. THE DEFECTIVE COMPOSITION (decision 2) — the same
            //    sanctioned pieces as 5.4: DMG number → report row AT THE
            //    ONLINE CHANNEL → damage_report movement → audit. TWO
            //    governed movements per defective garment; the damaged
            //    garment then routes to Main Branch through the damage
            //    custody flow (verify → routeToMain → inspection).
            $damageReportIds = [];
            $damageReportsForEvent = [];

            foreach ($items as $item) {
                if ($item->disposition !== ReturnItem::DISPOSITION_DAMAGED) {
                    continue;
                }

                $garment = $lockedGarments->get($item->garment_id);
                $dmgNumber = $this->damageReportNumberService->generateNextDamageReportNumber($fiscalYear);

                $report = DamageReport::create([
                    'report_number' => $dmgNumber,
                    'garment_id' => $garment->id,
                    'branch_id' => $garment->current_branch_id, // the online channel — custody reality under the lock
                    'reported_by' => $processor->id,
                    'reported_at' => now(),
                    'damage_description' => 'Auto-created from online return '.$locked->return_number.': '.$locked->return_reason,
                    'status' => DamageReport::STATUS_PENDING,
                    'disposition' => DamageReport::DISPOSITION_PENDING,
                ]);

                $damageMovement = $this->inventoryMovementService->record($garment->fresh(), InventoryMovement::TYPE_DAMAGE_REPORT, [
                    'reference_type' => 'damage_report',
                    'reference_id' => $report->id,
                    'performed_by' => $processor->id,
                    'notes' => 'Damage report '.$dmgNumber.' (auto-created by online return '.$locked->return_number.')',
                ]);

                event(new AuditableEvent('damage.report', [
                    'category' => 'damaged_stock',
                    'reference_type' => 'damage_report',
                    'reference_id' => $report->id,
                    'previous_values' => [
                        'garment_status' => $damageMovement->from_status,
                        'branch_id' => $damageMovement->from_branch_id,
                    ],
                    'new_values' => [
                        'report_number' => $dmgNumber,
                        'garment_id' => $garment->id,
                        'branch_id' => $report->branch_id,
                        'garment_status' => $damageMovement->to_status,
                        'reported_by' => $processor->id,
                        'auto_created_by_return_id' => $locked->id,
                        'auto_created_by_return_number' => $locked->return_number,
                    ],
                    'reason' => $report->damage_description,
                    'user_id' => $processor->id,
                    'branch_id' => $report->branch_id,
                ]));

                $damageReportIds[] = $report->id;
                $damageReportsForEvent[] = ['report' => $report, 'garment' => $garment];
            }

            // 8. THE ITEMS EXIT — refunded (the item facts the payment
            //    authority derives from — decision 13).
            OnlineOrderItem::whereIn('id', $items->pluck('online_order_item_id'))
                ->update(['status' => OnlineOrderItem::STATUS_REFUNDED]);

            // 9. THE REFUND (decision 3/4) — the online-channel account
            //    debit under the account-row lock (locked AFTER the
            //    document/garment rows), then the payment-status exit
            //    THROUGH the authority. A zero-amount refund writes NO
            //    cash row and NO payment transition (the ledger records
            //    money that MOVED — the amount <> 0 CHECK).
            $cashRow = null;
            $balanceAfter = null;

            if ($totalRefund > 0) {
                $account = CashAccount::where('account_type', CashAccount::TYPE_ONLINE_CHANNEL)
                    ->lockForUpdate()
                    ->first();

                if (! $account || ! $account->is_active) {
                    throw ValidationException::withMessages([
                        'cash_account' => __('The online-channel cash account is missing or inactive — the refund for return :number cannot be recorded.', [
                            'number' => $locked->return_number,
                        ]),
                    ]);
                }

                $balanceAfter = (float) $account->current_balance - $totalRefund;

                $cashRow = CashTransaction::create([
                    'cash_account_id' => $account->id,
                    'transaction_type' => CashTransaction::TYPE_REFUND_DISBURSEMENT,
                    'amount' => -$totalRefund,
                    'balance_after' => $balanceAfter,
                    'reference_type' => CashTransaction::REFERENCE_TYPE_RETURN,
                    'reference_id' => $locked->id,
                    'performed_by' => $processor->id,
                    'performed_at' => now(),
                    'notes' => 'Online refund for return '.$locked->return_number.' (WF-11 Path A)',
                ]);

                $account->update(['current_balance' => $balanceAfter]);

                // THE PAYMENT-STATUS EXIT — through the map's single
                // authority (nested transaction = savepoint; the order row
                // is already locked by this session — a no-op re-read).
                // The target (refunded / partially_refunded) is DERIVED
                // from the item statuses inside the authority.
                $order = $this->onlinePaymentService->recordRefund(
                    $order,
                    $processor,
                    $method->name,
                    $reference,
                    'Return '.$locked->return_number.' — Path A refund',
                );
            }

            // 10. THE ORDER EXIT — derived (decision 13): every item
            //     refunded → returned; a partial return leaves the order
            //     status untouched (delivered / refund_pending — the
            //     goods story is not finished).
            $order = $order->fresh();
            $orderStatuses = $order->items()->pluck('status');
            $allReturnedOrRefunded = $orderStatuses->isNotEmpty() && $orderStatuses->every(
                fn ($status) => in_array($status, [OnlineOrderItem::STATUS_RETURNED, OnlineOrderItem::STATUS_REFUNDED], true)
            );

            if ($allReturnedOrRefunded && $order->status !== OnlineOrder::STATUS_RETURNED) {
                $order->update(['status' => OnlineOrder::STATUS_RETURNED]);
            }

            // 11. THE ROUTE-BACK — per RESTOCK item, THROUGH the standard
            //     transfer engine (decision 1): the garment is `available`
            //     at the online channel, so createRequest works UNCHANGED
            //     (system-initiated — the return flow's authority covers
            //     it; events collected and re-fired after the OUTER
            //     commit — ADR-021). DEFECTIVE items transfer NOTHING —
            //     their garment is `damaged` (the damage report re-blocked
            //     it) and routes to Main Branch through WF-12's custody
            //     flow (verify → routeToMain → inspection), never the
            //     transfer pipeline (decision 8). The approve/dispatch/
            //     receive steps proceed through the existing machinery.
            $transferRequestsForEvent = [];

            foreach ($items->filter(fn ($item) => $item->disposition === ReturnItem::DISPOSITION_RESTOCK) as $item) {
                $garment = $lockedGarments->get($item->garment_id);
                $destinationBranch = Branch::findOrFail($orderItemsById->get($item->online_order_item_id)->source_branch_id);
                $onlineChannelBranch = Branch::findOrFail($garment->current_branch_id);

                $transfer = $this->transferService->createRequest(
                    $processor,
                    $onlineChannelBranch,
                    $destinationBranch,
                    [$garment->id],
                    'Route-back for online return '.$locked->return_number.' (WF-11)',
                    true,  // system-initiated — skip the transfer-create authority
                    false, // the TransferRequested event re-fires after OUR commit
                );

                $transferRequestsForEvent[] = $transfer;
            }

            // 12. THE COMPLETION STAMPS.
            $locked->update([
                'refund_status' => SalesReturn::REFUND_STATUS_COMPLETED,
                'completed_at' => now(),
                'refund_method' => $method->name,
                'refund_reference' => $reference,
            ]);

            // 13. Audit INSIDE the transaction — the full payload.
            event(new AuditableEvent('online_return.complete_path_a', [
                'category' => 'returns',
                'reference_type' => 'return',
                'reference_id' => $locked->id,
                'previous_values' => [
                    'refund_status' => SalesReturn::REFUND_STATUS_APPROVED,
                ],
                'new_values' => [
                    'refund_status' => SalesReturn::REFUND_STATUS_COMPLETED,
                    'completed_at' => $locked->completed_at->toIso8601String(),
                    'refund_method' => $method->name,
                    'refund_reference' => $reference,
                    'total_refund_amount' => $totalRefund,
                    'completed_by' => $processor->id,
                    'order_number' => $order->order_number,
                    'order_status' => $order->fresh()->status,
                    'payment_status' => $order->fresh()->payment_status,
                    'restored_movements' => collect($restoredMovements)->map(fn ($m) => [
                        'garment_id' => $m->garment_id,
                        'from_status' => $m->from_status,
                        'to_status' => $m->to_status,
                    ])->all(),
                    'damage_report_ids' => $damageReportIds,
                    'cash_transaction_id' => $cashRow?->id,
                    'cash_account_id' => $cashRow?->cash_account_id,
                    'balance_after' => $balanceAfter,
                    'route_back_transfer_numbers' => collect($transferRequestsForEvent)->pluck('request_number')->all(),
                ],
                'user_id' => $processor->id,
                'branch_id' => $locked->branch_id,
            ]));

            return [$locked, $damageReportsForEvent, $transferRequestsForEvent];
        });

        // ── ADR-021: domain events fire ONLY after commit ─────────────────
        foreach ($damageReportsForEvent as $pair) {
            event(new DamageReported(
                reportId: $pair['report']->id,
                garmentId: $pair['garment']->id,
                branchId: $pair['report']->branch_id,
            ));
        }

        foreach ($transferRequestsForEvent as $transfer) {
            event(new TransferRequested($transfer));
        }

        event(new ReturnCompleted(
            returnId: $return->id,
            itemCount: $return->items()->count(),
            totalRefundAmount: (float) $return->total_refund_amount,
        ));

        return $return->fresh(['items']);
    }

    /*
    |--------------------------------------------------------------------------
    | WF-11 step 6 — Path B stage 1 (route back WITHOUT refunding)
    |--------------------------------------------------------------------------
    */

    /**
     * Complete an approved online return via PATH B — stage 1 (WF-11 step
     * 6 Path B; decision 1): route the garments back WITHOUT refunding.
     *
     * The return STAYS `refund_status = approved` — the two-phase machine
     * earning its keep: the completion (the refund) is deferred until the
     * original branch processes it (processOriginalBranchRefund). One
     * transaction: re-lock + re-verify `approved` + not-already-routed;
     * the fiscal-year gate; garments locked ascending + still-sold; the
     * restore movements; the defective composition; items → `returned`
     * (NOT refunded — the money story is open); the order → returned when
     * every item is returned/refunded; the route-back transfer requests
     * per item; the audit (`online_return.route_back`). NO cash row, NO
     * payment transition, NO recordRefund — Path B moves garments, not
     * money.
     *
     * @throws AuthorizationException|ValidationException (named surfaces
     *                                                    as for Path A)
     */
    public function completeOnlineReturnPathB(SalesReturn $return, User $processor): SalesReturn
    {
        $this->assertOnlineCompletionAuthority($return, $processor);

        [$return, $damageReportsForEvent, $transferRequestsForEvent] = DB::transaction(function () use ($return, $processor) {
            // 1. Re-lock the RETURN row + re-verify approved (scope-free —
            //    see the approveOnlineReturn note).
            $locked = SalesReturn::withoutBranchScope()->whereKey($return->id)->lockForUpdate()->firstOrFail();

            $this->assertCompletable($locked);

            // 2. THE FISCAL-YEAR GATE (the movement ledger + transfer
            //    serials are period-bound).
            $fiscalYear = FiscalYear::active()->first();

            if (! $fiscalYear) {
                throw ValidationException::withMessages([
                    'fiscal_year' => __('No active fiscal year — cannot route a return (the movement ledger is period-bound).'),
                ]);
            }

            // 3. THE ORDER ROW (the item exits + the derived order status).
            $order = OnlineOrder::whereKey($locked->original_online_order_id)->lockForUpdate()->firstOrFail();

            $orderItemsById = $order->items()->get()->keyBy('id');

            // 4. Garment rows locked ascending + re-verified still sold.
            $items = $locked->items()->orderBy('garment_id')->get();

            $lockedGarments = Garment::whereIn('id', $items->pluck('garment_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($items as $item) {
                $garment = $lockedGarments->get($item->garment_id);

                if (! $garment || $garment->current_status !== Garment::STATUS_SOLD) {
                    throw ValidationException::withMessages([
                        'garments' => FrozenGarmentRefusal::copy($garment, 'routing an online return')
                            ?? __('Garment :barcode is no longer sold (status :status) — the whole routing for return :number fails; nothing was restored, nothing moved.', [
                                'barcode' => $garment?->barcode ?? $item->garment_id,
                                'status' => $garment?->current_status ?? 'missing',
                                'number' => $locked->return_number,
                            ]),
                    ]);
                }
            }

            // 5. THE RESTORE — sold → available AT the online branch.
            $restoredMovements = [];

            foreach ($items as $item) {
                $garment = $lockedGarments->get($item->garment_id);

                $restoredMovements[$item->garment_id] = $this->inventoryMovementService->record($garment, InventoryMovement::TYPE_RETURN_FROM_CUSTOMER, [
                    'reference_type' => 'return',
                    'reference_id' => $locked->id,
                    'performed_by' => $processor->id,
                    'notes' => 'Online return '.$locked->return_number.' routed back (WF-11 Path B)',
                ]);
            }

            // 6. THE DEFECTIVE COMPOSITION — identical pieces to Path A
            //    (at the online channel; Main-Branch custody via the
            //    damage flow).
            $damageReportIds = [];
            $damageReportsForEvent = [];

            foreach ($items as $item) {
                if ($item->disposition !== ReturnItem::DISPOSITION_DAMAGED) {
                    continue;
                }

                $garment = $lockedGarments->get($item->garment_id);
                $dmgNumber = $this->damageReportNumberService->generateNextDamageReportNumber($fiscalYear);

                $report = DamageReport::create([
                    'report_number' => $dmgNumber,
                    'garment_id' => $garment->id,
                    'branch_id' => $garment->current_branch_id,
                    'reported_by' => $processor->id,
                    'reported_at' => now(),
                    'damage_description' => 'Auto-created from online return '.$locked->return_number.': '.$locked->return_reason,
                    'status' => DamageReport::STATUS_PENDING,
                    'disposition' => DamageReport::DISPOSITION_PENDING,
                ]);

                $damageMovement = $this->inventoryMovementService->record($garment->fresh(), InventoryMovement::TYPE_DAMAGE_REPORT, [
                    'reference_type' => 'damage_report',
                    'reference_id' => $report->id,
                    'performed_by' => $processor->id,
                    'notes' => 'Damage report '.$dmgNumber.' (auto-created by online return '.$locked->return_number.')',
                ]);

                event(new AuditableEvent('damage.report', [
                    'category' => 'damaged_stock',
                    'reference_type' => 'damage_report',
                    'reference_id' => $report->id,
                    'previous_values' => [
                        'garment_status' => $damageMovement->from_status,
                        'branch_id' => $damageMovement->from_branch_id,
                    ],
                    'new_values' => [
                        'report_number' => $dmgNumber,
                        'garment_id' => $garment->id,
                        'branch_id' => $report->branch_id,
                        'garment_status' => $damageMovement->to_status,
                        'reported_by' => $processor->id,
                        'auto_created_by_return_id' => $locked->id,
                        'auto_created_by_return_number' => $locked->return_number,
                    ],
                    'reason' => $report->damage_description,
                    'user_id' => $processor->id,
                    'branch_id' => $report->branch_id,
                ]));

                $damageReportIds[] = $report->id;
                $damageReportsForEvent[] = ['report' => $report, 'garment' => $garment];
            }

            // 7. THE ITEMS EXIT — `returned` (the goods are back in
            //    transit home; the money story is still open — `refunded`
            //    lands with the branch refund).
            OnlineOrderItem::whereIn('id', $items->pluck('online_order_item_id'))
                ->update(['status' => OnlineOrderItem::STATUS_RETURNED]);

            // 8. THE ORDER EXIT — derived (decision 13: every item
            //    returned/refunded → returned).
            $orderStatuses = $order->items()->pluck('status');
            $allReturnedOrRefunded = $orderStatuses->isNotEmpty() && $orderStatuses->every(
                fn ($status) => in_array($status, [OnlineOrderItem::STATUS_RETURNED, OnlineOrderItem::STATUS_REFUNDED], true)
            );

            if ($allReturnedOrRefunded && $order->status !== OnlineOrder::STATUS_RETURNED) {
                $order->update(['status' => OnlineOrder::STATUS_RETURNED]);
            }

            // 9. THE ROUTE-BACK — per RESTOCK item, THROUGH the standard
            //     engine. Defective items transfer NOTHING (their garment
            //     is `damaged` and routes via WF-12's custody flow).
            $transferRequestsForEvent = [];

            foreach ($items->filter(fn ($item) => $item->disposition === ReturnItem::DISPOSITION_RESTOCK) as $item) {
                $garment = $lockedGarments->get($item->garment_id);
                $destinationBranch = Branch::findOrFail($orderItemsById->get($item->online_order_item_id)->source_branch_id);
                $onlineChannelBranch = Branch::findOrFail($garment->current_branch_id);

                $transfer = $this->transferService->createRequest(
                    $processor,
                    $onlineChannelBranch,
                    $destinationBranch,
                    [$garment->id],
                    'Route-back for online return '.$locked->return_number.' (WF-11 Path B)',
                    true,
                    false,
                );

                $transferRequestsForEvent[] = $transfer;
            }

            // 10. NO completion stamps — the return STAYS `approved` (the
            //     refund is deferred to the original branch; the two-phase
            //     machine earning its keep).
            event(new AuditableEvent('online_return.route_back', [
                'category' => 'returns',
                'reference_type' => 'return',
                'reference_id' => $locked->id,
                'new_values' => [
                    'routed_by' => $processor->id,
                    'order_number' => $order->order_number,
                    'order_status' => $order->fresh()->status,
                    'refund_status' => $locked->refund_status, // still approved — completion deferred
                    'restored_movements' => collect($restoredMovements)->map(fn ($m) => [
                        'garment_id' => $m->garment_id,
                        'from_status' => $m->from_status,
                        'to_status' => $m->to_status,
                    ])->all(),
                    'damage_report_ids' => $damageReportIds,
                    'route_back_transfer_numbers' => collect($transferRequestsForEvent)->pluck('request_number')->all(),
                ],
                'reason' => 'Path B — garments routed to the original branch; refund deferred',
                'user_id' => $processor->id,
                'branch_id' => $locked->branch_id,
            ]));

            return [$locked, $damageReportsForEvent, $transferRequestsForEvent];
        });

        // ── ADR-021: after commit only. NO ReturnCompleted — the return's
        //    refund lifecycle is still open (it fires with the branch
        //    refund).
        foreach ($damageReportsForEvent as $pair) {
            event(new DamageReported(
                reportId: $pair['report']->id,
                garmentId: $pair['garment']->id,
                branchId: $pair['report']->branch_id,
            ));
        }

        foreach ($transferRequestsForEvent as $transfer) {
            event(new TransferRequested($transfer));
        }

        return $return->fresh(['items']);
    }

    /*
    |--------------------------------------------------------------------------
    | WF-11 step 6 — Path B stage 2 (the original-branch refund)
    |--------------------------------------------------------------------------
    */

    /**
     * Complete a Path B return AT THE ORIGINAL BRANCH (WF-11 step 6 Path
     * B stage 2) — the garment arrived via the standard transfer receive;
     * the branch refunds the customer and the online-channel account is
     * made whole.
     *
     * THE TWO-LEGGED INTER-ACCOUNT ENTRY (decision 4, ADR-026): per
     * source-branch portion, TWO cash rows sharing ONE reference
     * (reference_type = 'return', reference_id = return id) —
     *   1. the branch account: `refund_disbursement` DEBIT (the refund
     *      the customer received at the branch);
     *   2. the online-channel account: `advance_receipt` CREDIT (the
     *      reimbursement the branch sends back — the online channel made
     *      whole).
     * `bank_deposit` is deliberately NOT used — the Phase 6 gate RE-
     * DEFERRED its physical-wire semantics to the Phase 9/10 planning
     * surface with the semantics RECORDED (docs/24 §4.6 crux F: no Phase
     * 6 workflow moves money between branch accounts; the instant
     * electronic settlement IS the wire — ADR-026's two-legged custody
     * entry is complete as-is); the ledger records the CUSTODY facts of
     * the two accounts. All involved account rows are locked TOGETHER in
     * ascending account-id order (decision 4), after the document rows.
     * The hand-off guard test asserts the exact type set (ADR-026).
     *
     * AUTHORITY (the plan's "return.approve.limited/unlimited context"):
     * the completion is limit-aware at the branch — within-limit returns
     * complete under return.approve.limited (the branch supervisor) or
     * unlimited; above-limit returns require return.approve.unlimited
     * (admin) with the NAMED escalation. Branch scope: the single source
     * branch (admin exempt); a return spanning MULTIPLE source branches
     * requires the admin (named rejection for non-admins — the per-
     * portion generalization still applies under the admin's all-branch
     * authority).
     *
     * ARRIVAL GATE: every non-defective item's garment must have ARRIVED
     * (available AT its source branch — the transfer receive landed);
     * defective items' custody is the damage module's story (their
     * arrival is the custody flow's, not a refund precondition). In-transit
     * garments → named rejection (the refund waits for the goods).
     *
     * @throws AuthorizationException|ValidationException (named surfaces)
     */
    public function processOriginalBranchRefund(
        SalesReturn $return,
        User $branchProcessor,
        string $refundMethod,
        ?string $reference = null,
    ): SalesReturn {
        // ── Authority (token — the limit-aware context below) ─────────────
        if (! $branchProcessor->can('return.approve.limited') && ! $branchProcessor->can('return.approve.unlimited')) {
            throw new AuthorizationException(__('You do not have permission to process Path B refunds.'));
        }

        // ── Refund rail resolution (named, zero-side-effect) ──────────────
        $method = $this->resolveRefundRail($refundMethod, $reference);
        $reference = $reference !== null ? trim($reference) : null;

        $return = DB::transaction(function () use ($return, $branchProcessor, $method, $reference) {
            // 1. Re-lock the RETURN row + re-verify approved (scope-free —
            //    see the approveOnlineReturn note; the branch actor is NOT
            //    the processing branch — the HasBranchScope global scope
            //    would make the online return invisible to the very actor
            //    the authority names).
            $locked = SalesReturn::withoutBranchScope()->whereKey($return->id)->lockForUpdate()->firstOrFail();

            $this->assertCompletable($locked);

            $items = $locked->items()->orderBy('garment_id')->get();
            $totalRefund = (float) $locked->total_refund_amount;

            // 2. THE SOURCE BRANCHES (per-item — the route-back
            //    destinations).
            $sourceBranchIds = OnlineOrderItem::whereIn('id', $items->pluck('online_order_item_id'))
                ->pluck('source_branch_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            if ($sourceBranchIds->isEmpty()) {
                throw ValidationException::withMessages([
                    'return' => __('Return :number has no source branches — the Path B refund cannot be routed.', [
                        'number' => $locked->return_number,
                    ]),
                ]);
            }

            // 3. THE AUTHORITY CONTEXT (the plan's limit-aware completion):
            //    the branch scope + the above-limit escalation.
            $isMultiSource = $sourceBranchIds->count() > 1;

            if (! $branchProcessor->hasRole('main_branch_admin')) {
                if ($isMultiSource) {
                    throw new AuthorizationException(__('Return :number spans multiple source branches — a multi-source Path B refund must be processed by Main Branch Admin.', [
                        'number' => $locked->return_number,
                    ]));
                }

                if ((int) $branchProcessor->assigned_branch_id !== $sourceBranchIds->first()) {
                    throw new AuthorizationException(__('You can only process Path B refunds at the garments\' source branch.'));
                }
            }

            $limit = SalesReturn::refundApprovalLimit();

            if ($totalRefund > $limit && ! $branchProcessor->can('return.approve.unlimited')) {
                throw ValidationException::withMessages([
                    'approval' => __('Refund :amount exceeds the supervisor approval limit :limit — this Path B refund requires Main Branch Admin approval.', [
                        'amount' => number_format($totalRefund, 2),
                        'limit' => number_format($limit, 2),
                    ]),
                ]);
            }

            // 4. THE ORDER ROW (the payment authority + the COD gate).
            $order = OnlineOrder::whereKey($locked->original_online_order_id)->lockForUpdate()->firstOrFail();

            if ($totalRefund > 0
                && $order->payment_method === OnlineOrder::PAYMENT_METHOD_COD
                && $order->payment_status !== OnlineOrder::PAYMENT_STATUS_COD_SETTLED) {
                throw ValidationException::withMessages([
                    'cod' => __('The COD money is with the courier until the settlement (WF-16) lands — the refund for return :number is HELD. Complete the courier settlement first, then process the branch refund (the return stays approved in the meantime).', [
                        'number' => $locked->return_number,
                    ]),
                ]);
            }

            // 5. THE ARRIVAL GATE — every non-defective item's garment is
            //    available AT its source branch (the transfer receive
            //    landed). Defective items ride the damage custody flow
            //    (their arrival is the custody story, not a refund
            //    precondition). Locked ascending (the deterministic
            //    order); data drift fails the WHOLE refund.
            $garments = Garment::whereIn('id', $items->pluck('garment_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $orderItemsById = $order->items()->get()->keyBy('id');

            foreach ($items as $item) {
                if ($item->disposition === ReturnItem::DISPOSITION_DAMAGED) {
                    continue;
                }

                $garment = $garments->get($item->garment_id);
                $expectedBranchId = (int) $orderItemsById->get($item->online_order_item_id)->source_branch_id;

                if (! $garment
                    || $garment->current_status !== Garment::STATUS_AVAILABLE
                    || (int) $garment->current_branch_id !== $expectedBranchId) {
                    throw ValidationException::withMessages([
                        'garments' => FrozenGarmentRefusal::copy($garment, 'refunding an online return')
                            ?? __('Garment :barcode has not arrived at its source branch yet (:status at branch :branch) — Path B refunds process AFTER the transfer receive (return :number stays approved).', [
                                'barcode' => $garment?->barcode ?? $item->garment_id,
                                'status' => $garment?->current_status ?? 'missing',
                                'branch' => $expectedBranchId,
                                'number' => $locked->return_number,
                            ]),
                    ]);
                }
            }

            // 6. THE PORTIONS — per source branch (the per-portion
            //    generalization of decision 4's pair; a single-source
            //    return is exactly the documented two rows).
            $portions = [];

            foreach ($items as $item) {
                $branchId = (int) $orderItemsById->get($item->online_order_item_id)->source_branch_id;
                $portions[$branchId] = bcadd((string) ($portions[$branchId] ?? '0'), (string) $item->refund_amount, 2);
            }

            $portions = array_map(fn ($p) => (float) $p, $portions);

            // 7. THE ACCOUNT LOCKS — every involved account (the source-
            //    branch accounts + the online-channel account) TOGETHER,
            //    in ONE locked read ordered ascending by account id
            //    (decision 4), AFTER the document rows.
            $accounts = CashAccount::query()
                ->where(function ($query) use ($sourceBranchIds) {
                    $query->whereIn('branch_id', $sourceBranchIds->all());
                })
                ->orWhere('account_type', CashAccount::TYPE_ONLINE_CHANNEL)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $branchAccounts = [];

            foreach ($sourceBranchIds as $branchId) {
                $account = $accounts->first(fn ($a) => (int) $a->branch_id === $branchId && $a->account_type === CashAccount::TYPE_BRANCH);

                if (! $account || ! $account->is_active) {
                    throw ValidationException::withMessages([
                        'cash_account' => __('The branch cash account is missing or inactive — the Path B refund for return :number cannot be recorded.', [
                            'number' => $locked->return_number,
                        ]),
                    ]);
                }

                $branchAccounts[$branchId] = $account;
            }

            $onlineAccount = $accounts->first(fn ($a) => $a->account_type === CashAccount::TYPE_ONLINE_CHANNEL);

            if (! $onlineAccount || ! $onlineAccount->is_active) {
                throw ValidationException::withMessages([
                    'cash_account' => __('The online-channel cash account is missing or inactive — the Path B reimbursement for return :number cannot be recorded.', [
                        'number' => $locked->return_number,
                    ]),
                ]);
            }

            // 8. THE TWO-LEGGED ENTRY — per portion, under the locked
            //    rows. A zero-amount return (the cancelled-COD routing
            //    case) writes NO rows (the amount <> 0 CHECK records only
            //    money that moved).
            $cashRowIds = [];

            if ($totalRefund > 0) {
                foreach ($portions as $branchId => $portion) {
                    if ($portion <= 0) {
                        continue;
                    }

                    $branchAccount = $branchAccounts[$branchId];

                    // Leg 1 — the branch debits the customer refund.
                    $branchBalanceAfter = (float) $branchAccount->current_balance - $portion;

                    $cashRowIds[] = CashTransaction::create([
                        'cash_account_id' => $branchAccount->id,
                        'transaction_type' => CashTransaction::TYPE_REFUND_DISBURSEMENT,
                        'amount' => -$portion,
                        'balance_after' => $branchBalanceAfter,
                        'reference_type' => CashTransaction::REFERENCE_TYPE_RETURN,
                        'reference_id' => $locked->id,
                        'performed_by' => $branchProcessor->id,
                        'performed_at' => now(),
                        'notes' => 'Path B refund for return '.$locked->return_number.' (WF-11)',
                    ])->id;

                    $branchAccount->update(['current_balance' => $branchBalanceAfter]);

                    // Leg 2 — the online channel is made whole (the
                    // reimbursement credit; ADR-026's advance_receipt
                    // naming decision).
                    $onlineBalanceAfter = (float) $onlineAccount->current_balance + $portion;

                    $cashRowIds[] = CashTransaction::create([
                        'cash_account_id' => $onlineAccount->id,
                        'transaction_type' => CashTransaction::TYPE_ADVANCE_RECEIPT,
                        'amount' => $portion,
                        'balance_after' => $onlineBalanceAfter,
                        'reference_type' => CashTransaction::REFERENCE_TYPE_RETURN,
                        'reference_id' => $locked->id,
                        'performed_by' => $branchProcessor->id,
                        'performed_at' => now(),
                        'notes' => 'Path B reimbursement from the original branch for return '.$locked->return_number.' (WF-11)',
                    ])->id;

                    $onlineAccount->update(['current_balance' => $onlineBalanceAfter]);
                }
            }

            // 9. THE ITEM EXIT — refunded BEFORE the payment transition:
            //    the authority derives its target from the item facts
            //    (decision 13) — the evidence follows the items.
            OnlineOrderItem::whereIn('id', $items->pluck('online_order_item_id'))
                ->update(['status' => OnlineOrderItem::STATUS_REFUNDED]);

            if ($totalRefund > 0) {
                // 10. THE PAYMENT-STATUS EXIT — through the map's authority.
                $order = $this->onlinePaymentService->recordRefund(
                    $order,
                    $branchProcessor,
                    $method->name,
                    $reference,
                    'Return '.$locked->return_number.' — Path B branch refund',
                );
            }

            // 11. THE ORDER EXIT — derived (decision 13).
            $order = $order->fresh();
            $orderStatuses = $order->items()->pluck('status');
            $allReturnedOrRefunded = $orderStatuses->isNotEmpty() && $orderStatuses->every(
                fn ($status) => in_array($status, [OnlineOrderItem::STATUS_RETURNED, OnlineOrderItem::STATUS_REFUNDED], true)
            );

            if ($allReturnedOrRefunded && $order->status !== OnlineOrder::STATUS_RETURNED) {
                $order->update(['status' => OnlineOrder::STATUS_RETURNED]);
            }

            // 12. THE COMPLETION STAMPS — the return's two-phase machine
            //     closes here (approved → completed AT the branch).
            $locked->update([
                'refund_status' => SalesReturn::REFUND_STATUS_COMPLETED,
                'completed_at' => now(),
                'refund_method' => $method->name,
                'refund_reference' => $reference,
            ]);

            // 13. Audit INSIDE the transaction — the full payload with the
            //     exact ledger rows (the two-legged entry, row-by-row).
            event(new AuditableEvent('online_return.complete_path_b', [
                'category' => 'returns',
                'reference_type' => 'return',
                'reference_id' => $locked->id,
                'previous_values' => [
                    'refund_status' => SalesReturn::REFUND_STATUS_APPROVED,
                ],
                'new_values' => [
                    'refund_status' => SalesReturn::REFUND_STATUS_COMPLETED,
                    'completed_at' => $locked->completed_at->toIso8601String(),
                    'refund_method' => $method->name,
                    'refund_reference' => $reference,
                    'total_refund_amount' => $totalRefund,
                    'completed_by' => $branchProcessor->id,
                    'order_number' => $order->order_number,
                    'order_status' => $order->fresh()->status,
                    'payment_status' => $order->fresh()->payment_status,
                    'source_branch_portions' => $portions,
                    'cash_transaction_ids' => $cashRowIds,
                    'branch_account_id' => $branchAccounts[$sourceBranchIds->first()]->id ?? null,
                    'online_account_id' => $onlineAccount->id,
                ],
                'user_id' => $branchProcessor->id,
                'branch_id' => $locked->branch_id,
            ]));

            return $locked;
        });

        // ── ADR-021: after commit only ────────────────────────────────────
        event(new ReturnCompleted(
            returnId: $return->id,
            itemCount: $return->items()->count(),
            totalRefundAmount: (float) $return->total_refund_amount,
        ));

        return $return->fresh(['items']);
    }

    /*
    |--------------------------------------------------------------------------
    | Internal — shared authority helpers
    |--------------------------------------------------------------------------
    */

    /**
     * The online completion authority (Path A completion + Path B
     * routing): the SAME initiate token, online-channel scope (the mirror
     * of initiateOnline — docs/19 §3.7 decision 12's channel-scoped
     * surface); branch scope enforced (admin exempt).
     */
    protected function assertOnlineCompletionAuthority(SalesReturn $return, User $processor): void
    {
        if (! $processor->can('completeOnline', $return)) {
            throw new AuthorizationException(__('You do not have permission to process online returns.'));
        }

        if (! $processor->hasRole('main_branch_admin')
            && (int) $processor->assigned_branch_id !== (int) $return->branch_id) {
            throw new AuthorizationException(__('You can only process online returns at the online-channel branch.'));
        }
    }

    /**
     * The completable state guard (shared by both paths): the return must
     * be `approved` — a pending return was never approved; a completed
     * return cannot complete twice; a rejected return is a dead side exit.
     */
    protected function assertCompletable(SalesReturn $locked): void
    {
        if ($locked->refund_status === SalesReturn::REFUND_STATUS_COMPLETED) {
            throw ValidationException::withMessages([
                'status' => __('Return :number is already completed — a return cannot be completed twice.', [
                    'number' => $locked->return_number,
                ]),
            ]);
        }

        if ($locked->refund_status !== SalesReturn::REFUND_STATUS_APPROVED) {
            throw ValidationException::withMessages([
                'status' => __('Only an approved return can be completed (return :number is :status).', [
                    'number' => $locked->return_number,
                    'status' => $locked->refund_status,
                ]),
            ]);
        }
    }

    /**
     * The refund-rail resolution (the WF-10 step 5c rule, same rails):
     * the method must be an active payment_methods row; digital rails
     * require the reference. Named rejections, zero side effects.
     */
    protected function resolveRefundRail(string $refundMethod, ?string $reference): PaymentMethod
    {
        $method = PaymentMethod::where('name', mb_strtolower(trim($refundMethod)))->first();

        if (! $method || ! $method->is_active) {
            throw ValidationException::withMessages([
                'refund_method' => __('Invalid refund method ":method".', ['method' => $refundMethod]),
            ]);
        }

        $reference = $reference !== null ? trim($reference) : null;

        if ($method->requiresReference() && ($reference === null || $reference === '')) {
            throw ValidationException::withMessages([
                'refund_reference' => __('Refund method :method requires a reference number (WF-10 step 5c).', [
                    'method' => $method->display_name,
                ]),
            ]);
        }

        return $method;
    }
}
