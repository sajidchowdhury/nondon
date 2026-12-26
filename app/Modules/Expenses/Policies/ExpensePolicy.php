<?php

namespace App\Modules\Expenses\Policies;

use App\Modules\Expenses\Models\Expense;
use App\Modules\Identity\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Auth\Access\Response;

/**
 * Expense authorization policy (docs/23 §3.5 permission matrix, rows
 * "Submit expense" + "Approve expense" + the §3.5 read-scoping note) —
 * Session 6.1.
 *
 * Pre-declared tokens (RolePermissionSeeder since Phase 1):
 *
 *  - expense.submit — main_branch_admin, branch_supervisor,
 *    online_supervisor (salesperson/online_team: NO).
 *
 *  - expense.approve — main_branch_admin ONLY (the money event's
 *    authority; the branch debit is NOT balance-gated per ADR-025 —
 *    an approved expense is a settlement fact).
 *
 * Read scoping (§3.5 verbatim): the submitter sees their own; the
 * approver (admin) sees all; supervisors of the same branch see their
 * branch's rows — never the public disk, and expense evidence downloads
 * ride the same scope (6.5's authorized controller route).
 */
class ExpensePolicy
{
    use HandlesAuthorization;

    /** Submit an expense (WF-22 step 1). Token: expense.submit. */
    public function submit(User $user): bool
    {
        return $user->can('expense.submit');
    }

    /** Approve/reject an expense (WF-22 steps 4-5). Token: expense.approve. */
    public function approve(User $user): bool
    {
        return $user->can('expense.approve');
    }

    /** Browse the expense lists — submission authority, then scope. */
    public function viewAny(User $user): bool
    {
        return $user->can('expense.submit')
            || $user->can('expense.approve');
    }

    /** View one expense: authority + scope (submitter own / approver all / same-branch supervisor). */
    public function view(User $user, Expense $expense): Response
    {
        // The submitter's own rows.
        if ($expense->submitted_by === $user->id) {
            return Response::allow();
        }

        // The approver (admin) sees everything.
        if ($user->can('expense.approve')) {
            return Response::allow();
        }

        // Same-branch supervisor for their branch's rows.
        if ($user->can('expense.submit')
            && (int) $expense->branch_id === (int) $user->assigned_branch_id) {
            return Response::allow();
        }

        return Response::deny(__('You do not have permission to view this expense.'));
    }
}
