<?php

namespace App\Modules\Cash\Exceptions;

use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashClosing;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use RuntimeException;

/**
 * Thrown by CashClosingService when a WF-14 action violates the closing's
 * rules (docs/23 §Session 6.3, docs/23 §3.7 decision 5, ADR-028). TYPED
 * (the CashLedgerException / CashHandoverException convention): the UI
 * session (6.7) renders failures from the type, not from string matching.
 *
 * Error shapes:
 *
 *  - unauthorized          — the actor lacks the `cash.closing.submit`
 *                           token (the §3.5 matrix row: admin, branch
 *                           supervisor, online supervisor).
 *  - not_assigned_to_branch — a NON-admin actor may close ONLY their
 *                           assigned branch's day (the §3.5 same-branch
 *                           rule; the admin submits any branch's closing).
 *  - invalid_closing_date  — the date does not parse as a real Y-m-d day
 *                           (2026-02-31 overflows and is refused too).
 *  - future_closing_date   — a day that has not happened yet cannot be
 *                           closed (app time — Asia/Dhaka).
 *  - negative_counted_cash — the physical count is a non-negative number;
 *                           a negative count is a data-entry fiction.
 *  - already_submitted     — one closing per branch per day: the friendly
 *                           same-day guard (committed duplicate) OR the
 *                           UNIQUE(branch_id, closing_date) backstop (a
 *                           concurrent double-submit the guard never saw).
 *                           The message names the existing closing and
 *                           WHICH layer caught it.
 *  - closing_account_missing — the branch has no closing account: no
 *                           'branch' account for a physical branch (the
 *                           5.4 seeding), no 'online_channel' account for
 *                           the online channel (the Phase 4 seeding).
 *  - closing_account_inactive — the closing account is deactivated (the
 *                           admin off-switch — a drawer that was turned
 *                           off is not closed; reactivate first).
 */
class CashClosingException extends RuntimeException
{
    public static function unauthorized(User $actor): self
    {
        return new self(sprintf(
            'Cash closing refused: user #%d (%s) lacks the cash.closing.submit permission — '
            .'daily closings are submitted by the branch supervisor, the online '
            .'supervisor (online channel) or the main branch admin (docs/23 §3.5).',
            $actor->id,
            $actor->full_name ?? $actor->username
        ));
    }

    public static function notAssignedToBranch(User $actor, Branch $branch): self
    {
        return new self(sprintf(
            'Cash closing refused: user #%d (%s) is not assigned to branch #%d (%s) — '
            .'a non-admin supervisor closes ONLY their own branch\'s day (the §3.5 '
            .'same-branch rule); the main branch admin may close any branch.',
            $actor->id,
            $actor->full_name ?? $actor->username,
            $branch->id,
            $branch->name
        ));
    }

    public static function invalidClosingDate(string $closingDate): self
    {
        return new self(sprintf(
            'Cash closing refused: "%s" is not a real calendar day (Y-m-d expected — '
            .'2026-02-31 overflows and is refused as well). The closing date is a '
            .'DAY in application time (%s), never a DB-session date.',
            $closingDate,
            config('app.timezone')
        ));
    }

    public static function futureClosingDate(string $closingDate): self
    {
        return new self(sprintf(
            'Cash closing refused: %s has not happened yet — a day is closed after it '
            .'ends, in application time (%s). Today is %s.',
            $closingDate,
            config('app.timezone'),
            now()->toDateString()
        ));
    }

    public static function negativeCountedCash(float $counted): self
    {
        return new self(sprintf(
            'Cash closing refused: the counted cash %s is negative — a physical count '
            .'is never negative (an EMPTY drawer is a legitimate 0.00 count).',
            number_format($counted, 2)
        ));
    }

    /**
     * @param  CashClosing|null  $existing  the committed winner (null only if
     *                                      a backstop race's row vanished —
     *                                      impossible by design, named anyway)
     * @param  string  $via  'the same-day guard' (a committed duplicate the
     *                       friendly check caught) or 'the UNIQUE(branch_id,
     *                       closing_date) backstop' (a concurrent
     *                       double-submit that raced past the guard)
     */
    public static function alreadySubmitted(?CashClosing $existing, string $via): self
    {
        if ($existing === null) {
            return new self(sprintf(
                'Cash closing was ALREADY submitted for this branch on this day — one '
                .'closing per branch per day; nothing was written. Caught by %s.',
                $via
            ));
        }

        return new self(sprintf(
            'Cash closing for branch #%d on %s was ALREADY submitted (closing #%d, '
            .'status %s, counted %s) — one closing per branch per day; nothing was '
            .'written. Caught by %s.',
            $existing->branch_id,
            $existing->closing_date instanceof \DateTimeInterface ? $existing->closing_date->format('Y-m-d') : (string) $existing->closing_date,
            $existing->id,
            $existing->status,
            number_format((float) $existing->counted_cash, 2),
            $via
        ));
    }

    public static function closingAccountMissing(Branch $branch): self
    {
        return new self(sprintf(
            'Cash closing refused: branch #%d (%s) has no %s cash account to close — '
            .'physical branches are seeded one \'branch\' account each (the 5.4 '
            .'hand-off) and the online channel one \'online_channel\' account '
            .'(Phase 4). Provision the account before closing this branch.',
            $branch->id,
            $branch->name,
            $branch->is_online_channel ? 'online_channel' : 'branch'
        ));
    }

    public static function closingAccountInactive(CashAccount $account): self
    {
        return new self(sprintf(
            'Cash closing refused: cash account #%d (%s) is INACTIVE — a deactivated '
            .'drawer is not closed; reactivate it through the admin surface first '
            .'(docs/23 §3.7 decision 8).',
            $account->id,
            $account->account_type
        ));
    }
}
