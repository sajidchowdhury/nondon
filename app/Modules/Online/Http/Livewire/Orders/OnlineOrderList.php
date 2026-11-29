<?php

namespace App\Modules\Online\Http\Livewire\Orders;

use App\Modules\Customers\Services\CustomerService;
use App\Modules\Online\Models\OnlineOrder;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * OnlineOrderList — server-side paginated list of online orders (25/page,
 * doc 06 §6.3), Session 4.4.
 *
 * Filters: order status, payment status, date-from/date-to (ADR-018) and
 * customer phone search (normalized prefix/substring match — the same
 * normalization the order creation used, so "+8801712..." finds the order
 * entered as "01712...").
 *
 * Scope (docs/17 §4.4): orders are CHANNEL documents — there is no branch
 * pivot. Every permitted role (online_team, online_supervisor,
 * main_branch_admin) sees the whole online channel; branch roles have no
 * order access at all (policy viewAny).
 *
 * Date-range semantics (ADR-018, the 3.12.8 pattern): the list is an
 * operations window, so NON-ADMIN roles are pinned to TODAY — their date
 * inputs are disabled in the UI and the server IGNORES any crafted
 * (stale-widened) Livewire update. Only the Main Branch Admin may query an
 * arbitrary range.
 *
 * Performance: eager-loaded customer/staff + withCount('items') — no N+1
 * (query-count-proven in OnlineOrderUiTest). purchase_cost and supplier
 * data are structurally absent (the Online module never reads them).
 */
class OnlineOrderList extends Component
{
    use WithPagination;

    public string $statusFilter = '';

    public string $paymentStatusFilter = '';

    public string $phoneSearch = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    public function mount(): void
    {
        // Non-admins start pinned to today (ADR-018). The admin starts with
        // the full history (no date bound).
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

    public function updatingPaymentStatusFilter(): void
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
        $this->paymentStatusFilter = '';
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
        $this->authorize('viewAny', OnlineOrder::class);

        $isAdmin = auth()->user()?->hasRole('main_branch_admin');

        $query = OnlineOrder::query()
            ->with(['customer:id,phone,name', 'staff:id,username'])
            ->withCount('items');

        if ($this->statusFilter) {
            $query->where('status', $this->statusFilter);
        }

        if ($this->paymentStatusFilter) {
            $query->where('payment_status', $this->paymentStatusFilter);
        }

        // Customer phone search: the submitted term is normalized the same
        // way order creation normalized it (CustomerService::normalizePhone),
        // then matched as a substring against the stored phone.
        $term = trim($this->phoneSearch);

        if ($term !== '') {
            $normalized = app(CustomerService::class)->normalizePhone($term);
            $query->whereHas('customer', fn ($q) => $q->where('phone', 'ILIKE', "%{$normalized}%"));
        }

        // Date-range window (ADR-018). For non-admins the submitted values
        // are IGNORED — the server pins the window to today, so a crafted
        // Livewire update cannot widen the view (the 3.12.8 pattern).
        $dateFrom = $isAdmin ? $this->dateFrom : now()->toDateString();
        $dateTo = $isAdmin ? $this->dateTo : now()->toDateString();

        if ($dateFrom !== '' && $dateTo !== '') {
            $query->whereBetween('created_at', [$dateFrom.' 00:00:00', $dateTo.' 23:59:59']);
        } elseif ($dateFrom !== '') {
            $query->where('created_at', '>=', $dateFrom.' 00:00:00');
        } elseif ($dateTo !== '') {
            $query->where('created_at', '<=', $dateTo.' 23:59:59');
        }

        $orders = $query->orderByDesc('id')->paginate(25);

        return view('livewire.online.orders.list', [
            'orders' => $orders,
            'dateFilterLocked' => ! $isAdmin,
        ])->layout('layouts.app');
    }
}
