<?php

namespace App\Modules\Transfers\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\Transfers\Models\TransferDiscrepancy;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

/**
 * TransferDiscrepancy authorization policy (docs/25 §Session 7.1
 * deliverable 4; docs/05 §4 "Investigate transfer discrepancies" row —
 * the Phase 3 hand-off anchor 6/7's resolution surface goes live in 7.6).
 *
 * Token → method map (NO new tokens — docs/25 §3.5 pins the row to the
 * EXISTING vocabulary):
 *  - stock_count.initiate        → investigate (supervisor+ read/investigate
 *                                  — the discrepancy is investigated at the
 *                                  RECEIVING branch; own-branch rule);
 *  - inventory.adjust.approve    → investigate (the admin too) AND resolve
 *                                  (admin ONLY — the resolution IS the
 *                                  disposition authority, WF-21/decision 8);
 *  - view (no dedicated token)   → investigate-or-resolve implies view;
 *                                  branch-scoped by the discrepancy's
 *                                  receiving branch (transferRequest.
 *                                  to_branch_id).
 *
 * The disposition is documentation-first on the pre-carried columns
 * (status/investigated_by/resolved_by/resolution_notes — Phase 3 built the
 * surface); the ORIGINAL row's garment lists are never mutated (decision 8).
 */
class TransferDiscrepancyPolicy
{
    use HandlesAuthorization;

    /**
     * Investigate a discrepancy (7.6): stock_count.initiate (supervisor+)
     * or inventory.adjust.approve (the admin) — at the RECEIVING branch
     * (own branch; the admin any branch; an online-channel user the
     * channel's inbound discrepancies).
     */
    public function investigate(User $user, TransferDiscrepancy $discrepancy): bool
    {
        if (! $user->can('stock_count.initiate') && ! $user->can('inventory.adjust.approve')) {
            return false;
        }

        return $this->actOnBranch($user, $discrepancy);
    }

    /**
     * Resolve a discrepancy (7.6): the Main Branch Admin ONLY
     * (inventory.adjust.approve — the disposition authority; the
     * investigation is supervisor+, the resolution is the admin's).
     */
    public function resolve(User $user, TransferDiscrepancy $discrepancy): bool
    {
        if (! $user->can('inventory.adjust.approve')) {
            return false;
        }

        return $this->actOnBranch($user, $discrepancy);
    }

    /**
     * View the discrepancy list: the investigate surface implies view.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('stock_count.initiate')
            || $user->can('inventory.adjust.approve');
    }

    /**
     * View a specific discrepancy — branch-scoped by the RECEIVING branch
     * (the receiving branch recorded the discrepancy; its supervisor
     * investigates it there).
     */
    public function view(User $user, TransferDiscrepancy $discrepancy): Response
    {
        if (! $this->viewAny($user)) {
            return Response::deny(__('You do not have permission to view transfer discrepancies.'));
        }

        if ($this->actOnBranch($user, $discrepancy)) {
            return Response::allow();
        }

        return Response::deny(__('This transfer discrepancy belongs to another branch.'));
    }

    /**
     * The branch rule: the RECEIVING branch (transfer_request.to_branch_id)
     * owns the discrepancy.
     */
    protected function actOnBranch(User $user, TransferDiscrepancy $discrepancy): bool
    {
        if ($user->hasRole('main_branch_admin')) {
            return true;
        }

        $receivingBranch = $discrepancy->transferRequest?->to_branch_id;

        if ($receivingBranch === null) {
            return false;
        }

        if ($user->is_online_channel) {
            return (int) $receivingBranch === (int) $user->assigned_branch_id;
        }

        return (int) $user->assigned_branch_id === (int) $receivingBranch;
    }
}
