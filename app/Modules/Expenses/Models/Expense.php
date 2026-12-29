<?php

namespace App\Modules\Expenses\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Expense — the WF-22 expense document (docs/03 §3.14; data model created
 * in Session 6.1, the flow lands in 6.5 — docs/23 §Session 6.5).
 *
 * Lifecycle (status CHECK enforced by the DB, migration 000097; docs/03
 * DEFAULT 'pending'):
 *
 *   RECORDED = PAID (the owner's decision, 2026-12-29 — "no need to change
 *               status here, just direct"): ExpenseService::submit() writes
 *               the row `approved` and ONE `expense` debit in the SAME
 *               transaction (CashLedgerService; approved_by/at = the booker
 *               and the moment of booking). On screen the word is "Paid".
 *
 *   pending → approved / rejected — ONLY for rows that predate the
 *               decision: approve() / reject() stay so an old pending row
 *               can still be settled; nothing creates a pending row any more.
 *
 * WHO PAID (migration 000106): paid_from names the cash box the money
 * left — 'till' (the booker's own cash in hand) or 'drawer' (the branch
 * drawer). NULL = a pre-decision row (all of those were paid from the
 * drawer on approval).
 *
 * Approved/rejected rows are IMMUTABLE (WF-22 step 8): service guards +
 * no update routes; only a fresh expense corrects reality (documentation,
 * not mutation — docs/23 §3.7 decision 9).
 *
 * expense_number is UNIQUE — EXP-{YY}-{NNNNN} via ExpenseNumberService
 * (advisory offset 9000007) in 6.5, FY-scoped by expense_date.
 *
 * evidence_path points at the PRIVATE disk (never public — decision 9);
 * the download is an authorized controller route (submitter own /
 * approver / same-branch supervisor — docs/23 §3.5 read scoping).
 *
 * Timestamps are APP-SIDE service stamps (docs/23 §3.7 decision 16 — no
 * useCurrent(); docs/03 §3.14 defines created_at only, so the model runs
 * $timestamps = false).
 */
class Expense extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    /** Paid from the booker's own cash in hand (their salesperson account). */
    public const PAID_FROM_TILL = 'till';

    /** Paid from the branch drawer (the branch's closing account). */
    public const PAID_FROM_DRAWER = 'drawer';

    public $timestamps = false;

    protected $fillable = [
        'expense_number',
        'branch_id',
        'category',
        'amount',
        'expense_date',
        'description',
        'evidence_path',
        'submitted_by',
        'submitted_at',
        'created_at',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'status',
        'paid_from',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'expense_date' => 'date',
            'submitted_at' => 'datetime',
            'created_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** The supervisor/online-supervisor who submitted (WF-22 step 1). */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * Who approved — the money event's actor. For an expense recorded
     * after the owner's decision this is the booker themself; for a
     * pre-decision pending row it is the admin who settled it.
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** Was the money paid out? (`approved` is the paid state — decision 2026-12-29.) */
    public function isPaid(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    /**
     * The cash box the money left: 'till' or 'drawer'. A NULL (a
     * pre-decision row) reads as 'drawer' — that is where it was paid.
     */
    public function paidFrom(): string
    {
        return $this->paid_from ?? self::PAID_FROM_DRAWER;
    }

    /** The admin who rejected (WF-22 step 5). */
    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }
}
