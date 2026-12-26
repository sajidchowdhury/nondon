<?php

namespace App\Modules\StockCount;

use Illuminate\Support\ServiceProvider;

/**
 * StockCount module service provider (Session 7.1 — the module skeleton;
 * the Phase 0 commented AppServiceProvider slot is now live — anchor 11's
 * last parked module slot in the stock chain).
 *
 * Session 7.1 ships the data model (docs/03 §3.12 + the decision-5
 * amendment), the CNT numbering service, the policies, the events and THE
 * MOVEMENT REGISTRY — NO business flows. StockCountService (WF-17/WF-18,
 * 7.2-7.4), StockAdjustmentService / GarmentRecoveryService /
 * MisplacedGarmentService (7.4-7.6) and the Livewire surfaces (7.8)
 * register here as they land.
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
        // load their own route files; route:list is unchanged in 7.1 —
        // no routes exist yet; the policy-gated test-route pattern of
        // 5.1/6.1 is 7.2's decision when the first real route lands).
    }
}
