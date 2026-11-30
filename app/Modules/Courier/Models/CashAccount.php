<?php

namespace App\Modules\Courier\Models;

use App\Modules\Organization\Models\Branch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CashAccount — the minimal Phase 4 cash surface (docs/03 §3.13 as trimmed
 * by the Phase 4 hand-off, docs/17 §3.6 decision 5).
 *
 * Phase 4 creates exactly ONE kind of account: the ONLINE CHANNEL account
 * (account_type 'online_channel', branch = the online channel branch,
 * seeded by BranchSeeder). It is the credit target of every courier
 * settlement's net amount (WF-16 step 4c).
 *
 * current_balance is the fast-read mirror of the cash_transactions ledger;
 * its ONLY mutator is CourierSettlementService's confirm transaction
 * (row-locked account update + ledger row written atomically together).
 *
 * @deferred(Phase 6): salesperson / branch account types, handovers,
 * closings, expenses, supplier payments, discrepancy resolution — Phase 6
 * owns the full cash module (the commented CashServiceProvider slot in
 * AppServiceProvider is its registration point). If Phase 6 moves these
 * models to a Cash module, this class moves with its table — the
 * settlement references it by the cash_transactions ledger, never by
 * class name in stored data.
 */
class CashAccount extends Model
{
    public const TYPE_ONLINE_CHANNEL = 'online_channel';

    protected $fillable = [
        'account_type',
        'branch_id',
        'current_balance',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'current_balance' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
