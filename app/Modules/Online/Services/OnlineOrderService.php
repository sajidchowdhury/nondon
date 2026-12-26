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
use App\Modules\Inventory\Support\FrozenGarmentRefusal;
use App\Modules\Online\Events\OnlineOrderCancelled;
use App\Modules\Online\Events\OnlineOrderConfirmed;
use App\Modules\Online\Events\OnlineOrderCreated;
use App\Modules\Online\Events\OnlineOrderDispatched;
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
 *     Session 4.5 refines the matrix for the shortage case: a transfer
 *     that settled in `discrepancy` because its garment went MISSING at
 *     online receiving does NOT block — the garment is neither in transit
 *     nor reserved, and "cancel the order" is the documented resolution
 *     path (docs/17 §3.6 decision 9); genuinely in-transit or received
 *     garments still block exactly as before.
 *   - transfers_dispatched → cancellable ONLY when no item's garment is
 *     still in transit or already received (the blocking-items check
 *     names them) — reachable in practice only for shortage orders
 *     (Session 4.5: the gate never fires past a missing item, so a
 *     shortage order sits at transfers_dispatched with nothing in flight).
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
 *
 * -----------------------------------------------------------------------
 * COURIER DISPATCH (Session 4.6, docs/17 §4.6 — WF-9): dispatchToCourier()
 * is the WF-9 transaction — the moment the garments LEAVE the stock world
 * (docs/17 §1: "courier dispatch — which marks garments sold via the one
 * sanctioned mutation path"). ONE transaction: the order row is locked and
 * re-verified (transfers_received — the 4.5 gate) INSIDE the lock, the
 * payment precondition is re-checked under the same lock, then every
 * item's garment is locked in ASCENDING id order (the ADR-020 global lock
 * discipline — mirrors SaleService/TransferService/confirmOrder so a
 * concurrent POS sale, confirmation, cancellation or release can never
 * deadlock), availability is re-validated UNDER the lock, and the garment
 * is marked sold THROUGH InventoryMovementService::record('sale',
 * reference_type: 'online_order', reference_id: order id) — the ONE
 * sanctioned path (ADR-020). NO new movement type is introduced (§3.6
 * decision 3): `sale` from `available` is the same mapping POS uses.
 *
 * PAYMENT PRECONDITION (the documented matrix): advance orders dispatch
 * ONLY from advance_received — an unpaid advance order is REJECTED with a
 * named rule (the advance must be recorded first, Session 4.7's
 * recordAdvance(); this protects the revenue-recognition and COD-
 * reconciliation invariant). COD orders dispatch from cod_pending OR
 * unpaid: Session 4.7 now establishes cod_pending at CONFIRMATION
 * (docs/17 §4.7 + Appendix B-3 — OnlinePaymentService::markCodPending is
 * called inside the confirm transaction), so every order confirmed from
 * 4.7 onward arrives at dispatch as cod_pending; the unpaid allowance
 * remains for orders confirmed BEFORE 4.7 (legacy rows — the upgrade
 * reality) and is documented here and in docs/17 §4.6 (rule 2 amendment,
 * that commit). Dispatching an unpaid COD order IS the normal COD flow
 * (the courier collects the money at the door). Payment status NEVER
 * auto-derives at dispatch or delivery (WF-9: "remains") — the
 * independence matrix is asserted by test (the 4.7 contract).
 *
 * DELIVERY (markDelivered): courier_dispatched → delivered +
 * delivered_at; items mirror courier_dispatched → delivered (one-way,
 * docs/03 §3.8 item lifecycle). COD orders stay cod_pending (settlement
 * is WF-16 / Session 4.8); advance orders stay advance_received.
 *
 * CANCEL-AFTER-DISPATCH (cancelDispatchedOrder — the Phase 5 boundary,
 * §3.6 decision 6): legal ONLY from courier_dispatched (NOT delivered —
 * delivered orders are the Phase 5 returns workflow). The mapping is
 * payment-method-driven and order-level ONLY:
 *   - advance ⇒ refund_pending (the money was collected — the refund
 *     workflow that resolves it is Phase 5);
 *   - cod ⇒ cancelled (the money was never collected — no refund is
 *     pending; the parcel recall is a courier operation).
 * Garments STAY `sold` (zero garment mutation, zero movements — the
 * WF-10 online return path routes them back in Phase 5, @deferred);
 * items keep `courier_dispatched` (docs/03's item enum has no cancelled
 * value and extending it would need an ADR — the ORDER status carries
 * the cancellation, the same documented decision as §4.3); payment
 * status is untouched (refunded/partially_refunded are Phase 5 exits —
 * §4.6 deliverable 3).
 *
 * Authorization (docs/17 §3.5 matrix row "Dispatch to courier"): the
 * WF-9 lifecycle actions (dispatch / deliver / cancel-after-dispatch)
 * are gated by the `online.order.dispatch` token via the policy's
 * dispatch() — online_team, online_supervisor, main_branch_admin; the
 * pre-dispatch cancellation (§4.3) stays under `online.order.cancel`.
 * The service owns every state rule, re-verified under the order row
 * lock; audit (online_order.dispatch / .deliver / .cancel) is written
 * INSIDE the respective transaction with EXPLICIT actor attribution
 * (the 3.12.5 pattern) and rolls back with it. OnlineOrderDispatched
 * fires AFTER the dispatch commit only (docs/14 §3.12.6); deliver and
 * cancel-after-dispatch fire no domain events — nothing subscribes to
 * them in Phase 4, and the plan names only OnlineOrderDispatched
 * (§4.6 deliverable 1).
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
        // Session 4.5 (docs/17 §3.6 decision 9 + §4.5): a shortage order
        // settles at transfers_dispatched with its missing item, and
        // "cancel the order" is its documented resolution path — the state
        // alone no longer hard-blocks. Whether ANY item is genuinely in
        // transit / received is decided per-item by
        // blockingItemsForCancellation() below (named-item rejections).
        OnlineOrder::STATUS_TRANSFERS_DISPATCHED,
    ];

    /*
     * The order statuses the Session 4.5 transfer sync may move (the sync
     * band). Anything outside the band — cancelled, received, courier-
     * dispatched and beyond — is never touched: the sync mirrors the
     * transfer lifecycle INTO the order, one-way, and a mirror that could
     * move a cancelled order would resurrect it.
     */
    protected const SYNCABLE_ORDER_STATUSES = [
        OnlineOrder::STATUS_TRANSFERS_PENDING,
        OnlineOrder::STATUS_TRANSFERS_DISPATCHED,
    ];

    public function __construct(
        protected CustomerService $customerService,
        protected StockQueryService $stockQueryService,
        protected OnlineOrderNumberService $orderNumberService,
        protected TransferService $transferService,
        protected InventoryMovementService $inventoryMovementService,
        protected OnlinePaymentService $paymentService,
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
                        'items' => [FrozenGarmentRefusal::copy($garment, 'online order confirmation')
                            ?? __('Item :index (:product): garment :barcode is no longer available (current status: :status) — confirmation aborted, nothing was reserved.', [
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

            // Session 4.7 (docs/17 Appendix B-3): the COD payment lifecycle
            // starts AT CONFIRMATION — cod_pending is established here so
            // the 4.6 dispatch precondition is checkable early. Advance
            // orders are deliberately NOT touched: their payment stays
            // `unpaid` until a staff member records the money through
            // OnlinePaymentService::recordAdvance (full advance only,
            // rule 22) — the independence matrix, tested pairwise.
            // The nested DB::transaction inside markCodPending is a
            // SAVEPOINT here (the order row is already locked by THIS
            // transaction); its write and its `online.payment.cod_pending`
            // audit roll back with the whole confirmation if anything
            // below fails.
            if ($order->payment_method === OnlineOrder::PAYMENT_METHOD_COD) {
                // Re-assign: markCodPending re-fetches the row under its own
                // lock and returns the CURRENT instance (its update + audit
                // are inside THIS transaction via a savepoint) — the order
                // confirmOrder returns must carry the cod_pending it just
                // established (the settled-state contract of the service).
                $order = $this->paymentService->markCodPending($order, $staff);
            }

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
         *
         * Session 4.5: items whose transfer is PAST the release engine's
         * band (dispatched / received / discrepancy — shortage) are
         * excluded: TransferService::cancel is legally defined for
         * pending/approved requests only, and a shorted (missing) garment
         * holds no reservation to release. Such items neither block (the
         * shortage exception above) nor release — the cancellation simply
         * proceeds past them.
         */
        $cancellable = $order->items
            ->filter(fn (OnlineOrderItem $item) => $item->transfer_request_id !== null && $item->garment_id !== null)
            ->filter(fn (OnlineOrderItem $item) => in_array($item->transferRequest?->status, [
                TransferRequest::STATUS_PENDING,
                TransferRequest::STATUS_APPROVED,
            ], true))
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

    /*
    |--------------------------------------------------------------------------
    | Courier dispatch, delivery confirmation, cancel-after-dispatch
    | (Session 4.6, docs/17 §4.6 — WF-9)
    |--------------------------------------------------------------------------
    |
    | The WF-9 lifecycle: dispatch (garments sold via the ONE sanctioned
    | path), delivery confirmation, and the cancel-after-dispatch boundary
    | to Phase 5. Design + authorization + payment-precondition decisions
    | are documented on the class docblock (Session 4.6 section).
    */

    /**
     * Dispatch an online order to a courier (WF-9, Session 4.6).
     *
     * ONE transaction: the order row is locked and re-verified
     * (`transfers_received` — the 4.5 gate) INSIDE the lock; the payment
     * precondition matrix is re-checked under the same lock; every item's
     * garment is locked in ASCENDING id order (ADR-020 — the global lock
     * discipline), availability is RE-VALIDATED under the lock, and the
     * garment is marked sold THROUGH InventoryMovementService::record()
     * (the one sanctioned path — `sale` with reference_type
     * 'online_order'; no new movement type, §3.6 decision 3). Items move
     * received_at_online → courier_dispatched; the order carries the
     * courier free-text fields (ADR-011) + courier_dispatched_at. Any
     * failure rolls back the WHOLE dispatch: zero sold garments, zero
     * item changes, no audit rows (audit is atomic with the write).
     *
     * Precondition matrix (documented on the class docblock): advance
     * orders dispatch ONLY from advance_received (unpaid advance → the
     * named rejection); COD orders from cod_pending OR unpaid (the 4.7
     * markCodPending-at-confirmation reality; never auto-derived here).
     *
     * @param  string  $courierName  free-text (ADR-011), 1-100 chars after trim
     * @param  string  $trackingNumber  free-text (ADR-011), 1-100 chars after trim
     *
     * @throws AuthorizationException when the staff member lacks
     *                                online.order.dispatch (policy dispatch)
     * @throws ValidationException on any state/validation failure — always
     *                             with zero side effects; a raced garment
     *                             names its item exactly (the 4.2 contract)
     */
    public function dispatchToCourier(OnlineOrder $order, User $staff, string $courierName, string $trackingNumber): OnlineOrder
    {
        // Authorization at the composite level (docs/17 §3.5): the policy
        // owns the online.order.dispatch token; the service owns the state
        // machine (re-verified under the lock below).
        if (! $staff->can('dispatch', $order)) {
            throw new AuthorizationException(__('You do not have permission to dispatch online orders.'));
        }

        // Free-text courier fields (ADR-011): mandatory, trimmed, ≤100
        // chars (docs/03 §3.8 column widths). Validation lives HERE (the
        // service layer) — never the UI.
        $courierName = trim($courierName);
        $trackingNumber = trim($trackingNumber);

        if ($courierName === '') {
            throw ValidationException::withMessages([
                'courier_name' => __('A courier name is mandatory for dispatch.'),
            ]);
        }

        if (mb_strlen($courierName) > 100) {
            throw ValidationException::withMessages([
                'courier_name' => __('The courier name must be 100 characters or fewer.'),
            ]);
        }

        if ($trackingNumber === '') {
            throw ValidationException::withMessages([
                'courier_tracking_number' => __('A courier tracking number is mandatory for dispatch.'),
            ]);
        }

        if (mb_strlen($trackingNumber) > 100) {
            throw ValidationException::withMessages([
                'courier_tracking_number' => __('The courier tracking number must be 100 characters or fewer.'),
            ]);
        }

        // Fast state guard before any lock — clear errors, zero side
        // effects (the authoritative re-check runs under the lock).
        if ($order->status !== OnlineOrder::STATUS_TRANSFERS_RECEIVED) {
            throw ValidationException::withMessages([
                'status' => __('Only orders with every item received at the online channel (transfers_received) can be dispatched — current status: :status.', [
                    'status' => $order->statusLabel(),
                ]),
            ]);
        }

        $onlineBranch = Branch::where('is_online_channel', true)->first();

        if (! $onlineBranch) {
            throw ValidationException::withMessages([
                'branches' => __('The online channel branch is missing — cannot dispatch an online order.'),
            ]);
        }

        /*
         * The garments to sell, in ASCENDING id order (ADR-020): one item
         * is one garment (§3.6 decision 8); the 4.5 gate guarantees every
         * item is received_at_online — an item missing its garment here is
         * a data anomaly and fails the dispatch defensively (zero writes).
         */
        $items = $order->items->sortBy(fn (OnlineOrderItem $item) => (int) ($item->garment_id ?? 0))->values();

        foreach ($items as $item) {
            if ($item->status !== OnlineOrderItem::STATUS_RECEIVED_AT_ONLINE || $item->garment_id === null) {
                throw ValidationException::withMessages([
                    'items' => [__('Item :index (:product) is not received at the online channel (item status: :status) — dispatch aborted.', [
                        'index' => $item->id,
                        'product' => $this->itemProductLabel($item),
                        'status' => ucfirst(str_replace('_', ' ', $item->status)),
                    ])],
                ]);
            }
        }

        $order = DB::transaction(function () use ($order, $staff, $courierName, $trackingNumber, $items, $onlineBranch) {
            // Lock the ORDER row and re-verify state + payment INSIDE the
            // lock — a concurrent confirm/cancel/dispatch serializes here.
            $order = $this->lockOrder($order->getKey());

            if ($order->status !== OnlineOrder::STATUS_TRANSFERS_RECEIVED) {
                throw ValidationException::withMessages([
                    'status' => __('Only orders with every item received at the online channel (transfers_received) can be dispatched — current status: :status.', [
                        'status' => $order->statusLabel(),
                    ]),
                ]);
            }

            $this->assertPaymentReadyForDispatch($order);

            $previousStatus = $order->status;
            $soldCount = 0;

            foreach ($items as $item) {
                // Lock THE garment row (ascending-id across the whole
                // dispatch — the items collection above was sorted by
                // garment id) and RE-VALIDATE under the lock: a concurrent
                // writer that claimed the garment after the pre-read is
                // detected HERE — never overwritten (the 4.2 pattern).
                $garment = Garment::whereKey($item->garment_id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first();

                if (! $garment || $garment->current_status !== Garment::STATUS_AVAILABLE) {
                    throw ValidationException::withMessages([
                        'items' => [FrozenGarmentRefusal::copy($garment, 'online order dispatch')
                            ?? __('Item :index (:product): garment :barcode is no longer available at the online channel (current status: :status) — dispatch aborted, nothing was sold.', [
                                'index' => $item->id,
                                'product' => $this->itemProductLabel($item),
                                'barcode' => $garment?->barcode ?? ('#'.$item->garment_id),
                                'status' => $garment?->current_status ?? 'unknown',
                            ])],
                    ]);
                }

                if ((int) $garment->current_branch_id !== (int) $onlineBranch->id) {
                    throw ValidationException::withMessages([
                        'items' => [__('Item :index (:product): garment :barcode is not at the online channel branch (stale location) — dispatch aborted, nothing was sold.', [
                            'index' => $item->id,
                            'product' => $this->itemProductLabel($item),
                            'barcode' => $garment->barcode,
                        ])],
                    ]);
                }

                // THE sanctioned write path (ADR-020): ledger row + garment
                // state + projection sync + inventory audit, atomically in
                // this transaction. `sale` from `available` is the SAME
                // mapping POS uses — no new movement type (§3.6 decision
                // 3). reference_type 'online_order' is the WF-9 reference
                // convention (docs/04 WF-9 step 4).
                $this->inventoryMovementService->record(
                    garment: $garment,
                    movementType: InventoryMovement::TYPE_SALE,
                    context: [
                        'reference_type' => 'online_order',
                        'reference_id' => $order->id,
                        'performed_by' => $staff->id,
                        'notes' => 'Courier dispatch (online order '.$order->order_number.')',
                    ],
                );

                $soldCount++;
            }

            // Items mirror the dispatch — one-way from received_at_online.
            $order->items()
                ->where('status', OnlineOrderItem::STATUS_RECEIVED_AT_ONLINE)
                ->update(['status' => OnlineOrderItem::STATUS_COURIER_DISPATCHED]);

            // Order → courier_dispatched with the courier free-text fields
            // (ADR-011) + the dispatch timestamp (WF-9 step 4).
            $order->update([
                'status' => OnlineOrder::STATUS_COURIER_DISPATCHED,
                'courier_name' => $courierName,
                'courier_tracking_number' => $trackingNumber,
                'courier_dispatched_at' => now(),
            ]);

            // Explicit action audit INSIDE the transaction — atomic with
            // the business write (a rolled-back dispatch leaves no audit
            // row); actor attribution is EXPLICIT (the 3.12.5 pattern).
            event(new AuditableEvent('online_order.dispatch', [
                'category' => 'online',
                'reference_type' => 'online_order',
                'reference_id' => $order->id,
                'previous_values' => ['status' => $previousStatus],
                'new_values' => [
                    'status' => OnlineOrder::STATUS_COURIER_DISPATCHED,
                    'courier_name' => $courierName,
                    'courier_tracking_number' => $trackingNumber,
                    'garments_sold' => $soldCount,
                ],
                'user_id' => $staff->id,
            ]));

            return $order;
        });

        // Domain event — AFTER the commit only (docs/14 §3.12.6). The item
        // count is the dispatch's sold count (one item = one garment, §3.6
        // decision 8 — every item was sold exactly once inside the commit).
        event(new OnlineOrderDispatched($order->id, $order->items()->count(), $courierName));

        return $order;
    }

    /**
     * Mark a dispatched order as delivered (WF-9 delivery confirmation,
     * Session 4.6): courier_dispatched → delivered + delivered_at; items
     * mirror courier_dispatched → delivered (one-way). Payment status is
     * deliberately untouched — COD orders stay cod_pending (settlement is
     * WF-16 / Session 4.8), advance orders stay advance_received (the
     * payment/order independence the 4.7 matrix contract asserts).
     *
     * Audit `online_order.deliver` inside the transaction, actor
     * attributed; no domain event (nothing subscribes; the plan names
     * only OnlineOrderDispatched).
     *
     * @throws AuthorizationException when the staff member lacks
     *                                online.order.dispatch (policy dispatch)
     * @throws ValidationException on any state failure — zero side effects
     */
    public function markDelivered(OnlineOrder $order, User $staff): OnlineOrder
    {
        if (! $staff->can('dispatch', $order)) {
            throw new AuthorizationException(__('You do not have permission to manage online order dispatches.'));
        }

        if ($order->status !== OnlineOrder::STATUS_COURIER_DISPATCHED) {
            throw ValidationException::withMessages([
                'status' => __('Only courier_dispatched orders can be marked delivered — current status: :status.', [
                    'status' => $order->statusLabel(),
                ]),
            ]);
        }

        $order = DB::transaction(function () use ($order, $staff) {
            $order = $this->lockOrder($order->getKey());

            if ($order->status !== OnlineOrder::STATUS_COURIER_DISPATCHED) {
                throw ValidationException::withMessages([
                    'status' => __('Only courier_dispatched orders can be marked delivered — current status: :status.', [
                        'status' => $order->statusLabel(),
                    ]),
                ]);
            }

            $previousStatus = $order->status;

            // Items mirror the delivery — one-way from courier_dispatched.
            $order->items()
                ->where('status', OnlineOrderItem::STATUS_COURIER_DISPATCHED)
                ->update(['status' => OnlineOrderItem::STATUS_DELIVERED]);

            $order->update([
                'status' => OnlineOrder::STATUS_DELIVERED,
                'delivered_at' => now(),
            ]);

            // Payment status untouched BY CONSTRUCTION (nothing writes it
            // here) — the independence is asserted by test (4.7 contract).

            event(new AuditableEvent('online_order.deliver', [
                'category' => 'online',
                'reference_type' => 'online_order',
                'reference_id' => $order->id,
                'previous_values' => ['status' => $previousStatus],
                'new_values' => [
                    'status' => OnlineOrder::STATUS_DELIVERED,
                    'payment_status' => $order->payment_status,
                ],
                'user_id' => $staff->id,
            ]));

            return $order;
        });

        return $order;
    }

    /**
     * Cancel a DISPATCHED-but-not-delivered order (Session 4.6 deliverable
     * 3 — the Phase 5 boundary, §3.6 decision 6). The mapping is
     * payment-method-driven, ORDER-LEVEL ONLY:
     *   - advance ⇒ refund_pending (money collected — Phase 5 refund
     *     workflow resolves it);
     *   - cod ⇒ cancelled (money never collected — no refund pending).
     * Garments STAY sold (zero garment mutation, zero movements — the
     * WF-10 online return path is @deferred(Phase 5)); items keep
     * courier_dispatched (docs/03's item enum is not extended); payment
     * status is untouched (refunded/partially_refunded are Phase 5
     * transitions — §4.6 deliverable 3).
     *
     * Delivered orders are NOT cancellable (the Phase 5 returns workflow);
     * a reason is mandatory and audited (the 4.3 convention).
     *
     * @throws AuthorizationException when the actor lacks
     *                                online.order.dispatch (policy dispatch)
     * @throws ValidationException on any state/validation failure — always
     *                             with zero side effects
     */
    public function cancelDispatchedOrder(OnlineOrder $order, User $actor, string $reason): OnlineOrder
    {
        if (! $actor->can('dispatch', $order)) {
            throw new AuthorizationException(__('You do not have permission to cancel dispatched online orders.'));
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => __('A cancellation reason is mandatory.'),
            ]);
        }

        if ($order->status !== OnlineOrder::STATUS_COURIER_DISPATCHED) {
            throw ValidationException::withMessages([
                'status' => match ($order->status) {
                    OnlineOrder::STATUS_DELIVERED => __('A delivered order cannot be cancelled — returns are handled by the returns workflow (Phase 5).'),
                    OnlineOrder::STATUS_RETURNED, OnlineOrder::STATUS_REFUND_PENDING => __('The order is already in the returns flow — no further cancellation is possible.'),
                    default => __('Only courier_dispatched orders can be cancelled after dispatch — current status: :status.', [
                        'status' => $order->statusLabel(),
                    ]),
                },
            ]);
        }

        // The target is decided from the payment method (the documented
        // mapping) — decided BEFORE the lock on committed data and
        // RE-VERIFIED under the lock (payment_method is immutable after
        // creation, but the discipline keeps the decision provably fresh).
        $targetStatus = $order->payment_method === OnlineOrder::PAYMENT_METHOD_ADVANCE
            ? OnlineOrder::STATUS_REFUND_PENDING
            : OnlineOrder::STATUS_CANCELLED;

        $order = DB::transaction(function () use ($order, $actor, $reason, $targetStatus) {
            $order = $this->lockOrder($order->getKey());

            if ($order->status !== OnlineOrder::STATUS_COURIER_DISPATCHED) {
                throw ValidationException::withMessages([
                    'status' => match ($order->status) {
                        OnlineOrder::STATUS_DELIVERED => __('A delivered order cannot be cancelled — returns are handled by the returns workflow (Phase 5).'),
                        OnlineOrder::STATUS_RETURNED, OnlineOrder::STATUS_REFUND_PENDING => __('The order is already in the returns flow — no further cancellation is possible.'),
                        default => __('Only courier_dispatched orders can be cancelled after dispatch — current status: :status.', [
                            'status' => $order->statusLabel(),
                        ]),
                    },
                ]);
            }

            $targetStatus = $order->payment_method === OnlineOrder::PAYMENT_METHOD_ADVANCE
                ? OnlineOrder::STATUS_REFUND_PENDING
                : OnlineOrder::STATUS_CANCELLED;

            $previousStatus = $order->status;

            // Order-level ONLY: garments stay sold, items keep
            // courier_dispatched, payment status untouched — Phase 5 owns
            // the routing/refund follow-ups (@deferred, §3.6 decision 6).
            $order->update([
                'status' => $targetStatus,
                'cancellation_reason' => $reason,
            ]);

            event(new AuditableEvent('online_order.cancel', [
                'category' => 'online',
                'reference_type' => 'online_order',
                'reference_id' => $order->id,
                'previous_values' => ['status' => $previousStatus],
                'new_values' => [
                    'status' => $targetStatus,
                    'payment_method' => $order->payment_method,
                    'garments_stayed_sold' => $order->items()->where('status', OnlineOrderItem::STATUS_COURIER_DISPATCHED)->count(),
                ],
                'reason' => $reason,
                'user_id' => $actor->id,
            ]));

            return $order;
        });

        // NOTE: no domain event — the plan names only OnlineOrderDispatched
        // for this session; the pre-dispatch cancellation's
        // OnlineOrderCancelled does NOT fire here (an advance target is
        // refund_pending, not cancelled).

        return $order;
    }

    /**
     * The dispatch payment-precondition matrix, re-verified under the
     * order row lock (the documented decisions live on the class
     * docblock — Session 4.6 section).
     *
     * @throws ValidationException
     */
    protected function assertPaymentReadyForDispatch(OnlineOrder $order): void
    {
        // An advance order dispatches ONLY after its full advance payment
        // was recorded (Session 4.7's recordAdvance). The unpaid-advance
        // rejection is the named rule that protects the revenue-
        // recognition + COD-reconciliation invariant (docs/17 §4.6).
        if ($order->payment_method === OnlineOrder::PAYMENT_METHOD_ADVANCE) {
            if ($order->payment_status !== OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED) {
                throw ValidationException::withMessages([
                    'payment' => __('An advance order cannot be dispatched before its full advance payment is recorded — current payment status: :status.', [
                        'status' => $order->paymentStatusLabel(),
                    ]),
                ]);
            }

            return;
        }

        // A COD order dispatches from cod_pending OR unpaid: unpaid is the
        // normal pre-4.7 reality (markCodPending is established at
        // confirmation from Session 4.7 — Appendix B-3); dispatching never
        // auto-derives payment status (WF-9: payment status "remains").
        if ($order->payment_method === OnlineOrder::PAYMENT_METHOD_COD) {
            if ($order->payment_status === OnlineOrder::PAYMENT_STATUS_UNPAID
                || $order->payment_status === OnlineOrder::PAYMENT_STATUS_COD_PENDING) {
                return;
            }

            throw ValidationException::withMessages([
                'payment' => __('A COD order in payment status :status cannot be dispatched (expected cod_pending) — dispatch aborted.', [
                    'status' => $order->paymentStatusLabel(),
                ]),
            ]);
        }

        throw ValidationException::withMessages([
            'payment' => __('The order has no recorded payment method — dispatch aborted.'),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Transfer ↔ order status sync (Session 4.5, docs/17 §4.5)
    |--------------------------------------------------------------------------
    |
    | The order mirrors the transfer lifecycle: on TransferDispatched /
    | TransferReceived the linked items' statuses and the composite order
    | status are re-derived here. The LISTENERS (app/Modules/Online/
    | Listeners/) are thin and swallow exceptions (the audit-listener
    | convention — a failed sync is logged and self-heals through
    | resyncOrderStatus()); ALL state rules live in THESE methods. There is
    | no status write for the sync anywhere else (rule: no manual status
    | writes outside services).
    |
    | AUDIT DECISION (deliverable 1 offered `online_order.transfer_sync` or
    | folding into existing audits — DECIDED: fold, no new action):
    |   (a) the triggering operation is already audited authoritatively by
    |       the transfer module (transfer.dispatch / transfer.receive, with
    |       counts and final status);
    |   (b) every order-status change below emits the model trait's
    |       `online_order.update` audit row automatically (previous/new
    |       values, category 'online') — inside the sync's own transaction;
    |   (c) a dedicated `transfer_sync` action would triple-log one
    |       business fact. Item transitions are derivable from the same
    |       facts (items are the order's children).
    |
    | IDEMPOTENCY + ONE-WAY: item transitions only FROM the lower status;
    | the order moves only forward WITHIN the sync band; every write is
    | skipped when the mirror already agrees. Re-delivered events (and a
    | re-run resync) are proven no-ops by test.
    |
    | LINKAGE SAFETY: the sync reads items strictly through the order's own
    | relation filtered by `transfer_request_id`, and the order itself is
    | resolved FROM `transfer_requests.online_order_id` — a transfer that
    | is not online-bound (every regular Phase 3 transfer) resolves to null
    | and the listeners no-op silently.
    */

    /**
     * Mirror a dispatched transfer into the order (SyncOrderItemsOnTransferDispatched).
     *
     * ONE transaction: the order row is locked (the serialization point
     * against a concurrent cancel/confirm/release), the band guard runs
     * UNDER the lock, this transfer's items move `transfer_requested →
     * transfer_dispatched`, and the composite status is refreshed (all
     * items dispatched-or-beyond → `transfers_dispatched`).
     */
    public function syncFromTransferDispatch(TransferRequest $transfer): void
    {
        $order = $this->resolveLinkedOrder($transfer);

        if (! $order) {
            return; // not an online-bound transfer — nothing to sync
        }

        DB::transaction(function () use ($transfer, $order) {
            $order = $this->lockOrder($order->getKey());

            if (! in_array($order->status, self::SYNCABLE_ORDER_STATUSES, true)) {
                return; // cancelled / received / past — the sync never moves these
            }

            // One-way transition (only FROM transfer_requested): a
            // re-delivered event — or a listener that somehow ran twice —
            // matches zero rows and writes nothing.
            $order->items()
                ->where('transfer_request_id', $transfer->id)
                ->where('status', OnlineOrderItem::STATUS_TRANSFER_REQUESTED)
                ->update(['status' => OnlineOrderItem::STATUS_TRANSFER_DISPATCHED]);

            $this->refreshOrderStatusFromItems($order);
        });
    }

    /**
     * Mirror a received transfer into the order (SyncOrderItemsOnTransferReceived).
     *
     * Arrival is decided PER ITEM from the transfer item's `received` flag
     * — the authoritative record TransferService::receive() writes only
     * for garments confirmed to have arrived. A transfer received WITH
     * SHORTAGE (WF-7 discrepancy) therefore updates nothing for its
     * missing garment: the item keeps `transfer_dispatched`, and the
     * composite gate below can never fire for the shorted order — exactly
     * the deliverable's "shortage order never becomes dispatchable"
     * (docs/17 §3.6 decision 9; the view derives the missing-at-online
     * display state — no stored enum change).
     */
    public function syncFromTransferReceived(TransferRequest $transfer): void
    {
        $order = $this->resolveLinkedOrder($transfer);

        if (! $order) {
            return;
        }

        DB::transaction(function () use ($transfer, $order) {
            $order = $this->lockOrder($order->getKey());

            if (! in_array($order->status, self::SYNCABLE_ORDER_STATUSES, true)) {
                return;
            }

            $arrivedIds = $transfer->items()
                ->where('received', true)
                ->pluck('garment_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            // One-way transition (only FROM transfer_dispatched, and only
            // for garments that actually arrived — empty $arrivedIds ⇒ the
            // whereIn matches nothing and the shortage case is a no-op).
            $order->items()
                ->where('transfer_request_id', $transfer->id)
                ->where('status', OnlineOrderItem::STATUS_TRANSFER_DISPATCHED)
                ->whereIn('garment_id', $arrivedIds)
                ->update(['status' => OnlineOrderItem::STATUS_RECEIVED_AT_ONLINE]);

            $this->refreshOrderStatusFromItems($order);
        });
    }

    /**
     * Self-heal (idempotent): re-derive the item statuses FROM THE LIVE
     * TRANSFER STATES, then the composite order status from the items.
     *
     * Called after a listener failure was logged (the sync's catch-and-log
     * convention): the transfer operation itself is durable (it committed
     * before its event fired), so replaying the derivation here repairs
     * the drifted mirror without any re-execution of business writes.
     * Also safe to run ad-hoc: every transition is one-way (an item never
     * moves below its stored status) and the order never leaves the sync
     * band — a cancelled or already-received order is skipped entirely.
     */
    public function resyncOrderStatus(OnlineOrder $order): void
    {
        DB::transaction(function () use ($order) {
            $order = $this->lockOrder($order->getKey());

            if (! in_array($order->status, self::SYNCABLE_ORDER_STATUSES, true)) {
                return;
            }

            $order->loadMissing('items.transferRequest.items');

            foreach ($order->items as $item) {
                $transfer = $item->transferRequest;

                if (! $transfer) {
                    continue; // unconfirmed item — nothing to derive
                }

                $derived = $this->derivedItemStatus($transfer, $item);

                if ($derived !== null
                    && $this->itemStatusRank($derived) > $this->itemStatusRank($item->status)) {
                    $item->update(['status' => $derived]);
                }
            }

            $this->refreshOrderStatusFromItems($order);
        });
    }

    /**
     * The order a transfer event syncs, or null when the transfer is not
     * online-bound (every regular Phase 3 transfer) or the order row is
     * gone (defensive — the FK makes this impossible today).
     */
    protected function resolveLinkedOrder(TransferRequest $transfer): ?OnlineOrder
    {
        if ($transfer->online_order_id === null) {
            return null;
        }

        return OnlineOrder::find($transfer->online_order_id);
    }

    /** Re-read the order under its row lock — the sync's serialization point. */
    protected function lockOrder(int $orderId): OnlineOrder
    {
        return OnlineOrder::whereKey($orderId)->lockForUpdate()->firstOrFail();
    }

    /**
     * The item status the transfer's LIVE state implies. Rejected and
     * cancelled transfers derive nothing (null): the item keeps its stored
     * status — release/ownership for those is the 4.3 world, not a mirror.
     */
    protected function derivedItemStatus(TransferRequest $transfer, OnlineOrderItem $item): ?string
    {
        return match ($transfer->status) {
            TransferRequest::STATUS_PENDING,
            TransferRequest::STATUS_APPROVED => OnlineOrderItem::STATUS_TRANSFER_REQUESTED,
            TransferRequest::STATUS_DISPATCHED => OnlineOrderItem::STATUS_TRANSFER_DISPATCHED,
            TransferRequest::STATUS_RECEIVED,
            TransferRequest::STATUS_PARTIALLY_RECEIVED,
            TransferRequest::STATUS_DISCREPANCY => $this->isGarmentArrivedOnTransfer($transfer, $item)
                ? OnlineOrderItem::STATUS_RECEIVED_AT_ONLINE
                : OnlineOrderItem::STATUS_TRANSFER_DISPATCHED,
            default => null,
        };
    }

    /** The item's garment actually arrived on this transfer (the received flag). */
    protected function isGarmentArrivedOnTransfer(TransferRequest $transfer, OnlineOrderItem $item): bool
    {
        if ($item->garment_id === null) {
            return false;
        }

        return $transfer->items()
            ->where('garment_id', $item->garment_id)
            ->where('received', true)
            ->exists();
    }

    /** One-way rank of the item status lifecycle (docs/03 §3.8 order). */
    protected function itemStatusRank(string $status): int
    {
        return match ($status) {
            OnlineOrderItem::STATUS_PENDING => 0,
            OnlineOrderItem::STATUS_TRANSFER_REQUESTED => 1,
            OnlineOrderItem::STATUS_TRANSFER_DISPATCHED => 2,
            OnlineOrderItem::STATUS_RECEIVED_AT_ONLINE => 3,
            OnlineOrderItem::STATUS_COURIER_DISPATCHED => 4,
            OnlineOrderItem::STATUS_DELIVERED => 5,
            OnlineOrderItem::STATUS_RETURNED, OnlineOrderItem::STATUS_REFUNDED => 6,
            default => 99, // unknown status — never move (defensive)
        };
    }

    /** One-way rank of the order status lifecycle (docs/03 §3.8 order). */
    protected function orderStatusRank(string $status): int
    {
        return match ($status) {
            OnlineOrder::STATUS_PENDING_CONFIRMATION => 0,
            OnlineOrder::STATUS_CONFIRMED => 1,
            OnlineOrder::STATUS_TRANSFERS_PENDING => 2,
            OnlineOrder::STATUS_TRANSFERS_DISPATCHED => 3,
            OnlineOrder::STATUS_TRANSFERS_RECEIVED => 4,
            OnlineOrder::STATUS_COURIER_DISPATCHED => 5,
            OnlineOrder::STATUS_DELIVERED => 6,
            OnlineOrder::STATUS_RETURNED,
            OnlineOrder::STATUS_REFUND_PENDING,
            OnlineOrder::STATUS_CANCELLED => 7,
            default => 99,
        };
    }

    /**
     * THE READY-FOR-DISPATCH GATE (deliverable 1): the order reaches
     * `transfers_received` exactly when EVERY item is `received_at_online`
     * (or a beyond state — courier_dispatched/delivered imply arrival).
     * Any item below — a pending transfer, an in-transit garment, a
     * shortage-flagged (missing) item — keeps the order at its derived
     * lower state, so a shorted order can NEVER become dispatchable.
     *
     * One-way + no-op: writes only a FORWARD move within the sync band,
     * and nothing at all when the mirror already agrees (idempotency).
     */
    protected function refreshOrderStatusFromItems(OnlineOrder $order): void
    {
        $statuses = $order->items()->pluck('status');

        $receivedPlus = [
            OnlineOrderItem::STATUS_RECEIVED_AT_ONLINE,
            OnlineOrderItem::STATUS_COURIER_DISPATCHED,
            OnlineOrderItem::STATUS_DELIVERED,
        ];

        $dispatchedPlus = array_merge([OnlineOrderItem::STATUS_TRANSFER_DISPATCHED], $receivedPlus);

        $derived = $statuses->isNotEmpty() && $statuses->every(fn ($status) => in_array($status, $receivedPlus, true))
            ? OnlineOrder::STATUS_TRANSFERS_RECEIVED
            : ($statuses->isNotEmpty() && $statuses->every(fn ($status) => in_array($status, $dispatchedPlus, true))
                ? OnlineOrder::STATUS_TRANSFERS_DISPATCHED
                : OnlineOrder::STATUS_TRANSFERS_PENDING);

        if ($derived === $order->status) {
            return; // mirror already agrees — the idempotent no-op
        }

        if ($this->orderStatusRank($derived) <= $this->orderStatusRank($order->status)) {
            return; // never backward, never out of the band (the guard above)
        }

        $order->update(['status' => $derived]);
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
            // transfers_dispatched is deliberately ABSENT from this match:
            // since Session 4.5 it is cancellable when nothing is in flight
            // (the shortage-order resolution path), and genuinely in-transit
            // / received garments are rejected by the named-item check below
            // — a state-level message would misdescribe a shortage order.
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
     * Session 4.5 SHORTAGE EXCEPTION (docs/17 §3.6 decision 9 + §4.5): a
     * transfer that settled in `discrepancy` because its garment went
     * MISSING at online receiving (WF-7) does NOT block. The garment is
     * neither in transit nor reserved (it was flagged `missing` through
     * the sanctioned movement path), and "cancel the order" is the
     * documented resolution path for a shortage order — blocking it would
     * leave the order permanently stuck. The missing item contributes
     * NOTHING to release (it is excluded from the cancellable set below);
     * it just keeps its trail under the cancelled order. A discrepancy
     * transfer whose garment is NOT `missing` is a data anomaly and still
     * blocks defensively.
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

            // SHORTAGE EXCEPTION — first (it overrides the item-status
            // check below: the shorted item's own status stays
            // `transfer_dispatched` by design).
            if ($transfer->status === TransferRequest::STATUS_DISCREPANCY
                && $this->isShortageMissingGarment($item, $transfer)) {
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
     * True when the item's garment did NOT arrive at the online channel —
     * the WF-7 shortage case (the garment was flagged `missing` through
     * InventoryMovementService::record() during the discrepancy receive).
     * The transfer item's `received` flag is the authoritative arrival
     * record; the garment's live status is the authoritative physical
     * truth — both must agree on "missing" before cancellation may
     * proceed past this item.
     */
    protected function isShortageMissingGarment(OnlineOrderItem $item, TransferRequest $transfer): bool
    {
        if ($item->garment_id === null) {
            return false;
        }

        $arrived = $transfer->items()
            ->where('garment_id', $item->garment_id)
            ->where('received', true)
            ->exists();

        if ($arrived) {
            return false;
        }

        $status = Garment::whereKey($item->garment_id)->value('current_status');

        return $status === Garment::STATUS_MISSING;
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
            // Session 7.2 (docs/25 §3.7 decision 16 — WF-18 step 4): when
            // the product's candidate garments exist but are frozen by a
            // stock count, the pre-selection's refusal NAMES the freeze
            // instead of the generic "no available garment" (failure path
            // only — one extra query, zero cost on the happy path).
            $frozen = Garment::query()
                ->where('product_id', $item->product_id)
                ->when($item->product_size_id !== null, fn ($query) => $query->where('product_size_id', $item->product_size_id))
                ->where('current_status', Garment::STATUS_FROZEN)
                ->whereNotNull('current_branch_id')
                ->where('current_branch_id', '!=', $onlineBranch->id)
                ->whereNotIn('id', $claimedGarmentIds)
                ->orderBy('current_branch_id')
                ->orderByDesc('id')
                ->first();

            if ($frozen !== null) {
                return __('Item :index (:product): garment :barcode at branch :branch is frozen for stock count — confirmation is blocked until the count is released.', [
                    'index' => $index,
                    'product' => $label,
                    'barcode' => $frozen->barcode,
                    'branch' => $frozen->currentBranch?->code ?? ('#'.$frozen->current_branch_id),
                ]);
            }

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
            // Session 7.2 (docs/25 §3.7 decision 16 — WF-18 step 4): when
            // the branch's stock of the product/size exists but is frozen
            // by a stock count, the creation form's refusal NAMES the
            // freeze (failure path only — zero cost on the happy path).
            $frozen = Garment::query()
                ->where('product_id', $product->id)
                ->when($sizeId !== null, fn ($query) => $query->where('product_size_id', $sizeId))
                ->where('current_status', Garment::STATUS_FROZEN)
                ->where('current_branch_id', $branchId)
                ->orderByDesc('id')
                ->first();

            if ($frozen !== null) {
                throw ValidationException::withMessages([
                    'items' => __('Item :index (:product): garment :barcode at the selected source branch :code is frozen for stock count — online order confirmation is blocked until the count is released.', [
                        'index' => $index + 1,
                        'product' => $product->code.($size !== null ? ' / '.$size->size_label : ''),
                        'barcode' => $frozen->barcode,
                        'code' => $branch->code,
                    ]),
                ]);
            }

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
