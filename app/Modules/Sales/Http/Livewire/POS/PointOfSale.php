<?php

namespace App\Modules\Sales\Http\Livewire\POS;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Catalog\Services\PriceService;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Services\GarmentIdentityService;
use App\Modules\Inventory\Services\StockQueryService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Sales\Exceptions\BelowMinimumPriceException;
use App\Modules\Sales\Models\SaleInvoice;
use App\Modules\Sales\Models\SaleInvoiceItem;
use App\Modules\Sales\Support\CartItem;
use App\Modules\Sales\Support\CartState;
use Livewire\Component;

/**
 * POS interface — the "build the sale" half of WF-3.
 *
 * Garment lookup by barcode or fiscal-year serial, cart add/remove/replace,
 * and per-line discount with minimum-price enforcement. Cart state lives
 * in-memory on this component (Livewire serializes it across round-trips);
 * no DB draft invoices. Completion is Session 3.4 (this component emits
 * `openCheckout` when the cashier clicks the collect button).
 *
 * TWO MARKUP SETS, ONE COMPONENT (docs/30): config('nondon.pos.layout')
 * picks the view. `classic` is the original two-column screen, byte-for-byte
 * the pre-2026-12-28 markup (the fallback). `boutique` is the dress-wall
 * layout modelled on the owner's mockup: a search row, product tiles with
 * size chips (one tap = one piece of that size), a sticky Sale/Customer
 * panel that also collects the payment. Every action below works for both;
 * the boutique-only additions are: lookupSubmit (exact code, else the first
 * search hit), addByProductAndSize / addAnother (size chips + stepper),
 * applyDiscountToGroup, holdSale/resumeHeld/discardHeld (F4 hold), and the
 * Customer-tab attach (attachCustomer) carried to the checkout payload.
 * Nothing here writes garments, invoices or cash — completion stays in
 * SaleService through the Checkout component.
 *
 * Authorization: pos.sale.create required to view the POS (enforced in
 * render()). Each mutation re-checks authorization so a permission
 * revocation mid-session can't be bypassed.
 */
class PointOfSale extends Component
{
    /** @var array<int, array> Livewire-serializable cart items (CartItem as array). */
    public array $cartItems = [];

    public string $scanInput = '';

    public string $searchTerm = '';

    public string $scanError = '';

    public string $scanSuccess = '';

    /** @var array<int, array> Product/size search results dropdown. */
    public array $searchResults = [];

    /**
     * Discount being applied per-line (keyed by garment_id; ephemeral input
     * wired to the discount field).
     */
    public array $discountInputs = [];

    public string $saleType = 'retail';

    /** @var array<int, array{at: string, saleType: string, items: array<int, array>}> Parked carts (boutique "Hold"). */
    public array $heldSales = [];

    /** Customer attached from the Customer tab (boutique); carried into the checkout payload. */
    public ?int $attachedCustomerId = null;

    public ?string $attachedCustomerName = null;

    public ?string $attachedCustomerPhone = null;

    /** The phone typed in the Customer tab lookup box (boutique). */
    public string $customerPhone = '';

    /** @var array<string, mixed> The looked-up customer card (boutique Customer tab). */
    public array $customerCard = [];

    protected $listeners = ['checkoutClosed' => 'refreshCart'];

    /*
    |--------------------------------------------------------------------------
    | Scan / lookup
    |--------------------------------------------------------------------------
    */

    /**
     * Scan a barcode or fiscal-year serial and add the garment to the cart.
     *
     * Detects serial format (YY-NNNNN) and uses lookupBySerial; otherwise
     * treats the input as a barcode.
     */
    public function scanBarcode(GarmentIdentityService $identityService, PriceService $priceService)
    {
        $this->authorize('create', SaleInvoice::class);

        $code = trim($this->scanInput);
        $this->scanError = '';
        $this->scanSuccess = '';

        if ($code === '') {
            $this->scanError = __('Scan or type a barcode / serial.');

            return;
        }

        $branch = $this->activeBranch();
        if (! $branch) {
            $this->scanError = __('No active branch assigned to your account.');

            return;
        }

        // Serial format: YY-NNNNN (two digits, dash, five digits).
        $isSerial = (bool) preg_match('/^\d{2}-\d{5}$/', $code);
        $garment = $isSerial
            ? $identityService->lookupBySerial($code)
            : $identityService->lookupByBarcode($code);

        if (! $garment) {
            $this->scanError = $isSerial
                ? __('No garment found with serial :code.', ['code' => $code])
                : __('No garment found with barcode :code.', ['code' => $code]);
            $this->scanInput = '';

            return;
        }

        $this->addGarmentToCart($garment, $priceService);
        $this->scanInput = '';
    }

