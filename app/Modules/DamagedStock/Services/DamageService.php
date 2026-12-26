<?php

namespace App\Modules\DamagedStock\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\DamagedStock\Events\DamageDispositionDecided;
use App\Modules\DamagedStock\Events\DamageReported;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Organization\Models\StockLocation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * DamageService — the WF-12 damage-report lifecycle core (Sessions 5.2/5.3).
 *
 * Session 5.2 delivers WF-12 steps 1-3:
 *
 *   1. reportDamage()  — the floor report. THE IMMEDIATE SALE BLOCK: within
 *      ONE transaction the garment row is locked, damage-reportability is
 *      re-verified AFTER the lock (the TOCTOU split, ADR-020), a DMG-YY-NNNNN
 *      number is generated (advisory offset 9000006), the damage report row
 *      is created (status = pending, branch_id = the garment's CURRENT branch
 *      under the lock), and the widened `damage_report` movement
 *      (available|clearance → damaged) is recorded through
 *      InventoryMovementService — the single sanctioned write path (ADR-020).
 *      From the instant the transaction commits, `canBeSold()` is false (damaged
 *      is in NON_SALEABLE_STATUSES), POS lookup paths reject the garment, and
 *      online availability queries exclude it. Audit `damage.report` inside the
 *      transaction (atomic with the business write); `DamageReported` only
 *      after commit (ADR-021 orchestration — the same post-commit pattern as
 *      the Phase 4 confirmation).
 *
 *   2. verifyDamage()  — the supervisor's physical verification (WF-12 step 2).
 *      A FACT RECORD, not a stock event: report pending → verified with
 *      verified_by/verified_at stamped — NO garment movement, NO ledger row.
 *      The supervisor's findings notes are recorded in the audit trail (the
 *      `damage.verify` AuditableEvent reason + new_values — docs/03 §3.13
 *      defines no verification-notes column, and inventing one would be
 *      speculative schema; the audit trail is append-only and queryable by
 *      reference). Audit `damage.verify` inside the transaction.
 *
 *   3. routeToMain()   — the supervisor's submission to Main Branch (WF-12
 *      step 3, per docs/19 §3.7 decision 8 / docs/20 §4.2 crux B): sets
 *      disposition = send_to_main — the supervisor's submission fact. NO
 *      garment movement: the garment stays `damaged` AT the reporting branch
 *      under branch responsibility (the honest-custody model — no invented
 *      in-transit state for a signed hand-off). The damage report row IS the
 *      routing document; Main Branch records custody with the `inspection_start`
 *      movement when it physically receives the garment (Session 5.3's
 *      startInspection — `damaged → under_inspection`, to_branch = Main).
 *      disposition_by/disposition_at stay untouched by routing: those columns
 *      are the ADMIN's disposition decision (WF-12 steps 4-6, Session 5.3);
 *      the routing actor is carried by verified_by (routing requires
 *      verification) and the `damage.route` audit row.
 *
 * Authorization (docs/05 §4.1 matrix, docs/19 §3.5 — enforced via
 * DamageReportPolicy + the service-level scope checks):
 *   - reportDamage:  damage.report — all five roles (floor-level action).
 *   - verifyDamage:  damage.verify — branch_supervisor + main_branch_admin,
 *     own-branch scope (the verification happens where the garment physically
 *     is — the reporting branch; admin is exempt as all-branch authority, the
 *     TransferService::authorizeCreate convention).
 *   - routeToMain:   damage.verify (the same signed hand-off authority —
 *     routing is the verification's continuation), own-branch scope.
 *
 * Session 5.3 delivers WF-12 steps 4-6 (docs/19 §Session 5.3):
 *
 *   4. startInspection() — Main Branch records CUSTODY: the `inspection_start`
 *      movement (`damaged → under_inspection`, `to_branch = Main Branch` —
 *      the reporter branch's responsibility ends here) and the report flips
 *      `verified → inspected`. The inspector IS the custody taker: the action
 *      is admin-only (damage.disposition — the disposition workflow's custody
 *      step) with the Main-Branch context asserted (defense in depth — no
 *      other role holds the token today, but the context guard makes the
 *      custody rule structural, not accidental). Audit `damage.inspect`.
 *
 *   5. decideDisposition() — the ADMIN DISPOSITION MACHINE, ONE transaction
 *      per outcome (report row locked → state guards re-verified → garment
 *      row locked → movement through InventoryMovementService → report
 *      stamped → audit):
 *        - repair            → `inspection_complete` movement → `available`
 *                              (custody REQUIRED — governance: under_inspection
 *                              only); report status = disposed (lifecycle
 *                              complete); the garment re-enters sellable
 *                              stock at Main Branch.
 *        - return_to_supplier→ `return_to_supplier` movement →
 *                              `returned_to_supplier`; the supplier-return
 *                              FACT on the report (disposition_notes =
 *                              supplier + reference — §3.7 decision 9, docs/20
 *                              §4.4 crux D: the row IS the supplier-return
 *                              record); report status UNCHANGED — the
 *                              rejection loop (step 6) keeps the row open.
 *        - clearance         → `clearance_mark` movement → `clearance`;
 *                              `is_clearance = true` written INSIDE
 *                              InventoryMovementService (the guard allow-list
 *                              constraint — GarmentWriterGuardTest green with
 *                              NO allow-list change); the garment re-enters
 *                              the sellable pool as clearance stock
 *                              (canBeSold() true — POS sells clearance);
 *                              report status UNCHANGED.
 *        - keep_damaged      → NO movement (the garment stays `damaged`);
 *                              the damaged-stock holding location designation
 *                              is part of the SAME AUDIT STORY (ADR-020: no
 *                              garment write without a movement, so the
 *                              designation lives in the `damage.disposition`
 *                              audit payload — holding_location_id); report
 *                              status = disposed.
 *        - dispose           → `disposal` movement → `disposed` (TERMINAL —
 *                              the garment can never re-enter any workflow);
 *                              report status = disposed.
 *      Every outcome: disposition_by/disposition_at stamped, disposition_notes
 *      persisted, audit `damage.disposition` with the full decision payload;
 *      `DamageDispositionDecided` ONLY after commit. Idempotency: deciding a
 *      decided report is rejected (state guard) — the supplier-rejection path
 *      is the ONLY re-decision (step 6).
 *
 *   6. recordSupplierRejection() — the supplier REJECTED the returned
 *      garment: valid ONLY on disposition = return_to_supplier reports; sets
 *      disposition = rejected_by_supplier with the reason; the garment
 *      (`returned_to_supplier`) re-enters the blocked damaged-stock holding
 *      state via the Session 5.3 WIDENING of `damage_report`
 *      (`returned_to_supplier → damaged`) with `to_location_id` = the
 *      branch's damaged-stock holding location (deliverable 3); audit
 *      `damage.rejection`. The SAME report row is re-dispositionable (a
 *      fresh admin decision — the loop closes; no new report row, no new
 *      DMG number).
 *
 * Lock discipline (ADR-020 + the Session 5.3 extension): document row FIRST,
 * garment row SECOND (the CourierSettlementService global ordering — the
 * 5.4 return engine locks the same way); both re-validated AFTER the lock.
 * Garment mutation happens ONLY through InventoryMovementService::record()
 * (dispositions/rejection) or plain document-row updates (fact records).
 */
class DamageService
{
    /**
     * The garment statuses a damage report may start from — MUST stay
     * identical to ALLOWED_FROM_STATUSES[TYPE_DAMAGE_REPORT] in
     * InventoryMovementService (the movement map is the state machine's
     * authoritative copy; this constant is the service's fast, friendly
     * pre-check under the lock). Equality is pinned by test
     * (DamageReportTest — the drift guard).
     */
    public const REPORTABLE_STATUSES = [
        Garment::STATUS_AVAILABLE,
        Garment::STATUS_CLEARANCE,
    ];

    /**
     * The statuses the supplier-rejection loop (recordSupplierRejection,
     * WF-12 step 6 — Session 5.3) starts from. Together with
     * REPORTABLE_STATUSES this forms the Session 5.3 union contract with
     * ALLOWED_FROM_STATUSES[TYPE_DAMAGE_REPORT] (pinned by the drift guard
     * in DamageReportTest: the map entry is EXACTLY the union of these two
     * constants — reportDamage owns the first list, the rejection loop owns
     * the second).
     */
    public const SUPPLIER_REJECTION_STATUSES = [
        Garment::STATUS_RETURNED_TO_SUPPLIER,
    ];

    /**
     * The five dispositions an admin may decide on an open report (WF-12
     * step 5 — Session 5.3). send_to_main is the ROUTING fact (routeToMain,
     * step 3); rejected_by_supplier is reached ONLY through
     * recordSupplierRejection (step 6) — neither is a direct decision.
     */
    public const DECIDABLE_DISPOSITIONS = [
        DamageReport::DISPOSITION_REPAIR,
        DamageReport::DISPOSITION_RETURN_TO_SUPPLIER,
        DamageReport::DISPOSITION_CLEARANCE,
        DamageReport::DISPOSITION_KEEP_DAMAGED,
        DamageReport::DISPOSITION_DISPOSE,
    ];

    public function __construct(
        protected InventoryMovementService $inventoryMovementService,
        protected DamageReportNumberService $damageReportNumberService,
    ) {}

    /**
     * WF-12 step 1 — report a garment damaged, with the IMMEDIATE SALE BLOCK.
     *
     * ONE transaction: lock the garment row → re-verify damage-reportability
     * AFTER the lock (the pre-lock read was only a UX optimization — a
     * concurrent sale/reservation may have changed the garment between the
     * controller's lookup and this transaction) → generate the DMG number
     * (transaction-scoped advisory lock; a closed fiscal year throws here and
     * the whole transaction rolls back with NO serial consumed) → create the
     * report row (status = pending, branch_id = the garment's CURRENT branch
     * under the lock) → record the widened `damage_report` movement
     * (available|clearance → damaged, referenced to the report — the
     * immediate block) → audit `damage.report` inside the transaction.
     * `DamageReported` fires only after commit.
     *
     * @param  Garment  $garment  The reported garment (any stale instance is
     *                            fine — the authoritative state is re-read
     *                            under the row lock).
     * @param  User  $reporter  The reporting staff member (needs damage.report
     *                          — all five roles; enforced via DamageReportPolicy::report).
     * @param  string  $description  The reporter's description of the damage
     *                               (damage_reports.damage_description — NOT NULL).
     * @param  string|null  $evidencePath  Optional evidence photo path (WF-12
     *                                     step 2's "photo optional"; also usable
     *                                     at report time).
     *
     * @throws AuthorizationException when $reporter lacks damage.report
     * @throws ValidationException when the garment's committed status is not
     *                             damage-reportable (names the status; ZERO
     *                             rows written), or there is no active fiscal
     *                             year, or the fiscal year is closed (no
     *                             serial consumed)
     */
    public function reportDamage(Garment $garment, User $reporter, string $description, ?string $evidencePath = null): DamageReport
    {
        // ── Authorization (policy — damage.report, all five roles) ────────
        if (! $reporter->can('report', DamageReport::class)) {
            throw new AuthorizationException(__('You do not have permission to report damaged garments.'));
        }

        if (trim($description) === '') {
            throw ValidationException::withMessages([
                'damage_description' => __('A damage description is required.'),
            ]);
        }

        $fiscalYear = FiscalYear::active()->first();
        if (! $fiscalYear) {
            throw ValidationException::withMessages([
                'fiscal_year' => __('No active fiscal year. Cannot record a damage report.'),
            ]);
        }

        // ── The one transaction (lock → re-verify → number → report →
        //    movement → audit) ─────────────────────────────────────────────
        $report = DB::transaction(function () use ($garment, $reporter, $description, $evidencePath, $fiscalYear) {
            // 1. Lock the garment row (single garment — no ordering concern;
            //    a multi-garment writer never exists on this path).
            $locked = Garment::whereKey($garment->id)->lockForUpdate()->first();

            if (! $locked) {
                throw ValidationException::withMessages([
                    'garment' => __('Garment :id no longer exists.', ['id' => $garment->id]),
                ]);
            }

            // 2. Re-verify damage-reportability AFTER the lock (the TOCTOU
            //    split — ADR-020 §3). The movement map below re-enforces the
            //    same rule authoritatively; this pre-check is the friendly
            //    rejection that names the committed status and happens before
            //    anything else is written.
            if (! in_array($locked->current_status, self::REPORTABLE_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'garment' => __('Garment :barcode cannot be reported damaged while in status :status (damage reports start from available or clearance stock).', [
                        'barcode' => $locked->barcode,
                        'status' => $locked->current_status,
                    ]),
                ]);
            }

            // 3. Concurrency-safe DMG-YY-NNNNN (advisory offset 9000006 + FY).
            //    A closed fiscal year throws INSIDE the transaction — the
            //    whole transaction rolls back and NO serial is consumed.
            $reportNumber = $this->damageReportNumberService->generateNextDamageReportNumber($fiscalYear);

            // 4. Create the report row — branch_id is the garment's CURRENT
            //    branch under the lock (custody reality, not the caller's
            //    assumption). reported_at is stamped APP-SIDE (now()) and NOT
            //    left to the column's useCurrent() default: the DB clock runs
            //    in the DB session timezone (Etc/UTC on the docker/test DBs)
            //    while every list/board today-pin computes dates in the app
            //    timezone (Asia/Dhaka). During the UTC 18:00-24:00 window a
            //    DB-stamped report carried the PREVIOUS app date and vanished
            //    from today-pinned lists (Session 5.9 debt — now closed, and
            //    consistent with the auto-linked reports ReturnService and
            //    OnlineReturnService have always stamped this way).
            $report = DamageReport::create([
                'report_number' => $reportNumber,
                'garment_id' => $locked->id,
                'branch_id' => $locked->current_branch_id,
                'reported_by' => $reporter->id,
                'damage_description' => $description,
                'evidence_path' => $evidencePath,
                'status' => DamageReport::STATUS_PENDING,
                'disposition' => DamageReport::DISPOSITION_PENDING,
                'reported_at' => now(),
            ]);

            // 5. THE IMMEDIATE SALE BLOCK. The widened damage_report movement
            //    (available|clearance → damaged) through the single sanctioned
            //    write path — ledger row + garment + projection atomically.
            //    From commit, canBeSold() is false and every POS/online
            //    lookup path excludes the garment.
            $movement = $this->inventoryMovementService->record($locked, InventoryMovement::TYPE_DAMAGE_REPORT, [
                'reference_type' => 'damage_report',
                'reference_id' => $report->id,
                'performed_by' => $reporter->id,
                'notes' => 'Damage report '.$reportNumber,
            ]);

            // 6. Audit INSIDE the transaction (atomic with the business write —
            //    a rolled-back report leaves no audit row).
            event(new AuditableEvent('damage.report', [
                'category' => 'damaged_stock',
                'reference_type' => 'damage_report',
                'reference_id' => $report->id,
                'previous_values' => [
                    'garment_status' => $movement->from_status,
                    'branch_id' => $movement->from_branch_id,
                ],
                'new_values' => [
                    'report_number' => $reportNumber,
                    'garment_id' => $locked->id,
                    'branch_id' => $report->branch_id,
                    'garment_status' => $movement->to_status,
                    'reported_by' => $reporter->id,
                ],
                'reason' => $description,
                'user_id' => $reporter->id,
                'branch_id' => $report->branch_id,
            ]));

            return $report;
        });

        // ── ADR-021: the domain event fires ONLY after commit — a rolled-back
        //    report dispatches nothing (the transaction function returning IS
        //    the commit boundary; same post-commit orchestration as the Phase
        //    4 confirmation).
        event(new DamageReported(
            reportId: $report->id,
            garmentId: $report->garment_id,
            branchId: $report->branch_id,
        ));

        return $report->fresh();
    }

    /**
     * WF-12 step 2 — supervisor verification of a pending report.
     *
     * A FACT RECORD, not a stock event: the report row moves pending →
     * verified with verified_by/verified_at stamped (the supervisor's signed
     * hand-off). NO garment movement is recorded — the garment's ledger state
     * (`damaged` at the reporting branch) is unchanged by verification; the
     * fact-vs-stock separation is asserted by test (zero new movement rows).
     *
     * The supervisor's findings notes ($notes) are recorded in the audit
     * trail (`damage.verify` reason + new_values.verification_notes) — docs/03
     * §3.13 defines no verification-notes column and the audit trail is the
     * append-only home for findings.
     *
     * @param  DamageReport  $report  The pending report (authoritative state
     *                                is re-read under the row lock).
     * @param  User  $supervisor  The verifying supervisor (damage.verify —
     *                            branch_supervisor or main_branch_admin via
     *                            DamageReportPolicy::verify; own-branch scope —
     *                            the reporting branch — enforced here, admin exempt).
     * @param  string|null  $notes  The supervisor's verification findings
     *                              (recorded in the audit trail).
     *
     * @throws AuthorizationException when $supervisor lacks damage.verify or
     *                                is outside the report's branch (non-admin)
     * @throws ValidationException when the report is no longer pending
     *                             (double-verify under lock — names the status;
     *                             zero rows written)
     */
    public function verifyDamage(DamageReport $report, User $supervisor, ?string $notes = null): DamageReport
    {
        // ── Authorization ─────────────────────────────────────────────────
        // Policy: damage.verify (supervisor + admin).
        if (! $supervisor->can('verify', $report)) {
            throw new AuthorizationException(__('You do not have permission to verify damage reports.'));
        }

        // Branch scope: the verification happens where the garment physically
        // is — the REPORTING branch. Admin is exempt (all-branch authority;
        // the TransferService branch-scope convention).
        if (! $supervisor->hasRole('main_branch_admin')
            && (int) $supervisor->assigned_branch_id !== (int) $report->branch_id) {
            throw new AuthorizationException(__('You can only verify damage reports reported at your own branch.'));
        }

        return DB::transaction(function () use ($report, $supervisor, $notes) {
            // Lock the report row — the double-verify serialization point
            // (two concurrent verifications: exactly one winner, the second
            // re-reads verified and rejects with zero side effects).
            $locked = DamageReport::whereKey($report->id)->lockForUpdate()->first();

            if (! $locked) {
                throw ValidationException::withMessages([
                    'report' => __('Damage report :number no longer exists.', ['number' => $report->report_number]),
                ]);
            }

            // Re-verify AFTER the lock: only a pending report can be verified.
            if ($locked->status !== DamageReport::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'status' => __('Only a pending damage report can be verified (report :number is :status).', [
                        'number' => $locked->report_number,
                        'status' => $locked->status,
                    ]),
                ]);
            }

            // The fact record — NO movement, NO garment touch.
            $locked->update([
                'status' => DamageReport::STATUS_VERIFIED,
                'verified_by' => $supervisor->id,
                'verified_at' => now(),
            ]);

            // Audit inside the transaction (fact + audit atomic). The notes
            // (findings) live in the audit trail — docs/03 §3.13 has no
            // verification-notes column by design.
            event(new AuditableEvent('damage.verify', [
                'category' => 'damaged_stock',
                'reference_type' => 'damage_report',
                'reference_id' => $locked->id,
                'previous_values' => [
                    'status' => DamageReport::STATUS_PENDING,
                ],
                'new_values' => [
                    'status' => DamageReport::STATUS_VERIFIED,
                    'verified_by' => $supervisor->id,
                    'verification_notes' => $notes,
                ],
                'reason' => $notes,
                'user_id' => $supervisor->id,
                'branch_id' => $locked->branch_id,
            ]));

            return $locked;
        });
    }

    /**
     * WF-12 step 3 — the supervisor's submission of a verified report to
     * Main Branch (docs/19 §3.7 decision 8, docs/20 §4.2 crux B).
     *
     * Sets disposition = send_to_main — the supervisor's submission fact. NO
     * garment movement: the garment stays `damaged` AT the reporting branch
     * under branch responsibility. The physical journey to Main Branch is a
     * signed hand-off (verified_by/verified_at), not a stock transfer — the
     * ledger says exactly what is true until Main Branch records custody with
     * the `inspection_start` movement (Session 5.3's startInspection:
     * damaged → under_inspection, to_branch = Main Branch). The transfer
     * pipeline is deliberately NOT used (the gate's rejected alternative).
     *
     * Guards: the report must be VERIFIED (routing without the signed
     * hand-off is refused) and its disposition must still be `pending`
     * (a routed/decided report cannot be re-routed).
     *
     * @param  DamageReport  $report  The verified report (authoritative state
     *                                re-read under the row lock).
     * @param  User  $supervisor  The submitting supervisor (damage.verify —
     *                            the same signed hand-off authority as
     *                            verification; own-branch scope, admin exempt).
     *
     * @throws AuthorizationException when $supervisor lacks damage.verify or
     *                                is outside the report's branch (non-admin)
     * @throws ValidationException when the report is not verified, or its
     *                             disposition was already decided (zero rows
     *                             written on every rejection)
     */
    public function routeToMain(DamageReport $report, User $supervisor): DamageReport
    {
        // ── Authorization ─────────────────────────────────────────────────
        // Routing is the verification's continuation — same token, same scope.
        if (! $supervisor->can('verify', $report)) {
            throw new AuthorizationException(__('You do not have permission to route damage reports to Main Branch.'));
        }

        if (! $supervisor->hasRole('main_branch_admin')
            && (int) $supervisor->assigned_branch_id !== (int) $report->branch_id) {
            throw new AuthorizationException(__('You can only route damage reports reported at your own branch.'));
        }

        return DB::transaction(function () use ($report, $supervisor) {
            // Lock the report row — the double-route serialization point.
            $locked = DamageReport::whereKey($report->id)->lockForUpdate()->first();

            if (! $locked) {
                throw ValidationException::withMessages([
                    'report' => __('Damage report :number no longer exists.', ['number' => $report->report_number]),
                ]);
            }

            // Re-verify the state guards AFTER the lock.
            if ($locked->status !== DamageReport::STATUS_VERIFIED) {
                throw ValidationException::withMessages([
                    'status' => __('Only a verified damage report can be routed to Main Branch (report :number is :status) — verification is the signed hand-off that authorizes routing.', [
                        'number' => $locked->report_number,
                        'status' => $locked->status,
                    ]),
                ]);
            }

            if ($locked->disposition !== DamageReport::DISPOSITION_PENDING) {
                throw ValidationException::withMessages([
                    'disposition' => __('Damage report :number was already routed or decided (disposition: :disposition).', [
                        'number' => $locked->report_number,
                        'disposition' => $locked->disposition,
                    ]),
                ]);
            }

            // The submission fact. NO garment movement (the honest-custody
            // model); disposition_by/disposition_at stay untouched — those
            // columns are the ADMIN's decision (Session 5.3).
            $locked->update([
                'disposition' => DamageReport::DISPOSITION_SEND_TO_MAIN,
            ]);

            // Audit inside the transaction.
            event(new AuditableEvent('damage.route', [
                'category' => 'damaged_stock',
                'reference_type' => 'damage_report',
                'reference_id' => $locked->id,
                'previous_values' => [
                    'disposition' => DamageReport::DISPOSITION_PENDING,
                ],
                'new_values' => [
                    'disposition' => DamageReport::DISPOSITION_SEND_TO_MAIN,
                    'routed_by' => $supervisor->id,
                ],
                'reason' => null,
                'user_id' => $supervisor->id,
                'branch_id' => $locked->branch_id,
            ]));

            return $locked;
        });
    }

    /**
     * WF-12 step 4 — Main Branch records CUSTODY of the routed garment
     * (Session 5.3, docs/19 §Session 5.3 deliverable 2).
     *
     * ONE transaction: lock the report row → re-verify the custody
     * preconditions AFTER the lock (the report must be VERIFIED — the signed
     * hand-off — and ROUTED, disposition = send_to_main; custody without the
     * branch's submission is refused) → lock the garment row → record the
     * `inspection_start` movement (`damaged → under_inspection`,
     * `to_branch = Main Branch`, `to_location_id` = Main Branch's inspection
     * area — the reporter branch's responsibility ends here) → flip the
     * report `verified → inspected` → audit `damage.inspect` inside the
     * transaction.
     *
     * The inspector IS the custody taker. Authorization is the
     * damage.disposition token (admin ONLY — inspection is the disposition
     * workflow's custody step; supervisors/online roles have no token and
     * are refused with the policy's 403) PLUS the Main-Branch-only context
     * assertion: a token holder whose assigned context is neither the
     * main_branch_admin role nor the Main Branch itself is refused — the
     * custody rule is structural, not accidental (defense in depth; no
     * non-admin role holds the token today, but roles are data and can
     * drift).
     *
     * @throws AuthorizationException when $inspector lacks damage.disposition
     *                                (the policy's inspect ability) or is not
     *                                Main-Branch custody
     * @throws ValidationException when the report is not verified, not
     *                             routed, or already inspected (names the
     *                             state; ZERO rows written), or the garment
     *                             is not `damaged` under the lock (drift —
     *                             the movement governance rejects with the
     *                             whole transaction rolled back)
     */
    public function startInspection(DamageReport $report, User $inspector): DamageReport
    {
        // ── Authorization ─────────────────────────────────────────────────
        // Policy: damage.disposition (admin only) via the inspect ability —
        // the disposition workflow's custody step.
        if (! $inspector->can('inspect', $report)) {
            throw new AuthorizationException(__('You do not have permission to inspect damage reports.'));
        }

        // Main-Branch-only context: the inspector IS the custody taker. The
        // main_branch_admin role IS Main-Branch authority (all-branch
        // admin); a hypothetical non-admin token holder assigned to a
        // non-Main branch is refused — the custody rule holds even if the
        // permission matrix ever drifts.
        $mainBranch = Branch::where('type', 'main')->first();

        if (! $mainBranch) {
            throw ValidationException::withMessages([
                'main_branch' => __('No Main Branch exists — damage-report custody cannot be recorded.'),
            ]);
        }

        $isMainBranchContext = $inspector->hasRole('main_branch_admin')
            || (int) $inspector->assigned_branch_id === (int) $mainBranch->id;

        if (! $isMainBranchContext) {
            throw new AuthorizationException(__('Damage-report inspection happens at Main Branch only — you are not Main Branch custody.'));
        }

        return DB::transaction(function () use ($report, $inspector, $mainBranch) {
            // 1. Lock the report row — the double-inspect serialization point.
            $locked = DamageReport::whereKey($report->id)->lockForUpdate()->first();

            if (! $locked) {
                throw ValidationException::withMessages([
                    'report' => __('Damage report :number no longer exists.', ['number' => $report->report_number]),
                ]);
            }

            // 2. Re-verify the custody preconditions AFTER the lock: the
            //    signed hand-off chain must be complete — VERIFIED (the
            //    branch supervisor's verification) and ROUTED
            //    (disposition = send_to_main). Custody of an unverified or
            //    unrouted report is refused with the state named.
            if ($locked->status !== DamageReport::STATUS_VERIFIED) {
                throw ValidationException::withMessages([
                    'status' => __('Only a verified damage report can be taken into Main Branch custody (report :number is :status).', [
                        'number' => $locked->report_number,
                        'status' => $locked->status,
                    ]),
                ]);
            }

            if ($locked->disposition !== DamageReport::DISPOSITION_SEND_TO_MAIN) {
                throw ValidationException::withMessages([
                    'disposition' => __('Only a report routed to Main Branch (send_to_main) can be taken into custody (report :number is :disposition) — routing is the branch\'s submission that precedes custody.', [
                        'number' => $locked->report_number,
                        'disposition' => $locked->disposition,
                    ]),
                ]);
            }

            // 3. Lock the garment row (document row FIRST, garment row
            //    SECOND — the global ordering; the movement mutates it).
            $garment = Garment::whereKey($locked->garment_id)->lockForUpdate()->first();

            if (! $garment) {
                throw ValidationException::withMessages([
                    'garment' => __('Garment :id referenced by this report no longer exists.', ['id' => $locked->garment_id]),
                ]);
            }

            // 4. The custody movement — damaged → under_inspection at Main
            //    Branch, seated in Main's inspection area. The movement map
            //    re-enforces `damaged` as the only legal from-status
            //    authoritatively (drift between report state and garment
            //    state rolls the whole transaction back with ZERO rows).
            $movement = $this->inventoryMovementService->record($garment, InventoryMovement::TYPE_INSPECTION_START, [
                'to_branch_id' => $mainBranch->id,
                'to_location_id' => $this->resolveInspectionArea($mainBranch)->id,
                'reference_type' => 'damage_report',
                'reference_id' => $locked->id,
                'performed_by' => $inspector->id,
                'notes' => 'Main Branch custody for '.$locked->report_number,
            ]);

            // 5. The report lifecycle: verified → inspected.
            $locked->update([
                'status' => DamageReport::STATUS_INSPECTED,
            ]);

            // 6. Audit inside the transaction (atomic with the business
            //    write — a rolled-back custody leaves no audit row).
            event(new AuditableEvent('damage.inspect', [
                'category' => 'damaged_stock',
                'reference_type' => 'damage_report',
                'reference_id' => $locked->id,
                'previous_values' => [
                    'status' => DamageReport::STATUS_VERIFIED,
                    'garment_status' => $movement->from_status,
                    'branch_id' => $movement->from_branch_id,
                ],
                'new_values' => [
                    'status' => DamageReport::STATUS_INSPECTED,
                    'garment_status' => $movement->to_status,
                    'to_branch_id' => $movement->to_branch_id,
                    'to_location_id' => $movement->to_location_id,
                    'movement_id' => $movement->id,
                    'inspected_by' => $inspector->id,
                ],
                'reason' => null,
                'user_id' => $inspector->id,
                'branch_id' => $mainBranch->id,
            ]));

            return $locked;
        });
    }

    /**
     * WF-12 step 5 — the ADMIN DISPOSITION MACHINE (Session 5.3, docs/19
     * §Session 5.3 deliverable 2). ONE transaction per outcome:
     *
     *   report row locked → state guards re-verified AFTER the lock →
     *   garment row locked → the outcome's governed movement recorded
     *   through InventoryMovementService (the single sanctioned write path)
     *   → the report stamped (disposition/disposition_by/disposition_at/
     *   disposition_notes, lifecycle status per outcome) → audit
     *   `damage.disposition` inside the transaction.
     *
     * Outcomes (the movement map is the authoritative transition rule — a
     * decision whose movement is illegal for the garment's committed status
     * rolls the WHOLE decision back with zero rows):
     *
     *   repair             → inspection_complete (custody REQUIRED:
     *                        under_inspection → available); report status =
     *                        disposed (lifecycle complete).
     *   return_to_supplier → return_to_supplier (damaged|under_inspection →
     *                        returned_to_supplier); the supplier-return FACT
     *                        in disposition_notes (supplier + reference —
     *                        REQUIRED, §3.7 decision 9); report status
     *                        UNCHANGED (the rejection loop keeps the row
     *                        open).
     *   clearance          → clearance_mark (damaged|under_inspection →
     *                        clearance); `is_clearance = true` written INSIDE
     *                        InventoryMovementService (the guard allow-list
     *                        constraint); report status UNCHANGED.
     *   keep_damaged       → NO movement (the garment stays `damaged`); the
     *                        damaged-stock holding location designation is
     *                        part of the SAME AUDIT STORY (ADR-020 — no
     *                        garment write without a movement; the
     *                        designation lives in the audit payload);
     *                        report status = disposed.
     *   dispose            → disposal (damaged|under_inspection → disposed,
     *                        TERMINAL); report status = disposed.
     *
     * Idempotency (state guard): a report with a decided disposition cannot
     * be re-decided — EXCEPT disposition = rejected_by_supplier (the
     * supplier-rejection loop's re-decision, WF-12 step 6). `DamageDispositionDecided`
     * fires ONLY after commit (ADR-021).
     *
     * @param  DamageReport  $report  The open report (verified or inspected;
     *                                authoritative state re-read under the row
     *                                lock).
     * @param  User  $admin  The deciding admin (damage.disposition — admin
     *                       ONLY via DamageReportPolicy::dispose).
     * @param  string  $disposition  One of DECIDABLE_DISPOSITIONS.
     * @param  string|null  $notes  The decision notes. REQUIRED (non-empty)
     *                              for return_to_supplier — the notes ARE the
     *                              supplier-return fact (supplier + reference).
     *
     * @throws AuthorizationException when $admin lacks damage.disposition
     * @throws ValidationException on an unknown disposition, a missing
     *                             supplier-return fact, a report whose state
     *                             cannot receive a decision (pending /
     *                             already decided / disposed — each named),
     *                             or a movement-illegal garment status
     *                             (all with ZERO rows written)
     */
    public function decideDisposition(DamageReport $report, User $admin, string $disposition, ?string $notes = null): DamageReport
    {
        // ── Authorization (policy — damage.disposition, admin ONLY) ───────
        if (! $admin->can('dispose', $report)) {
            throw new AuthorizationException(__('You do not have permission to decide damage dispositions.'));
        }

        $disposition = trim($disposition);

        if (! in_array($disposition, self::DECIDABLE_DISPOSITIONS, true)) {
            throw ValidationException::withMessages([
                'disposition' => __('Unknown disposition ":disposition". Decidable outcomes: :outcomes.', [
                    'disposition' => $disposition,
                    'outcomes' => implode(', ', self::DECIDABLE_DISPOSITIONS),
                ]),
            ]);
        }

        // The supplier-return FACT (§3.7 decision 9 — docs/20 §4.4 crux D):
        // the report row IS the supplier-return record, so a
        // return_to_supplier decision without the supplier + reference notes
        // would record nothing. Refused before any lock is taken.
        if ($disposition === DamageReport::DISPOSITION_RETURN_TO_SUPPLIER && trim((string) $notes) === '') {
            throw ValidationException::withMessages([
                'disposition_notes' => __('A return_to_supplier decision requires notes naming the supplier and reference — the report row is the supplier-return record.'),
            ]);
        }

        $decidedAt = now();

        [$locked, $movement, $holdingLocationId] = DB::transaction(function () use ($report, $admin, $disposition, $notes, $decidedAt) {
            // 1. Lock the report row — the double-decide serialization point.
            $locked = DamageReport::whereKey($report->id)->lockForUpdate()->first();

            if (! $locked) {
                throw ValidationException::withMessages([
                    'report' => __('Damage report :number no longer exists.', ['number' => $report->report_number]),
                ]);
            }

            // 2. State guards AFTER the lock.
            //
            //    Lifecycle: verification is the prerequisite for ANY
            //    decision (the signed hand-off), so only verified/inspected
            //    reports are decidable. `disposed` = lifecycle complete.
            if (! in_array($locked->status, [DamageReport::STATUS_VERIFIED, DamageReport::STATUS_INSPECTED], true)) {
                throw ValidationException::withMessages([
                    'status' => __('Only a verified or inspected damage report can receive a disposition (report :number is :status).', [
                        'number' => $locked->report_number,
                        'status' => $locked->status,
                    ]),
                ]);
            }

            //    Idempotency: a decided disposition is final — the ONLY
            //    re-decision path is the supplier-rejection loop
            //    (disposition = rejected_by_supplier, WF-12 step 6).
            $undecided = in_array($locked->disposition, [
                DamageReport::DISPOSITION_PENDING,
                DamageReport::DISPOSITION_SEND_TO_MAIN,
            ], true);
            $reOpenedByRejection = $locked->disposition === DamageReport::DISPOSITION_REJECTED_BY_SUPPLIER;

            if (! $undecided && ! $reOpenedByRejection) {
                throw ValidationException::withMessages([
                    'disposition' => __('Damage report :number already has a decided disposition (:disposition) — a decided report cannot be re-decided; the supplier-rejection path is the only re-decision.', [
                        'number' => $locked->report_number,
                        'disposition' => $locked->disposition,
                    ]),
                ]);
            }

            $previousStatus = $locked->status;
            $previousDisposition = $locked->disposition;

            // 3. Lock the garment row (document row FIRST, garment row
            //    SECOND — the global ordering).
            $garment = Garment::whereKey($locked->garment_id)->lockForUpdate()->first();

            if (! $garment) {
                throw ValidationException::withMessages([
                    'garment' => __('Garment :id referenced by this report no longer exists.', ['id' => $locked->garment_id]),
                ]);
            }

            // 4. The outcome's governed movement (or none, for keep_damaged).
            $movement = null;
            $holdingLocationId = null;

            switch ($disposition) {
                case DamageReport::DISPOSITION_REPAIR:
                    // REPAIR requires Main-Branch custody — the movement
                    // governance (under_inspection ONLY) re-enforces it
                    // authoritatively; a repair decision on a garment still
                    // `damaged` (custody not taken) rolls back with ZERO
                    // rows.
                    $movement = $this->inventoryMovementService->record($garment, InventoryMovement::TYPE_INSPECTION_COMPLETE, [
                        'reference_type' => 'damage_report',
                        'reference_id' => $locked->id,
                        'performed_by' => $admin->id,
                        'notes' => 'Disposition repair — '.$locked->report_number,
                    ]);
                    $newStatus = DamageReport::STATUS_DISPOSED;
                    break;

                case DamageReport::DISPOSITION_RETURN_TO_SUPPLIER:
                    $movement = $this->inventoryMovementService->record($garment, InventoryMovement::TYPE_RETURN_TO_SUPPLIER, [
                        'reference_type' => 'damage_report',
                        'reference_id' => $locked->id,
                        'performed_by' => $admin->id,
                        'notes' => 'Disposition return_to_supplier — '.$locked->report_number,
                    ]);
                    // The rejection loop (step 6) keeps this row OPEN —
                    // status unchanged by design.
                    $newStatus = $previousStatus;
                    break;

                case DamageReport::DISPOSITION_CLEARANCE:
                    // is_clearance = true is written INSIDE
                    // InventoryMovementService as the clearance_mark
                    // movement's context-driven field — this call performs
                    // NO garment write of its own (the guard allow-list
                    // constraint; GarmentWriterGuardTest green with NO
                    // allow-list change).
                    $movement = $this->inventoryMovementService->record($garment, InventoryMovement::TYPE_CLEARANCE_MARK, [
                        'reference_type' => 'damage_report',
                        'reference_id' => $locked->id,
                        'performed_by' => $admin->id,
                        'notes' => 'Disposition clearance — '.$locked->report_number,
                    ]);
                    $newStatus = $previousStatus;
                    break;

                case DamageReport::DISPOSITION_KEEP_DAMAGED:
                    // NO movement — the garment stays `damaged` exactly as
                    // the damage report left it (ADR-020: no garment write
                    // without a movement). The damaged-stock holding
                    // location designation is part of the same AUDIT story:
                    // it lands in this decision's audit payload
                    // (holding_location_id), never as a silent garment
                    // write.
                    $holdingLocationId = $this->resolveDamagedHoldingLocation($garment)?->id;
                    $newStatus = DamageReport::STATUS_DISPOSED;
                    break;

                case DamageReport::DISPOSITION_DISPOSE:
                    // TERMINAL: `disposed` appears in NO movement from-status
                    // list — the garment can never re-enter any workflow.
                    $movement = $this->inventoryMovementService->record($garment, InventoryMovement::TYPE_DISPOSAL, [
                        'reference_type' => 'damage_report',
                        'reference_id' => $locked->id,
                        'performed_by' => $admin->id,
                        'notes' => 'Disposition dispose — '.$locked->report_number,
                    ]);
                    $newStatus = DamageReport::STATUS_DISPOSED;
                    break;

                default:
                    // Unreachable (validated above) — kept total for the
                    // switch's sake.
                    throw ValidationException::withMessages([
                        'disposition' => __('Unknown disposition ":disposition".', ['disposition' => $disposition]),
                    ]);
            }

            // 5. Stamp the decision on the report row.
            $locked->update([
                'disposition' => $disposition,
                'disposition_by' => $admin->id,
                'disposition_at' => $decidedAt,
                'disposition_notes' => $notes,
                'status' => $newStatus,
            ]);

            // 6. Audit INSIDE the transaction — the full decision payload
            //    (the movement trail, the holding designation, the actor).
            event(new AuditableEvent('damage.disposition', [
                'category' => 'damaged_stock',
                'reference_type' => 'damage_report',
                'reference_id' => $locked->id,
                'previous_values' => [
                    'status' => $previousStatus,
                    'disposition' => $previousDisposition,
                    'garment_status' => $movement?->from_status ?? $garment->current_status,
                ],
                'new_values' => [
                    'status' => $newStatus,
                    'disposition' => $disposition,
                    'garment_status' => $movement?->to_status ?? $garment->current_status,
                    'garment_id' => $garment->id,
                    'movement_id' => $movement?->id,
                    'holding_location_id' => $holdingLocationId,
                    'disposition_by' => $admin->id,
                ],
                'reason' => $notes,
                'user_id' => $admin->id,
                'branch_id' => $locked->branch_id,
            ]));

            return [$locked, $movement, $holdingLocationId];
        });

        // ── ADR-021: the domain event fires ONLY after commit — a
        //    rolled-back decision dispatches nothing.
        event(new DamageDispositionDecided(
            reportId: $locked->id,
            disposition: $disposition,
            decidedBy: $admin->id,
        ));

        return $locked->fresh();
    }

    /**
     * WF-12 step 6 — the supplier REJECTED the returned garment (Session
     * 5.3, docs/19 §Session 5.3 deliverable 2). The loop closes ON THE SAME
     * report row: no new report, no new DMG number.
     *
     * ONE transaction: lock the report row → re-verify (disposition MUST be
     * return_to_supplier — a rejection of anything else is refused) → lock
     * the garment row → the Session 5.3 WIDENED `damage_report` movement
     * (`returned_to_supplier → damaged`) into the branch's damaged-stock
     * holding location (the movement's `to_location_id` — deliverable 3) →
     * the report stamped disposition = rejected_by_supplier with the reason
     * → audit `damage.rejection` inside the transaction.
     *
     * After this, the report is RE-DISPOSITIONABLE: a fresh admin decision
     * on the same row (decideDisposition accepts rejected_by_supplier as
     * the only re-decision entry). The first decision's audit history is
     * retained (append-only — nothing is ever rewritten).
     *
     * @throws AuthorizationException when $admin lacks damage.disposition
     * @throws ValidationException when the reason is empty, the report's
     *                             disposition is not return_to_supplier
     *                             (named), or the garment is not
     *                             `returned_to_supplier` under the lock
     *                             (drift — zero rows written)
     */
    public function recordSupplierRejection(DamageReport $report, User $admin, string $reason): DamageReport
    {
        // ── Authorization (policy — damage.disposition, admin ONLY) ───────
        if (! $admin->can('dispose', $report)) {
            throw new AuthorizationException(__('You do not have permission to record supplier rejections.'));
        }

        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'reason' => __('A supplier rejection reason is required.'),
            ]);
        }

        [$locked, $movement] = DB::transaction(function () use ($report, $admin, $reason) {
            // 1. Lock the report row — the rejection serialization point.
            $locked = DamageReport::whereKey($report->id)->lockForUpdate()->first();

            if (! $locked) {
                throw ValidationException::withMessages([
                    'report' => __('Damage report :number no longer exists.', ['number' => $report->report_number]),
                ]);
            }

            // 2. WF-12 step 6 is ONLY valid on supplier-return reports.
            if ($locked->disposition !== DamageReport::DISPOSITION_RETURN_TO_SUPPLIER) {
                throw ValidationException::withMessages([
                    'disposition' => __('Only a return_to_supplier disposition can be rejected by the supplier (report :number is :disposition).', [
                        'number' => $locked->report_number,
                        'disposition' => $locked->disposition,
                    ]),
                ]);
            }

            // 3. Lock the garment row (document row FIRST, garment row
            //    SECOND).
            $garment = Garment::whereKey($locked->garment_id)->lockForUpdate()->first();

            if (! $garment) {
                throw ValidationException::withMessages([
                    'garment' => __('Garment :id referenced by this report no longer exists.', ['id' => $locked->garment_id]),
                ]);
            }

            // 4. THE WIDENED damage_report movement — returned_to_supplier →
            //    damaged, into the damaged-stock holding location. The
            //    movement map (the union contract) re-enforces the
            //    from-status authoritatively; a garment that already left
            //    the supplier-return state rolls the whole rejection back
            //    with ZERO rows.
            $holdingLocation = $this->resolveDamagedHoldingLocation($garment);

            $movement = $this->inventoryMovementService->record($garment, InventoryMovement::TYPE_DAMAGE_REPORT, [
                'reference_type' => 'damage_report',
                'reference_id' => $locked->id,
                'to_location_id' => $holdingLocation?->id,
                'performed_by' => $admin->id,
                'notes' => 'Supplier rejection — '.$locked->report_number.': '.$reason,
            ]);

            // 5. The re-disposition fact — the SAME row flips to
            //    rejected_by_supplier (the loop's re-decision entry). The
            //    report stays lifecycle-open (status unchanged).
            $locked->update([
                'disposition' => DamageReport::DISPOSITION_REJECTED_BY_SUPPLIER,
                'disposition_by' => $admin->id,
                'disposition_at' => now(),
                'disposition_notes' => $reason,
            ]);

            // 6. Audit inside the transaction.
            event(new AuditableEvent('damage.rejection', [
                'category' => 'damaged_stock',
                'reference_type' => 'damage_report',
                'reference_id' => $locked->id,
                'previous_values' => [
                    'disposition' => DamageReport::DISPOSITION_RETURN_TO_SUPPLIER,
                    'garment_status' => $movement->from_status,
                ],
                'new_values' => [
                    'disposition' => DamageReport::DISPOSITION_REJECTED_BY_SUPPLIER,
                    'garment_status' => $movement->to_status,
                    'to_location_id' => $movement->to_location_id,
                    'movement_id' => $movement->id,
                    'rejection_reason' => $reason,
                    'rejected_by' => $admin->id,
                ],
                'reason' => $reason,
                'user_id' => $admin->id,
                'branch_id' => $locked->branch_id,
            ]));

            return [$locked, $movement];
        });

        // ── ADR-021: after commit — the rejection IS a re-decision fact
        //    (the event's payload contract covers rejected_by_supplier,
        //    Session 5.1).
        event(new DamageDispositionDecided(
            reportId: $locked->id,
            disposition: DamageReport::DISPOSITION_REJECTED_BY_SUPPLIER,
            decidedBy: $admin->id,
        ));

        return $locked->fresh();
    }

    /*
    |--------------------------------------------------------------------------
    | Location resolution (Session 5.3 deliverable 3 — no new location types)
    |--------------------------------------------------------------------------
    |
    | The `damaged` and `inspection` location TYPES exist since Phase 1
    | (StockLocation::TYPES). The disposition flow ASSIGNS the locations:
    | BranchSeeder provisions a damaged holding location per stock-holding
    | branch and Main Branch's inspection area; the resolvers below
    | firstOrCreate the row on first use — the seeder convention, idempotent
    | — so databases provisioned before Session 5.3 are covered on the fly
    | (long-lived correctness: the flow never fails for want of a location
    | row, and never invents a new type).
    |
    */

    /**
     * The damaged-stock holding location at the garment's current branch —
     * the `to_location_id` of the supplier-rejection re-entry movement and
     * the keep_damaged audit designation. firstOrCreate (idempotent; the
     * BranchSeeder provisioning is the normal path — this is the
     * robustness net for pre-5.3 databases).
     */
    protected function resolveDamagedHoldingLocation(Garment $garment): ?StockLocation
    {
        $branchId = $garment->current_branch_id;

        if (! $branchId) {
            return null;
        }

        $branch = Branch::find($branchId);

        return StockLocation::firstOrCreate(
            ['branch_id' => $branchId, 'code' => 'DAMAGED'],
            [
                'name' => ($branch?->name ?? 'Branch').' - Damaged Stock',
                'type' => 'damaged',
                'is_active' => true,
            ],
        );
    }

    /**
     * Main Branch's inspection area — the `to_location_id` of the custody
     * movement (startInspection). firstOrCreate (idempotent; BranchSeeder
     * provisions it for the main branch — this is the robustness net).
     */
    protected function resolveInspectionArea(Branch $mainBranch): StockLocation
    {
        return StockLocation::firstOrCreate(
            ['branch_id' => $mainBranch->id, 'code' => 'INSPECTION'],
            [
                'name' => $mainBranch->name.' - Inspection Area',
                'type' => 'inspection',
                'is_active' => true,
            ],
        );
    }
}
