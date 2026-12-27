<?php

namespace App\Modules\StockCount;

use App\Modules\StockCount\Http\Livewire\GarmentStockActions;
use App\Modules\StockCount\Http\Livewire\StockApprovalQueue;
use App\Modules\StockCount\Http\Livewire\StockCountInitiate;
use App\Modules\StockCount\Http\Livewire\StockCountList;
use App\Modules\StockCount\Http\Livewire\StockCountReview;
use App\Modules\StockCount\Http\Livewire\StockCountSheet;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

/**
 * StockCount module service provider (Session 7.1 — the module skeleton;
 * the Phase 0 commented AppServiceProvider slot is now live — anchor 11's
 * last parked module slot in the stock chain).
 *
 * Session 7.1 shipped the data model (docs/03 §3.12 + the decision-5
 * amendment), the CNT numbering service, the policies, the events and THE
 * MOVEMENT REGISTRY. 7.2-7.6 shipped the services (StockCountService,
 * StockAdjustmentService, GarmentRecoveryService, MisplacedGarmentService).
 * Session 7.8 registers the Livewire surfaces here (the Transfers-module
 * registration convention — aliases for the route components + the embedded
 * garment child).
 */
class StockCountServiceProvider extends ServiceProvider
{
    /**
     * Register any module services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any module services.
     */
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');

        // Session 7.1: the stock-count routes are registered centrally in
        // routes/web.php (the project-wide convention — modules do not
        // load their own route files). Session 7.8: the Livewire aliases
        // register here — the routes reference the classes directly, the
        // embedded garment-actions child resolves by alias.
        Livewire::component('stock-count.count-list', StockCountList::class);
        Livewire::component('stock-count.count-initiate', StockCountInitiate::class);
        Livewire::component('stock-count.count-sheet', StockCountSheet::class);
        Livewire::component('stock-count.count-review', StockCountReview::class);
        Livewire::component('stock-count.approval-queue', StockApprovalQueue::class);
        Livewire::component('stock-count.garment-stock-actions', GarmentStockActions::class);
    }
}