    /**
     * Boutique search row (one box): Enter with a barcode/serial adds that
     * piece ("tag code in, dress out"); anything else searches and adds the
     * FIRST hit at this branch; nothing found says so and keeps the text.
     */
    public function lookupSubmit(?string $code, GarmentIdentityService $identityService, PriceService $priceService, StockQueryService $stockQuery)
    {
        $this->authorize('create', SaleInvoice::class);

        // The typed text arrives from the DOM (Alpine) so it is never behind
        // the search debounce; a hardware scanner's Enter carries it too.
        $code = trim((string) ($code ?? $this->scanInput));
        $this->scanInput = $code;
        if ($code === '') {
            return;
        }

        $isSerial = (bool) preg_match('/^\d{2}-\d{5}$/', $code);
        $garment = $isSerial
            ? $identityService->lookupBySerial($code)
            : $identityService->lookupByBarcode($code);

        if ($garment) {
            $this->addGarmentToCart($garment, $priceService);
            $this->scanInput = '';
            $this->searchResults = [];
            $this->searchTerm = '';

            return;
        }

        $this->searchTerm = $code;
        $this->searchProducts($stockQuery, $priceService);

        // The first hit the cashier does NOT already hold — "Rose" pressed
        // twice brings the second Rose, not an "already in the cart" refusal.
        $inCart = array_map('intval', array_column($this->cartItems, 'garment_id'));
        $pick = collect($this->searchResults)->first(fn ($row) => ! in_array((int) $row['garment_id'], $inCart, true));
        if ($pick !== null) {
            $this->addByGarmentId((int) $pick['garment_id'], $priceService);
            $this->scanInput = '';
            $this->searchResults = [];
            $this->searchTerm = '';

            return;
        }

        $this->scanError = __('No dress matches ":code" at this branch. Try the name or the tag code.', ['code' => $code]);
    }

    /**
     * Search products/garments by name or code; populates the dropdown.
     * Scoped to the cashier's branch in SQL (StockQueryService::searchSellableAtBranch)
     * with prices resolved in ONE batch.
     */
    public function searchProducts(StockQueryService $stockQuery, PriceService $priceService)
    {
        $this->authorize('create', SaleInvoice::class);

        $term = trim($this->searchTerm);
        if ($term === '') {
            $this->searchResults = [];

            return;
        }

        $branch = $this->activeBranch();
        if (! $branch) {
            $this->searchResults = [];

            return;
        }

        $garments = $stockQuery->searchSellableAtBranch($term, $branch, 20);
        $prices = $priceService->currentPriceMap(
            $garments->map(fn (Garment $g) => [$g->product_id, $g->product_size_id])->all()
        );

        $this->searchResults = $garments->map(function (Garment $g) use ($prices) {
            $price = $prices[$g->product_id.'|'.($g->product_size_id ?? 0)]
                ?? $prices[$g->product_id.'|0']
                ?? null;

            return [
                'garment_id' => $g->id,
                'barcode' => $g->barcode,
                'serial' => $g->fiscal_year_serial,
                'product_name' => $g->product?->name ?? '(unknown)',
                'size_label' => $g->productSize?->size_label,
                'price' => $price ? (string) $price->standard_price : '0.00',
            ];
        })->values()->toArray();
    }

    /**
     * Add a garment (from the search dropdown) to the cart by id.
     */
    public function addByGarmentId(int $garmentId, PriceService $priceService)
    {
        $this->authorize('create', SaleInvoice::class);

        $garment = Garment::find($garmentId);
        if (! $garment) {
            $this->scanError = __('Garment not found.');

            return;
        }

        $this->addGarmentToCart($garment, $priceService);
    }

