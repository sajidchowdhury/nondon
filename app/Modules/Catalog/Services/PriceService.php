<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductPrice;
use App\Modules\Catalog\Models\ProductSize;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PriceService
{
    /**
     * Set a new price for a product or product-size.
     *
     * Creates a new price record with effective_from = now.
     * Sets effective_to of the previous active price record to now
     * (closing the previous price period).
     *
     * Validates: minimum_price <= standard_price.
     *
     * @param  ProductSize|null  $size  Null = product-level price (applies to all sizes)
     *
     * @throws ValidationException if minimum_price > standard_price
     */
    public function setPrice(Product $product, ?ProductSize $size, float $standardPrice, float $minimumPrice): ProductPrice
    {
        // Validate: minimum_price must be <= standard_price
        if ($minimumPrice > $standardPrice) {
            throw ValidationException::withMessages([
                'minimum_price' => __('Minimum price cannot be higher than the standard price.'),
            ]);
        }

        // Validate: prices must be non-negative
        if ($standardPrice < 0 || $minimumPrice < 0) {
            throw ValidationException::withMessages([
                'standard_price' => __('Prices cannot be negative.'),
            ]);
        }

        $sizeId = $size?->id;

        return DB::transaction(function () use ($product, $sizeId, $standardPrice, $minimumPrice) {
            // Close the previous active price for this product/size
            ProductPrice::forProduct($product->id)
                ->forSize($sizeId)
                ->active()
                ->update(['effective_to' => now()]);

            // Create the new price record
            return ProductPrice::create([
                'product_id' => $product->id,
                'product_size_id' => $sizeId,
                'standard_price' => $standardPrice,
                'minimum_price' => $minimumPrice,
                'effective_from' => now(),
                'effective_to' => null,
                'set_by' => Auth::id(),
            ]);
        });
    }

    /**
     * Get the current active price for a product/size.
     *
     * If a size is specified and a size-specific price exists, returns it.
     * Otherwise returns the product-level price (where product_size_id is null).
     */
    public function getCurrentPrice(Product $product, ?ProductSize $size = null): ?ProductPrice
    {
        $sizeId = $size?->id;

        // If size is specified, try size-specific price first
        if ($sizeId) {
            $sizePrice = ProductPrice::forProduct($product->id)
                ->forSize($sizeId)
                ->active()
                ->latest('effective_from')
                ->first();

            if ($sizePrice) {
                return $sizePrice;
            }
        }

        // Fall back to product-level price (applies to all sizes)
        return ProductPrice::forProduct($product->id)
            ->forSize(null)
            ->active()
            ->latest('effective_from')
            ->first();
    }

    /**
     * Batch form of getCurrentPrice(): resolve the current price for many
     * garments in ONE query instead of two per garment.
     *
     * The POS search dropdown used to call getCurrentPrice() per result row
     * (up to 20 rows × 2 queries per keystroke). Same resolution rule as
     * the single-garment version — the size-specific active price wins,
     * otherwise the product-level active price — with "latest effective_from"
     * implemented by walking the rows oldest-first and letting the last
     * row per (product, size) key overwrite the earlier ones.
     *
     * @param  iterable<Garment>|Collection  $garments  garments with product_id / product_size_id loaded
     * @return array<int, ProductPrice|null> keyed by garment id; null = no active price
     */
    public function getCurrentPricesFor(iterable $garments): array
    {
        $garments = $garments instanceof Collection || $garments instanceof SupportCollection
            ? $garments
            : collect($garments);

        if ($garments->isEmpty()) {
            return [];
        }

        $productIds = $garments->pluck('product_id')->filter()->unique()->values()->all();

        $prices = ProductPrice::query()
            ->whereIn('product_id', $productIds)
            ->active()
            ->orderBy('effective_from')
            ->orderBy('id')
            ->get(['id', 'product_id', 'product_size_id', 'standard_price', 'minimum_price', 'effective_from', 'effective_to']);

        $bySize = [];
        $byProduct = [];
        foreach ($prices as $price) {
            if ($price->product_size_id !== null) {
                $bySize[$price->product_id][$price->product_size_id] = $price;
            } else {
                $byProduct[$price->product_id] = $price;
            }
        }

        $resolved = [];
        foreach ($garments as $garment) {
            $sizeId = $garment->product_size_id;
            $resolved[$garment->id] = $bySize[$garment->product_id][$sizeId]
                ?? $byProduct[$garment->product_id]
                ?? null;
        }

        return $resolved;
    }

    /**
     * Get the price that was effective at a specific date.
     *
     * Used for historical invoice integrity — when displaying a historical
     * sale, the price at the time of sale is shown, not the current price.
     */
    public function getPriceAt(Product $product, ?ProductSize $size, Carbon $date): ?ProductPrice
    {
        $sizeId = $size?->id;

        // If size is specified, try size-specific price first
        if ($sizeId) {
            $sizePrice = ProductPrice::forProduct($product->id)
                ->forSize($sizeId)
                ->effectiveAt($date)
                ->latest('effective_from')
                ->first();

            if ($sizePrice) {
                return $sizePrice;
            }
        }

        // Fall back to product-level price
        return ProductPrice::forProduct($product->id)
            ->forSize(null)
            ->effectiveAt($date)
            ->latest('effective_from')
            ->first();
    }

    /**
     * Get the full price history for a product/size.
     *
     * Returns all price records ordered by effective_from descending
     * (most recent first). When multiple prices share the same
     * effective_from timestamp (common when prices are set in rapid
     * succession during tests), the secondary sort on id DESC ensures
     * a deterministic "newest created first" ordering.
     *
     * @param  ProductSize|null  $size  If null, returns all prices for the product (all sizes)
     */
    public function getPriceHistory(Product $product, ?ProductSize $size = null): Collection
    {
        $query = ProductPrice::forProduct($product->id)
            ->with('productSize', 'setByUser')
            ->latest('effective_from')
            ->latest('id');

        if ($size) {
            $query->forSize($size->id);
        }

        return $query->get();
    }

    /**
     * Get all current prices for a product (product-level + size-specific).
     */
    public function getAllCurrentPrices(Product $product): Collection
    {
        return ProductPrice::forProduct($product->id)
            ->active()
            ->with('productSize')
            ->orderBy('product_size_id') // Product-level (null) first
            ->latest('effective_from')
            ->get();
    }
}
