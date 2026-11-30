<?php

namespace App\Modules\Online\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Identity\Models\User;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Sales\Models\PaymentMethod;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * OnlinePaymentService — the payment-status lifecycle (Session 4.7),
 * INDEPENDENT of the order-status lifecycle (the explicit roadmap task:
 * docs/11 Phase 4 task 4; docs/17 §4.7).
 *
 * THE TRANSITION MAP (the only legal payment-status paths — every other
 * transition is structurally impossible through this service and rejected
 * with the CURRENT status named):
 *
 *   unpaid ──(advance order, full amount)──▶ advance_received   recordAdvance() — 4.7
 *   unpaid ──(cod order, at confirmation)─▶ cod_pending         markCodPending() — 4.7 (Appendix B-3)
 *   cod_pending ──(courier settlement, WF-16)──▶ cod_settled    Session 4.8 (NOT here yet)
 *   advance_received ──▶ refunded | partially_refunded          recordRefund() — 5.6 (WF-11:
 *   cod_settled ──▶ refunded | partially_refunded               the returns workflow; COD
 *                                                               refunds ONLY after the
 *                                                               settlement landed —
 *                                                               §3.7 decision 5, ADR-026)
 *   partially_refunded ──▶ refunded | partially_refunded        recordRefund() — 5.6 (the
 *                                                               subsequent partial
 *                                                               refunds decision 13's
 *                                                               across-visits returns
 *                                                               need; the evidence
 *                                                               columns carry the
 *                                                               LATEST refund's rail
 *                                                               facts, refund_amount
 *                                                               the CUMULATIVE total)
 *
 * The refund edges are reachable ONLY through recordRefund() — there is
 * NO direct payment_status write anywhere else (the map is the single
 * authority; the 4.7 mandate). The transition fires only when the ORDER
 * ITEMS say so: the target is DERIVED from the item statuses (every item
 * `refunded` → refunded; otherwise partially_refunded — decision 13's
 * derivation), never hand-set by a caller.
 *
 * COD TIMING GATE (§3.7 decision 5, ADR-026): a COD order's refund edges
 * exist only from `cod_settled` — before settlement the money is with the
 * courier and a refund would spend money that never landed. The returns
 * workflow holds an approved COD return (refund_status = approved) until
 * the settlement lands, then completes it through recordRefund.
 *
 * INDEPENDENCE MATRIX (tested pairwise, both directions): payment status
 * NEVER auto-derives from order status and vice versa — dispatch (4.6)
 * leaves payment untouched, delivery (4.6) leaves payment untouched, and
 * a payment recording here NEVER moves the order status. The two
 * documented gates where the lifecycles TOUCH (but never derive each
 * other) are: (a) the dispatch payment precondition (4.6 — advance
 * orders dispatch only from advance_received; COD from cod_pending or
 * legacy unpaid), and (b) the cod_pending ESTABLISHMENT at confirmation
 * (Appendix B-3 — the payment lifecycle starts as early as the data
 * allows; it is an explicit payment-service action inside the confirm
 * transaction, not a derivation from the status itself). Advance orders'
 * payment status is NEVER touched by confirmation — they stay unpaid
 * until a staff member records the money here.
 *
 * IDEMPOTENCY / DOUBLE-SUBMIT SAFETY (docs/18 §3.1 — the Phase 4
 * equivalent of callback idempotency, docs/16 §R5 item 3):
 *   1. Row lock — recordAdvance() takes lockForUpdate on the order row;
 *      concurrent double-clicks serialize (two-connection proof in
 *      tests/Concurrency/OnlineOrderConcurrencyTest.php).
 *   2. State machine — a second recording is rejected naming the current
 *      status with ZERO side effects (no write, no audit).
 *   3. DB backstop — the reference IS the idempotency key:
 *      `online_orders_advance_reference_unique` (partial unique index,
 *      migration 000073) rejects a reference recorded twice across the
 *      WHOLE table — the same-order replay is caught by the state guard
 *      first (clean ValidationException), the cross-order double-
 *      application (invisible to any per-order guard) by the index. The
 *      evidence-completeness CHECK (`online_orders_advance_payment_check`)
 *      makes a half-written payment structurally uncommittable.
 *      (Rule-2 realization note: the plan's "partial unique index on the
 *      order" phrasing assumed a separate payments table; the binding
 *      requirement from docs/16 §R5 item 3 — "unique constraint or
 *      idempotency key on the callback reference" — is delivered by the
 *      reference index. Documented in docs/17 §4.7, same commit.)
 *   4. Audit — every REAL transition writes one `online.payment.record`
 *      audit row inside the transaction (atomic with the business write;
 *      a rolled-back recording leaves no audit row).
 *
 * THE NAMED REPLAY TEST (roadmap exit criterion "payment callback replay
 * test green", adapted to manual recording per docs/18 §3.1): identical
 * recording fired twice → the second is rejected, exactly one state
 * change, one audit row — OnlinePaymentTest.
 *
 * FUTURE GATEWAY WEBHOOK EXTENSION POINT (docs/17 Appendix B-4, contract
 * recorded at the gate in docs/18 §3.2): when a gateway is introduced,
 * add `handleGatewayCallback(reference, idempotencyKey)` HERE — behind
 * THIS state machine, with a gateway-reference unique index — and never
 * deduct stock in it (stock changes only via the dispatch state machine,
 * WF-9). The recording primitive below is deliberately built so that
 * extension is additive, not a rewrite.
 *
 * AUDIT (rule 9): `online.payment.record` (recordAdvance),
 * `online.payment.cod_pending` (markCodPending) and
 * `online.payment.refund` (recordRefund — 5.6), category 'online',
 * reference the order, explicit actor attribution. The reference is
 * stored as-is — it is STAFF-ENTERED (bKash/Nagad TrxID, bank slip
 * number), not gateway-sensitive material (docs/17 §4.7 deliverable 1).
 *
 * REFUND IDEMPOTENCY (migration 000074, mirroring the advance backstops):
 *   1. Row lock — recordRefund() takes lockForUpdate on the order row and
 *      re-verifies the map INSIDE the lock (the return-completion callers
 *      hold the same lock — the nested call is a no-op re-read).
 *   2. State machine — an illegal from-state is rejected naming the
 *      current status with ZERO side effects.
 *   3. DB backstops — `online_orders_refund_evidence_check` makes a
 *      half-written refund (status flipped without its evidence triple)
 *      structurally uncommittable; `online_orders_refund_reference_unique`
 *      (partial unique on (refund_method, refund_reference)) rejects a
 *      reference re-used across the WHOLE table — one money movement is
 *      refunded once, the outbound mirror of the advance index.
 *   4. Audit — every REAL refund transition writes one
 *      `online.payment.refund` row inside the transaction. NO new domain
 *      event (the plan names none; the durable fact = the audit row + the
 *      cash ledger — the 4.7 pattern).
 */
class OnlinePaymentService
{
    /**
     * The advance payment channels (docs/17 §4.7 deliverable 2 — the
     * method dropdown: bKash / Nagad / bank). Stored lowercase; the UI
     * renders the display labels.
     */
    public const ADVANCE_PAYMENT_METHODS = ['bkash', 'nagad', 'bank'];

    /**
     * Human-readable labels for the advance payment channels.
     *
     * @return array<string, string>
     */
    public static function advancePaymentMethodLabels(): array
    {
        return [
            'bkash' => __('bKash'),
            'nagad' => __('Nagad'),
            'bank' => __('Bank transfer'),
        ];
    }

    /**
     * Record the FULL advance payment on an advance order (WF-8: the
     * customer paid via bKash/Nagad/bank; staff record the money).
     *
     * LEGAL ONLY: payment_method = 'advance' AND payment_status = 'unpaid'
     * (any order status — the payment lifecycle is independent of the
     * order lifecycle). The recorded amount is ALWAYS the full total
     * (docs/01 rule 22 — full advance only; the amount was fixed at
     * creation, where a partial advance was already rejected): this
     * method deliberately takes NO amount parameter, so a partial record
     * is not expressible through the service at all. It stores the
     * evidence triple (method / reference / received-at) and moves
     * payment_status → advance_received.
     *
     * DOUBLE-SUBMIT SAFETY (see class docblock): order-row lock →
     * re-verify under the lock → named rejection with zero side effects;
     * the reference unique index is the DB backstop for cross-order
     * double-application.
     *
     * @param  string  $method  bkash|nagad|bank (trimmed, case-insensitive)
     * @param  string  $reference  the staff-entered money-movement reference
     *                             (TrxID / slip number) — mandatory, ≤ 100 chars,
     *                             globally unique per method (DB-enforced)
     *
     * @throws AuthorizationException when the actor lacks the policy
     *                                recordPayment grant (the docs/17 §3.5
     *                                "Record advance payment" row:
     *                                online_team / online_supervisor /
     *                                main_branch_admin)
     * @throws ValidationException on any state/validation failure — always
     *                             with zero side effects, the current
     *                             status named
     */
    public function recordAdvance(OnlineOrder $order, User $actor, string $method, string $reference): OnlineOrder
    {
        // Authorization at the composite level (docs/17 §3.5): the policy
        // owns the token; every state rule below is re-verified under the
        // order row lock — the policy never decides state on possibly-
        // stale in-memory data (the 4.3 TOCTOU split, kept uniform).
        if (! $actor->can('recordPayment', $order)) {
            throw new AuthorizationException(__('You do not have permission to record online order payments.'));
        }

        // Fast validations before any lock — clear errors, zero side
        // effects (the authoritative state re-check runs under the lock).
        $method = mb_strtolower(trim($method));
        $reference = trim($reference);

        if ($method === '' || ! in_array($method, self::ADVANCE_PAYMENT_METHODS, true)) {
            throw ValidationException::withMessages([
                'method' => __('The advance payment method must be one of: :methods.', [
                    'methods' => implode(', ', array_map(fn (string $m) => self::advancePaymentMethodLabels()[$m], self::ADVANCE_PAYMENT_METHODS)),
                ]),
            ]);
        }

        if ($reference === '') {
            throw ValidationException::withMessages([
                'reference' => __('The payment reference is mandatory (the bKash/Nagad TrxID or bank slip number).'),
            ]);
        }

        if (mb_strlen($reference) > 100) {
            throw ValidationException::withMessages([
                'reference' => __('The payment reference must be 100 characters or fewer.'),
            ]);
        }

        if ($order->payment_method !== OnlineOrder::PAYMENT_METHOD_ADVANCE) {
            throw ValidationException::withMessages([
                'payment_method' => __('Advance payments can only be recorded on advance orders — this order is a :method order.', [
                    'method' => $order->payment_method === OnlineOrder::PAYMENT_METHOD_COD ? 'COD' : ($order->payment_method ?? 'method-less'),
                ]),
            ]);
        }

        if ($order->payment_status !== OnlineOrder::PAYMENT_STATUS_UNPAID) {
            $this->throwIllegalAdvanceTransition($order);
        }

        // Cross-order reference check — the clean named error for the
        // realistic double-application mistake. The DB index (migration
        // 000073) is the raced-window backstop behind this read.
        $duplicate = OnlineOrder::where('advance_payment_method', $method)
            ->where('advance_payment_reference', $reference)
            ->whereKeyNot($order->getKey())
            ->first();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'reference' => __('This payment reference was already recorded on order :number — one money movement can only be recorded once.', [
                    'number' => $duplicate->order_number,
                ]),
            ]);
        }

        $order = DB::transaction(function () use ($order, $actor, $method, $reference) {
            // Lock the ORDER row (the serialization point against a
            // concurrent recording/cancellation/dispatch) and re-verify
            // EVERY state rule INSIDE the lock — the double-submit replay
            // is rejected HERE with zero side effects.
            $order = OnlineOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($order->payment_method !== OnlineOrder::PAYMENT_METHOD_ADVANCE) {
                throw ValidationException::withMessages([
                    'payment_method' => __('Advance payments can only be recorded on advance orders — this order is a :method order.', [
                        'method' => $order->payment_method === OnlineOrder::PAYMENT_METHOD_COD ? 'COD' : ($order->payment_method ?? 'method-less'),
                    ]),
                ]);
            }

            if ($order->payment_status !== OnlineOrder::PAYMENT_STATUS_UNPAID) {
                $this->throwIllegalAdvanceTransition($order);
            }

            $previousStatus = $order->payment_status;

            // Full amount recorded automatically: advance_amount was fixed
            // to the total at creation (rule 22) and is NEVER altered here
            // — the recording stores the EVIDENCE and flips the status.
            $order->update([
                'payment_status' => OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED,
                'advance_payment_method' => $method,
                'advance_payment_reference' => $reference,
                'advance_received_at' => now(),
            ]);

            // Explicit action audit INSIDE the transaction — atomic with
            // the business write (a rolled-back recording leaves no audit
            // row; Phase 3 convention). The spec's audit action name
            // (docs/17 §4.7 deliverable 1) is `online.payment.record` —
            // a payment-lifecycle action, deliberately distinct from the
            // model trait's `online_order.update`.
            event(new AuditableEvent('online.payment.record', [
                'category' => 'online',
                'reference_type' => 'online_order',
                'reference_id' => $order->id,
                'previous_values' => ['payment_status' => $previousStatus],
                'new_values' => [
                    'payment_status' => OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED,
                    // Full advance only (rule 22) — the amount is the
                    // order total by construction, restated for the audit.
                    'advance_amount' => (float) $order->advance_amount,
                    'advance_payment_method' => $method,
                    // Staff-entered reference, stored as-is (not gateway-
                    // sensitive — docs/17 §4.7).
                    'advance_payment_reference' => $reference,
                ],
                'user_id' => $actor->id,
            ]));

            return $order;
        });

        // NOTE: no domain event — the plan names none for payment
        // recording (nothing subscribes in Phase 4); the audit row above
        // is the durable fact. The future webhook contract (Appendix B-4)
        // rides on this same transaction.

        return $order;
    }

    /**
     * Establish `cod_pending` for a COD order — Appendix B-3's decision:
     * AT CONFIRMATION (not dispatch), so the 4.6 dispatch precondition is
     * checkable early and the payment lifecycle starts as early as the
     * data allows.
     *
     * Called from OnlineOrderService::confirmOrder() INSIDE its
     * transaction (the order row is already locked there; the nested
     * DB::transaction is a savepoint — the write and its audit roll back
     * with the whole confirmation if anything fails). Also safely callable
     * standalone (it takes its own lock + transaction).
     *
     * NOT a user-facing action: no policy gate, no route — the confirming
     * actor's authorization happened at the confirm level (ADR-021's
     * composite-action pattern, the same shape as the per-item transfer
     * creation). Idempotent by design: an order already `cod_pending`
     * returns untouched (no write, no audit) — re-delivered confirm
     * events / self-heal re-runs are no-ops.
     *
     * @param  User|null  $actor  the confirming staff member (audit
     *                            attribution); null only for system-run
     *                            maintenance paths
     *
     * @throws ValidationException when the order is not a COD order, or
     *                             its payment status is past the
     *                             unpaid → cod_pending edge (the current
     *                             status named)
     */
    public function markCodPending(OnlineOrder $order, ?User $actor = null): OnlineOrder
    {
        if ($order->payment_method !== OnlineOrder::PAYMENT_METHOD_COD) {
            throw ValidationException::withMessages([
                'payment_method' => __('cod_pending can only be established on COD orders — this order is a :method order.', [
                    'method' => $order->payment_method === OnlineOrder::PAYMENT_METHOD_ADVANCE ? 'advance' : ($order->payment_method ?? 'method-less'),
                ]),
            ]);
        }

        if ($order->payment_status === OnlineOrder::PAYMENT_STATUS_COD_PENDING) {
            return $order; // idempotent no-op — already established
        }

        if ($order->payment_status !== OnlineOrder::PAYMENT_STATUS_UNPAID) {
            throw ValidationException::withMessages([
                'payment' => __('cod_pending can only be established from unpaid — current payment status: :status.', [
                    'status' => $order->paymentStatusLabel(),
                ]),
            ]);
        }

        $order = DB::transaction(function () use ($order, $actor) {
            // Lock the order row (a no-op re-lock when called inside the
            // confirm transaction — same session already holds it) and
            // re-verify INSIDE the lock.
            $order = OnlineOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            if ($order->payment_method !== OnlineOrder::PAYMENT_METHOD_COD) {
                throw ValidationException::withMessages([
                    'payment_method' => __('cod_pending can only be established on COD orders — this order is a :method order.', [
                        'method' => $order->payment_method === OnlineOrder::PAYMENT_METHOD_ADVANCE ? 'advance' : ($order->payment_method ?? 'method-less'),
                    ]),
                ]);
            }

            if ($order->payment_status === OnlineOrder::PAYMENT_STATUS_COD_PENDING) {
                return $order; // raced duplicate — idempotent no-op
            }

            if ($order->payment_status !== OnlineOrder::PAYMENT_STATUS_UNPAID) {
                throw ValidationException::withMessages([
                    'payment' => __('cod_pending can only be established from unpaid — current payment status: :status.', [
                        'status' => $order->paymentStatusLabel(),
                    ]),
                ]);
            }

            $previousStatus = $order->payment_status;

            $order->update(['payment_status' => OnlineOrder::PAYMENT_STATUS_COD_PENDING]);

            event(new AuditableEvent('online.payment.cod_pending', [
                'category' => 'online',
                'reference_type' => 'online_order',
                'reference_id' => $order->id,
                'previous_values' => ['payment_status' => $previousStatus],
                'new_values' => ['payment_status' => OnlineOrder::PAYMENT_STATUS_COD_PENDING],
                'user_id' => $actor?->id,
            ]));

            return $order;
        });

        return $order;
    }

    /**
     * The named rejection for recording on an advance order that is no
     * longer unpaid — the transition map made explicit (docs/17 §4.7
     * deliverable 1): the current status is ALWAYS named; refund-family
     * statuses point at recordRefund (the WF-11 returns workflow — the
     * refund edges are implemented there THROUGH this service so the map
     * stays the single authority).
     *
     * @throws ValidationException
     */
    protected function throwIllegalAdvanceTransition(OnlineOrder $order): never
    {
        $status = $order->payment_status;

        $pointer = match ($status) {
            OnlineOrder::PAYMENT_STATUS_REFUNDED,
            OnlineOrder::PAYMENT_STATUS_PARTIALLY_REFUNDED => __(' Refund transitions run through recordRefund (the WF-11 returns workflow).'),
            OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED => __(' The advance was already recorded — recording is single-shot.'),
            default => '',
        };

        throw ValidationException::withMessages([
            'payment' => __('This order is already past the unpaid state — current payment status: :status. Recording is only legal from unpaid (unpaid → advance_received).:pointer', [
                'status' => $order->paymentStatusLabel(),
                'pointer' => $pointer,
            ]),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | The refund edges (Session 5.6 — WF-11; the map's pre-declared exits)
    |--------------------------------------------------------------------------
    */

    /**
     * Record a refund on an online order — THE payment-status authority for
     * the refund exits (Session 5.6, WF-11; docs/19 §Session 5.6
     * deliverable 1).
     *
     * THE MAP (updated in this commit — the docblock is the authority and
     * must describe reality):
     *
     *   advance_received   ──▶ refunded | partially_refunded   (advance orders)
     *   cod_settled        ──▶ refunded | partially_refunded   (COD orders — ONLY
     *                                                            after settlement,
     *                                                            §3.7 decision 5)
     *   partially_refunded ──▶ refunded | partially_refunded   (subsequent partial
     *                                                            refunds — decision 13's
     *                                                            across-visits returns)
     *
     * Every other from-state is rejected naming the current status with
     * ZERO side effects (no write, no audit). COD orders are refused from
     * cod_pending with the settlement pointer (the money is with the
     * courier — §3.7 decision 5 / ADR-026).
     *
     * THE TARGET IS DERIVED, never hand-set: the item statuses decide —
     * every item `refunded` → refunded; otherwise partially_refunded
     * (decision 13's derivation). The callers (the return completions) flip
     * the item statuses FIRST, then call this method inside the SAME
     * transaction — the derivation reads the just-committed-in-savepoint
     * item rows.
     *
     * THE AMOUNT IS DERIVED TOO (the 4.8 rule — client totals never
     * trusted): refund_amount = the SUM of the order's refunded items'
     * immutable final_price — the CUMULATIVE refunded total. The per-refund
     * amount history lives on the returns rows + the cash ledger + the
     * audit trail (append-only); the order's evidence columns carry the
     * LATEST refund's rail facts (method/reference/timestamp) beside the
     * cumulative amount — the same fast-read split the advance columns use
     * (docs/03 §3.8's evidence-on-the-order modeling).
     *
     * AUTHORIZATION (ADR-021's composite-action pattern, the markCodPending
     * convention): NOT a user-facing action — no policy gate, no route. The
     * callers own the authority (OnlineReturnService's completion flows
     * enforce the policy surface); this method owns the MAP. Direct status
     * writes are impossible: the evidence + status write happens HERE only.
     *
     * @param  string  $method  the refund rail (payment_methods.name —
     *                          cash/bkash/nagad/bank_transfer/card; invalid
     *                          or inactive named rejection)
     * @param  string|null  $reference  the rail's reference number —
     *                                  REQUIRED when the rail's
     *                                  requires_reference is true (the
     *                                  WF-10 step 5c rule, same rails)
     * @param  string|null  $amountReason  a free-text note naming WHY the
     *                                     amount (e.g. "Return RET-25-00001
     *                                     — 1 of 2 items") — carried on
     *                                     the audit row verbatim
     *
     * @throws ValidationException on every named failure — the transition
     *                             map (current status named), an invalid
     *                             rail, a missing reference — always with
     *                             zero side effects
     */
    public function recordRefund(OnlineOrder $order, User $actor, string $method, ?string $reference, ?string $amountReason = null): OnlineOrder
    {
        // ── Rail resolution (before the lock — named, zero-side-effect) ───
        $method = PaymentMethod::where('name', mb_strtolower(trim($method)))->first();

        if (! $method || ! $method->is_active) {
            throw ValidationException::withMessages([
                'refund_method' => __('Invalid refund method ":method".', [
                    'method' => $method->name ?? $method,
                ]),
            ]);
        }

        $reference = $reference !== null ? trim($reference) : null;

        if ($method->requiresReference() && ($reference === null || $reference === '')) {
            throw ValidationException::withMessages([
                'refund_reference' => __('Refund method :method requires a reference number.', [
                    'method' => $method->display_name,
                ]),
            ]);
        }

        if (mb_strlen((string) $reference) > 100) {
            throw ValidationException::withMessages([
                'refund_reference' => __('The refund reference must be 100 characters or fewer.'),
            ]);
        }

        $order = DB::transaction(function () use ($order, $actor, $method, $reference, $amountReason) {
            // Lock the ORDER row (the serialization point against a
            // concurrent settlement/refund/cancellation) and re-verify the
            // MAP INSIDE the lock — the stale-state replay is rejected HERE
            // with zero side effects.
            $order = OnlineOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            // THE MAP — the legal from-states, per payment method. The
            // COD gate (decision 5) is structural: cod_pending is not in
            // the COD from-set, so a refund BEFORE settlement is rejected
            // with the named courier pointer.
            $fromAdvance = [OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED, OnlineOrder::PAYMENT_STATUS_PARTIALLY_REFUNDED];
            $fromCod = [OnlineOrder::PAYMENT_STATUS_COD_SETTLED, OnlineOrder::PAYMENT_STATUS_PARTIALLY_REFUNDED];

            $legalFrom = $order->payment_method === OnlineOrder::PAYMENT_METHOD_COD ? $fromCod : $fromAdvance;

            if (! in_array($order->payment_status, $legalFrom, true)) {
                $this->throwIllegalRefundTransition($order);
            }

            // Cross-order reference check — the clean named error for the
            // realistic double-application mistake. The DB index (migration
            // 000074) is the raced-window backstop behind this read.
            if ($reference !== null && $reference !== '') {
                $duplicate = OnlineOrder::where('refund_method', $method->name)
                    ->where('refund_reference', $reference)
                    ->whereKeyNot($order->getKey())
                    ->first();

                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'refund_reference' => __('This refund reference was already recorded on order :number — one money movement can only be refunded once.', [
                            'number' => $duplicate->order_number,
                        ]),
                    ]);
                }
            }

            // THE DERIVATIONS (server-side — the 4.8 rule): the item
            // statuses decide the target; the refunded items' immutable
            // final_price sums the cumulative amount. Called by the return
            // completions AFTER they flipped the items — the derivation
            // reads their in-savepoint state.
            $itemStatuses = $order->items()->pluck('status');
            $allRefunded = $itemStatuses->isNotEmpty() && $itemStatuses->every(fn ($status) => $status === OnlineOrderItem::STATUS_REFUNDED);
            $anyRefunded = $itemStatuses->contains(fn ($status) => $status === OnlineOrderItem::STATUS_REFUNDED);

            if (! $anyRefunded) {
                // No refunded items = no money movement to record. The
                // authority records only transitions that actually happen
                // (a zero-amount refund never reaches the payment status).
                throw ValidationException::withMessages([
                    'payment' => __('No refunded items to record — the refund evidence follows the item facts (order :number has no refunded items).', [
                        'number' => $order->order_number,
                    ]),
                ]);
            }

            $target = $allRefunded
                ? OnlineOrder::PAYMENT_STATUS_REFUNDED
                : OnlineOrder::PAYMENT_STATUS_PARTIALLY_REFUNDED;

            $cumulativeAmount = (float) $order->items()
                ->where('status', OnlineOrderItem::STATUS_REFUNDED)
                ->sum('final_price');

            $previousStatus = $order->payment_status;

            $order->update([
                'payment_status' => $target,
                'refund_method' => $method->name,
                'refund_reference' => $reference,
                'refund_amount' => $cumulativeAmount,
                'refunded_at' => now(),
            ]);

            // Explicit action audit INSIDE the transaction — atomic with
            // the business write (a rolled-back refund leaves no audit
            // row; the Phase 3 convention). NO new domain event: the
            // durable fact = the audit row + the cash ledger (the 4.7
            // pattern, the plan names none).
            event(new AuditableEvent('online.payment.refund', [
                'category' => 'online',
                'reference_type' => 'online_order',
                'reference_id' => $order->id,
                'previous_values' => ['payment_status' => $previousStatus],
                'new_values' => [
                    'payment_status' => $target,
                    'refund_method' => $method->name,
                    'refund_reference' => $reference,
                    'refund_amount' => $cumulativeAmount,
                    'amount_reason' => $amountReason,
                ],
                'user_id' => $actor->id,
            ]));

            return $order;
        });

        return $order;
    }

    /**
     * The named rejection for a refund from an illegal from-state — the
     * transition map made explicit (the same discipline as
     * throwIllegalAdvanceTransition): the current status is ALWAYS named;
     * cod_pending carries the settlement pointer (the money is with the
     * courier — §3.7 decision 5 / ADR-026).
     *
     * @throws ValidationException
     */
    protected function throwIllegalRefundTransition(OnlineOrder $order): never
    {
        $status = $order->payment_status;

        $pointer = match ($status) {
            OnlineOrder::PAYMENT_STATUS_COD_PENDING => __(' COD refunds are payable only after the courier settlement (WF-16) — the money is with the courier until then.'),
            OnlineOrder::PAYMENT_STATUS_UNPAID => __(' The payment was never received — there is nothing to refund.'),
            OnlineOrder::PAYMENT_STATUS_REFUNDED => __(' The order is fully refunded — the payment status is terminal.'),
            default => '',
        };

        throw ValidationException::withMessages([
            'payment' => __('A refund is not legal from this payment status — current payment status: :status (legal from advance_received for advance orders, cod_settled for COD orders, partially_refunded for both).:pointer', [
                'status' => $order->paymentStatusLabel(),
                'pointer' => $pointer,
            ]),
        ]);
    }
}