    /**
     * Boutique size chip: add ONE sellable piece of a product/size at this
     * branch (the lowest barcode not already in the cart). One indexed query
     * per tap — the wall itself only carries aggregated counts.
     */
    public function addByProductAndSize(int $productId, ?int $sizeId, PriceService $priceService)
    {
        $this->authorize('create', SaleInvoice::class);

        $branch = $this->activeBranch();
        if (! $branch) {
            $this->scanError = __('No active branch assigned to your account.');

            return;
        }

        $inCart = array_map('intval', array_column($this->cartItems, 'garment_id'));

        $query = Garment::query()
            ->forBranch($branch->id)
            ->whereIn('current_status', [Garment::STATUS_AVAILABLE, Garment::STATUS_CLEARANCE])
            ->where('product_id', $productId)
            ->whereNotIn('id', $inCart ?: [0])
            ->orderBy('barcode');

        if ($sizeId === null || $sizeId === 0) {
            $query->whereNull('product_size_id');
        } else {
            $query->where('product_size_id', $sizeId);
        }

        $garment = $query->first();
        if (! $garment) {
            $this->scanError = __('No more pieces of this size at your branch.');

            return;
        }

        $this->addGarmentToCart($garment, $priceService);
    }

    /**
     * Cart stepper "+": one more piece of the SAME product and size as the
     * given cart line (refused with a toast when none is left).
     */
    public function addAnother(int $garmentId, PriceService $priceService)
    {
        $this->authorize('create', SaleInvoice::class);

        $garment = Garment::find($garmentId);
        if (! $garment) {
            return;
        }

        $this->addByProductAndSize((int) $garment->product_id, $garment->product_size_id ? (int) $garment->product_size_id : null, $priceService);
    }

    /**
     * Core add-to-cart: eligibility checks, then add to CartState.
     */
    protected function addGarmentToCart(Garment $garment, PriceService $priceService): void
    {
        $branch = $this->activeBranch();
        if (! $branch) {
            $this->scanError = __('No active branch assigned to your account.');

            return;
        }

        if (! $garment->canBeSold()) {
            $this->scanError = $this->rejectionReason($garment);

            return;
        }

        if ((int) $garment->current_branch_id !== $branch->id) {
            $this->scanError = __('Garment :barcode is at another branch.', ['barcode' => $garment->barcode]);

            return;
        }

        $cart = $this->cartState();
        if ($cart->has($garment->id)) {
            $this->scanError = __('Garment :barcode is already in the cart.', ['barcode' => $garment->barcode]);

            return;
        }

        $price = $priceService->getCurrentPrice($garment->product, $garment->productSize);
        if (! $price) {
            $this->scanError = __('No active price found for product :product.', ['product' => $garment->product?->name ?? '(unknown)']);

            return;
        }

        $cart->add($garment, $price);
        $this->syncCartState($cart);
        $this->scanSuccess = __('Added :name (:barcode).', [
            'name' => $garment->product?->name ?? 'garment',
            'barcode' => $garment->barcode,
        ]);
        $this->dispatch('toast', type: 'success', message: $this->scanSuccess);
    }

    /*
    |--------------------------------------------------------------------------
    | Cart mutations
    |--------------------------------------------------------------------------
    */

    public function removeFromCart(int $garmentId): void
    {
        $this->authorize('create', SaleInvoice::class);

        $cart = $this->cartState();
        $cart->remove($garmentId);
        $this->syncCartState($cart);
        unset($this->discountInputs[$garmentId]);
    }

