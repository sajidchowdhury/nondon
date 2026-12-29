<?php

namespace App\Modules\Inventory\Http\Livewire\Stock;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Services\GarmentIdentityService;
use App\Modules\Organization\Models\Branch;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * CrossBranchStockBrowser — read-only all-branches stock visibility (Session 3.9).
 *
 * Shows per branch per product/size counts of available, reserved,
 * in_transit, frozen and missing garments. All roles can view it
 * (inventory.view.all_branches is held by every role per doc 05 §4.1); NO
 * role can mutate stock from this view and purchase_cost / supplier info
 * are never displayed.
 *
 * Performance targets (doc 06 §1.1): single aggregation query, no N+1,
 * all-branches query < 500ms.
 *
 * Session 3.12.10: the aggregate is now SERVER-SIDE PAGINATED (25 per page
 * per doc 06 §6.3). The raw aggregate rows (one per product×size×branch
 * combination) grow with the catalog and would otherwise all be loaded into
 * memory on every render. aggregateRows() is kept public and UNBOUNDED for
 * programmatic consumers (the Session 3.9 lifecycle and performance tests
 * call it directly); the rendered view uses paginateRows(), which narrows
 * the displayed rows via SQL HAVING clauses (equivalent to the old
 * filterRowsForDisplay) and applies LIMIT/OFFSET in PostgreSQL.
 *
 * Session 7.7 (docs/16 R3): the aggregate reads the `garment_current_stock`
 * PROJECTION — the fast-read mirror the movement ledger maintains
 * transactionally (InventoryMovementService::record()) — joined to garments
 * only for the product/size grouping keys and the display names. The state
 * columns (status, branch) come from the projection; the three-way
 * consistency battery (tests/Feature/Inventory/ProjectionConsistencyTest.php)
 * is the safety net that makes this read path verifiable, and it now tracks
 * frozen and missing beside the operational trio — the stock-control states
 * Phase 7 introduced.
 */
#[Title('All-Branch Stock')]
class CrossBranchStockBrowser extends Component
{
    use WithPagination;

    public string $search = '';

    public ?int $sizeFilter = null;

    public ?int $branchFilter = null;

    /** Default view: available rows. Options: available|reserved|in_transit|frozen|missing|all. */
    public string $statusFilter = 'available';

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingSizeFilter(): void
    {
        $this->resetPage();
    }

