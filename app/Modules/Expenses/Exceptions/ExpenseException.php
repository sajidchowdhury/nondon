<?php

namespace App\Modules\Expenses\Exceptions;

use App\Modules\Expenses\Models\Expense;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use RuntimeException;

/**
 * Thrown by ExpenseService when a WF-22 action violates the expense's rules
 * (docs/23 §Session 6.5, §3.7 decision 9). TYPED (the CashHandoverException
 * convention): the UI session (6.8) renders failures from the type, not
 * from string matching.
 *
 * Error shapes:
 *
 *  - submit_unauthorized     — the actor lacks `expense.submit` (§3.5:
 *                             admin, branch supervisor, online supervisor).
 *  - approve_unauthorized    — the actor lacks `expense.approve` (admin
 *                             ONLY — the money event's authority, ADR-009's
 *                             separation of duties).
 *  - not_your_branch         — an expense is submitted for the actor's OWN
 *                             branch only (WF-22 step 2: "branch (own branch
 *                             only)").
 *  - category_required       — the category is blank / over 100 characters.
 *  - category_exists         — the head is already on the list (owner
 *                             request 2026-12-29: heads are managed).
 *  - unknown_category        — the submitted category is not an ACTIVE
 *                             head; the form only offers active heads.
 *  - invalid_amount          — the amount must be POSITIVE (the ledger's
 *                             amount <> 0 CHECK's app-side mirror).
 *  - invalid_expense_date    — not a real calendar day.
 *  - future_expense_date     — an expense has not happened yet (app time).
 *  - no_fiscal_year          — no fiscal year covers the expense date.
 *  - evidence_too_large      — the file exceeds the config ceiling.
 *  - evidence_type_rejected  — the content-guessed extension is outside the
 *                             config list.
 *  - not_pending             — only a PENDING expense can be approved or
 *                             rejected (WF-22 step 8 — approved/rejected
 *                             rows are immutable; a fresh expense corrects
 *                             a mistake).
 *  - rejection_reason_required — a rejection records its reason (WF-22
 *                             step 7: "Record rejection reason").
 *  - cash_account_missing    — the expense's branch has no cash account to
 *                             debit (physical: the seeded 'branch' account;
 *                             online channel: the 'online_channel' account).
 *  - evidence_upload_failed  — the private-disk write failed (the row is
 *                             never left pointing at a missing file).
 */
class ExpenseException extends RuntimeException
{
    public static function submitUnauthorized(User $actor): self
    {
        return new self(sprintf(
            'Expense submission refused: user #%d (%s) lacks the expense.submit permission — '
            .'expenses are submitted by the branch supervisor (own branch), the online '
            .'supervisor or the main branch admin (docs/23 §3.5).',
            $actor->id,
            $actor->full_name ?? $actor->username
        ));
    }

    public static function approveUnauthorized(User $actor): self
    {
        return new self(sprintf(
            'Expense approval refused: user #%d (%s) lacks the expense.approve permission — '
            .'expenses are approved or rejected by the Main Branch Admin ONLY (WF-22 step 6, '
            .'ADR-009 separation of duties).',
            $actor->id,
            $actor->full_name ?? $actor->username
        ));
    }

    public static function notYourBranch(User $actor, Branch $branch): self
    {
        return new self(sprintf(
            'Expense submission refused: user #%d (%s) is not assigned to branch #%d (%s) — '
            .'an expense is booked against the submitter\'s OWN branch (WF-22 step 2).',
            $actor->id,
            $actor->full_name ?? $actor->username,
            $branch->id,
            $branch->name
        ));
    }

    public static function categoryRequired(): self
    {
        return new self(
            'Expense submission refused: a category is REQUIRED (up to 100 characters — '
            .'e.g. "Shop rent", "Electricity", "Courier", "Repairs").'
        );
    }

    public static function categoryExists(string $name): self
    {
        return new self(__('Expense head ":name" already exists — pick it from the list.', ['name' => $name]));
    }

