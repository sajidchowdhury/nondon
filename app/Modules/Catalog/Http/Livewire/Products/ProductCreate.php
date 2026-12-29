<?php

namespace App\Modules\Catalog\Http\Livewire\Products;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductPrice;
use App\Modules\Catalog\Services\ProductService;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class ProductCreate extends Component
{
    public string $code = '';

    public string $name = '';

    public string $description = '';

    public string $category = '';

    /**
     * The catalog photo file NAME (e.g. "001.png") — optional here; photos
     * themselves arrive through the bulk image upload surface and match by
     * this name.
     */
    public string $image = '';

    public array $sizes = [];

    public string $newSize = '';

    /**
     * ONE price for the whole product — every size shares it, so the setup
     * never detours through an edit screen for pricing.
     */
    public string $standard_price = '';

    public string $minimum_price = '';

    protected function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:50', 'unique:products,code'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'category' => ['nullable', 'string', 'max:100'],
            'image' => ['nullable', 'string', 'max:255'],
            'sizes' => ['array'],
            'newSize' => ['nullable', 'string', 'max:255'],
            'standard_price' => ['required', 'numeric', 'min:0'],
            'minimum_price' => ['required', 'numeric', 'min:0', 'lte:standard_price'],
        ];
    }

    protected function messages(): array
    {
        return [
            'code.required' => __('Product code is required.'),
            'code.unique' => __('Product code already exists.'),
            'name.required' => __('Product name is required.'),
            'standard_price.required' => __('Standard price is required.'),
            'standard_price.numeric' => __('Standard price must be a number.'),
            'standard_price.min' => __('Standard price cannot be negative.'),
            'minimum_price.required' => __('Minimum price is required.'),
            'minimum_price.numeric' => __('Minimum price must be a number.'),
            'minimum_price.min' => __('Minimum price cannot be negative.'),
            'minimum_price.lte' => __('Minimum price cannot be higher than the standard price.'),
        ];
    }

    /**
     * Add sizes from the input box.
     *
     * One value = one size ("32" + Enter). A comma-separated list explodes
     * into its labels ("32,34,36" + Enter = three sizes) — the same typing
     * pattern the bulk template uses, now on the single-product form.
     */
    public function addSize(): void
    {
        $raw = trim($this->newSize);

        if ($raw === '') {
            $this->addError('newSize', __('Type a size first — e.g. 32, or 32,34,36 for several at once.'));

            return;
        }

        $labels = collect(preg_split('/[,\n]+/u', $raw) ?: [])
            ->map(fn ($label) => trim($label))
            ->filter(fn ($label) => $label !== '');

        // All-or-nothing: one bad label adds NOTHING, so the typed list stays
        // in the box exactly as typed and can be fixed and re-sent (a partial
        // add would leave the user guessing which sizes made it in).
        foreach ($labels as $label) {
            if (mb_strlen($label) > 20) {
                $this->addError('newSize', __('Size :label is longer than 20 characters.', ['label' => $label]));

                return;
            }
        }

        $added = 0;
        foreach ($labels as $label) {
            // Prevent duplicates in the form
            if (! in_array($label, $this->sizes, true)) {
                $this->sizes[] = $label;
                $added++;
            }
        }

        // Enter-adds-ready-for-next.
        $this->newSize = '';

        if ($added === 0) {
            $this->addError('newSize', __('That size is already in the list.'));
        }
    }

    /**
     * Remove a size from the temporary list.
     */
    public function removeSize(int $index): void
    {
        unset($this->sizes[$index]);
        $this->sizes = array_values($this->sizes);
    }

    /**
     * Create the product (with its price) in one step.
     */
    public function create(ProductService $productService)
    {
        $this->authorize('create', Product::class);
        $this->authorize('create', ProductPrice::class);

        $validated = $this->validate();

        try {
            $product = $productService->create([
                'code' => $validated['code'],
                'name' => $validated['name'],
                'description' => $validated['description'] ?: null,
                'category' => $validated['category'] ?: null,
                'image' => $validated['image'] ?: null,
                'sizes' => $validated['sizes'],
                'standard_price' => (float) $validated['standard_price'],
                'minimum_price' => (float) $validated['minimum_price'],
            ]);

            session()->flash('success', __('Product :name created with its price.', ['name' => $product->name]));

            return $this->redirect(route('products.show', $product), navigate: true);

        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->addError($field, $message);
                }
            }
        }
    }

    public function render()
    {
        // Authorize on initial render so non-admin users get 403
        // when navigating to /products/create directly.
        $this->authorize('create', Product::class);

        return view('livewire.catalog.products.create')
            ->layout('layouts.app');
    }
}
