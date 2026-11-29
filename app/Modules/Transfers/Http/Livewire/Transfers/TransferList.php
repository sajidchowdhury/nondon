<?php

namespace App\Modules\Transfers\Http\Livewire\Transfers;

use App\Modules\Identity\Models\User;
use App\Modules\Transfers\Models\TransferRequest;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * TransferList — paginated list of transfer requests scoped to the user's
 * branch (from OR to). Filters: status, direction (incoming/outgoing) and
 * the requested-at date range (Session 3.12.8 — the transfer-activity
 * history deliverable from the Phase 3.8 plan).
 *
 * Date-range semantics (ADR-018, plan doc 14 §3.8): the transfer-activity
 * history is an aggregate report, so NON-ADMIN roles are restricted to the
 * CURRENT DAY — their date inputs are pinned to today and disabled in the
 * UI, and the server ignores any client-supplied dates for them. Only the
 * Main Branch Admin may query an arbitrary date range (backfilled history,
 * investigations).
 *
 * Role-gated actions are rendered per the policy in the detail view.
 */
class TransferList extends Component
{
    use WithPagination;

    public string $statusFilter = '';

    public string $directionFilter = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    public function mount(): void
    {
        // Non-admins start pinned to today (ADR-018). Admins start with the
        // full history (no date bound).
        if (! auth()->user()?->hasRole('main_branch_admin')) {
            $today = now()->toDateString();
            $this->dateFrom = $today;
            $this->dateTo = $today;
        }
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatingDirectionFilter(): void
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
        $this->directionFilter = '';
        $this->resetPage();

        // Non-admins can never clear the date pins — today-only (ADR-018).
        if (auth()->user()?->hasRole('main_branch_admin')) {
            $this->dateFrom = '';
            $this->dateTo = '';
        }
    }

    public function render()
    {
        $this->authorize('viewAny', TransferRequest::class);

        $user = auth()->user();
        $branchId = (int) $user?->assigned_branch_id;
        $isAdmin = $user?->hasRole('main_branch_admin');

        $query = TransferRequest::query()
            ->with(['fromBranch:id,code,name', 'toBranch:id,code,name', 'requestedBy:id,full_name,username'])
            // Session 4.5 (docs/17 §4.5 deliverable 3): online-bound transfers
            // (to_branch = the online channel) surface their linked order —
            // the FK is populated by OnlineOrderService::confirmOrder()
            // (Session 4.2). Regular Phase 3 transfers have null online_order_id
            // and simply show nothing here.
            ->with(['onlineOrder:id,order_number']);

        // Branch scope: non-admins see only transfers involving their own
        // branch. The admin is NOT branch-assigned — applying the scope to
        // them would match from_branch_id=0/to_branch_id=0 and always yield
        // an empty list (Session 3.12.8 fix), so admins see all transfers.
        if (! $isAdmin) {
            $query->where(function ($q) use ($branchId) {
                $q->where('from_branch_id', $branchId)
                    ->orWhere('to_branch_id', $branchId);
            });
        }

        if ($this->statusFilter) {
            $query->where('status', $this->statusFilter);
        }

        // Direction (incoming/outgoing) is meaningful only for branch-scoped
        // users; the admin has no single branch to measure against.
        if (! $isAdmin && $this->directionFilter === 'incoming') {
            $query->where('to_branch_id', $branchId);
        } elseif (! $isAdmin && $this->directionFilter === 'outgoing') {
            $query->where('from_branch_id', $branchId);
        }

        // Date-range history (Session 3.12.8). For non-admins the submitted
        // values are IGNORED — the server pins the window to today, so a
        // crafted Livewire update cannot widen a supervisor's view (ADR-018).
        $dateFrom = $isAdmin ? $this->dateFrom : now()->toDateString();
        $dateTo = $isAdmin ? $this->dateTo : now()->toDateString();

        if ($dateFrom !== '' && $dateTo !== '') {
            $query->whereBetween('requested_at', [$dateFrom.' 00:00:00', $dateTo.' 23:59:59']);
        } elseif ($dateFrom !== '') {
            $query->where('requested_at', '>=', $dateFrom.' 00:00:00');
        } elseif ($dateTo !== '') {
            $query->where('requested_at', '<=', $dateTo.' 23:59:59');
        }

        $transfers = $query->orderByDesc('id')->paginate(25);

        return view('livewire.transfers.list', [
            'transfers' => $transfers,
            'dateFilterLocked' => ! $isAdmin,
        ])->layout('layouts.app');
    }
}
