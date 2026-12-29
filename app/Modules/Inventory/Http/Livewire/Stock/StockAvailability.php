<?php

namespace App\Modules\Inventory\Http\Livewire\Stock;

use Livewire\Attributes\Title;

/**
 * StockAvailability — the counter's "Stock" page (/stock).
 *
 * Owner request, 2026-12-29: "change /stock just like /stock/cross-branch".
 * The page used to list one row per piece (barcode · serial · status); it is
 * now the SAME aggregate grid as All-Branch Stock — one row per product ×
 * size × branch with the pieces by status (available, reserved, in transit,
 * frozen, missing) — the same filters (search, branch, size, status), the
 * same single aggregation query over the garment_current_stock projection.
 *
 * It is a subclass on purpose: the query, the pagination and the filter
 * rules live ONCE in CrossBranchStockBrowser; only the title, the lead text
 * and the search placeholder differ (see pageData()). Per-piece drill-down
 * stays on the Garments list (/garments) and the garment history page.
 */
#[Title('Stock Availability')]
class StockAvailability extends CrossBranchStockBrowser
{
    public function render()
    {
        return view('livewire.inventory.stock.cross-branch-browser', $this->pageData() + [
            'heading' => __('Stock Availability'),
            'subtitle' => __('What is where — one row per dress, size and branch with the pieces by status. Scan or type a tag to jump to its row.'),
            'searchPlaceholder' => __('Search by product name, code, or scan a tag'),
        ])->layout('layouts.app');
    }
}
