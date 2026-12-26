<?php

namespace App\Modules\Cash\Exceptions;

use App\Modules\Cash\Models\CashClosing;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Identity\Models\User;
use RuntimeException;

/**
 * Thrown by CashDiscrepancyService when a WF-15 action violates the
 * resolution's rules (docs/23 §Session 6.4, docs/23 §3.7 decision 7,
 * ADR-009, ADR-029). TYPED (the CashHandoverException convention): the UI
 * session (6.7) renders failures from the type, not from string matching.
 *
 * Error shapes:
 *
 *  - unauthorized             — the actor lacks `cash.discrepancy.resolve`
 *                              (WF-15 participant: the Main Branch Admin
 *                              ONLY — ADR-009: supervisors record the
 *                              factual count; the admin investigates and
 *                              resolves; separation of duties).
 *  - closing_not_resolvable   — the closing is already `resolved` (the
 *                              WF-15 post-condition is terminal); only
 *                              `submitted` / `investigating` resolve.
 *  - mismatch_not_resolvable  — the handover is not `mismatched` (a
 *                              pending/matched handover carries no
 *                              residue to resolve; a resolved one is
 *                              terminal).
 *  - unknown_decision         — the decision is outside the closed
 *                              vocabulary for that document kind; the
 *                              message LISTS the allowed decisions.
 *  - notes_required           — a resolution without findings/notes is not
 *                              a documented resolution (WF-15 step 3).
 *  - adjustment_shape         — the adjustments argument is not a list of
 *                              specs.
 *  - adjustment_account_missing / adjustment_amount_invalid /
 *    adjustment_reason_required — an explicit adjustment must name an
 *                              EXISTING account, a NON-ZERO numeric amount
 *                              and a REASON (the red line: explicit,
 *                              reasoned, per-account — never inferred).
 */
class CashDiscrepancyException extends RuntimeException
{
    public static function unauthorized(User $actor): self
    {
        return new self(sprintf(
            'Cash discrepancy resolution refused: user #%d (%s) lacks the cash.discrepancy.resolve '
            .'permission — WF-15 is the Main Branch Admin\'s (ADR-009: supervisors record the '
            .'factual count; the admin investigates and resolves).',
            $actor->id,
            $actor->full_name ?? $actor->username
        ));
    }

    public static function closingNotResolvable(CashClosing $closing): self
    {
        return new self(sprintf(
            'Cash closing #%d (%s, %s) is already %s — only a submitted or investigating closing '
            .'can be resolved (the WF-15 post-condition: the resolution is terminal and the '
            .'record is never overwritten).',
            $closing->id,
            $closing->closing_date instanceof \DateTimeInterface ? $closing->closing_date->format('Y-m-d') : (string) $closing->closing_date,
            number_format((float) $closing->discrepancy, 2),
            $closing->status
        ));
    }

    public static function mismatchNotResolvable(CashHandover $handover): self
    {
        return new self(sprintf(
            'Cash handover #%d is %s — only a MISMATCHED handover carries a residue to resolve '
            .'(the WF-13/WF-15 state machine: pending → matched | mismatched → resolved).',
            $handover->id,
            $handover->status
        ));
    }

    /**
     * @param  array<int, string>  $allowed
     */
    public static function unknownDecision(string $decision, string $kind, array $allowed): self
    {
        return new self(sprintf(
            'Cash discrepancy resolution refused: "%s" is not a %s decision — the vocabulary is '
            .'closed: %s.',
            $decision,
            $kind,
            implode(', ', $allowed)
        ));
    }

    public static function notesRequired(string $kind): self
    {
        return new self(sprintf(
            'Cash %s resolution refused: investigation findings / resolution notes are REQUIRED '
            .'(WF-15 step 3 — "Discrepancy is resolved with documented findings").',
            $kind
        ));
    }

    public static function adjustmentShape(): self
    {
        return new self(
            'Cash discrepancy resolution refused: adjustments must be a list of explicit specs '
            .'{account, amount, reason} — a ledger correction is an explicit admin action, never '
            .'inferred (docs/23 §3.7 decision 7).'
        );
    }

    public static function adjustmentAccountMissing(int $index): self
    {
        return new self(sprintf(
            'Cash discrepancy resolution refused: adjustment #%d names no existing cash account '
            .'— every adjustment is per-account and explicit (docs/23 §3.7 decision 7).',
            $index + 1
        ));
    }

    public static function adjustmentAmountInvalid(mixed $amount, int $index): self
    {
        return new self(sprintf(
            'Cash discrepancy resolution refused: adjustment #%d has an invalid amount (%s) — a '
            .'signed, NON-ZERO number is required (the ledger records money that MOVED).',
            $index + 1,
            is_scalar($amount) ? (string) $amount : gettype($amount)
        ));
    }

    public static function adjustmentReasonRequired(int $index): self
    {
        return new self(sprintf(
            'Cash discrepancy resolution refused: adjustment #%d carries no REASON — every ledger '
            .'correction is explicit and reasoned (the WF-15 step 5 policy red line: no automatic '
            .'deduction path exists anywhere).',
            $index + 1
        ));
    }
}
