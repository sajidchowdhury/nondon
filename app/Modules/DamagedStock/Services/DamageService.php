<?php

namespace App\Modules\DamagedStock\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\DamagedStock\Events\DamageReported;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Organization\Models\FiscalYear;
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
 * Lock discipline (ADR-020 + the Phase 4 extension): garment rows are locked
 * SELECT ... FOR UPDATE inside the caller's transaction and re-validated
 * AFTER the lock; the damage_reports row is locked the same way for
 * verify/route (the double-verify / double-route serialization point — single
 * row, no ordering concern). Mutation happens ONLY through
 * InventoryMovementService (reportDamage) or plain document-row updates
 * (verify/route — fact records, no garment state involved).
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
            //    assumption).
            $report = DamageReport::create([
                'report_number' => $reportNumber,
                'garment_id' => $locked->id,
                'branch_id' => $locked->current_branch_id,
                'reported_by' => $reporter->id,
                'damage_description' => $description,
                'evidence_path' => $evidencePath,
                'status' => DamageReport::STATUS_PENDING,
                'disposition' => DamageReport::DISPOSITION_PENDING,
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
}
