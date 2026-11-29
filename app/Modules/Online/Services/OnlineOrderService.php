<?php

namespace App\Modules\Online\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Inventory\Services\StockQueryService;
use App\Modules\Online\Events\OnlineOrderCancelled;
use App\Modules\Online\Events\OnlineOrderConfirmed;
use App\Modules\Online\Events\OnlineOrderCreated;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Transfers\Events\TransferRequested;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * OnlineOrderService — the WF-8 order lifecycle (Sessions 4.1 – 4.3).
 *
 * CREATION (Session 4.1): createOrder() is a PURE DOCUMENT WRITE (docs/17
 * §4.1): it creates the online_orders row (status pending_confirmation)
 * and its pending items in ONE transaction, and nothing else — no
 * reservation, no inventory movement, no transfer request, no projection
 * change. Availability is re-checked at CONFIRMATION (below) against live
 * stock, which is what makes the between-create-and-confirm race safe: an
 * order placed against stock that a POS sale consumes a minute later is
 * still a valid document; only its confirmation will fail, with a business
 * error naming the item.
 *
 * The system-recommended source branch per item (docs/17 §3.6 decision 7)
 * is stored at creation as a UI aid — first branch with available stock in
 * deterministic ascending branch-id order. It is NEVER trusted at write
 * time: confirmation re-validates availability regardless of the stored
 * recommendation. An item available nowhere is still recorded (lowest
 * branch id as the deterministic placeholder) — orders may be created
 * before stock arrives; confirmation enforces reality.
 *
 * CONFIRMATION (Session 4.2, ADR-021): confirmOrder() is the risk-critical
 * transaction of Phase 4 (docs/17 §4.2). For an N-item order it creates up
 * to N transfer requests and reserves up to N garments across up to N
 * source branches — all inside ONE atomic transaction, through the Phase 3
 * reservation engine (ADR-006: reservations are always transfer_request-
 * referenced; this service never writes garment state directly):
 *
 *  1. Preconditions outside the transaction: policy confirm
 *     (online.order.confirm), order still pending_confirmation, an active
 *     fiscal year, live garment selection per item (committed reads).
 *  2. ONE outer DB::transaction: the order row is locked (SELECT … FOR
 *     UPDATE) and its status re-verified INSIDE the lock — two concurrent
 *     confirmations of the same order serialize here (the loser fails
 *     cleanly; duplicate transfer requests are impossible). The documented
 *     transient state `confirmed` is written under the lock; the final
 *     `transfers_pending` write happens only after ALL items succeeded.
 *  3. Per item, in ASCENDING garment-id order (the ADR-020 global lock
 *     discipline — mirrors SaleService/TransferService so concurrent POS
 *     sales, physical transfers and confirmations can never deadlock):
 *     the garment row is locked, availability and branch are RE-VALIDATED
 *     under the lock, and the reservation is created THROUGH
 *     TransferService::createRequest(..., systemInitiated: true,
 *     fireDomainEvent: false). That call's own transaction is a savepoint
 *     here — any failure rolls back the WHOLE confirmation: no partial
 *     transfer requests, no orphan reservations, no audit rows (audit is
 *     written inside the transaction and rolls back with it).
 *  4. Authorization delegation: online staff hold NO transfer.* permissions
 *     (docs/17 §3.5 — they create transfers only via confirmation), so the
 *     per-item call skips TransferService's policy check. The composite
 *     action is authorized HERE, at the online-order level. Validation and
 *     locking inside the engine are never skipped.
 *  5. Event orchestration: the per-item TransferRequested events are
 *     suppressed inside the transaction (firing them in a savepoint would
 *     dispatch listeners against uncommitted state) and re-fired — one per
 *     created request — after the outer commit, followed by
 *     OnlineOrderConfirmed (docs/14 §3.12.6 event discipline).
 *
 * Garment selection (docs/17 §4.2): items may or may not carry a specific
 * garment_id. Auto-selection picks the highest-id available garment of the
 * product/size at the lowest branch id that has stock (deterministic,
 * lock-friendly); the online-channel branch itself is never a source. A
 * caller may pin a garment per item via $garmentOverrides[itemId] — pinned
 * garments must belong to the item's product/size and must not be claimed
 * twice. Availability is NEVER trusted from the pre-selection read: the
 * authoritative verdict happens under the row lock, so a garment a POS
 * sale claimed mid-transaction aborts the confirmation with a message
 * naming that garment.
 *
 * Full advance only (docs/01 rule 22): payment_method 'advance' requires
 * advance_amount == total_amount (no partial advances); 'cod' records zero
 * advance. The payment itself is RECORDED in Session 4.7 — creation only
 * stores the order-level fields (payment_status stays 'unpaid').
 *
 * Audit + event discipline (Phase 3 convention): the AuditableEvent
 * (online_order.create / .confirm, category 'online') is written inside
 * the respective transaction by the model's Auditable trait — atomic with
 * the business write; domain events fire ONLY after commit.
 *
 * -----------------------------------------------------------------------
 * CANCELLATION (Session 4.3, docs/17 §4.3): cancelOrder() is the release
 * half of the reservation story. ONE transaction per cancellation, order
 * row locked + state re-verified INSIDE the lock (a concurrent confirm or
 * cancel serializes here — the loser fails cleanly). The per-state matrix:
 *
 *   - pending_confirmation → cancelled; items keep status `pending`
 *     (history preserved — docs/03's item enum has no cancelled value and
 *     mutating it would require an ADR); ZERO stock side effects (no
 *     reservation ever existed).
 *   - confirmed / transfers_pending → cancelled; every item's transfer
 *     request is cancelled THROUGH TransferService::cancel(systemInitiated:
 *     true) — the 3.12.1 ownership-checked release engine: per-garment
 *     `reservation_reference_*` verification, ascending-id locks,
 *     `reservation_release` movements. Items keep status
 *     `transfer_requested` under the cancelled order (transfer rows keep
 *     history — documented decision). Transfers processed in ASCENDING
 *     garment-id order (ADR-020 global lock discipline).
 *   - transfers_dispatched / transfers_received / courier_dispatched /
 *     delivered / returned / refund_pending → BLOCKED, each with its own
 *     named rule message (in-transit garments wait for receipt and 4.6;
 *     delivered orders are the Phase 5 returns workflow; decisions 6 + the
 *     §4.3 matrix). A mixed transfers_pending order containing an already-
 *     dispatched transfer is rejected with the BLOCKING ITEMS NAMED and
 *     zero side effects — no half-dispatched limbo, no partial release.
 *   - cancelled → rejected (idempotent-safe state guard).
 *
 * Authorization: policy `cancel` owns the permission token and the
 * online_team own-order scope; the SERVICE owns every state rule —
 * including the online_team pre-confirmation scope, enforced under the
 * order row lock (a stale in-memory instance must never decide a state
 * rule). The per-transfer actor bypass (TransferService::cancel with
 * systemInitiated) is safe because the ownership linkage
 * transfer.online_order_id === order.id is VERIFIED before each call —
 * cancelling another operation's transfer through this path is
 * structurally impossible (negative-tested).
 *
 * MANUAL RESERVATION RELEASE (Session 4.3, ADR-008): releaseReservation()
 * is the ONLY non-transfer-lifecycle release path in the system — manual,
 * permissioned (`online.reservation.release`: online_supervisor + admin
 * ONLY — online_team is forbidden by policy), reason-required, audited
 * with explicit actor attribution (the 3.12.5 pattern). It releases ONE
 * item's garment reservation WITHOUT mutating the transfer request row
 * (the transfer keeps its lifecycle status; dispatching it later fails
 * safely on the per-garment reservation re-verify). The ownership chain is
 * enforced at three levels: item → order (the item belongs to THIS order),
 * item → transfer (transfer.online_order_id === order.id — tampered
 * linkage rejected), garment → transfer (the projection's
 * reservation_reference_* must point at THIS item's transfer — the 3.12.1
 * pattern — re-verified under the garment row lock). The item is flagged
 * (reservation_released_at/_by/_reason — Session 4.3 migration); the order
 * keeps its status (a fully-released order is deliberately stuck until the
 * supervisor cancels it or creates a replacement transfer — documented
 * workflow, no silent auto-cancellation). The released state is visible on
 * the ReservationBoard (garment no longer reserved) and the 4.4 order view
 * (flag columns).
 */
