<?php

namespace App\Modules\Cash\Policies;

use App\Modules\Cash\Models\CashClosing;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

/**
 * CashClosing authorization policy (docs/23 §3.5 permission matrix, row
 * "Submit daily closing" + "Resolve discrepancy") — Session 6.1.
 *
 * Pre-declared tokens (RolePermissionSeeder since Phase 1):
 *
 *  - cash.closing.submit — main_branch_admin, branch_supervisor,
 *    online_supervisor (WF-14: "or Online Supervisor for online
 *    channel").
 *
 *  - cash.discrepancy.resolve — main_branch_admin ONLY (the WF-15
 *    closing-discrepancy resolution arrives in 6.4; wired here from
 *    the moment the policy ships).
 */
class CashClosingPolicy
{
    use HandlesAuthorization;

    /** Submit a daily closing (WF-14). Token: cash.closing.submit. */
    public function submit(User $user): bool
    {
        return $user->can('cash.closing.submit');
    }

    /** Read the closing history (the supervisor+ surfaces per §3.6). */
    public function viewAny(User $user): bool
    {
        return $user->can('cash.closing.submit')
            || $user->can('cash.discrepancy.resolve');
    }

    /** View one closing. Same authority + the admin queue overlap. */
    public function view(User $user, CashClosing $closing): Response
    {
        if ($user->can('cash.closing.submit') || $user->can('cash.discrepancy.resolve')) {
            return Response::allow();
        }

        return Response::deny(__('You do not have permission to view cash closings.'));
    }

    /** Investigate/resolve a closing discrepancy (WF-15, 6.4). Admin only. */
    public function resolveDiscrepancy(User $user, ?CashClosing $closing = null): Response
    {
        if ($user->can('cash.discrepancy.resolve')) {
            return Response::allow();
        }

        return Response::deny(__('Only the Main Branch Admin can resolve cash discrepancies.'));
    }
}
