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
 *   pending → approved  (the MONEY event — 6.5: ONE `expense` debit on
 *                        the branch account via CashLedgerService, audit
 *                        inside the transaction; the debit is NOT
 *                        balance-gated per ADR-025)
 *   pending → rejected  (records the reason, moves NO money)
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

    /** The admin who approved — the money event's actor (WF-22 step 4). */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** The admin who rejected (WF-22 step 5). */
    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }
}
