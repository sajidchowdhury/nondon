<?php

namespace App\Modules\Purchasing\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\Purchasing\Models\Purchase;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

class PurchasePolicy
{
    use HandlesAuthorization;

    /**
     * Determine whether the user can view the list of purchases.
     * Admin only (per BRD §4.1).
     */
    public function viewAny(User $user): bool
    {
        return $user->hasRole('main_branch_admin');
    }

    /**
     * Determine whether the user can view a specific purchase.
     * Admin only.
     */
    public function view(User $user, Purchase $purchase): Response
    {
        return $user->hasRole('main_branch_admin')
            ? Response::allow()
            : Response::deny(__('You do not have permission to view purchases.'));
    }

    /**
     * Determine whether the user can create purchases.
     * Admin only.
     */
    public function create(User $user): bool
    {
        return $user->hasRole('main_branch_admin');
    }

    /**
     * Determine whether the user can update a purchase.
     * Admin only, AND the purchase must be in draft status.
     */
    public function update(User $user, Purchase $purchase): bool
    {
        return $user->hasRole('main_branch_admin') && $purchase->isDraft();
    }

    /**
     * Determine whether the user can confirm a purchase.
     * Admin only, AND the purchase must be a draft.
     */
    public function confirm(User $user, Purchase $purchase): bool
    {
        return $user->hasRole('main_branch_admin') && $purchase->canBeConfirmed();
    }

    /**
     * Determine whether the user can assign sizes to a purchase's lines.
     *
     * The deferred size-assignment step: a purchase may be entered WITHOUT
     * sizes (the buyer does not know the breakdown yet) and have its line
     * quantities distributed across sizes later — on the invoice itself.
     * Allowed while the purchase is a draft OR confirmed but not yet being
     * received (splitting a line that is already received would orphan its
     * garments). Admin only, like every other purchase mutation.
     */
    public function assignSizes(User $user, Purchase $purchase): bool
    {
        return $user->hasRole('main_branch_admin')
            && in_array($purchase->status, [Purchase::STATUS_DRAFT, Purchase::STATUS_CONFIRMED], true);
    }

    /**
     * Determine whether the user can cancel a purchase.
     * Admin only, AND the purchase must be draft or confirmed.
     */
    public function cancel(User $user, Purchase $purchase): bool
    {
        return $user->hasRole('main_branch_admin') && $purchase->canBeCancelled();
    }

    /**
     * Determine whether the user can receive goods for a purchase.
     * Admin + Branch Supervisor (receiving staff).
     * The purchase must be confirmed or partially_received.
     *
     * Per Security §4.1: "Receive goods" is permitted for Main Admin AND
     * Branch Supervisor. In practice, receiving only happens at Main Branch:
     * supervisors must be assigned to the Main Branch (branch scope —
     * non-Main-Branch staff cannot receive even with the receive role).
     */
    public function receive(User $user, Purchase $purchase): bool
    {
        if (! $user->hasRole(['main_branch_admin', 'branch_supervisor'])) {
            return false;
        }

        if (! $purchase->canBeReceived()) {
            return false;
        }

        // Admins are Main-Branch staff by definition of their role.
        if ($user->hasRole('main_branch_admin')) {
            return true;
        }

        return $user->assignedBranch?->type === 'main';
    }

    /**
     * Determine whether the user can view purchase cost data.
     * Admin only (per BRD §7.4).
     */
    public function viewCost(User $user, Purchase $purchase): bool
    {
        return $user->hasRole('main_branch_admin');
    }

    /**
     * Determine whether the user can delete a purchase.
     * Purchases are never deleted — they are cancelled.
     */
    public function delete(User $user, Purchase $purchase): bool
    {
        return false;
    }
}
