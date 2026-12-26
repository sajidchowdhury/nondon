<?php

namespace App\Modules\Returns\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\DamagedStock\Events\DamageReported;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\DamagedStock\Services\DamageReportNumberService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Inventory\Support\FrozenGarmentRefusal;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Returns\Events\ReturnCompleted;
use App\Modules\Returns\Events\ReturnInitiated;
use App\Modules\Returns\Events\ReturnRejected;
use App\Modules\Returns\Exceptions\AmbiguousSaleLookupException;
use App\Modules\Returns\Exceptions\OriginalSaleNotFoundException;
use App\Modules\Returns\Models\ReturnItem;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Sales\Models\PaymentMethod;
use App\Modules\Sales\Models\SaleInvoice;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ReturnService — the WF-10 physical-return core (Session 5.4).
 *
 * THE TWO-PHASE REFUND STATE MACHINE (docs/19 §3.7 decisions 11 + 14):
 *
 *   initiate  — WF-10 steps 1-3. Eligibility (ALL named specifically):
 *               canBeReturned(), original branch ONLY (BRD §11.1), the
 *               SNAPSHOT window (return_policy_snapshot.return_period_days
 *               — the policy truth at sale time, never current config),
 *               duplicate prevention (service guard under lock + the
 *               partial-unique backstops from 5.1 as the race truth),
 *               garment-actually-on-the-invoice. Creates the return
 *               (refund_status = pending) + items (refund_amount =
 *               final_price each — immutable item prices, decision 14;
 *               total recomputed SERVER-SIDE — client totals never
 *               trusted, the 4.8 rule). NO stock movement, NO refund, NO
 *               cash: a pending return changes NOTHING (asserted by test).
 *               Audit `return.initiate` (category `returns` — the
 *               AuditService prefix map); ReturnInitiated AFTER commit.
 *
 *   approve   — WF-10 step 4. pending → approved. The limit check INSIDE
 *               the service under the return-row lock: ≤ limit requires
 *               return.approve.limited (supervisor/admin); ABOVE limit
 *               requires return.approve.unlimited (admin) — a supervisor
 *               attempting an above-limit refund gets a NAMED escalation
 *               error ("requires Main Branch Admin approval"), never a
 *               silent 403. Branch scope enforced (admin exempt — the
 *               TransferService::authorizeCreate convention). Audit
 *               `return.approve` with actor + limit context. Within-limit
 *               approve+complete MAY be combined by the caller (5.5's UI);
 *               the service keeps them separate. Zero cash/stock impact.
 *
 *   reject    — pending → rejected (durable refusal record; the reason is
 *               carried by the `return.reject` audit row + the
 *               ReturnRejected event — docs/03 §3.9 defines no rejection-
 *               reason column and inventing one would be speculative
 *               schema, the DamageService verify-notes precedent). A
 *               rejected return never touches stock, cash, or the damage
 *               flow (asserted).
 *
 *   complete  — WF-10 step 5, THE ATOMIC CORE, ONE transaction: re-lock
 *               the return row + re-verify `approved` (duplicate-completion
 *               rejected — the state guard; the partial-unique backstops
 *               are the initiation-time race truth); fiscal-year gate
 *               (completing into a closed fiscal period is refused —
 *               the RET serials and the cash/movement ledgers are
 *               period-bound); lock garment rows ascending-id, re-verify
 *               each still `sold` (a garment somehow no longer sold —
 *               e.g. data drift — fails the WHOLE return, zero partial);
 *               per garment record(TYPE_RETURN_FROM_CUSTOMER,
 *               reference_type 'return') — sold → available, restock;
 *               defective items (disposition = damaged per the initiator's
 *               marking) IMMEDIATELY compose record(TYPE_DAMAGE_REPORT) +
 *               an auto-created DamageReport row — the WF-10 → WF-12
 *               junction, TWO governed movements (restore, then the
 *               damage block re-asserts), NEVER one custom transition
 *               (§3.7 decision 2); refund debit per §3.7 decision 3
 *               (ONE refund_disbursement row under the branch-account
 *               lock — locked AFTER the document/garment rows, the
 *               CourierSettlementService global ordering; balance_after
 *               computed under that lock; a zero-amount refund writes NO
 *               cash row — the amount <> 0 CHECK records money that
 *               MOVED); refund_status = completed, completed_at stamped,
 *               refund method/reference recorded (the 5.4 migration's
 *               refund_reference column — WF-10 step 5c). Audit
 *               `return.complete` with the full payload; ReturnCompleted
 *               (and DamageReported for each composed report) ONLY after
 *               commit.
 *
 *   linkExchange — §3.7 decision 6 / docs/20 §4.1 crux A: validates the
 *               replacement invoice is a completed POS sale at the SAME
 *               branch created AFTER the return, then sets
 *               replacement_sale_invoice_id. The price difference is NOT
 *               stored (derivable from the two immutable documents); the
 *               link is OPTIONAL (an abandoned replacement sale leaves the
 *               return standing alone). Re-link rejected (idempotency —
 *               one link per return). Audit `return.exchange_link`.
 *
 * WHY THE DEFECTIVE COMPOSITION DOES NOT CALL DamageService::reportDamage():
 * reportDamage() opens its own DB::transaction and dispatches
 * DamageReported on ITS return — inside the completion's outer transaction
 * that would fire the event before the OUTER commit (ADR-021 violation:
 * a rolled-back completion would have announced a damage report that
 * never existed). The composition therefore happens INSIDE this one
 * transaction with the same sanctioned pieces — the DMG number via
 * DamageReportNumberService (advisory offset 9000006), the report row
 * (branch = the garment's CURRENT branch under the lock — the original
 * selling branch), the widened damage_report movement through
 * InventoryMovementService::record() (available → damaged — the restore
 * made it available, so the REPORTABLE_STATUSES map applies unchanged),
 * the `damage.report` audit with the return linkage in the payload — and
 * the DamageReported events fire only after the OUTER commit, exactly
 * like a floor report's. The equivalence (number, movement trail,
 * immediate block, canBeSold() false, audit action) is asserted by test.
 *
 * Lock discipline (ADR-020 + the CourierSettlementService global
 * ordering): document row FIRST (the return), garment rows SECOND
 * (ascending id), the cash-account row LAST. Every state guard is
 * re-verified AFTER its lock (the TOCTOU split). Garment mutation happens
 * ONLY through InventoryMovementService::record() — ReturnService is a
 * CALLER of record(), never a garment writer (the guard allow-list does
 * not change — §3.7 decision 14).
 *
 * purchase_cost and supplier data are structurally absent from every
 * return payload — the Returns module never reads them (rule 8).
 */