    /**
     * Replace a cart line with a different garment (scanned by barcode).
     */
    public function replaceItem(int $oldGarmentId, string $newBarcode, GarmentIdentityService $identityService, PriceService $priceService): void
    {
        $this->authorize('create', SaleInvoice::class);

        $code = trim($newBarcode);
        if ($code === '') {
            $this->scanError = __('Scan the replacement garment barcode.');

            return;
        }

        $isSerial = (bool) preg_match('/^\d{2}-\d{5}$/', $code);
        $newGarment = $isSerial
            ? $identityService->lookupBySerial($code)
            : $identityService->lookupByBarcode($code);

        if (! $newGarment) {
            $this->scanError = __('Replacement garment not found.');

            return;
        }

        $branch = $this->activeBranch();
        if (! $newGarment->canBeSold()) {
            $this->scanError = $this->rejectionReason($newGarment);

            return;
        }
        if ((int) $newGarment->current_branch_id !== $branch?->id) {
            $this->scanError = __('Replacement garment is at another branch.');

            return;
        }

        $newPrice = $priceService->getCurrentPrice($newGarment->product, $newGarment->productSize);
        if (! $newPrice) {
            $this->scanError = __('No active price for the replacement product.');

            return;
        }

        $cart = $this->cartState();
        try {
            $cart->replace($oldGarmentId, $newGarment, $newPrice);
        } catch (\RuntimeException $e) {
            $this->scanError = $e->getMessage();

            return;
        }
        $this->syncCartState($cart);
        $this->scanSuccess = __('Replaced with :barcode.', ['barcode' => $newGarment->barcode]);
    }

    /**
     * Apply a discount to a cart line (enforces minimum price).
     */
    public function applyDiscount(int $garmentId): void
    {
        $this->authorize('create', SaleInvoice::class);

        $rawDiscount = (string) ($this->discountInputs[$garmentId] ?? '0');
        $discount = $this->normalizeDiscount($rawDiscount);

        $cart = $this->cartState();
        try {
            $cart->applyDiscount($garmentId, $discount);
        } catch (BelowMinimumPriceException $e) {
            $this->addError("discount.{$garmentId}", $e->getMessage());

            return;
        } catch (\RuntimeException $e) {
            $this->addError("discount.{$garmentId}", $e->getMessage());

            return;
        }
        $this->syncCartState($cart);
    }

    /**
     * Boutique grouped cart row: the discount typed on the row applies to
     * EVERY piece of the same product + size + standard price in the cart.
     * The minimum-price rule runs per piece; the first refusal names the row.
     */
    public function applyDiscountToGroup(int $garmentId): void
    {
        $this->authorize('create', SaleInvoice::class);

        $anchor = $this->cartState()->get($garmentId);
        if (! $anchor) {
            return;
        }

        $rawDiscount = (string) ($this->discountInputs[$garmentId] ?? '0');
        $discount = $this->normalizeDiscount($rawDiscount);

        foreach ($this->cartItems as $row) {
            $same = $row['product_name'] === $anchor->productName
                && $row['size_label'] === $anchor->sizeLabel
                && (string) $row['standard_price'] === (string) $anchor->standardPrice;
            if (! $same) {
                continue;
            }
            $this->discountInputs[$row['garment_id']] = $rawDiscount;
            $this->applyDiscount((int) $row['garment_id']);
        }
    }

    public function clearCart(): void
    {
        $this->authorize('create', SaleInvoice::class);

        $cart = $this->cartState();
        $cart->clear();
        $this->syncCartState($cart);
        $this->discountInputs = [];
        $this->scanSuccess = __('Cart cleared.');
    }

    /*
    |--------------------------------------------------------------------------
    | Held sales (boutique "Hold ⏸", F4) — in-memory only, no DB drafts
    |--------------------------------------------------------------------------
    */

    public function holdSale(): void
    {
        $this->authorize('create', SaleInvoice::class);

        if (empty($this->cartItems)) {
            $this->scanError = __('Nothing to hold — the cart is empty.');

            return;
        }
        if (count($this->heldSales) >= 3) {
            $this->scanError = __('Three sales are already on hold. Resume or discard one first.');

            return;
        }

        $this->heldSales[] = [
            'at' => now()->format('H:i'),
            'saleType' => $this->saleType,
            'items' => $this->cartItems,
        ];

        $cart = $this->cartState();
        $cart->clear();
        $this->syncCartState($cart);
        $this->discountInputs = [];
        $this->scanSuccess = __('Sale on hold — resume it from the panel.');
        $this->dispatch('toast', type: 'success', message: $this->scanSuccess);
    }

