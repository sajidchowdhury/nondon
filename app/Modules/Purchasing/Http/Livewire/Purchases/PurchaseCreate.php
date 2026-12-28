<?php

namespace App\Modules\Purchasing\Http\Livewire\Purchases;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductPrice;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Catalog\Services\PriceService;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Purchasing\Models\Purchase;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Services\PurchasingService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class PurchaseCreate extends Component
{
    public ?int $supplier_id = null;

    public ?int $fiscal_year_id = null;

    public string $purchase_date = '';

    public string $expected_delivery_date = '';

    public string $notes = '';

    /**
     * The buyer's cart. Starts EMPTY: lines exist only once added through
     * the quick-add bar, so a finished entry never leaves a ghost row to
     * delete before saving. Every line carries its size, purchase price
     * and sales price — the whole purchase is decided at entry.
     *
     * @var array<int, array{product_id: string, product_size_id: string, ordered_quantity: string, unit_cost: string, sales_price: string}>
     */
    public array $items = [];

    /**
     * The quick-add bar: product → size → qty → purchase price → sales
     * price. Enter or "Add line" appends the line; the product and both
     * prices stay so the same product can be added size by size.
     */
    public string $newProduct = '';

    public string $newSize = '';

    public string $newQty = '';

    public string $newCost = '';

    public string $newSalesPrice = '';

    public function mount(): void
    {
        $this->authorize('create', Purchase::class);

        // Default to the active fiscal year
        $this->fiscal_year_id = FiscalYear::active()->first()?->id;
        $this->purchase_date = now()->format('Y-m-d');
    }

    /**
     * A different product resets the row: its sizes and its prices differ.
     * The sales price is prefilled from the product's current selling price
     * so re-ordering stock is Enter-only; the buyer can always overwrite it.
     */
    public function updatedNewProduct(string $value): void
    {
        $this->resetErrorBag(['newSize', 'newQty', 'newCost', 'newSalesPrice']);

        $this->newSize = '';
        $this->newQty = '';
        $this->newCost = '';

        $product = trim($value) === '' ? null : Product::find((int) $value);
        $current = $product ? app(PriceService::class)->getCurrentPrice($product) : null;

        $this->newSalesPrice = $current ? number_format((float) $current->standard_price, 2, '.', '') : '';
    }

    /**
     * Computed: the selected product's active sizes, for the size picker.
     *
     * @return Collection<int, ProductSize>
     */
    public function getNewSizeOptionsProperty(): Collection
    {
        if (trim($this->newProduct) === '') {
            return Collection::make();
        }

        $product = Product::with('sizes')->find((int) $this->newProduct);

        return $product
            ? $product->sizes->filter(fn (ProductSize $size) => $size->is_active)->values()
            : Collection::make();
    }

    /**
     * Append the quick-add bar as a purchase line. Enter in any bar field
     * calls this too — keyboard-first entry. The product and both prices
     * stay (the common case is one product bought in several sizes at the
     * same prices); size and quantity reset for the next line.
     */
    public function addLine(): void
    {
        $this->resetErrorBag(['newProduct', 'newSize', 'newQty', 'newCost', 'newSalesPrice']);

        $product = trim($this->newProduct) === ''
            ? null
            : Product::with('sizes')->active()->find((int) $this->newProduct);

        if (! $product) {
            $this->addError('newProduct', __('Pick a product first.'));

            return;
        }

        // Size at entry (client flow, 2026-12-28): a product WITH sizes must
        // be added with one of ITS active sizes; a product without sizes
        // skips the size field entirely — its lines stay sizeless.
        $sizeId = null;
        $activeSizes = $product->sizes->filter(fn (ProductSize $size) => $size->is_active);

        if ($activeSizes->isNotEmpty()) {
            $sizeId = trim($this->newSize) === '' ? null : (int) $this->newSize;

            if ($sizeId === null || ! $activeSizes->contains('id', $sizeId)) {
                $this->addError('newSize', __('Pick a size for this product.'));

                return;
            }
        }

        $qty = (int) $this->newQty;

        if ($this->newQty === '' || $qty < 1) {
            $this->addError('newQty', __('Quantity must be at least 1.'));

            return;
        }

        if ($this->newCost === '' || ! is_numeric($this->newCost) || (float) $this->newCost < 0) {
            $this->addError('newCost', __('Enter the purchase price per piece.'));

            return;
        }

        if ($this->newSalesPrice === '' || ! is_numeric($this->newSalesPrice) || (float) $this->newSalesPrice <= 0) {
            $this->addError('newSalesPrice', __('Enter the sales price per piece.'));

            return;
        }

        // The line carries its own display labels: the cart table renders
        // from the line itself, so the page never needs the whole product
        // catalog in memory (owner request, 2026-12-28 — searchable picker).
        $this->items[] = [
            'product_id' => (string) $product->id,
            'product_size_id' => $sizeId !== null ? (string) $sizeId : '',
            'ordered_quantity' => (string) $qty,
            'unit_cost' => (string) (float) $this->newCost,
            'sales_price' => (string) (float) $this->newSalesPrice,
            'product_label' => trim($product->code.' — '.$product->name),
            'size_label' => $sizeId !== null
                ? (string) ($product->sizes->firstWhere('id', $sizeId)?->size_label ?? '')
                : '',
        ];

        $this->newSize = '';
        $this->newQty = '';

        // Bounce focus to the size picker (or quantity when the product has
        // no sizes) so the next line of the same product is two numbers
        // away (Alpine listener in the view).
        $this->dispatch('line-added');
    }

