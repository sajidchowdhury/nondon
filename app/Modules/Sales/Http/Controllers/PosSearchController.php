<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Modules\Catalog\Services\PriceService;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Services\GarmentIdentityService;
use App\Modules\Inventory\Services\StockQueryService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Sales\Models\SaleInvoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The POS typeahead feed — a fast JSON read for the boutique lookup bar.
 *
 * Why an endpoint and not a Livewire round-trip: every keystroke through
 * `wire:model.live` re-rendered the WHOLE PointOfSale component — the dress
 * wall's aggregates, the batched prices, the fast movers — which is what made
 * the search feel slow (owner report, 2026-12-29). This feed answers from
 * Alpine with a 200 ms debounce and an AbortController, so the wall never
 * re-renders for a search (the same pattern as the purchase product picker).
 *
 * What it returns: sellable stock at the cashier's branch GROUPED by product ×
 * size — one row per dress and size with the piece count, never one row per
 * piece — plus the exact piece when the typed text is a full tag code or
 * serial (the scan path: Enter adds THAT tag). Identity + price only; never
 * purchase_cost. The same `create SaleInvoice` gate as the POS itself.
 */
class PosSearchController
{
    public const LIMIT = 12;

    public function __construct(
        private readonly StockQueryService $stock,
        private readonly PriceService $priceService,
        private readonly GarmentIdentityService $identity,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $this->guard($request);

        $term = trim((string) $request->query('q', ''));
        if ($term === '') {
            return response()->json(['results' => [], 'exact' => null]);
        }

        $branch = $this->branch($request);
        if (! $branch) {
            return response()->json(['results' => [], 'exact' => null]);
        }

        // The scan path first: a full tag code or serial answers with THAT piece
        // alone — no group query, and the dropdown shows one line, not the same
        // dress twice (an exact hit and a "1 pc" row of the very same piece).
        $exact = $this->exactPiece($term, $branch);
        if ($exact !== null) {
            return response()->json(['results' => [], 'exact' => $exact]);
        }

        $groups = $this->stock->searchSellableGroupsAtBranch($term, $branch, self::LIMIT);

        $prices = $this->priceService->currentPriceMap(
            $groups->map(fn ($row) => [(int) $row->product_id, $row->product_size_id !== null ? (int) $row->product_size_id : null])->all()
        );

        $results = $groups->map(function ($row) use ($prices) {
            $price = $prices[$row->product_id.'|'.($row->product_size_id ?? 0)]
                ?? $prices[$row->product_id.'|0']
                ?? null;

            return [
                'key' => $row->product_id.'-'.($row->product_size_id ?? 0),
                'product_id' => (int) $row->product_id,
                'size_id' => $row->product_size_id !== null ? (int) $row->product_size_id : null,
                'product_name' => $row->product_name,
                'product_code' => $row->product_code,
                'size_label' => $row->size_label,
                'available' => (int) $row->available,
                'price' => $price ? (string) $price->standard_price : '0.00',
            ];
        })->values();

        return response()->json([
            'results' => $results,
            'exact' => null,
        ]);
    }

    /**
     * The typed text is a full tag code or serial → that exact piece, when it
     * is sellable HERE (the scan path; Enter adds this tag, not "the first hit").
     */
    private function exactPiece(string $term, Branch $branch): ?array
    {
        $isSerial = (bool) preg_match('/^\d{2}-\d{5}$/', $term);
        $garment = $isSerial
            ? $this->identity->lookupBySerial($term)
            : $this->identity->lookupByBarcode($term);

        if (! $garment
            || (int) $garment->current_branch_id !== (int) $branch->id
            || ! in_array($garment->current_status, [Garment::STATUS_AVAILABLE, Garment::STATUS_CLEARANCE], true)) {
            return null;
        }

        return [
            'garment_id' => (int) $garment->id,
            'barcode' => $garment->barcode,
            'serial' => $garment->fiscal_year_serial,
            'product_name' => $garment->product?->name ?? '(unknown)',
            'size_label' => $garment->productSize?->size_label,
        ];
    }

    private function guard(Request $request): void
    {
        abort_unless($request->user() && $request->user()->can('create', SaleInvoice::class), 403);
    }

    /**
     * The cashier's branch — the same resolution as PointOfSale::activeBranch().
     */
    private function branch(Request $request): ?Branch
    {
        if (app()->bound('active.branch')) {
            return app('active.branch');
        }

        return $request->user()?->assignedBranch;
    }
}
