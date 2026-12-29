<?php

namespace App\Modules\Cash\Policies;

use App\Modules\Cash\Models\CashHandover;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

/**
 * CashHandover authorization policy (docs/23 §3.5 permission matrix,
 * rows "Initiate cash handover" + "Receive/confirm handover") —
 * Session 6.1.
 *
 * Pre-declared tokens (RolePermissionSeeder since Phase 1, docs/23 §3.6):
 *
 *  - cash.handover.initiate — main_branch_admin, branch_supervisor,
 *    salesperson (the online channel does not run physical handovers:
 *    online_team/online_supervisor hold NO initiate token).
 *
 *  - cash.handover.receive — main_branch_admin, branch_supervisor,
 *    online_supervisor (branch-equivalent per the seeder). The matrix's
 *    dual-confirmation rule (the receiver cannot be the initiator) is a
 *    SERVICE state rule (6.2) verified under the row lock — the policy
 *    owns the token only.
 *
 *  - cash.discrepancy.resolve — main_branch_admin ONLY (the WF-15
 *    mismatch resolution arrives in 6.4; the method exists here so the
 *    token wiring is testable from the moment the policy ships).
 */
class CashHandoverPolicy
{
    use HandlesAuthorization;

    /** Initiate a handover (WF-13 step 1). Token: cash.handover.initiate. */
    public function initiate(User $user): bool
    {
        return $user->can('cash.handover.initiate');
    }

    /**
     * Receive + count a handover (WF-13 step 2). Token: cash.handover.receive
     * — OR any active user of a branch, since the owner's decision
     * (2026-12-29): the cash is counted in front of ANY colleague, no
     * designation needed. The service still insists, under the row lock,
     * that the counter is the ADDRESSED receiver of that handover, belongs
     * to the same branch and is not the initiator (CashHandoverService).
     */
    public function receive(User $user): bool
    {
        return $user->can('cash.handover.receive')
            || ($user->isActive() && $user->assigned_branch_id !== null);
    }

    /**
     * Browse the handover surfaces (Session 6.7 — docs/23 §3.6 read scoping,
     * no new tokens): anyone who may initiate (own rows) or receive (the
     * branch's pending queue) reaches the list; the DATA scope is the
     * component's (own rows for a salesperson, the branch's for a receiver).
     */
    public function viewAny(User $user): bool
    {
        return $user->can('cash.handover.initiate')
            || $user->can('cash.handover.receive')
            || $user->can('cash.discrepancy.resolve');
    }

    /**
     * View one handover: a participant (the handing salesperson or the
     * addressed receiver), a supervisor+ of the handover's branch, or the
     * admin. Everyone else — including another branch's supervisor — is
     * refused (the 6.7 cross-visibility wall).
     */
    public function view(User $user, CashHandover $handover): Response
    {
        if ($user->hasRole('main_branch_admin') || $user->can('cash.discrepancy.resolve')) {
            return Response::allow();
        }

        if ((int) $handover->from_user_id === (int) $user->id || (int) $handover->to_user_id === (int) $user->id) {
            return Response::allow();
        }

        if ($user->can('cash.handover.receive') && (int) $handover->branch_id === (int) $user->assigned_branch_id) {
            return Response::allow();
        }

        return Response::deny(__('You do not have permission to view this cash handover.'));
    }

    /**
     * Resolve a handover mismatch (WF-15, 6.4). Token:
     * cash.discrepancy.resolve — admin only.
     */
    public function resolveMismatch(User $user, ?CashHandover $handover = null): Response
    {
        if ($user->can('cash.discrepancy.resolve')) {
            return Response::allow();
        }

        return Response::deny(__('Only the Main Branch Admin can resolve cash discrepancies.'));
    }
}
