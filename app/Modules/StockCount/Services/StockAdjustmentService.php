<?php

namespace App\Modules\StockCount\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\StockLocation;
use App\Modules\StockCount\Events\StockAdjustmentDecided;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Models\StockCountLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * StockAdjustmentService — WF-19 as a service (docs/25 §Session 7.4; the
 * admin's explicit, reasoned, per-line decisions — the ONLY writers of
 * `stock_adjustment` and `recovery` movements, decision 4).
 *
 * A count's discrepancy line is decided ONCE (uq_stock_adjustments_line_
 * decided — one row per line, created as `approved` or `rejected`):
 *
 *   approve → the stock_adjustments row (type + from/to state) AND the
 *             governed movement under the garment lock, in ONE transaction:
 *               missing        → write_off (`stock_adjustment` → disposed)
 *                              | restore (`recovery`: missing → available at
 *                              the branch where it was found — the row's
 *                              missing_movement_id points at the original
 *                              missing report, decision 6)
 *               unexpected     → status_change | location_change | write_off
 *               wrong_location → location_change
 *               wrong_status   → status_change
 *             (decision 4's mapping; the type is the admin's choice within
 *             the line's allowed set, the targets are validated by name
 *             BEFORE the lock, the registry's from-set re-validated under it)
 *   reject  → the row `rejected` with the mandatory reason; the garment
 *             UNTOUCHED (WF-19 step 4 "the garment remains in its pre-count
 *             state").
 *
 * Every movement goes through InventoryMovementService::record() (ADR-020)
 * — reference `stock_adjustment` + the row id, performed_by the admin, notes
 * the reason. Audit `stock.adjustment.approve` / `stock.adjustment.reject`
 * INSIDE; `StockAdjustmentDecided` AFTER.
 *
 * Authority: the Main Branch Admin ONLY (`inventory.adjust.approve` — the
 * BRD's fraud rule "only the Main Branch Admin approves adjustments"); the
 * count must be `submitted` (the supervisor's reasons are the input the
 * admin decides against).
 *
 * THE STATUS_CHANGE TARGETS are the corrections a COUNT may mean —
 * available, clearance, damaged, under_inspection, missing, returned_to_
 * supplier — never reserved/in_transit/sold/frozen (other flows own them)
 * and never disposed (that is a write_off). The REGISTRY remains the
 * authority under the lock: a correction on a garment outside the type's
 * from-set (an in_transit garment a dispatch moved mid-count, for instance)
 * is refused by name — the owning flow must settle first.
 *
 * Out-of-count reports (WF-20 recovery, WF-21 misplaced — PROPOSED then
 * DECIDED pending rows) are decided by GarmentRecoveryService /
 * MisplacedGarmentService (Sessions 7.5/7.6) on this service's shared
 * shape; decide() here takes the count LINE — the plan's union signature
 * was split so each path's state guards stay legible (docs/25 execution
 * notes).
 */
class StockAdjustmentService
{
    public const DECISION_APPROVE = 'approve';

    public const DECISION_REJECT = 'reject';

    public const DECISIONS = [
        self::DECISION_APPROVE,
        self::DECISION_REJECT,
    ];

    /**
     * Decision 4's mapping — the adjustment types a discrepancy may be
     * corrected with (the admin chooses among them; the default is first).
     */
    public const TYPES_FOR_DISCREPANCY = [
        StockCountLine::DISCREPANCY_MISSING => [StockAdjustment::TYPE_WRITE_OFF, StockAdjustment::TYPE_RESTORE],
        StockCountLine::DISCREPANCY_UNEXPECTED => [StockAdjustment::TYPE_STATUS_CHANGE, StockAdjustment::TYPE_LOCATION_CHANGE, StockAdjustment::TYPE_WRITE_OFF],
        StockCountLine::DISCREPANCY_WRONG_LOCATION => [StockAdjustment::TYPE_LOCATION_CHANGE],
        StockCountLine::DISCREPANCY_WRONG_STATUS => [StockAdjustment::TYPE_STATUS_CHANGE],
    ];

    /**
     * The statuses a `status_change` may target — what a count correction
     * can mean: the sellable pair, the blocked stock states, `missing` (the
     * admin decides a found garment is in fact gone — flagged, findable
     * again through WF-20) and the supplier return. Reserved/in_transit/
     * sold/frozen belong to other flows; disposed is a write_off.
     */
    public const STATUS_CHANGE_TARGETS = [
        Garment::STATUS_AVAILABLE,
        Garment::STATUS_CLEARANCE,
        Garment::STATUS_DAMAGED,
        Garment::STATUS_UNDER_INSPECTION,
        Garment::STATUS_MISSING,
        Garment::STATUS_RETURNED_TO_SUPPLIER,
    ];

    public function __construct(
        protected InventoryMovementService $movements,
    ) {}

    /**
     * WF-19 steps 2-4 — the admin's decision on ONE discrepancy line of a
     * submitted count.
     *
     * @param  string  $decision  approve | reject
     * @param  array  $fields  {adjustment_type?: string, to_status?: string, to_branch_id?: int, to_location_id?: int}
     * @param  string|null  $note  the admin's reason (mandatory for a rejection; the approval's reason defaults to the supervisor's line reason)
     *
     * @throws StockCountException unauthorized / not_in_status / already_decided / invalid_adjustment / reason_required
     * @throws ValidationException the registry's refusal under the lock (a raced status change)
     */
    public function decide(StockCountLine $line, User $admin, string $decision, array $fields = [], ?string $note = null): StockAdjustment
    {
        if (! $admin->can('approve', StockAdjustment::class)) {
            throw StockCountException::unauthorized($admin, 'inventory.adjust.approve', 'deciding a stock adjustment');
        }

        $decision = strtolower(trim($decision));

        if (! in_array($decision, self::DECISIONS, true)) {
            throw StockCountException::invalidAdjustment('the decision is "approve" or "reject"');
        }

        $count = $line->stockCount;

        if ($count === null || $count->status !== StockCount::STATUS_SUBMITTED) {
            throw StockCountException::notInStatus($count?->count_number ?? ('line #'.$line->id), $count?->status ?? 'no count', [StockCount::STATUS_SUBMITTED]);
        }

        if ($line->discrepancy_type === StockCountLine::DISCREPANCY_NONE) {
            throw StockCountException::invalidAdjustment("line #{$line->id} carries no discrepancy — there is nothing to adjust");
        }

        $existing = StockAdjustment::where('stock_count_line_id', $line->id)->first();

        if ($existing !== null) {
            throw StockCountException::alreadyDecided($existing->id, $existing->status);
        }

        $note = trim((string) $note);
        $note = $note === '' ? null : $note;

        if ($decision === self::DECISION_REJECT && $note === null) {
            throw StockCountException::reasonRequired("the rejection of line #{$line->id} (".($line->garment?->barcode ?? '#'.$line->garment_id).') — WF-19 records every rejection WITH its reason');
        }

        // The shape resolves BEFORE the lock — every refusal named, zero rows.
        $type = $this->resolveType($line, $fields);
        $target = $decision === self::DECISION_APPROVE ? $this->resolveTarget($line, $type, $fields) : [];
        $reason = $note ?? $line->reason ?? __('Count :number discrepancy (:type)', ['number' => $count->count_number, 'type' => $line->discrepancy_type]);

        $adjustment = DB::transaction(function () use ($line, $admin, $decision, $count, $type, $target, $reason, $note) {
            // Decisions on one count serialize on the COUNT row; the state
            // is re-verified under it.
            $lockedCount = StockCount::whereKey($count->id)->lockForUpdate()->firstOrFail();

            if ($lockedCount->status !== StockCount::STATUS_SUBMITTED) {
                throw StockCountException::notInStatus($lockedCount->count_number, $lockedCount->status, [StockCount::STATUS_SUBMITTED]);
            }

            $existing = StockAdjustment::where('stock_count_line_id', $line->id)->first();

            if ($existing !== null) {
                throw StockCountException::alreadyDecided($existing->id, $existing->status);
            }

            $garment = Garment::whereKey($line->garment_id)->lockForUpdate()->firstOrFail();

            if ($decision === self::DECISION_APPROVE) {
                $movementType = $type === StockAdjustment::TYPE_RESTORE
                    ? InventoryMovement::TYPE_RECOVERY
                    : InventoryMovement::TYPE_STOCK_ADJUSTMENT;

                // The registry's from-set, re-read under the lock.
                if (! $this->movements->allowsFrom($movementType, $garment->current_status)) {
                    throw StockCountException::invalidAdjustment(sprintf(
                        'a %s on garment %s in status "%s" — the registry allows the correction from %s only; the owning flow must settle first (docs/25 §3.7 decision 4)',
                        $type,
                        $garment->barcode,
                        $garment->current_status,
                        implode(', ', $type === StockAdjustment::TYPE_RESTORE ? [Garment::STATUS_MISSING] : [Garment::STATUS_AVAILABLE, Garment::STATUS_CLEARANCE, Garment::STATUS_MISSING, Garment::STATUS_DAMAGED])
                    ));
                }
            }

            $row = $this->createRow($line, $count, $garment, $admin, $decision, $type, $target, $reason, $note);

            if ($decision === self::DECISION_APPROVE) {
                $this->applyApproved($row, $garment, $admin, $reason);
            }

            $this->auditDecision($row, $line, $garment, $admin, $decision, $note);

            return $row;
        });

        // Domain event AFTER the commit only (ADR-021).
        event(new StockAdjustmentDecided(
            adjustmentId: (int) $adjustment->id,
            garmentId: (int) $line->garment_id,
            adjustmentType: $type,
            approved: $decision === self::DECISION_APPROVE,
            decidedBy: (int) $admin->id,
        ));

        return $adjustment->fresh();
    }

    /*
    |--------------------------------------------------------------------------
    | Shape resolution (pre-lock, every refusal named)
    |--------------------------------------------------------------------------
    */

    /**
     * The adjustment type: the admin's choice within the line's allowed set
     * (decision 4), or the default for the discrepancy (write_off for a
     * missing garment, status_change for unexpected / wrong_status,
     * location_change for wrong_location).
     */
    protected function resolveType(StockCountLine $line, array $fields): string
    {
        $allowed = self::TYPES_FOR_DISCREPANCY[$line->discrepancy_type];
        $type = $fields['adjustment_type'] ?? $allowed[0];

        if (! in_array($type, StockAdjustment::TYPES, true)) {
            throw StockCountException::invalidAdjustment(sprintf('unknown adjustment type "%s" (docs/03 §3.12: status_change, location_change, write_off, restore)', $type));
        }

        if (! in_array($type, $allowed, true)) {
            throw StockCountException::invalidAdjustment(sprintf(
                'the %s adjustment does not correct %s %s discrepancy — allowed: %s (docs/25 §3.7 decision 4)',
                $type,
                str_starts_with($line->discrepancy_type, 'unexpected') ? 'an' : 'a',
                $line->discrepancy_type,
                implode(', ', $allowed)
            ));
        }

        return $type;
    }

    /**
     * The movement's target for an APPROVAL:
     *   write_off      → disposed, where the garment is;
     *   restore        → available at the branch where it was found (to_branch_id
     *                    required, to_location_id optional and must belong
     *                    to that branch) — the row links the original missing
     *                    report (missing_movement_id);
     *   status_change  → to_status required, within STATUS_CHANGE_TARGETS,
     *                    where the garment is;
     *   location_change→ to_branch_id (default: the count's branch — the
     *                    garment was found on THIS sheet), to_location_id
     *                    (default: the line's stated physical location) which
     *                    must belong to the target branch.
     *
     * @return array{to_status?: string, to_branch_id?: int, to_location_id?: int}
     */
    protected function resolveTarget(StockCountLine $line, string $type, array $fields): array
    {
        switch ($type) {
            case StockAdjustment::TYPE_WRITE_OFF:
                return ['to_status' => Garment::STATUS_DISPOSED];

            case StockAdjustment::TYPE_RESTORE:
                $branchId = isset($fields['to_branch_id']) ? (int) $fields['to_branch_id'] : 0;

                if ($branchId <= 0 || Branch::whereKey($branchId)->doesntExist()) {
                    throw StockCountException::invalidAdjustment('a restore names to_branch_id — the branch where the missing garment was found (docs/25 §3.7 decision 4)');
                }

                $target = ['to_status' => Garment::STATUS_AVAILABLE, 'to_branch_id' => $branchId];

                if (isset($fields['to_location_id'])) {
                    $target['to_location_id'] = $this->assertLocationInBranch((int) $fields['to_location_id'], $branchId);
                }

                return $target;

            case StockAdjustment::TYPE_STATUS_CHANGE:
                $toStatus = $fields['to_status'] ?? null;

                if (! is_string($toStatus) || ! in_array($toStatus, self::STATUS_CHANGE_TARGETS, true)) {
                    throw StockCountException::invalidAdjustment(sprintf(
                        'a status_change names to_status among %s — reserved/in_transit/sold/frozen belong to other flows and disposed is a write_off (docs/25 §3.7 decision 4)',
                        implode(', ', self::STATUS_CHANGE_TARGETS)
                    ));
                }

                return ['to_status' => $toStatus];

            case StockAdjustment::TYPE_LOCATION_CHANGE:
                $branchId = isset($fields['to_branch_id']) ? (int) $fields['to_branch_id'] : (int) $line->stockCount->branch_id;

                if (Branch::whereKey($branchId)->doesntExist()) {
                    throw StockCountException::invalidAdjustment('a location_change names an existing to_branch_id');
                }

                $target = ['to_branch_id' => $branchId];

                $locationId = isset($fields['to_location_id'])
                    ? (int) $fields['to_location_id']
                    : $line->physical_location_id;

                if ($locationId !== null) {
                    $target['to_location_id'] = $this->assertLocationInBranch((int) $locationId, $branchId);
                }

                return $target;
        }

        throw StockCountException::invalidAdjustment("unhandled adjustment type {$type}");
    }

    protected function assertLocationInBranch(int $locationId, int $branchId): int
    {
        $location = StockLocation::whereKey($locationId)->first();

        if ($location === null || (int) $location->branch_id !== $branchId) {
            throw StockCountException::invalidAdjustment(sprintf(
                'location #%d does not belong to branch #%d — the correction names where the garment IS (docs/25 §Session 7.4)',
                $locationId,
                $branchId
            ));
        }

        return $locationId;
    }

    /*
    |--------------------------------------------------------------------------
    | The transaction's writes
    |--------------------------------------------------------------------------
    */

    /**
     * The stock_adjustments row — created as `approved` or `rejected` (one
     * row per line; the UNIQUE backstop). from_* = the garment's state under
     * the lock BEFORE the movement; to_* = the resolved target on an
     * approval and NULL on a rejection (the rejected row records the TYPE
     * that was declined and the reason — never a target that was never
     * applied). The report side (submitted_by/at, evidence) mirrors the
     * count's submission.
     */
    protected function createRow(
        StockCountLine $line,
        StockCount $count,
        Garment $garment,
        User $admin,
        string $decision,
        string $type,
        array $target,
        string $reason,
        ?string $note,
    ): StockAdjustment {
        $now = now();

        $row = StockAdjustment::create([
            'stock_count_id' => $count->id,
            'garment_id' => $garment->id,
            'adjustment_type' => $type,
            'from_status' => $garment->current_status,
            'to_status' => $target['to_status'] ?? null,
            'from_branch_id' => $garment->current_branch_id,
            'to_branch_id' => $target['to_branch_id'] ?? null,
            'from_location_id' => $garment->current_location_id,
            'to_location_id' => $target['to_location_id'] ?? null,
            'reason' => mb_substr($reason, 0, 250),
            'submitted_by' => $count->verified_by,
            'submitted_at' => $count->submitted_at,
            'approved_by' => $decision === self::DECISION_APPROVE ? $admin->id : null,
            'approved_at' => $decision === self::DECISION_APPROVE ? $now : null,
            'status' => $decision === self::DECISION_APPROVE ? StockAdjustment::STATUS_APPROVED : StockAdjustment::STATUS_REJECTED,
            'rejected_by' => $decision === self::DECISION_REJECT ? $admin->id : null,
            'rejected_at' => $decision === self::DECISION_REJECT ? $now : null,
            'rejection_reason' => $decision === self::DECISION_REJECT ? $note : null,
            'stock_count_line_id' => $line->id,
            'evidence_path' => $line->evidence_path,
            'missing_movement_id' => $type === StockAdjustment::TYPE_RESTORE
                ? $this->latestMissingReportId($garment)
                : null,
            'created_at' => $now,
        ]);

        return $row;
    }

    /** The garment's latest missing_report movement — the one a recovery references (decision 6). */
    protected function latestMissingReportId(Garment $garment): ?int
    {
        $movement = InventoryMovement::where('garment_id', $garment->id)
            ->where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)
            ->orderByDesc('id')
            ->first();

        return $movement !== null ? (int) $movement->id : null;
    }

    /**
     * The governed movement for an APPROVAL — through record() (ADR-020),
     * referenced to the adjustment row.
     */
    protected function applyApproved(StockAdjustment $row, Garment $garment, User $admin, string $reason): void
    {
        $this->movements->record(
            $garment,
            $row->adjustment_type === StockAdjustment::TYPE_RESTORE
                ? InventoryMovement::TYPE_RECOVERY
                : InventoryMovement::TYPE_STOCK_ADJUSTMENT,
            [
                'to_status' => $row->to_status,
                'to_branch_id' => $row->to_branch_id,
                'to_location_id' => $row->to_location_id,
                'reference_type' => 'stock_adjustment',
                'reference_id' => $row->id,
                'performed_by' => $admin->id,
                'notes' => $reason,
            ],
        );
    }

    protected function auditDecision(StockAdjustment $row, StockCountLine $line, Garment $garment, User $admin, string $decision, ?string $note): void
    {
        event(new AuditableEvent($decision === self::DECISION_APPROVE ? 'stock.adjustment.approve' : 'stock.adjustment.reject', [
            'category' => 'stock_count',
            'reference_type' => 'stock_adjustment',
            'reference_id' => $row->id,
            'new_values' => [
                'adjustment_id' => $row->id,
                'stock_count_id' => $row->stock_count_id,
                'stock_count_line_id' => $line->id,
                'garment_id' => $garment->id,
                'barcode' => $garment->barcode,
                'discrepancy_type' => $line->discrepancy_type,
                'adjustment_type' => $row->adjustment_type,
                'from_status' => $row->from_status,
                'to_status' => $row->to_status,
                'to_branch_id' => $row->to_branch_id,
                'to_location_id' => $row->to_location_id,
                'reason' => $row->reason,
                'decision' => $decision,
                'status' => $row->status,
            ],
            'reason' => $note ?? $row->reason,
            'user_id' => $admin->id,
            'branch_id' => $row->stockCount?->branch_id,
        ]));
    }
}
