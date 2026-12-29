<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ProductSearchController — the fast JSON product search behind the
 * searchable product pickers (owner request, 2026-12-28: "think of 1000
 * products in the list").
 *
 * GET /products/search?q=...
 *
 * A plain JSON endpoint rather than a Livewire round-trip: the picker fires
 * it directly from Alpine with a short debounce, so typing never blocks on
 * a component render and a thousand-product catalog stays instant. The
 * query is a single indexed ILIKE over name and code with a hard LIMIT —
 * the browser only ever renders a dozen rows, never the whole catalog.
 *
 * The payload carries NO purchase_cost and NO supplier data — this endpoint
 * serves any authenticated user who can reach the pickers (purchase entry,
 * transfer entry), so it exposes only catalog identity, exactly like the
 * StockQueryService read-side contract.
 */
class ProductSearchController
{
    /** Hard result cap — a picker is a chooser, not a report. */
    public const LIMIT = 15;

    public function __invoke(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));

        if ($term === '') {
            return response()->json(['results' => []]);
        }

        // Escape LIKE wildcards so a user typing "%" or "_" gets a literal
        // match (the same contract as StockQueryService::searchSellableAtBranch).
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

        // The OR is nested on purpose: `active() AND name LIKE … OR code LIKE …`
        // would read as `(active AND name) OR code` and let a retired product
        // back in whenever its CODE matched (pinned by ProductSearchEndpointTest).
        $results = Product::query()
            ->active()
            ->where(function ($query) use ($like) {
                $query->where('name', 'ILIKE', $like)
                    ->orWhere('code', 'ILIKE', $like);
            })
            ->orderBy('code')
            ->limit(self::LIMIT)
            ->get(['id', 'code', 'name']);

        return response()->json([
            'results' => $results->map(fn (Product $product) => [
                'id' => $product->id,
                'code' => $product->code,
                'name' => $product->name,
            ])->values(),
        ]);
    }
}
