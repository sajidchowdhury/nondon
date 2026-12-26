<?php

namespace App\Modules\Cash\Policies;

use App\Modules\Cash\Models\CashAccount;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

/**
 * CashAccount authorization policy (docs/23 §3.5 permission matrix +
 * §3.6 read-scoping, docs/05 §4.1) — Session 6.1.
 *
 * ZERO new tokens (docs/23 §3.6): the read surface derives visibility
 * from ACTION authority through policy scoping:
 *
 *  - viewAny (the accounts/ledger browser entry) is gated by
 *    `cash.closing.submit` OR `cash.handover.receive` — the supervisor+
 *    surfaces. salesperson/online_team hold neither token.
 *
 *  - view adds the SCOPE: admin sees everything; a supervisor sees their
 *    own branch's accounts; the online supervisor sees the online-channel
 *    account; a salesperson sees ONLY their own salesperson account (the
 *    handover-initiate surface they already own — their balance, never
 *    anyone else's). Supplier outstanding balances and purchase-cost data
 *    never flow through accounts at all (docs/05 §4.1 — tested in 6.9's
 *    sensitive-data sweep).
 *
 * The policy owns the tokens ONLY — balance rules (the custody gate) are
 * owned by the flow services (6.2+) under the row locks.
 */
class CashAccountPolicy
{
    use HandlesAuthorization;

    /**
     * Browse the accounts/ledger surface: supervisor+ authority (the
     * `cash.closing.submit` OR `cash.handover.receive` tokens per §3.6).
     */
    public function viewAny(User $user): bool
    {
        return $user->can('cash.closing.submit')
            || $user->can('cash.handover.receive');
    }

    /**
     * View one account's details + ledger: authority + scope.
     */
    public function view(User $user, CashAccount $account): Response
    {
        // The salesperson's OWN account (their handover-initiate balance
        // surface) — no token needed, ownership IS the authority.
        if ($account->account_type === CashAccount::TYPE_SALESPERSON
            && $account->user_id === $user->id) {
            return Response::allow();
        }

        if (! $user->can('cash.closing.submit') && ! $user->can('cash.handover.receive')) {
            return Response::deny(__('You do not have permission to view cash accounts.'));
        }

        // Admin sees everything; supervisors/online supervisors are
        // branch-scoped (the online-channel account carries the online
        // branch's id — the same scope rule covers both).
        if ($user->hasRole('main_branch_admin')) {
            return Response::allow();
        }

        // A salesperson account carries NO branch (decision 8) — its branch
        // attribution lives on its USER: a supervisor sees the salesperson
        // accounts of the users assigned to their branch (Session 6.7 — the
        // residue line's composition).
        if ($account->account_type === CashAccount::TYPE_SALESPERSON) {
            // Read the owner branch DIRECTLY — never through a relation the
            // caller may have eager-loaded with a partial column list (the
            // ledger view loads user:id,username,full_name).
            $ownerBranchId = User::query()->whereKey($account->user_id)->value('assigned_branch_id');

            if ($ownerBranchId !== null && (int) $ownerBranchId === (int) $user->assigned_branch_id) {
                return Response::allow();
            }
        }

        if ((int) $account->branch_id === (int) $user->assigned_branch_id) {
            return Response::allow();
        }

        return Response::deny(__('This cash account is outside your branch scope.'));
    }

    /**
     * Post an opening-balance adjustment (Session 6.7 — the accounts browser's
     * admin action): the Main Branch Admin ONLY. The ledger row is the record
     * (the speculative-seeding alternative was rejected in 6.1); the reason is
     * mandatory and enforced by the service.
     */
    public function openingBalance(User $user): bool
    {
        return $user->hasRole('main_branch_admin');
    }
}
