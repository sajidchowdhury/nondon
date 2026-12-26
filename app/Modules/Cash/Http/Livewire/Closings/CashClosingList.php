<?php

namespace App\Modules\Cash\Http\Livewire\Closings;

use App\Modules\Cash\Models\CashClosing;
use App\Modules\Organization\Models\Branch;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * CashClosingList — the daily-closing history (Session 6.7, docs/23
 * §Session 6.7 deliverable 2). ZERO business logic: a scoped, immutable
 * display of the closing documents (resolved rows show their resolution
 * notes).
 *
 * Scope: a supervisor / online supervisor sees THEIR branch's closings; the
 * admin sees every branch (with a branch filter). ADR-018: a per-branch
 * closing history is a TRANSACTIONAL SEARCH over day documents — any date
 * range is allowed for every viewer (the "today pin" belongs to operational
 * queues like the discrepancy queue, not to a document history); the branch
 * scope is the data boundary.
 *
 * Performance: eager-loaded branch + submitter; 25/page.
 */
class CashClosingList extends Component
{
    use WithPagination;

    public string $branchFilter = '';

    public string $dateFrom = '';

    public string $dateTo = '';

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
        $this->branchFilter = '';
        $this->dateFrom = '';
        $this->dateTo = '';
        $this->resetPage();
    }

    public function render()
    {
        $this->authorize('viewAny', CashClosing::class);

        $user = auth()->user();
        $isAdmin = $user->hasRole('main_branch_admin');

        $query = CashClosing::query()
            ->with(['branch:id,name,code', 'submitter:id,username,full_name'])
            ->orderByDesc('closing_date')
            ->orderByDesc('id');

        if ($isAdmin) {
            if ($this->branchFilter !== '') {
                $query->where('branch_id', (int) $this->branchFilter);
            }
        } else {
            $query->where('branch_id', $user->assigned_branch_id);
        }

        if ($this->dateFrom !== '') {
            $query->where('closing_date', '>=', $this->dateFrom);
        }

        if ($this->dateTo !== '') {
            $query->where('closing_date', '<=', $this->dateTo);
        }

        return view('livewire.cash.closings.list', [
            'closings' => $query->paginate(25),
            'branches' => $isAdmin ? Branch::query()->orderBy('name')->get(['id', 'name', 'code']) : collect(),
            'isAdmin' => $isAdmin,
            'canSubmit' => $user->can('cash.closing.submit'),
        ])->layout('layouts.app');
    }
}
