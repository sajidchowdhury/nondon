<?php

namespace App\Modules\StockCount\Exceptions;

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Organization\Models\Branch;
use RuntimeException;

/**
 * Thrown by the stock-control services when a WF-17/WF-18/WF-19/WF-20/WF-21
 * action violates the count's rules (docs/25 §Session 7.1; the
 * ExpenseException typed-shape convention — the UI session, 7.8, renders
 * failures from the type, not from string matching).
 *
 * Session 7.1 declares the exception surface the flows will throw; the
 * business flows (7.2-7.6) raise these — NO flow exists yet in 7.1.
 *
 * Error shapes:
 *
 *  - unauthorized            — the actor lacks the token the action gates
 *                              on (the five-role matrix, docs/25 §3.5).
 *  - not_your_branch         — the action targets a branch the actor is
 *                              not assigned to (admin exempt).
 *  - invalid_scope           — scope_type outside full|selective.
 *  - invalid_freeze_type     — freeze_type outside none|full_branch|
 *                              selective (or `selective` freeze on a
 *                              `full` scope).
 *  - open_count_exists       — the branch already holds an OPEN count
 *                              (planned|in_progress|counted|submitted) —
 *                              one count at a time per branch.
 *  - not_in_status           — the count document is not in the status the
 *                              action requires (the six-word state machine).
 *  - garment_not_found       — a count scan matches no garment (7.3).
 *  - ambiguous_lookup        — a serial-only scan matches garments in more
 *                              than one fiscal year (7.3).
 *  - empty_scope             — the scope resolves to zero garments: a
 *                              `selective` count's filter is empty or
 *                              matches nothing, or a `full` count's branch
 *                              holds no PRESENT garment.
 *  - no_active_fiscal_year   — no fiscal year is flagged active (the CNT
 *                              number is FY-scoped by the ACTIVE year).
 *  - reason_required         — a discrepancy line / a rejection carries no
 *                              reason (WF-17 step 5's mandatory reasons).
 *  - undecided_lines         — the count is submitted with discrepant
 *                              lines the supervisor has not reasoned.
 *  - already_decided         — the adjustment was already approved or
 *                              rejected (decided rows are immutable).
 *  - invalid_adjustment      — the proposed adjustment is impossible for
 *                              its type (e.g. a `restore` on a garment
 *                              that is not missing, a to_status outside
 *                              the type's legal targets).
 *  - garment_not_missing     — a recovery was requested for a garment
 *                              whose ledger shows no open missing report.
 *  - pending_report_exists   — the garment already carries a pending
 *                              out-of-count report (the one-pending
 *                              backstop's app-side mirror).
 *  - garment_not_misplaced   — (7.6) a misplaced report on a garment
 *                              recorded at the reporter's own branch — a
 *                              garment at its home branch is not
 *                              misplaced.
 *  - garment_not_misplaceable — (7.6) a misplaced report on a garment in
 *                              a status the flow does not own (reserved
 *                              belongs to a transfer, damaged to the
 *                              damage flow, in_transit to WF-7, frozen to
 *                              the count) — refused with the pointer to
 *                              the owning flow.
 *  - release_target_invalid  — the release context names a to_status that
 *                              is not a SELLABLE status — a release may
 *                              not smuggle a garment into any other
 *                              status (docs/25 §3.7 decision 1; the
 *                              registry's releaseTarget() mirror).
 *  - missing_line_unappliable — (7.4) a `missing` line's garment left the
 *                              missing_report from-set before submission.
 *  - not_your_count          — (7.4) a cancellation by a non-initiator.
 *  - evidence_rejected       — (7.4) a count evidence file outside the
 *                              config bounds (the 6.5 pattern).
 */
class StockCountException extends RuntimeException
{
    public static function unauthorized(User $actor, string $token, string $action): self
    {
        return new self(sprintf(
            'Stock control action refused: user #%d (%s) lacks the %s permission required for %s '
            .'(docs/25 §3.5 permission matrix).',
            $actor->id,
            $actor->full_name ?? $actor->username,
            $token,
            $action
        ));
    }

    public static function notYourBranch(User $actor, Branch $branch): self
    {
        return new self(sprintf(
            'Stock control action refused: user #%d (%s) is assigned to branch #%d, not branch #%d (%s) — '
            .'non-admin actors act on their OWN branch only (docs/25 §3.5).',
            $actor->id,
            $actor->full_name ?? $actor->username,
            $actor->assigned_branch_id,
            $branch->id,
            $branch->name
        ));
    }

