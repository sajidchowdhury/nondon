<?php

namespace App\Modules\Online;

use Illuminate\Support\ServiceProvider;

class OnlineServiceProvider extends ServiceProvider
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

        // Session 4.4: the order-management Livewire components
        // (OnlineOrderList / OnlineOrderCreate / OnlineOrderView) are used
        // as full-page components directly in routes/web.php by class name
        // — the project-wide convention (no alias registration needed; no
        // module ships an <livewire:...> tag usage).
    }
}
