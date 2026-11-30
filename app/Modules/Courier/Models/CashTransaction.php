<?php

namespace App\Modules\Courier\Models;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CashTransaction — append-only cash ledger row (docs/03 §3.13).
 *
 * TWO sanctioned writers exist:
 *
 *  - CourierSettlementService (Phase 4): exactly ONE 'courier_settlement'
 *    credit row per confirmed settlement, atomic with the account-balance
 *    update. The settlement path touches ONLY 'courier_settlement'-type
 *    rows — the Phase 4 hand-off boundary is asserted by a query-level
 *    test (CourierSettlementTest — no other type ever appears from a
 *    settlement flow).
 *
 *  - ReturnService (Session 5.4, WF-10): ONE 'refund_disbursement' DEBIT
 *    row per completed physical refund (negative amount), written under
 *    the branch-account row lock AFTER the document/garment rows (the
 *    CourierSettlementService global lock ordering), `balance_after`
 *    computed under that lock. THE REFUND HAND-OFF BOUNDARY: the return
 *    path writes ONLY 'refund_disbursement' rows — asserted by the
 *    5.4 query-level guard test (the CourierSettlementTest :709 pattern).
 *    A zero-amount refund (full-price exchange) writes NO row — the
 *    ledger records money that MOVED (the amount <> 0 CHECK forbids a
 *    zero row); the return still completes.
 *
 * amount is signed (positive = credit into the account, negative = debit
 * out); balance_after snapshots the account's fast-read balance
 * immediately after this row.
 *
 * @deferred(Phase 6): sale_collection, handover_out, handover_in,
 * expense, bank_deposit, adjustment, opening_balance, supplier_payment,
 * advance_receipt writers.
 */
class CashTransaction extends Model
{
    public const TYPE_COURIER_SETTLEMENT = 'courier_settlement';

    /** The ledger row references the settlement document. */
    public const REFERENCE_TYPE_SETTLEMENT = 'courier_settlement';

    /** Session 5.4 (WF-10/WF-11 refunds) — the money leaves the account. */
    public const TYPE_REFUND_DISBURSEMENT = 'refund_disbursement';

    /** The refund ledger row references the return document. */
    public const REFERENCE_TYPE_RETURN = 'return';

    /**
     * Session 5.6 (WF-11 Path B) — the inter-account reimbursement credit:
     * when the ORIGINAL branch processes a Path B refund, the online-
     * channel account is credited the same portion the branch debited
     * (the money the branch sends back — the online channel made whole).
     * The naming decision is ADR-026: `advance_receipt` (the sanctioned
     * docs/03 §3.13 vocabulary credit — the online channel RECEIVES
     * money), NOT `bank_deposit` (whose physical-wire semantics belong to
     * Phase 6's inter-branch settlement instruments, @deferred(Phase 6)).
     * The row shares the refund leg's reference (reference_type 'return',
     * reference_id the return id) — the two-legged entry, row-by-row
     * asserted by the 5.6 tests + the hand-off guard extension.
     */
    public const TYPE_ADVANCE_RECEIPT = 'advance_receipt';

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
