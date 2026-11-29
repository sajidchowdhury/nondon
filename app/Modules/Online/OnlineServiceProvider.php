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

        // Session 4.4 registers the module's Livewire components here
        // (order list / create / view). Session 4.1 ships backend-only.
    }
}