class OnlineOrderService
{
    /*
     * The pre-dispatch states a cancellation may legally start from
     * (docs/17 §4.3 matrix). `confirmed` is the documented in-transaction
     * transient of the confirm flow (never committed); it is included for
     * matrix completeness and defensive symmetry.
     */
    protected const CANCELLABLE_STATUSES = [
        OnlineOrder::STATUS_PENDING_CONFIRMATION,
        OnlineOrder::STATUS_CONFIRMED,
        OnlineOrder::STATUS_TRANSFERS_PENDING,
    ];

    public function __construct(
        protected CustomerService $customerService,
        protected StockQueryService $stockQueryService,
        protected OnlineOrderNumberService $orderNumberService,
        protected TransferService $transferService,
        protected InventoryMovementService $inventoryMovementService,
    ) {}

    /**
     * Create an online order (WF-8 step 1) — a pure document write.
     *
     * @param  array  $data  {
     *                       - phone: string (required — customer resolution)
     *                       - customer_name: string|null (recorded on the customer)
     *                       - customer_address: string|null (fills an empty address)
     *                       - payment_method: 'advance'|'cod' (required)
     *                       - advance_amount: float|null (advance: must equal the total)
     *                       - items: array<int, array{product_id: int, product_size_id?: int|null, final_price: float, source_branch_id?: int}> (min 1)
     *                       }
     *
     * SOURCE-BRANCH OVERRIDE (Session 4.4, docs/17 §3.6 decision 7 — "staff
     * may override pre-confirmation"): each item MAY carry an explicit
     * source_branch_id chosen in the creation form's stock-aware picker.
     * The override is VALIDATED HERE (service layer, never the UI): the
     * branch must exist, must not be the online-channel branch, and must
     * hold live available stock of the product/size right now. A validated
     * override is stored as the item's recommendation INSTEAD of the
     * computed one — it remains a UI aid, never trusted at write time
     * (confirmation re-validates availability per item regardless).
     * When no override is supplied the deterministic system rule applies
     * (unchanged 4.1 behavior); when the item is available NOWHERE the
     * caller omits the branch and the placeholder rule applies (creation
     * does not hard-fail on zero availability).
     *
     * @throws ValidationException on any business validation failure
     */
    public function createOrder(array $data, User $staff): OnlineOrder
    {
        $phone = trim((string) ($data['phone'] ?? ''));
        if ($phone === '') {
            throw ValidationException::withMessages([
                'phone' => __('Customer phone is mandatory for an online order (WF-8 1d).'),
            ]);
        }

        $paymentMethod = $data['payment_method'] ?? null;
        if (! in_array($paymentMethod, OnlineOrder::PAYMENT_METHODS, true)) {
            throw ValidationException::withMessages([
                'payment_method' => __('Payment method must be advance or cod.'),
            ]);
        }

        $items = $this->validateItems($data['items'] ?? []);
        $totalAmount = array_sum(array_map(fn (array $item) => (float) $item['final_price'], $items));

        $advanceAmount = 0.0;
        if ($paymentMethod === OnlineOrder::PAYMENT_METHOD_ADVANCE) {
            $requestedAdvance = (float) ($data['advance_amount'] ?? $totalAmount);

            if (bccomp((string) $requestedAdvance, (string) $totalAmount, 2) !== 0) {
                throw ValidationException::withMessages([
                    'advance_amount' => __('Online orders accept full advance only: advance_amount must equal the order total (no partial advances).'),
                ]);
            }

            $advanceAmount = $totalAmount;
        }

        $customerName = isset($data['customer_name']) ? trim((string) $data['customer_name']) : null;
        $customerAddress = isset($data['customer_address']) ? trim((string) $data['customer_address']) : null;

        $fiscalYear = FiscalYear::active()->first();
        if (! $fiscalYear) {
            throw ValidationException::withMessages([
                'fiscal_year' => __('No active fiscal year. Cannot create an online order.'),
            ]);
        }

        // System recommendations are computed BEFORE the transaction (pure
        // reads) and stored as a UI aid — never trusted at write time. A
        // staff override (source_branch_id, validated in validateItems
        // against live availability) replaces the computed recommendation
        // for that item (docs/17 §3.6 decision 7 — staff may override
        // pre-confirmation); no override keeps the deterministic rule.
        $recommendations = [];
        foreach ($items as $index => $item) {
            $recommendations[$index] = $item['source_branch_id']
                ?? $this->recommendSourceBranch(
                    (int) $item['product_id'],
                    isset($item['product_size_id']) ? (int) $item['product_size_id'] : null,
                );
        }

        $order = DB::transaction(function () use ($phone, $customerName, $customerAddress, $staff, $fiscalYear, $items, $recommendations, $paymentMethod, $advanceAmount, $totalAmount) {
            // Customer resolution inside the transaction: a rolled-back
            // creation cannot orphan a new customer row.
            $customer = $this->customerService->findOrCreateByPhone($phone, $staff, $customerName);

            if ($customerAddress !== null && $customerAddress !== '' && blank($customer->address)) {
                $customer->update(['address' => $customerAddress]);
            }

            $orderNumber = $this->orderNumberService->generateNextOrderNumber($fiscalYear);

            $order = OnlineOrder::create([
                'order_number' => $orderNumber,
                'customer_id' => $customer->id,
                'online_staff_id' => $staff->id,
                'status' => OnlineOrder::STATUS_PENDING_CONFIRMATION,
                'payment_status' => OnlineOrder::PAYMENT_STATUS_UNPAID,
                'payment_method' => $paymentMethod,
                'advance_amount' => $advanceAmount,
                'total_amount' => $totalAmount,
            ]);

            foreach ($items as $index => $item) {
                $order->items()->create([
                    'product_id' => (int) $item['product_id'],
                    'product_size_id' => isset($item['product_size_id']) ? (int) $item['product_size_id'] : null,
                    'source_branch_id' => $recommendations[$index],
                    'final_price' => (float) $item['final_price'],
                    'status' => OnlineOrderItem::STATUS_PENDING,
                ]);
            }

            // The online_order.create audit is fired by the model's Auditable
            // trait inside this transaction (atomic with the business write).

            return $order;
        });

        // Domain event fires only after a successful commit (Phase 3
        // discipline): listeners must never observe uncommitted state.
        event(new OnlineOrderCreated($order->id, $order->items()->count()));

        return $order;
    }

