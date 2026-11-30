<?php

namespace App\Modules\Online\Models;

use App\Modules\Audit\Traits\Auditable;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * OnlineOrder — an online-channel order entered by online staff (WF-8).
 *
 * Lifecycle (docs/03 §3.8, docs/04 WF-8/WF-9):
 *   pending_confirmation (Session 4.1 creation — a pure document write)
 *     → confirmed (4.2 pre-commit state within the confirm transaction)
 *     → transfers_pending (4.2 — all items have transfer requests reserved)
 *     → transfers_dispatched (4.5 sync) → transfers_received (4.5 — the
 *   ready-for-dispatch gate) → courier_dispatched (4.6 — garments sold via
 *   the sanctioned `sale` movement) → delivered (4.6)
 *   Side exits: cancelled (4.3), returned/refund_pending (Phase 5).
 *
 * Payment_status evolves INDEPENDENTLY of status (roadmap requirement):
 *   unpaid → advance_received (4.7, full advance only — recorded via
 *   OnlinePaymentService::recordAdvance) | cod_pending (4.7 — established
 *   at confirmation, Appendix B-3) → cod_settled (4.8 settlement);
 *   refunded / partially_refunded are Phase 5 exits. The transition map
 *   and its DB backstops live in OnlinePaymentService + migration 000073.
 *
 * AUDIT: the Auditable trait writes `online_order.create` / `online_order.update`
 * entries — via the model's explicit auditCategory ('online'), inside whatever
 * transaction the model write runs in (audit is atomic with the business
 * write; a rolled-back creation leaves no audit row).
 */
class OnlineOrder extends Model
{
    use Auditable;

    protected string $auditPrefix = 'online_order';

    protected string $auditCategory = 'online';

    // Order status (10 values — docs/03 §3.8; enforced by the DB CHECK).
    public const STATUS_PENDING_CONFIRMATION = 'pending_confirmation';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_TRANSFERS_PENDING = 'transfers_pending';

    public const STATUS_TRANSFERS_DISPATCHED = 'transfers_dispatched';

    public const STATUS_TRANSFERS_RECEIVED = 'transfers_received';

    public const STATUS_COURIER_DISPATCHED = 'courier_dispatched';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_REFUND_PENDING = 'refund_pending';

    public const STATUSES = [
        self::STATUS_PENDING_CONFIRMATION,
        self::STATUS_CONFIRMED,
        self::STATUS_TRANSFERS_PENDING,
        self::STATUS_TRANSFERS_DISPATCHED,
        self::STATUS_TRANSFERS_RECEIVED,
        self::STATUS_COURIER_DISPATCHED,
        self::STATUS_DELIVERED,
        self::STATUS_RETURNED,
        self::STATUS_CANCELLED,
        self::STATUS_REFUND_PENDING,
    ];

    // Payment status (6 values — evolves independently of order status).
    public const PAYMENT_STATUS_UNPAID = 'unpaid';

    public const PAYMENT_STATUS_ADVANCE_RECEIVED = 'advance_received';

    public const PAYMENT_STATUS_COD_PENDING = 'cod_pending';

    public const PAYMENT_STATUS_COD_SETTLED = 'cod_settled';

    public const PAYMENT_STATUS_REFUNDED = 'refunded';

    public const PAYMENT_STATUS_PARTIALLY_REFUNDED = 'partially_refunded';

    public const PAYMENT_STATUSES = [
        self::PAYMENT_STATUS_UNPAID,
        self::PAYMENT_STATUS_ADVANCE_RECEIVED,
        self::PAYMENT_STATUS_COD_PENDING,
        self::PAYMENT_STATUS_COD_SETTLED,
        self::PAYMENT_STATUS_REFUNDED,
        self::PAYMENT_STATUS_PARTIALLY_REFUNDED,
    ];

    // Payment method — advance is FULL advance only (docs/01 rule 22).
    public const PAYMENT_METHOD_ADVANCE = 'advance';