    /**
     * Remove a purchase line by index.
     */
    public function removeLine(int $index): void
    {
        unset($this->items[$index]);
        $this->items = array_values($this->items);
        $this->resetErrorBag('items');
    }

    /**
     * Computed: grand total of all purchase lines (purchase cost — the
     * sales price is catalog data, never part of the purchase total).
     */
    public function getGrandTotalProperty(): string
    {
        $total = 0;

        foreach ($this->items as $item) {
            $total += (float) ($item['ordered_quantity'] ?? 0) * (float) ($item['unit_cost'] ?? 0);
        }

        return number_format($total, 2, '.', '');
    }

    /**
     * Computed: total pieces across all lines.
     */
    public function getTotalPiecesProperty(): int
    {
        return (int) collect($this->items)->sum(fn ($item) => (int) ($item['ordered_quantity'] ?? 0));
    }

    protected function rules(): array
    {
        return [
            'supplier_id' => ['required', 'exists:suppliers,id'],
            'fiscal_year_id' => ['required', 'exists:fiscal_years,id'],
            'purchase_date' => ['required', 'date'],
            'expected_delivery_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.product_size_id' => ['nullable', 'exists:product_sizes,id'],
            'items.*.ordered_quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
            'items.*.sales_price' => ['required', 'numeric', 'min:0.01'],
        ];
    }

    protected function messages(): array
    {
        return [
            'supplier_id.required' => __('Please select a supplier.'),
            'fiscal_year_id.required' => __('Please select a fiscal year.'),
            'purchase_date.required' => __('Purchase date is required.'),
            'items.required' => __('Add at least one product line first.'),
            'items.min' => __('Add at least one product line first.'),
            'items.*.product_id.required' => __('Product is required.'),
            'items.*.ordered_quantity.required' => __('Quantity is required.'),
            'items.*.ordered_quantity.min' => __('Quantity must be at least 1.'),
            'items.*.unit_cost.required' => __('Unit cost is required.'),
            'items.*.sales_price.required' => __('Sales price is required.'),
        ];
    }

    /**
     * Create the purchase as a draft and land on its invoice.
     */
    public function save(PurchasingService $purchasingService)
    {
        $purchase = $this->persist($purchasingService);

        if ($purchase === null) {
            return;
        }

        session()->flash('success', __('Purchase :number saved as draft — sizes and prices are already on the lines.', [
            'number' => $purchase->purchase_number,
        ]));

        return $this->redirect(route('purchases.show', $purchase), navigate: true);
    }

    /**
     * Create, confirm AND receive in one action — the whole purchase
     * (products, sizes, purchase prices, sales prices) is decided on this
     * screen and the goods are in stock the moment it is final: garment
     * records, barcodes and the goods receipt happen automatically, with no
     * receiving visit (owner request, 2026-12-28).
     */
    public function saveAndConfirm(PurchasingService $purchasingService)
    {
        $purchase = $this->persist($purchasingService);

        if ($purchase === null) {
            return;
        }

        try {
            $purchasingService->confirmAndReceive($purchase);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->addError($field, $message);
                }
            }

