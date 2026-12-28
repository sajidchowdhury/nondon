<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Services\ProductImportService;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Streams the downloadable bulk-import template workbook.
 *
 * GET /products/import-template
 *
 * A plain GET route (not a Livewire action) because file downloads are
 * browser navigations, not AJAX — the import page links to it directly.
 * Admin-only via ProductPolicy::import, the same authority as the import
 * surface itself.
 */
class ProductTemplateController
{
    public function __invoke(ProductImportService $service): Response
    {
        Gate::authorize('import', Product::class);

        return response($service->buildTemplate(), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="nondon-product-import-template.xlsx"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