    public const PAYMENT_METHOD_COD = 'cod';

    public const PAYMENT_METHODS = [
        self::PAYMENT_METHOD_ADVANCE,
        self::PAYMENT_METHOD_COD,
    ];

    protected $fillable = [
        'order_number',
        'customer_id',
        'online_staff_id',
        'status',
        'payment_status',
        'payment_method',
        'advance_amount',
        'total_amount',
        'courier_name',
        'courier_tracking_number',
        'courier_dispatched_at',
        'delivered_at',
        'cancellation_reason',
        'advance_payment_method',
        'advance_payment_reference',
        'advance_received_at',
        // Session 5.6 — the refund evidence columns (migration 000074;
        // written ONLY by OnlinePaymentService::recordRefund, the map's
        // single authority — the same discipline as the advance triple).
        'refund_method',
        'refund_reference',
        'refund_amount',
        'refunded_at',
    ];

    protected function casts(): array
    {
        return [
            'advance_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'courier_dispatched_at' => 'datetime',
            'delivered_at' => 'datetime',
            'advance_received_at' => 'datetime',
            'refund_amount' => 'decimal:2',
            'refunded_at' => 'datetime',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Relations
    |--------------------------------------------------------------------------
    */

    public function items(): HasMany
    {
        return $this->hasMany(OnlineOrderItem::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** The online staff member who entered the order (WF-8 1b). */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'online_staff_id');
    }

    /*
    |--------------------------------------------------------------------------
    | Display labels (Session 4.4 UI)
    |--------------------------------------------------------------------------
    |
    | Human-readable status labels shared by the list and the order view.
    | The app has no translation files (the __('literal') convention), so
    | the canonical wording lives here — next to the state machine it
    | names — instead of being duplicated per view.
    */

    /** @return array<string, string> every status → display label */
    public static function statusLabels(): array
    {
        return [
            self::STATUS_PENDING_CONFIRMATION => __('Pending confirmation'),
            self::STATUS_CONFIRMED => __('Confirmed'),
            self::STATUS_TRANSFERS_PENDING => __('Transfers pending'),
            self::STATUS_TRANSFERS_DISPATCHED => __('Transfers dispatched'),
            self::STATUS_TRANSFERS_RECEIVED => __('Transfers received'),
            self::STATUS_COURIER_DISPATCHED => __('Courier dispatched'),
            self::STATUS_DELIVERED => __('Delivered'),
            self::STATUS_RETURNED => __('Returned'),
            self::STATUS_CANCELLED => __('Cancelled'),
            self::STATUS_REFUND_PENDING => __('Refund pending'),
        ];
    }

    /** @return array<string, string> every payment status → display label */
    public static function paymentStatusLabels(): array
    {
        return [
            self::PAYMENT_STATUS_UNPAID => __('Unpaid'),
            self::PAYMENT_STATUS_ADVANCE_RECEIVED => __('Advance received'),
            self::PAYMENT_STATUS_COD_PENDING => __('COD pending'),
            self::PAYMENT_STATUS_COD_SETTLED => __('COD settled'),
            self::PAYMENT_STATUS_REFUNDED => __('Refunded'),
            self::PAYMENT_STATUS_PARTIALLY_REFUNDED => __('Partially refunded'),
        ];
    }

    public function statusLabel(): string
    {
        return self::statusLabels()[$this->status] ?? ucfirst($this->status);
    }

    public function paymentStatusLabel(): string
    {
        return self::paymentStatusLabels()[$this->payment_status] ?? ucfirst($this->payment_status);
    }

    /*
    |--------------------------------------------------------------------------
    | Status helpers
    |--------------------------------------------------------------------------
    */

    public function isPendingConfirmation(): bool
    {
        return $this->status === self::STATUS_PENDING_CONFIRMATION;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    public function isDelivered(): bool
    {
        return $this->status === self::STATUS_DELIVERED;
    }
}
