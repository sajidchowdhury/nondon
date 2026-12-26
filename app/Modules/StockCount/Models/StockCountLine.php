<?php

namespace App\Modules\StockCount\Models;

use App\Modules\Inventory\Models\Garment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\StockLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * StockCountLine — one line of the WF-17 snapshot / scan sheet (docs/03
 * §3.12; migration 2025_01_01_000101).
 *
 * The EXPECTED side is written from the LOCKED truth at initiation (7.2);
 * the PHYSICAL side is what the counter found (7.3, idempotent scans —
 * UNIQUE(stock_count_id, garment_id) is the structural backstop). A line
 * with `expected_status` NULL marks "unexpected" — a garment found that
 * the snapshot did not expect (docs/25 §3.4).
 *
 * created_at only; app-side stamping (decision 13).
 */
class StockCountLine extends Model
{
    public const DISCREPANCY_NONE = 'none';

    public const DISCREPANCY_MISSING = 'missing';

    public const DISCREPANCY_UNEXPECTED = 'unexpected';

    public const DISCREPANCY_WRONG_LOCATION = 'wrong_location';

    public const DISCREPANCY_WRONG_STATUS = 'wrong_status';

    /**
     * The docs/03 §3.12 discrepancy vocabulary. `none` lines are the bulk —
     * the discrepant-lines index is PARTIAL on <> none (docs/26 §5.1).
     */
    public const DISCREPANCY_TYPES = [
        self::DISCREPANCY_NONE,
        self::DISCREPANCY_MISSING,
        self::DISCREPANCY_UNEXPECTED,
        self::DISCREPANCY_WRONG_LOCATION,
        self::DISCREPANCY_WRONG_STATUS,
    ];

    protected $fillable = [
        'stock_count_id',
        'garment_id',
        'expected_status',
        'expected_branch_id',
        'expected_location_id',
        'physical_status',
        'physical_location_id',
        'was_found',
        'discrepancy_type',
        'reason',
        'evidence_path',
        'created_at',
    ];

    protected $casts = [
        'was_found' => 'boolean',
    ];

    /**
     * docs/03 has created_at only — app-side stamping (decision 13).
     */
    public $timestamps = false;

    public function stockCount(): BelongsTo
    {
        return $this->belongsTo(StockCount::class, 'stock_count_id');
    }

    public function garment(): BelongsTo
    {
        return $this->belongsTo(Garment::class);
    }

    public function expectedBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'expected_branch_id');
    }

    public function expectedLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'expected_location_id');
    }

    public function physicalLocation(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'physical_location_id');
    }

    /**
     * An unexpected line: the snapshot had no expectation for this garment
     * (expected_status NULL — it became present during the count, or the
     * scan found a garment outside the selective scope).
     */
    public function isUnexpected(): bool
    {
        return $this->expected_status === null;
    }

    /**
     * Any line the supervisor must reason at submission (the non-none
     * vocabulary — each discrepant line carries a mandatory reason).
     */
    public function isDiscrepant(): bool
    {
        return $this->discrepancy_type !== self::DISCREPANCY_NONE;
    }
}