class ReturnService
{
    /**
     * The item dispositions the INITIATOR may mark (WF-10 step 2b's
     * defective toggle). return_to_main / return_to_supplier / clearance
     * are NOT initiation-time dispositions — they are damage-disposition
     * OUTCOMES (WF-12 step 5, Session 5.3); the return_items CHECK
     * carries them for the DB-level vocabulary, the service accepts only
     * what the workflow can actually mark.
     */
    public const INITIATION_DISPOSITIONS = [
        ReturnItem::DISPOSITION_RESTOCK,
        ReturnItem::DISPOSITION_DAMAGED,
    ];

    public function __construct(
        protected InventoryMovementService $inventoryMovementService,
        protected ReturnNumberService $returnNumberService,
        protected DamageReportNumberService $damageReportNumberService,
        protected CustomerService $customerService,
    ) {}

    /*
    |--------------------------------------------------------------------------
    | WF-10 step 1 — original-sale lookup
    |--------------------------------------------------------------------------
    */

    /**
     * Find the original completed sale a return is initiated against
     * (WF-10 step 1: customer phone / invoice number / garment barcode).
     *
     * Branch-scoped: the lookup only sees sales of THE LOOKING BRANCH —
     * cross-branch sales are invisible (BRD §11.1: cross-branch returns
     * do not exist, so a cross-branch sale must not surface here at all;
     * the eligibility "original branch only" check in
     * initiatePhysicalReturn remains the defense-in-depth second gate).
     * The ADR-018 actor masking (salesperson own+today etc.) is the read
     * surface's concern (5.5's lookup widget scopes per actor on top of
     * this branch scoping).
     *
     * Detection order: invoice number → garment barcode → customer phone
     * (three distinct namespaces — an exact hit in an earlier namespace
     * wins; the phone namespace is tried last because normalization
     * makes it the loosest term).
     *
     * @return SaleInvoice The completed invoice (returnable).
     *
     * @throws ValidationException on an empty lookup term
     * @throws OriginalSaleNotFoundException when nothing completed and
     *                                       un-returned matches (NAMED
     *                                       message per lookup shape —
     *                                       including a draft/voided
     *                                       invoice hit, which is "no
     *                                       COMPLETED sale")
     * @throws AmbiguousSaleLookupException when several completed sales
     *                                      match (the realistic case: a
     *                                      phone with many invoices) —
     *                                      carries the lightweight
     *                                      candidates for the UI
     */
    public function findOriginalSale(string $lookup, Branch $branch): SaleInvoice
    {
        $lookup = trim($lookup);

        if ($lookup === '') {
            throw ValidationException::withMessages([
                'lookup' => __('Enter an invoice number, customer phone, or garment barcode.'),
            ]);
        }

        // ── 1. Invoice number (exact) ─────────────────────────────────────
        $invoice = SaleInvoice::where('invoice_number', $lookup)
            ->where('branch_id', $branch->id)
            ->first();

        if ($invoice) {
            if (! $invoice->isCompleted()) {
                throw new OriginalSaleNotFoundException($lookup, 'invoice_number', __(
                    'Invoice :number exists but is :status — only a completed sale can be returned.',
                    ['number' => $lookup, 'status' => $invoice->status]
                ));
            }

            return $invoice;
        }

        // ── 2. Garment barcode (exact) → invoice items → invoice ─────────
        $garment = Garment::where('barcode', $lookup)->first();

        if ($garment) {
            // Completed sales of this garment AT THIS BRANCH whose line is
            // not already returned (a garment CAN be sold → returned →
            // resold — the lookup targets the un-returned line, most
            // recent first; decision 10's garment-lifetime rule).
            $invoices = SaleInvoice::query()
                ->where('sale_invoices.branch_id', $branch->id)
                ->where('sale_invoices.status', SaleInvoice::STATUS_COMPLETED)
                ->whereHas('items', function ($q) use ($garment) {
                    $q->where('sale_invoice_items.garment_id', $garment->id)
                        ->whereNotExists(function ($sub) {
                            $sub->selectRaw(1)
                                ->from('return_items')
                                ->whereColumn('return_items.sale_invoice_item_id', 'sale_invoice_items.id');
                        });
                })
                ->orderByDesc('completed_at')
                ->limit(2)
                ->get();

            if ($invoices->isEmpty()) {
                throw new OriginalSaleNotFoundException($lookup, 'barcode', __(
                    'Garment :barcode has no un-returned completed sale at this branch — nothing to return.',
                    ['barcode' => $lookup]
                ));
            }

            if ($invoices->count() > 1) {
                throw new AmbiguousSaleLookupException($lookup, 'barcode', $invoices->all());
            }

            return $invoices->first();
        }

        // ── 3. Customer phone (normalized, merged-duplicate-resolved) ────
        $normalized = $this->customerService->normalizePhone($lookup);

        $customer = Customer::where('phone', $normalized)->first();

        // Merged-duplicate resolution — the findOrCreateByPhone convention
        // (POS path), read-only here: a return lookup must never CREATE a
        // customer; the merged duplicate resolves to its primary.
        if ($customer && $customer->isMerged()) {
            $customer = Customer::find($customer->merged_into_id);
        }

        if ($customer) {
            $invoices = SaleInvoice::query()
                ->where('branch_id', $branch->id)
                ->where('status', SaleInvoice::STATUS_COMPLETED)
                ->where('customer_id', $customer->id)
                ->orderByDesc('completed_at')
                ->limit(2)
                ->get();

            if ($invoices->isEmpty()) {
                throw new OriginalSaleNotFoundException($lookup, 'phone', __(
                    'Customer :phone has no completed sales at this branch — nothing to return.',
                    ['phone' => $lookup]
                ));
            }

            if ($invoices->count() > 1) {
                throw new AmbiguousSaleLookupException($lookup, 'phone', $invoices->all());
            }

            return $invoices->first();
        }

        throw new OriginalSaleNotFoundException($lookup, 'unknown');
    }

