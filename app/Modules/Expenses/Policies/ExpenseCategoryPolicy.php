<?php

namespace App\Modules\Expenses\Policies;

use App\Modules\Expenses\Models\ExpenseCategory;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * ExpenseCategory authorization — no new token (owner request, 2026-12-29):
 * whoever may BOOK an expense defines the heads it is booked under, and the
 * approver may too. The roles that cannot book (salesperson, the online
 * channel) cannot create heads; nobody deletes a head that documents already
 * use — it is deactivated, history stays readable.
 */
class ExpenseCategoryPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->can('expense.submit') || $user->can('expense.approve');
    }

    public function create(User $user): bool
    {
        return $user->can('expense.submit') || $user->can('expense.approve');
    }

    public function update(User $user, ExpenseCategory $category): bool
    {
        return $user->can('expense.submit') || $user->can('expense.approve');
    }
}
