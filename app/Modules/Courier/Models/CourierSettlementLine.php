<?php

namespace App\Modules\Courier\Models;

use App\Modules\Online\Models\OnlineOrder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CourierSettlementLine — one statement line of a courier settlement
 * (WF-16 step 3, docs/03 §3.11; Session 4.8).
 *
 * NO Auditable trait (the OnlineOrderItem convention — composite document
 * items are not individually audited): the settlement's explicit action
 * audit `courier.settlement.reconcile` carries the FULL per-line payload
 * (statuses, refs, amounts) inside the confirming transaction — the
 * authoritative, one-row trail. A per-line model-event audit would double
 * the noise with no investigative value beyond that payload.
 *
 * Match status (exact vocabulary, docs/03):
 *   matched    — COD order found (by tracking ref or order number), amount == order total
 *   short      — order found, collected < total → STILL settles (collected amount credited);
 *                the shortfall (total − collected) lives on THIS line for investigation
 *   excess     — order found, collected > total → settles likewise, surplus flagged here
 *   unmatched  — no matchable COD order for the reference (order id NULL — never lost)
 *   duplicate  — the order was already settled (prior settlement / earlier line) —
 *                the investigative record of the double claim (order id kept)
 *
 * Claim semantics: matched/short/excess CLAIM the order — the partial
 * unique index courier_settlement_lines_order_claim_unique enforces at
 * most one claiming line per order across the whole table (the
 * race-safe DB backstop behind the service's row-locked re-verification).
 */
class CourierSettlementLine extends Model
{
    protected $fillable = [
        'courier_settlement_id',
        'online_order_id',
        'courier_tracking_ref',
        'cod_collected',
        'courier_charge',
        'cod_fee',
        'net_amount',
        'match_status',
    ];

    protected function casts(): array
    {
        return [
            'cod_collected' => 'decimal:2',
            'courier_charge' => 'decimal:2',
            'cod_fee' => 'decimal:2',
            'net_amount' => 'decimal:2',
        ];
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(CourierSettlement::class, 'courier_settlement_id');
    }

    /** The matched COD order (null for unmatched lines). */
    public function order(): BelongsTo
    {
        return $this->belongsTo(OnlineOrder::class, 'online_order_id');
    }

    /** True for the statuses that claim (and settle) their order. */
    public function claimsOrder(): bool
    {
        return in_array($this->match_status, CourierSettlement::CLAIMING_STATUSES, true);
    }
}
