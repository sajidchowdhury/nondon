<?php

namespace App\Modules\StockCount\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\StockCount\Models\StockAdjustment;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

/**
 * StockAdjustment authorization policy (docs/25 §Session 7.1 deliverable 4;
 * the docs/05 §4 matrix as amended in 7.1 + docs/25 §3.5).
 *
 * Token → method map:
 *  - stock_count.submit          → propose (7.4) — the supervisor's
 *                                  per-line adjustment PROPOSAL rides the
 *                                  count submission surface (the admin
 *                                  decides; a proposal alone never moves
 *                                  stock — docs/25 §3.7 decision 4);
 *  - garment.recovery.submit     → recoveryReport (7.5) — the supervisor's
 *                                  verified recovery report (WF-20 step
 *                                  3d) creates the pending `restore`
 *                                  adjustment;
 *  - garment.missing.report      → misplacedReport (7.6) — the misplaced
 *                                  report (WF-21 step 3a), ALL FIVE roles:
 *                                  any staff member who scans a barcode at
 *                                  a branch that is not the garment's
 *                                  recorded branch reports it (a valid
 *                                  barcode proves identity, not authority);
 *  - inventory.adjust.approve    → approve (7.4-7.6) — the Main Branch
 *                                  Admin ONLY (the WF-19 authority; the
 *                                  ONLY writer of stock_adjustment /
 *                                  recovery movements, decision 4);
 *  - view (no dedicated token)   → any adjustment-side token implies view
 *                                  (the derived read surface; branch
 *                                  scoping is data-level, the 6.x rule).
 */
class StockAdjustmentPolicy
{
    use HandlesAuthorization;

    /**
     * The branch rule behind every non-admin action (the StockCountPolicy
     * convention; the online channel reports and recovers in its custody).
     * An in-count adjustment is scoped by its COUNT's branch; an
     * out-of-count report (recovery/misplaced) by its recorded branch
     * (from_branch_id — where the garment is recorded to sit).
     */
    protected function actOnBranch(User $user, StockAdjustment $adjustment): bool
    {
        if ($user->hasRole('main_branch_admin')) {
            return true;
        }

        $countBranch = $adjustment->stockCount?->branch;
        $branchId = $countBranch?->id ?? $adjustment->from_branch_id;

        if ($branchId === null) {
            return false;
        }

        if ($user->is_online_channel) {
            return $countBranch !== null
                ? $countBranch->isOnlineChannel()
                : (int) $branchId === (int) $user->assigned_branch_id;
        }

        return (int) $user->assigned_branch_id === (int) $branchId;
    }

    /**
     * Propose an adjustment for a count discrepancy (rides the submission
     * surface — stock_count.submit; 7.4).
     */
    public function propose(User $user, StockAdjustment $adjustment): bool
    {
        if (! $user->can('stock_count.submit')) {
            return false;
        }

        return $this->actOnBranch($user, $adjustment);
    }

    /**
     * Submit a verified recovery report (WF-20 step 3d, 7.5) — creates the
     * pending `restore` adjustment.
     */
    public function recoveryReport(User $user, StockAdjustment $adjustment): bool
    {
        if (! $user->can('garment.recovery.submit')) {
            return false;
        }

        return $this->actOnBranch($user, $adjustment);
    }

    /**
     * Report a misplaced garment (WF-21 step 3a, 7.6) — ALL FIVE roles;
     * the report is filed AT the finding branch, which may be any branch
     * (the reporter's identity is authenticated; the DATA lands at the
     * recorded branch's queue via the adjustment's from_branch_id).
     */
    public function misplacedReport(User $user): bool
    {
        return $user->can('garment.missing.report');
    }

    /**
     * The adjustment decision (WF-19): approve or reject a pending
     * adjustment — the Main Branch Admin ONLY.
     */
    public function approve(User $user): bool
    {
        return $user->can('inventory.adjust.approve');
    }

    /**
     * View the adjustment list: any adjustment-side token implies view.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('stock_count.submit')
            || $user->can('stock_count.count')
            || $user->can('garment.recovery.submit')
            || $user->can('garment.missing.report')
            || $user->can('inventory.adjust.approve');
    }

    /**
     * View a specific adjustment. Same token surface as viewAny; the DATA
     * scope is branch-scoped — the admin everything, the supervisor their
     * branch's counts and adjustments, the online supervisor the channel's,
     * a salesperson their own counting sheets only.
     */
    public function view(User $user, StockAdjustment $adjustment): Response
    {
        if (! $this->viewAny($user)) {
            return Response::deny(__('You do not have permission to view stock adjustments.'));
        }

        if ($this->actOnBranch($user, $adjustment)) {
            return Response::allow();
        }

        return Response::deny(__('This stock adjustment belongs to another branch.'));
    }
}