    public static function invalidScope(string $scopeType): self
    {
        return new self(sprintf(
            'Invalid stock count scope type "%s" — a count is scoped "full" or "selective" '
            .'(docs/03 §3.12).',
            $scopeType
        ));
    }

    public static function invalidFreezeType(string $freezeType): self
    {
        return new self(sprintf(
            'Invalid stock count freeze type "%s" — a count freezes "none", "full_branch" or '
            .'"selective" (docs/03 §3.12; a selective freeze requires a selective scope).',
            $freezeType
        ));
    }

    public static function openCountExists(Branch $branch, string $countNumber): self
    {
        return new self(sprintf(
            'Branch "%s" already holds the open count %s — one OPEN count per branch '
            .'(planned|in_progress|counted|submitted); the expected snapshot would otherwise be '
            .'ambiguous (docs/25 §3.7 decision 1).',
            $branch->name,
            $countNumber
        ));
    }

    public static function notInStatus(string $countNumber, string $current, array $required): self
    {
        return new self(sprintf(
            'Count %s is "%s" — this action requires %s (the docs/03 §3.12 six-word state machine).',
            $countNumber,
            $current,
            implode('|', $required)
        ));
    }

    /**
     * Session 7.3: a scan (barcode / fiscal-year serial / garment id) that
     * matches no garment — the counter typed or scanned something the
     * registry never issued.
     */
    public static function garmentNotFound(string $input): self
    {
        return new self(sprintf(
            'No garment matches ":input" — a count scan resolves a barcode, a fiscal-year serial or a garment id '
            .'(docs/25 §Session 7.3).',
            $input
        ));
    }

    /**
     * Session 7.3: a serial-only scan that matches garments in MORE THAN
     * ONE fiscal year (the registry guarantees uniqueness per FY only —
     * docs/03: "serial is unique within a fiscal year"). A scan must name
     * exactly one garment; scan the barcode instead.
     */
    public static function ambiguousLookup(string $input, int $matches): self
    {
        return new self(sprintf(
            'Garment serial ":input" is ambiguous — %d garments across fiscal years carry it; scan the barcode '
            .'(unique since Phase 1) to count exactly one garment (docs/25 §Session 7.3).',
            $input,
            $matches
        ));
    }

    public static function emptyScope(string $countNumber = ''): self
    {
        return new self(sprintf(
            'The count scope resolves to no in-scope garment — a selective count requires a non-empty filter '
            .'(products / sizes / garment_ids) matching at least one PRESENT garment at the branch, and a full '
            .'count requires the branch to hold at least one%s (docs/25 §Session 7.2).',
            $countNumber !== '' ? " — count {$countNumber} resolved to none" : ''
        ));
    }

    /**
     * Session 7.2: no fiscal year is flagged active — a count is a "now"
     * document and its CNT number is FY-scoped by the ACTIVE year (decision
     * 9); there is nothing to number it against.
     */
    public static function noActiveFiscalYear(): self
    {
        return new self(
            'No fiscal year is active — a stock count is initiated in the ACTIVE fiscal year (its CNT number '
            .'is FY-scoped, decision 9); activate a year first (docs/25 §3.7 decision 9).'
        );
    }

    public static function reasonRequired(string $what): self
    {
        return new self(sprintf(
            'A reason is required: %s — WF-17 step 5 / WF-19 record every discrepancy decision '
            .'and every rejection WITH its reason.',
            $what
        ));
    }

    public static function undecidedLines(string $countNumber, int $undecided, ?string $firstUndecided = null, string $what = 'reason'): self
    {
        [$rule, $pointer] = $what === 'decision'
            ? ['every discrepancy is DECIDED before the count is approved', 'WF-17 step 6']
            : ['every discrepancy is reasoned BEFORE submission', 'docs/25 §3.7 decision 3'];

        return new self(sprintf(
            'Count %s has %d discrepant line(s) without a %s — %s (%s).%s',
            $countNumber,
            $undecided,
            $what,
            $rule,
            $pointer,
            $firstUndecided !== null ? " First undecided: {$firstUndecided}." : ''
        ));
    }

    /**
     * Session 7.4: a `missing` line's garment left the missing_report
     * from-set between the count and the submission (sold, in transit,
     * disposed... — possible only under a `none`-freeze count, where the
     * branch kept trading). The submission refuses: the garment's truth is
     * no longer "missing from the shelf" — cancel and recount, or let the
     * admin handle the line.
     */
    public static function missingLineUnappliable(int $lineId, string $barcode, string $currentStatus): self
    {
        return new self(sprintf(
            'Missing line #%d (garment %s) cannot be applied at submission — the garment is now "%s", outside the '
            .'missing_report from-set (in_transit, available, clearance, frozen): it was sold or moved under a '
            .'none-freeze count. Cancel and recount, or submit after the garment settles (docs/25 §3.7 decision 3).',
            $lineId,
            $barcode,
            $currentStatus
        ));
    }

