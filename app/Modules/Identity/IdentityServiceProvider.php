<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Http\Livewire\Roles\PermissionOverride;
use App\Modules\Identity\Http\Livewire\Roles\RoleAssignment;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class IdentityServiceProvider extends ServiceProvider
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

        // Load module views (if any)
        // The real views live in the shared view path (resources/views/livewire/auth),
        // not in a module-local directory — a module-relative path here resolves to
        // app/Modules/resources/... which does not exist and crashes view:cache.
        $this->loadViewsFrom(base_path('resources/views/livewire/auth'), 'identity');

        // Load module routes (if any, besides main routes/web.php)
        // $this->loadRoutesFrom(__DIR__.'/Http/routes.php');

        // Register Livewire component aliases so they can be referenced
        // by dot-notation in Blade views (e.g., <livewire:identity.roles.role-assignment />).
        Livewire::component('identity.roles.role-assignment', RoleAssignment::class);
        Livewire::component('identity.roles.permission-override', PermissionOverride::class);

        // Register module-specific configurations
        $this->registerModuleConfig();
    }

    /**
     * Register module-specific configuration.
     */
    protected function registerModuleConfig(): void
    {
        // The auth config already references our User model.
        // Additional identity module config can be added here.
    }
}