    public function updatingBranchFilter(): void
    {
        $this->resetPage();
    }

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->sizeFilter = null;
        $this->branchFilter = null;
        $this->statusFilter = 'available';
        $this->resetPage();
    }

    public function render()
    {
        return view('livewire.inventory.stock.cross-branch-browser', $this->pageData() + [
            'heading' => __('All-Branch Stock'),
            'subtitle' => __('Cross-branch stock visibility — read-only. Restricted commercial data is never shown here.'),
            'searchPlaceholder' => __('Search by product name, code, or scan a tag'),
        ])->layout('layouts.app');
    }

    /**
     * Everything the aggregate grid needs. Shared with the counter's Stock
     * page (StockAvailability renders the SAME grid under its own title — the
     * owner asked for /stock to be "just like" /stock/cross-branch,
     * 2026-12-29), so the two screens can never drift apart.
     *
     * @return array{rows: LengthAwarePaginator, branches: Collection, sizes: Collection, statusOptions: array<string, string>}
     */
    protected function pageData(): array
    {
        $this->authorize('viewAny', Garment::class);

        return [
            'rows' => $this->paginateRows(),
            'branches' => Branch::active()->orderBy('code')->get(['id', 'code', 'name']),
            'sizes' => ProductSize::with('product:id,name')->active()->orderBy('size_label')->limit(200)->get(),
            'statusOptions' => [
                'available' => __('Available'),
                'reserved' => __('Reserved'),
                'in_transit' => __('In Transit'),
                'frozen' => __('Frozen'),
                'missing' => __('Missing'),
                'all' => __('All statuses'),
            ],
        ];
    }

    /**
     * Build the single-aggregation query (PostgreSQL FILTER clauses — one
     * grouped query returns all five tracked status counts, no N+1) with
     * the current filters applied. Callers execute it with get(), paginate()
     * or count().
     *
     * Session 7.7 (docs/16 R3): the DRIVING table is the
     * `garment_current_stock` projection (status + branch come from it —
     * `idx_gcs_status_branch` (current_status, current_branch_id) serves the
     * status/branch narrowing); `garments` is joined only for the
     * product/size grouping keys, products/sizes/branches for the display
     * names. The projection is updated transactionally by
     * InventoryMovementService::record() on every sanctioned movement
     * (ADR-020), so it cannot say anything the ledger does not — the
     * extended consistency battery proves the agreement.
     */
    protected function aggregateQueryBuilder(): QueryBuilder
    {
        $statuses = [
            Garment::STATUS_AVAILABLE,
            Garment::STATUS_RESERVED,
            Garment::STATUS_IN_TRANSIT,
            Garment::STATUS_FROZEN,
            Garment::STATUS_MISSING,
        ];

        $query = DB::table('garment_current_stock as gcs')
            ->join('garments as g', 'g.id', '=', 'gcs.garment_id')
            ->join('products as p', 'p.id', '=', 'g.product_id')
            ->leftJoin('product_sizes as ps', 'ps.id', '=', 'g.product_size_id')
            ->join('branches as b', 'b.id', '=', 'gcs.current_branch_id')
            ->select(
                'g.product_id',
                'g.product_size_id',
                'gcs.current_branch_id',
                'p.name as product_name',
                'p.code as product_code',
                'ps.size_label',
                'b.code as branch_code',
                'b.name as branch_name',
                DB::raw("COUNT(*) FILTER (WHERE gcs.current_status = 'available') as available_count"),
                DB::raw("COUNT(*) FILTER (WHERE gcs.current_status = 'reserved') as reserved_count"),
                DB::raw("COUNT(*) FILTER (WHERE gcs.current_status = 'in_transit') as in_transit_count"),
                DB::raw("COUNT(*) FILTER (WHERE gcs.current_status = 'frozen') as frozen_count"),
                DB::raw("COUNT(*) FILTER (WHERE gcs.current_status = 'missing') as missing_count"),
            )
            ->whereIn('gcs.current_status', $statuses)
            ->groupBy(
                'g.product_id', 'g.product_size_id', 'gcs.current_branch_id',
                'p.name', 'p.code', 'ps.size_label', 'b.code', 'b.name',
            );

        // Search: a full tag code or serial (the counter's "where is this
        // piece?") jumps to that piece's product × size × branch row; anything
        // else matches products by name or code. LIKE wildcards are literal.
        if ($this->search !== '') {
            $tag = $this->tagMatch();

            if ($tag !== null) {
                $query->where('g.product_id', $tag->product_id)
                    ->where('gcs.current_branch_id', $tag->current_branch_id);
                $tag->product_size_id === null
                    ? $query->whereNull('g.product_size_id')
                    : $query->where('g.product_size_id', $tag->product_size_id);
            } else {
                $term = mb_strtolower(trim($this->search));
                $like = '%'.addcslashes($term, '%_\\').'%';
                $productIds = Product::query()
                    ->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(code) LIKE ?', [$like])
                    ->pluck('id');

                $query->whereIn('g.product_id', $productIds->isEmpty() ? [0] : $productIds);
            }
        }

        if ($this->branchFilter) {
            $query->where('gcs.current_branch_id', $this->branchFilter);
        }

        if ($this->sizeFilter) {
            $query->where('g.product_size_id', $this->sizeFilter);
        }

        return $query->orderBy('p.name')->orderBy('ps.size_label')->orderBy('b.code');
    }

    /** @var Garment|null memoized per request — see tagMatch() */
    protected ?Garment $tagMatch = null;

    protected bool $tagResolved = false;

    /**
     * The garment the search box names, when the typed text is a FULL tag code
     * (NND-26-00001) or serial (26-00001); null otherwise. Memoized — the
     * builder and the paginator both ask.
     */
    protected function tagMatch(): ?Garment
    {
        if (! $this->tagResolved) {
            $this->tagResolved = true;
            $this->tagMatch = null;

            $term = trim($this->search);
            $identity = app(GarmentIdentityService::class);

            if (preg_match('/^\d{2}-\d{5}$/', $term) === 1) {
                $this->tagMatch = $identity->lookupBySerial($term);
            } elseif (preg_match('/^[A-Za-z]+-\d{2}-\d{5}$/', $term) === 1) {
                $this->tagMatch = $identity->lookupByBarcode(mb_strtoupper($term));
            }
        }

        return $this->tagMatch;
    }

    /**
     * Single aggregation query, executed in full. Programmatic consumers
     * (Session 3.9 lifecycle/performance tests) use this unbounded view of
     * EVERY product/size/branch row with all five tracked counts — the
     * current statusFilter is NOT applied here.
     *
     * @return Collection<int, object>
     */
    public function aggregateRows(): Collection
    {
        return $this->aggregateQueryBuilder()->get();
    }

    /**
     * The paginated, status-filtered view used by render(). SQL HAVING
     * clauses mirror the old filterRowsForDisplay() narrowing, so the
     * LIMIT/OFFSET applies to exactly the rows that would have been shown.
     */
    protected function paginateRows()
    {
        $query = $this->aggregateQueryBuilder();

        // A tag search names ONE piece: its row shows whatever is left of that
        // dress, size and branch — the status filter would otherwise hide it
        // (a reserved piece under the default "Available" view).
        if ($this->tagMatch() !== null) {
            return $query->paginate(25);
        }

        // Every grouped row has at least one garment of the five tracked
        // statuses (the WHERE restricts them), so 'all' needs no HAVING.
        match ($this->statusFilter) {
            Garment::STATUS_AVAILABLE => $query->havingRaw(
                "COUNT(*) FILTER (WHERE gcs.current_status = 'available') > 0"),
            Garment::STATUS_RESERVED => $query->havingRaw(
                "COUNT(*) FILTER (WHERE gcs.current_status = 'reserved') > 0"),
            Garment::STATUS_IN_TRANSIT => $query->havingRaw(
                "COUNT(*) FILTER (WHERE gcs.current_status = 'in_transit') > 0"),
            Garment::STATUS_FROZEN => $query->havingRaw(
                "COUNT(*) FILTER (WHERE gcs.current_status = 'frozen') > 0"),
            Garment::STATUS_MISSING => $query->havingRaw(
                "COUNT(*) FILTER (WHERE gcs.current_status = 'missing') > 0"),
            default => null,
        };

        return $query->paginate(25);
    }
}