    /**
     * Session 7.4: only the initiating supervisor or the admin may cancel a
     * count before submission.
     */
    public static function notYourCount(User $actor, string $countNumber): self
    {
        return new self(sprintf(
            'Count %s may be cancelled only by its initiator or the Main Branch Admin — user #%d (%s) is neither '
            .'(docs/25 §Session 7.4).',
            $countNumber,
            $actor->id,
            $actor->full_name ?? $actor->username
        ));
    }

    /**
     * Session 7.4: a count evidence file rejected by the config-backed
     * bounds (size / content-guessed type / failed upload) — the 6.5
     * expense pattern with a named message.
     */
    public static function evidenceRejected(string $what): self
    {
        return new self(sprintf(
            'Stock count evidence rejected: %s (docs/25 §Session 7.4 — the private disk, the config bounds).',
            $what
        ));
    }

    public static function alreadyDecided(int $adjustmentId, string $status): self
    {
        return new self(sprintf(
            'Adjustment #%d is already "%s" — a decided adjustment is immutable; a fresh report '
            .'corrects a mistake (docs/25 §3.7 decision 5).',
            $adjustmentId,
            $status
        ));
    }

    public static function invalidAdjustment(string $what): self
    {
        return new self(sprintf(
            'Invalid stock adjustment: %s (docs/25 §3.7 decision 4 — the type maps to one '
            .'governed movement shape, no more).',
            $what
        ));
    }

    public static function garmentNotMissing(int $garmentId): self
    {
        return new self(sprintf(
            'Garment #%d has no missing report to recover from — a recovery starts from a '
            .'`missing` garment whose missing_report movement is on the ledger (docs/25 §3.7 '
            .'decision 6).',
            $garmentId
        ));
    }

    public static function pendingReportExists(int $garmentId): self
    {
        return new self(sprintf(
            'Garment #%d already carries a pending out-of-count report — one undecided '
            .'recovery/misplaced report per garment (uq_stock_adjustments_one_pending_report, '
            .'docs/26 §5.1).',
            $garmentId
        ));
    }

    /**
     * Session 7.6: a misplaced report on a garment recorded at the
     * reporter's OWN branch — the garment is where the ledger says it is;
     * WF-21 step 3 fires only when the recorded branch differs from the
     * branch where the reporter stands.
     */
    public static function garmentNotMisplaced(int $garmentId, int $branchId): self
    {
        return new self(sprintf(
            'Garment #%d is recorded at branch #%d — the reporter\'s own branch. A garment at its home '
            .'branch is not misplaced; WF-21\'s report fires only when the recorded branch differs from the '
            .'branch where the reporter stands (docs/25 §Session 7.6).',
            $garmentId,
            $branchId
        ));
    }

    /**
     * Session 7.6: a misplaced report on a garment the misplaced flow does
     * NOT own — a reserved garment belongs to a transfer, a damaged one to
     * the damage flow, an in-transit one to WF-7's shortage path, a frozen
     * one to the count that froze it. The refusal names the owning flow
     * (the named-refusal convention — 7.8 renders from the shape).
     */
    public static function garmentNotMisplaceable(int $garmentId, string $barcode, string $status): self
    {
        $owner = match ($status) {
            Garment::STATUS_RESERVED, Garment::STATUS_IN_TRANSIT => 'a transfer (WF-7 — its shortage path records the missing report)',
            Garment::STATUS_DAMAGED, Garment::STATUS_UNDER_INSPECTION => 'the damage flow (WF-12)',
            Garment::STATUS_FROZEN => 'the stock count that froze it (WF-18)',
            Garment::STATUS_MISSING => 'the recovery flow (WF-20)',
            default => 'the flow that owns its status',
        };

        return new self(sprintf(
            'Garment %s is "%s" — a misplaced report applies to a sellable garment (available|clearance) found at '
            .'a branch other than its recorded one. This garment belongs to %s; report it there (docs/25 §Session 7.6).',
            $barcode,
            $status,
            $owner
        ));
    }

    public static function releaseTargetInvalid(string $target): self
    {
        return new self(sprintf(
            'Invalid stock count release target "%s" — a release restores a garment to '
            .'available or clearance only; a release may not smuggle a garment into any other '
            .'status (docs/25 §3.7 decision 1).',
            $target
        ));
    }
}
