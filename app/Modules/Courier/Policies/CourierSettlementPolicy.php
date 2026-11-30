<?php

namespace App\Modules\Courier\Policies;

use App\Modules\Courier\Models\CourierSettlement;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

/**
 * CourierSettlement authorization policy (docs/17 §3.5 permission matrix,
 * row "Courier settlement" — Session 4.8).
 *
 * The permission token was declared in RolePermissionSeeder since Phase 1:
 *   - courier.settlement.reconcile — online_supervisor + main_branch_admin
 *     ONLY. Online team may dispatch and record payments but may NEVER
 *     reconcile money against courier statements (settlement moves real
 *     cash into the online account — a supervisor/admin authority).
 *   - branch_supervisor / salesperson: NO settlement access at all (the
 *     online channel is not their scope; they get read stock only).
 *
 * The policy owns the token ONLY — every state rule (settleable set,
 * claim races, net reconciliation) is owned by CourierSettlementService
 * and re-verified under the row locks (the 4.3 TOCTOU split, kept
 * uniform across Phase 4).
 */
class CourierSettlementPolicy
{
    use HandlesAuthorization;

    /**
     * View the settlement list (and the Create screen's entry gate).
     * Online supervisor + admin only.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('courier.settlement.reconcile');
    }

    /**
     * View a specific settlement. Same roles as the list — settlements
     * are online-channel documents; branch roles have no access.
     */
    public function view(User $user, CourierSettlement $settlement): Response
    {
        if ($user->can('courier.settlement.reconcile')) {
            return Response::allow();
        }

        return Response::deny(__('You do not have permission to view courier settlements.'));
    }

    /**
     * Reconcile (build, preview, confirm) a settlement (WF-16). The
     * `courier.settlement.reconcile` token — online_supervisor +
     * main_branch_admin per the seeder.
     *
     * Accepts both the model instance (confirm) and the class name
     * (classification entry gate — CourierSettlementService resolves
     * both against this same method).
     */
    public function reconcile(User $user, ?CourierSettlement $settlement = null): bool
    {
        return $user->can('courier.settlement.reconcile');
    }
}
