<?php

namespace App\Modules\Returns\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\Returns\Models\SalesReturn;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

/**
 * SalesReturn authorization policy (docs/19 §Session 5.1 deliverable 4;
 * the docs/05 §4.1 matrix + docs/19 §3.5).
 *
 * The tokens were declared in RolePermissionSeeder since Phase 1 and are
 * wired here in 5.1 — ENFORCEMENT GOES LIVE WITH THE FLOWS: initiation is
 * consumed by ReturnService (5.4 physical / 5.6 online), approval by the
 * refund state machine (5.4). The permission-matrix tests for every route
 * land in the session that builds the route (docs/19 §2 rule 8).
 *
 * Token → method map:
 *  - return.initiate              → initiatePhysical (5.4) / initiateOnline
 *                                   (5.6) — ONE token, channel-scoped
 *                                   methods (docs/19 §3.7 decision 12 —
 *                                   no token sprawl: the channel is a
 *                                   property of the workflow, not the
 *                                   permission);
 *  - return.approve.limited       → approveLimited (supervisor, ≤ limit);
 *  - return.approve.unlimited     → approveUnlimited (admin, any amount);
 *  - view (no dedicated token)    → any return-side token grants view —
 *                                   the DATA scope is branch-scoped via
 *                                   HasBranchScope + ADR-018 date pinning
 *                                   (own-today for salesperson), enforced
 *                                   by the read surfaces (5.5/5.9).
 *
 * purchase_cost and supplier data are structurally absent from every
 * return payload — the Returns module never reads them.
 */
class ReturnPolicy
{
    use HandlesAuthorization;

    /**
     * View the return list (docs/19 §3.5 "View returns / damaged stock"):
     * admin (all branches) / supervisor (own branch) / salesperson
     * (own+today) / online roles (online-scoped). Any return-side or
     * online-refund token implies view; branch + date scoping is data-level
     * (HasBranchScope on SalesReturn; ADR-018 pinning in the read surfaces).
     */
    public function viewAny(User $user): bool
    {
        return $user->can('return.initiate')
            || $user->can('return.approve.limited')
            || $user->can('return.approve.unlimited')
            || $user->can('online.refund.approve.limited');
    }

    /**
     * View a specific return. Same token surface as viewAny; branch scope
     * rides on HasBranchScope (non-admin queries are pinned to their own
     * branch at the query level — the policy owns the token only).
     */
    public function view(User $user, SalesReturn $salesReturn): Response
    {
        if ($this->viewAny($user)) {
            return Response::allow();
        }

        return Response::deny(__('You do not have permission to view returns.'));
    }

    /**
     * The DATA scope behind view (docs/19 §3.5 "View returns" row +
     * Session 5.5's single-document surfaces — ReturnView, the receipt
     * controller; Session 5.7's OnlineReturnView): admin sees all;
     * online-channel users see ONLINE returns only (their physical screens
     * are policy-blocked — "online-scoped"); branch roles see their own
     * branch's returns PLUS the online returns whose items route back to
     * their branch (the Path B refund story — the original branch must SEE
     * the return it completes; the garments arrive there through the
     * standard transfer receive, and the refund is processed at the branch
     * per docs/19 §Session 5.7 deliverable 2). Date is free here (ADR-018
     * transactional-search boundary — single-return lookup any date); the
     * aggregate LIST enforces the today-pin separately.
     *
     * Enforced by the single-document read surfaces (5.5/5.7/5.9) on top of
     * the view token.
     */
    public function viewData(User $user, SalesReturn $salesReturn): bool
    {
        if ($user->hasRole('main_branch_admin')) {
            return true;
        }

        if ($user->is_online_channel) {
            return $salesReturn->return_type === SalesReturn::TYPE_ONLINE;
        }

        if ((int) $salesReturn->branch_id === (int) $user->assigned_branch_id) {
            return true;
        }

        // The Path B visibility extension (Session 5.7): a PHYSICAL branch
        // sees an online return ONLY when one of its items routes back to
        // that branch (the return item's online order item names the
        // source branch — the route-back transfer's destination). A branch
        // with no routing involvement finds the return invisible, exactly
        // as before.
        if ($salesReturn->return_type === SalesReturn::TYPE_ONLINE) {
            return $salesReturn->items()
                ->whereHas('onlineOrderItem', fn ($query) => $query->where('source_branch_id', $user->assigned_branch_id))
                ->exists();
        }

        return false;
    }