    /**
     * Confirm an online order (WF-8 steps 2-3, Session 4.2 / ADR-021).
     *
     * ONE atomic transaction: for every item the live garment is
     * re-validated under its row lock and the reservation is created
     * THROUGH TransferService::createRequest() (ADR-006 — transfer-backed;
     * ADR-020 — ascending-id locking, post-lock re-validation). Any failure
     * rolls back the WHOLE confirmation: no partial transfer requests, no
     * orphan reservations, no audit rows. See the class docblock for the
     * full design (selection strategy, authorization delegation, savepoint
     * semantics, event orchestration).
     *
     * @param  array<int, int>  $garmentOverrides  per-item garment pin
     *                                             [item_id => garment_id];
     *                                             unpinned items auto-select
     *                                             the highest-id available
     *                                             garment at the lowest branch
     *                                             id with stock
     *
     * @throws AuthorizationException when the staff member lacks
     *                                online.order.confirm (policy confirm)
     * @throws ValidationException on any state/validation failure — always
     *                             with zero side effects
     */
    public function confirmOrder(OnlineOrder $order, User $staff, array $garmentOverrides = []): OnlineOrder
    {
        // Authorization: the composite business action is authorized HERE
        // (docs/17 §3.5). The per-item transfer creation runs with
        // systemInitiated — online roles hold no transfer.* permission by
        // design; they create transfers only through confirmation.
        if (! $staff->can('confirm', $order)) {
            throw new AuthorizationException(__('You do not have permission to confirm online orders.'));
        }

        // Fast preconditions before any lock — clear errors, zero side
        // effects (the authoritative state re-check runs under the lock).
        if (! $order->isPendingConfirmation()) {
            throw ValidationException::withMessages([
                'status' => __('Only pending_confirmation orders can be confirmed.'),
            ]);
        }

        if (! FiscalYear::active()->exists()) {
            throw ValidationException::withMessages([
                'fiscal_year' => __('No active fiscal year. Cannot confirm an online order.'),
            ]);
        }

        $onlineBranch = Branch::where('is_online_channel', true)->first();

        if (! $onlineBranch) {
            throw ValidationException::withMessages([
                'branches' => __('The online channel branch is missing — cannot confirm an online order.'),
            ]);
        }

        $order->loadMissing('items');

        /*
         * Pre-selection on committed data (no locks yet): resolve garment
         * + source branch per item, accumulating per-item failure messages
         * (WF-8 stock-verification failures name product/size). This is a
         * fast-fail pass — the AUTHORITATIVE availability verdict happens
         * under the row locks inside the transaction.
         */
        $claims = [];
        $failures = [];
        $claimedGarmentIds = [];

        foreach ($order->items->sortBy('id')->values() as $index => $item) {
            $label = $this->itemProductLabel($item);

            $resolved = $this->resolveGarmentForItem(
                $item,
                $index + 1,
                $label,
                $onlineBranch,
                $garmentOverrides,
                $claimedGarmentIds,
            );

            if (is_string($resolved)) {
                $failures[] = $resolved;

                continue;
            }

            $claims[] = $resolved;
            $claimedGarmentIds[] = $resolved['garmentId'];
        }

        if ($failures !== []) {
            throw ValidationException::withMessages(['items' => $failures]);
        }

        // ADR-020 global lock discipline: the confirmation touches its
        // garments strictly in ASCENDING id order — regardless of the item
        // order — so concurrent confirmations, POS sales (SaleService) and
        // physical transfers (TransferService) can never deadlock.
        usort($claims, fn (array $a, array $b) => $a['garmentId'] <=> $b['garmentId']);

        $branches = Branch::whereIn('id', collect($claims)->pluck('branchId')->unique()->values())
            ->get()
            ->keyBy('id');

        $createdTransfers = [];

        $order = DB::transaction(function () use ($order, $staff, $claims, $branches, $onlineBranch, &$createdTransfers) {
            // Lock the ORDER row and re-verify the state INSIDE the lock —
            // a concurrent confirmation/cancellation is serialized here;
            // duplicate transfer requests are impossible (the re-confirm
            // guard is race-safe, not just read-then-write).
            $order = OnlineOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if (! $order->isPendingConfirmation()) {
                throw ValidationException::withMessages([
                    'status' => __('Only pending_confirmation orders can be confirmed.'),
                ]);
            }

            // Documented transient state (model lifecycle): the order
            // leaves pending_confirmation under the lock and settles at
            // transfers_pending only after ALL items succeeded — or the
            // whole transaction rolls back.
            $order->update(['status' => OnlineOrder::STATUS_CONFIRMED]);

            foreach ($claims as $claim) {
                // Lock THE garment row (the ascending-id sequence spans the
                // whole order) and re-validate under the lock: a POS sale
                // or a physical transfer that claimed the garment after the
                // pre-selection read is detected HERE — never overwritten.
                $garment = Garment::whereKey($claim['garmentId'])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();

                if (! $garment || ! $garment->isAvailable()) {
                    throw ValidationException::withMessages([
                        'items' => [__('Item :index (:product): garment :barcode is no longer available (current status: :status) — confirmation aborted, nothing was reserved.', [
                            'index' => $claim['index'],
                            'product' => $claim['label'],
                            'barcode' => $garment?->barcode ?? ('#'.$claim['garmentId']),
                            'status' => $garment?->current_status ?? 'unknown',
                        ])],
                    ]);
                }

                if ((int) $garment->current_branch_id !== (int) $claim['branchId']) {
                    throw ValidationException::withMessages([
                        'items' => [__('Item :index (:product): garment :barcode moved away from the selected source branch (stale availability) — confirmation aborted, nothing was reserved.', [
                            'index' => $claim['index'],
                            'product' => $claim['label'],
                            'barcode' => $garment->barcode,
                        ])],
                    ]);
                }

                $sourceBranch = $branches->get($claim['branchId']);

                // Reserve THROUGH the Phase 3 engine (ADR-006/ADR-020).
                // Its own DB::transaction is a SAVEPOINT here — any failure
                // discards the whole confirmation. systemInitiated: the
                // composite action was authorized at the online-order level
                // (see TransferService::createRequest docblock).
                // fireDomainEvent: suppressed inside the savepoint —
                // re-fired after the outer commit below.
                $transfer = $this->transferService->createRequest(
                    $staff,
                    $sourceBranch,
                    $onlineBranch,
                    [$garment->id],
                    __('Online order :number', ['number' => $order->order_number]),
                    systemInitiated: true,
                    fireDomainEvent: false,
                );

                // Reverse order↔transfer link (the Session 4.5 sync
                // listeners look up the order FROM the transfer); the item
                // stores the forward link and the LIVE source branch — the
                // creation-time recommendation is overwritten with reality
                // (docs/17 §3.6 decision 7).
                $transfer->update(['online_order_id' => $order->id]);

                $claim['item']->update([
                    'garment_id' => $garment->id,
                    'transfer_request_id' => $transfer->id,
                    'source_branch_id' => $sourceBranch->id,
                    'status' => OnlineOrderItem::STATUS_TRANSFER_REQUESTED,
                ]);

                $createdTransfers[] = $transfer;
            }

            // ALL items succeeded — the order settles at its post-confirm
            // state. (Observers only ever see this value; the `confirmed`
            // write above is the documented in-transaction transient.)
            $order->update(['status' => OnlineOrder::STATUS_TRANSFERS_PENDING]);

            // Explicit action audit INSIDE the transaction — atomic with
            // the business write (a rolled-back confirmation leaves no
            // audit row; Phase 3 convention).
            $order->auditCustomAction(
                'confirm',
                previousValues: ['status' => OnlineOrder::STATUS_PENDING_CONFIRMATION],
                newValues: [
                    'status' => OnlineOrder::STATUS_TRANSFERS_PENDING,
                    'item_count' => count($claims),
                    'transfer_request_ids' => array_map(fn (TransferRequest $transfer) => $transfer->id, $createdTransfers),
                ],
            );

            return $order;
        });

        /*
         * Domain events — AFTER the commit only (docs/14 §3.12.6). The
         * per-item TransferRequested events were suppressed inside the
         * savepoints (firing them there would dispatch listeners against
         * uncommitted state and leak events for transfers an outer rollback
         * discards — ADR-021); fire them here, then the order-level event.
         */
        foreach ($createdTransfers as $transfer) {
            event(new TransferRequested($transfer));
        }

        event(new OnlineOrderConfirmed($order->id, $order->items()->count()));

        return $order;
    }

