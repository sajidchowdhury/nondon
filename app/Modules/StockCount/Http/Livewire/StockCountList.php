<?php

namespace App\Modules\StockCount\Http\Livewire;

use App\Modules\Identity\Models\User;
use App\Modules\StockCount\Models\StockCount;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * StockCountList — the operational count list (Session 7.8 deliverable 1;
 * the 6.7/6.8 component-kit conventions — ZERO business logic here).
 *
 * Read scoping is the StockCountPolicy docblock contract, enforced at the
 * query level: the admin everything; the branch supervisor their branch's
 * counts; the online supervisor the channel's; the salesperson their own
 * counting sheets (the 6.x read-scoping rule). The ADR-018 today pin holds
 * for every non-admin — the SERVER-SIDE override ignores crafted values
 * (the 6.7 pattern: the blade disables the inputs, render() re-pins).
 */
class StockCountList extends Component
{
    use WithPagination;

    public string $statusFilter = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    public function updatingStatusFilter(): void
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
        $this->dateFrom = '';
        $this->dateTo = '';
        $this->resetPage();
    }

    public function render()
    {
        $this->authorize('viewAny', StockCount::class);

        /** @var User $user */
        $user = auth()->user();
        $isAdmin = $user->hasRole('main_branch_admin');

        $counts = StockCount::query()
            ->with(['branch', 'initiatedBy'])
            ->when(! $isAdmin, function ($query) use ($user) {
                if ($user->hasRole('branch_supervisor') || $user->is_online_channel) {
                    return $query->where('branch_id', $user->assigned_branch_id);
                }

                // A salesperson sees the sheets they count on (the policy
                // docblock's read scope — their own counting sheets only).
                return $query->where('counted_by', $user->id);
            })
            ->when($this->statusFilter !== '', function ($query) {
                return $query->where('status', $this->statusFilter);
            })
            ->when($isAdmin, function ($query) {
                if ($this->dateFrom !== '' && $this->dateTo !== '') {
                    return $query->whereBetween('created_at', [$this->dateFrom.' 00:00:00', $this->dateTo.' 23:59:59']);
                }

                if ($this->dateFrom !== '') {
                    return $query->where('created_at', '>=', $this->dateFrom.' 00:00:00');
                }

                if ($this->dateTo !== '') {
                    return $query->where('created_at', '<=', $this->dateTo.' 23:59:59');
                }

                return $query;
            })
            // ADR-018: the count list is an aggregate/report-side surface —
            // non-admins are pinned to today, server-side (crafted values
            // ignored; the blade's disabled inputs are presentation only).
            ->when(! $isAdmin, function ($query) {
                return $query->whereDate('created_at', today());
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(25);

        // The branch's open count drives the one-open-count banner (the
        // initiate form refuses while it stands — the refusal copy renders
        // verbatim on the initiate screen, the banner links to the sheet).
        $scopeBranchId = $isAdmin ? null : $user->assigned_branch_id;
        $openCount = $scopeBranchId !== null
            ? StockCount::where('branch_id', $scopeBranchId)
                ->whereIn('status', StockCount::OPEN_STATUSES)
                ->first()
            : null;

        return view('livewire.stock-count.list', [
            'counts' => $counts,
            'isAdmin' => $isAdmin,
            'dateFilterLocked' => ! $isAdmin,
            'canInitiate' => $user->can('stock_count.initiate'),
            'openCount' => $openCount,
            'openCountsTotal' => StockCount::whereIn('status', StockCount::OPEN_STATUSES)
                ->when(! $isAdmin, fn ($q) => $q->where('branch_id', (int) $user->assigned_branch_id))
                ->count(),
            'awaitingDecision' => StockCount::where('status', StockCount::STATUS_SUBMITTED)
                ->when(! $isAdmin, fn ($q) => $q->where('branch_id', (int) $user->assigned_branch_id))
                ->count(),
        ])->layout('layouts.app');
    }
}
