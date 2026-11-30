<?php

namespace App\Modules\Returns\Models;

use App\Modules\Audit\Traits\Auditable;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Organization\Models\Branch;
use App\Modules\Purchasing\Models\SystemSetting;
use App\Modules\Sales\Models\SaleInvoice;
use App\Shared\Traits\HasBranchScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * SalesReturn — a customer return document (WF-10 physical / WF-11 online).
 *
 * CLASS NAME (the recorded Session 5.1 decision): `Return` is a PHP
 * reserved word and cannot be a class name, so the class is SalesReturn
 * while the TABLE stays exactly `returns` — docs/03 §3.9's table name is
 * NOT negotiable (docs/19 §Session 5.1 deliverable 3). The audit prefix
 * is 'return' (not 'sales_return') so audit actions land as
 * `return.create` / `return.update` in the `returns` category — the
 * vocabulary docs/19 §Session 5.0 deliverable 6 names.
 *
 * Lifecycle (docs/19 §3.7 decision 11 — the refund is a real two-phase
 * state machine):
 *   refund_status: pending → approved → completed, rejected as the side
 *   exit. A pending/rejected return NEVER changes stock; the garment
 *   restore (return_from_customer) fires at COMPLETION only (decision 14).
 *
 * Exchange modeling (docs/20 §4.1 crux A): an exchange is this document
 * PLUS a linked new, ordinary POS sale — replacement_sale_invoice_id
 * records the linkage (nullable; created by Session 5.4; the price
 * difference is the natural net of the two immutable documents and is
 * NEVER stored as an amount on the return).
 *
 * Refund rail record (Session 5.4 — WF-10 step 5c): refund_method names
 * the rail (PaymentMethod vocabulary — cash/bkash/nagad/bank_transfer/
 * card) and refund_reference carries the digital transaction id the rail
 * returned (bKash/Nagad/bank). The reference is REQUIRED for rails whose
 * payment_methods.requires_reference is true (honored by the service);
 * cash carries none (the ledger records custody — rails are operational,
 * docs/19 §3.7 decision 3). The column is the 5.4 migration's
 * documented docs/03-compatible extension.
 *
 * Origin: exactly one of original_sale_invoice_id (physical_pos) /
 * original_online_order_id (online) is populated per return_type.
 *
 * Branch scoping: HasBranchScope on branch_id (the PROCESSING branch) —
 * Main Branch Admin sees all branches, everyone else only their own.
 *
 * AUDIT: the Auditable trait writes `return.create` / `return.update`
 * entries (category 'returns') inside whatever transaction the model
 * write runs in — audit is atomic with the business write; a rolled-back
 * creation leaves no audit row.
 */
class SalesReturn extends Model
{
    use Auditable, HasBranchScope;

    protected string $auditPrefix = 'return';

    protected string $auditCategory = 'returns';

    /** docs/03 §3.9 — the class-name decision is recorded in the docblock. */
    protected $table = 'returns';

    // Return type (docs/03 §3.9 — enforced by the DB CHECK).
    public const TYPE_PHYSICAL_POS = 'physical_pos';

    public const TYPE_ONLINE = 'online';

    public const TYPES = [
        self::TYPE_PHYSICAL_POS,
        self::TYPE_ONLINE,
    ];

    // Refund status (docs/03 §3.9 — enforced by the DB CHECK).
    public const REFUND_STATUS_PENDING = 'pending';

    public const REFUND_STATUS_APPROVED = 'approved';

    public const REFUND_STATUS_REJECTED = 'rejected';

    public const REFUND_STATUS_COMPLETED = 'completed';

    public const REFUND_STATUSES = [
        self::REFUND_STATUS_PENDING,
        self::REFUND_STATUS_APPROVED,
        self::REFUND_STATUS_REJECTED,
        self::REFUND_STATUS_COMPLETED,
    ];

    protected $fillable = [
        'return_number',
        'return_type',
        'original_sale_invoice_id',
        'original_online_order_id',
        'branch_id',
        'processed_by',
        'customer_id',
        'total_refund_amount',
        'refund_method',
        'refund_reference',
        'refund_status',
        'approved_by',
        'approved_at',
        'return_reason',
        'is_defective',
        'replacement_sale_invoice_id',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'total_refund_amount' => 'decimal:2',
            'approved_at' => 'datetime',
            'completed_at' => 'datetime',
            'is_defective' => 'boolean',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Relations
    |--------------------------------------------------------------------------
    */

    public function items(): HasMany
    {
        // Explicit FK: Laravel's name-based guess ("return_item_id") does
        // not exist — the docs/03 §3.9 column is return_id.
        return $this->hasMany(ReturnItem::class, 'return_id');
    }

    public function originalSaleInvoice(): BelongsTo
    {
        return $this->belongsTo(SaleInvoice::class, 'original_sale_invoice_id');
    }

    /** The exchange-link column (docs/20 §4.1 crux A — set by Session 5.4). */
    public function replacementSaleInvoice(): BelongsTo
    {
        return $this->belongsTo(SaleInvoice::class, 'replacement_sale_invoice_id');
    }

    public function originalOnlineOrder(): BelongsTo
    {
        return $this->belongsTo(OnlineOrder::class, 'original_online_order_id');
    }

    /** The branch where the return is processed (HasBranchScope key). */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** The staff member who processed/initiated the return. */
    public function processor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /*
    |--------------------------------------------------------------------------
    | Status helpers
    |--------------------------------------------------------------------------
    */

    public function isPending(): bool
    {
        return $this->refund_status === self::REFUND_STATUS_PENDING;
    }

    public function isApproved(): bool
    {
        return $this->refund_status === self::REFUND_STATUS_APPROVED;
    }

    public function isRejected(): bool
    {
        return $this->refund_status === self::REFUND_STATUS_REJECTED;
    }

    public function isCompleted(): bool
    {
        return $this->refund_status === self::REFUND_STATUS_COMPLETED;
    }

    /**
     * Limit-aware approval eligibility (docs/19 §Session 5.1 deliverable 3
     * — the policy surface; the ENFORCEMENT point is ReturnService in
     * Session 5.4, under the return row lock).
     *
     * Rules (docs/19 §3.7 decision 7, docs/05 §4.1 matrix):
     *  - `return.approve.unlimited` (admin) approves any amount;
     *  - `return.approve.limited` (supervisor) approves up to the
     *    configured limit — system_settings key
     *    `returns.refund_approval_limit` (admin-editable) with
     *    config('nondon.refund_approval_limit') as the default fallback;
     *  - everyone else (including plain `return.initiate` holders) cannot
     *    approve at all.
     */
    public function canBeApprovedBy(User $user): bool
    {
        if ($user->can('return.approve.unlimited')) {
            return true;
        }

        if (! $user->can('return.approve.limited')) {
            return false;
        }

        return (float) $this->total_refund_amount <= self::refundApprovalLimit();
    }

    /**
     * The supervisor refund-approval limit (docs/19 §3.7 decision 7):
     * system_settings key `returns.refund_approval_limit` overrides the
     * config default `nondon.refund_approval_limit` (5000). Written by
     * ReturnLimitService (Session 5.4 — admin writes through the settings
     * surface); read here as the pure policy-surface helper.
     */
    public static function refundApprovalLimit(): float
    {
        $override = SystemSetting::getValue('returns.refund_approval_limit');

        if ($override !== null && $override !== '' && is_numeric($override)) {
            return (float) $override;
        }

        return (float) config('nondon.refund_approval_limit', 5000);
    }
}
