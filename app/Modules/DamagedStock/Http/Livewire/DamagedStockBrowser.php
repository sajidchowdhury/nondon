<?php

namespace App\Modules\DamagedStock\Http\Livewire;

use App\Modules\Audit\Services\AuditService;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Organization\Models\Branch;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * DamagedStockBrowser — the blocked-garment browser (Session 5.8, docs/19
 * §Session 5.8 deliverable 1; BRD §11.6 "separate damaged-stock area"
 * made visible).
 *
 * THE DAMAGE PIPELINE, read-only: garments whose current_status is
 * damaged (awaiting verification/routing, or kept damaged),
 * under_inspection (in Main Branch custody), returned_to_supplier, or
 * disposed — grouped by current branch and holding location. Sellable and
 * otherwise-healthy statuses (available, reserved, sold, in transit,
 * missing, frozen) are NOT damaged stock and never render here.
 *
 * SCOPE (docs/05 §4.1 "View returns / damaged stock" row): admin sees all
 * branches (+ the branch filter); every other role sees its assigned
 * branch only — a garment's damaged holding is physical, so the branch
 * scope is the garment's CURRENT branch.
 *
 * PURCHASE COST (the deliverable's escape hatch — the garment view rules
 * mirrored EXACTLY): purchase_cost is $hidden on the model; the admin's
 * view reveals it via withPurchaseCost() ONLY for the admin, and the
 * restricted-data access is logged (Security §4.3 —
 * AuditService::logDataAccess, the GarmentView pattern). Non-admins never
 * see the column at all.
 *
 * ADR-018: the browser is a STATE view (no operations-date window), so
 * there is no date filter to pin.
 */
class DamagedStockBrowser extends Component
{
    use WithPagination;

    public string $statusFilter = '';

    public string $branchFilter = '';

    public function mount(): void
    {
        $this->authorize('viewAny', DamageReport::class);
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatingBranchFilter(): void
    {
        $this->resetPage();
    }

    public function render()
    {
        $this->authorize('viewAny', DamageReport::class);

        $user = auth()->user();
        $isAdmin = $user?->hasRole('main_branch_admin');

        $query = Garment::query()
            ->whereIn('current_status', [
                Garment::STATUS_DAMAGED,
                Garment::STATUS_UNDER_INSPECTION,
                Garment::STATUS_RETURNED_TO_SUPPLIER,
                Garment::STATUS_DISPOSED,
            ])
            ->with(['product:id,code,name', 'productSize:id,size_label', 'currentBranch:id,name,code', 'currentLocation:id,name,code']);

        // Data scope (the policy owns the token; the scope is data-level).
        if ($isAdmin) {
            // Admin sees all branches; the branch filter narrows on top.
            if ($this->branchFilter !== '') {
                $query->where('current_branch_id', (int) $this->branchFilter);
            }
        } else {
            // Branch roles AND the online roles alike: their assigned
            // branch's damaged garments (physical custody).
            $query->where('current_branch_id', $user?->assigned_branch_id);
        }

        if ($this->statusFilter !== '') {
            $query->where('current_status', $this->statusFilter);
        }

        $garments = $query->orderBy('current_branch_id')->orderBy('current_status')->orderBy('barcode')->paginate(25);

        // THE ESCAPE HATCH — the garment view rules mirrored exactly:
        // purchase_cost revealed for the ADMIN ONLY (via withPurchaseCost),
        // and the restricted-data access is logged per garment
        // (Security §4.3 — the GarmentView pattern). Non-admins: the
        // attribute stays $hidden — structurally absent.
        if ($isAdmin) {
            $garments->getCollection()->each(function (Garment $garment) {
                $garment->withPurchaseCost();

                app(AuditService::class)->logDataAccess('purchase_cost', 'garment', $garment->id);
            });
        }

        $branches = $isAdmin
            ? Branch::query()->orderBy('id')->get(['id', 'name', 'code'])
            : collect();

        return view('livewire.damage.browser', [
            'garments' => $garments,
            'branches' => $branches,
            'isAdmin' => $isAdmin,
            'pipelineStatuses' => [
                Garment::STATUS_DAMAGED,
                Garment::STATUS_UNDER_INSPECTION,
                Garment::STATUS_RETURNED_TO_SUPPLIER,
                Garment::STATUS_DISPOSED,
            ],
        ])->layout('layouts.app');
    }
}
