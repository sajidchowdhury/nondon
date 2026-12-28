<?php

namespace App\Modules\Purchasing\Http\Livewire\Purchases;

use App\Modules\Catalog\Models\Product;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Purchasing\Models\Purchase;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Services\PurchasingService;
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
     * Added purchase lines — the buyer's cart. Starts EMPTY: lines exist
     * only once added through the quick-add bar, so a finished entry never
     * leaves a ghost row to delete before saving.
     *
     * @var array<int, array{product_id: string, ordered_quantity: string, unit_cost: string}>
     */
    public array $items = [];

    /**
     * The quick-add bar. Product + qty + unit cost, Enter or "Add line"
     * appends the line and clears the bar for the next product.
     */
    public string $newProduct = '';

    public string $newQty = '';

    public string $newCost = '';

    public function mount(): void
    {
        $this->authorize('create', Purchase::class);

        // Default to the active fiscal year
        $this->fiscal_year_id = FiscalYear::active()->first()?->id;
        $this->purchase_date = now()->format('Y-m-d');
    }

    /**
     * Append the quick-add bar as a purchase line and clear it for the next
     * product. Enter in any bar field calls this too — keyboard-first entry.
     */
    public function addLine(): void
    {
        $this->resetErrorBag(['newProduct', 'newQty', 'newCost']);

        $productId = trim($this->newProduct);

        if ($productId === '' || Product::whereKey($productId)->active()->doesntExist()) {
            $this->addError('newProduct', __('Pick a product first.'));

            return;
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

        $this->items[] = [
            'product_id' => (string) $productId,
            'ordered_quantity' => (string) $qty,
            'unit_cost' => (string) (float) $this->newCost,
        ];

        $this->newProduct = '';
        $this->newQty = '';
        $this->newCost = '';

        // Bounce focus back to the product picker so the next line is one
        // select + two numbers away (Alpine listener in the view).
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
     * Computed: grand total of all purchase lines.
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
            'items.*.ordered_quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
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

        session()->flash('success', __('Purchase :number saved as draft — assign sizes any time on this page.', [
            'number' => $purchase->purchase_number,
        ]));

        return $this->redirect(route('purchases.show', $purchase), navigate: true);
    }

    /**
     * Create AND confirm in one action — the whole old draft → edit → confirm
     * detour collapses into one click. Sizes stay assignable until receiving.
     */
    public function saveAndConfirm(PurchasingService $purchasingService)
    {
        $purchase = $this->persist($purchasingService);

        if ($purchase === null) {
            return;
        }

        try {
            $purchasingService->confirmPurchase($purchase);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->addError($field, $message);
                }
            }

            return;
        }

        session()->flash('success', __('Purchase :number created and confirmed — assign sizes before receiving goods.', [
            'number' => $purchase->purchase_number,
        ]));

        return $this->redirect(route('purchases.show', $purchase), navigate: true);
    }

    /**
     * Validate the form and create the draft purchase (shared by both save
     * buttons). Returns null when validation fails.
     */
    private function persist(PurchasingService $purchasingService): ?Purchase
    {
        $this->authorize('create', Purchase::class);

        $validated = $this->validate();

        try {
            return $purchasingService->createPurchase([
                'supplier_id' => $validated['supplier_id'],
                'fiscal_year_id' => $validated['fiscal_year_id'],
                'purchase_date' => $validated['purchase_date'],
                'expected_delivery_date' => $validated['expected_delivery_date'] ?: null,
                'notes' => $validated['notes'] ?: null,
                'items' => collect($validated['items'])->map(function ($item) {
                    return [
                        'product_id' => (int) $item['product_id'],
                        // No size at entry — the breakdown is assigned later on
                        // the invoice, once the parcel is sorted.
                        'product_size_id' => null,
                        'ordered_quantity' => (int) $item['ordered_quantity'],
                        'unit_cost' => (float) $item['unit_cost'],
                    ];
                })->toArray(),
            ]);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->addError($field, $message);
                }
            }

            return null;
        }
    }

    public function render()
    {
        $this->authorize('create', Purchase::class);

        $suppliers = Supplier::active()->orderBy('name')->get();
        $fiscalYears = FiscalYear::orderBy('start_date', 'desc')->get();
        $products = Product::active()->with('sizes')->orderBy('name')->get();

        return view('livewire.purchasing.purchases.create', [
            'suppliers' => $suppliers,
            'fiscalYears' => $fiscalYears,
            'products' => $products,
        ])->layout('layouts.app');
    }
}
