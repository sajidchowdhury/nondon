<?php

namespace App\Modules\Online\Services;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Services\StockQueryService;
use App\Modules\Online\Events\OnlineOrderCreated;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * OnlineOrderService — the WF-8 order lifecycle (Session 4.1: creation).
 *
 * createOrder() is a PURE DOCUMENT WRITE (docs/17 §4.1): it creates the
 * online_orders row (status pending_confirmation) and its pending items in
 * ONE transaction, and nothing else — no reservation, no inventory movement,
 * no transfer request, no projection change. Availability is re-checked at
 * CONFIRMATION (Session 4.2) against live stock, which is what makes the
 * between-create-and-confirm race safe: an order placed against stock that
 * a POS sale consumes a minute later is still a valid document; only its
 * confirmation will fail, with a business error naming the item.
 *
 * The system-recommended source branch per item (docs/17 §3.6 decision 7)
 * is stored at creation as a UI aid — first branch with available stock in
 * deterministic ascending branch-id order. It is NEVER trusted at write
 * time: confirmation re-validates availability regardless of the stored
 * recommendation. An item available nowhere is still recorded (lowest
 * branch id as the deterministic placeholder) — orders may be created
 * before stock arrives; confirmation enforces reality.
 *
 * Customer resolution (WF-8 1d): the phone is mandatory and resolves via
 * CustomerService::findOrCreateByPhone (merged duplicates resolve to the
 * primary — the Session 3.10 guarantee). Name is recorded on the customer
 * when provided; address is filled when the customer has none. Resolution
 * runs INSIDE the order transaction, so a rolled-back creation cannot
 * orphan a new customer row.
 *
 * Full advance only (docs/01 rule 22): payment_method 'advance' requires
 * advance_amount == total_amount (no partial advances); 'cod' records zero
 * advance. The payment itself is RECORDED in Session 4.7 — creation only
 * stores the order-level fields (payment_status stays 'unpaid').
 *
 * Audit + event discipline (Phase 3 convention): the AuditableEvent
 * (online_order.create, category 'online') is written inside the
 * transaction by the model's Auditable trait — atomic with the business
 * write; the OnlineOrderCreated domain event fires ONLY after commit.
 */
class OnlineOrderService
{
    public function __construct(
        protected CustomerService $customerService,
        protected StockQueryService $stockQueryService,
        protected OnlineOrderNumberService $orderNumberService,
    ) {}

    /**
     * Create an online order (WF-8 step 1) — a pure document write.
     *
     * @param  array  $data  {
     *                       - phone: string (required — customer resolution)
     *                       - customer_name: string|null (recorded on the customer)
     *                       - customer_address: string|null (fills an empty address)
     *                       - payment_method: 'advance'|'cod' (required)
     *                       - advance_amount: float|null (advance: must equal the total)
     *                       - items: array<int, array{product_id: int, product_size_id?: int|null, final_price: float}> (min 1)
     *                       }
     *
     * @throws ValidationException on any business validation failure
     */
    public function createOrder(array $data, User $staff): OnlineOrder
    {
        $phone = trim((string) ($data['phone'] ?? ''));
        if ($phone === '') {
            throw ValidationException::withMessages([
                'phone' => __('Customer phone is mandatory for an online order (WF-8 1d).'),
            ]);
        }

        $paymentMethod = $data['payment_method'] ?? null;
        if (! in_array($paymentMethod, OnlineOrder::PAYMENT_METHODS, true)) {
            throw ValidationException::withMessages([
                'payment_method' => __('Payment method must be advance or cod.'),
            ]);
        }

        $items = $this->validateItems($data['items'] ?? []);
        $totalAmount = array_sum(array_map(fn (array $item) => (float) $item['final_price'], $items));

        $advanceAmount = 0.0;
        if ($paymentMethod === OnlineOrder::PAYMENT_METHOD_ADVANCE) {
            $requestedAdvance = (float) ($data['advance_amount'] ?? $totalAmount);

            if (bccomp((string) $requestedAdvance, (string) $totalAmount, 2) !== 0) {
                throw ValidationException::withMessages([
                    'advance_amount' => __('Online orders accept full advance only: advance_amount must equal the order total (no partial advances).'),
                ]);
            }

            $advanceAmount = $totalAmount;
        }

        $customerName = isset($data['customer_name']) ? trim((string) $data['customer_name']) : null;
        $customerAddress = isset($data['customer_address']) ? trim((string) $data['customer_address']) : null;

        $fiscalYear = FiscalYear::active()->first();
        if (! $fiscalYear) {
            throw ValidationException::withMessages([
                'fiscal_year' => __('No active fiscal year. Cannot create an online order.'),
            ]);
        }

        // System recommendations are computed BEFORE the transaction (pure
        // reads) and stored as a UI aid — never trusted at write time.
        $recommendations = [];
        foreach ($items as $index => $item) {
            $recommendations[$index] = $this->recommendSourceBranch(
                (int) $item['product_id'],
                isset($item['product_size_id']) ? (int) $item['product_size_id'] : null,
            );
        }

        $order = DB::transaction(function () use ($phone, $customerName, $customerAddress, $staff, $fiscalYear, $items, $recommendations, $paymentMethod, $advanceAmount, $totalAmount) {
            // Customer resolution inside the transaction: a rolled-back
            // creation cannot orphan a new customer row.
            $customer = $this->customerService->findOrCreateByPhone($phone, $staff, $customerName);

            if ($customerAddress !== null && $customerAddress !== '' && blank($customer->address)) {
                $customer->update(['address' => $customerAddress]);
            }

            $orderNumber = $this->orderNumberService->generateNextOrderNumber($fiscalYear);

            $order = OnlineOrder::create([
                'order_number' => $orderNumber,
                'customer_id' => $customer->id,
                'online_staff_id' => $staff->id,
                'status' => OnlineOrder::STATUS_PENDING_CONFIRMATION,
                'payment_status' => OnlineOrder::PAYMENT_STATUS_UNPAID,
                'payment_method' => $paymentMethod,
                'advance_amount' => $advanceAmount,
                'total_amount' => $totalAmount,
            ]);

            foreach ($items as $index => $item) {
                $order->items()->create([
                    'product_id' => (int) $item['product_id'],
                    'product_size_id' => isset($item['product_size_id']) ? (int) $item['product_size_id'] : null,
                    'source_branch_id' => $recommendations[$index],
                    'final_price' => (float) $item['final_price'],
                    'status' => OnlineOrderItem::STATUS_PENDING,
                ]);
            }

            // The online_order.create audit is fired by the model's Auditable
            // trait inside this transaction (atomic with the business write).

            return $order;
        });

        // Domain event fires only after a successful commit (Phase 3
        // discipline): listeners must never observe uncommitted state.
        event(new OnlineOrderCreated($order->id, $order->items()->count()));

        return $order;
    }

