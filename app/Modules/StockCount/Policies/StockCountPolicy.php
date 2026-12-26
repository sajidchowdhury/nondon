<?php

namespace App\Modules\StockCount\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\StockCount\Models\StockCount;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

/**
 * StockCount authorization policy (docs/25 §Session 7.1 deliverable 4;
 * the docs/05 §4 matrix as amended in 7.1 + docs/25 §3.5).
 *
 * Token → method map (no new tokens beyond the 7.1 amendment — the four
 * new tokens are docs/25 §3.6):
 *  - stock_count.initiate       → initiate (7.2) — admin / branch
 *                                 supervisor (own branch) / online
 *                                 supervisor (the channel — the 7.1
 *                                 seeder correction);
 *  - stock_count.freeze         → freeze (7.2) — same surface as initiate;
 *  - stock_count.count          → count (7.3) — ALL FIVE roles (counting
 *                                 staff scan the floor; a salesperson
 *                                 counts but must not initiate);
 *  - stock_count.submit         → submit (7.4) — admin / branch supervisor
 *                                 (own branch) / online supervisor;
 *  - inventory.adjust.approve   → approve (7.4) — the admin's whole-count
 *                                 decision (admin ONLY — the WF-19
 *                                 authority, separation of duties);
 *  - view (no dedicated token)  → any count-side token implies view — the
 *                                 DATA scope is branch-scoped via
 *                                 actOnBranch (admin everything; the
 *                                 supervisor their branch's counts; the
 *                                 online supervisor the channel's; the
 *                                 salesperson their own counting sheets —
 *                                 the 6.x read-scoping rule, enforced at
 *                                 the query level by the read surfaces).
 *
 * Purchase cost and supplier data are structurally absent from every count
 * payload (docs/05 §4.1) — the StockCount module never reads them.
 */
class StockCountPolicy
{
    use HandlesAuthorization;

    /**
     * The branch rule behind every non-admin action: the actor acts on
     * their own branch; an online-channel user acts on the online channel
     * branch; the admin acts on any branch.
     */
    public function actOnBranch(User $user, Branch $branch): bool
    {
        if ($user->hasRole('main_branch_admin')) {
            return true;
        }

        if ($user->is_online_channel) {
            return $branch->isOnlineChannel();
        }

        return (int) $user->assigned_branch_id === (int) $branch->id;
    }

    /**
     * Initiate a stock count (WF-17 step 1, 7.2).
     */
    public function initiate(User $user, Branch $branch): bool
    {
        if (! $user->can('stock_count.initiate')) {
            return false;
        }

        return $this->actOnBranch($user, $branch);
    }

    /**
     * Apply the count freeze (WF-18, 7.2).
     */
    public function freeze(User $user, Branch $branch): bool
    {
        if (! $user->can('stock_count.freeze')) {
            return false;
        }

        return $this->actOnBranch($user, $branch);
    }

    /**
     * Count — scan / record findings (WF-17 step 3, 7.3). ALL FIVE roles
     * (docs/05 §4 as amended — counting staff on the floor; own-branch /
     * channel data rule applies).
     */
    public function count(User $user, StockCount $stockCount): bool
    {
        if (! $user->can('stock_count.count')) {
            return false;
        }

        return $this->actOnBranch($user, $stockCount->branch);
    }

    /**
     * Submit the completed count with its per-discrepancy reasons
     * (WF-17 step 5, 7.4).
     */
    public function submit(User $user, StockCount $stockCount): bool
    {
        if (! $user->can('stock_count.submit')) {
            return false;
        }

        return $this->actOnBranch($user, $stockCount->branch);
    }

    /**
     * The whole-count decision (WF-17 step 6, 7.4): approve or reject the
     * submitted count — the Main Branch Admin ONLY (inventory.adjust.approve).
     */
    public function approve(User $user): bool
    {
        return $user->can('inventory.adjust.approve');
    }

    /**
     * View the count list: any count-side token implies view (the derived
     * read surface — no new tokens, docs/25 §3.5 read-scoping rule).
     */
    public function viewAny(User $user): bool
    {
        return $user->can('stock_count.initiate')
            || $user->can('stock_count.freeze')
            || $user->can('stock_count.count')
            || $user->can('stock_count.submit')
            || $user->can('inventory.adjust.approve');
    }

    /**
     * View a specific count. Same token surface as viewAny; the DATA scope
     * is branch-scoped (actOnBranch) — a salesperson sees the sheets they
     * count on, a supervisor their branch's, the online supervisor the
     * channel's, the admin everything.
     */
    public function view(User $user, StockCount $stockCount): Response
    {
        if (! $this->viewAny($user)) {
            return Response::deny(__('You do not have permission to view stock counts.'));
        }

        if ($this->actOnBranch($user, $stockCount->branch)) {
            return Response::allow();
        }

        return Response::deny(__('This stock count belongs to another branch.'));
    }
}
