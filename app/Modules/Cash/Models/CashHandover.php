<?php

namespace App\Modules\Cash\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CashHandover — the WF-13 cash-custody document (docs/03 §3.10; data
 * model created in Session 6.1, the flow lands in 6.2 — docs/23
 * §Session 6.2).
 *
 * Lifecycle (status CHECK enforced by the DB, migration 000095):
 *
 *   pending → matched    (receive: counted == entered — money moves)
 *   pending → mismatched (receive: counted != entered — COUNTED amount
 *                         moves, the discrepancy residue stays on the
 *                         salesperson account, docs/23 §3.7 decision 6)
 *   mismatched → resolved (6.4's resolveMismatch — documentation-first,
 *                          adjustment only as an explicit admin action)
 *
 * Immutable facts: both entered amounts and both confirmation timestamps
 * are written ONCE (initiate writes the salesperson side; receive writes
 * the supervisor side); nothing is ever overwritten (WF-13's
 * honest-record rule). resolution fields stay untouched until 6.4.
 *
 * discrepancy_amount is GENERATED ALWAYS AS (salesperson -
 * supervisor) STORED — derived fact, never writable. On a pending row it
 * reflects the supervisor placeholder (0) and is never read — status
 * gates every presentation (migration 000095's docblock).
 *
 * No number column: docs/03 defines none (docs/23 §Session 6.1). The
 * ledger legs reference this document via CashTransaction::
 * REFERENCE_TYPE_CASH_HANDOVER.
 */
class CashHandover extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_MATCHED = 'matched';

    public const STATUS_MISMATCHED = 'mismatched';

    public const STATUS_RESOLVED = 'resolved';

    public $timestamps = false;

    protected $fillable = [
        'from_user_id',
        'to_user_id',
        'branch_id',
        'salesperson_entered_amount',
        'supervisor_entered_amount',
        'status',
        'salesperson_confirmed_at',
        'supervisor_confirmed_at',
        'resolution_notes',
        'resolved_by',
        'resolved_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'salesperson_entered_amount' => 'decimal:2',
            'supervisor_entered_amount' => 'decimal:2',
            'discrepancy_amount' => 'decimal:2',
            'salesperson_confirmed_at' => 'datetime',
            'supervisor_confirmed_at' => 'datetime',
            'resolved_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** The salesperson handing the cash over (WF-13 step 1). */
    public function fromUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id');
    }

    /** The supervisor receiving and counting (WF-13 step 2). */
    public function toUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** The admin who resolved the mismatch (WF-15, session 6.4). */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