    public static function unknownCategory(string $category): self
    {
        return new self(sprintf(
            'Expense submission refused: "%s" is not an active expense head. '
            .'Create the head first (the + button on the expense form), then submit under it.',
            $category
        ));
    }

    public static function invalidAmount(float $amount): self
    {
        return new self(sprintf(
            'Expense submission refused: the amount %s is not POSITIVE — an expense moves a '
            .'positive amount of money (the ledger\'s amount <> 0 CHECK mirror).',
            number_format($amount, 2)
        ));
    }

    public static function invalidExpenseDate(string $date): self
    {
        return new self(sprintf(
            'Expense submission refused: "%s" is not a real calendar day (Y-m-d expected — '
            .'2026-02-31 overflows and is refused as well).',
            $date
        ));
    }

    public static function futureExpenseDate(string $date): self
    {
        return new self(sprintf(
            'Expense submission refused: %s has not happened yet — an expense is booked on the '
            .'day it was incurred or earlier, in application time (%s). Today is %s.',
            $date,
            config('app.timezone'),
            now()->toDateString()
        ));
    }

    public static function noFiscalYear(string $date): self
    {
        return new self(sprintf(
            'Expense submission refused: no fiscal year covers %s — the expense number is '
            .'FY-scoped by the expense date (docs/23 §3.7 decision 15); provision the fiscal '
            .'year first.',
            $date
        ));
    }

    public static function evidenceTooLarge(int $actualKb, int $maxKb): self
    {
        return new self(sprintf(
            'Expense submission refused: the evidence file is %d KB — the ceiling is %d KB '
            .'(config nondon.expenses.evidence_max_kb).',
            $actualKb,
            $maxKb
        ));
    }

    /**
     * @param  array<int, string>  $allowed
     */
    public static function evidenceTypeRejected(string $extension, array $allowed): self
    {
        return new self(sprintf(
            'Expense submission refused: evidence of type "%s" is not accepted — allowed: %s '
            .'(config nondon.expenses.evidence_allowed_extensions; the type is read from the '
            .'file CONTENT, never from its name).',
            $extension !== '' ? $extension : 'unknown',
            implode(', ', $allowed)
        ));
    }

    public static function invalidPaidFrom(string $paidFrom): self
    {
        return new self(sprintf(
            'Expense refused: "%s" is not a cash box an expense can be paid from — '
            .'use "till" (the booker\'s own cash in hand) or "drawer" (the branch drawer).',
            $paidFrom
        ));
    }

    public static function tillTooSmall(float $held, float $amount): self
    {
        return new self(sprintf(
            'Expense refused: your cash in hand holds %s — not enough to pay %s from it. '
            .'Pay it from the branch drawer instead (you cannot pay out cash you do not hold).',
            number_format($held, 2),
            number_format($amount, 2)
        ));
    }

    public static function notPending(Expense $expense): self
    {
        return new self(sprintf(
            'Expense %s is already %s — only a PENDING expense can be approved or rejected '
            .'(WF-22 step 8: approved/rejected rows are immutable; a fresh expense with a '
            .'note referencing this one corrects a mistake).',
            $expense->expense_number,
            $expense->status
        ));
    }

    public static function rejectionReasonRequired(): self
    {
        return new self(
            'Expense rejection refused: a REASON is required (WF-22 step 7 — "Record rejection '
            .'reason"; the submitter must be able to see why).'
        );
    }

    public static function cashAccountMissing(Branch $branch): self
    {
        return new self(sprintf(
            'Expense refused: branch #%d (%s) has no %s cash account to pay from — '
            .'physical branches are seeded one \'branch\' account each (the 5.4 hand-off) and '
            .'the online channel one \'online_channel\' account (Phase 4).',
            $branch->id,
            $branch->name,
            $branch->is_online_channel ? 'online_channel' : 'branch'
        ));
    }

    public static function evidenceUploadFailed(string $message): self
    {
        return new self(sprintf(
            'Expense submission refused: the evidence file could not be stored on the private '
            .'disk — nothing was booked (%s).',
            $message
        ));
    }
}
