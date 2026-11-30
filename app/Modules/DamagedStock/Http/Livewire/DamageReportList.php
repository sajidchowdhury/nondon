<?php

namespace App\Modules\DamagedStock\Http\Livewire;

use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\Organization\Models\Branch;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * DamageReportList — the WF-12 tracking list (Session 5.8, docs/19
 * §Session 5.8 deliverable 1; the 4.4/5.5 list pattern).
 *
 * STATUS PIPELINE: pending → verified → inspected → disposed, with the
 * disposition vocabulary rendered alongside (DamageReport::statusLabels /
 * dispositionLabels — the model's shared labels).
 *
 * SCOPE (docs/05 §4.1 "View returns / damaged stock" row + the policy's
 * custody-state note — the report row's branch_id is the REPORTING branch,
 * stable across the whole journey):
 *  - main_branch_admin: all branches (+ the branch filter narrows);
 *  - every other role: reports reported at the user's assigned branch
 *    (the online roles' assigned branch IS the online channel — their
 *    channel's reports; the custody routing to Main Branch crosses
 *    branches BY DESIGN but the DOCUMENT ownership never moves).
 *
 * DATE SEMANTICS (ADR-018, the 3.12.8/4.4/5.5 pattern): the list is an
 * aggregate operations window, so NON-ADMIN roles are pinned to TODAY on
 * reported_at — the date inputs are disabled in the UI and the server
 * IGNORES any crafted (stale-widened) Livewire update. Only the Main
 * Branch Admin may query an arbitrary range.
 *
 * THE DISCOVERY PATH (the 5.7 recorded pattern): the report-NUMBER lookup
 * on the same screen — a single record, ANY date, data-scoped. A pending
 * report from yesterday that awaits today's verification is discoverable
 * by its DMG number without widening the aggregate window.
 *
 * Performance: eager-loaded garment/product/branch/staff — no N+1.
 * purchase_cost and supplier data are structurally absent (the
 * DamagedStock module never reads them).
 */
class DamageReportList extends Component
{
    use WithPagination;

    public string $statusFilter = '';

    public string $branchFilter = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    public string $numberSearch = '';

    public string $searchError = '';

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
        $this->searchError = '';
        $this->resetPage();

        // Non-admins can never clear the date pins — today-only (ADR-018).
        if (auth()->user()?->hasRole('main_branch_admin')) {
            $this->dateFrom = '';
            $this->dateTo = '';
        }
    }

    /**
     * The ADR-018 discovery path: exact report-number lookup — one record,
     * any date, data-scoped (a foreign-branch number renders the SAME
     * not-found message — no existence leak).
     */
    public function findReport(): void
    {
        $number = trim($this->numberSearch);
        $this->searchError = '';

        if ($number === '') {
            $this->searchError = __('Enter a damage report number (DMG-...).');

            return;
        }

        $report = DamageReport::where('report_number', $number)->first();

        if (! $report) {
            $this->searchError = __('No damage report found with number :number.', ['number' => $number]);

            return;
        }

        $user = auth()->user();

        if (! $user?->hasRole('main_branch_admin')
            && (int) $report->branch_id !== (int) $user?->assigned_branch_id) {
            // Same message as a genuinely unknown number — the scoped
            // user cannot discover foreign documents (no existence leak).
            $this->searchError = __('No damage report found with number :number.', ['number' => $number]);

            return;
        }

        $this->redirect(route('damage-reports.show', ['reportId' => $report->id]), navigate: true);
    }

    public function render()
    {
        $this->authorize('viewAny', DamageReport::class);

        $user = auth()->user();
        $isAdmin = $user?->hasRole('main_branch_admin');

        $query = DamageReport::query()
            ->with([
                'garment:id,barcode,fiscal_year_serial,current_status,is_clearance,product_id,product_size_id',
                'garment.product:id,code,name',
                'garment.productSize:id,size_label',
                'branch:id,name,code',
                'reporter:id,username,full_name',
            ]);

        // Data scope (the policy owns the token; the scope is data-level).
        if ($isAdmin) {
            // Admin sees all branches; the branch filter narrows on top.
            if ($this->branchFilter !== '') {
                $query->where('branch_id', (int) $this->branchFilter);
            }
        } else {
            // Branch roles AND the online roles alike: their assigned
            // branch's reports (the online channel is a branch).
            $query->where('branch_id', $user?->assigned_branch_id);
        }

        if ($this->statusFilter !== '') {
            $query->where('status', $this->statusFilter);
        }

        // Date-range window on reported_at (ADR-018). For non-admins the
        // submitted values are IGNORED — the server pins the window to
        // today, so a crafted Livewire update cannot widen the view.
        $dateFrom = $isAdmin ? $this->dateFrom : now()->toDateString();
        $dateTo = $isAdmin ? $this->dateTo : now()->toDateString();

        if ($dateFrom !== '' && $dateTo !== '') {
            $query->whereBetween('reported_at', [$dateFrom.' 00:00:00', $dateTo.' 23:59:59']);
        } elseif ($dateFrom !== '') {
            $query->where('reported_at', '>=', $dateFrom.' 00:00:00');
        } elseif ($dateTo !== '') {
            $query->where('reported_at', '<=', $dateTo.' 23:59:59');
        }

        $reports = $query->orderByDesc('reported_at')->orderByDesc('id')->paginate(25);

        $branches = $isAdmin
            ? Branch::query()->orderBy('id')->get(['id', 'name', 'code'])
            : collect();

        return view('livewire.damage.list', [
            'reports' => $reports,
            'branches' => $branches,
            'statusLabels' => DamageReport::statusLabels(),
            'dispositionLabels' => DamageReport::dispositionLabels(),
            'dateFilterLocked' => ! $isAdmin,
        ])->layout('layouts.app');
    }
}
