<?php

namespace App\Modules\Online\Models;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Transfers\Models\TransferRequest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * OnlineOrderItem — one ordered garment unit (ONE item = ONE garment; no
 * quantity column — docs/17 §3.6 decision 8).
 *
 * Status lifecycle (8 values — docs/03 §3.8): pending (creation, 4.1)
 * → transfer_requested (4.2 confirmation) → transfer_dispatched (4.5 sync)
 * → received_at_online (4.5 sync) → courier_dispatched (4.6) → delivered
 * (4.6); returned/refunded are Phase 5 exits. Transitions are one-way and
 * service-guarded — no direct status writes anywhere else.
 *
 * `source_branch_id` holds the system recommendation from creation time
 * (docs/17 §3.6 decision 7) — confirmation re-validates availability and
 * may still fail later (creation never hard-fails on zero availability).
 *
 * `garment_id` is nullable at creation; `transfer_request_id` links the
 * item to its ADR-006 transfer-backed reservation once confirmed (4.2).
 *
 * MANUAL RELEASE FLAGS (Session 4.3): `reservation_released_at` / `_by` /
 * `_reason` are written EXCLUSIVELY by OnlineOrderService::releaseReservation()
 * (permission `online.reservation.release`, reason-required, audited —
 * ADR-008's only non-transfer-lifecycle release path). The item status is
 * deliberately unchanged by a release (docs/03's enum is not extended);
 * the flags are the released marker. Order cancellation does not set them
 * — the transfer-lifecycle release path keeps its own trail.
 *
 * The table carries created_at only (docs/03 §3.8) — items are immutable
 * after creation except for the service-guarded status/linkage columns.
 */
class OnlineOrderItem extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_TRANSFER_REQUESTED = 'transfer_requested';

    public const STATUS_TRANSFER_DISPATCHED = 'transfer_dispatched';

    public const STATUS_RECEIVED_AT_ONLINE = 'received_at_online';

    public const STATUS_COURIER_DISPATCHED = 'courier_dispatched';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_REFUNDED = 'refunded';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_TRANSFER_REQUESTED,
        self::STATUS_TRANSFER_DISPATCHED,
        self::STATUS_RECEIVED_AT_ONLINE,
        self::STATUS_COURIER_DISPATCHED,
        self::STATUS_DELIVERED,
        self::STATUS_RETURNED,
        self::STATUS_REFUNDED,
    ];

    public $timestamps = false;

    protected $fillable = [
        'online_order_id',
        'garment_id',
        'product_id',
        'product_size_id',
        'source_branch_id',
        'transfer_request_id',
        'final_price',
        'status',
        'reservation_released_at',
        'reservation_released_by',
        'reservation_release_reason',
    ];

    protected function casts(): array
    {
        return [
            'final_price' => 'decimal:2',
            'created_at' => 'datetime',
            'reservation_released_at' => 'datetime',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Relations
    |--------------------------------------------------------------------------
    */

    public function order(): BelongsTo
    {
        return $this->belongsTo(OnlineOrder::class, 'online_order_id');
    }

    public function garment(): BelongsTo
    {
        return $this->belongsTo(Garment::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function productSize(): BelongsTo
    {
        return $this->belongsTo(ProductSize::class);
    }

    public function sourceBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'source_branch_id');
    }

    public function transferRequest(): BelongsTo
    {
        return $this->belongsTo(TransferRequest::class);
    }
}
