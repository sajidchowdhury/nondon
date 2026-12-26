<?php

namespace App\Modules\Cash\Models;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CashTransaction — append-only cash ledger row (docs/03 §3.10).
 *
 * MOVED (Session 6.1): this class relocated Courier/Models → Cash/Models
 * per its docblock's instruction, zero behavioral change (full suite
 * green as proof).
 *
 * The sanctioned writers — the exact type set each may write is asserted
 * by that flow's guard test (rule 11, the CourierSettlementTest :709
 * pattern):
 *
 *  - CourierSettlementService (Phase 4): exactly ONE 'courier_settlement'
 *    credit row per confirmed settlement, atomic with the account-balance
 *    update. The settlement path touches ONLY 'courier_settlement'-type
 *    rows.
 *
 *  - ReturnService (Session 5.4, WF-10): ONE 'refund_disbursement' DEBIT
 *    row per completed physical refund (negative amount), written under
 *    the branch-account row lock AFTER the document/garment rows,
 *    `balance_after` computed under that lock. A zero-amount refund
 *    writes NO row — the ledger records money that MOVED (the amount <>
 *    0 CHECK forbids a zero row).
 *
 *  - OnlineReturnService (Session 5.6, WF-11): the two-legged Path A
 *    entry — 'refund_disbursement' branch debits + the 'advance_receipt'
 *    online-channel reimbursement credit, shared reference, ascending
 *    account-id locks (ADR-026).
 *
 *  - CashLedgerService (Session 6.1 — the ONE Phase 6 writer, docs/23
 *    §3.7 decision 3): the ONLY sanctioned writer for 'sale_collection',
 *    'handover_out', 'handover_in', 'expense', 'adjustment',
 *    'opening_balance', 'supplier_payment'. It refuses unknown types
 *    outright, verifies account is_active, computes balance_after under
 *    the account-row lock, inserts this row and updates the mirror in
 *    ONE transaction, and stamps performed_at APP-SIDE (docs/23 §3.7
 *    decision 16). Structural enforcement: CashWriterGuardTest (the
 *    GarmentWriterGuard pattern applied to money).
 *
 * amount is signed (positive = credit into the account, negative = debit
 * out); balance_after snapshots the account's fast-read balance
 * immediately after this row.
 *
 * The full 11-type vocabulary was pre-carried by migration 000081 so
 * Phase 6 never alters a CHECK to add its types. TWO types deliberately
 * get NO Phase 6 writer (docs/24 §4.6 crux F — recorded, not silently
 * dropped):
 *
 *  - 'bank_deposit' — RE-DEFERRED to the Phase 9/10 planning surface
 *    with its semantics RECORDED: an admin-recorded physical money
 *    transfer between two cash accounts (one debit + one credit pair,
 *    reference = the transfer document). No Phase 6 workflow moves money
 *    between branch accounts; the Path B reimbursement is already the
 *    complete two-legged custody entry (ADR-026 — the instant electronic
 *    settlement IS the wire).
 *
 *  - 'advance_receipt' — ALREADY CONSUMED by the Path B leg above; no
 *    new writer exists or is needed (online advances are recognized at
 *    courier settlement — the Phase 4 boundary that stands).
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
     * docs/03 §3.10 vocabulary credit — the online channel RECEIVES
     * money), NOT `bank_deposit` (whose physical-wire semantics are
     * re-deferred to the Phase 9/10 planning surface — docs/24 §4.6
     * crux F). The row shares the refund leg's reference (reference_type
     * 'return', reference_id the return id) — the two-legged entry,
     * row-by-row asserted by the 5.6 tests + the hand-off guard extension.
     */
    public const TYPE_ADVANCE_RECEIPT = 'advance_receipt';

    /*
     * Session 6.1 — the CashLedgerService type set (docs/23 §3.7
     * decision 3; each flow session's guard test asserts the exact
     * subset its flow writes):
     */

    /**
     * 6.3 — SaleCollectionListener (ADR-027): one CREDIT per cash-method
     * `sale_payments` row, on the completing user's salesperson account,
     * reference `sale_invoice`, posted in the listener's own transaction
     * after the sale's commit (idempotent per invoice).
     */
    public const TYPE_SALE_COLLECTION = 'sale_collection';

    /** 6.2 — WF-13: the salesperson-account debit on handover completion. */
    public const TYPE_HANDOVER_OUT = 'handover_out';

    /** 6.2 — WF-13: the branch-account credit on handover completion. */
    public const TYPE_HANDOVER_IN = 'handover_in';

    /** 6.5 — WF-22: the branch-account debit on expense approval. */
    public const TYPE_EXPENSE = 'expense';

    /**
     * 6.4 — WF-15: ledger correction as an EXPLICIT, reasoned admin
     * action inside a resolution transaction ONLY; no automatic deduction
     * path exists anywhere (the policy red line, docs/23 §3.7 decision 7).
     */
    public const TYPE_ADJUSTMENT = 'adjustment';

    /** 6.7 — the admin browser's opening-balance action (reference-less). */
    public const TYPE_OPENING_BALANCE = 'opening_balance';

    /** 6.6 — WF-23: the main-branch debit on payment confirm (+ reversal counter-rows). */
    public const TYPE_SUPPLIER_PAYMENT = 'supplier_payment';

    /*
     * Session 6.1 — reference_type vocabulary (docs/23 §3.4; matches the
     * existing 'courier_settlement' / 'return' conventions).
     */

    /** 6.2 — both handover legs share the handover document reference. */
    public const REFERENCE_TYPE_CASH_HANDOVER = 'cash_handover';

    /**
     * RESERVED — closings write NO ledger row (the closing is a snapshot
     * document; expected cash is computed FROM the ledger, not written
     * back into it — docs/23 §3.7 decision 5). Declared so the vocabulary
     * is closed in one place.
     */
    public const REFERENCE_TYPE_CASH_CLOSING = 'cash_closing';

    /** 6.5 — the expense debit references the expense document. */
    public const REFERENCE_TYPE_EXPENSE = 'expense';

    /** 6.6 — the payment debit (and reversal counter-row) reference the payment document. */
    public const REFERENCE_TYPE_SUPPLIER_PAYMENT = 'supplier_payment';

    /** 6.3 — the sale-collection credit references the sale invoice. */
    public const REFERENCE_TYPE_SALE_INVOICE = 'sale_invoice';

    /** 6.6 credit notes (negative payments) reference the damage report. */
    public const REFERENCE_TYPE_DAMAGE_REPORT = 'damage_report';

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