    public function resumeHeld(int $index): void
    {
        $this->authorize('create', SaleInvoice::class);

        if (! isset($this->heldSales[$index])) {
            return;
        }

        // Park whatever is on the counter first so nothing is lost.
        if (! empty($this->cartItems) && count($this->heldSales) < 3) {
            $this->heldSales[] = [
                'at' => now()->format('H:i'),
                'saleType' => $this->saleType,
                'items' => $this->cartItems,
            ];
        }

        $held = $this->heldSales[$index];
        unset($this->heldSales[$index]);
        $this->heldSales = array_values($this->heldSales);

        $cart = new CartState;
        foreach ($held['items'] as $row) {
            $cart->items[$row['garment_id']] = new CartItem(
                garmentId: $row['garment_id'],
                barcode: $row['barcode'],
                serial: $row['serial'],
                productName: $row['product_name'],
                sizeLabel: $row['size_label'],
                standardPrice: $row['standard_price'],
                appliedDiscount: $row['applied_discount'],
                minimumPrice: $row['minimum_price'],
                isClearance: $row['is_clearance'],
            );
        }
        $this->syncCartState($cart);
        $this->saleType = $held['saleType'] ?? 'retail';
        $this->discountInputs = [];
        $this->scanSuccess = __('Resumed the held sale.');
        $this->dispatch('toast', type: 'success', message: $this->scanSuccess);
    }

    public function discardHeld(int $index): void
    {
        $this->authorize('create', SaleInvoice::class);

        unset($this->heldSales[$index]);
        $this->heldSales = array_values($this->heldSales);
    }

    /*
    |--------------------------------------------------------------------------
    | Customer tab (boutique)
    |--------------------------------------------------------------------------
    */

    /**
     * Look up a customer by phone for the Customer tab. The card shows the
     * purchase stats only when the viewer may view the customer (policy);
     * otherwise name + phone only.
     */
    public function lookupPosCustomer(CustomerService $customerService): void
    {
        $this->authorize('create', SaleInvoice::class);

        $phone = trim($this->customerPhone);
        $this->customerCard = [];

        if ($phone === '') {
            $this->addError('customerPhone', __('Enter a phone number to look up a customer.'));

            return;
        }

        /** @var User $viewer */
        $viewer = auth()->user();
        $matches = $customerService->search($phone, $viewer);
        $customer = $matches->first();

        if (! $customer) {
            $this->customerCard = ['found' => false, 'phone' => $phone];

            return;
        }

        $card = [
            'found' => true,
            'id' => $customer->id,
            'name' => $customer->name ?? $customer->phone,
            'phone' => $customer->phone,
            'can_view' => $viewer->can('view', $customer),
            'visits' => null,
            'lifetime' => null,
            'favourite_size' => null,
            'last_visit' => null,
        ];

        if ($card['can_view']) {
            $invoices = SaleInvoice::query()->completed()->forCustomer($customer->id);
            $card['visits'] = (int) (clone $invoices)->count();
            $card['lifetime'] = number_format((float) (clone $invoices)->sum('total_amount'), 2, '.', '');
            $last = (clone $invoices)->max('completed_at');
            $card['last_visit'] = $last ? \Carbon\Carbon::parse($last)->diffForHumans() : null;

            $topSize = SaleInvoiceItem::query()
                ->selectRaw('product_size_id, COUNT(*) as sold')
                ->whereHas('invoice', fn ($q) => $q->completed()->forCustomer($customer->id))
                ->whereNotNull('product_size_id')
                ->groupBy('product_size_id')
                ->orderByDesc('sold')
                ->first();
            $card['favourite_size'] = $topSize ? ProductSize::whereKey($topSize->product_size_id)->value('size_label') : null;
        }

        $this->customerCard = $card;
    }

    /**
     * Attach the looked-up customer to the sale (carried into the checkout
     * payload; the checkout still verifies and uses findOrCreateByPhone).
     */
    public function attachCustomer(): void
    {
        $this->authorize('create', SaleInvoice::class);

        if (empty($this->customerCard['found']) || empty($this->customerCard['id'])) {
            return;
        }

        $this->attachedCustomerId = (int) $this->customerCard['id'];
        $this->attachedCustomerName = (string) $this->customerCard['name'];
        $this->attachedCustomerPhone = (string) $this->customerCard['phone'];
        $this->scanSuccess = __(':name attached to this sale.', ['name' => $this->attachedCustomerName]);
        $this->dispatch('toast', type: 'success', message: $this->scanSuccess);
    }

