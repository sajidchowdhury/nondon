<?php

namespace App\Modules\Cash\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * CashClosing — the WF-14 daily cash closing document (docs/03 §3.10;
 * data model created in Session 6.1, the flow lands in 6.3 — docs/23
 * §Session 6.3).
 *
 * Lifecycle (status CHECK enforced by the DB, migration 000096; docs/03
 * DEFAULT 'submitted'):
 *
 *   submitted → investigating → resolved   (6.4's resolution flow)
 *
 * Immutable post-submit: opening_cash / expected_closing_cash /
 * counted_cash / discrepancy are written ONCE by 6.3's submit (expected
 * computed FROM the ledger under the branch-account lock, docs/23 §3.7
 * decision 5) — no update path exists (the WF-14 post-condition, tested).
 *
 * discrepancy is GENERATED ALWAYS AS (counted - expected) STORED — the
 * supervisor records the FACTUAL count; the discrepancy is derived, never
 * writable (WF-14's no-manual-discrepancy rule).
 *
 * ONE closing per branch per day: UNIQUE(branch_id, closing_date) is the
 * DB backstop (migration 000096); the friendly same-day state guard sits
 * in front of it in 6.3's service.
 *
 * Closings write NO ledger row (CashTransaction::REFERENCE_TYPE_CASH_
 * CLOSING is reserved, never written) — the closing is a snapshot of
 * ledger-derived expected vs physical counted, not a money movement.
 */
class CashClosing extends Model
{
    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_INVESTIGATING = 'investigating';

    public const STATUS_RESOLVED = 'resolved';

    public $timestamps = false;

    protected $fillable = [
        'branch_id',
        'closing_date',
        'opening_cash',
        'expected_closing_cash',
        'counted_cash',
        'status',
        'submitted_by',
        'submitted_at',
        'investigated_by',
        'resolution_notes',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'closing_date' => 'date',
            'opening_cash' => 'decimal:2',
            'expected_closing_cash' => 'decimal:2',
            'counted_cash' => 'decimal:2',
            'discrepancy' => 'decimal:2',
            'submitted_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** The supervisor (or online supervisor) who submitted the closing. */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /** The admin investigating/resolving the discrepancy (WF-15, 6.4). */
    public function investigator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'investigated_by');
    }
}
