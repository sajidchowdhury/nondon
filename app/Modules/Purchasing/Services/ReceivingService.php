<?php

namespace App\Modules\Purchasing\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\GarmentIdentityService;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Purchasing\Events\PurchaseReceived;
use App\Modules\Purchasing\Models\GoodsReceipt;
use App\Modules\Purchasing\Models\Purchase;
use App\Modules\Purchasing\Models\PurchaseItem;
use App\Modules\Purchasing\Models\Supplier;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReceivingService
{
    public function __construct(
        protected GarmentIdentityService $garmentIdentityService,
        protected InventoryMovementService $inventoryMovementService,
    ) {}

    /**
     * Receive goods for a purchase — the WF-1 atomic transaction.
     *
     * This is the core goods-receiving operation. For each received garment:
     * 1. Generates a garment identity (UUID, barcode, fiscal-year serial) via
     *    GarmentIdentityService with advisory locking.
     * 2. Creates an inventory_movement record (type: goods_receipt).
     * 3. Links the garment to the purchase and purchase item.
     *
     * After all garments are created:
     * 4. Creates a goods_receipt record.
     * 5. Links all created garments to the goods receipt.
     * 6. Updates purchase_items.received_quantity.
     * 7. Updates purchase.status (received or partially_received).
     * 8. Audit logs: purchase.receive per garment AND per receipt.
     * 9. Dispatches PurchaseReceived event.
     *
     * All steps are wrapped in a single DB transaction. If any step fails,
     * the entire operation rolls back — no partial garment identities.
     *
     * @param  Purchase  $purchase  Must be confirmed or partially_received
     * @param  array  $receivedQuantities  [purchase_item_id => received_qty]
     * @param  User  $receivedBy  The user performing the receiving
     * @param  string|null  $notes  Optional notes for the receipt
     *
     * @throws ValidationException
     */
    public function receiveGoods(
        Purchase $purchase,
        array $receivedQuantities,
        User $receivedBy,
        ?string $notes = null,
    ): GoodsReceipt {
        // ── Validation ──────────────────────────────────────────────

        if (! $purchase->canBeReceived()) {
            throw ValidationException::withMessages([
                'purchase' => __('Only confirmed or partially received purchases can receive goods.'),
            ]);
        }

        // Check permission via policy
        if (! $receivedBy->can('receive', $purchase)) {
            throw ValidationException::withMessages([
                'received_by' => __('You do not have permission to receive goods.'),
            ]);
        }

        if (empty($receivedQuantities)) {
            throw ValidationException::withMessages([
                'quantities' => __('At least one item must have a received quantity.'),
            ]);
        }

        // Validate each received quantity against the purchase items
        $items = $purchase->items()->whereIn('id', array_keys($receivedQuantities))->get()->keyBy('id');

        foreach ($receivedQuantities as $itemId => $qty) {
            if (! isset($items[$itemId])) {
                throw ValidationException::withMessages([
                    'quantities' => __('Invalid purchase item selected.'),
                ]);
            }

            $item = $items[$itemId];
            $remaining = $item->remainingQuantity();

            if ($qty > $remaining) {
                throw ValidationException::withMessages([
                    'quantities' => __('Received quantity (:qty) exceeds remaining quantity (:remaining) for :product.', [
                        'qty' => $qty,
                        'remaining' => $remaining,
                        'product' => $item->product?->name ?? 'item',
                    ]),
                ]);
            }
        }

        // Load context
        $mainBranch = Branch::where('code', 'M')->first();
        if (! $mainBranch) {
            throw ValidationException::withMessages([
                'branch' => __('Main Branch not found. Receiving only happens at Main Branch.'),
            ]);
        }

        $fiscalYear = $purchase->fiscalYear;

        // ── Transaction ─────────────────────────────────────────────

        return DB::transaction(function () use ($purchase, $receivedQuantities, $receivedBy, $notes, $mainBranch, $fiscalYear, $items) {
            // Generate receipt number
            $receiptNumber = $this->generateReceiptNumber($fiscalYear);

            $totalReceived = 0;
            $createdGarmentIds = [];
            $accruedCost = 0.0;

            foreach ($receivedQuantities as $itemId => $qty) {
                if ($qty <= 0) {
                    continue;
                }

                $item = $items[$itemId];
                $totalReceived += $qty;
                $accruedCost += $qty * (float) $item->unit_cost;

                // Create garments for each received unit
                for ($i = 0; $i < $qty; $i++) {
                    // Create the garment with purchase context
                    $garment = $this->garmentIdentityService->createGarment(
                        product: $item->product,
                        size: $item->productSize,
                        fiscalYear: $fiscalYear,
                        branch: $mainBranch,
                        purchaseCost: (float) $item->unit_cost,
                        purchaseId: $purchase->id,
                        purchaseItemId: $item->id,
                    );

                    $createdGarmentIds[] = $garment->id;

                    // Record the goods_receipt movement
                    // This creates an inventory_movements record with
                    // movement_type=goods_receipt, reference_type=purchase
                    $this->inventoryMovementService->record(
                        garment: $garment,
                        movementType: InventoryMovement::TYPE_GOODS_RECEIPT,
                        context: [
                            'to_branch_id' => $mainBranch->id,
                            'reference_type' => 'purchase',
                            'reference_id' => $purchase->id,
                            'performed_by' => $receivedBy->id,
                            'notes' => $notes,
                        ],
                    );

                    // Audit per garment
                    event(new AuditableEvent('purchase.receive', [
                        'category' => 'purchasing',
                        'reference_type' => 'garment',
                        'reference_id' => $garment->id,
                        'new_values' => [
                            'purchase_id' => $purchase->id,
                            'purchase_item_id' => $item->id,
                            'receipt_number' => $receiptNumber,
                            'barcode' => $garment->barcode,
                            'serial' => $garment->fiscal_year_serial,
                        ],
                        'reason' => __('Goods received for purchase :number', ['number' => $purchase->purchase_number]),
                    ]));
                }

                // Update purchase item received quantity
                $item->increment('received_quantity', $qty);
            }

            // Create the goods receipt record
            $receipt = GoodsReceipt::create([
                'purchase_id' => $purchase->id,
                'receipt_number' => $receiptNumber,
                'received_date' => now(),
                'received_by' => $receivedBy->id,
                'total_received_quantity' => $totalReceived,
                'notes' => $notes,
            ]);

            // Bookkeeping FK on rows created by THIS receive — never touches
            // current_status; the goods-receipt movement row (via
            // InventoryMovementService) is the sanctioned state write.
            Garment::whereIn('id', $createdGarmentIds)->update([ // guard-allow: non-status bookkeeping FK on just-created rows (ADR-020)
                'goods_receipt_id' => $receipt->id,
            ]);

            // Session 6.6 — THE SUPPLIER-MONEY ACCRUAL (docs/23 §3.7 decision
            // 10, ADR-030): the received goods are OWED to the supplier from
            // the moment they are received — Σ received_qty × unit_cost of
            // the lines THIS receipt books (incremental: partial receives
            // accumulate), under the SUPPLIER row lock taken AFTER the
            // garments and the receipt (the global ordering — the supplier
            // row is the money row the payment confirm/reverse writers lock
            // too; no garment or advisory ordering changes). `purchases.
            // total_cost` is NOT touched: it is the ORDERED cost
            // (PurchasingService writes Σ ordered × unit_cost — the Phase 2
            // tests pin it); the received cost is DERIVED
            // (Purchase::accruedCost()). NO cash row: goods in ≠ cash out —
            // the cash row fires only at payment confirm (WF-23 step 7).
            $accruedCost = round($accruedCost, 2);

            $supplier = Supplier::query()->whereKey($purchase->supplier_id)->lockForUpdate()->firstOrFail();
            $outstandingBefore = round((float) $supplier->outstanding_balance, 2);

            if ($accruedCost !== 0.0) {
                $supplier->increment('outstanding_balance', $accruedCost);
                $supplier->refresh();
            }

            $outstandingAfter = round((float) $supplier->outstanding_balance, 2);

            // Update purchase status
            // Reload the items relationship on the existing instance so
            // isFullyReceived() sees the incremented received_quantity values.
            // (fresh() returns a new instance but doesn't update $purchase;
            // load() refreshes the relationship in-place.)
            $purchase->load('items');
            if ($purchase->isFullyReceived()) {
                $purchase->update(['status' => Purchase::STATUS_RECEIVED]);
            } else {
                $purchase->update(['status' => Purchase::STATUS_PARTIALLY_RECEIVED]);
            }

            // Audit per receipt
            event(new AuditableEvent('purchase.receive', [
                'category' => 'purchasing',
                'reference_type' => 'goods_receipt',
                'reference_id' => $receipt->id,
                'new_values' => [
                    'total_received' => $totalReceived,
                    'receipt_number' => $receiptNumber,
                    'purchase_id' => $purchase->id,
                    'purchase_number' => $purchase->purchase_number,
                    // Session 6.6 — the supplier-money accrual this receipt booked.
                    'accrued_cost' => $accruedCost,
                    'supplier_id' => (int) $purchase->supplier_id,
                    'supplier_outstanding_before' => $outstandingBefore,
                    'supplier_outstanding_after' => $outstandingAfter,
                ],
                'reason' => __('Goods receipt :number created for purchase :purchase', [
                    'number' => $receiptNumber,
                    'purchase' => $purchase->purchase_number,
                ]),
            ]));

            // Dispatch the PurchaseReceived event
            event(new PurchaseReceived(
                $purchase->fresh(),
                $receipt,
                $receivedBy,
            ));

            return $receipt->fresh();
        });
    }

    /**
     * Receive EVERY outstanding line of a purchase in one atomic receipt —
     * the auto-receiving step of the one-step flow (owner request,
     * 2026-12-28): "after final the product will be received automatically,
     * no need another step". The moment a purchase is confirmed, its goods
     * are in stock — there is no separate receiving visit.
     *
     * This is a thin full-quantity wrapper over receiveGoods(): the same
     * WF-1 transaction (garment identities, goods_receipt movements, the
     * GoodsReceipt row, the supplier-money accrual, the status flip, the
     * audit trail and the PurchaseReceived event) runs unchanged — only the
     * quantity map is built here, as "every line, everything remaining".
     *
     * @throws ValidationException when a line still waits for its size
     *                             assignment (legacy data only — one-step
     *                             entry decides the size at the cart) or
     *                             when nothing remains to receive
     */
    public function receiveAll(Purchase $purchase, User $receivedBy, ?string $notes = null): GoodsReceipt
    {
        $purchase->load('items');

        // A line whose sized product still has no size can never be received
        // (a garment identity always carries a size). One-step entry makes
        // this impossible; only legacy rows can hit it.
        $pending = $purchase->items->filter(fn (PurchaseItem $item) => $item->needsSizeAssignment());

        if ($pending->isNotEmpty()) {
            throw ValidationException::withMessages([
                'purchase' => __('This purchase still has lines without a size assignment — assign their sizes first.'),
            ]);
        }

        $quantities = [];

        foreach ($purchase->items as $item) {
            $remaining = $item->remainingQuantity();

            if ($remaining > 0) {
                $quantities[$item->id] = $remaining;
            }
        }

        if ($quantities === []) {
            throw ValidationException::withMessages([
                'purchase' => __('There is nothing left to receive on this purchase.'),
            ]);
        }

        return $this->receiveGoods(
            $purchase,
            $quantities,
            $receivedBy,
            $notes ?? __('Auto-received when the purchase was finalized.'),
        );
    }

    /**
     * Get goods receipts for a purchase.
     *
     * @return Collection<int, GoodsReceipt>
     */
    public function getGoodsReceiptsForPurchase(Purchase $purchase): Collection
    {
        return $purchase->goodsReceipts()->orderBy('received_date', 'desc')->get();
    }

    /**
     * Get a goods receipt with all details.
     */
    public function getGoodsReceiptDetail(GoodsReceipt $receipt): GoodsReceipt
    {
        return $receipt->load(['purchase.supplier', 'receiver', 'garments.product', 'garments.productSize']);
    }

    /**
     * Generate a unique receipt number for the fiscal year.
     *
     * Format: GR-{YY}-{NNNNN} (e.g., GR-25-00001)
     *
     * The sequence is per-fiscal-year, computed as count+1 of existing
     * receipts in that fiscal year. Safe for admin/supervisor-only receiving
     * (low concurrency). The advisory lock in FiscalYearService protects
     * serial generation; receipt numbers are generated within the same
     * transaction so they're also protected.
     */
    protected function generateReceiptNumber(FiscalYear $fiscalYear): string
    {
        // Count receipts that belong to purchases in this fiscal year
        $count = GoodsReceipt::whereHas('purchase', function ($q) use ($fiscalYear) {
            $q->where('fiscal_year_id', $fiscalYear->id);
        })->count();

        $next = $count + 1;

        return 'GR-'.$fiscalYear->serial_prefix.'-'.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }
}
