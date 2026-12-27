<?php

namespace App\Modules\Transfers\Models;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * TransferDiscrepancy — a shortage/excess/wrong-item discrepancy recorded at
 * receiving (WF-7 step 2e). missing_garment_ids / excess_garment_ids are JSON
 * arrays of garment ids. Full investigation/disposition is Phase 7 (Stock
 * Control); Phase 3 only records the discrepancy and surfaces it.
 */
class TransferDiscrepancy extends Model
{
    use HasFactory;

    public const TYPE_SHORTAGE = 'shortage';

    public const TYPE_EXCESS = 'excess';

    public const TYPE_WRONG_ITEM = 'wrong_item';

    public const STATUS_OPEN = 'open';

    public const STATUS_INVESTIGATING = 'investigating';

    public const STATUS_RESOLVED = 'resolved';

    /**
     * The admin's disposition vocabulary (docs/25 §Session 7.6 deliverable
     * 3; decision 8 — the disposition is a NAMED decision, never free text
     * alone; the CHECK constraint in migration 000103 is the structural
     * backstop):
     *
     *   - found_here      the "missing" garments turned up at the receiving
     *                     branch — the shortage was a paperwork gap
     *   - found_elsewhere the garments surfaced at another branch — a
     *                     misplaced/mis-routed shipment (their states say
     *                     where; the misplaced/recovery reports own them)
     *   - written_off     the shortage is declared gone (the garments'
     *                     write-off adjustments, 7.5's writeOffMissing)
     *   - no_action       documented and accepted — no further stock action
     */
    public const DECISION_FOUND_HERE = 'found_here';

    public const DECISION_FOUND_ELSEWHERE = 'found_elsewhere';

    public const DECISION_WRITTEN_OFF = 'written_off';

    public const DECISION_NO_ACTION = 'no_action';

    public const DECISIONS = [
        self::DECISION_FOUND_HERE,
        self::DECISION_FOUND_ELSEWHERE,
        self::DECISION_WRITTEN_OFF,
        self::DECISION_NO_ACTION,
    ];

    protected $fillable = [
        'transfer_request_id',
        'discrepancy_type',
        'reason',
        'missing_garment_ids',
        'excess_garment_ids',
        'investigated_by',
        'investigated_at',
        'resolved_by',
        'resolved_at',
        'resolution_decision',
        'resolution_notes',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'missing_garment_ids' => 'array',
            'excess_garment_ids' => 'array',
            'investigated_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function transferRequest(): BelongsTo
    {
        return $this->belongsTo(TransferRequest::class, 'transfer_request_id');
    }

    public function investigatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'investigated_by');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /**
     * Documentation-first (decision 8): the disposition surface is the
     * pre-carried columns + the decision vocabulary (migration 000103) —
     * the ORIGINAL missing_garment_ids / excess_garment_ids are written
     * once at receive (WF-7 step 2e, Phase 3) and NEVER mutated by the
     * investigation or the resolution; the garments' own states already
     * reflect the facts.
     */
    public function isResolved(): bool
    {
        return $this->status === self::STATUS_RESOLVED;
    }
}
