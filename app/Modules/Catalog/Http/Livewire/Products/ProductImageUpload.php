<?php

namespace App\Modules\Catalog\Http\Livewire\Products;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Services\ProductImageService;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Bulk image upload (owner request, 2026-12-28) — the SECOND of the two
 * upload systems. Drag-and-drop photos; ≤5 files per drop; each < 1 MB —
 * deliberately small batches so the server never hangs on a long upload.
 * Files keep their original names, so any name matching a product's
 * `image` value links automatically.
 */
class ProductImageUpload extends Component
{
    use WithFileUploads;

    /** @var array<int, mixed> Livewire temporary uploads (≤ 5 per drop) */
    public array $files = [];

    /** @var list<array{name: string, ok: bool, reason: string, matched: int}>|null */
    public ?array $results = null;

    /** @var array{products_with_image: int, total_products: int, stored_files: int, unmatched_files: list<string>} */
    public array $stats = [];

    public function mount(): void
    {
        $this->authorize('uploadImages', Product::class);
        $this->refreshStats();
    }

    protected function rules(): array
    {
        return [
            'files' => ['required', 'array', 'max:'.config('nondon.catalog.product_image_max_files')],
            'files.*' => ['image', 'mimes:'.implode(',', (array) config('nondon.catalog.product_image_allowed_extensions')), 'max:'.config('nondon.catalog.product_image_max_kb')],
        ];
    }

    protected function messages(): array
    {
        return [
            'files.required' => __('Drop up to :max images, or click the zone to pick them.', ['max' => (string) config('nondon.catalog.product_image_max_files')]),
            'files.array' => __('Drop up to :max images, or click the zone to pick them.', ['max' => (string) config('nondon.catalog.product_image_max_files')]),
            'files.max' => __('Drag up to :max images at a time — small batches keep the server fast.', ['max' => (string) config('nondon.catalog.product_image_max_files')]),
            'files.*.image' => __('Only image files (jpg, jpeg, png, webp) are accepted.'),
            'files.*.mimes' => __('Only image files (jpg, jpeg, png, webp) are accepted.'),
            'files.*.max' => __('Each image must stay under :max KB (1 MB).', ['max' => (string) config('nondon.catalog.product_image_max_kb')]),
        ];
    }

    /**
     * Drop a small batch, store under product-images/ keeping names, and
     * report which files linked to products.
     */
    public function upload(ProductImageService $service): void
    {
        $this->authorize('uploadImages', Product::class);

        $this->validate();

        $results = $service->store(auth()->user(), $this->files);

        $this->reset('files');
        $this->results = $results;
        $this->refreshStats();

        $stored = count(array_filter($results, fn (array $entry) => $entry['ok']));

        session()->flash('success', __('Stored :count image(s) — files keep their names, so matching products light up automatically.', ['count' => $stored]));
    }

    /**
     * Remove one picked file before uploading.
     */
    public function removeFile(int $index): void
    {
        $file = $this->files[$index] ?? null;

        if ($file !== null && method_exists($file, 'delete')) {
            $file->delete();
        }

        unset($this->files[$index]);
        $this->files = array_values($this->files);
        $this->resetErrorBag('files');
    }

    private function refreshStats(): void
    {
        $this->stats = app(ProductImageService::class)->stats();
    }

    public function render()
    {
        return view('livewire.catalog.products.images')
            ->layout('layouts.app');
    }
}
