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
 *   - online.reservation.release — online_supervisor + admin ONLY (Session 4.3:
 *     the manual release is the ADR-008 non-transfer-lifecycle path — the
 *     team that created the order may NOT release its reservations)
 *   - courier.settlement.reconcile — online_supervisor + admin (Session 4.8)
 *
 * Sessions 4.1–4.3 enforce: create + view (4.1), confirm (4.2), cancel +
 * releaseReservation (4.3). The per-state and ownership rules are owned by
 * OnlineOrderService (the policy owns the permission token — the service
 * owns the state machine). Branch scope: every online order belongs to the
 * single online channel, so "online-scoped" viewing is equivalent to holding
 * an online order permission; physical-branch roles (branch_supervisor /
 * salesperson) have NO order access (they get read stock only — docs/17
 * §3.5).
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
     * Cancel an order before dispatch (Session 4.3). The policy owns the
     * permission token and the online_team OWNERSHIP scope (own orders
     * only — online_staff_id is immutable after creation, so the check is
     * race-safe here). The online_team PRE-CONFIRMATION state scope is
     * deliberately NOT checked in this method: a policy sees the caller's
     * possibly-stale in-memory instance, and a state decision made on
     * stale data is a TOCTOU bug (a concurrent confirm could slip between
     * the check and the write). The service re-verifies every state rule
     * under the order row lock — that is the authoritative enforcement
     * point (docs/17 §4.3).
     */
    public function cancel(User $user, OnlineOrder $order): bool
    {
        if (! $user->can('online.order.cancel')) {
            return false;
        }

        if ($user->hasRole('online_team')) {
            return (int) $order->online_staff_id === (int) $user->id;
        }

        return true;
    }

    /**
     * Manually release one item's reservation (Session 4.3 — ADR-008's ONLY
     * non-transfer-lifecycle release path). online_supervisor + admin ONLY:
     * online_team may create and cancel orders but may never release live
     * reservations (docs/17 §3.5 matrix row "Release reservation").
     */
    public function releaseReservation(User $user, OnlineOrder $order): bool
    {
        return $user->can('online.reservation.release');
    }

    /**
     * The WF-9 courier-dispatch lifecycle (Session 4.6): dispatch-to-courier,
     * mark-delivered AND cancel-after-dispatch are all gated by the
     * `online.order.dispatch` token — online_team, online_supervisor and
     * main_branch_admin per the docs/17 §3.5 matrix row "Dispatch to
     * courier". The pre-dispatch cancellation stays under cancel() (the
     * online.order.cancel token with its own online_team ownership scope).
     * Every state rule (transfers_received precondition, payment matrix,
     * delivered-not-cancellable) is owned by OnlineOrderService and
     * re-verified under the order row lock — the policy owns the token
     * only.
     */
    public function dispatch(User $user, OnlineOrder $order): bool
    {
        return $user->can('online.order.dispatch');
    }

    /**
     * Record the advance payment on an order (Session 4.7 — docs/17 §3.5
     * matrix row "Record advance payment": online_team, online_supervisor,
     * main_branch_admin).
     *
     * TOKEN CHOICE (documented decision, docs/17 §4.7 session notes): the
     * Phase 1 RolePermissionSeeder declares no dedicated payment-recording
     * token; every `online.order.*` token carries EXACTLY this role set
     * (the §3.5 row is satisfied by any of them). `online.order.confirm`
     * is used as the pre-dispatch lifecycle-management token — recording
     * the advance is the lifecycle step that makes the order dispatchable
     * (the 4.6 payment precondition). If a later phase splits payment
     * authority (e.g. Phase 5's refunds already hold their own
     * `online.refund.approve.limited`), a dedicated token can be introduced
     * then — with the seeder and this policy updated in the same session.
     * Every payment-STATE rule lives in OnlinePaymentService under the
     * order row lock (the policy/token split of 4.3, kept uniform).
     */
    public function recordPayment(User $user, OnlineOrder $order): bool
    {
        return $user->can('online.order.confirm');
    }
}
