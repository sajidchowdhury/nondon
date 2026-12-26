<?php

namespace App\Modules\Cash\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CashAccount — the cash account surface (docs/03 §3.10; widened by
 * Session 6.1 per docs/23 §3.7 decision 8 / docs/24 §4.5 crux E).
 *
 * MOVED (Session 6.1): this class relocated Courier/Models → Cash/Models
 * per its own docblock's instruction (the Phase 4 hand-off note: "If
 * Phase 6 moves these models to a Cash module, this class moves with its
 * table"). The settlement and the refund both reference it by the
 * cash_transactions ledger, never by class name in stored data — the
 * move is one commit-scoped refactor with the full suite green proving
 * zero behavioral change.
 *
 * THREE account kinds exist:
 *
 *  - 'online_channel' (Phase 4): the credit target of every courier
 *    settlement's net amount (WF-16 step 4c), seeded by BranchSeeder for
 *    the online-channel branch.
 *
 *  - 'branch' (Session 5.4): one per ACTIVE PHYSICAL branch — the debit
 *    source of every physical refund's `refund_disbursement` ledger row
 *    (WF-10 step 5b) and, from Phase 6, the handover_in credit target
 *    (WF-13) and the expense/supplier-payment debit source. Seeded by the
 *    5.4 migration for existing databases AND by BranchSeeder (idempotent,
 *    firstOrCreate) for fresh installs.
 *
 *  - 'salesperson' (Session 6.1): one per USER, lazily provisioned at
 *    first touch — handover initiate (WF-13), the sale-collection
 *    listener (WF-14's premise), the admin browser. NEVER bulk-seeded:
 *    an account row for a user who will never hold cash is speculative
 *    data (docs/23 §3.7 decision 8). UNIQUE(account_type, user_id) makes
 *    duplicates structurally impossible; CashLedgerService::
 *    resolveSalespersonAccount() owns the race-safe creation.
 *
 * current_balance is the fast-read mirror of the cash_transactions ledger;
 * its ONLY mutators are the sanctioned writers under the account-row lock
 * (CashLedgerService — the ONE Phase 6 writer for the seven remaining
 * types — plus the two proven Phase 4/5 writers, CourierSettlementService
 * and ReturnService/OnlineReturnService, kept intact per docs/23 §3.7
 * decision 3). The balance and its ledger row can never drift. The mirror
 * may sit BELOW zero on a branch account until the handover writers
 * record the cash a branch physically holds — the documented minimal-cash
 * posture; debits are never refused for balance (ADR-025), with the ONE
 * exception of the handover initiate (a custody action — docs/23 §3.7
 * decision 6, 6.2's flow).
 */
class CashAccount extends Model
{
    public const TYPE_ONLINE_CHANNEL = 'online_channel';

    /** Session 5.4 (WF-10 refunds) — one per active physical branch. */
    public const TYPE_BRANCH = 'branch';

    /**
     * Session 6.1 (WF-13/WF-14 premise) — one per user, lazily
     * provisioned, race-safe (docs/23 §3.7 decision 8).
     */
    public const TYPE_SALESPERSON = 'salesperson';

    protected $fillable = [
        'account_type',
        'branch_id',
        'user_id',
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

    /** The salesperson account's owning user (NULL on branch/online rows). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