    /*
    |--------------------------------------------------------------------------
    | WF-10 steps 1-3 — initiation (the pending document)
    |--------------------------------------------------------------------------
    */

    /**
     * Initiate a physical return (WF-10 steps 1-3) — the pending document.
     *
     * @param  SaleInvoice  $invoice  The original sale (a stale instance is
     *                                fine — the eligibility truth is
     *                                re-read under the invoice row lock).
     * @param  array<int, int|string>  $garmentIds  The garments being
     *                                              returned (each MUST be on the invoice;
     *                                              duplicates in the request are rejected —
     *                                              one line, one return).
     * @param  string  $reason  The return reason (WF-10 step 2b — required).
     * @param  User  $initiator  The initiating staff member (needs
     *                           return.initiate — ReturnPolicy::initiatePhysical;
     *                           must be at the invoice's branch — BRD §11.1).
     * @param  array<int, string>  $itemDispositions  Optional per-garment
     *                                                disposition map (garment_id => 'restock'|'damaged';
     *                                                default restock) — the defective marking that
     *                                                drives the WF-10 → WF-12 composition at
     *                                                completion.
     *
     * @throws AuthorizationException when $initiator lacks the physical-
     *                                initiation authority
     * @throws ValidationException on every named eligibility failure (zero
     *                             rows written on any path)
     */
    public function initiatePhysicalReturn(
        SaleInvoice $invoice,
        array $garmentIds,
        string $reason,
        User $initiator,
        array $itemDispositions = [],
    ): SalesReturn {
        // ── Authorization (policy — return.initiate, physical scope) ──────
        if (! $initiator->can('initiatePhysical', SalesReturn::class)) {
            throw new AuthorizationException(__('You do not have permission to initiate returns.'));
        }

        // ── Input shape (before anything is written) ──────────────────────
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => __('A return reason is required.'),
            ]);
        }

        $garmentIds = array_map(fn ($id) => (int) $id, $garmentIds);

        if ($garmentIds === []) {
            throw ValidationException::withMessages([
                'garments' => __('Select at least one garment to return.'),
            ]);
        }

        if (count($garmentIds) !== count(array_unique($garmentIds))) {
            throw ValidationException::withMessages([
                'garments' => __('Each garment may appear only once in a return.'),
            ]);
        }

        // The disposition vocabulary (restock | damaged) — validated up
        // front, named, before any lock or serial.
        foreach ($itemDispositions as $garmentId => $disposition) {
            if (! in_array($disposition, self::INITIATION_DISPOSITIONS, true)) {
                throw ValidationException::withMessages([
                    'dispositions' => __('Invalid disposition ":disposition" for garment :id (allowed: :allowed).', [
                        'disposition' => $disposition,
                        'id' => $garmentId,
                        'allowed' => implode(', ', self::INITIATION_DISPOSITIONS),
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

        $return = DB::transaction(function () use ($invoice, $garmentIds, $reason, $initiator, $itemDispositions, $fiscalYear) {
            // 1. Lock the invoice row — the serialization point for
            //    concurrent initiations against the same sale.
            $lockedInvoice = SaleInvoice::whereKey($invoice->id)->lockForUpdate()->first();

            if (! $lockedInvoice) {
                throw ValidationException::withMessages([
                    'invoice' => __('Invoice :number no longer exists.', ['number' => $invoice->invoice_number]),
                ]);
            }

            // 2. Eligibility — re-verified AFTER the lock (the pre-lock
            //    state was only a UX optimization). ALL named specifically.
            if ($lockedInvoice->isDraft()) {
                throw ValidationException::withMessages([
                    'invoice' => __('Invoice :number is a draft — only a completed sale can be returned.', [
                        'number' => $lockedInvoice->invoice_number,
                    ]),
                ]);
            }

            if ($lockedInvoice->isVoid()) {
                throw ValidationException::withMessages([
                    'invoice' => __('Invoice :number is void — a voided sale cannot be returned (corrections are impossible; the sale never happened).', [
                        'number' => $lockedInvoice->invoice_number,
                    ]),
                ]);
            }

            if (! $lockedInvoice->canBeReturned()) {
                throw ValidationException::withMessages([
                    'invoice' => __('Invoice :number has no return policy snapshot — returns are not available for this sale.', [
                        'number' => $lockedInvoice->invoice_number,
                    ]),
                ]);
            }

            // Original branch ONLY (BRD §11.1): the initiating staff must
            // be at the invoice's selling branch. The lookup's branch
            // scoping is the first gate; this is the second (defense in
            // depth — the service is callable directly).
            if ((int) $initiator->assigned_branch_id !== (int) $lockedInvoice->branch_id) {
                throw ValidationException::withMessages([
                    'branch' => __('Returns must be initiated at the original selling branch (:branch) — this sale cannot be returned here.', [
                        'branch' => $lockedInvoice->branch->name ?? $lockedInvoice->branch_id,
                    ]),
                ]);
            }

            // The SNAPSHOT window (the policy truth at sale time — BRD §11.1
            // "preserved for historical eligibility"). A faked CURRENT
            // config never changes a past sale's window; the config value
            // is only the fallback for legacy rows missing the key.
            $snapshot = $lockedInvoice->return_policy_snapshot ?? [];
            $returnPeriodDays = (int) ($snapshot['return_period_days'] ?? config('nondon.return_policy.return_period_days', 7));
            $deadline = $lockedInvoice->completed_at->copy()->addDays($returnPeriodDays);

            if (now()->gt($deadline)) {
                throw ValidationException::withMessages([
                    'window' => __('The return window closed :deadline (:days days after the sale) — this sale can no longer be returned.', [
                        'deadline' => $deadline->format('Y-m-d H:i'),
                        'days' => $returnPeriodDays,
                    ]),
                ]);
            }

            // 3. Garment-on-invoice + duplicate map (the items ARE the
            //    invoice's lines — one garment per line, docs/03 §3.7).
            $itemsByGarment = $lockedInvoice->items()
                ->get(['id', 'garment_id', 'final_price'])
                ->keyBy('garment_id');

            $requestedItems = [];

            foreach ($garmentIds as $garmentId) {
                if (! $itemsByGarment->has($garmentId)) {
                    throw ValidationException::withMessages([
                        'garments' => __('Garment :id is not on invoice :number.', [
                            'id' => $garmentId,
                            'number' => $lockedInvoice->invoice_number,
                        ]),
                    ]);
                }

                $requestedItems[$garmentId] = $itemsByGarment->get($garmentId);
            }

            // 4. Duplicate prevention — the FRIENDLY guard (the partial
            //    unique backstops from 5.1 are the race-proof truth below).
            $alreadyReturned = ReturnItem::query()
                ->whereIn('sale_invoice_item_id', collect($requestedItems)->pluck('id'))
                ->get(['sale_invoice_item_id', 'return_id'])
                ->keyBy('sale_invoice_item_id');

            foreach ($requestedItems as $garmentId => $item) {
                if ($alreadyReturned->has($item->id)) {
                    throw ValidationException::withMessages([
                        'garments' => __('Garment :id was already returned (return #:return) — an item can be returned only once per sale.', [
                            'id' => $garmentId,
                            'return' => $alreadyReturned->get($item->id)->return_id,
                        ]),
                    ]);
                }
            }

            // 5. Lock the garment rows ascending id (ADR-020 rule 5 — even
            //    though initiation mutates NOTHING, the deterministic order
            //    keeps every return-path actor in one global lock order
            //    with the completion transaction that follows).
            $lockedGarments = Garment::whereIn('id', array_keys($requestedItems))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach (array_keys($requestedItems) as $garmentId) {
                if (! $lockedGarments->has($garmentId)) {
                    throw ValidationException::withMessages([
                        'garments' => __('Garment :id no longer exists.', ['id' => $garmentId]),
                    ]);
                }
            }

            // 6. The RET-YY-NNNNN serial (advisory offset 9000005 + FY). A
            //    closed fiscal year throws INSIDE the transaction — the
            //    whole transaction rolls back and NO serial is consumed.
            $returnNumber = $this->returnNumberService->generateNextReturnNumber($fiscalYear);

            // 7. THE PENDING DOCUMENT — server-side totals only (client
            //    totals never trusted, the 4.8 rule). NO stock movement,
            //    NO refund, NO cash: a pending return changes nothing.
            $itemRows = [];

            foreach ($requestedItems as $garmentId => $item) {
                $itemRows[] = [
                    'garment_id' => $garmentId,
                    'sale_invoice_item_id' => $item->id,
                    'refund_amount' => $item->final_price, // immutable item price (decision 14)
                    'disposition' => $itemDispositions[$garmentId] ?? ReturnItem::DISPOSITION_RESTOCK,
                ];
            }

            $totalRefund = (float) array_reduce(
                $itemRows,
                fn ($carry, $row) => bcadd($carry, (string) $row['refund_amount'], 2),
                '0'
            );

            $return = SalesReturn::create([
                'return_number' => $returnNumber,
                'return_type' => SalesReturn::TYPE_PHYSICAL_POS,
                'original_sale_invoice_id' => $lockedInvoice->id,
                'branch_id' => $lockedInvoice->branch_id,
                'processed_by' => $initiator->id,
                'customer_id' => $lockedInvoice->customer_id,
                'total_refund_amount' => $totalRefund,
                'refund_status' => SalesReturn::REFUND_STATUS_PENDING,
                'return_reason' => $reason,
                'is_defective' => in_array(ReturnItem::DISPOSITION_DAMAGED, array_column($itemRows, 'disposition'), true),
            ]);

            foreach ($itemRows as $row) {
                $return->items()->create($row);
            }

            // 8. Audit INSIDE the transaction — atomic with the write (a
            //    rolled-back initiation leaves no audit row).
            event(new AuditableEvent('return.initiate', [
                'category' => 'returns',
                'reference_type' => 'return',
                'reference_id' => $return->id,
                'new_values' => [
                    'return_number' => $returnNumber,
                    'return_type' => SalesReturn::TYPE_PHYSICAL_POS,
                    'original_invoice_number' => $lockedInvoice->invoice_number,
                    'branch_id' => $return->branch_id,
                    'initiated_by' => $initiator->id,
                    'total_refund_amount' => $totalRefund,
                    'refund_status' => SalesReturn::REFUND_STATUS_PENDING,
                    'is_defective' => $return->is_defective,
                    'items' => collect($itemRows)->map(fn ($row) => [
                        'garment_id' => $row['garment_id'],
                        'sale_invoice_item_id' => $row['sale_invoice_item_id'],
                        'refund_amount' => (float) $row['refund_amount'],
                        'disposition' => $row['disposition'],
                    ])->all(),
                ],
                'reason' => $reason,
                'user_id' => $initiator->id,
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
    | WF-10 step 4 — the approval state machine
    |--------------------------------------------------------------------------
    */

    /**
     * Approve a pending return (WF-10 step 4) — pending → approved.
     *
     * The LIMIT check runs INSIDE the service under the return-row lock
     * (docs/19 §Session 5.4 deliverable 3): ≤ limit requires
     * return.approve.limited; ABOVE limit requires return.approve.unlimited.
     * A supervisor attempting an above-limit refund gets the NAMED
     * escalation error — "requires Main Branch Admin approval" — never a
     * silent 403. Branch scope enforced (admin exempt — all-branch
     * authority, the TransferService::authorizeCreate convention).
     *
     * Zero cash/stock side effects: approval is a paper state (asserted).
     *
     * @throws AuthorizationException when $approver lacks both approval
     *                                tokens or is outside the return's
     *                                branch (non-admin)
     * @throws ValidationException when the return is no longer pending
     *                             (double-approve under lock), or when an
     *                             above-limit amount meets a limited-only
     *                             approver (the NAMED escalation)
     */
    public function approveReturn(SalesReturn $return, User $approver): SalesReturn
    {
        $this->assertApprovalAuthority($return, $approver);

        $return = DB::transaction(function () use ($return, $approver) {
            // Lock the return row — the two-approve serialization point.
            $locked = SalesReturn::whereKey($return->id)->lockForUpdate()->first();

            if (! $locked) {
                throw ValidationException::withMessages([
                    'return' => __('Return :number no longer exists.', ['number' => $return->return_number]),
                ]);
            }

            // Re-verify AFTER the lock: only a pending return can be approved.
            if ($locked->refund_status !== SalesReturn::REFUND_STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'status' => __('Only a pending return can be approved (return :number is :status).', [
                        'number' => $locked->return_number,
                        'status' => $locked->refund_status,
                    ]),
                ]);
            }

            // THE LIMIT CHECK (docs/19 §3.7 decision 7 + §Session 5.4
            // deliverable 3) — inside the transaction, under the lock.
            $limit = SalesReturn::refundApprovalLimit();
            $amount = (float) $locked->total_refund_amount;
            $aboveLimit = $amount > $limit;

            if ($aboveLimit && ! $approver->can('return.approve.unlimited')) {
                // The NAMED escalation — a supervisor above the limit is a
                // workflow step (WF-10 step 4b "escalate to Main Branch
                // Admin"), not a forbidden action.
                throw ValidationException::withMessages([
                    'approval' => __('Refund :amount exceeds the supervisor approval limit :limit — this return requires Main Branch Admin approval.', [
                        'amount' => number_format($amount, 2),
                        'limit' => number_format($limit, 2),
                    ]),
                ]);
            }

            if (! $aboveLimit && ! $approver->can('return.approve.limited') && ! $approver->can('return.approve.unlimited')) {
                throw new AuthorizationException(__('You do not have permission to approve returns.'));
            }

            $locked->update([
                'refund_status' => SalesReturn::REFUND_STATUS_APPROVED,
                'approved_by' => $approver->id,
                'approved_at' => now(),
            ]);

            // Audit INSIDE the transaction — actor + limit context.
            event(new AuditableEvent('return.approve', [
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

    /**
     * Reject a pending return — pending → rejected, the durable side exit.
     *
     * The refusal reason is carried by the `return.reject` audit row and
     * the ReturnRejected event (docs/03 §3.9 defines no rejection-reason
     * column — the audit trail is the append-only home, the DamageService
     * verify-notes precedent). A rejected return NEVER touches stock,
     * cash, or the damage flow (asserted by test).
     *
     * @throws AuthorizationException when $approver lacks the approval
     *                                authority or is outside the branch
     * @throws ValidationException when the return is no longer pending, or
     *                             the reason is empty
     */
    public function rejectReturn(SalesReturn $return, User $approver, string $reason): SalesReturn
    {
        $this->assertApprovalAuthority($return, $approver);

        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => __('A rejection reason is required (the refusal record must say why).'),
            ]);
        }

        $return = DB::transaction(function () use ($return, $approver, $reason) {
            $locked = SalesReturn::whereKey($return->id)->lockForUpdate()->first();

            if (! $locked) {
                throw ValidationException::withMessages([
                    'return' => __('Return :number no longer exists.', ['number' => $return->return_number]),
                ]);
            }

            if ($locked->refund_status !== SalesReturn::REFUND_STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'status' => __('Only a pending return can be rejected (return :number is :status).', [
                        'number' => $locked->return_number,
                        'status' => $locked->refund_status,
                    ]),
                ]);
            }

            $locked->update([
                'refund_status' => SalesReturn::REFUND_STATUS_REJECTED,
            ]);

            event(new AuditableEvent('return.reject', [
                'category' => 'returns',
                'reference_type' => 'return',
                'reference_id' => $locked->id,
                'previous_values' => [
                    'refund_status' => SalesReturn::REFUND_STATUS_PENDING,
                ],
                'new_values' => [
                    'refund_status' => SalesReturn::REFUND_STATUS_REJECTED,
                    'rejected_by' => $approver->id,
                ],
                'reason' => $reason,
                'user_id' => $approver->id,
                'branch_id' => $locked->branch_id,
            ]));

            return $locked;
        });

        // ADR-021: after commit only.
        event(new ReturnRejected(
            returnId: $return->id,
            rejectedBy: $approver->id,
            reason: $reason,
        ));

        return $return->fresh();
    }

    /*
    |--------------------------------------------------------------------------
    | WF-10 step 5 — the atomic completion
    |--------------------------------------------------------------------------
    */

    /**
     * Complete a physical return (WF-10 step 5) — THE ATOMIC CORE.
     *
     * ONE transaction: re-lock the return + re-verify `approved`; the
     * fiscal-year gate; lock garment rows ascending-id + re-verify each
     * still `sold` (data drift fails the WHOLE return, zero partial); the
     * restore movement per garment; the defective composition (restore →
     * damage report, two governed movements); the refund debit under the
     * branch-account lock (locked LAST — the global ordering); the
     * completion stamps; the audit. Duplicate completion rejected. See the
     * class docblock for the full contract and the defective-composition
     * rationale.
     *
     * @param  SalesReturn  $return  The approved return.
     * @param  User  $processor  The completing staff member (return.initiate,
     *                           physical scope — ReturnPolicy::completePhysical;
     *                           own-branch scope, admin exempt).
     * @param  string  $refundMethod  The refund rail (PaymentMethod name —
     *                                cash/bkash/nagad/bank_transfer/card; invalid
     *                                named rejection).
     * @param  string|null  $reference  The digital rail's reference number
     *                                  (REQUIRED when the method's
     *                                  requires_reference is true — WF-10
     *                                  step 5c).
     *
     * @throws AuthorizationException when $processor lacks the authority or
     *                                is outside the branch (non-admin)
     * @throws ValidationException on every named failure — the return not
     *                             approved / already completed, the fiscal
     *                             year closed, an invalid refund method, a
     *                             missing reference, a garment no longer
     *                             sold, a missing/inactive branch account,
     *                             or the duplicate-return backstop (23505)
     */
    public function completePhysicalReturn(
        SalesReturn $return,
        User $processor,
        string $refundMethod,
        ?string $reference = null,
    ): SalesReturn {
        // ── Authorization ─────────────────────────────────────────────────
        if (! $processor->can('completePhysical', $return)) {
            throw new AuthorizationException(__('You do not have permission to process return refunds.'));
        }

        if (! $processor->hasRole('main_branch_admin')
            && (int) $processor->assigned_branch_id !== (int) $return->branch_id) {
            throw new AuthorizationException(__('You can only process returns at your own branch.'));
        }

        // ── Refund rail resolution (before the transaction — a named,
        //    zero-side-effect rejection) ──────────────────────────────────
        $method = PaymentMethod::where('name', $refundMethod)->first();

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

        // ── The one transaction ───────────────────────────────────────────
        try {
            [$return, $damageReportsForEvent] = DB::transaction(function () use ($return, $processor, $method, $reference) {
                // 1. Re-lock the RETURN row + re-verify approved.
                $locked = SalesReturn::whereKey($return->id)->lockForUpdate()->first();

                if (! $locked) {
                    throw ValidationException::withMessages([
                        'return' => __('Return :number no longer exists.', ['number' => $return->return_number]),
                    ]);
                }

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

                // 2. THE FISCAL-YEAR GATE — completing into a closed fiscal
                //    period is refused (the movement and cash ledgers are
                //    period-bound operations; the active scope excludes
                //    closed years, so a closed FY lands here with a named
                //    rejection and zero side effects).
                $fiscalYear = FiscalYear::active()->first();

                if (! $fiscalYear) {
                    throw ValidationException::withMessages([
                        'fiscal_year' => __('No active fiscal year — cannot complete a return (the movement and cash ledgers are period-bound).'),
                    ]);
                }

                // 3. Lock the garment rows ascending id + re-verify each
                //    still sold. One not sold → the WHOLE return fails
                //    (zero partial — the money-integrity rule).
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

                    // Session 7.2 (docs/25 §3.7 decision 16): a frozen garment
                    // is named as such on the return path too (WF-18 step 4).
                    if ($garment->current_status !== Garment::STATUS_SOLD) {
                        throw ValidationException::withMessages([
                            'garments' => FrozenGarmentRefusal::copy($garment, 'completing a return')
                                ?? __('Garment :barcode is no longer sold (status :status) — the whole return :number fails; nothing was restored, nothing was refunded.', [
                                    'barcode' => $garment->barcode,
                                    'status' => $garment->current_status,
                                    'number' => $locked->return_number,
                                ]),
                        ]);
                    }
                }

                // 4. THE RESTORE — per garment, referenced to the return.
                //    sold → available (the return_from_customer registration,
                //    Session 5.4's governed transition), restock at the
                //    original branch.
                $restoredMovements = [];

                foreach ($items as $item) {
                    $garment = $lockedGarments->get($item->garment_id);

                    $restoredMovements[$item->garment_id] = $this->inventoryMovementService->record($garment, InventoryMovement::TYPE_RETURN_FROM_CUSTOMER, [
                        'reference_type' => 'return',
                        'reference_id' => $locked->id,
                        'performed_by' => $processor->id,
                        'notes' => 'Return '.$locked->return_number.' (WF-10)',
                    ]);
                }

                // 5. THE DEFECTIVE COMPOSITION (§3.7 decision 2) — for each
                //    damaged-marked item, immediately compose the damage
                //    report INSIDE this transaction (see the class docblock
                //    for why not reportDamage()): DMG number → report row →
                //    the damage_report movement (available → damaged) →
                //    audit. TWO governed movements per defective garment.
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
                        'branch_id' => $garment->current_branch_id, // the original branch — custody reality under the lock
                        'reported_by' => $processor->id,
                        'reported_at' => now(),
                        'damage_description' => 'Auto-created from return '.$locked->return_number.': '.$locked->return_reason,
                        'status' => DamageReport::STATUS_PENDING,
                        'disposition' => DamageReport::DISPOSITION_PENDING,
                    ]);

                    $damageMovement = $this->inventoryMovementService->record($garment->fresh(), InventoryMovement::TYPE_DAMAGE_REPORT, [
                        'reference_type' => 'damage_report',
                        'reference_id' => $report->id,
                        'performed_by' => $processor->id,
                        'notes' => 'Damage report '.$dmgNumber.' (auto-created by return '.$locked->return_number.')',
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

                // 6. THE REFUND DEBIT (§3.7 decision 3 — the Phase 6
                //    hand-off). The branch-account row is locked AFTER the
                //    document/garment rows (the CourierSettlementService
                //    global ordering); balance_after computed under the
                //    lock; ONE append-only ledger row; debits never refused
                //    for balance (the minimal-cash mirror may sit below
                //    zero until Phase 6's sale_collection writer).
                //    A zero-amount refund writes NO cash row — the ledger
                //    records money that MOVED (the amount <> 0 CHECK).
                $cashRow = null;
                $balanceAfter = null;
                $totalRefund = (float) $locked->total_refund_amount;

                if ($totalRefund > 0) {
                    $account = CashAccount::where('account_type', CashAccount::TYPE_BRANCH)
                        ->where('branch_id', $locked->branch_id)
                        ->lockForUpdate()
                        ->first();

                    if (! $account || ! $account->is_active) {
                        throw ValidationException::withMessages([
                            'cash_account' => __('The branch cash account is missing or inactive — the refund for return :number cannot be recorded.', [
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
                        'notes' => 'Refund for return '.$locked->return_number.' (WF-10)',
                    ]);

                    $account->update(['current_balance' => $balanceAfter]);
                }

                // 7. THE COMPLETION STAMPS — refund_status completed,
                //    completed_at, refund method/reference (the 5.4
                //    refund_reference column — WF-10 step 5c).
                $locked->update([
                    'refund_status' => SalesReturn::REFUND_STATUS_COMPLETED,
                    'completed_at' => now(),
                    'refund_method' => $method->name,
                    'refund_reference' => $reference,
                ]);

                // 8. Audit INSIDE the transaction — the full payload.
                event(new AuditableEvent('return.complete', [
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
                        'restored_movements' => collect($restoredMovements)->map(fn ($m) => [
                            'garment_id' => $m->garment_id,
                            'from_status' => $m->from_status,
                            'to_status' => $m->to_status,
                        ])->all(),
                        'damage_report_ids' => $damageReportIds,
                        'cash_transaction_id' => $cashRow?->id,
                        'cash_account_id' => $cashRow?->cash_account_id,
                        'balance_after' => $balanceAfter,
                    ],
                    'user_id' => $processor->id,
                    'branch_id' => $locked->branch_id,
                ]));

                return [$locked, $damageReportsForEvent];
            });
        } catch (QueryException $e) {
            // The duplicate-return backstop's raced window (defence in
            // depth — the initiation-time guard is the first line): a
            // concurrent write that slipped past every lock path hits
            // return_items_sale_invoice_item_unique. The transaction has
            // rolled back whole; convert to the named rejection.
            if ($e->getCode() === '23505' && str_contains($e->getMessage(), 'return_items_sale_invoice_item_unique')) {
                throw ValidationException::withMessages([
                    'garments' => __('One or more items in this return were returned concurrently — the completion was rolled back with zero side effects.'),
                ]);
            }

            throw $e;
        }

        // ── ADR-021: domain events fire ONLY after commit ─────────────────
        foreach ($damageReportsForEvent as $pair) {
            event(new DamageReported(
                reportId: $pair['report']->id,
                garmentId: $pair['garment']->id,
                branchId: $pair['report']->branch_id,
            ));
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
    | Exchange linkage (docs/20 §4.1 crux A)
    |--------------------------------------------------------------------------
    */

    /**
     * Link an exchange sale to a completed return (§3.7 decision 6 /
     * docs/20 §4.1 crux A): an exchange is TWO ordinary documents — the
     * return processed normally plus a NEW, ordinary POS sale — linked by
     * replacement_sale_invoice_id. The price difference is NEVER stored
     * (derivable from the two immutable documents); the link is OPTIONAL
     * (a refused/abandoned replacement sale leaves the return standing
     * alone, the column null).
     *
     * Validations (all named): the return is completed; the replacement
     * invoice is a completed POS sale; same branch; the replacement sale
     * happened AFTER the return completed. Re-link rejected (one link per
     * return — the idempotency the plan names).
     *
     * @throws AuthorizationException when $actor lacks return.initiate
     *                                (physical scope) or is outside the
     *                                branch (non-admin)
     * @throws ValidationException on every named validation failure
     */
    public function linkExchangeSale(SalesReturn $return, SaleInvoice $replacementInvoice, User $actor): SalesReturn
    {
        if (! $actor->can('linkExchange', $return)) {
            throw new AuthorizationException(__('You do not have permission to link exchange sales.'));
        }

        if (! $actor->hasRole('main_branch_admin')
            && (int) $actor->assigned_branch_id !== (int) $return->branch_id) {
            throw new AuthorizationException(__('You can only manage exchanges at your own branch.'));
        }

        if (! $return->isCompleted()) {
            throw ValidationException::withMessages([
                'status' => __('Only a completed return can be linked to an exchange sale (return :number is :status).', [
                    'number' => $return->return_number,
                    'status' => $return->refund_status,
                ]),
            ]);
        }

        if (! $replacementInvoice->isCompleted()) {
            throw ValidationException::withMessages([
                'replacement' => __('The replacement sale must be a completed POS sale (invoice :number is :status).', [
                    'number' => $replacementInvoice->invoice_number,
                    'status' => $replacementInvoice->status,
                ]),
            ]);
        }

        if ((int) $replacementInvoice->branch_id !== (int) $return->branch_id) {
            throw ValidationException::withMessages([
                'replacement' => __('The replacement sale must be at the same branch as the return.'),
            ]);
        }

        if ($return->completed_at !== null && $replacementInvoice->completed_at !== null
            && ! $replacementInvoice->completed_at->gt($return->completed_at)) {
            throw ValidationException::withMessages([
                'replacement' => __('The replacement sale must happen AFTER the return completes.'),
            ]);
        }

        $return = DB::transaction(function () use ($return, $replacementInvoice, $actor) {
            $locked = SalesReturn::whereKey($return->id)->lockForUpdate()->first();

            if (! $locked) {
                throw ValidationException::withMessages([
                    'return' => __('Return :number no longer exists.', ['number' => $return->return_number]),
                ]);
            }

            // Idempotency: one link per return — a re-link (even to the
            // same invoice) is rejected; the first link stands.
            if ($locked->replacement_sale_invoice_id !== null) {
                $linked = SaleInvoice::find($locked->replacement_sale_invoice_id);

                throw ValidationException::withMessages([
                    'replacement' => __('Return :number is already linked to invoice :linked — a return links to exactly one exchange sale.', [
                        'number' => $locked->return_number,
                        'linked' => $linked?->invoice_number ?? $locked->replacement_sale_invoice_id,
                    ]),
                ]);
            }

            $locked->update([
                'replacement_sale_invoice_id' => $replacementInvoice->id,
            ]);

            event(new AuditableEvent('return.exchange_link', [
                'category' => 'returns',
                'reference_type' => 'return',
                'reference_id' => $locked->id,
                'new_values' => [
                    'replacement_sale_invoice_id' => $replacementInvoice->id,
                    'replacement_invoice_number' => $replacementInvoice->invoice_number,
                    'replacement_total_amount' => (float) $replacementInvoice->total_amount,
                    'return_total_refund_amount' => (float) $locked->total_refund_amount,
                ],
                'user_id' => $actor->id,
                'branch_id' => $locked->branch_id,
            ]));

            return $locked;
        });

        return $return->fresh();
    }

    /*
    |--------------------------------------------------------------------------
    | Internal — shared authority helpers
    |--------------------------------------------------------------------------
    */

    /**
     * The approve-side authority (approve AND reject): return.approve.limited
     * or return.approve.unlimited, own-branch scope for non-admins (the
     * all-branch admin exemption — the TransferService::authorizeCreate
     * convention). Thrown BEFORE any lock or state mutation.
     */
    protected function assertApprovalAuthority(SalesReturn $return, User $approver): void
    {
        if (! $approver->can('approveLimited', $return) && ! $approver->can('approveUnlimited', $return)) {
            throw new AuthorizationException(__('You do not have permission to approve or reject returns.'));
        }

        if (! $approver->hasRole('main_branch_admin')
            && (int) $approver->assigned_branch_id !== (int) $return->branch_id) {
            throw new AuthorizationException(__('You can only approve or reject returns at your own branch.'));
        }
    }
}
