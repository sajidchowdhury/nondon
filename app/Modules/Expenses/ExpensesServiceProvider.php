<?php

namespace App\Modules\Expenses;

use Illuminate\Support\ServiceProvider;

/**
 * The Expenses module's service provider — LIVE as of Session 6.1 (the
 * AppServiceProvider slot parked since Phase 1, anchor 15 of docs/23
 * §3.8).
 *
 * Session 6.1 scope (docs/23 §Session 6.1): the module skeleton — the
 * expenses migration + Expense model, the ExpensePolicy, and the domain
 * events (ExpenseSubmitted/Approved/Rejected). The WF-22 flow (numbering
 * service EXP offset 9000007, submission/approval, evidence upload) is
 * 6.5; the screens are 6.8.
 *
 * ROUTES: the project convention is CENTRAL registration in
 * routes/web.php (no module-level route files). Session 6.1 adds no
 * routes (no screens exist); 6.8 registers the expense screens centrally
 * in the same commit that builds them.
 *
 * POLICIES: registered in AuthServiceProvider's policy map —
 * ExpensePolicy.
 */
class ExpensesServiceProvider extends ServiceProvider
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