    public function detachCustomer(): void
    {
        $this->authorize('create', SaleInvoice::class);

        $this->attachedCustomerId = null;
        $this->attachedCustomerName = null;
        $this->customerCard = [];
    }

    /*
    |--------------------------------------------------------------------------
    | Checkout hand-off
    |--------------------------------------------------------------------------
    */

    /**
     * Emit to the checkout component (Session 3.4). The Checkout component
     * is mounted inline on the POS page and listens for `openCheckout`.
     */
    public function proceedToCheckout(): void
    {
        $this->authorize('create', SaleInvoice::class);

        $cart = $this->cartState();
        if ($cart->isEmpty()) {
            $this->scanError = __('Cart is empty.');

            return;
        }

        $this->dispatch('openCheckout', [
            'items' => $cart->toArray(),
            'saleType' => $this->saleType,
            'customerId' => $this->attachedCustomerId,
            'customerName' => $this->attachedCustomerName,
            'customerPhone' => $this->attachedCustomerPhone,
        ]);
    }

    /**
     * Re-sync the cart from the checkout component after it closes
     * (e.g., after a completed sale the checkout clears the cart).
     */
    public function refreshCart(array $payload = []): void
    {
        // The Checkout dispatches a payload shaped ['items' => [...cartRows]].
        // Accept that shape, or a flat array of cart rows for direct testing.
        $items = $payload['items'] ?? $payload;

        // Rebuild CartState from the items array.
        $rebuilt = [];
        foreach ($items as $row) {
            if (! is_array($row) || ! isset($row['garment_id'])) {
                continue;
            }
            $rebuilt[$row['garment_id']] = new CartItem(
                garmentId: $row['garment_id'],
                barcode: $row['barcode'],
                serial: $row['serial'],
                productName: $row['product_name'],
                sizeLabel: $row['size_label'],
                standardPrice: $row['standard_price'],
                appliedDiscount: $row['applied_discount'],
                minimumPrice: $row['minimum_price'],
                isClearance: $row['is_clearance'],
            );
        }
        $cart = new CartState;
        $cart->items = $rebuilt;
        $this->syncCartState($cart);
    }

    /*
    |--------------------------------------------------------------------------
    | Render
    |--------------------------------------------------------------------------
    */

    public function render()
    {
        $this->authorize('create', SaleInvoice::class);

        $cart = $this->cartState();

        $data = [
            'cartItems' => $cart->toArray(),
            'subtotal' => $cart->subtotal(),
            'totalDiscount' => $cart->totalDiscount(),
            'totalAmount' => $cart->total(),
            'itemCount' => $cart->count(),
            'searchResults' => $this->searchResults,
            'branchName' => $this->activeBranch()?->name,
        ];

        if (config('nondon.pos.layout') !== 'boutique') {
            return view('livewire.sales.pos.point-of-sale', $data)->layout('layouts.app');
        }

        return view('livewire.sales.pos.point-of-sale-boutique', array_merge($data, $this->boutiqueData($cart)))
            ->layout('layouts.app');
    }

    /*
    |--------------------------------------------------------------------------
    | Boutique wall data
    |--------------------------------------------------------------------------
    */

