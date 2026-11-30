<?php

namespace App\Modules\Organization;

use Illuminate\Support\ServiceProvider;

class OrganizationServiceProvider extends ServiceProvider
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
        // Load module migrations
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');

        // Load module views
        // The real views live in the shared view path (resources/views/livewire/organization),
        // not in a module-local directory — a module-relative path here resolves to
        // app/Modules/resources/... which does not exist and crashes view:cache.
        $this->loadViewsFrom(base_path('resources/views/livewire/organization'), 'organization');
    }
}
