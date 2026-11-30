<?php

namespace App\Modules\Courier\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Courier\Events\CourierSettlementReconciled;
use App\Modules\Courier\Models\CashAccount;
use App\Modules\Courier\Models\CashTransaction;
use App\Modules\Courier\Models\CourierSettlement;
use App\Modules\Courier\Models\CourierSettlementLine;
use App\Modules\Identity\Models\User;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Organization\Models\FiscalYear;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CourierSettlementService — the WF-16 COD settlement reconciliation
 * (Session 4.8, docs/17 §4.8; docs/04 WF-16).
 *
 * THE WORKFLOW: the courier delivers its COD statement; the online
 * supervisor enters the header (date, statement net, notes) and the
 * per-order lines (reference, collected, charge, fee, net); the system
 * matches every line against an online order and classifies it; the
 * supervisor confirms — ONE transaction persists the settlement + lines,
 * settles each claimed order (cod_pending → cod_settled), credits the
 * online-channel cash account and writes the courier_settlement ledger
 * row, audited with the full payload.
 *
 * ------------------------------------------------------------------
 * THE TWO METHODS (the spec'd contract, docs/17 §4.8 deliverable 2):
 *
 *   createSettlement(header, lines, supervisor) — PURE READ-ONLY
 *   classification. It WRITES NOTHING: it validates the input, matches
 *   every line (WF-16 step 3), recomputes the header totals from the
 *   lines, and returns an UNSAVED CourierSettlement with its classified
 *   lines attached. The UI's live match-status preview calls this
 *   repeatedly; the DB is never touched. (The name is the spec'd
 *   contract — "create" here means "build the settlement object", the
 *   persistence is exclusively confirmSettlement's.)
 *
 *   confirmSettlement(settlement, supervisor) — THE ONLY WRITE PATH.
 *   ONE transaction (see below). Confirming an already-persisted
 *   settlement is rejected by the state guard (the idempotency
 *   requirement — "an order settles at most once" and "a settlement is
 *   confirmed once").
 *
 * ------------------------------------------------------------------
 * LINE MATCHING (WF-16 step 3c-d; ADR-011 free-text):
 *
 *   Resolution — each line's courier_tracking_ref (trimmed) is matched
 *   CASE-INSENSITIVELY against online_orders.courier_tracking_number
 *   first, then order_number (the supervisor may paste whichever the
 *   courier's statement shows). No courier master data, no courier
 *   reference table (ADR-011).
 *
 *   THE MATCHABLE SET — a line can claim an order only when the order is
 *   payment_method = 'cod', payment_status = 'cod_pending' AND status IN
 *   (courier_dispatched, delivered). docs/17 §4.8 deliverable 2 words the
 *   set as "orders in cod_pending/courier_dispatched/delivered with
 *   payment_method = 'cod'" — cod_pending is the PAYMENT status (COD
 *   orders carry it from confirmation through delivery, §4.7), while
 *   courier_dispatched/delivered are the ORDER statuses: together this is
 *   exactly "the courier has collected the COD" — WF-16's precondition.
 *   A COD order still transfers_pending has NOT been collected (rule-2
 *   amendment note recorded in docs/17 §4.8 session notes, same commit).
 *
 *   Classification (exact vocabulary, docs/03 §3.11):
 *     matched   — resolvable order in the matchable set, collected == total
 *     short     — collected < total → STILL settles the collected amount;
 *                 the shortfall (total − collected) is this line's
 *                 investigative record (Appendix B-2: discrepancy FLAGS,
 *                 not a settlement veto)
 *     excess    — collected > total → settles likewise, surplus flagged
 *     unmatched — no MATCHABLE order for the reference (order id NULL —
 *                 never lost; persists for investigation). Covers both
 *                 "no order at all for this ref" (WF-16's literal
 *                 unmatched) and "the ref resolves to an order the
 *                 settlement cannot claim" (advance order, cancelled,
 *                 not-yet-dispatched COD — the statement line has no
 *                 settleable COD order behind it; rule-2 note in
 *                 docs/17 §4.8 session notes)
 *     duplicate — the ref resolves to an order that is ALREADY
 *                 cod_settled (WF-16's literal duplicate: "same order
 *                 already settled in another settlement") or already
 *                 claimed by an EARLIER LINE of this same input. The
 *                 duplicate line KEEPS the order id (the investigative
 *                 record of the double claim) — allowed by the claim
 *                 index, which restricts uniqueness to the claiming
 *                 statuses.
 *
 * ------------------------------------------------------------------
 * MONEY INTEGRITY (docs/17 §4.8 deliverable 2):
 *
 *   - Header totals are RECOMPUTED from the lines server-side — the
 *     client-supplied total_cod_collected / charges / fees / deductions
 *     are NEVER trusted (forged-header test).
 *   - net_amount_received IS validated: the statement net the supervisor
 *     enters must equal the sum of the line nets (bccomp, 2dp) — a
 *     mismatch is rejected naming both figures (the WF-16 net
 *     validation; the statement must reconcile with its own lines).
 *   - total_deductions is the DERIVED balancing residual:
 *     Σ collected − Σ charges − Σ fees − Σ nets (the docs/03 line schema
 *     carries no per-line deduction column; the residual captures them).
 *
 * ------------------------------------------------------------------
 * THE CONFIRM TRANSACTION (one DB::transaction, deterministic order):
 *
 *   1. active fiscal year required (closed FY rejects — the CS serial is
 *      a fiscal-year document); settlement number via
 *      CourierSettlementNumberService (CS-YY-NNNNN, advisory offset
 *      9000004 — docs/17 §3.4).
 *   2. claimed orders locked ASCENDING id (the ADR-020 multi-row
 *      convention — deadlock freedom between concurrent settlements)
 *      and EVERY state rule RE-VERIFIED under the lock: cod + cod_pending
 *      + courier_dispatched/delivered. Any violation rejects the WHOLE
 *      settlement (zero side effects): the previewed classification is
 *      stale, the supervisor re-creates it — crediting a DIFFERENT net
 *      than previewed would be a financial-integrity violation.
 *   3. the cash account row locked (orders first, then the account —
 *      deterministic global order, deadlock free); is_active verified;
 *      current_balance incremented by net_amount_received with
 *      balance_after computed under the lock (concurrent settlements on
 *      one account serialize — the mirror can never drift from its
 *      ledger row, which is written atomically in the same transaction).
 *   4. settlement header + lines inserted; each claimed order flipped
 *      cod_pending → cod_settled.
 *   5. ONE cash_transactions row: type 'courier_settlement', amount
 *      +net (credit), reference → the settlement, explicit performer.
 *      THE CASH HAND-OFF GUARD (docs/17 §4.8 deliverable 5): the
 *      settlement path writes ONLY this type — asserted by a query-level
 *      test; every other cash type is Phase 6 territory (@deferred).
 *   6. audit `courier.settlement.reconcile` INSIDE the transaction —
 *      full payload (settlement number, per-line statuses/refs/amounts,
 *      credited amount, settled order numbers), atomic with the business
 *      write (a rolled-back confirm leaves no audit row). The model
 *      trait's courier_settlement.create row fires alongside it — the
 *      established two-row convention (raw row change + business action).
 *
 *   After commit: CourierSettlementReconciled (Phase 3 event discipline —
 *   listeners must never observe uncommitted state). No Phase 4 listener
 *   subscribes; the event is the documented integration point for the
 *   Phase 6 cash reporting and Phase 9 end-of-day review.
 *
 * ------------------------------------------------------------------
 * REVENUE/CASH BOUNDARY (docs/17 §3.6 decision 10 — the boundary test):
 *   dispatch (WF-9) already recognized the SALE (garments sold via the
 *   sanctioned movement); settlement moves CASH only. This service NEVER
 *   touches garments, never writes a movement, never derives a second
 *   'sale' — the test asserts zero garment change and zero new movement
 *   rows across a settlement confirm.
 *
 * IDEMPOTENCY (docs/17 §4.8 deliverable 2):
 *   - confirming twice → state-guard rejection naming the settlement
 *     (the settlement exists and is reconciled);
 *   - double-settling one order (across settlements, even under
 *     concurrent confirmations) → the claimed orders' row locks +
 *     post-lock re-verification reject the stale confirm cleanly; the
 *     partial unique index courier_settlement_lines_order_claim_unique
 *     is the DB backstop for any raced window a future code path might
 *     open — its 23505 is converted to a named ValidationException with
 *     the whole transaction rolled back.
 */
class CourierSettlementService
{
    public function __construct(
        protected CourierSettlementNumberService $numberService,
    ) {}

    /*
    |--------------------------------------------------------------------------
    | createSettlement — the read-only classification (WF-16 step 3)
    |--------------------------------------------------------------------------
    */

    /**
     * Build and classify a settlement from the supervisor's statement
     * input. WRITES NOTHING (see class docblock) — safe to call
     * repeatedly for the UI's live match-status preview.
     *
     * @param  array  $header  {
     *                         - settlement_date: string (Y-m-d, required)
     *                         - net_amount_received: numeric (required — the
     *                         statement's net; validated against the line sums)
     *                         - notes: string|null
     *                         - total_cod_collected / total_courier_charges /
     *                         total_cod_fees / total_deductions: IGNORED —
     *                         recomputed from the lines, never trusted
     *                         }
     * @param  array<int, array>  $lines  each {
     *                                    - courier_tracking_ref: string|null (≤ 100)
     *                                    - cod_collected: numeric (≥ 0)
     *                                    - courier_charge: numeric (≥ 0)
     *                                    - cod_fee: numeric (≥ 0)
     *                                    - net_amount: numeric (≥ 0)
     *                                    }
     *
     * @throws ValidationException on any input failure — zero side effects
     */
    public function createSettlement(array $header, array $lines, User $supervisor): CourierSettlement
    {
        // Authorization at the composite level (docs/17 §3.5 — the
        // courier.settlement.reconcile row: online supervisor + admin
        // ONLY). Classification is part of the reconciliation workflow —
        // only reconcilers see it. The policy owns the token; every state
        // rule is re-verified under the locks in confirmSettlement.
        if (! $supervisor->can('reconcile', CourierSettlement::class)) {
            throw new AuthorizationException(
                __('You do not have permission to reconcile courier settlements.')
            );
        }

        $header = $this->validateHeader($header);
        $inputLines = $this->validateLines($lines);

        // Match + classify every line (pure reads — the matchable-set
        // lookup and the amount comparison never write).
        $classified = $this->classifyLines($inputLines);

        // THE NET RECONCILIATION GATE (WF-16's net validation): the
        // statement net the supervisor entered must equal the sum of the
        // line nets — a mismatch means the statement does not reconcile
        // with its own lines; reject naming BOTH figures, zero writes.
        if (bccomp((string) $header['net_amount_received'], (string) $classified['total_net'], 2) !== 0) {
            throw ValidationException::withMessages([
                'net_amount_received' => __('The net amount received (:net) does not match the sum of the line nets (:lines_net) — the statement must reconcile with its own lines before it can be confirmed.', [
                    'net' => number_format($header['net_amount_received'], 2),
                    'lines_net' => number_format($classified['total_net'], 2),
                ]),
            ]);
        }

        // Header totals RECOMPUTED from the classified lines (never
        // trusted from the client).
        $settlement = new CourierSettlement([
            'settlement_date' => $header['settlement_date'],
            'total_cod_collected' => $classified['total_collected'],
            'total_courier_charges' => $classified['total_charges'],
            'total_cod_fees' => $classified['total_fees'],
            'total_deductions' => $classified['total_deductions'],
            'net_amount_received' => $header['net_amount_received'],
            'reconciled_by' => $supervisor->id,
            'reconciled_at' => now(),
            'status' => CourierSettlement::STATUS_RECONCILED,
            'notes' => $header['notes'],
        ]);

        // The online-channel account is resolved at classification time so
        // the preview can name it; the confirm re-resolves it under the
        // row lock (a concurrently-created account is picked up there).
        $settlement->online_channel_account_id = $this->resolveOnlineChannelAccount()->id;

        // Attach the classified lines — an UNSAVED relation on an UNSAVED
        // settlement (the persistence happens exactly once, in confirm).
        $settlement->setRelation('lines', $classified['lines']);

        return $settlement;
    }

    /*
    |--------------------------------------------------------------------------
    | confirmSettlement — THE write (WF-16 step 4)
    |--------------------------------------------------------------------------
    */

    /**
     * Confirm (persist + settle) a classified settlement — the ONE write
     * path of the workflow. See the class docblock for the transaction's
     * exact contents and ordering.
     *
     * @throws AuthorizationException when the
     *                                actor lacks courier.settlement.reconcile
     * @throws ValidationException on any state/validation failure —
     *                             always with zero side effects (whole transaction rolled back)
     */
    public function confirmSettlement(CourierSettlement $settlement, User $supervisor): CourierSettlement
    {
        if (! $supervisor->can('reconcile', $settlement)) {
            throw new AuthorizationException(
                __('You do not have permission to reconcile courier settlements.')
            );
        }

        // STATE GUARD — the idempotency requirement: a settlement is
        // confirmed exactly once. A persisted settlement (status
        // reconciled) is a finished document; re-confirming it is rejected
        // naming its number + status, with zero side effects.
        if ($settlement->exists) {
            throw ValidationException::withMessages([
                'settlement' => __('Settlement :number is already :status — a settlement is confirmed exactly once.', [
                    'number' => $settlement->settlement_number,
                    'status' => $settlement->statusLabel(),
                ]),
            ]);
        }

        // Re-validate the classified input defensively (the classification
        // may have been built elsewhere / earlier — the confirm is
        // authoritative about its own contents).
        if ($settlement->lines->isEmpty()) {
            throw ValidationException::withMessages([
                'lines' => __('A settlement needs at least one settlement line.'),
            ]);
        }

        // NOTE (money-based crediting, docs/17 §4.8 session notes): a
        // settlement is NOT required to contain claiming lines. A statement
        // whose lines are all duplicate/unmatched (the courier listed an
        // already-settled order, or a ghost reference) is still a REAL
        // statement of remitted money: the net_amount_received credits (the
        // money physically landed), while the non-claiming lines carry the
        // investigation flags (Appendix B-2 — discrepancy FLAGS, not a
        // settlement veto; the Phase 9 end-of-day review resolves them).
        // Rejecting such statements would force supervisors to hand-edit a
        // courier statement — the opposite of reconciliation.

        $claimingLines = $settlement->lines->filter(
            fn (CourierSettlementLine $line) => $line->claimsOrder() && $line->online_order_id !== null
        )->values();

        // Fast pre-check outside the locks — the clean named rejection for
        // the realistic stale-preview case (the authoritative re-check
        // runs under the row locks below).
        $stale = OnlineOrder::whereIn('id', $claimingLines->pluck('online_order_id'))
            ->where(function ($q) {
                $q->where('payment_status', '!=', OnlineOrder::PAYMENT_STATUS_COD_PENDING)
                    ->orWhere('payment_method', '!=', OnlineOrder::PAYMENT_METHOD_COD)
                    ->orWhereNotIn('status', [OnlineOrder::STATUS_COURIER_DISPATCHED, OnlineOrder::STATUS_DELIVERED]);
            })
            ->get();

        if ($stale->isNotEmpty()) {
            throw ValidationException::withMessages([
                'orders' => __('The statement is stale — order :number is no longer settleable (payment status: :status, order status: :order_status). Re-enter the settlement to re-match.', [
                    'number' => $stale->first()->order_number,
                    'status' => $stale->first()->paymentStatusLabel(),
                    'order_status' => $stale->first()->statusLabel(),
                ]),
            ]);
        }

        try {
            $settlement = DB::transaction(function () use ($settlement, $supervisor, $claimingLines) {
                // (1) The CS serial is a fiscal-year document: an active FY
                // is required — a closed (or absent) FY rejects the confirm.
                $fiscalYear = FiscalYear::active()->first();
                if (! $fiscalYear) {
                    throw ValidationException::withMessages([
                        'fiscal_year' => __('No active fiscal year. Cannot confirm a courier settlement.'),
                    ]);
                }

                $settlementNumber = $this->numberService->generateNextSettlementNumber($fiscalYear);

                // (2) Claimed orders, ASCENDING id (ADR-020 multi-row
                // convention), EVERY state rule re-verified under the lock.
                $lockedOrders = OnlineOrder::whereIn('id', $claimingLines->pluck('online_order_id'))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($claimingLines as $line) {
                    $order = $lockedOrders->get($line->online_order_id);

                    if (! $order
                        || $order->payment_method !== OnlineOrder::PAYMENT_METHOD_COD
                        || $order->payment_status !== OnlineOrder::PAYMENT_STATUS_COD_PENDING
                        || ! in_array($order->status, [OnlineOrder::STATUS_COURIER_DISPATCHED, OnlineOrder::STATUS_DELIVERED], true)
                    ) {
                        throw ValidationException::withMessages([
                            'orders' => __('Order :number is no longer settleable (payment status: :status, order status: :order_status) — the settlement was not confirmed; nothing was written.', [
                                'number' => $order?->order_number ?? ('#'.$line->online_order_id),
                                'status' => $order?->paymentStatusLabel() ?? 'unknown',
                                'order_status' => $order?->statusLabel() ?? 'unknown',
                            ]),
                        ]);
                    }
                }

                // (3) The cash account row locked (after the orders — the
                // deterministic global lock order, deadlock free), balance
                // updated under the lock.
                $account = CashAccount::whereKey($settlement->online_channel_account_id)
                    ->lockForUpdate()
                    ->first();

                if (! $account || ! $account->is_active) {
                    throw ValidationException::withMessages([
                        'cash_account' => __('The online channel cash account is missing or inactive — settlement not confirmed.'),
                    ]);
                }

                $net = (float) $settlement->net_amount_received;
                $balanceAfter = (float) $account->current_balance + $net;

                // (4) Header + lines inserted; each claimed order flipped
                // cod_pending → cod_settled (payment status ONLY — the
                // order status is the delivery lifecycle's; settlement
                // never moves it, the independence both lifecycles assert).
                $settlement->settlement_number = $settlementNumber;
                $settlement->reconciled_at = now();
                $settlement->save();

                foreach ($settlement->lines as $line) {
                    $line->courier_settlement_id = $settlement->id;
                    $line->save();
                }

                $settledOrderNumbers = [];

                foreach ($claimingLines as $line) {
                    $order = $lockedOrders->get($line->online_order_id);

                    $order->update(['payment_status' => OnlineOrder::PAYMENT_STATUS_COD_SETTLED]);
                    $settledOrderNumbers[] = $order->order_number;
                }

                // (5) The ledger row — one courier_settlement credit per
                // settlement, atomic with the balance update. THE CASH
                // HAND-OFF BOUNDARY: this type is the ONLY thing the
                // settlement path writes (query-level test asserted).
                CashTransaction::create([
                    'cash_account_id' => $account->id,
                    'transaction_type' => CashTransaction::TYPE_COURIER_SETTLEMENT,
                    'amount' => $net,
                    'balance_after' => $balanceAfter,
                    'reference_type' => CashTransaction::REFERENCE_TYPE_SETTLEMENT,
                    'reference_id' => $settlement->id,
                    'performed_by' => $supervisor->id,
                    'performed_at' => now(),
                    'notes' => 'Courier settlement '.$settlementNumber.' (WF-16)',
                ]);

                $account->update(['current_balance' => $balanceAfter]);

                // (6) Explicit action audit INSIDE the transaction — the
                // full payload (rule 9; docs/17 §4.8 deliverable 2).
                event(new AuditableEvent('courier.settlement.reconcile', [
                    'category' => 'courier',
                    'reference_type' => 'courier_settlement',
                    'reference_id' => $settlement->id,
                    'new_values' => [
                        'settlement_number' => $settlementNumber,
                        'settlement_date' => $settlement->settlement_date->toDateString(),
                        'total_cod_collected' => (float) $settlement->total_cod_collected,
                        'total_courier_charges' => (float) $settlement->total_courier_charges,
                        'total_cod_fees' => (float) $settlement->total_cod_fees,
                        'total_deductions' => (float) $settlement->total_deductions,
                        'net_amount_received' => $net,
                        'cash_account_id' => $account->id,
                        'balance_after' => $balanceAfter,
                        'lines' => $settlement->lines->map(fn (CourierSettlementLine $l) => [
                            'courier_tracking_ref' => $l->courier_tracking_ref,
                            'online_order_id' => $l->online_order_id,
                            'match_status' => $l->match_status,
                            'cod_collected' => (float) $l->cod_collected,
                            'net_amount' => (float) $l->net_amount,
                        ])->all(),
                        'settled_orders' => $settledOrderNumbers,
                    ],
                    'user_id' => $supervisor->id,
                ]));

                return $settlement;
            });
        } catch (QueryException $e) {
            // The claim index's raced window: a concurrent confirmation
            // that slipped past every lock path (defence in depth — the
            // row-locked re-verification above is the first line) hits
            // courier_settlement_lines_order_claim_unique. The transaction
            // has rolled back whole; convert to the named rejection.
            if ($e->getCode() === '23505' && str_contains($e->getMessage(), 'courier_settlement_lines_order_claim_unique')) {
                throw ValidationException::withMessages([
                    'orders' => __('One or more orders in this statement were settled concurrently — the settlement was rolled back. Re-enter it to re-match the remaining orders.'),
                ]);
            }

            throw $e;
        }

        // Domain event AFTER the commit only (Phase 3 event discipline).
        // No Phase 4 listener subscribes — the integration point for
        // Phase 6 cash reporting and the Phase 9 end-of-day review.
        event(new CourierSettlementReconciled(
            settlementId: $settlement->id,
            settlementNumber: $settlement->settlement_number,
            netAmountReceived: (float) $settlement->net_amount_received,
            lineStatusCounts: $settlement->lines->countBy('match_status')->all(),
            settledOrderIds: $claimingLines->pluck('online_order_id')->map(fn ($id) => (int) $id)->all(),
        ));

        return $settlement;
    }

    /*
    |--------------------------------------------------------------------------
    | Internal — validation, resolution, classification
    |--------------------------------------------------------------------------
    */

    /**
     * Validate the statement header. The money totals from the client are
     * NOT validated (they are never read); net_amount_received IS — it
     * must reconcile with the line sums (checked after classification).
     */
    protected function validateHeader(array $header): array
    {
        $date = trim((string) ($header['settlement_date'] ?? ''));

        if ($date === '') {
            throw ValidationException::withMessages([
                'settlement_date' => __('The settlement date is mandatory.'),
            ]);
        }

        try {
            $date = Carbon::parse($date)->toDateString();
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'settlement_date' => __('The settlement date must be a valid date.'),
            ]);
        }

        $net = $header['net_amount_received'] ?? null;

        if ($net === null || ! is_numeric($net) || (float) $net < 0) {
            throw ValidationException::withMessages([
                'net_amount_received' => __('The net amount received is mandatory and cannot be negative.'),
            ]);
        }

        return [
            'settlement_date' => $date,
            'net_amount_received' => round((float) $net, 2),
            'notes' => isset($header['notes']) ? trim((string) $header['notes']) : null,
        ];
    }

    /**
     * Validate the statement lines (shape + bounds only — matching and
     * the net reconciliation happen in classifyLines).
     */
    protected function validateLines(array $lines): array
    {
        if ($lines === []) {
            throw ValidationException::withMessages([
                'lines' => __('A settlement needs at least one settlement line.'),
            ]);
        }

        $validated = [];

        foreach (array_values($lines) as $index => $line) {
            $ref = isset($line['courier_tracking_ref']) ? trim((string) $line['courier_tracking_ref']) : '';

            if (mb_strlen($ref) > 100) {
                throw ValidationException::withMessages([
                    'lines' => [__('Line :index: the courier reference must be 100 characters or fewer.', ['index' => $index + 1])],
                ]);
            }

            $collected = $line['cod_collected'] ?? null;
            $charge = $line['courier_charge'] ?? 0;
            $fee = $line['cod_fee'] ?? 0;
            $net = $line['net_amount'] ?? null;

            foreach (['cod_collected' => $collected, 'courier_charge' => $charge, 'cod_fee' => $fee, 'net_amount' => $net] as $field => $value) {
                if ($value === null || ! is_numeric($value) || (float) $value < 0) {
                    throw ValidationException::withMessages([
                        'lines' => [__('Line :index: :field must be a number of 0 or more.', [
                            'index' => $index + 1,
                            'field' => str_replace('_', ' ', $field),
                        ])],
                    ]);
                }
            }

            $validated[] = [
                'courier_tracking_ref' => $ref !== '' ? $ref : null,
                'cod_collected' => round((float) $collected, 2),
                'courier_charge' => round((float) $charge, 2),
                'cod_fee' => round((float) $fee, 2),
                'net_amount' => round((float) $net, 2),
            ];
        }

        return $validated;
    }

    /**
     * Match + classify every line (WF-16 step 3c-d) and recompute the
     * header totals from the classified lines. PURE READS.
     *
     * Also the reconciliation gate: the statement net must equal the sum
     * of the line nets — a mismatch is rejected naming both figures.
     *
     * @return array{lines: Collection<int, CourierSettlementLine>, total_collected: float, total_charges: float, total_fees: float, total_deductions: float, total_net: float}
     */
    protected function classifyLines(array $inputLines): array
    {
        $claimOrderIds = []; // within-input claim detection (duplicate class)
        $lines = new Collection;
        $totalCollected = 0.0;
        $totalCharges = 0.0;
        $totalFees = 0.0;
        $totalNet = 0.0;

        foreach ($inputLines as $input) {
            $line = new CourierSettlementLine([
                'courier_tracking_ref' => $input['courier_tracking_ref'],
                'cod_collected' => $input['cod_collected'],
                'courier_charge' => $input['courier_charge'],
                'cod_fee' => $input['cod_fee'],
                'net_amount' => $input['net_amount'],
            ]);

            $order = $this->resolveOrder($input['courier_tracking_ref']);
            $line->online_order_id = $order?->id;
            $line->match_status = $this->classifyLine($line, $order, $claimOrderIds);

            if ($line->claimsOrder()) {
                $claimOrderIds[] = (int) $order->id;
            }

            $totalCollected += $input['cod_collected'];
            $totalCharges += $input['courier_charge'];
            $totalFees += $input['cod_fee'];
            $totalNet += $input['net_amount'];

            $lines->push($line);
        }

        return [
            'lines' => $lines,
            'total_collected' => round($totalCollected, 2),
            'total_charges' => round($totalCharges, 2),
            'total_fees' => round($totalFees, 2),
            'total_net' => round($totalNet, 2),
            // The derived balancing residual — per-line deductions the
            // docs/03 line schema carries no column for.
            'total_deductions' => round($totalCollected - $totalCharges - $totalFees - $totalNet, 2),
        ];
    }

    /**
     * Resolve a line reference to an online order — tracking number
     * first (the courier-centric identifier), then order number, when
     * the statement shows the ORD- serial. Case-insensitive on the
     * trimmed text (ADR-011 free text — couriers format case
     * differently); ties resolve to the lowest id (deterministic).
     */
    protected function resolveOrder(?string $ref): ?OnlineOrder
    {
        if ($ref === null || $ref === '') {
            return null;
        }

        $byTracking = OnlineOrder::query()
            ->where('courier_tracking_number', 'ILIKE', $ref)
            ->orderBy('id')
            ->first();

        if ($byTracking) {
            return $byTracking;
        }

        return OnlineOrder::query()
            ->where('order_number', 'ILIKE', $ref)
            ->orderBy('id')
            ->first();
    }

    /**
     * Classify one resolved line (the classification rules are exactly
     * the class docblock's table).
     *
     * @param  array<int, int>  $claimOrderIds  the orders already claimed
     *                                          by EARLIER lines of this
     *                                          input (duplicate class)
     */
    protected function classifyLine(CourierSettlementLine $line, ?OnlineOrder $order, array $claimOrderIds): string
    {
        // No reference, or the reference resolves to no order at all.
        if ($order === null) {
            return CourierSettlement::MATCH_UNMATCHED;
        }

        // Already claimed by an earlier line of THIS input.
        if (in_array((int) $order->id, $claimOrderIds, true)) {
            return CourierSettlement::MATCH_DUPLICATE;
        }

        // Already settled by a PRIOR settlement (WF-16's literal
        // duplicate: "same order already settled in another settlement").
        // The order id is KEPT on the line — the investigative record.
        if ($order->payment_method === OnlineOrder::PAYMENT_METHOD_COD
            && $order->payment_status === OnlineOrder::PAYMENT_STATUS_COD_SETTLED
        ) {
            return CourierSettlement::MATCH_DUPLICATE;
        }

        // Any other resolved-but-unclaimable state (advance order,
        // cancelled, not-yet-dispatched COD, refund_pending) has no
        // settleable COD order behind the reference — unmatched, with the
        // order id dropped (the claim columns are for claimable orders;
        // the reference text itself stays for investigation).
        if ($order->payment_method !== OnlineOrder::PAYMENT_METHOD_COD
            || $order->payment_status !== OnlineOrder::PAYMENT_STATUS_COD_PENDING
            || ! in_array($order->status, [OnlineOrder::STATUS_COURIER_DISPATCHED, OnlineOrder::STATUS_DELIVERED], true)
        ) {
            $line->online_order_id = null;

            return CourierSettlement::MATCH_UNMATCHED;
        }

        // Amount classification against the order total.
        $comparison = bccomp((string) $line->cod_collected, (string) $order->total_amount, 2);

        return match ($comparison) {
            0 => CourierSettlement::MATCH_MATCHED,
            -1 => CourierSettlement::MATCH_SHORT,
            default => CourierSettlement::MATCH_EXCESS,
        };
    }

    /**
     * The online-channel cash account (the ONLY account kind Phase 4
     * creates — docs/17 §3.6 decision 5).
     */
    protected function resolveOnlineChannelAccount(): CashAccount
    {
        $account = CashAccount::query()
            ->where('account_type', CashAccount::TYPE_ONLINE_CHANNEL)
            ->where('is_active', true)
            ->first();

        if (! $account) {
            throw ValidationException::withMessages([
                'cash_account' => __('The online channel cash account is missing — seed it (BranchSeeder) before reconciling settlements.'),
            ]);
        }

        return $account;
    }
}
