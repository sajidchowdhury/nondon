<?php

namespace App\Modules\Purchasing\Http\Livewire\Purchases;

use App\Modules\Audit\Services\AuditService;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Purchasing\Models\Purchase;
use App\Modules\Purchasing\Models\PurchaseItem;
use App\Modules\Purchasing\Services\PurchasingService;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class PurchaseView extends Component
{
    public Purchase $purchase;

    /**
     * The line currently being split across sizes (PurchaseItem id), or null
     * when the inline size-assignment panel is closed.
     */
    public ?int $splittingItemId = null;

    /**
     * Size quantities typed in the splitter: product_size_id => string.
     *
     * @var array<int, string>
     */
    public array $splitQuantities = [];

    public function mount(Purchase $purchase): void
    {
        $this->authorize('view', $purchase);

        $this->purchase = $purchase;

        $this->refreshPurchase();

        // Security §4.3: access to restricted purchase cost data is itself
        // audit-logged (who viewed which purchase, when, from where).
        app(AuditService::class)->logDataAccess('purchase_cost', 'purchase', $purchase->id);
    }

    /**
     * Confirm the draft purchase straight from the invoice — and receive
     * the goods automatically in the same click (owner request,
     * 2026-12-28): a final purchase is in stock, no receiving visit.
     */
    public function confirm(PurchasingService $purchasingService)
    {
        $this->authorize('confirm', $this->purchase);

        try {
            $purchasingService->confirmAndReceive($this->purchase);
            session()->flash('success', __('Purchase confirmed — goods received automatically, stock is up to date.'));
            $this->refreshPurchase();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->addError($field, $message);
                }
            }
        }
    }

    /**
     * Open the inline size splitter for a sizeless line.
     */
    public function startSplit(int $itemId): void
    {
        $this->authorize('assignSizes', $this->purchase);

        $item = $this->purchase->items->firstWhere('id', $itemId);

        if (! $item || ! $item->needsSizeAssignment() || $item->received_quantity > 0) {
            $this->addError('sizes', __('This line cannot be size-assigned.'));
            return;
        }

        $this->resetErrorBag('sizes');
        $this->splittingItemId = $item->id;
        $this->splitQuantities = [];

        foreach ($this->splitSizes($item) as $size) {
            $this->splitQuantities[$size->id] = '';
        }
    }

    /**
     * Close the splitter without changing anything.
     */
    public function cancelSplit(): void
    {
        $this->splittingItemId = null;
        $this->splitQuantities = [];
        $this->resetErrorBag('sizes');
    }

    /**
     * Save the size distribution: the line becomes one row per size, all at
     * the same unit cost; a partial distribution keeps the rest unassigned.
     */
    public function saveSplit(PurchasingService $purchasingService)
    {
        $this->authorize('assignSizes', $this->purchase);

        $itemId = $this->splittingItemId;

        if ($itemId === null) {
            return;
        }

        try {
            $purchasingService->splitItemSizes($this->purchase, $itemId, $this->splitQuantities);

            session()->flash('success', __('Sizes assigned — every size row keeps the same purchase price.'));
            $this->cancelSplit();
            $this->refreshPurchase();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->addError($field, $message);
                }
            }
        }
    }

    /**
     * Computed: the line being split.
     */
    public function getSplitItemProperty(): ?PurchaseItem
    {
        if ($this->splittingItemId === null) {
            return null;
        }

        return $this->purchase->items->firstWhere('id', $this->splittingItemId);
    }

    /**
     * Active sizes of the split line's product.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, ProductSize>
     */
    public function getSplitSizesProperty()
    {
        $item = $this->splitItem;

        return $item ? $this->splitSizes($item) : collect();
    }

    /**
     * Computed: pieces already distributed in the splitter.
     */
    public function getSplitAssignedProperty(): int
    {
        return (int) collect($this->splitQuantities)->sum(fn ($qty) => (int) $qty);
    }

    /**
     * Computed: pieces still waiting for a size after this distribution.
     */
    public function getSplitUnassignedProperty(): int
    {
        $item = $this->splitItem;

        return max(0, ($item?->ordered_quantity ?? 0) - $this->splitAssigned);
    }

    /**
     * Computed: lines still waiting for a size assignment.
     */
    public function getPendingAssignmentProperty(): int
    {
        return $this->purchase->sizeAssignmentPendingCount();
    }

    /**
     * Can this line open the size splitter?
     */
    public function splittable(PurchaseItem $item): bool
    {
        return in_array($this->purchase->status, [Purchase::STATUS_DRAFT, Purchase::STATUS_CONFIRMED], true)
            && $item->received_quantity === 0
            && $item->needsSizeAssignment();
    }

    /**
     * Active sizes for an item's product (eager-loaded where possible).
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, ProductSize>
     */
    private function splitSizes(PurchaseItem $item)
    {
        if ($item->product?->relationLoaded('sizes')) {
            return $item->product->sizes->where('is_active', true)->values();
        }

        return $item->product?->sizes()->active()->get() ?? collect();
    }

    /**
     * Reload the purchase with everything the invoice renders, keeping the
     * cost fields visible (this component is gated by the admin-only view
     * policy).
     */
    private function refreshPurchase(): void
    {
        $this->purchase = $this->purchase->fresh([
            'supplier',
            'fiscalYear',
            'items.product.sizes',
            'items.productSize',
            'creator',
            'confirmer',
            'goodsReceipts.receiver',
        ]);

        $this->purchase->withTotalCost();
        $this->purchase->items->each(fn ($item) => $item->withUnitCost());
    }

    public function render()
    {
        return view('livewire.purchasing.purchases.view', [
            'purchase' => $this->purchase,
        ])->layout('layouts.app');
    }
}