            return;
        }

        session()->flash('success', __('Purchase :number created and received — the goods are in stock.', [
            'number' => $purchase->purchase_number,
        ]));

        return $this->redirect(route('purchases.show', $purchase), navigate: true);
    }

    /**
     * Validate the form, create the purchase with its sizes, and apply the
     * sales prices decided on the cart. Shared by both save buttons.
     * Returns null when validation fails.
     */
    private function persist(PurchasingService $purchasingService): ?Purchase
    {
        $this->authorize('create', Purchase::class);

        // This screen also writes catalog prices (the sales price on every
        // cart line) — gate it through the price policy as well.
        $this->authorize('create', ProductPrice::class);

        $validated = $this->validate();

        // One price decision per product/size: the same product in the same
        // size cannot carry two different sales prices on two lines.
        $seen = [];

        foreach ($validated['items'] as $index => $item) {
            $key = $item['product_id'].'|'.($item['product_size_id'] ?? '');

            if (isset($seen[$key]) && bccomp((string) $seen[$key], (string) $item['sales_price'], 2) !== 0) {
                $this->addError("items.{$index}.sales_price", __(
                    'This product and size already have a different sales price on an earlier line — make the prices match.'
                ));

                return null;
            }

            $seen[$key] = $item['sales_price'];
        }

        try {
            $purchase = $purchasingService->createPurchase([
                'supplier_id' => $validated['supplier_id'],
                'fiscal_year_id' => $validated['fiscal_year_id'],
                'purchase_date' => $validated['purchase_date'],
                'expected_delivery_date' => $validated['expected_delivery_date'] ?: null,
                'notes' => $validated['notes'] ?: null,
                'items' => collect($validated['items'])->map(function ($item) {
                    return [
                        'product_id' => (int) $item['product_id'],
                        'product_size_id' => isset($item['product_size_id']) && $item['product_size_id'] !== ''
                            ? (int) $item['product_size_id']
                            : null,
                        'ordered_quantity' => (int) $item['ordered_quantity'],
                        'unit_cost' => (float) $item['unit_cost'],
                    ];
                })->toArray(),
            ]);

            $this->applySalesPrices($validated['items']);

            return $purchase;
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->addError($field, $message);
                }
            }

            return null;
        }
    }

    /**
     * Apply the sales price decided on each cart line to the catalog.
     *
     * The buying moment decides the selling price (client flow): every
     * unique product/size pair gets a new effective-dated product_prices
     * row — full history preserved by PriceService. standard_price AND
     * minimum_price are set to the same value: nothing sells below the
     * price the owner just set; lowering the negotiation floor afterwards
     * is an explicit Price Manager action.
     *
     * A pair whose active price is already exactly the entered value is
     * skipped — re-ordering stock does not spam the price history.
     *
     * @param  array<int, array{product_id: string, product_size_id: string, sales_price: string, ...}>  $lines
     */
    private function applySalesPrices(array $lines): void
    {
        $pairs = [];

        foreach ($lines as $line) {
            $sizeId = isset($line['product_size_id']) && $line['product_size_id'] !== ''
                ? (int) $line['product_size_id']
                : null;
            $pairs[$line['product_id'].'|'.($sizeId ?? 0)] = [(int) $line['product_id'], $sizeId, (float) $line['sales_price']];
        }

        $priceService = app(PriceService::class);

        foreach ($pairs as [$productId, $sizeId, $salesPrice]) {
            $product = Product::find($productId);

            if (! $product) {
                continue;
            }

            $size = $sizeId !== null ? ProductSize::find($sizeId) : null;
            $current = $priceService->getCurrentPrice($product, $size);

            if ($current
                && bccomp((string) $current->standard_price, (string) $salesPrice, 2) === 0
                && bccomp((string) $current->minimum_price, (string) $salesPrice, 2) === 0) {
                continue;
            }

            $priceService->setPrice($product, $size, $salesPrice, $salesPrice);
        }
    }

    public function render()
    {
        $this->authorize('create', Purchase::class);

        // No catalog load here: the product picker searches /products/search
        // on demand (owner request, 2026-12-28) — a 1000-product catalog must
        // not ride on every page render, and cart lines carry their own
        // display labels (set in addLine).
        $suppliers = Supplier::active()->orderBy('name')->get();
        $fiscalYears = FiscalYear::orderBy('start_date', 'desc')->get();

        return view('livewire.purchasing.purchases.create', [
            'suppliers' => $suppliers,
            'fiscalYears' => $fiscalYears,
        ])->layout('layouts.app');
    }
}