    /**
     * Initiate a PHYSICAL return at the counter (WF-10). return.initiate:
     * admin / branch_supervisor (own branch) / salesperson (docs/05 §4.1
     * "Initiate physical return — Salesperson: Yes"; the seeder grant
     * correction landed in Session 5.1). Branch + eligibility rules are
     * owned by ReturnService (5.4) under the row locks.
     */
    public function initiatePhysical(User $user): bool
    {
        return $user->can('return.initiate')
            && ! $user->is_online_channel;
    }

    /**
     * Initiate an ONLINE return (WF-11). The SAME return.initiate token —
     * channel-scoped per docs/19 §3.7 decision 12: online_team /
     * online_supervisor (both is_online_channel users) / admin.
     *
     * SEEDER NOTE (docs/19 §3.5 correction 2): online_team gains the
     * return.initiate grant in the session that first enforces the online
     * path (Session 5.6) — the token exists, the policy surface is ready,
     * the grant lands with its flow.
     */
    public function initiateOnline(User $user): bool
    {
        return $user->can('return.initiate')
            && ($user->hasRole('main_branch_admin') || $user->is_online_channel);
    }

    /**
     * Approve a refund within the supervisor limit (docs/19 §3.5 row
     * "Approve physical return within limit"). The limit-aware amount
     * check lives on SalesReturn::canBeApprovedBy(); enforcement is the
     * ReturnService refund state machine (5.4).
     */
    public function approveLimited(User $user, SalesReturn $salesReturn): bool
    {
        return $user->can('return.approve.limited');
    }

    /**
     * Approve a refund above the limit — admin ONLY (docs/05 §4.1 row
     * "Approve return (above limit): Yes / No / No / No / No").
     * Enforcement is the ReturnService refund state machine (5.4).
     */
    public function approveUnlimited(User $user, SalesReturn $salesReturn): bool
    {
        return $user->can('return.approve.unlimited');
    }

    /**
     * Process/complete a physical return's refund (WF-10 step 5 — the
     * salesperson selects the refund method and the system completes the
     * transaction). The SAME return.initiate token as initiation (docs/05
     * §4.1: initiation and refund processing are the same counter role);
     * the branch scope (own branch, admin exempt) is enforced in
     * ReturnService::completePhysicalReturn. Online-channel users are
     * excluded — the online refund path is 5.6's
     * online.refund.approve.limited surface.
     */
    public function completePhysical(User $user, SalesReturn $salesReturn): bool
    {
        return $user->can('return.initiate')
            && ! $user->is_online_channel;
    }

    /**
     * Link an exchange sale to a completed return (docs/20 §4.1 crux A —
     * Session 5.4's linkExchangeSale). The same counter authority as
     * completion: return.initiate, physical scope; branch scope enforced
     * in the service.
     */
    public function linkExchange(User $user, SalesReturn $salesReturn): bool
    {
        return $user->can('return.initiate')
            && ! $user->is_online_channel;
    }

    /**
     * Process an ONLINE return's operational completions (Session 5.6,
     * WF-11): Path A's refund-and-route completion AND Path B's routing
     * step. The SAME return.initiate token as initiation — channel-scoped
     * per docs/19 §3.7 decision 12 (the mirror of initiateOnline): the
     * online staff who receive a return also process its completion after
     * approval; admin exempt. The BRANCH scope (the online channel) is
     * enforced in OnlineReturnService (the TOCTOU split — the policy owns
     * the token, the service owns the state).
     */
    public function completeOnline(User $user, SalesReturn $salesReturn): bool
    {
        return $user->can('return.initiate')
            && ($user->hasRole('main_branch_admin') || $user->is_online_channel);
    }

    /**
     * Process a Path B refund AT THE ORIGINAL BRANCH (Session 5.6,
     * WF-11 Path B stage 2 — the money the branch pays out). The branch's
     * own approval authority: return.approve.limited (branch supervisor)
     * / unlimited (admin) — the LIMIT-AWARE context (above-limit returns
     * escalate to the admin, named) and the branch scope are enforced in
     * OnlineReturnService::processOriginalBranchRefund under the row
     * locks.
     */
    public function processBranchRefund(User $user, SalesReturn $salesReturn): bool
    {
        return $user->can('return.approve.limited')
            || $user->can('return.approve.unlimited');
    }
}