    /**
     * Validate the item payload: at least one item, each with a known
     * product, an optional known size, and a final_price > 0.
     *
     * Two units of the same product/size are intentionally TWO item rows
     * (one item = one garment unit — docs/17 §3.6 decision 8).
     *
     * @return array<int, array{product_id: int, product_size_id?: int|null, final_price: float}>
     */
    protected function validateItems(mixed $items): array
    {
        if (! is_array($items) || count($items) === 0) {
            throw ValidationException::withMessages([
                'items' => __('An online order needs at least one item.'),
            ]);
        }

        $validated = [];

        foreach (array_values($items) as $index => $item) {
            $item = is_array($item) ? $item : [];

            $productId = isset($item['product_id']) ? (int) $item['product_id'] : 0;
            $product = $productId > 0 ? Product::find($productId) : null;
            if (! $product) {
                throw ValidationException::withMessages([
                    'items' => __('Item :index references an unknown product.', ['index' => $index + 1]),
                ]);
            }

            $sizeId = isset($item['product_size_id']) && filled($item['product_size_id'])
                ? (int) $item['product_size_id']
                : null;
            if ($sizeId !== null && ! ProductSize::where('id', $sizeId)->where('product_id', $productId)->exists()) {
                throw ValidationException::withMessages([
                    'items' => __('Item :index references a size that does not belong to the product.', ['index' => $index + 1]),
                ]);
            }

            $finalPrice = isset($item['final_price']) ? (float) $item['final_price'] : 0.0;
            if (! ($finalPrice > 0)) {
                throw ValidationException::withMessages([
                    'items' => __('Item :index needs a final_price greater than zero.', ['index' => $index + 1]),
                ]);
            }

            $validated[] = [
                'product_id' => $productId,
                'product_size_id' => $sizeId,
                'final_price' => $finalPrice,
            ];
        }

        return $validated;
    }

    /**
     * The system-recommended source branch for one item: the first branch
     * (ascending branch id — deterministic) with an available garment of
     * the product/size. When the item is available NOWHERE, the lowest
     * branch id is recorded as the placeholder — creation does not
     * hard-fail on zero availability; confirmation enforces reality
     * (docs/17 §4.1).
     */
    protected function recommendSourceBranch(int $productId, ?int $productSizeId): int
    {
        $product = Product::find($productId);
        $size = $productSizeId !== null ? ProductSize::find($productSizeId) : null;

        if ($product) {
            $byBranch = $this->stockQueryService->getStockForProduct($product, $size);

            foreach ($byBranch->keys()->sort()->values() as $branchId) {
                if ($byBranch->get($branchId)->count() > 0) {
                    return (int) $branchId;
                }
            }
        }

        return (int) Branch::orderBy('id')->value('id');
    }
}
