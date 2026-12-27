<?php

namespace App\Modules\Sales\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\Sales\Models\PaymentMethod;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

/**
 * PaymentMethod authorization policy (Session 6.8 — docs/23 §3.7 decision
 * 14, §3.6): payment-method management is an ADMIN SETTINGS surface — a
 * PaymentMethod is configuration read by the POS, not a cash movement — so
 * it gates on the existing admin-only `system_settings.manage` token (the
 * printer-settings semantics) instead of a new token. `name` is immutable
 * (sale_payments references it by string); everything else is editable;
 * deactivation is the ONLY removal (methods referenced by history can
 * never be deleted — the soft-deactivation precedent).
 */
class PaymentMethodPolicy
{
    use HandlesAuthorization;

    /** Browse + edit the payment-method catalog. Token: system_settings.manage. */
    public function manage(User $user): bool
    {
        return $user->can('system_settings.manage');
    }

    /** Create a NEW catalog entry. Token: system_settings.manage — configuration, not cash (the manage semantics). */
    public function create(User $user): bool
    {
        return $user->can('system_settings.manage');
    }

    public function viewAny(User $user): bool
    {
        return $user->can('system_settings.manage');
    }

    public function update(User $user, PaymentMethod $method): Response
    {
        if ($user->can('system_settings.manage')) {
            return Response::allow();
        }

        return Response::deny(__('Only the Main Branch Admin can manage payment methods.'));
    }
}
