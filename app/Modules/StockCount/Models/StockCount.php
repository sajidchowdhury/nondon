<?php

namespace App\Modules\StockCount\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Organization\Models\Branch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * StockCount — the WF-17 count document (docs/03 §3.12 + the decision-5
 * extension columns; migration 2025_01_01_000100).
 *
 * A STATUS MACHINE, not a balance writer (docs/25 §3.7 decision 3):
 * initiating, counting and completing write zero balance changes — the
 * count's only garment-state effects are the governed freeze/release
 * movements (7.2/7.4) and the missing reports applied at SUBMISSION
 * (decision 3) — every one of them through the ONE sanctioned garment
 * write path (ADR-020; the models never write garment state).
 *
 * Timestamps are stamped app-side by the flow services — the model exposes
 * no automatic timestamps (docs/03 has created_at only; decision 13).
 * NO business flow writes this model in Session 7.1 — data model only
 * (StockCountService is 7.2).
 */
class StockCount extends Model
{
    public const STATUS_PLANNED = 'planned';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COUNTED = 'counted';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    /**
     * The docs/03 §3.12 status vocabulary, in workflow order.
     */
    public const STATUSES = [
        self::STATUS_PLANNED,
        self::STATUS_IN_PROGRESS,
        self::STATUS_COUNTED,
        self::STATUS_SUBMITTED,
        self::STATUS_APPROVED,
        self::STATUS_REJECTED,
    ];

    /**
     * The OPEN statuses — a branch may hold at most ONE count in any of
     * these (7.2's named open-count refusal; the snapshot would otherwise
     * be ambiguous).
     */
    public const OPEN_STATUSES = [
        self::STATUS_PLANNED,
        self::STATUS_IN_PROGRESS,
        self::STATUS_COUNTED,
        self::STATUS_SUBMITTED,
    ];

    public const SCOPE_FULL = 'full';

    public const SCOPE_SELECTIVE = 'selective';

    public const SCOPE_TYPES = [
        self::SCOPE_FULL,
        self::SCOPE_SELECTIVE,
    ];

    public const FREEZE_NONE = 'none';

    public const FREEZE_FULL_BRANCH = 'full_branch';

    public const FREEZE_SELECTIVE = 'selective';

    public const FREEZE_TYPES = [
        self::FREEZE_NONE,
        self::FREEZE_FULL_BRANCH,
        self::FREEZE_SELECTIVE,
    ];

    protected $fillable = [
        'count_number',
        'branch_id',
        'scope_type',
        'scope_filter',
        'freeze_type',
        'freeze_started_at',
        'freeze_released_at',
        'expected_count',
        'physical_count',
        'discrepancy_count',
        'status',
        'initiated_by',
        'counted_by',
        'verified_by',
        'approved_by',
        'started_at',
        'completed_at',
        'submitted_at',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'created_at',
    ];

    protected $casts = [
        'scope_filter' => 'array',
        // Session 7.2: the document's app-side stamps (decision 13) read
        // back as Carbon — isFrozen()/freeze_started_at comparisons and
        // the 7.3/7.4 state checks compare datetimes, never raw strings.
        'freeze_started_at' => 'datetime',
        'freeze_released_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /**
     * docs/03 has created_at only — app-side stamping (decision 13).
     */
    public $timestamps = false;

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function initiatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
    }

    public function countedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counted_by');
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(StockCountLine::class);
    }

    /**
     * The count currently holds the freeze: a freeze started and not yet
     * released (WF-18; the release is 7.4). A `none`-freeze count is never
     * frozen by construction.
     */
    public function isFrozen(): bool
    {
        return $this->freeze_started_at !== null
            && $this->freeze_released_at === null;
    }

    /**
     * The open-count-guard vocabulary (7.2's one-open-count-per-branch
     * refusal; approved/rejected are terminal and free the branch).
     */
    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }
}
