<?php

namespace App\Modules\Cash;

use Illuminate\Support\ServiceProvider;

/**
 * The Cash module's service provider — LIVE as of Session 6.1 (the
 * AppServiceProvider slot parked since Phase 4's minimal-cash hand-off,
 * anchor 15 of docs/23 §3.8).
 *
 * Session 6.1 scope (docs/23 §Session 6.1): the module skeleton —
 * migrations (cash_accounts widening, cash_handovers, cash_closings),
 * the relocated CashAccount/CashTransaction models, CashLedgerService
 * (the ONE sanctioned ledger writer), the policies, and the domain
 * events. NO business flows and NO UI yet: 6.2 builds WF-13, 6.3 the
 * collection listener + WF-14, 6.4 WF-15, 6.7 the screens.
 *
 * ROUTES: the project convention is CENTRAL registration in
 * routes/web.php by Livewire class name (the Courier/Online/Returns
 * pattern) — no module-level route files. Session 6.1 adds no routes
 * (no screens exist); 6.7 registers the cash screens centrally in the
 * same commit that builds them.
 *
 * POLICIES: registered in AuthServiceProvider's policy map (the
 * CourierSettlementPolicy convention) — CashAccountPolicy,
 * CashHandoverPolicy, CashClosingPolicy.
 */
class CashServiceProvider extends ServiceProvider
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
    }
}
