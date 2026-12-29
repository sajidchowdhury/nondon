<?php

namespace App\Providers;

use App\Modules\Audit\AuditServiceProvider;
use App\Modules\Cash\CashServiceProvider;
use App\Modules\Catalog\CatalogServiceProvider;
use App\Modules\Courier\CourierServiceProvider;
use App\Modules\Customers\CustomersServiceProvider;
use App\Modules\DamagedStock\DamagedStockServiceProvider;
use App\Modules\Expenses\ExpensesServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Inventory\InventoryServiceProvider;
use App\Modules\Online\OnlineServiceProvider;
use App\Modules\Organization\OrganizationServiceProvider;
use App\Modules\Purchasing\PurchasingServiceProvider;
use App\Modules\Returns\ReturnsServiceProvider;
use App\Modules\Sales\SalesServiceProvider;
use App\Modules\StockCount\StockCountServiceProvider;
use App\Modules\Transfers\TransfersServiceProvider;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Register module service providers
        $this->registerModules();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->pinGeneratedUrlsToAppUrl();
    }

    /**
     * Every generated URL (assets, routes, Livewire's update endpoint) follows
     * APP_URL — never whatever `Host:` header the request happens to carry.
     *
     * Laravel 11 derives the URL root from the request (UrlGenerator::formatRoot
     * → $request->root()), so a forged Host header would otherwise be echoed
     * back into links, and a non-standard port would be lost because nginx
     * passes HTTP_HOST as "$host" without the port. Pinning also makes the
     * scheme deterministic (https when APP_URL is https), independent of how a
     * proxy reports it.
     */
    protected function pinGeneratedUrlsToAppUrl(): void
    {
        $url = config('app.url');

        if (! is_string($url) || $url === '') {
            return;
        }

        URL::forceRootUrl(rtrim($url, '/'));

        if (str_starts_with($url, 'https://')) {
            URL::forceScheme('https');
        }
    }

    /**
     * Register all module service providers.
     *
     * Modules are self-contained domain packages. Each module has its own
     * ServiceProvider that registers its routes, migrations, views, and services.
     *
     * Module order matters for dependency resolution:
     * - Foundation modules (Identity, Organization) load first
     * - Business modules (Catalog, Inventory, Sales, etc.) load after
     */
    protected function registerModules(): void
    {
        $modules = [
            // Foundation modules
            IdentityServiceProvider::class,
            OrganizationServiceProvider::class,
            AuditServiceProvider::class,
            CatalogServiceProvider::class,
            InventoryServiceProvider::class,

            // Business modules
            PurchasingServiceProvider::class,
            CustomersServiceProvider::class,
            SalesServiceProvider::class,
            TransfersServiceProvider::class,
            OnlineServiceProvider::class,
            CourierServiceProvider::class,
            ReturnsServiceProvider::class,        // Session 5.1 — the Phase 5 module slot (anchor 11)
            DamagedStockServiceProvider::class,   // Session 5.1 — the Phase 5 module slot (anchor 11)
            StockCountServiceProvider::class,    // Session 7.1 — the Phase 7 module slot (anchor 11) is LIVE
            CashServiceProvider::class,      // Session 6.1 — the Phase 6 module slot (anchor 15) is LIVE
            ExpensesServiceProvider::class,  // Session 6.1 — the Phase 6 module slot (anchor 15) is LIVE
            // \App\Modules\SupplierPayments\SupplierPaymentsServiceProvider::class,
            //   ^ stays PARKED by decision: supplier payments live in the
            //    Purchasing module (the token's own module — docs/23 §3.7
            //    decision 2); the WF-23 service + screens join Purchasing
            //    in 6.6/6.8, not a third module skeleton.
            // \App\Modules\Reporting\ReportingServiceProvider::class,
            // \App\Modules\Audit\AuditServiceProvider::class,
            // \App\Modules\Notifications\NotificationsServiceProvider::class,
            // \App\Modules\SystemSettings\SystemSettingsServiceProvider::class,
        ];

        foreach ($modules as $provider) {
            $this->app->register($provider);
        }
    }
}
