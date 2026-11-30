<?php

namespace App\Modules\DamagedStock\Models;

use App\Modules\Audit\Traits\Auditable;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Organization\Models\Branch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * DamageReport — a damaged-garment report (WF-12).
 *
 * THE ROUTING DOCUMENT (docs/19 §3.7 decision 8, docs/20 §4.2 crux B):
 * the report row itself carries the supervisor's signed hand-off
 * (verified_by/verified_at) and the admin's disposition decision. Damaged
 * garments travel to Main Branch under branch responsibility — NO transfer
 * request, NO transfer-pipeline widening; Main Branch records custody with
 * the `inspection_start` movement when it physically receives the garment
 * (Session 5.3).
 *
 * THE SUPPLIER-RETURN RECORD TOO (docs/19 §3.7 decision 9, docs/20 §4.4
 * crux D): disposition = return_to_supplier (+ disposition_notes carrying
 * the supplier/reference) IS the supplier return record; supplier
 * rejection re-dispositions the SAME row (rejected_by_supplier). There is
 * deliberately NO supplier_returns table.
 *
 * Lifecycle (docs/03 §3.13):
 *   status: pending → verified (supervisor) → inspected (Main Branch) →
 *   disposed (terminal, after the disposition outcome lands).
 *   disposition: pending → send_to_main | repair | return_to_supplier |
 *   clearance | keep_damaged | dispose | rejected_by_supplier.
 *
 * Branch scoping: deliberately NO HasBranchScope — damaged-garment routing
 * crosses branches BY DESIGN (branch → Main Branch), so the module's read
 * surfaces scope by custody state, not just the reporting branch (docs/19
 * §3.5 branch-scope note; per-session read surfaces arrive in 5.8).
 *
 * Timestamps: docs/03 §3.13 defines reported_at ONLY (no created_at /
 * updated_at); the model sets $timestamps = false.
 *
 * AUDIT: the Auditable trait writes `damage_report.create` /
 * `damage_report.update` entries (category 'damaged_stock') — the
 * `damage.` prefix map in AuditService::inferCategory() is the safety net
 * for service-level actions (verified mapping, docs/19 §Session 5.0).
 */
class DamageReport extends Model
{
    use Auditable;

    public $timestamps = false;

    protected string $auditPrefix = 'damage_report';

    protected string $auditCategory = 'damaged_stock';

    protected $table = 'damage_reports';

    // Report lifecycle status (docs/03 §3.13 — enforced by the DB CHECK).
    public const STATUS_PENDING = 'pending';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_INSPECTED = 'inspected';

    public const STATUS_DISPOSED = 'disposed';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_VERIFIED,
        self::STATUS_INSPECTED,
        self::STATUS_DISPOSED,
    ];

    // Disposition vocabulary (docs/03 §3.13 — enforced by the DB CHECK;
    // the full eight-value state machine from day one).
    public const DISPOSITION_PENDING = 'pending';

    public const DISPOSITION_SEND_TO_MAIN = 'send_to_main';

    public const DISPOSITION_REPAIR = 'repair';

    public const DISPOSITION_RETURN_TO_SUPPLIER = 'return_to_supplier';

    public const DISPOSITION_CLEARANCE = 'clearance';

    public const DISPOSITION_KEEP_DAMAGED = 'keep_damaged';

    public const DISPOSITION_DISPOSE = 'dispose';

    public const DISPOSITION_REJECTED_BY_SUPPLIER = 'rejected_by_supplier';

    public const DISPOSITIONS = [
        self::DISPOSITION_PENDING,
        self::DISPOSITION_SEND_TO_MAIN,
        self::DISPOSITION_REPAIR,
        self::DISPOSITION_RETURN_TO_SUPPLIER,
        self::DISPOSITION_CLEARANCE,
        self::DISPOSITION_KEEP_DAMAGED,
        self::DISPOSITION_DISPOSE,
        self::DISPOSITION_REJECTED_BY_SUPPLIER,
    ];

    protected $fillable = [
        'report_number',
        'garment_id',
        'branch_id',
        'reported_by',
        'reported_at',
        'damage_description',
        'evidence_path',
        'verified_by',
        'verified_at',
        'disposition',
        'disposition_by',
        'disposition_at',
        'disposition_notes',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'reported_at' => 'datetime',
            'verified_at' => 'datetime',
            'disposition_at' => 'datetime',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Relations
    |--------------------------------------------------------------------------
    */

    public function garment(): BelongsTo
    {
        return $this->belongsTo(Garment::class);
    }

    /** The branch that REPORTED the damage (not the garment's custody). */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** The floor staff who reported the damage (WF-12 step 1). */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    /** The supervisor who verified the report (WF-12 step 2). */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /** The admin who decided the disposition (WF-12 steps 4-6). */
    public function dispositionBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disposition_by');
    }

    /*
    |--------------------------------------------------------------------------
    | Status helpers
    |--------------------------------------------------------------------------
    */

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isVerified(): bool
    {
        return $this->status === self::STATUS_VERIFIED;
    }

    public function isInspected(): bool
    {
        return $this->status === self::STATUS_INSPECTED;
    }

    public function isDisposed(): bool
    {
        return $this->status === self::STATUS_DISPOSED;
    }

    /** Display labels for the report lifecycle (Session 5.8 UI shares these). */
    public static function statusLabels(): array
    {
        return [
            self::STATUS_PENDING => __('Pending'),
            self::STATUS_VERIFIED => __('Verified'),
            self::STATUS_INSPECTED => __('Inspected'),
            self::STATUS_DISPOSED => __('Disposed'),
        ];
    }

    /** Display labels for the disposition vocabulary (Session 5.8 UI shares these). */
    public static function dispositionLabels(): array
    {
        return [
            self::DISPOSITION_PENDING => __('Pending'),
            self::DISPOSITION_SEND_TO_MAIN => __('Send to Main Branch'),
            self::DISPOSITION_REPAIR => __('Repair'),
            self::DISPOSITION_RETURN_TO_SUPPLIER => __('Return to supplier'),
            self::DISPOSITION_CLEARANCE => __('Move to clearance'),
            self::DISPOSITION_KEEP_DAMAGED => __('Keep damaged'),
            self::DISPOSITION_DISPOSE => __('Dispose'),
            self::DISPOSITION_REJECTED_BY_SUPPLIER => __('Rejected by supplier'),
        ];
    }
}
