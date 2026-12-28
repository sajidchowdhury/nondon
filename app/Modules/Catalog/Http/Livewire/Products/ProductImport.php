<?php

namespace App\Modules\Catalog\Http\Livewire\Products;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Services\ProductImportException;
use App\Modules\Catalog\Services\ProductImportService;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Bulk product import (owner request, 2026-12-28) — the FIRST of the two
 * upload systems. The owner downloads the template, fills it (one row per
 * product; Sizes comma-separated; ONE price for every size; Image = file
 * name only), uploads it here, and rows import as product + sizes +
 * product-level price. Photos arrive separately via ProductImageUpload.
 */
class ProductImport extends Component
{
    use WithFileUploads;

    /** @var mixed the uploaded workbook (Livewire temporary upload) */
    public $file = null;

    /** @var array{total: int, imported: int, skipped: list<array{row: int, code: string, reason: string}>, failed: list<array{row: int, code: string, reason: string}>, images_expected: int, images_ready: int}|null */
    public ?array $summary = null;

    public function mount(): void
    {
        $this->authorize('import', Product::class);
    }

    protected function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'max:'.config('nondon.catalog.import_max_kb')],
        ];
    }

    protected function messages(): array
    {
        return [
            'file.required' => __('Choose a filled template file first.'),
            'file.file' => __('Choose a filled template file first.'),
            'file.mimes' => __('The file must be an .xlsx workbook or a .csv file.'),
            'file.max' => __('The workbook is larger than the :max KB ceiling.', ['max' => (string) config('nondon.catalog.import_max_kb')]),
        ];
    }

    public function import(ProductImportService $service): void
    {
        $this->authorize('import', Product::class);

        $validated = $this->validate();
        $this->summary = null;

        try {
            $this->summary = $service->importFromPath(
                $validated['file']->getRealPath(),
                strtolower((string) $validated['file']->getClientOriginalExtension()),
                (int) auth()->id(),
            );
        } catch (ProductImportException $e) {
            $this->addError('file', $e->getMessage());

            return;
        }

        $this->reset('file');

        session()->flash('success', __('Imported :count product(s).', ['count' => $this->summary['imported']]));
    }

    public function render()
    {
        return view('livewire.catalog.products.import')
            ->layout('layouts.app');
    }
}
