<?php

namespace App\Modules\Courier\Http\Livewire\Settlements;

use App\Modules\Courier\Models\CourierSettlement;
use App\Modules\Courier\Models\CourierSettlementLine;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * CourierSettlementList — server-side paginated settlement list (25/page,
 * doc 06 §6.3), Session 4.8.
 *
 * Scope (docs/17 §3.5): settlements are online-channel documents — the
 * courier.settlement.reconcile holders (online_supervisor +
 * main_branch_admin) see them all; every other role has no access
 * (policy viewAny).
 *
 * Date-range semantics (ADR-018, the 3.12.8 pattern the order list uses):
 * NON-ADMIN roles are pinned to TODAY — their date inputs are disabled
 * and the server IGNORES any crafted (stale-widened) Livewire update.
 * Only the Main Branch Admin may query an arbitrary range.
 *
 * The disputed flag surfaces any settlement holding unmatched / short /
 * excess / duplicate lines — the WF-16 "remains visible for
 * investigation" requirement; the consolidated admin report is Phase 9
 * reporting (@deferred).
 *
 * Performance: eager-loaded reconciler + withCount('lines') — no N+1
 * (query-count-proven in CourierSettlementTest). purchase_cost and
 * supplier data are structurally absent (the Courier module never reads
 * them).
 */
class CourierSettlementList extends Component
{
    use WithPagination;

    public string $statusFilter = '';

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

        // Non-admins can never clear the date pins — today-only (ADR-018).
        if (auth()->user()?->hasRole('main_branch_admin')) {
            $this->dateFrom = '';
            $this->dateTo = '';
        }
    }

    public function render()
    {
        $this->authorize('viewAny', CourierSettlement::class);

        $isAdmin = auth()->user()?->hasRole('main_branch_admin');

        $query = CourierSettlement::query()
            ->with(['reconciler:id,username,full_name'])
            ->withCount('lines');

        if ($this->statusFilter) {
            $query->where('status', $this->statusFilter);
        }

        // Date-range window (ADR-018). For non-admins the submitted values
        // are IGNORED — the server pins the window to today, so a crafted
        // Livewire update cannot widen the view (the 3.12.8 pattern).
        $dateFrom = $isAdmin ? $this->dateFrom : now()->toDateString();
        $dateTo = $isAdmin ? $this->dateTo : now()->toDateString();

        if ($dateFrom !== '' && $dateTo !== '') {
            $query->whereBetween('settlement_date', [$dateFrom, $dateTo]);
        } elseif ($dateFrom !== '') {
            $query->where('settlement_date', '>=', $dateFrom);
        } elseif ($dateTo !== '') {
            $query->where('settlement_date', '<=', $dateTo);
        }

        $settlements = $query->orderByDesc('id')->paginate(25);

        // The disputed flags for the CURRENT page only (bounded read).
        $disputedIds = CourierSettlementLine::query()
            ->select('courier_settlement_id')
            ->whereIn('match_status', [
                CourierSettlement::MATCH_UNMATCHED,
                CourierSettlement::MATCH_SHORT,
                CourierSettlement::MATCH_EXCESS,
                CourierSettlement::MATCH_DUPLICATE,
            ])
            ->whereIn('courier_settlement_id', $settlements->getCollection()->modelKeys())
            ->distinct()
            ->pluck('courier_settlement_id')
            ->all();

        return view('livewire.courier.settlements.list', [
            'settlements' => $settlements,
            'disputedIds' => $disputedIds,
            'dateFilterLocked' => ! $isAdmin,
        ])->layout('layouts.app');
    }
}
