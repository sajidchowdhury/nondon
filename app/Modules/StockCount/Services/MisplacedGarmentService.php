<?php

namespace App\Modules\StockCount\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Organization\Models\Branch;
use App\Modules\StockCount\Events\GarmentReportedMisplaced;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Support\EvidenceStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * MisplacedGarmentService — WF-21 as a service (docs/25 §Session 7.6;
 * decisions 5/7): a staff member scans a garment physically at THEIR
 * branch whose RECORDED branch is another one. "A valid barcode proves
 * identity, not authority": the finding branch never claims the garment —
 * the report makes it MISSING at the recorded branch the moment it lands
 * (the garment can never appear available at two branches), and the
 * location correction happens ONLY through the admin's approval of the
 * pending `location_change` adjustment (WF-21 step 5).
 *
 * THE REPORT (WF-21 steps 3a-b) — ONE transaction:
 *   1. the PENDING `location_change` adjustment row first (from_branch =
 *      the recorded branch, to_branch = the FOUND branch — where the
 *      reporter stands; from_status = to_status = the garment's
 *      pre-report sellable status: a LOCATION correction approves NO
 *      status change — the report's `missing` is the investigation state,
 *      not a business status; a `clearance` garment comes back clearance,
 *      never silently upgraded to `available`),
 *   2. the `missing_report` movement (`available|clearance → missing` AT
 *      THE RECORDED BRANCH — branch unchanged), its notes naming the
 *      found branch, its reference = `stock_adjustment` + the pending
 *      row's id (the ledger row and the report row point at each other
 *      through the reference, the recovery's decision-6 shape),
 *   3. the `garment.misplaced` audit INSIDE (category `inventory` — the
 *      pre-carried prefix map, StockCountAuditMappingTest); the row locks
 *      the garment first and every state check re-reads under the lock.
 *
 * The authority is `garment.missing.report` — ANY staff member, at any
 * branch (docs/25 §3.5; the StockAdjustmentPolicy::misplacedReport
 * comment): the found branch is where the REPORTER stands (their own
 * branch; the admin — branchless — names where they stand with
 * foundAtBranchId, the 7.5 recovery's parameter shape; a non-admin naming
 * a foreign branch is refused). The garment must be in a SELLABLE status
 * (`available|clearance`): a misplaced `reserved`/`in_transit` garment
 * belongs to its transfer (WF-7's shortage path), a `damaged` one to the
 * damage flow (WF-12), a `frozen` one to the count that froze it (WF-18),
 * a `missing` one to the recovery flow (WF-20) — refused BY NAME with the
 * pointer to the owning flow. One pending report per garment (the
 * one-pending backstop's app-side mirror; the UNIQUE is the structural
 * backstop). Evidence is optional and private (the shared EvidenceStore).
 * `GarmentReportedMisplaced` AFTER the commit only (ADR-021).
 *
 * THE DECISION (WF-21 steps 4-5) is NOT this service's — it rides the
 * shared StockAdjustmentService::decidePending() (ADR-033's misplaced
 * addendum completes the pair with ADR-032's ONE decision
 * code path for every adjustment): approve → the `stock_adjustment`
 * movement `missing → available|clearance` at the found branch (+ the
 * location the row carries); reject → the garment STAYS missing at the
 * recorded branch (the physical handling is decided offline). The tests
 * exercise the shared path directly.
 */
class MisplacedGarmentService
{
    public function __construct(
        protected InventoryMovementService $movements,
    ) {}

    /**
     * WF-21 steps 3a-b — the staff scan that finds a garment at the wrong
     * branch: the pending `location_change` report + the missing report on
     * the recorded branch, one transaction, the row created first.
     *
     * @param  string|null  $note  optional — what the reporter saw; a factual
     *                             default reason is composed when absent (the
     *                             adjustments row's reason is NOT NULL)
     * @param  UploadedFile|null  $evidence  optional, the PRIVATE disk (the shared EvidenceStore)
     * @param  int|null  $foundAtBranchId  where the garment was found; defaults to the reporter's own branch (the admin — branchless — names it)
     *
     * @throws StockCountException unauthorized / not_your_branch / garment_not_misplaced / garment_not_misplaceable / pending_report_exists / evidence_rejected
     */
    public function report(Garment $garment, User $reporter, ?string $note = null, ?UploadedFile $evidence = null, ?int $foundAtBranchId = null): StockAdjustment
    {
        if (! $reporter->can('garment.missing.report')) {
            throw StockCountException::unauthorized($reporter, 'garment.missing.report', 'reporting a misplaced garment');
        }

        $foundBranch = $foundAtBranchId !== null
            ? Branch::find($foundAtBranchId)
            : Branch::find($reporter->assigned_branch_id);

        if ($foundBranch === null) {
            throw StockCountException::invalidAdjustment('the misplaced report names the branch where the garment was found (foundAtBranchId, or the reporter\'s own branch)');
        }

        if (! $this->actOnBranch($reporter, $foundBranch)) {
            throw StockCountException::notYourBranch($reporter, $foundBranch);
        }

        $note = trim((string) $note);
        $note = $note === '' ? null : $note;

        $evidencePath = $evidence !== null
            ? EvidenceStore::store($evidence, 'misplaced-reports/'.$garment->id, 'report-'.now()->format('His'))
            : null;

        try {
            $row = DB::transaction(function () use ($garment, $reporter, $note, $evidencePath, $foundBranch) {
                // The garment row lock serializes the report against every
                // other garment writer (sales, transfers, counts, the
                // recovery reports); the state and the recorded branch are
                // read under it.
                $locked = Garment::whereKey($garment->id)->lockForUpdate()->firstOrFail();

                if ((int) $locked->current_branch_id === (int) $foundBranch->id) {
                    throw StockCountException::garmentNotMisplaced($locked->id, (int) $foundBranch->id);
                }

                // The one-pending backstop FIRST (the app-side mirror; the
                // UNIQUE is the structural backstop — the same mirror the
                // recovery report runs under the same lock). It precedes
                // the status check ON PURPOSE: the garment the report made
                // missing is missing BECAUSE of this pending row — the
                // one-pending refusal is the truthful one ("one undecided
                // report per garment"), not the status pointer to the
                // recovery flow.
                $pending = StockAdjustment::where('garment_id', $locked->id)
                    ->where('status', StockAdjustment::STATUS_PENDING)
                    ->whereNull('stock_count_id')
                    ->first();

                if ($pending !== null) {
                    throw StockCountException::pendingReportExists($locked->id);
                }

                if (! in_array($locked->current_status, [Garment::STATUS_AVAILABLE, Garment::STATUS_CLEARANCE], true)) {
                    throw StockCountException::garmentNotMisplaceable($locked->id, $locked->barcode ?? ('#'.$locked->id), $locked->current_status);
                }

                // The pre-report sellable status — the row approves a
                // LOCATION correction only; the report's `missing` is the
                // investigation state, and the approval restores exactly
                // this status (never silently upgrades a clearance garment).
                $sellableStatus = $locked->current_status;

                $reason = $note ?? sprintf(
                    'Misplaced garment found at %s — recorded at another branch; scanned by %s (WF-21 step 3a)',
                    $foundBranch->name,
                    $reporter->full_name ?? $reporter->username
                );

                $now = now();

                // 1. The PENDING report row FIRST — the missing_report
                //    movement below references it (the recovery's shape:
                //    the ledger row and the report row point at each other).
                $row = StockAdjustment::create([
                    'stock_count_id' => null,
                    'garment_id' => $locked->id,
                    'adjustment_type' => StockAdjustment::TYPE_LOCATION_CHANGE,
                    'from_status' => $sellableStatus,
                    'to_status' => $sellableStatus,
                    'from_branch_id' => $locked->current_branch_id,
                    'to_branch_id' => $foundBranch->id,
                    'from_location_id' => $locked->current_location_id,
                    'to_location_id' => null,
                    'reason' => mb_substr($reason, 0, 250),
                    'submitted_by' => $reporter->id,
                    'submitted_at' => $now,
                    'status' => StockAdjustment::STATUS_PENDING,
                    'evidence_path' => $evidencePath,
                    'missing_movement_id' => null, // the movement below does not exist yet; linked right after
                    'created_at' => $now,
                ]);

                // 2. The missing report AT THE RECORDED BRANCH — the garment
                //    is missing from where it SHOULD be the moment the
                //    report lands (WF-21 principle 7: never available at two
                //    branches). The branch is unchanged; the notes name the
                //    found branch; the reference is the pending row.
                $movement = $this->movements->record($locked, InventoryMovement::TYPE_MISSING_REPORT, [
                    'reference_type' => 'stock_adjustment',
                    'reference_id' => $row->id,
                    'performed_by' => $reporter->id,
                    'notes' => sprintf(
                        'Misplaced — found at %s%s',
                        $foundBranch->name,
                        $note !== null ? ': '.$note : ''
                    ),
                ]);

                // The row keeps the decision-6 link from birth: the ORIGINAL
                // missing report this location correction corrects FROM.
                $row->update(['missing_movement_id' => $movement->id]);

                // 3. Audit INSIDE the transaction (ADR-021) — category
                //    `inventory` (the pre-carried garment. prefix map).
                event(new AuditableEvent('garment.misplaced', [
                    'category' => 'inventory',
                    'reference_type' => 'stock_adjustment',
                    'reference_id' => $row->id,
                    'new_values' => [
                        'decision' => 'reported',
                        'adjustment_id' => $row->id,
                        'garment_id' => $locked->id,
                        'barcode' => $locked->barcode,
                        'adjustment_type' => StockAdjustment::TYPE_LOCATION_CHANGE,
                        'recorded_branch_id' => (int) $locked->current_branch_id,
                        'found_branch_id' => $foundBranch->id,
                        'recorded_status' => $sellableStatus,
                        'missing_movement_id' => (int) $movement->id,
                        'has_evidence' => $evidencePath !== null,
                        'status' => StockAdjustment::STATUS_PENDING,
                    ],
                    'reason' => $reason,
                    'user_id' => $reporter->id,
                    'branch_id' => $foundBranch->id,
                ]));

                return $row;
            });
        } catch (Throwable $e) {
            EvidenceStore::delete($evidencePath);

            throw $e;
        }

        // Domain event AFTER the commit only (ADR-021).
        event(new GarmentReportedMisplaced(
            garmentId: (int) $row->garment_id,
            recordedBranchId: (int) $row->from_branch_id,
            foundBranchId: (int) $row->to_branch_id,
            reportedBy: (int) $reporter->id,
        ));

        return $row->fresh();
    }

    /**
     * The branch rule for the report half: the reporter stands at the
     * found branch — the admin any branch (they name it), an
     * online-channel user the channel, everyone else their own assigned
     * branch (the 7.5 recovery's rule, verbatim — the same physical
     * situation, the same rule).
     */
    protected function actOnBranch(User $user, Branch $branch): bool
    {
        if ($user->hasRole('main_branch_admin')) {
            return true;
        }

        if ($user->is_online_channel) {
            return $branch->isOnlineChannel();
        }

        return (int) $user->assigned_branch_id === (int) $branch->id;
    }
}