    /**
     * Cancel an online order BEFORE courier dispatch (WF-8 cancel path,
     * Session 4.3) — the per-state matrix is documented on the class.
     *
     * ONE transaction: the order row is locked and its status re-verified
     * INSIDE the lock (concurrent confirmations/cancellations serialize on
     * this row — the loser fails cleanly with zero side effects). For
     * confirmed/transfers_pending orders every item's transfer request is
     * cancelled THROUGH TransferService::cancel(systemInitiated: true) —
     * the ownership-checked Phase 3 release engine (per-garment
     * reservation_reference_* verification, ascending-id locks,
     * reservation_release movements, transfer.cancel audit). Any failure
     * rolls back the WHOLE cancellation: no partial releases, no
     * half-cancelled transfers, no audit rows.
     *
     * @throws AuthorizationException when the actor lacks the policy cancel
     *                                grant (online_team: own orders,
     *                                pending_confirmation only)
     * @throws ValidationException on any state/validation failure — always
     *                             with zero side effects (blocked states
     *                             name their rule; a blocking dispatched
     *                             item is named exactly)
     */
    public function cancelOrder(OnlineOrder $order, User $actor, string $reason): OnlineOrder
    {
        // Authorization at the composite level (docs/17 §3.5): the policy
        // owns the token + the online_team ownership scope; the service owns
        // the state matrix below.
        if (! $actor->can('cancel', $order)) {
            throw new AuthorizationException(__('You do not have permission to cancel this online order.'));
        }

        // Reason is MANDATORY for both cancel and release (docs/17 §4.3).
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => __('A cancellation reason is mandatory.'),
            ]);
        }

        // Fast state guard before any lock — clear errors, zero side
        // effects. The authoritative re-check runs under the order row lock.
        $this->assertCancellationAllowed($order);

        // Mixed-state pre-check: a transfers_pending/confirmed order whose
        // transfers include one ALREADY DISPATCHED (or beyond) cannot be
        // cancelled — reject with the blocking items NAMED before any write
        // (docs/17 §4.3: no half-dispatched limbo, no partial release).
        $order->loadMissing('items.transferRequest');

        $blocking = $this->blockingItemsForCancellation($order);

        if ($blocking !== []) {
            throw ValidationException::withMessages(['items' => $blocking]);
        }

        /*
         * Items whose transfers will be cancelled, in ASCENDING garment-id
         * order (ADR-020 global lock discipline — the same ordering a
         * concurrent POS sale, confirmation or transfer applies, so the
         * cancellation can never deadlock against them). Items without a
         * transfer (pending on an unconfirmed order) release nothing.
         */
        $cancellable = $order->items
            ->filter(fn (OnlineOrderItem $item) => $item->transfer_request_id !== null && $item->garment_id !== null)
            ->sortBy(fn (OnlineOrderItem $item) => (int) $item->garment_id)
            ->values();

        $cancelledTransfers = [];

        $order = DB::transaction(function () use ($order, $actor, $reason, $cancellable, &$cancelledTransfers) {
            // Lock the ORDER row and re-verify the state INSIDE the lock —
            // a concurrent confirmation/cancellation is serialized here.
            $order = OnlineOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            $this->assertCancellationAllowed($order);

            // Re-run the blocking check under the lock (race-safe vs a
            // concurrent dispatch that slipped past the fast pre-check).
            $order->loadMissing('items.transferRequest');

            $blocking = $this->blockingItemsForCancellation($order);

            if ($blocking !== []) {
                throw ValidationException::withMessages(['items' => $blocking]);
            }

            $previousStatus = $order->status;

            // The online_team PRE-CONFIRMATION scope, enforced HERE under
            // the lock — the authoritative, race-free point (the policy
            // owns the token + ownership only; a stale in-memory instance
            // must never decide a state rule — docs/17 §4.3). Team members
            // may cancel their own orders ONLY while pending_confirmation;
            // confirmed orders need a supervisor/admin.
            if ($actor->hasRole('online_team') && $order->status !== OnlineOrder::STATUS_PENDING_CONFIRMATION) {
                throw ValidationException::withMessages([
                    'status' => __('Online team members can only cancel orders that are still pending confirmation — confirmed orders need a supervisor.'),
                ]);
            }

            foreach ($cancellable as $item) {
                $transfer = $item->transferRequest;

                // Ownership verification (the 3.12.1 pattern at the order
                // level): this item's transfer MUST belong to THIS order.
                // A tampered linkage is rejected structurally — cancelling
                // another operation's transfer through this path is
                // impossible (negative-tested in Session 4.3).
                if ((int) $transfer->online_order_id !== (int) $order->id) {
                    throw ValidationException::withMessages([
                        'items' => [__('Item :index (:product): its transfer request :number does not belong to order :order — cancellation aborted.', [
                            'index' => $item->id,
                            'product' => $this->itemProductLabel($item),
                            'number' => $transfer->request_number,
                            'order' => $order->order_number,
                        ])],
                    ]);
                }

                // The Phase 3 release engine, orchestrated: systemInitiated
                // skips ONLY the requester-or-admin actor check (this
                // composite action was authorized at the online-order
                // level); state guards (pending/approved only), locking and
                // the per-garment reservation_reference_* re-verification
                // NEVER apply. Any failure rolls back the whole
                // cancellation (savepoint semantics, proven in 4.2).
                $this->transferService->cancel($transfer, $actor, $reason, systemInitiated: true);

                $cancelledTransfers[] = (int) $transfer->id;
            }

            // Items are deliberately NOT re-statused (documented decision):
            // pending items stay `pending`, transfer-linked items stay
            // `transfer_requested` under the cancelled order — the transfer
            // rows keep the history.
            $order->update([
                'status' => OnlineOrder::STATUS_CANCELLED,
                'cancellation_reason' => $reason,
            ]);

            // Explicit action audit INSIDE the transaction — atomic with
            // the business write (a rolled-back cancellation leaves no
            // audit row; Phase 3 convention). Actor attribution is
            // EXPLICIT (the 3.12.5 pattern) — the cancellation stays
            // attributable even when run from a non-authenticated context,
            // mirroring the manual-release audit below.
            event(new AuditableEvent('online_order.cancel', [
                'category' => 'online',
                'reference_type' => 'online_order',
                'reference_id' => $order->id,
                'previous_values' => ['status' => $previousStatus],
                'new_values' => [
                    'status' => OnlineOrder::STATUS_CANCELLED,
                    'item_count' => $order->items()->count(),
                    'cancelled_transfer_request_ids' => $cancelledTransfers,
                ],
                'reason' => $reason,
                'user_id' => $actor->id,
            ]));

            return $order;
        });

        // Domain event — AFTER the commit only (docs/14 §3.12.6). The
        // per-transfer release side effects are durable by the time any
        // listener runs.
        event(new OnlineOrderCancelled($order->id, $order->items()->count()));

        return $order;
    }

    /**
     * Manually release ONE item's transfer-backed reservation — the ONLY
     * non-transfer-lifecycle release path in the system (ADR-008): manual,
     * permissioned (online.reservation.release — online supervisor + admin
     * ONLY), reason-required, actor-attributed, audited.
     *
     * The transfer request row is deliberately NOT mutated (its lifecycle
     * status is the transfer module's business); the garment returns to
     * `available` through InventoryMovementService::record() (the single
     * sanctioned write path, ADR-020) with the reservation_release movement
     * referencing the transfer request, and the item is flagged
     * (reservation_released_at/_by/_reason). The order keeps its status —
     * a fully-released order is deliberately stuck until the supervisor
     * cancels it or creates a replacement transfer (documented workflow;
     * no silent auto-cancellation).
     *
     * @throws AuthorizationException when the actor lacks
     *                                online.reservation.release (online_team
     *                                is forbidden by the policy)
     * @throws ValidationException on any state/ownership failure — always
     *                             with zero side effects
     */
    public function releaseReservation(OnlineOrderItem $item, User $actor, string $reason): OnlineOrderItem
    {
        $order = $item->order()->firstOrFail();

        // Policy gate: online_supervisor + admin ONLY (docs/17 §3.5).
        if (! $actor->can('releaseReservation', $order)) {
            throw new AuthorizationException(__('You do not have permission to release online order reservations.'));
        }

        // Reason is MANDATORY (ADR-008: manual + reason-required).
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => __('A release reason is mandatory.'),
            ]);
        }

        // A live reservation exists only on a transfer_requested item whose
        // garment + transfer linkage is intact.
        if ($item->status !== OnlineOrderItem::STATUS_TRANSFER_REQUESTED
            || $item->transfer_request_id === null
            || $item->garment_id === null) {
            throw ValidationException::withMessages([
                'item' => __('Item :index (:product) has no live reservation to release (item status: :status).', [
                    'index' => $item->id,
                    'product' => $this->itemProductLabel($item),
                    'status' => $item->status,
                ]),
            ]);
        }

        $transfer = $item->transferRequest;

        if (! $transfer) {
            throw ValidationException::withMessages([
                'item' => __('Item :index references a missing transfer request — release aborted.', [
                    'index' => $item->id,
                ]),
            ]);
        }

        // OWNERSHIP CHAIN (the 3.12.1 verification pattern), level 1: the
        // item's transfer must belong to THIS order. Releasing a physical
        // branch's transfer reservation through this path is structurally
        // impossible (negative-tested).
        if ((int) $transfer->online_order_id !== (int) $order->id) {
            throw ValidationException::withMessages([
                'item' => __('Item :index: its transfer request :number does not belong to order :order — release aborted.', [
                    'index' => $item->id,
                    'number' => $transfer->request_number,
                    'order' => $order->order_number,
                ]),
            ]);
        }

        return DB::transaction(function () use ($item, $order, $transfer, $actor, $reason) {
            // Re-read the item under lock context and lock the GARMENT row
            // (the serialization point against POS sales, transfer
            // cancellations and dispatches racing for the same garment —
            // ADR-020: the caller locks, record() writes).
            $item = OnlineOrderItem::whereKey($item->getKey())->lockForUpdate()->firstOrFail();

            $garment = Garment::whereKey($item->garment_id)->lockForUpdate()->first();

            if (! $garment) {
                throw ValidationException::withMessages([
                    'item' => __('Item :index: garment :id not found — release aborted.', [
                        'index' => $item->id,
                        'id' => $item->garment_id,
                    ]),
                ]);
            }

            // Level 2 + 3 of the ownership chain, re-verified UNDER the
            // lock: the garment must still be reserved FOR THIS item's
            // transfer (projection reference check). A reservation already
            // released (order cancellation, transfer cancel/reject) or
            // re-claimed by another document fails here — clean, zero side
            // effects (the exactly-one-release guarantee).
            if ($garment->current_status !== Garment::STATUS_RESERVED
                || ! $this->isReservedForTransfer($garment, (int) $transfer->id)) {
                throw ValidationException::withMessages([
                    'item' => __('Item :index (:product): its reservation is no longer held by transfer request :number — release aborted, nothing was released.', [
                        'index' => $item->id,
                        'product' => $this->itemProductLabel($item),
                        'number' => $transfer->request_number,
                    ]),
                ]);
            }

            // The sanctioned write path (ADR-020): ledger row + garment
            // state + projection sync + inventory audit, atomically in this
            // transaction. reference_type stays 'transfer_request' (ADR-006
            // — no online_order-referenced reservation rows exist in this
            // phase); the notes convention marks it as the MANUAL path.
            $this->inventoryMovementService->record(
                garment: $garment,
                movementType: InventoryMovement::TYPE_RESERVATION_RELEASE,
                context: [
                    'reference_type' => 'transfer_request',
                    'reference_id' => $transfer->id,
                    'performed_by' => $actor->id,
                    'notes' => 'Manual release (online order '.$order->order_number.'): '.$reason,
                ],
            );

            // Flag the item (Session 4.3 migration columns) — the released
            // marker the 4.4 order view renders. Item status deliberately
            // unchanged (docs/03 enum is not extended).
            $item->update([
                'reservation_released_at' => now(),
                'reservation_released_by' => $actor->id,
                'reservation_release_reason' => $reason,
            ]);

            // Explicit action audit INSIDE the transaction — atomic with
            // the release; actor attribution is EXPLICIT (the 3.12.5
            // pattern: the release must be attributable even when run from
            // a non-authenticated context).
            event(new AuditableEvent('online.reservation.release', [
                'category' => 'online',
                'reference_type' => 'online_order',
                'reference_id' => $order->id,
                'previous_values' => [
                    'item_status' => OnlineOrderItem::STATUS_TRANSFER_REQUESTED,
                    'garment_status' => Garment::STATUS_RESERVED,
                ],
                'new_values' => [
                    'item_id' => $item->id,
                    'garment_id' => $garment->id,
                    'garment_barcode' => $garment->barcode,
                    'transfer_request_id' => $transfer->id,
                    'garment_status' => Garment::STATUS_AVAILABLE,
                ],
                'reason' => $reason,
                'user_id' => $actor->id,
            ]));

            return $item->fresh();
        });

        // NOTE: no domain event — the release is a stock-state correction
        // with its own audit trail; nothing subscribes to it (ADR-008).
    }

    /**
     * Reject cancellation attempts from every non-cancellable state with
     * the rule that blocks it (docs/17 §4.3 matrix — each blocked state
     * carries its own named message).
     *
     * @throws ValidationException
     */
    protected function assertCancellationAllowed(OnlineOrder $order): void
    {
        if (in_array($order->status, self::CANCELLABLE_STATUSES, true)) {
            return;
        }

        $message = match ($order->status) {
            OnlineOrder::STATUS_CANCELLED => __('The order is already cancelled.'),
            OnlineOrder::STATUS_TRANSFERS_DISPATCHED => __('Garments are in transit — the order cannot be cancelled before receipt. Wait for the transfers to be received, then use the post-receipt flow (courier handling).'),
            OnlineOrder::STATUS_TRANSFERS_RECEIVED => __('The garments have been received at the online channel — cancellation after receipt is handled by the courier dispatch flow.'),
            OnlineOrder::STATUS_COURIER_DISPATCHED => __('The order is with the courier — use the post-dispatch cancellation flow.'),
            OnlineOrder::STATUS_DELIVERED => __('A delivered order cannot be cancelled — returns are handled by the returns workflow.'),
            OnlineOrder::STATUS_RETURNED, OnlineOrder::STATUS_REFUND_PENDING => __('A returned or refund-pending order cannot be cancelled — returns are handled by the returns workflow.'),
            default => __('The order cannot be cancelled in its current status.'),
        };

        throw ValidationException::withMessages([
            'status' => $message,
        ]);
    }

    /**
     * Items that BLOCK a cancellation because their transfer has already
     * dispatched (or completed further) — each with a named message
     * (docs/17 §4.3: "already-`dispatched` items BLOCK cancellation with a
     * named-item message").
     *
     * @return array<int, string>
     */
    protected function blockingItemsForCancellation(OnlineOrder $order): array
    {
        $blocked = [];

        foreach ($order->items as $index => $item) {
            $transfer = $item->transferRequest;

            if (! $transfer) {
                continue;
            }

            $pastDispatch = in_array($transfer->status, [
                TransferRequest::STATUS_DISPATCHED,
                TransferRequest::STATUS_RECEIVED,
                TransferRequest::STATUS_PARTIALLY_RECEIVED,
                TransferRequest::STATUS_DISCREPANCY,
            ], true);

            $itemPastDispatch = in_array($item->status, [
                OnlineOrderItem::STATUS_TRANSFER_DISPATCHED,
                OnlineOrderItem::STATUS_RECEIVED_AT_ONLINE,
                OnlineOrderItem::STATUS_COURIER_DISPATCHED,
                OnlineOrderItem::STATUS_DELIVERED,
                OnlineOrderItem::STATUS_RETURNED,
                OnlineOrderItem::STATUS_REFUNDED,
            ], true);

            if ($pastDispatch || $itemPastDispatch) {
                $blocked[] = __('Item :index (:product) cannot be cancelled: its transfer request :number has already been dispatched (garment in transit) — wait for receipt, then use the post-receipt flow.', [
                    'index' => $index + 1,
                    'product' => $this->itemProductLabel($item),
                    'number' => $transfer->request_number,
                ]);
            }
        }

        return $blocked;
    }

    /**
     * Verify the garment's live reservation reference (garment_current_stock
     * projection) still points at THIS transfer request — the Session 3.12.1
     * ownership-verification pattern, mirrored locally because the release
     * ownership chain is an online-order concern (the projection row is the
     * authoritative record of WHICH document holds the reservation).
     */
    protected function isReservedForTransfer(Garment $garment, int $transferId): bool
    {
        $projection = GarmentCurrentStock::query()
            ->where('garment_id', $garment->id)
            ->first();

        return $projection !== null
            && $projection->reservation_reference_type === 'transfer_request'
            && (int) $projection->reservation_reference_id === $transferId;
    }

    /**
     * Resolve the garment + source branch for one item on committed data
     * (pre-selection — the under-lock re-validation above is authoritative).
     *
     * Auto-selection (no override): the highest-id available garment of the
     * product/size at the LOWEST branch id that has stock — deterministic,
     * lock-friendly, mirrors the creation-time recommendation rule. The
     * online-channel branch is never a source (from == to is impossible).
     *
     * Override: the caller pins an exact garment (docs/17 §4.2). It must
     * exist, belong to the item's product/size, sit at a physical branch,
     * and not be claimed by another item of the same order. Availability is
     * deliberately NOT checked here — the authoritative verdict happens
     * under the row lock.
     *
     * @return array{item: OnlineOrderItem, index: int, label: string, garmentId: int, branchId: int}|string
     *                                                                                                       the claim struct on success, or
     *                                                                                                       a per-item failure message
     */
    protected function resolveGarmentForItem(
        OnlineOrderItem $item,
        int $index,
        string $label,
        Branch $onlineBranch,
        array $garmentOverrides,
        array $claimedGarmentIds,
    ): array|string {
        $overrideId = isset($garmentOverrides[$item->id]) ? (int) $garmentOverrides[$item->id] : null;

        if ($overrideId !== null) {
            $garment = Garment::find($overrideId);

            if (! $garment) {
                return __('Item :index (:product): the pinned garment :id does not exist.', [
                    'index' => $index,
                    'product' => $label,
                    'id' => $overrideId,
                ]);
            }

            if ((int) $garment->product_id !== (int) $item->product_id
                || ($item->product_size_id !== null && (int) $garment->product_size_id !== (int) $item->product_size_id)) {
                return __('Item :index (:product): the pinned garment :barcode belongs to a different product/size.', [
                    'index' => $index,
                    'product' => $label,
                    'barcode' => $garment->barcode,
                ]);
            }

            if ((int) $garment->current_branch_id === (int) $onlineBranch->id) {
                return __('Item :index (:product): the pinned garment :barcode is at the online channel branch — it cannot be sourced from there.', [
                    'index' => $index,
                    'product' => $label,
                    'barcode' => $garment->barcode,
                ]);
            }

            if (in_array($garment->id, $claimedGarmentIds, true)) {
                return __('Item :index (:product): the pinned garment :barcode is already assigned to another item of this order.', [
                    'index' => $index,
                    'product' => $label,
                    'barcode' => $garment->barcode,
                ]);
            }

            return [
                'item' => $item,
                'index' => $index,
                'label' => $label,
                'garmentId' => (int) $garment->id,
                'branchId' => (int) $garment->current_branch_id,
            ];
        }

        $garment = Garment::query()
            ->where('product_id', $item->product_id)
            ->when($item->product_size_id !== null, fn ($query) => $query->where('product_size_id', $item->product_size_id))
            ->where('current_status', Garment::STATUS_AVAILABLE)
            ->whereNotNull('current_branch_id')
            ->where('current_branch_id', '!=', $onlineBranch->id)
            ->whereNotIn('id', $claimedGarmentIds)
            ->orderBy('current_branch_id')
            ->orderByDesc('id')
            ->first();

        if (! $garment) {
            return __('Item :index (:product): no available garment in any branch.', [
                'index' => $index,
                'product' => $label,
            ]);
        }

        return [
            'item' => $item,
            'index' => $index,
            'label' => $label,
            'garmentId' => (int) $garment->id,
            'branchId' => (int) $garment->current_branch_id,
        ];
    }

    /**
     * Human-readable product/size label for per-item messages (WF-8 stock
     * verification failures name the product and size — docs/17 §4.2).
     */
    protected function itemProductLabel(OnlineOrderItem $item): string
    {
        $label = $item->product?->code ?? ('product #'.$item->product_id);

        if ($item->productSize !== null) {
            $label .= ' / '.$item->productSize->size_label;
        }

        return $label;
    }

    /**
     * Validate the item payload: at least one item, each with a known
     * product, an optional known size, a final_price > 0, and an optional
     * source-branch override (Session 4.4) that must name a physical
     * branch holding live available stock of the product/size.
     *
     * Two units of the same product/size are intentionally TWO item rows
     * (one item = one garment unit — docs/17 §3.6 decision 8). The
     * recommendation is not a commitment, so two rows may name the same
     * source branch even when it holds a single garment: confirmation
     * claims distinct garments and fails with named items when stock
     * cannot cover them.
     *
     * @return array<int, array{product_id: int, product_size_id?: int|null, final_price: float, source_branch_id?: int}>
     */
    protected function validateItems(mixed $items): array
    {
        if (! is_array($items) || count($items) === 0) {
            throw ValidationException::withMessages([
                'items' => __('An online order needs at least one item.'),
            ]);
        }

        $validated = [];

        foreach (array_values($items) as $index => $item) {
            $item = is_array($item) ? $item : [];

            $productId = isset($item['product_id']) ? (int) $item['product_id'] : 0;
            $product = $productId > 0 ? Product::find($productId) : null;
            if (! $product) {
                throw ValidationException::withMessages([
                    'items' => __('Item :index references an unknown product.', ['index' => $index + 1]),
                ]);
            }

            $sizeId = isset($item['product_size_id']) && filled($item['product_size_id'])
                ? (int) $item['product_size_id']
                : null;
            if ($sizeId !== null && ! ProductSize::where('id', $sizeId)->where('product_id', $productId)->exists()) {
                throw ValidationException::withMessages([
                    'items' => __('Item :index references a size that does not belong to the product.', ['index' => $index + 1]),
                ]);
            }

            $finalPrice = isset($item['final_price']) ? (float) $item['final_price'] : 0.0;
            if (! ($finalPrice > 0)) {
                throw ValidationException::withMessages([
                    'items' => __('Item :index needs a final_price greater than zero.', ['index' => $index + 1]),
                ]);
            }

            $validated[] = [
                'product_id' => $productId,
                'product_size_id' => $sizeId,
                'final_price' => $finalPrice,
                ...$this->validatedSourceBranchOverride($item, $index, $product, $sizeId),
            ];
        }

        return $validated;
    }

    /**
     * Validate one item's optional source-branch override (Session 4.4, the
     * creation-form stock picker). Absent/blank overrides yield no key —
     * the deterministic system recommendation applies. A supplied override
     * must name an existing branch that is NOT the online-channel branch
     * and holds live available stock of the product/size RIGHT NOW — the
     * staff member picked a specific shelf, so a branch without stock is
     * rejected immediately with a named item (the zero-stock-everywhere
     * case keeps the 4.1 placeholder rule: creation never hard-fails when
     * no branch can serve the item; the caller omits the override).
     *
     * @return array{source_branch_id: int}|array<empty, empty>
     *
     * @throws ValidationException with a named-item message
     */
    protected function validatedSourceBranchOverride(mixed $item, int $index, Product $product, ?int $sizeId): array
    {
        $branchId = isset($item['source_branch_id']) && filled($item['source_branch_id'])
            ? (int) $item['source_branch_id']
            : null;

        if ($branchId === null) {
            return [];
        }

        $branch = Branch::find($branchId);

        if (! $branch) {
            throw ValidationException::withMessages([
                'items' => __('Item :index (:product) references a source branch that does not exist.', [
                    'index' => $index + 1,
                    'product' => $product->code,
                ]),
            ]);
        }

        if ($branch->isOnlineChannel()) {
            throw ValidationException::withMessages([
                'items' => __('Item :index (:product): the online channel branch cannot be a source branch.', [
                    'index' => $index + 1,
                    'product' => $product->code,
                ]),
            ]);
        }

        $size = $sizeId !== null ? ProductSize::find($sizeId) : null;
        $byBranch = $this->stockQueryService->getStockForProduct($product, $size);

        if (($byBranch->get($branchId)?->count() ?? 0) === 0) {
            throw ValidationException::withMessages([
                'items' => __('Item :index (:product): the selected source branch :code has no available stock of this product/size right now.', [
                    'index' => $index + 1,
                    'product' => $product->code.($size !== null ? ' / '.$size->size_label : ''),
                    'code' => $branch->code,
                ]),
            ]);
        }

        return ['source_branch_id' => $branchId];
    }

    /**
     * The system-recommended source branch for one item: the first branch
     * (ascending branch id — deterministic) with an available garment of
     * the product/size. When the item is available NOWHERE, the lowest
     * branch id is recorded as the placeholder — creation does not
     * hard-fail on zero availability; confirmation enforces reality
     * (docs/17 §4.1).
     */
    protected function recommendSourceBranch(int $productId, ?int $productSizeId): int
    {
        $product = Product::find($productId);
        $size = $productSizeId !== null ? ProductSize::find($productSizeId) : null;

        if ($product) {
            $byBranch = $this->stockQueryService->getStockForProduct($product, $size);

            foreach ($byBranch->keys()->sort()->values() as $branchId) {
                if ($byBranch->get($branchId)->count() > 0) {
                    return (int) $branchId;
                }
            }
        }

        return (int) Branch::orderBy('id')->value('id');
    }
}
