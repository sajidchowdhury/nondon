<?php

namespace App\Modules\Purchasing\Services;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Purchasing\Models\Purchase;
use App\Modules\Purchasing\Models\PurchaseItem;
use App\Modules\Purchasing\Models\Supplier;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchasingService
{
    /**
     * Create a new draft purchase with line items.
     *
     * @param  array  $data  {
     *                       - supplier_id: int (required, must be active)
     *                       - fiscal_year_id: int (required, must not be closed)
     *                       - purchase_date: string (required, date)
     *                       - expected_delivery_date: string|null
     *                       - notes: string|null
     *                       - items: array (required, at least 1) {
     *                       - product_id: int
     *                       - product_size_id: int|null (when set: an ACTIVE
     *                       size of this product — sizes are chosen at entry)
     *                       - ordered_quantity: int (> 0)
     *                       - unit_cost: float (>= 0)
     *                       }
     *                       }
     *
     * @throws ValidationException
     */
    public function createPurchase(array $data): Purchase
    {
        $supplier = Supplier::find($data['supplier_id']);
        if (! $supplier) {
            throw ValidationException::withMessages([
                'supplier_id' => __('Selected supplier does not exist.'),
            ]);
        }

        if (! $supplier->is_active) {
            throw ValidationException::withMessages([
                'supplier_id' => __('Cannot create purchase for an inactive supplier.'),
            ]);
        }

        $fiscalYear = FiscalYear::find($data['fiscal_year_id']);
        if (! $fiscalYear) {
            throw ValidationException::withMessages([
                'fiscal_year_id' => __('Selected fiscal year does not exist.'),
            ]);
        }

        if ($fiscalYear->is_closed) {
            throw ValidationException::withMessages([
                'fiscal_year_id' => __('Cannot create purchase in a closed fiscal year.'),
            ]);
        }

        if (empty($data['items'])) {
            throw ValidationException::withMessages([
                'items' => __('At least one line item is required.'),
            ]);
        }

        // Validate each line item
        foreach ($data['items'] as $index => $item) {
            if (empty($item['product_id']) || ! Product::where('id', $item['product_id'])->where('is_active', true)->exists()) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_id" => __('Product is invalid or inactive.'),
                ]);
            }

            if (! isset($item['ordered_quantity']) || $item['ordered_quantity'] <= 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.ordered_quantity" => __('Ordered quantity must be greater than zero.'),
                ]);
            }

            if (! isset($item['unit_cost']) || $item['unit_cost'] < 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.unit_cost" => __('Unit cost cannot be negative.'),
                ]);
            }

            // A size chosen at entry must be an active size of the line's own
            // product — foreign or inactive sizes are refused, never guessed.
            if (! empty($item['product_size_id'])) {
                $size = ProductSize::find($item['product_size_id']);

                if (! $size || ! $size->is_active || (int) $size->product_id !== (int) $item['product_id']) {
                    throw ValidationException::withMessages([
                        "items.{$index}.product_size_id" => __('The selected size does not belong to this product or is inactive.'),
                    ]);
                }
            }
        }

        return DB::transaction(function () use ($data, $supplier, $fiscalYear) {
            $purchaseNumber = $this->generatePurchaseNumber($fiscalYear);

            $totalCost = collect($data['items'])->sum(function ($item) {
                return $item['ordered_quantity'] * $item['unit_cost'];
            });

            $purchase = Purchase::create([
                'purchase_number' => $purchaseNumber,
                'supplier_id' => $supplier->id,
                'fiscal_year_id' => $fiscalYear->id,
                'purchase_date' => $data['purchase_date'],
                'expected_delivery_date' => $data['expected_delivery_date'] ?? null,
                'status' => Purchase::STATUS_DRAFT,
                'total_cost' => $totalCost,
                'notes' => $data['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            foreach ($data['items'] as $item) {
                PurchaseItem::create([
                    'purchase_id' => $purchase->id,
                    'product_id' => $item['product_id'],
                    'product_size_id' => $item['product_size_id'] ?? null,
                    'ordered_quantity' => $item['ordered_quantity'],
                    'received_quantity' => 0,
                    'unit_cost' => $item['unit_cost'],
                ]);
            }

            return $purchase->fresh('items');
        });
    }

    /**
     * Update a draft purchase (line items, dates, notes).
     * Only draft purchases can be edited.
     *
     * @throws ValidationException
     */
    public function updateDraftPurchase(Purchase $purchase, array $data): Purchase
    {
        if (! $purchase->isDraft()) {
            throw ValidationException::withMessages([
                'status' => __('Only draft purchases can be edited.'),
            ]);
        }

        return DB::transaction(function () use ($purchase, $data) {
            $updates = [];
            if (isset($data['purchase_date'])) {
                $updates['purchase_date'] = $data['purchase_date'];
            }
            if (array_key_exists('expected_delivery_date', $data)) {
                $updates['expected_delivery_date'] = $data['expected_delivery_date'];
            }
            if (array_key_exists('notes', $data)) {
                $updates['notes'] = $data['notes'];
            }

            // If items are provided, replace them
            if (! empty($data['items'])) {
                // Validate new items
                foreach ($data['items'] as $index => $item) {
                    if (! isset($item['ordered_quantity']) || $item['ordered_quantity'] <= 0) {
                        throw ValidationException::withMessages([
                            "items.{$index}.ordered_quantity" => __('Ordered quantity must be greater than zero.'),
                        ]);
                    }
                    if (! isset($item['unit_cost']) || $item['unit_cost'] < 0) {
                        throw ValidationException::withMessages([
                            "items.{$index}.unit_cost" => __('Unit cost cannot be negative.'),
                        ]);
                    }
                }

                // Delete existing items and create new ones
                $purchase->items()->delete();

                $totalCost = 0;
                foreach ($data['items'] as $item) {
                    PurchaseItem::create([
                        'purchase_id' => $purchase->id,
                        'product_id' => $item['product_id'],
                        'product_size_id' => $item['product_size_id'] ?? null,
                        'ordered_quantity' => $item['ordered_quantity'],
                        'received_quantity' => 0,
                        'unit_cost' => $item['unit_cost'],
                    ]);
                    $totalCost += $item['ordered_quantity'] * $item['unit_cost'];
                }
                $updates['total_cost'] = $totalCost;
            }

            if (! empty($updates)) {
                $purchase->update($updates);
            }

            return $purchase->fresh('items');
        });
    }

    /**
     * Confirm a draft purchase.
     * Sets status to confirmed, records confirmed_at and confirmed_by.
     *
     * @throws ValidationException if not draft
     */
    public function confirmPurchase(Purchase $purchase): Purchase
    {
        if (! $purchase->canBeConfirmed()) {
            throw ValidationException::withMessages([
                'status' => __('Only draft purchases can be confirmed.'),
            ]);
        }

        return DB::transaction(function () use ($purchase) {
            $purchase->update([
                'status' => Purchase::STATUS_CONFIRMED,
                'confirmed_at' => now(),
                'confirmed_by' => Auth::id(),
            ]);

            $purchase->auditCustomAction(
                'confirm',
                ['status' => Purchase::STATUS_DRAFT],
                ['status' => Purchase::STATUS_CONFIRMED],
            );

            return $purchase->fresh('items');
        });
    }

    /**
     * Confirm AND receive in one action — the final button of the one-step
     * purchase (owner request, 2026-12-28): "after final the product will
     * be received automatically, no need another step". The goods are in
     * stock the moment the purchase is final: garment records, barcodes,
     * the goods receipt, the supplier accrual and the stock movement all
     * happen here — there is no separate receiving visit.
     *
     * confirmPurchase() itself stays a pure primitive (status → confirmed,
     * nothing else) — it is reused as setup by the receiving, payment and
     * label flows; the auto-receive is orchestrated ON TOP of it and only
     * the UI's finalize buttons call this method.
     *
     * Refusal order: a purchase whose sized product still waits for a size
     * (legacy rows only — one-step entry decides the size at the cart) is
     * refused BEFORE confirming, so it stays a draft with a clear error
     * instead of landing in a confirmed-but-unreceivable limbo.
     *
     * @throws ValidationException
     */
    public function confirmAndReceive(Purchase $purchase): Purchase
    {
        $purchase->load('items');

        $pending = $purchase->items->filter(fn (PurchaseItem $item) => $item->needsSizeAssignment());

        if ($pending->isNotEmpty()) {
            throw ValidationException::withMessages([
                'purchase' => __('Assign sizes to every line first — goods are received the moment a purchase is confirmed.'),
            ]);
        }

        $user = Auth::user();

        if (! $user instanceof User) {
            throw ValidationException::withMessages([
                'purchase' => __('You must be signed in to finalize a purchase.'),
            ]);
        }

        $this->confirmPurchase($purchase);

        app(ReceivingService::class)->receiveAll($purchase, $user);

        return $purchase->fresh(['items']);
    }

    /**
     * Split a sizeless purchase line across the product's sizes.
     *
     * THE DEFERRED-SIZE STEP (owner request, 2026-12-28). Purchases are
     * entered WITHOUT sizes — the buyer knows "50 pcs of Product A" but not
     * the breakdown. When the parcel is sorted, the line is distributed:
     * 50 pcs → size 32 ×25 + size 34 ×25. Every generated size row inherits
     * the SAME unit_cost — all sizes of one product are purchased at one
     * price, so size-wise costing never needs a second thought.
     *
     * The split replaces the line with one row per size (qty > 0) plus — if
     * the distribution covers only part of the order — a leftover row that
     * keeps product_size_id = null and the remaining quantity, ready for a
     * later split. Rows already being received (received_quantity > 0) can
     * never be split: their garments would lose their line.
     *
     * @param  array<int, int>  $sizeQuantities  product_size_id => quantity
     *
     * @throws ValidationException
     */
    public function splitItemSizes(Purchase $purchase, int $itemId, array $sizeQuantities): Purchase
    {
        if (! in_array($purchase->status, [Purchase::STATUS_DRAFT, Purchase::STATUS_CONFIRMED], true)) {
            throw ValidationException::withMessages([
                'sizes' => __('Only draft or confirmed purchases can have sizes assigned.'),
            ]);
        }

        $item = $purchase->items()->whereKey($itemId)->first();
        if (! $item) {
            throw ValidationException::withMessages([
                'sizes' => __('Line not found on this purchase.'),
            ]);
        }

        if ($item->product_size_id !== null) {
            throw ValidationException::withMessages([
                'sizes' => __('This line already carries a size. Only lines without a size can be assigned.'),
            ]);
        }

        if ($item->received_quantity > 0) {
            throw ValidationException::withMessages([
                'sizes' => __('Receiving already started on this line — its sizes can no longer be changed.'),
            ]);
        }

        $product = $item->product;
        $activeSizeIds = $product ? $product->sizes()->active()->pluck('id')->all() : [];

        if (empty($activeSizeIds)) {
            throw ValidationException::withMessages([
                'sizes' => __('This product has no sizes to assign.'),
            ]);
        }

        $assigned = 0;
        $clean = [];

        foreach ($sizeQuantities as $sizeId => $qty) {
            $qty = (int) $qty;

            if ($qty <= 0) {
                continue;
            }

            if (! in_array((int) $sizeId, array_map('intval', $activeSizeIds), true)) {
                throw ValidationException::withMessages([
                    'sizes' => __('A selected size does not belong to :product.', ['product' => $product?->name ?? 'this product']),
                ]);
            }

            if (isset($clean[(int) $sizeId])) {
                throw ValidationException::withMessages([
                    'sizes' => __('Size :label appears more than once.', ['label' => $sizeId]),
                ]);
            }

            $clean[(int) $sizeId] = $qty;
            $assigned += $qty;
        }

        if ($assigned === 0) {
            throw ValidationException::withMessages([
                'sizes' => __('Enter a quantity for at least one size.'),
            ]);
        }

        if ($assigned > $item->ordered_quantity) {
            throw ValidationException::withMessages([
                'sizes' => __(
                    'The size quantities (:assigned) exceed the ordered quantity (:ordered).',
                    ['assigned' => $assigned, 'ordered' => $item->ordered_quantity]
                ),
            ]);
        }

        $originalOrdered = (int) $item->ordered_quantity;

        return DB::transaction(function () use ($purchase, $item, $clean, $assigned, $originalOrdered) {
            foreach ($clean as $sizeId => $qty) {
                PurchaseItem::create([
                    'purchase_id' => $purchase->id,
                    'product_id' => $item->product_id,
                    'product_size_id' => $sizeId,
                    'ordered_quantity' => $qty,
                    'received_quantity' => 0,
                    'unit_cost' => $item->unit_cost,
                ]);
            }

            $unassigned = $originalOrdered - $assigned;

            if ($unassigned > 0) {
                $item->update(['ordered_quantity' => $unassigned]);
            } else {
                $item->delete();
            }

            // The split redistributes the same pieces at the same unit cost,
            // so the ordered total is unchanged — recomputed anyway as the
            // single source of truth after every line mutation.
            $total = round((float) $purchase->items()->get()->sum(fn ($i) => (float) $i->ordered_quantity * (float) $i->unit_cost), 2);

            $purchase->update(['total_cost' => $total]);

            $purchase->auditCustomAction(
                'sizes_assigned',
                [
                    'purchase_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'ordered_quantity' => $originalOrdered,
                ],
                [
                    'sizes' => $clean,
                    'unassigned' => $unassigned,
                ],
                __('Size assignment for purchase :number', ['number' => $purchase->purchase_number]),
            );

            return $purchase->fresh();
        });
    }

    /**
     * Cancel a draft or confirmed purchase.
     *
     * @throws ValidationException
     */
    public function cancelPurchase(Purchase $purchase, string $reason): Purchase
    {
        if (! $purchase->canBeCancelled()) {
            throw ValidationException::withMessages([
                'status' => __('Only draft or confirmed purchases can be cancelled.'),
            ]);
        }

        return DB::transaction(function () use ($purchase, $reason) {
            $previousStatus = $purchase->status;

            $purchase->update([
                'status' => Purchase::STATUS_CANCELLED,
                'notes' => $purchase->notes."\n[Cancellation reason: {$reason}]",
            ]);

            $purchase->auditCustomAction(
                'cancel',
                ['status' => $previousStatus],
                ['status' => Purchase::STATUS_CANCELLED],
                $reason,
            );

            return $purchase->fresh('items');
        });
    }

    /**
     * Get a paginated list of purchases with filters.
     *
     * @param  array  $filters  {
     *                          - search: string
     *                          - supplier_id: int
     *                          - status: string
     *                          - fiscal_year_id: int
     *                          - per_page: int (default 25)
     *                          }
     */
    public function getPurchaseList(array $filters = []): LengthAwarePaginator
    {
        $query = Purchase::query()->with(['supplier', 'items']);

        if (! empty($filters['search'])) {
            $query->search($filters['search']);
        }

        if (! empty($filters['supplier_id'])) {
            $query->forSupplier((int) $filters['supplier_id']);
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['fiscal_year_id'])) {
            $query->forFiscalYear((int) $filters['fiscal_year_id']);
        }

        return $query->latest('purchase_date')
            ->paginate($filters['per_page'] ?? 25);
    }

    /**
     * Get purchase detail with items, supplier, and goods receipts.
     */
    public function getPurchaseDetail(Purchase $purchase): Purchase
    {
        return $purchase->load(['supplier', 'items.product', 'items.productSize', 'creator', 'confirmer']);
    }

    /**
     * Generate a unique purchase number for the fiscal year.
     *
     * Format: PO-{YY}-{NNNNN} (e.g., PO-25-00001)
     *
     * The sequence is per-fiscal-year, computed as count+1 of existing
     * purchases in that fiscal year. This is safe for admin-only creation
     * (low concurrency). For higher concurrency, an advisory lock or
     * dedicated counter column would be needed — documented as a known
     * limitation for Phase 2.
     */
    protected function generatePurchaseNumber(FiscalYear $fiscalYear): string
    {
        $count = Purchase::forFiscalYear($fiscalYear->id)->count();
        $next = $count + 1;

        return 'PO-'.$fiscalYear->serial_prefix.'-'.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }
}
