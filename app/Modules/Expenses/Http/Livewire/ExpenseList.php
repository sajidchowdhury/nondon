<?php

namespace App\Modules\Expenses\Http\Livewire;

use App\Modules\Expenses\Models\Expense;
use App\Modules\Organization\Models\Branch;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * ExpenseList — the expense list + the admin's approval queue (Session 6.8,
 * docs/23 §Session 6.8 deliverable 1). ZERO business logic: a scoped read.
 *
 * Audiences (docs/23 §3.5 — expense.submit / expense.approve): a supervisor
 * sees THEIR branch's expenses (their own submissions and their branch's
 * rows) and starts TODAY-pinned (ADR-018 — an operational queue); the admin
 * sees every branch (a branch filter + a status filter) with any date range
 * (the one role the rule never pins). A salesperson / online team member has
 * no token → no access.
 */
class ExpenseList extends Component
{
    use WithPagination;

    public string $statusFilter = '';

    public string $branchFilter = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    public function mount(): void
    {
        $this->authorize('viewAny', Expense::class);

        if (! auth()->user()?->hasRole('main_branch_admin')) {
            $this->dateFrom = $this->dateTo = now()->toDateString();
        }
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatingBranchFilter(): void
    {
        $this->resetPage();
    }

    public function updatingDateFrom(): void
    {
        $this->resetPage();
    }

    public function updatingDateTo(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->statusFilter = '';
        $this->resetPage();

        if (auth()->user()?->hasRole('main_branch_admin')) {
            $this->branchFilter = $this->dateFrom = $this->dateTo = '';
        }
    }

    public function render()
    {
        $this->authorize('viewAny', Expense::class);

        $user = auth()->user();
        $isAdmin = $user->hasRole('main_branch_admin');

        $query = Expense::query()
            ->with(['branch:id,name,code', 'submitter:id,username,full_name', 'approver:id,username,full_name'])
            ->orderByDesc('id');

        if ($isAdmin) {
            if ($this->branchFilter !== '') {
                $query->where('branch_id', (int) $this->branchFilter);
            }
        } else {
            $query->where('branch_id', $user->assigned_branch_id);
        }

        if ($this->statusFilter !== '') {
            $query->where('status', $this->statusFilter);
        }

        $dateFrom = $isAdmin ? $this->dateFrom : now()->toDateString();
        $dateTo = $isAdmin ? $this->dateTo : now()->toDateString();

        if ($dateFrom !== '') {
            $query->whereDate('created_at', '>=', $dateFrom);
        }

        if ($dateTo !== '') {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        return view('livewire.expenses.list', [
            'expenses' => $query->paginate(25),
            // Pre-decision rows are the only ones that can still be pending
            // (the owner's decision of 2026-12-29: a booked expense is paid
            // at once) — the "Pending" filter exists for those alone.
            'hasLegacyPending' => Expense::query()->where('status', Expense::STATUS_PENDING)->when(! $isAdmin, fn ($q) => $q->where('branch_id', $user->assigned_branch_id))->exists(),
            'statusLabel' => fn (Expense $expense) => match ($expense->status) {
                Expense::STATUS_APPROVED => __('Paid'),
                Expense::STATUS_REJECTED => __('Rejected'),
                Expense::STATUS_PENDING => __('Waiting'),
                default => ucfirst((string) $expense->status),
            },
            'payerLabel' => function (Expense $expense) {
                if ($expense->status !== Expense::STATUS_APPROVED) {
                    return;
                }

                if ($expense->paidFrom() === Expense::PAID_FROM_TILL) {
                    return __('Cash in hand — :name', ['name' => $expense->submitter?->full_name ?? $expense->submitter?->username ?? '—']);
                }

                return __('Branch drawer');
            },
            'isAdmin' => $isAdmin,
            'branches' => $isAdmin ? Branch::query()->orderBy('name')->get(['id', 'name', 'code']) : collect(),
            'dateFilterLocked' => ! $isAdmin,
            'canSubmit' => $user->can('expense.submit'),
            'canApprove' => $user->can('expense.approve'),
        ])->layout('layouts.app');
    }
}
