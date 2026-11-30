<?php

namespace App\Modules\Online\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Identity\Models\User;
use App\Modules\Online\Models\OnlineOrder;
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
 *   advance_received ──▶ refunded | partially_refunded          Phase 5 ONLY — NOT implemented;
 *                                                               attempts rejected with the
 *
 *                                                               @deferred(Phase 5) pointer.
 *   cod_settled — TERMINAL.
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
 * AUDIT (rule 9): `online.payment.record` (recordAdvance) and
 * `online.payment.cod_pending` (markCodPending), category 'online',
 * reference the order, explicit actor attribution. The reference is
 * stored as-is — it is STAFF-ENTERED (bKash/Nagad TrxID, bank slip
 * number), not gateway-sensitive material (docs/17 §4.7 deliverable 1).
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
     * statuses carry the @deferred(Phase 5) pointer (the refund workflow
     * that would legally produce those states does not exist yet — when
     * it lands it MUST be implemented through this service so the map
     * stays the single authority).
     *
     * @throws ValidationException
     */
    protected function throwIllegalAdvanceTransition(OnlineOrder $order): never
    {
        $status = $order->payment_status;

        $pointer = match ($status) {
            OnlineOrder::PAYMENT_STATUS_REFUNDED,
            OnlineOrder::PAYMENT_STATUS_PARTIALLY_REFUNDED => __(' Refund transitions are the Phase 5 returns workflow (not implemented yet).'),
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
}
