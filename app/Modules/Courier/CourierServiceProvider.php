<?php

namespace App\Modules\Courier;

use Illuminate\Support\ServiceProvider;

class CourierServiceProvider extends ServiceProvider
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

        // Session 4.8: the settlement Livewire components
        // (CourierSettlementList / CourierSettlementCreate /
        // CourierSettlementView) are used as full-page components directly
        // in routes/web.php by class name — the project-wide convention
        // (the Online module's components are registered the same way; no
        // alias registration needed). The CourierSettlementPolicy is
        // registered in AuthServiceProvider's policy map, the same place
        // every other model policy lives.
    }
}
