<?php

namespace App\Modules\Catalog\Http\Livewire\Products;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Services\PriceService;
use Livewire\Component;

class ProductView extends Component
{
    public Product $product;

    public function mount(Product $product): void
    {
        $this->authorize('view', $product);
        $this->product = $product->load('sizes', 'createdByUser', 'deactivatedByUser');
    }

    public function render()
    {
        // The product-level price (every size sells at it) — shown on the
        // details card since the setup flow now prices at creation.
        $currentPrice = app(PriceService::class)->getCurrentPrice($this->product);

        return view('livewire.catalog.products.view', [
            'currentPrice' => $currentPrice,
        ])->layout('layouts.app');
    }
}
