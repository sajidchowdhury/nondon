<?php

namespace App\Modules\Inventory\Http\Livewire\Stock;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Organization\Models\Branch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * CrossBranchStockBrowser — read-only all-branches stock visibility (Session 3.9).
 *
 * Shows per branch per product/size counts of available, reserved and
 * in_transit garments. All roles can view it (inventory.view.all_branches
 * is held by every role per doc 05 §4.1); NO role can mutate stock from
 * this view and purchase_cost / supplier info are never displayed.
 *
 * Performance targets (doc 06 §1.1): single aggregation query, no N+1,
 * all-branches query < 500ms.
 */
#[Title('All-Branch Stock')]
class CrossBranchStockBrowser extends Component
{
    public string $search = '';

    public ?int $sizeFilter = null;

    public ?int $branchFilter = null;

    /** Default view: available rows. Options: available|reserved|in_transit|all. */
    public string $statusFilter = 'available';

    public function updatingSearch(): void
    {
        $this->resetPageless();
    }

    public function updatingSizeFilter(): void
    {
        $this->resetPageless();
    }

    public function updatingBranchFilter(): void
    {
        $this->resetPageless();
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPageless();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->sizeFilter = null;
        $this->branchFilter = null;
        $this->statusFilter = 'available';
    }

    public function render()
    {
        $this->authorize('viewAny', Garment::class);

        $rows = $this->filterRowsForDisplay($this->aggregateRows());

        $branches = Branch::active()->orderBy('code')->get(['id', 'code', 'name']);
        $sizes = ProductSize::with('product:id,name')->active()->orderBy('size_label')->limit(200)->get();

        return view('livewire.inventory.stock.cross-branch-browser', [
            'rows' => $rows,
            'branches' => $branches,
            'sizes' => $sizes,
            'statusOptions' => [
                'available' => __('Available'),
                'reserved' => __('Reserved'),
                'in_transit' => __('In Transit'),
                'all' => __('All statuses'),
            ],
        ])->layout('layouts.app');
    }

    /**
     * Single aggregation query: per product/size/branch counts of
     * available, reserved and in_transit garments.
     *
     * Uses PostgreSQL FILTER clauses so one grouped query returns all
     * three status counts (no N+1, bounded query count). Returns every
     * row regardless of the current status filter — view narrowing is
     * applied separately by filterRowsForDisplay().
     *
     * @return Collection<int, object>
     */
    public function aggregateRows(): Collection
    {
        $statuses = [
            Garment::STATUS_AVAILABLE,
            Garment::STATUS_RESERVED,
            Garment::STATUS_IN_TRANSIT,
        ];

        $query = DB::table('garments as g')
            ->join('products as p', 'p.id', '=', 'g.product_id')
            ->leftJoin('product_sizes as ps', 'ps.id', '=', 'g.product_size_id')
            ->join('branches as b', 'b.id', '=', 'g.current_branch_id')
            ->select(
                'g.product_id',
                'g.product_size_id',
                'g.current_branch_id',
                'p.name as product_name',
                'p.code as product_code',
                'ps.size_label',
                'b.code as branch_code',
                'b.name as branch_name',
                DB::raw("COUNT(*) FILTER (WHERE g.current_status = 'available') as available_count"),
                DB::raw("COUNT(*) FILTER (WHERE g.current_status = 'reserved') as reserved_count"),
                DB::raw("COUNT(*) FILTER (WHERE g.current_status = 'in_transit') as in_transit_count"),
            )
            ->whereIn('g.current_status', $statuses)
            ->groupBy(
                'g.product_id', 'g.product_size_id', 'g.current_branch_id',
                'p.name', 'p.code', 'ps.size_label', 'b.code', 'b.name',
            );

        // Product search filter (name or code).
        if ($this->search !== '') {
            $term = mb_strtolower(trim($this->search));
            $productIds = Product::query()
                ->whereRaw('LOWER(name) LIKE ?', ["%{$term}%"])
                ->orWhereRaw('LOWER(code) LIKE ?', ["%{$term}%"])
                ->pluck('id');

            $query->whereIn('g.product_id', $productIds->isEmpty() ? [0] : $productIds);
        }

        if ($this->branchFilter) {
            $query->where('g.current_branch_id', $this->branchFilter);
        }

        if ($this->sizeFilter) {
            $query->where('g.product_size_id', $this->sizeFilter);
        }

        return $query->orderBy('p.name')->orderBy('ps.size_label')->orderBy('b.code')->get();
    }

    /**
     * Narrow which aggregate rows are displayed for the current status
     * filter. Rows always carry all three counts; the filter selects rows
     * where the chosen status count is > 0 ('all' keeps every row).
     *
     * @return Collection<int, object>
     */
    protected function filterRowsForDisplay(Collection $rows): Collection
    {
        return match ($this->statusFilter) {
            Garment::STATUS_AVAILABLE => $rows->filter(fn ($r) => $r->available_count > 0)->values(),
            Garment::STATUS_RESERVED => $rows->filter(fn ($r) => $r->reserved_count > 0)->values(),
            Garment::STATUS_IN_TRANSIT => $rows->filter(fn ($r) => $r->in_transit_count > 0)->values(),
            default => $rows->filter(fn ($r) => ($r->available_count + $r->reserved_count + $r->in_transit_count) > 0)->values(),
        };
    }

    protected function resetPageless(): void
    {
        // Read-only aggregate browser — no pagination to reset. Kept as a
        // hook for future paging so filter updates stay consistent.
    }
}
