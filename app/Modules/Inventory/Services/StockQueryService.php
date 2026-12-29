<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Organization\Models\Branch;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection as SupportCollection;

/**
 * StockQueryService — unified read-side query interface for stock visibility.
 *
 * This service provides the queries that POS, transfers, online orders,
 * and reporting will use. It delegates to StockProjectionService for
 * projection-based queries and adds search and filtering capabilities.
 *
 * Key principle: purchase_cost and supplier info are NEVER included
 * in query results — these are restricted to Main Branch Admin.
 */
class StockQueryService
{
    public function __construct(
        protected StockProjectionService $projectionService,
    ) {}

    /**
     * Get available stock for a specific branch.
     *
     * Uses garment scopes (not ledger scan) for fast reads.
     * Excludes purchase_cost.
     */
    public function getAvailableStockForBranch(Branch $branch): Collection
    {
        return Garment::with(['product:id,code,name', 'productSize:id,size_label', 'fiscalYear:id,name,serial_prefix'])
            ->available()
            ->forBranch($branch->id)
            ->orderBy('fiscal_year_serial')
            ->get()
            ->makeHidden('purchase_cost');
    }

    /**
     * Get available stock across all branches.
     *
     * For cross-branch visibility (all roles can view, no supplier/cost info).
     */
    public function getAvailableStockForAllBranches(): Collection
    {
        return Garment::with(['product:id,code,name', 'productSize:id,size_label', 'currentBranch:id,code,name', 'fiscalYear:id,name,serial_prefix'])
            ->available()
            ->orderBy('current_branch_id')
            ->orderBy('fiscal_year_serial')
            ->get()
            ->makeHidden('purchase_cost');
    }

    /**
     * Get available stock for a specific product, optionally filtered by size.
     *
     * Returns garments grouped by branch.
     *
     * @return SupportCollection<int, Collection<int, Garment>> Grouped by branch_id
     */
    public function getStockForProduct(Product $product, ?ProductSize $size = null): SupportCollection
    {
        // NOTE: makeHidden() is a Model/Collection method, NOT a Builder method.
        // Calling it on the Builder (as the previous code did) throws
        // "Call to undefined method Builder::makeHidden()". It must be called
        // AFTER ->get() resolves the Builder into a Collection.
        $query = Garment::with(['currentBranch:id,code,name', 'productSize:id,size_label'])
            ->available()
            ->forProduct($product->id);

        if ($size) {
            $query->forSize($size->id);
        }

        return $query->get()
            ->makeHidden('purchase_cost')
            ->groupBy('current_branch_id');
    }

    /**
     * Get a stock summary: per product, per size, per branch, available count.
     */
    public function getStockSummary(): array
    {
        return $this->projectionService->getStockSummary();
    }

    /**
     * Get current reservation counts per branch.
     */
    public function getReservationCounts(): Collection
    {
        return $this->projectionService->getReservationCounts();
    }

    /**
     * Search garments by barcode, serial, or product name.
     *
     * Returns matching garments with current status and branch.
     * Excludes purchase_cost.
     */
    public function searchGarments(string $term, int $limit = 50): Collection
    {
        // Search by barcode or serial first
        $garments = Garment::with(['product:id,code,name', 'productSize:id,size_label', 'currentBranch:id,code,name'])
            ->search($term)
            ->limit($limit)
            ->get();

        // If not enough results, also search by product name
        if ($garments->count() < $limit) {
            $productIds = Product::where('name', 'ILIKE', "%{$term}%")
                ->orWhere('code', 'ILIKE', "%{$term}%")
                ->pluck('id');

            if ($productIds->isNotEmpty()) {
                $additionalGarments = Garment::with(['product:id,code,name', 'productSize:id,size_label', 'currentBranch:id,code,name'])
                    ->whereIn('product_id', $productIds)
                    ->whereNotIn('id', $garments->pluck('id'))
                    ->limit($limit - $garments->count())
                    ->get();

                $garments = $garments->merge($additionalGarments);
            }
        }

        return $garments->makeHidden('purchase_cost');
    }

