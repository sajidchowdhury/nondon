<?php

namespace App\Modules\Online\Http\Livewire\Orders;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Catalog\Services\PriceService;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\Inventory\Services\StockQueryService;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Organization\Models\Branch;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * OnlineOrderCreate — the WF-8 step 1 creation form (Session 4.4).
 *
 * THREE sections, all thin over existing services:
 *
 *  1. Customer: phone lookup (CustomerService::normalizePhone + the same
 *     merged-duplicate → primary resolution findOrCreateByPhone applies)
 *     with an existing-customer card, or the new-customer form (phone
 *     mandatory; name/address optional). findOrCreateByPhone runs INSIDE
 *     the creation transaction, so nothing is written by this component.
 *
 *  2. Stock-aware item builder: one row per ordered unit (§3.6 decision 8
 *     — one item = one garment). Per row: product/size pickers (Catalog),
 *     final_price pre-filled from PriceService's current price with the
 *     3.3 discount-guard floor enforced at submit (below-minimum is
 *     rejected naming the item — the service's positive-price rule stays
 *     as the backstop), LIVE cross-branch availability via
 *     StockQueryService (read-only; garments are makeHidden('purchase_cost')
 *     so cost data is structurally absent from every response), and a
 *     per-row source-branch dropdown pre-filled with the system
 *     recommendation (first branch with stock, ascending id) that the
 *     staff may override (§3.6 decision 7). The chosen branch is passed
 *     to OnlineOrderService::createOrder, which re-validates it against
 *     live stock in the service layer (the UI can never store a dead
 *     recommendation); when NO branch has stock the branch is omitted and
 * the documented placeholder rule applies (creation does not hard-fail
 *     on zero availability — confirmation enforces reality later).
 *
 *  3. Payment: advance (full amount shown, non-editable — the service
 *     enforces advance_amount == total server-side) or cod.
 *
 * Submit → OnlineOrderService::createOrder() → redirect to the order
 * view. Service per-item ValidationException messages are surfaced
 * verbatim (they name product/size exactly, the 4.2 contract).
 */
class OnlineOrderCreate extends Component
{
    /** Soft structural bound on rows per submission (one row = one unit). */
    protected const MAX_ROWS = 100;

    // -- Customer section --
    public string $phone = '';

    public ?int $resolvedCustomerId = null;

    public string $resolvedCustomerName = '';

    public string $resolvedCustomerAddress = '';

    public bool $customerResolved = false;

    public string $customerName = '';

    public string $customerAddress = '';

    // -- Payment section --
    public string $paymentMethod = OnlineOrder::PAYMENT_METHOD_COD;

    /** @var array<int, array{product_id: string, product_size_id: string, final_price: string, source_branch: string, availability: array<int, int>}> */
    public array $itemDrafts = [];

    public array $submitErrors = [];

    public function mount(): void
    {
        $this->authorize('create', OnlineOrder::class);
        $this->addRow();
    }

    /*
    |--------------------------------------------------------------------------
    | Customer lookup
    |--------------------------------------------------------------------------
    */

