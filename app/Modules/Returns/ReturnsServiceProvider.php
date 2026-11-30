<?php

namespace App\Modules\Returns;

use Illuminate\Support\ServiceProvider;

/**
 * Returns module service provider (Session 5.1 — the module skeleton;
 * the commented AppServiceProvider slot is now live).
 *
 * Session 5.1 ships the data model, numbering, policy surface, events and
 * the minimal test routes — NO business flows. ReturnService (WF-10 core,
 * Session 5.4) and the Livewire surfaces (Session 5.5) register here as
 * they land.
 */
class ReturnsServiceProvider extends ServiceProvider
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

        // Session 5.1: the returns routes are registered centrally in
        // routes/web.php (the project-wide convention — modules do not
        // load their own route files). The Livewire components (5.5) are
        // used as full-page components by class name, like every module.
    }
}
