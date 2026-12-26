<?php

namespace App\Modules\Cash\Exceptions;

use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Identity\Models\User;
use RuntimeException;

/**
 * Thrown by CashHandoverService when a WF-13 action violates the
 * handover's rules (docs/23 §Session 6.2, docs/23 §3.7 decision 6,
 * docs/24 §4.3 crux C). TYPED (the CashLedgerException convention): the
 * UI sessions (6.7) render failures from the type, not from string
 * matching.
 *
 * Error shapes:
 *
 *  - branch_assignment_required — the actor has no assigned branch (a
 *    physical handover runs at a branch; a branch-less user cannot hold
 *    drawer cash).
 *  - invalid_amount             — the entered/counted amount is zero or
 *    negative (WF-13 step 1b/2c: a handover moves a POSITIVE amount; the
 *    ledger's amount <> 0 CHECK is the backstop, this is the named
 *    app-side mirror).
 *  - insufficient_balance       — the INITIATE custody gate (decision 6:
 *    "you cannot hand over cash you do not hold" — the ONE balance-gated
 *    debit in the system, because this is a custody action, not a
 *    settlement). Message carries BOTH amounts.
 *  - counted_exceeds_balance    — the RECEIVE-TIME re-validation under
 *    the account lock (decision 6: "the complete transaction
 *    RE-validates under the account lock — the contention-safe truth"):
 *    a concurrent handover/collection moved the balance since initiate.
 *    Message carries BOTH amounts.
 *  - inactive_salesperson_account — the salesperson account is
 *    deactivated (decision 8: an inactive account refuses NEW postings —
 *    the initiate-side check; the receive-side refusal comes from
 *    CashLedgerException::inactiveAccount under the lock).
 *  - self_addressed             — initiate tried to address the handover
 *    to the salesperson themselves (the dual-confirmation rule, written
 *    once — the pending row must name a DIFFERENT receiver).
 *  - self_confirmation          — the initiating salesperson tried to
 *    receive their own handover (WF-13's dual-confirmation rule — the
 *    receiver physically counts what the hander claims; one person
 *    cannot be both).
 *  - cross_branch_receiver      — the designated/acting receiver is not
 *    assigned to the handover's branch (the §3.5 same-branch rule: the
 *    person counting must belong to the branch whose drawer receives).
 *  - not_designated_receiver    — the acting supervisor is not the row's
 *    addressed to_user (to_user_id is written ONCE at initiate and never
 *    overwritten — the honest-record rule, migration 000095's docblock).
 *  - not_pending                — the handover is no longer pending
 *    (double-receive, receive-after-resolve — the state machine's named
 *    refusal).
 *  - branch_account_missing     — the handover's branch has no 'branch'
 *    cash account to credit (branch accounts are seeded per ACTIVE
 *    PHYSICAL branch — the 5.4 hand-off; the online channel has none by
 *    design).
 */
class CashHandoverException extends RuntimeException
{
    public static function branchAssignmentRequired(User $user): self
    {
        return new self(sprintf(
            'Cash handover refused: user #%d (%s) has NO assigned branch — '
            .'a physical handover runs at a branch (WF-13 participants are '
            .'branch staff); a branch-less user cannot hold drawer cash.',
            $user->id,
            $user->full_name ?? $user->username
        ));
    }

    public static function invalidAmount(float $amount, string $stage): self
    {
        return new self(sprintf(
            'Cash handover %s refused: the amount must be POSITIVE (got %s). '
            .'WF-13 moves a counted positive amount — zero and negative rows '
            .'are fictions (the amount <> 0 CHECK\'s app-side mirror).',
            $stage,
            number_format($amount, 2)
        ));
    }

    public static function insufficientBalance(float $requested, float $available): self
    {
        return new self(sprintf(
            'Cash handover initiate refused: the entered amount %s EXCEEDS the '
            .'salesperson\'s current balance %s — you cannot hand over cash you '
            .'do not hold (docs/23 §3.7 decision 6: the custody rule, the ONE '
            .'balance-gated debit in the system).',
            number_format($requested, 2),
            number_format($available, 2)
        ));
    }

    public static function countedExceedsBalance(float $counted, float $available): self
    {
        return new self(sprintf(
            'Cash handover receive refused: the counted amount %s now EXCEEDS the '
            .'salesperson\'s balance %s under the account lock — a concurrent '
            .'handover or collection moved the money since initiate (docs/23 '
            .'§3.7 decision 6: the complete transaction re-validates under the '
            .'lock, the contention-safe truth).',
            number_format($counted, 2),
            number_format($available, 2)
        ));
    }

    public static function inactiveSalespersonAccount(CashAccount $account): self
    {
        return new self(sprintf(
            'Cash handover initiate refused: the salesperson account #%d is '
            .'INACTIVE — an inactive account refuses NEW postings (docs/23 '
            .'§3.7 decision 8). Reactivate it through the admin surface first.',
            $account->id
        ));
    }

    public static function selfAddressed(): self
    {
        return new self(
            'Cash handover initiate refused: the receiving supervisor IS the '
            .'initiating salesperson — the dual-confirmation rule needs two '
            .'people (the hander claims an amount, a DIFFERENT person counts '
            .'it; docs/23 §Session 6.2).'
        );
    }

    public static function selfConfirmation(): self
    {
        return new self(
            'Cash handover receive refused: the receiving supervisor IS the '
            .'initiating salesperson — self-confirmation is refused (the '
            .'dual-confirmation rule, docs/23 §Session 6.2).'
        );
    }

    public static function crossBranchReceiver(User $supervisor, int $branchId): self
    {
        return new self(sprintf(
            'Cash handover refused: user #%d (%s) is not assigned to branch #%d — '
            .'the receiving supervisor must belong to the handover\'s branch '
            .'(the §3.5 same-branch rule: the person counting belongs to the '
            .'branch whose drawer receives).',
            $supervisor->id,
            $supervisor->full_name ?? $supervisor->username,
            $branchId
        ));
    }

    public static function notDesignatedReceiver(User $actor, CashHandover $handover): self
    {
        return new self(sprintf(
            'Cash handover receive refused: user #%d is not the addressed '
            .'receiver of handover #%d (to_user_id #%d) — the receiver is '
            .'written ONCE at initiate and never overwritten (the '
            .'honest-record rule, migration 000095).',
            $actor->id,
            $handover->id,
            $handover->to_user_id
        ));
    }

    public static function notPending(CashHandover $handover): self
    {
        return new self(sprintf(
            'Cash handover #%d is already %s — only a PENDING handover can be '
            .'received (the state machine: pending → matched | mismatched → '
            .'resolved; nothing is ever re-received).',
            $handover->id,
            $handover->status
        ));
    }

    public static function branchAccountMissing(int $branchId): self
    {
        return new self(sprintf(
            'Cash handover refused: branch #%d has no branch cash account to '
            .'credit — branch accounts are seeded per ACTIVE PHYSICAL branch '
            .'(the 5.4 hand-off; the online channel has none by design). '
            .'Provision the account before running handovers at this branch.',
            $branchId
        ));
    }
}
