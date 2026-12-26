<?php

namespace App\Modules\Cash\Http\Livewire\Handovers;

use App\Modules\Cash\Models\CashHandover;
use App\Modules\Cash\Services\CashQueryService;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * CashHandoverList — the handover list, scoped by authority (Session 6.7,
 * docs/23 §Session 6.7 deliverable 1). ZERO business logic: a scoped read
 * through the policy + the query service.
 *
 * Three audiences, one screen (the §3.5 read scoping — no new tokens):
 *  - a SALESPERSON (initiate token) sees THEIR OWN handovers and their
 *    current balance (the WF-13 step 1c display lives here and on the
 *    initiate form);
 *  - a SUPERVISOR (receive token) sees their BRANCH's handovers — the
 *    pending ones addressed to them are the receive queue (highlighted);
 *  - the ADMIN sees every branch's rows (the all-branch operational view).
 *
 * ADR-018 (the CourierSettlementList pattern): non-admins are pinned to
 * TODAY — their date inputs are disabled and the server IGNORES crafted
 * Livewire updates; the admin may query an arbitrary range. Today-pinned
 * because a handover is an operational document (the queue is "what is
 * open now"), not a transactional search.
 *
 * Performance: eager-loaded participants + branch; 25/page (docs/06 §6.3).
 * No supplier or cost data exists anywhere in this module.
 */
class CashHandoverList extends Component
{
    use WithPagination;

    public string $statusFilter = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    public function mount(): void
    {
        if (! auth()->user()?->hasRole('main_branch_admin')) {
            $this->dateFrom = $this->dateTo = now()->toDateString();
        }
    }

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
        $this->resetPage();

        if (auth()->user()?->hasRole('main_branch_admin')) {
            $this->dateFrom = $this->dateTo = '';
        }
    }

    public function render()
    {
        $this->authorize('viewAny', CashHandover::class);

        $user = auth()->user();
        $isAdmin = $user->hasRole('main_branch_admin');
        $canReceive = $user->can('cash.handover.receive');

        $query = CashHandover::query()
            ->with(['fromUser:id,username,full_name', 'toUser:id,username,full_name', 'branch:id,name,code'])
            ->orderByDesc('id');

        // The DATA scope (the policy owns the token; this is the scoping).
        if (! $isAdmin) {
            if ($canReceive) {
                $query->where('branch_id', $user->assigned_branch_id);
            } else {
                $query->where('from_user_id', $user->id);
            }
        }

        if ($this->statusFilter !== '') {
            $query->where('status', $this->statusFilter);
        }

        // ADR-018: non-admins pinned to today server-side.
        $dateFrom = $isAdmin ? $this->dateFrom : now()->toDateString();
        $dateTo = $isAdmin ? $this->dateTo : now()->toDateString();

        if ($dateFrom !== '' && $dateTo !== '') {
            $query->whereBetween('created_at', [$dateFrom.' 00:00:00', $dateTo.' 23:59:59']);
        } elseif ($dateFrom !== '') {
            $query->where('created_at', '>=', $dateFrom.' 00:00:00');
        } elseif ($dateTo !== '') {
            $query->where('created_at', '<=', $dateTo.' 23:59:59');
        }

        $handovers = $query->paginate(25);

        return view('livewire.cash.handovers.list', [
            'handovers' => $handovers,
            'dateFilterLocked' => ! $isAdmin,
            'myBalance' => app(CashQueryService::class)->salespersonBalance($user),
            'canInitiate' => $user->can('cash.handover.initiate'),
            'canReceive' => $canReceive,
            'isAdmin' => $isAdmin,
        ])->layout('layouts.app');
    }
}