    /** Resolve the typed phone to an existing customer (display only). */
    public function lookupCustomer(): void
    {
        $normalized = app(CustomerService::class)->normalizePhone($this->phone);

        $this->customerResolved = false;
        $this->resolvedCustomerId = null;
        $this->resolvedCustomerName = '';
        $this->resolvedCustomerAddress = '';

        if ($normalized === '') {
            $this->addError('phone', __('Enter a customer phone number to look up.'));

            return;
        }

        // Merged duplicates resolve to the primary — the same guarantee
        // findOrCreateByPhone applies at write time (Session 3.10).
        $customer = Customer::where('phone', $normalized)->first();

        if ($customer && $customer->isMerged()) {
            $customer = Customer::find($customer->merged_into_id);
        }

        if ($customer) {
            $this->customerResolved = true;
            $this->resolvedCustomerId = $customer->id;
            $this->resolvedCustomerName = (string) $customer->name;
            $this->resolvedCustomerAddress = (string) $customer->address;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Item builder
    |--------------------------------------------------------------------------
    */

    public function addRow(): void
    {
        if (count($this->itemDrafts) >= self::MAX_ROWS) {
            return;
        }

        $this->itemDrafts[] = [
            'product_id' => '',
            'product_size_id' => '',
            'final_price' => '',
            'source_branch' => '',
            'availability' => [],
        ];
    }

    public function removeRow(int $index): void
    {
        unset($this->itemDrafts[$index]);
        $this->itemDrafts = array_values($this->itemDrafts);

        if ($this->itemDrafts === []) {
            $this->addRow();
        }
    }

    /**
     * A row's product or size changed: refresh its price pre-fill, the
     * live cross-branch availability and the source-branch pre-fill
     * (read-only queries — purchase-cost-safe by construction).
     */
    public function refreshRow(int $index): void
    {
        if (! isset($this->itemDrafts[$index])) {
            return;
        }

        $row = &$this->itemDrafts[$index];

        $productId = (int) $row['product_id'];
        $product = $productId > 0 ? Product::find($productId) : null;

        if (! $product) {
            $row['product_size_id'] = '';
            $row['final_price'] = '';
            $row['source_branch'] = '';
            $row['availability'] = [];

            return;
        }

        $sizeId = (int) $row['product_size_id'];
        $size = $sizeId > 0 ? ProductSize::where('id', $sizeId)->where('product_id', $product->id)->first() : null;

        if ($sizeId > 0 && ! $size) {
            $row['product_size_id'] = '';
            $size = null;
        }

        // Price pre-fill: current standard price for the product/size
        // (falls back to the product-level price when no size price exists).
        $price = app(PriceService::class)->getCurrentPrice($product, $size);
        $row['final_price'] = $price !== null ? (string) number_format((float) $price->standard_price, 2, '.', '') : '';

        // Live availability per branch: branch_id => available count.
        // getStockForProduct already strips purchase_cost (3.12.7).
        $stock = app(StockQueryService::class)->getStockForProduct($product, $size);
        $availability = [];
        foreach ($stock->keys()->sort()->values() as $branchId) {
            $availability[(int) $branchId] = $stock->get($branchId)->count();
        }
        $row['availability'] = $availability;

        // System recommendation pre-fill: first branch (ascending id) with
        // stock — the same deterministic rule the service applies when no
        // override is passed (§3.6 decision 7).
        $recommended = '';
        foreach ($availability as $branchId => $count) {
            if ($count > 0) {
                $recommended = (string) $branchId;

                break;
            }
        }
        $row['source_branch'] = $recommended;
    }

    /*
    |--------------------------------------------------------------------------
    | Computed display values
    |--------------------------------------------------------------------------
    */

    /** Order total across all priced rows (shown live; advance must equal it). */
    public function getItemsTotalProperty(): float
    {
        return collect($this->itemDrafts)
            ->sum(fn (array $row) => is_numeric($row['final_price']) ? (float) $row['final_price'] : 0.0);
    }

    public function render()
    {
        $this->authorize('create', OnlineOrder::class);

        return view('livewire.online.orders.create', [
            'products' => Product::query()->active()->with('sizes')->orderBy('code')->get(['id', 'code', 'name']),
            'branches' => Branch::query()->physical()->active()->orderBy('id')->get(['id', 'code', 'name']),
            'itemsTotal' => $this->itemsTotal,
        ])->layout('layouts.app');
    }

    /*
    |--------------------------------------------------------------------------
    | Submit
    |--------------------------------------------------------------------------
    */

    public function submit(OnlineOrderService $service): mixed
    {
        $this->resetErrorBag();
        $this->submitErrors = [];

        // -- Basic form validation (client-visible, service re-validates) --
        if (trim($this->phone) === '') {
            $this->addError('phone', __('Customer phone is mandatory for an online order.'));

            return null;
        }

        $pricedRows = [];

        foreach ($this->itemDrafts as $index => $row) {
            if (! filled($row['product_id'])) {
                $this->submitErrors[] = __('Item :index: select a product.', ['index' => $index + 1]);

                continue;
            }

            $price = (float) $row['final_price'];

            if (! ($price > 0)) {
                $this->submitErrors[] = __('Item :index needs a final price greater than zero.', ['index' => $index + 1]);

                continue;
            }

            $pricedRows[] = ['row' => $row, 'index' => $index, 'price' => $price];
        }

        if ($this->itemDrafts === []) {
            $this->submitErrors[] = __('An online order needs at least one item.');
        }

        // Discount-guard floor (the 3.3 pattern): a per-item final price
        // below the current minimum_price is rejected HERE with a named
        // item — the service's positive-price rule remains the backstop.
        foreach ($pricedRows as $entry) {
            $row = $entry['row'];
            $product = Product::find((int) $row['product_id']);

            if (! $product) {
                continue;
            }

            $sizeId = filled($row['product_size_id']) ? (int) $row['product_size_id'] : null;
            $size = $sizeId !== null ? ProductSize::where('id', $sizeId)->where('product_id', $product->id)->first() : null;
            $current = app(PriceService::class)->getCurrentPrice($product, $size);

            if ($current !== null && bccomp((string) $entry['price'], (string) $current->minimum_price, 2) < 0) {
                $label = $product->code.($size !== null ? ' / '.$size->size_label : '');
                $this->submitErrors[] = __('Item :index (:product): the final price is below the minimum allowed price :minimum.', [
                    'index' => $entry['index'] + 1,
                    'product' => $label,
                    'minimum' => number_format((float) $current->minimum_price, 2),
                ]);
            }
        }

        if ($this->submitErrors !== [] || $this->getErrorBag()->isNotEmpty()) {
            return null;
        }

        // -- Build the service payload --
        $items = [];

        foreach ($pricedRows as $entry) {
            $row = $entry['row'];
            $item = [
                'product_id' => (int) $row['product_id'],
                'product_size_id' => filled($row['product_size_id']) ? (int) $row['product_size_id'] : null,
                'final_price' => $entry['price'],
            ];

            // Source-branch override: only passed when the chosen branch
            // holds live stock (the service re-validates and would reject a
            // stock-less branch — a zero-stock-everywhere picker state is
            // left to the service's placeholder recommendation instead).
            $branchId = filled($row['source_branch']) ? (int) $row['source_branch'] : 0;

            if ($branchId > 0 && ($row['availability'][$branchId] ?? 0) > 0) {
                $item['source_branch_id'] = $branchId;
            }

            $items[] = $item;
        }

        $total = collect($items)->sum(fn (array $item) => (float) $item['final_price']);

        $payload = [
            'phone' => $this->phone,
            'customer_name' => $this->customerResolved ? null : ($this->customerName ?: null),
            'customer_address' => $this->customerResolved ? null : ($this->customerAddress ?: null),
            'payment_method' => $this->paymentMethod,
            'items' => $items,
        ];

        if ($this->paymentMethod === OnlineOrder::PAYMENT_METHOD_ADVANCE) {
            // Full advance only (docs/01 rule 22): the UI shows the total as
            // the non-editable advance; the service re-verifies the equality.
            $payload['advance_amount'] = $total;
        }

        try {
            $order = $service->createOrder($payload, auth()->user());
        } catch (ValidationException $e) {
            // Service messages name product/size exactly (4.1/4.2 contract) —
            // surface them verbatim, per-item list first.
            $this->submitErrors = collect($e->errors())
                ->flatten()
                ->filter()
                ->values()
                ->all();

            return null;
        }

        return $this->redirect(route('online.orders.show', $order), navigate: true);
    }
}
