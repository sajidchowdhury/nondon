<?php

namespace App\Modules\Courier\Models;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CashTransaction — append-only cash ledger row (docs/03 §3.13).
 *
 * Phase 4's only writer: CourierSettlementService writes exactly ONE
 * 'courier_settlement' credit row per confirmed settlement, atomic with
 * the account-balance update. amount is signed (positive = credit into
 * the account, negative = debit out); balance_after snapshots the
 * account's fast-read balance immediately after this row.
 *
 * The settlement path touches ONLY 'courier_settlement'-type rows — the
 * Phase 6 boundary is asserted by a query-level test (no other type ever
 * appears from a settlement flow). Every other type in the docs/03
 * vocabulary belongs to a Phase 6 service that does not exist yet.
 *
 * @deferred(Phase 6): sale_collection, refund_disbursement, handover_out,
 * handover_in, expense, bank_deposit, adjustment, opening_balance,
 * supplier_payment, advance_receipt writers.
 */
class CashTransaction extends Model
{
    public const TYPE_COURIER_SETTLEMENT = 'courier_settlement';

    /** The ledger row references the settlement document. */
    public const REFERENCE_TYPE_SETTLEMENT = 'courier_settlement';

    public $timestamps = false;

    protected $fillable = [
        'cash_account_id',
        'transaction_type',
        'amount',
        'balance_after',
        'reference_type',
        'reference_id',
        'performed_by',
        'performed_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'balance_after' => 'decimal:2',
            'performed_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class, 'cash_account_id');
    }

    public function performer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}
