<?php

namespace App\Modules\Courier\Models;

use App\Modules\Organization\Models\Branch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CashAccount — the minimal cash surface (docs/03 §3.13 as trimmed by the
 * Phase 4 hand-off, docs/17 §3.6 decision 5; widened by Session 5.4 per
 * docs/19 §3.7 decision 3 / docs/20 §4.3 crux C).
 *
 * TWO account kinds exist:
 *
 *  - 'online_channel' (Phase 4): the credit target of every courier
 *    settlement's net amount (WF-16 step 4c), seeded by BranchSeeder for
 *    the online-channel branch.
 *
 *  - 'branch' (Session 5.4): one per ACTIVE PHYSICAL branch — the debit
 *    source of every physical refund's `refund_disbursement` ledger row
 *    (WF-10 step 5b). WF-10's "debit salesperson's or branch cash
 *    account" is implemented as the BRANCH account debit: the money
 *    leaves the branch's custody regardless of rail (digital rails are
 *    operational — the ledger records custody). Seeded by the 5.4
 *    migration for existing databases AND by BranchSeeder (idempotent,
 *    firstOrCreate) for fresh installs.
 *
 * current_balance is the fast-read mirror of the cash_transactions ledger;
 * its ONLY mutators are the sanctioned writers under the account-row lock
 * (CourierSettlementService credits; Session 5.4's ReturnService debits) —
 * the balance and its ledger row can never drift. The mirror may sit
 * BELOW zero until Phase 6's sale_collection / handover writers record
 * the cash a branch physically holds — the documented minimal-cash
 * hand-off; debits are never refused for balance.
 *
 * @deferred(Phase 6): salesperson account types, handovers, closings,
 * expenses, supplier payments, discrepancy resolution — Phase 6 owns the
 * full cash module (the commented CashServiceProvider slot in
 * AppServiceProvider is its registration point). If Phase 6 moves these
 * models to a Cash module, this class moves with its table — the
 * settlement and the refund both reference it by the cash_transactions
 * ledger, never by class name in stored data.
 */
class CashAccount extends Model
{
    public const TYPE_ONLINE_CHANNEL = 'online_channel';

    /** Session 5.4 (WF-10 refunds) — one per active physical branch. */
    public const TYPE_BRANCH = 'branch';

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
