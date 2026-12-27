<?php

namespace App\Modules\StockCount\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\StockLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * StockAdjustment — the admin's per-line decision document AND the
 * out-of-count report (recovery WF-20 / misplaced WF-21) — docs/03 §3.12
 * + the decision-5 amendment (migration 2025_01_01_000102).
 *
 * PROPOSED then DECIDED (docs/25 §3.7 decision 5): a row is created
 * `pending` (submitted_by, reason, no approver yet) and stays pending
 * until the Main Branch Admin approves (→ the governed movement per
 * decision 4's mapping — status_change / location_change / write_off via
 * `stock_adjustment`, restore via `recovery`) or rejects (→ the named
 * refusal, the garment untouched). `approved_by` is NULLABLE — the
 * docs/03 amendment in the 7.1 commit.
 *
 * created_at only; app-side stamping (decision 13). NO business flow
 * writes this model in Session 7.1 — StockAdjustmentService is 7.4-7.6.
 */
class StockAdjustment extends Model
{
    public const TYPE_STATUS_CHANGE = 'status_change';

    public const TYPE_LOCATION_CHANGE = 'location_change';

    public const TYPE_WRITE_OFF = 'write_off';

    public const TYPE_RESTORE = 'restore';

    /**
     * The docs/03 §3.12 adjustment vocabulary (decision 4's movement
     * mapping: status_change|location_change|write_off → `stock_adjustment`
     * movements; restore → the `recovery` movement).
     */
    public const TYPES = [
        self::TYPE_STATUS_CHANGE,
        self::TYPE_LOCATION_CHANGE,
        self::TYPE_WRITE_OFF,
        self::TYPE_RESTORE,
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
    ];

    protected $fillable = [
        'stock_count_id',
        'garment_id',
        'adjustment_type',
        'from_status',
        'to_status',
        'from_branch_id',
        'to_branch_id',
        'from_location_id',
        'to_location_id',
        'reason',
        'submitted_by',
        'approved_by',
        'approved_at',
        'status',
        'submitted_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'stock_count_line_id',
        'evidence_path',
        'missing_movement_id',
        'created_at',
    ];

    /**
     * docs/03 has created_at only — app-side stamping (decision 13).
     */
    public $timestamps = false;

    /**
     * Session 7.8: the document's app-side stamps read back as Carbon — the
     * UI surfaces format them (the approval queue's filed-at / decided-at
     * columns, the garment page's pending/rejected states). Null stays null;
     * the 7.4-7.6 null-checks are unaffected.
     */
    protected function casts(): array
    {
        return [
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function stockCount(): BelongsTo
    {
        return $this->belongsTo(StockCount::class, 'stock_count_id');
    }

    public function garment(): BelongsTo
    {
        return $this->belongsTo(Garment::class);
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id');
    }

    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id');
    }

    public function fromLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'from_location_id');
    }

    public function toLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'to_location_id');
    }

    public function stockCountLine(): BelongsTo
    {
        return $this->belongsTo(StockCountLine::class, 'stock_count_line_id');
    }

    /**
     * The ORIGINAL missing report this adjustment recovers FROM (decision
     * 6 — the recovery references the append-only ledger row forever; the
     * ledger shows both rows and nothing is deleted or overwritten).
     */
    public function missingMovement(): BelongsTo
    {
        return $this->belongsTo(InventoryMovement::class, 'missing_movement_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /**
     * An out-of-count report: a recovery (WF-20) or misplaced (WF-21)
     * adjustment that exists OUTSIDE any count document — the one-pending-
     * per-garment backstop (uq_stock_adjustments_one_pending_report)
     * applies to exactly these rows.
     */
    public function isOutCountReport(): bool
    {
        return $this->stock_count_id === null;
    }
}
