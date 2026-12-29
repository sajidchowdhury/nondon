<?php

namespace App\Modules\Inventory\Http\Livewire\Garments;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Organization\Models\Branch;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * The garments list — two views over ONE filtered query.
 *
 *  - GROUPED (the default — owner request 2026-12-29): one row per
 *    product × branch × status with the size list and the piece count
 *    ("DD · 34, 36, 38 · B1 · Available · 6 pcs"). Clicking a row opens
 *    that group's pieces in a modal — the same per-piece table below.
 *  - PIECES: the original per-piece table (barcode, serial, product, size,
 *    branch, status, actions), unchanged.
 *
 * Zero business logic lives here: the groups are a COUNT(*) over the same
 * Garment query the per-piece view runs, through the same scopes, so the two
 * views can never disagree. The modal re-runs that query narrowed to one
 * group — nothing is read from the client except the group key.
 */
class GarmentList extends Component
{
    use WithPagination;

    public string $viewMode = 'grouped';

    public string $search = '';

    public ?int $branchFilter = null;

    public ?string $statusFilter = null;

    public ?int $productFilter = null;

    public int $perPage = 25;

    /**
     * The group whose pieces the modal shows, or null when closed. ONLY this
     * key is component state: the pieces themselves are re-queried in render()
     * — a Collection of models cannot live in a public property (Livewire's
     * synthesizers hand it back mangled; the modal then crashed on `foreach`).
     *
     * @var array{product_id: int, branch_id: ?int, status: string}|null
     */
    public ?array $piecesGroup = null;

    public function updatingSearch(): void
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

    public function updatingProductFilter(): void
    {
        $this->resetPage();
    }

    public function updatingViewMode(): void
    {
        $this->resetPage();
        $this->closePieces();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->branchFilter = null;
        $this->statusFilter = null;
        $this->productFilter = null;
        $this->resetPage();
        $this->closePieces();
    }

    /**
     * Open one group's pieces — the SAME filtered query, narrowed to the key.
     * The key comes from the client, so a crafted key simply shows a group the
     * user could already see on this page (the same `viewAny` gate).
     */
    public function showPieces(int $productId, ?int $branchId, string $status): void
    {
        $this->authorize('viewAny', Garment::class);

        $this->piecesGroup = ['product_id' => $productId, 'branch_id' => $branchId, 'status' => $status];
    }

    public function closePieces(): void
    {
        $this->piecesGroup = null;
    }

    /**
     * The open group's pieces: the SAME filtered query, narrowed to the key —
     * so a filter change is reflected in the modal too. Null when closed.
     *
     * @return Collection<int, Garment>|null
     */
    protected function modalPieces()
    {
        if ($this->piecesGroup === null) {
            return;
        }

        return $this->filteredQuery()
            ->with(['product', 'productSize', 'currentBranch', 'fiscalYear'])
            ->where('product_id', $this->piecesGroup['product_id'])
            ->where('current_status', $this->piecesGroup['status'])
            ->when(
                $this->piecesGroup['branch_id'] === null,
                fn ($query) => $query->whereNull('current_branch_id'),
                fn ($query) => $query->where('current_branch_id', $this->piecesGroup['branch_id']),
            )
            ->orderBy('product_size_id')
            ->orderBy('fiscal_year_serial')
            ->get();
    }

    /**
     * The one query both views run — every filter applies to both.
     */
    protected function filteredQuery()
    {
        $query = Garment::query();

        if ($this->search) {
            $query->search($this->search);
        }

        if ($this->branchFilter) {
            $query->forBranch($this->branchFilter);
        }

        if ($this->statusFilter) {
            $query->where('current_status', $this->statusFilter);
        }

        if ($this->productFilter) {
            $query->forProduct($this->productFilter);
        }

        return $query;
    }

