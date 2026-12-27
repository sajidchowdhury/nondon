<?php

namespace App\Modules\StockCount\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Organization\Models\Branch;
use App\Modules\StockCount\Events\GarmentRecoveryReported;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Support\EvidenceStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * GarmentRecoveryService — WF-20 as a service (docs/25 §Session 7.5,
 * decisions 5/6; ADR-033's record): the lifecycle's last open loop — a
 * `missing` garment (a
 * count's submission or a WF-7 transfer shortage wrote the missing report)
 * is FOUND, verified by a supervisor, and restored ONLY by the admin's
 * approval through a `recovery` movement. The original missing report is
 * linked forever (the row's missing_movement_id; the ledger shows both
 * rows, nothing deleted or overwritten).
 *
 * THE REPORT (WF-20 step 3a-d): the supervisor who physically verified the
 * garment files a PENDING `restore` adjustment (decision 5 — the proposed-
 * then-decided model; docs/03's `approved_by` became nullable in 7.1 for
 * exactly this row): the garment must be `missing` (the named refusal — a
 * recovery starts from a ledger missing report, not from a rumour), the
 * FOUND branch is where the verifier stands (their own branch; the admin
 * any; the online supervisor the channel), the explanation is mandatory,
 * the evidence is optional and private (the shared EvidenceStore), and
 * `missing_movement_id` is the garment's LATEST `missing_report` movement —
 * looked up once, stored on the row, never re-derived. One pending report
 * per garment (uq_stock_adjustments_one_pending_report — the backstop; the
 * garment row lock serializes concurrent reports and the loser gets the
 * named refusal). Audit `garment.recover` INSIDE with decision=reported;
 * `GarmentRecoveryReported` AFTER.
 *
 * THE DECISION (WF-20 step 3e-g) delegates to
 * StockAdjustmentService::decidePending() — ONE decision code path for
 * every adjustment (the recovery's `restore` type IS the WF-19 mapping):
 * approve → the `recovery` movement (`missing → available`, to_branch =
 * where it was found) under the garment lock, the row `approved`,
 * `GarmentRecovered` after; reject → the mandatory reason, the garment
 * STAYS missing. The admin ONLY.
 *
 * THE WRITE-OFF (deliverable 3) is StockAdjustmentService::writeOffMissing()
 * — a missing garment declared gone for good (`stock_adjustment` missing →
 * disposed) works from a count line (decide() on the line), a transfer
 * shortage or a rejected recovery report; this service owns the report and
 * the delegation, not the disposal.
 */
class GarmentRecoveryService
{
    public function __construct(
        protected StockAdjustmentService $adjustments,
        protected InventoryMovementService $movements,
    ) {}

    /**
     * WF-20 step 3a-d — the supervisor's verified recovery report: a
     * PENDING `restore` adjustment linked to the original missing report.
     *
     * @param  string  $explanation  mandatory — what was verified, where, by whom (WF-20 step 3d)
     * @param  UploadedFile|null  $evidence  optional, the PRIVATE disk (the shared EvidenceStore)
     * @param  int|null  $foundAtBranchId  where the garment was found; defaults to the supervisor's own branch
     *
     * @throws StockCountException unauthorized / not_your_branch / garment_not_missing / pending_report_exists / reason_required / evidence_rejected
     */
    public function report(Garment $garment, User $supervisor, string $explanation, ?UploadedFile $evidence = null, ?int $foundAtBranchId = null): StockAdjustment
    {
        if (! $supervisor->can('garment.recovery.submit')) {
            throw StockCountException::unauthorized($supervisor, 'garment.recovery.submit', 'reporting a recovery');
        }

        $foundBranch = $foundAtBranchId !== null
            ? Branch::find($foundAtBranchId)
            : Branch::find($supervisor->assigned_branch_id);

        if ($foundBranch === null) {
            throw StockCountException::invalidAdjustment('the recovery names the branch where the garment was found (foundAtBranchId, or the reporter\'s own branch)');
        }

        if (! $this->actOnBranch($supervisor, $foundBranch)) {
            throw StockCountException::notYourBranch($supervisor, $foundBranch);
        }

        $explanation = trim($explanation);

        if ($explanation === '') {
            throw StockCountException::reasonRequired(sprintf(
                'the recovery report for garment %s — the supervisor\'s verification is the report (WF-20 step 3d)',
                $garment->barcode ?? ('#'.$garment->id)
            ));
        }

        $evidencePath = $evidence !== null
            ? EvidenceStore::store($evidence, 'recovery-reports/'.$garment->id, 'report-'.now()->format('His'))
            : null;

        try {
            $row = DB::transaction(function () use ($garment, $supervisor, $explanation, $evidencePath, $foundBranch) {
                // The garment row lock serializes concurrent reports on one
                // garment; the state and the missing report are read under it.
                $locked = Garment::whereKey($garment->id)->lockForUpdate()->firstOrFail();

                if ($locked->current_status !== Garment::STATUS_MISSING) {
                    throw StockCountException::garmentNotMissing($locked->id);
                }

                $missingMovement = InventoryMovement::where('garment_id', $locked->id)
                    ->where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)
                    ->orderByDesc('id')
                    ->first();

                if ($missingMovement === null) {
                    throw StockCountException::garmentNotMissing($locked->id);
                }

                // The one-pending backstop's app-side mirror (the UNIQUE is
                // the structural backstop).
                $pending = StockAdjustment::where('garment_id', $locked->id)
                    ->where('status', StockAdjustment::STATUS_PENDING)
                    ->whereNull('stock_count_id')
                    ->first();

                if ($pending !== null) {
                    throw StockCountException::pendingReportExists($locked->id);
                }

                $now = now();

                $row = StockAdjustment::create([
                    'stock_count_id' => null,
                    'garment_id' => $locked->id,
                    'adjustment_type' => StockAdjustment::TYPE_RESTORE,
                    'from_status' => $locked->current_status,
                    'to_status' => Garment::STATUS_AVAILABLE,
                    'from_branch_id' => $locked->current_branch_id,
                    'to_branch_id' => $foundBranch->id,
                    'from_location_id' => $locked->current_location_id,
                    'to_location_id' => null,
                    'reason' => mb_substr($explanation, 0, 250),
                    'submitted_by' => $supervisor->id,
                    'submitted_at' => $now,
                    'status' => StockAdjustment::STATUS_PENDING,
                    'evidence_path' => $evidencePath,
                    'missing_movement_id' => (int) $missingMovement->id,
                    'created_at' => $now,
                ]);

                // Audit INSIDE the transaction — the REPORT half of the
                // recovery verb (decision=reported; the decide half carries
                // decision=approved|rejected on the same action).
                event(new AuditableEvent('garment.recover', [
                    'category' => 'inventory',
                    'reference_type' => 'stock_adjustment',
                    'reference_id' => $row->id,
                    'new_values' => [
                        'decision' => 'reported',
                        'adjustment_id' => $row->id,
                        'garment_id' => $locked->id,
                        'barcode' => $locked->barcode,
                        'adjustment_type' => StockAdjustment::TYPE_RESTORE,
                        'recorded_branch_id' => $locked->current_branch_id,
                        'found_branch_id' => $foundBranch->id,
                        'missing_movement_id' => (int) $missingMovement->id,
                        'has_evidence' => $evidencePath !== null,
                        'status' => StockAdjustment::STATUS_PENDING,
                    ],
                    'reason' => $explanation,
                    'user_id' => $supervisor->id,
                    'branch_id' => $foundBranch->id,
                ]));

                return $row;
            });
        } catch (Throwable $e) {
            EvidenceStore::delete($evidencePath);

            throw $e;
        }

        // Domain event AFTER the commit only (ADR-021).
        event(new GarmentRecoveryReported(
            garmentId: (int) $row->garment_id,
            adjustmentId: (int) $row->id,
            reportedBy: (int) $supervisor->id,
            foundBranchId: (int) $foundBranch->id,
        ));

        return $row->fresh();
    }

    /**
     * WF-20 step 3e-g — the admin's decision on a recovery report; ONE
     * decision code path for every adjustment (the shared decidePending).
     * See StockAdjustmentService::decidePending() for the guards, the
     * movement, the audit and the events.
     *
     * @param  string  $decision  approve | reject
     */
    public function decide(StockAdjustment $report, User $admin, string $decision, ?string $note = null): StockAdjustment
    {
        return $this->adjustments->decidePending($report, $admin, $decision, $note);
    }

    /**
     * The branch rule for the report half: the verifier stands at the found
     * branch — the admin any branch, an online-channel user the channel,
     * everyone else their own assigned branch.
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
