<?php

namespace App\Modules\Returns\Http\Livewire;

use App\Modules\Customers\Services\CustomerService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Returns\Models\SalesReturn;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * ReturnList — server-side paginated list of returns (25/page, doc 06
 * §6.3; Session 5.5, docs/19 §Session 5.5 deliverable 1 — the 4.4 list
 * pattern).
 *
 * Filters: refund status, branch (admin only — everyone else is
 * branch-scoped by HasBranchScope), date-from/date-to and customer phone
 * search (the same normalization the lookup uses).
 *
 * SCOPE (docs/19 §3.5 "View returns" row + HasBranchScope on SalesReturn):
 *  - main_branch_admin: all branches;
 *  - branch_supervisor: own branch;
 *  - salesperson: OWN returns (they processed them) — docs/05 §4.1 "own
 *    activity";
 *  - online roles: online-scoped (return_type = online) — their physical
 *    screens are policy-blocked, but viewAny grants read; the list shows
 *    them ONLY online returns (the 5.7 online surfaces build on this).
 *
 * DATE SEMANTICS (ADR-018, the 3.12.8/4.4 pattern): the list is an
 * aggregate operations window, so NON-ADMIN roles are pinned to TODAY —
 * the date inputs are disabled in the UI and the server IGNORES any
 * crafted (stale-widened) Livewire update. Only the Main Branch Admin may
 * query an arbitrary range. Single-return lookup is any date (ReturnView
 * — ADR-018's transactional-search boundary).
 *
 * Performance: eager-loaded customer/staff/branch/invoice + withCount —
 * no N+1 (query-count-proven in PhysicalReturnUiTest). purchase_cost and
 * supplier data are structurally absent (the Returns module never reads
 * them).
 */
class ReturnList extends Component
{
    use WithPagination;

    public string $statusFilter = '';

    public string $branchFilter = '';

    public string $phoneSearch = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    public function mount(): void
    {
        // Non-admins start pinned to today (ADR-018). The admin starts
        // with the full history (no date bound).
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

    public function updatingBranchFilter(): void
    {
        $this->resetPage();
    }

    public function updatingPhoneSearch(): void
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
        $this->branchFilter = '';
        $this->phoneSearch = '';
        $this->resetPage();

        // Non-admins can never clear the date pins — today-only (ADR-018).
        if (auth()->user()?->hasRole('main_branch_admin')) {
            $this->dateFrom = '';
            $this->dateTo = '';
        }
    }

    public function render()
    {
        $this->authorize('viewAny', SalesReturn::class);

        $user = auth()->user();
        $isAdmin = $user?->hasRole('main_branch_admin');

        $query = SalesReturn::query()
            ->with([
                'customer:id,phone,name',
                'processor:id,username,full_name',
                'branch:id,name,code',
                'originalSaleInvoice:id,invoice_number',
            ])
            ->withCount('items');

        // Data scope (the policy owns the token; the scope is data-level).
        if ($user?->hasRole('main_branch_admin')) {
            // Admin sees all branches; the branch filter narrows on top.
            if ($this->branchFilter !== '') {
                $query->where('branch_id', (int) $this->branchFilter);
            }
        } elseif ($user?->is_online_channel) {
            // Online roles: online-scoped (docs/19 §3.5).
            $query->where('return_type', SalesReturn::TYPE_ONLINE);
        } else {
            // Branch roles: own branch.
            $query->where('branch_id', $user?->assigned_branch_id);

            // Salesperson: OWN returns (the docs/05 §4.1 own-activity row).
            if ($user?->hasRole('salesperson') && ! $user->hasRole('branch_supervisor')) {
                $query->where('processed_by', $user->id);
            }
        }

        if ($this->statusFilter !== '') {
            $query->where('refund_status', $this->statusFilter);
        }

        $term = trim($this->phoneSearch);

        if ($term !== '') {
            $normalized = app(CustomerService::class)->normalizePhone($term);
            $query->whereHas('customer', fn (Builder $q) => $q->where('phone', 'ILIKE', "%{$normalized}%"));
        }

        // Date-range window (ADR-018). For non-admins the submitted values
        // are IGNORED — the server pins the window to today, so a crafted
        // Livewire update cannot widen the view (the 3.12.8/4.4 pattern).
        $dateFrom = $isAdmin ? $this->dateFrom : now()->toDateString();
        $dateTo = $isAdmin ? $this->dateTo : now()->toDateString();

        if ($dateFrom !== '' && $dateTo !== '') {
            $query->whereBetween('created_at', [$dateFrom.' 00:00:00', $dateTo.' 23:59:59']);
        } elseif ($dateFrom !== '') {
            $query->where('created_at', '>=', $dateFrom.' 00:00:00');
        } elseif ($dateTo !== '') {
            $query->where('created_at', '<=', $dateTo.' 23:59:59');
        }

        $returns = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(25);

        $branches = $isAdmin
            ? Branch::query()->orderBy('id')->get(['id', 'name', 'code'])
            : collect();

        return view('livewire.returns.list', [
            'returns' => $returns,
            'branches' => $branches,
            'dateFilterLocked' => ! $isAdmin,
        ])->layout('layouts.app');
    }
}