    /**
     * Everything the dress wall + the panel header need: one aggregate for
     * the counts, the product/size rows, ONE batched price query, the fast
     * movers of the day, the cashier's own numbers of the day, and the cart
     * grouped by product + size for the stepper rows.
     *
     * @return array<string, mixed>
     */
    protected function boutiqueData(CartState $cart): array
    {
        $branch = $this->activeBranch();
        if (! $branch) {
            return ['tiles' => [], 'categories' => [], 'fastMovers' => [], 'todaySales' => 0, 'todayCollected' => '0.00', 'cartGroups' => [], 'inCartIds' => []];
        }

        /** @var StockQueryService $stock */
        $stock = app(StockQueryService::class);
        /** @var PriceService $priceService */
        $priceService = app(PriceService::class);

        $counts = $stock->sellableCountsByProductAndSize($branch);
        $countByPair = [];
        foreach ($counts as $row) {
            $countByPair[$row->product_id.'|'.($row->product_size_id ?? 0)] = (int) $row->cnt;
        }

        $productIds = array_values(array_unique($counts->pluck('product_id')->all()));
        $products = $productIds === []
            ? collect()
            : Product::query()->whereIn('id', $productIds)->orderBy('name')->get(['id', 'code', 'name', 'category'])->keyBy('id');
        $sizes = $productIds === []
            ? collect()
            : ProductSize::query()->whereIn('product_id', $productIds)->where('is_active', true)->orderBy('size_label')->get(['id', 'product_id', 'size_label']);

        $pairs = [];
        foreach ($sizes as $size) {
            $pairs[] = [(int) $size->product_id, (int) $size->id];
        }
        foreach ($products as $product) {
            $pairs[] = [(int) $product->id, null];
        }
        $prices = $priceService->currentPriceMap($pairs);

        $sizesByProduct = [];
        foreach ($sizes as $size) {
            $sizesByProduct[$size->product_id][] = $size;
        }

        $tiles = [];
        // docs/30 §7: pastel identity gradients come from the scoped POS skin
        // (resources/css/pos.css, .npos-grad-*), NOT from Tailwind utilities —
        // the skin is namespaced under .npos and loads on this page only.
        $palettes = ['npos-grad-0', 'npos-grad-1', 'npos-grad-2', 'npos-grad-3', 'npos-grad-4', 'npos-grad-5'];
        foreach ($products as $i => $product) {
            $productId = (int) $product->id;
            $productPrice = $prices[$productId.'|0'] ?? null;
            $sizeRows = [];
            $priceValues = [];
            foreach ($sizesByProduct[$productId] ?? [] as $size) {
                $sizeId = (int) $size->id;
                $price = $prices[$productId.'|'.$sizeId] ?? $productPrice;
                $std = $price ? (string) $price->standard_price : null;
                $priceValues[] = $std;
                $sizeRows[] = [
                    'id' => $sizeId,
                    'label' => $size->size_label,
                    'count' => $countByPair[$productId.'|'.$sizeId] ?? 0,
                    'price' => $std,
                ];
            }
            if ($productPrice) {
                $priceValues[] = (string) $productPrice->standard_price;
            }
            $numeric = array_map('floatval', array_filter($priceValues, fn ($v) => $v !== null));
            $minPrice = $numeric === [] ? null : min($numeric);
            $maxPrice = $numeric === [] ? null : max($numeric);

            $tiles[] = [
                'id' => $productId,
                'code' => $product->code,
                'name' => $product->name,
                'category' => (string) ($product->category ?? ''),
                'gradient' => $palettes[$i % count($palettes)],
                'sizes' => $sizeRows,
                'count' => array_sum(array_column($sizeRows, 'count')) + ($sizeRows === [] ? ($countByPair[$productId.'|0'] ?? 0) : 0),
                'price' => $minPrice === null ? null : number_format($minPrice, 2, '.', ''),
                'price_from' => $maxPrice !== null && $minPrice !== null && $maxPrice != $minPrice,
            ];
        }

        // Fast movers today at this branch (completed invoices only).
        $fastMovers = SaleInvoiceItem::query()
            ->selectRaw('product_id, COUNT(*) as sold')
            ->whereHas('invoice', fn ($q) => $q->where('branch_id', $branch->id)->where('status', SaleInvoice::STATUS_COMPLETED)->whereDate('completed_at', today()))
            ->groupBy('product_id')
            ->orderByDesc('sold')
            ->limit(4)
            ->pluck('sold', 'product_id');

        $fastTiles = [];
        foreach ($fastMovers as $productId => $sold) {
            $tile = collect($tiles)->firstWhere('id', (int) $productId);
            $fastTiles[] = [
                'id' => (int) $productId,
                'name' => $tile['name'] ?? Product::whereKey($productId)->value('name'),
                'price' => $tile['price'] ?? null,
                'sold' => (int) $sold,
                'in_wall' => $tile !== null,
            ];
        }

        // The cashier's numbers of the day (own sales; supervisors/admin see the branch).
        $today = SaleInvoice::query()
            ->where('branch_id', $branch->id)
            ->where('status', SaleInvoice::STATUS_COMPLETED)
            ->whereDate('completed_at', today());
        if (! auth()->user()->hasRole(['main_branch_admin', 'branch_supervisor'])) {
            $today->where('salesperson_id', auth()->id());
        }
        $todaySales = (int) (clone $today)->count();
        $todayCollected = number_format((float) (clone $today)->sum('total_paid'), 2, '.', '');

        // Cart grouped by product + size + standard price for the stepper rows.
        $groups = [];
        foreach ($this->cartItems as $row) {
            $key = $row['product_name'].'|'.($row['size_label'] ?? '').'|'.$row['standard_price'];
            $groups[$key]['key'] = $key;
            $groups[$key]['name'] = $row['product_name'];
            $groups[$key]['size'] = $row['size_label'];
            $groups[$key]['standard_price'] = $row['standard_price'];
            $groups[$key]['is_clearance'] = $row['is_clearance'];
            $groups[$key]['pieces'][] = $row;
        }

        return [
            'tiles' => $tiles,
            'categories' => array_values(array_unique(array_filter(array_column($tiles, 'category')))),
            'fastMovers' => $fastTiles,
            'todaySales' => $todaySales,
            'todayCollected' => $todayCollected,
            'cartGroups' => array_values($groups),
            'inCartIds' => array_map('intval', array_column($this->cartItems, 'garment_id')),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * Reconstruct the CartState from the serialized $cartItems property.
     */
    protected function cartState(): CartState
    {
        $state = new CartState;
        foreach ($this->cartItems as $row) {
            $state->items[$row['garment_id']] = new CartItem(
                garmentId: $row['garment_id'],
                barcode: $row['barcode'],
                serial: $row['serial'],
                productName: $row['product_name'],
                sizeLabel: $row['size_label'],
                standardPrice: $row['standard_price'],
                appliedDiscount: $row['applied_discount'],
                minimumPrice: $row['minimum_price'],
                isClearance: $row['is_clearance'],
            );
        }

        return $state;
    }

    /**
     * Serialize the CartState back into the $cartItems public property.
     */
    protected function syncCartState(CartState $cart): void
    {
        $this->cartItems = $cart->toArray();
    }

    /**
     * Normalize a raw discount input to a decimal:2 string.
     */
    protected function normalizeDiscount(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '0.00';
        }
        // Strip anything that's not a digit or dot.
        $clean = preg_replace('/[^0-9.]/', '', $raw);
        if ($clean === '' || $clean === '.') {
            return '0.00';
        }

        return bcadd($clean, '0', 2);
    }

    /**
     * Human-readable rejection reason for a non-saleable garment.
     */
    protected function rejectionReason(Garment $garment): string
    {
        return match ($garment->current_status) {
            Garment::STATUS_SOLD => __('Garment :barcode has already been sold.', ['barcode' => $garment->barcode]),
            Garment::STATUS_RESERVED => __('Garment :barcode is reserved for a transfer.', ['barcode' => $garment->barcode]),
            Garment::STATUS_IN_TRANSIT => __('Garment :barcode is in transit.', ['barcode' => $garment->barcode]),
            Garment::STATUS_DAMAGED => __('Garment :barcode is damaged.', ['barcode' => $garment->barcode]),
            Garment::STATUS_MISSING => __('Garment :barcode is missing.', ['barcode' => $garment->barcode]),
            Garment::STATUS_FROZEN => __('Garment :barcode is frozen for stock count.', ['barcode' => $garment->barcode]),
            Garment::STATUS_UNDER_INSPECTION => __('Garment :barcode is under inspection.', ['barcode' => $garment->barcode]),
            default => __('Garment :barcode is not available for sale.', ['barcode' => $garment->barcode]),
        };
    }

    /**
     * The active branch (the salesperson's assigned branch), set by the
     * SetActiveBranchScope middleware as app('active.branch').
     */
    protected function activeBranch(): ?Branch
    {
        $branch = app()->bound('active.branch') ? app('active.branch') : null;
        if ($branch) {
            return $branch;
        }

        return auth()->user()?->assignedBranch;
    }
}
