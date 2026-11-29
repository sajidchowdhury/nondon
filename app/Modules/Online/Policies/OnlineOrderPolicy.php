<?php

namespace App\Modules\Online\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\Online\Models\OnlineOrder;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

/**
 * OnlineOrder authorization policy (docs/17 §3.5 permission matrix).
 *
 * The permission tokens were declared in RolePermissionSeeder since Phase 1:
 *   - online.order.create / confirm / cancel / dispatch — online_team,
 *     online_supervisor, main_branch_admin
 *   - online.reservation.release — online_supervisor + admin (Session 4.3)
 *   - courier.settlement.reconcile — online_supervisor + admin (Session 4.8)
 *
 * Session 4.1 enforces create + view; confirm/cancel/dispatch are enforced
 * from Session 4.2 onward (the services own the state-machine guards — the
 * policy owns the permission token). Branch scope: every online order
 * belongs to the single online channel, so "online-scoped" viewing is
 * equivalent to holding an online order permission; physical-branch roles
 * (branch_supervisor / salesperson) have NO order access (they get read
 * stock only — docs/17 §3.5).
 */
class OnlineOrderPolicy
{
    use HandlesAuthorization;

    /**
     * View the order list. Online team / online supervisor / admin.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('online.order.create');
    }

    /**
     * View a specific order. Same roles as the list (all orders live on the
     * online channel).
     */
    public function view(User $user, OnlineOrder $order): Response
    {
        if ($user->can('online.order.create')) {
            return Response::allow();
        }

        return Response::deny(__('You do not have permission to view online orders.'));
    }

    /**
     * Create an order (WF-8 step 1). Online team / online supervisor / admin.
     */
    public function create(User $user): bool
    {
        return $user->can('online.order.create');
    }

    /**
     * Confirm an order (WF-8 steps 2-3). Enforced by OnlineOrderService
     * from Session 4.2 (state guards live in the service).
     */
    public function confirm(User $user, OnlineOrder $order): bool
    {
        return $user->can('online.order.confirm');
    }

    /**
     * Cancel an order before dispatch (Session 4.3). online_team may cancel
     * only their OWN pre-confirmation orders — the per-state and ownership
     * rules are enforced in the service; this token gate is the policy half.
     */
    public function cancel(User $user, OnlineOrder $order): bool
    {
        if (! $user->can('online.order.cancel')) {
            return false;
        }

        if ($user->hasRole('online_team')) {
            return (int) $order->online_staff_id === (int) $user->id
                && $order->isPendingConfirmation();
        }

        return true;
    }

    /**
     * Dispatch an order to a courier (WF-9, Session 4.6).
     */
    public function dispatch(User $user, OnlineOrder $order): bool
    {
        return $user->can('online.order.dispatch');
    }
}