    /**
     * POS lookup — garments a cashier can actually put in the cart at THEIR
     * branch, matching a free-text term (barcode, fiscal-year serial, product
     * name or product code).
     *
     * Why not searchGarments(): that one is the all-branch admin search; the
     * POS used to call it and then discard rows in PHP — so a branch whose
     * matching pieces sat behind 20 matches at other branches returned
     * NOTHING. This query scopes status + branch in SQL, eager-loads the
     * display relations and orders by product name so sizes sit together;
     * prices are resolved in one batch by PriceService::currentPriceMap().
     *
     * Excludes purchase_cost.
     */
    public function searchSellableAtBranch(string $term, Branch $branch, int $limit = 20): Collection
    {
        $term = trim($term);
        if ($term === '') {
            return new Collection;
        }

        // Escape LIKE wildcards so a cashier typing "%" or "_" gets a literal match.
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

        $matchingProductIds = Product::query()
            ->where('name', 'ILIKE', $like)
            ->orWhere('code', 'ILIKE', $like)
            ->select('id');

        return Garment::query()
            ->select('garments.*')
            ->join('products', 'products.id', '=', 'garments.product_id')
            ->forBranch($branch->id)
            ->whereIn('current_status', [Garment::STATUS_AVAILABLE, Garment::STATUS_CLEARANCE])
            ->where(function ($query) use ($like, $matchingProductIds) {
                $query->where('garments.barcode', 'ILIKE', $like)
                    ->orWhere('garments.fiscal_year_serial', 'ILIKE', $like)
                    ->orWhereIn('garments.product_id', $matchingProductIds);
            })
            ->with(['product:id,code,name', 'productSize:id,size_label'])
            ->orderBy('products.name')
            ->orderBy('garments.barcode')
            ->limit($limit)
            ->get()
            ->makeHidden('purchase_cost');
    }

    /**
     * The POS typeahead: sellable stock at a branch GROUPED by product × size —
     * ONE row per dress and size with the piece count ("Rose Bloom · 34 · 10 pcs"),
     * never one row per piece (the owner's complaint: a size with 10 pieces showed
     * 10 identical lines). Same branch/status scoping and LIKE escaping as
     * searchSellableAtBranch(); prices are resolved in one batch by the caller.
     *
     * @return SupportCollection<int, object{product_id:int, product_size_id:int|null, product_name:string, product_code:string, size_label:?string, available:int, garment_id:int}>
     */
    public function searchSellableGroupsAtBranch(string $term, Branch $branch, int $limit = 12): SupportCollection
    {
        $term = trim($term);
        if ($term === '') {
            return new SupportCollection;
        }

        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

        $matchingProductIds = Product::query()
            ->where('name', 'ILIKE', $like)
            ->orWhere('code', 'ILIKE', $like)
            ->select('id');

        return Garment::query()
            ->selectRaw('garments.product_id, garments.product_size_id, COUNT(*) as available, MIN(garments.id) as garment_id')
            ->selectRaw('MIN(products.name) as product_name, MIN(products.code) as product_code, MIN(product_sizes.size_label) as size_label')
            ->join('products', 'products.id', '=', 'garments.product_id')
            ->leftJoin('product_sizes', 'product_sizes.id', '=', 'garments.product_size_id')
            ->forBranch($branch->id)
            ->whereIn('garments.current_status', [Garment::STATUS_AVAILABLE, Garment::STATUS_CLEARANCE])
            ->where(function ($query) use ($like, $matchingProductIds) {
                $query->where('garments.barcode', 'ILIKE', $like)
                    ->orWhere('garments.fiscal_year_serial', 'ILIKE', $like)
                    ->orWhereIn('garments.product_id', $matchingProductIds);
            })
            ->groupBy('garments.product_id', 'garments.product_size_id')
            ->orderByRaw('MIN(products.name), MIN(product_sizes.size_label)')
            ->limit($limit)
            ->get();
    }

    /**
     * The POS "dress wall": how many sellable pieces of each product/size sit
     * at a branch. ONE aggregate query (no garment rows cross the wire).
     *
     * @return SupportCollection<int, object{product_id:int, product_size_id:int|null, cnt:int}>
     */
    public function sellableCountsByProductAndSize(Branch $branch): SupportCollection
    {
        return Garment::query()
            ->selectRaw('product_id, product_size_id, COUNT(*) as cnt')
            ->forBranch($branch->id)
            ->whereIn('current_status', [Garment::STATUS_AVAILABLE, Garment::STATUS_CLEARANCE])
            ->groupBy('product_id', 'product_size_id')
            ->orderBy('product_id')
            ->get();
    }

    /**
     * Get a paginated, filterable list of available garments across branches.
     *
     * @param  array  $filters  {
     *                          - branch_id: int|null
     *                          - product_id: int|null
     *                          - size_id: int|null
     *                          - per_page: int (default 50)
     *                          }
     */
    public function getPaginatedAvailableStock(array $filters = []): LengthAwarePaginator
    {
        $query = Garment::with(['product:id,code,name', 'productSize:id,size_label', 'currentBranch:id,code,name'])
            ->available();

        if (! empty($filters['branch_id'])) {
            $query->forBranch((int) $filters['branch_id']);
        }

        if (! empty($filters['product_id'])) {
            $query->forProduct((int) $filters['product_id']);
        }

        if (! empty($filters['size_id'])) {
            $query->forSize((int) $filters['size_id']);
        }

        return $query->orderBy('fiscal_year_serial')
            ->paginate($filters['per_page'] ?? 50);
    }
}