    public function render()
    {
        $this->authorize('viewAny', Garment::class);

        $branches = Branch::active()->orderBy('code')->get();
        $products = Product::active()->orderBy('name')->limit(100)->get();
        $statuses = Garment::STATUSES;

        // The modal's data follows from its key (never component state by itself).
        $pieces = $this->modalPieces();
        $piecesTitle = $pieces === null ? '' : $this->titleFor(
            $this->piecesGroup['product_id'], $this->piecesGroup['branch_id'], $this->piecesGroup['status'], $pieces->count(),
        );

        if ($this->viewMode === 'pieces') {
            $garments = $this->filteredQuery()
                ->with(['product', 'productSize', 'currentBranch', 'fiscalYear'])
                ->latest()
                ->paginate($this->perPage);

            return view('livewire.inventory.garments.list', [
                'viewMode' => 'pieces',
                'garments' => $garments,
                'groups' => null,
                'groupSizes' => [],
                'pieces' => $pieces,
                'piecesTitle' => $piecesTitle,
                'branches' => $branches,
                'products' => $products,
                'statuses' => $statuses,
            ])->layout('layouts.app');
        }

        // One row per product × branch × status. paginate() counts the groups
        // (it wraps a grouped select in a subquery), so 25 means 25 rows.
        $groups = $this->filteredQuery()
            ->selectRaw('product_id, current_branch_id, current_status, COUNT(*) as pieces')
            ->groupBy('product_id', 'current_branch_id', 'current_status')
            ->orderBy('product_id')
            ->orderBy('current_branch_id')
            ->orderBy('current_status')
            ->with(['product:id,code,name', 'currentBranch:id,code,name'])
            ->paginate($this->perPage);

        return view('livewire.inventory.garments.list', [
            'viewMode' => 'grouped',
            'garments' => null,
            'groups' => $groups,
            'groupSizes' => $this->sizesFor($groups),
            'pieces' => $pieces,
            'piecesTitle' => $piecesTitle,
            'branches' => $branches,
            'products' => $products,
            'statuses' => $statuses,
        ])->layout('layouts.app');
    }

    /**
     * The distinct sizes (in size order) of every group ON THE PAGE — one
     * query, keyed "product|branch|status". A branchless group keys as
     * "product|null|status".
     *
     * @return array<string, array<int, array{label: ?string, pieces: int}>>
     */
    protected function sizesFor(LengthAwarePaginator $groups): array
    {
        $branchIds = $groups->pluck('current_branch_id')->filter()->unique()->values()->all();
        $hasBranchless = $groups->pluck('current_branch_id')->contains(null);

        $rows = $this->filteredQuery()
            ->selectRaw('product_id, current_branch_id, current_status, product_size_id, COUNT(*) as pieces')
            ->whereIn('product_id', $groups->pluck('product_id')->unique()->all())
            ->whereIn('current_status', $groups->pluck('current_status')->unique()->all())
            ->where(function ($query) use ($branchIds, $hasBranchless): void {
                $query->whereIn('current_branch_id', $branchIds);
                if ($hasBranchless) {
                    $query->orWhereNull('current_branch_id');
                }
            })
            ->groupBy('product_id', 'current_branch_id', 'current_status', 'product_size_id')
            ->orderBy('product_size_id')
            ->get();

        $labels = ProductSize::query()
            ->whereIn('id', $rows->pluck('product_size_id')->filter()->unique()->all())
            ->pluck('size_label', 'id');

        $map = [];
        foreach ($rows as $row) {
            $key = self::groupKey((int) $row->product_id, $row->current_branch_id !== null ? (int) $row->current_branch_id : null, (string) $row->current_status);
            $map[$key][] = ['label' => $labels[$row->product_size_id] ?? null, 'pieces' => (int) $row->pieces];
        }

        return $map;
    }

    /**
     * The group key shared by the component and the view.
     */
    public static function groupKey(int $productId, ?int $branchId, string $status): string
    {
        return $productId.'|'.($branchId ?? 'null').'|'.$status;
    }

    protected function titleFor(int $productId, ?int $branchId, string $status, int $count): string
    {
        $product = Product::query()->find($productId);
        $branch = $branchId !== null ? Branch::query()->find($branchId) : null;
        $label = (new Garment)->forceFill(['current_status' => $status])->status_label;

        return trim(implode(' · ', array_filter([
            $product?->name ?? __('N/A'),
            $branch?->code ?? __('No branch'),
            $label,
            $count.' '.($count === 1 ? __('pc') : __('pcs')),
        ])));
    }
}
