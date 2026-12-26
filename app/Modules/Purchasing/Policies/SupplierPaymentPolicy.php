<?php

namespace App\Modules\Purchasing\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\Purchasing\Models\SupplierPayment;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

/**
 * SupplierPayment authorization policy (docs/23 §3.5 permission matrix,
 * row "Record/confirm supplier payment") — Session 6.1. Lives in
 * Purchasing: the token's own module (docs/23 §3.7 decision 2).
 *
 * Pre-declared token (RolePermissionSeeder since Phase 1, module =
 * 'purchasing'):
 *
 *  - supplier.payment.record — main_branch_admin ONLY. Payments are
 *    made by the Main Branch Admin (the physical money leaves Main
 *    Branch — docs/23 §3.7 decision 10); record + confirm + reverse all
 *    ride this ONE token.
 *
 * docs/05 §4.1 (verified by the 6.9 sweep): purchase cost, supplier
 * info, profit — always hidden for non-admin. Supplier outstanding
 * display rides supplier.payment.record (+ supplier.manage for the
 * supplier screens that already exist) — every non-admin is denied here.
 */
class SupplierPaymentPolicy
{
    use HandlesAuthorization;

    /** Record a payment draft (WF-23 step 1). Token: supplier.payment.record. */
    public function record(User $user): bool
    {
        return $user->can('supplier.payment.record');
    }

    /** Confirm a payment (the money event, WF-23 step 3) / reverse it (step 9). */
    public function confirm(User $user): bool
    {
        return $user->can('supplier.payment.record');
    }

    /** Browse the payment history. Admin-only surface. */
    public function viewAny(User $user): bool
    {
        return $user->can('supplier.payment.record');
    }

    /** View one payment (credit notes included). Admin-only surface. */
    public function view(User $user, SupplierPayment $payment): Response
    {
        if ($user->can('supplier.payment.record')) {
            return Response::allow();
        }

        return Response::deny(__('You do not have permission to view supplier payments.'));
    }
}
