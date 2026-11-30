<?php

namespace App\Modules\Returns\Models;

use App\Modules\Inventory\Models\Garment;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Sales\Models\SaleInvoiceItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ReturnItem — one returned garment line (docs/03 §3.9).
 *
 * One row per garment returned (the sale-side 1:1 garment granularity is
 * what makes the duplicate-return backstop a simple partial unique index
 * — docs/19 §3.7 decision 10). Exactly one origin link is populated per
 * item: sale_invoice_item_id (physical_pos) or online_order_item_id
 * (online). refund_amount is computed from the immutable invoice items at
 * initiation time (decision 14) — never from current prices.
 *
 * Disposition vocabulary (docs/03 §3.9, enforced by the DB CHECK):
 * restock | damaged | return_to_main | return_to_supplier | clearance —
 * default restock. The disposition is set by the workflow (5.4/5.6), not
 * at data-model creation; the defective path composes the damage module
 * (return restores → damage report re-blocks — decision 2, two governed
 * movements, never one custom transition).
 *
 * Timestamps: created_at ONLY (docs/03 §3.9 — append-only fact; the
 * migration has no updated_at), plus the documented returned_at extension
 * (when the physical garment was received back — WF-11 Path B receives
 * the garment days before the refund completes).
 */
class ReturnItem extends Model
{
    public $timestamps = false;

    protected $table = 'return_items';

    // Item disposition (docs/03 §3.9 — enforced by the DB CHECK).
    public const DISPOSITION_RESTOCK = 'restock';

    public const DISPOSITION_DAMAGED = 'damaged';

    public const DISPOSITION_RETURN_TO_MAIN = 'return_to_main';

    public const DISPOSITION_RETURN_TO_SUPPLIER = 'return_to_supplier';

    public const DISPOSITION_CLEARANCE = 'clearance';

    public const DISPOSITIONS = [
        self::DISPOSITION_RESTOCK,
        self::DISPOSITION_DAMAGED,
        self::DISPOSITION_RETURN_TO_MAIN,
        self::DISPOSITION_RETURN_TO_SUPPLIER,
        self::DISPOSITION_CLEARANCE,
    ];

    protected $fillable = [
        'return_id',
        'garment_id',
        'sale_invoice_item_id',
        'online_order_item_id',
        'refund_amount',
        'disposition',
        'returned_at',
    ];

    protected function casts(): array
    {
        return [
            'refund_amount' => 'decimal:2',
            'returned_at' => 'datetime',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Relations
    |--------------------------------------------------------------------------
    */

    public function return(): BelongsTo
    {
        return $this->belongsTo(SalesReturn::class, 'return_id');
    }

    public function garment(): BelongsTo
    {
        return $this->belongsTo(Garment::class);
    }

    public function saleInvoiceItem(): BelongsTo
    {
        return $this->belongsTo(SaleInvoiceItem::class);
    }

    public function onlineOrderItem(): BelongsTo
    {
        return $this->belongsTo(OnlineOrderItem::class);
    }
}
