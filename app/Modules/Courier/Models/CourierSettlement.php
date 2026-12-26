<?php

namespace App\Modules\Courier\Models;

use App\Modules\Audit\Traits\Auditable;
use App\Modules\Cash\Models\CashAccount; // Session 6.1 model move (Courier/Models → Cash/Models — the docblock's own instruction)
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * CourierSettlement — one reconciled courier COD statement (WF-16,
 * docs/03 §3.11; Session 4.8).
 *
 * Created by CourierSettlementService::confirmSettlement() in ONE
 * transaction (header + lines + order settlement + cash credit + audit).
 * There is no draft state: status starts (and in Phase 4 stays)
 * 'reconciled'; 'disputed'/'adjusted' are later investigation outcomes
 * (admin end-of-day review is Phase 9 — @deferred(Phase 9)).
 *
 * MONEY SEMANTICS (docs/17 §4.8): header totals are recomputed from the
 * lines server-side — the client-supplied header figures are never
 * trusted. net_amount_received is validated against the sum of the line
 * nets before anything is written (the statement net must reconcile with
 * its own lines). total_deductions is the derived balancing residual
 * (Σ collected − Σ charges − Σ fees − Σ nets — per-line deductions that
 * the docs/03 line schema carries no column for).
 *
 * REVENUE/CASH BOUNDARY (docs/17 §3.6 decision 10): dispatch (WF-9)
 * already recognized the SALE (garments sold via the sanctioned movement);
 * the settlement recognizes CASH ONLY — crediting the online channel
 * account. No garment is touched here, no second 'sale' movement is ever
 * written (asserted by test — the boundary guard).
 *
 * AUDIT: the Auditable trait writes courier_settlement.create entries
 * (category 'courier') atomic with the confirming transaction; the
 * explicit action audit `courier.settlement.reconcile` (full payload —
 * settlement number, per-line statuses, credited amount) is written by
 * the service in the same transaction.
 */
class CourierSettlement extends Model
{
    use Auditable;

    protected string $auditPrefix = 'courier_settlement';

    protected string $auditCategory = 'courier';

    public const STATUS_RECONCILED = 'reconciled';

    public const STATUS_DISPUTED = 'disputed';

    public const STATUS_ADJUSTED = 'adjusted';

    public const STATUSES = [
        self::STATUS_RECONCILED,
        self::STATUS_DISPUTED,
        self::STATUS_ADJUSTED,
    ];

    // Match statuses (docs/03 §3.11 — exact vocabulary).
    public const MATCH_MATCHED = 'matched';

    public const MATCH_UNMATCHED = 'unmatched';

    public const MATCH_SHORT = 'short';

    public const MATCH_EXCESS = 'excess';

    public const MATCH_DUPLICATE = 'duplicate';

    /** The statuses that CLAIM an order (the at-most-once settlement set). */
    public const CLAIMING_STATUSES = [
        self::MATCH_MATCHED,
        self::MATCH_SHORT,
        self::MATCH_EXCESS,
    ];

    protected $fillable = [
        'settlement_number',
        'online_channel_account_id',
        'settlement_date',
        'total_cod_collected',
        'total_courier_charges',
        'total_cod_fees',
        'total_deductions',
        'net_amount_received',
        'reconciled_by',
        'reconciled_at',
        'status',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'settlement_date' => 'date',
            'total_cod_collected' => 'decimal:2',
            'total_courier_charges' => 'decimal:2',
            'total_cod_fees' => 'decimal:2',
            'total_deductions' => 'decimal:2',
            'net_amount_received' => 'decimal:2',
            'reconciled_at' => 'datetime',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Relations
    |--------------------------------------------------------------------------
    */

    public function lines(): HasMany
    {
        return $this->hasMany(CourierSettlementLine::class);
    }

    /** The online-channel cash account this settlement credited. */
    public function cashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class, 'online_channel_account_id');
    }

    /** The online supervisor who reconciled the statement. */
    public function reconciler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reconciled_by');
    }

    /*
    |--------------------------------------------------------------------------
    | Display + investigation helpers
    |--------------------------------------------------------------------------
    */

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_DISPUTED => __('Disputed'),
            self::STATUS_ADJUSTED => __('Adjusted'),
            default => __('Reconciled'),
        };
    }

    /** @return array<string, string> every match status → display label */
    public static function matchStatusLabels(): array
    {
        return [
            self::MATCH_MATCHED => __('Matched'),
            self::MATCH_UNMATCHED => __('Unmatched'),
            self::MATCH_SHORT => __('Short'),
            self::MATCH_EXCESS => __('Excess'),
            self::MATCH_DUPLICATE => __('Duplicate'),
        ];
    }

    /**
     * The settlement carries discrepancies worth investigating (any
     * unmatched / short / excess / duplicate line) — the "disputed flag"
     * of the docs/17 §4.8 deliverable 4 list screen.
     */
    public function hasDiscrepancies(): bool
    {
        return $this->lines()
            ->whereIn('match_status', [
                self::MATCH_UNMATCHED,
                self::MATCH_SHORT,
                self::MATCH_EXCESS,
                self::MATCH_DUPLICATE,
            ])
            ->exists();
    }
}
