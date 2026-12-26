<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * SupplierPayment — the WF-23 payment document (docs/03 §3.15; data
 * model created in Session 6.1, the flow lands in 6.6 — docs/23
 * §Session 6.6). Lives in Purchasing: the token's own module — the
 * supplier domain has lived here since Phase 2 (docs/23 §3.7 decision 2;
 * there is no third module skeleton).
 *
 * Lifecycle (status CHECK enforced by the DB, migration 000098; docs/03
 * DEFAULT 'draft'):
 *
 *   draft → confirmed  (the MONEY event — 6.6: outstanding_balance
 *                       decrement + ONE `supplier_payment` debit on the
 *                       MAIN branch cash account, docs/23 §3.7 decision 10)
 *   confirmed → reversed (the append-only counter-row — a supplier_payment
 *                         CREDIT referencing the reversed payment; the
 *                         original row's status flips, NEVER deleted —
 *                         WF-23 step 9)
 *
 * amount <> 0 is DB-ENFORCED (migration 000098): a NEGATIVE payment is
 * the credit-note instrument (docs/23 §3.7 decision 11 — supplier-return
 * settlement linked to a damage_report; confirm reduces outstanding by
 * |amount| and writes NO cash row — no money physically moves); zero is
 * structurally meaningless (the cash-ledger mirror rule).
 *
 * Duplicate detection (6.6) queries the PARTIAL index
 * idx_supplier_payments_dup_check ((supplier_id, amount, payment_date)
 * WHERE status='confirmed') and FLAGS same-day/same-amount payments for
 * admin review — it never blocks (decision 10; legitimate same-day
 * installments exist). The flag is `needs_review` (migration 000099).
 *
 * Session 6.6 additions (migration 000099 — docs/03-compatible extension
 * columns, the refund_reference precedent): `needs_review` (above),
 * `reversal_reason` (WF-23 step 9 — the original row carries the reason
 * when its status flips to `reversed`; the money correction is the
 * append-only ledger counter-row), `damage_report_id` (decision 11 — the
 * credit-note linkage to the supplier return it settles).
 *
 * CONFIRM subtracts |amount| from suppliers.outstanding_balance for BOTH
 * kinds — a payment settles what we owe, a credit note (supplier return)
 * settles what we owe too and may push the balance NEGATIVE (the supplier
 * owes us — decision 10b, deliberately). Only a positive payment writes a
 * cash row (the main-branch debit); a credit note moves no money.
 *
 * Timestamps are APP-SIDE service stamps (docs/23 §3.7 decision 16);
 * docs/03 §3.15 defines created_at only, so the model runs
 * $timestamps = false.
 */
class SupplierPayment extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_REVERSED = 'reversed';

    public $timestamps = false;

    protected $fillable = [
        'payment_number',
        'supplier_id',
        'purchase_id',
        'amount',
        'payment_method',
        'reference_number',
        'payment_date',
        'recorded_by',
        'confirmed_by',
        'confirmed_at',
        'status',
        'notes',
        'created_at',
        'needs_review',
        'reversal_reason',
        'damage_report_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payment_date' => 'date',
            'confirmed_at' => 'datetime',
            'created_at' => 'datetime',
            'needs_review' => 'boolean',
            'damage_report_id' => 'integer',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** The optional purchase link (a payment may settle across purchases). */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    /** The supplier return a credit note settles (decision 11). */
    public function damageReport(): BelongsTo
    {
        return $this->belongsTo(DamageReport::class);
    }

    /** A credit note — a NEGATIVE payment (decision 11): no cash row on confirm. */
    public function isCreditNote(): bool
    {
        return round((float) $this->amount, 2) < 0;
    }

    /** The admin who recorded the draft (WF-23 step 1). */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** The admin who confirmed — the money event's actor (WF-23 step 3). */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
