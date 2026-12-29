<?php

namespace App\Providers;

use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashClosing;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Cash\Policies\CashAccountPolicy;
use App\Modules\Cash\Policies\CashClosingPolicy;
use App\Modules\Cash\Policies\CashHandoverPolicy;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductPrice;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Catalog\Policies\PricePolicy;
use App\Modules\Catalog\Policies\ProductPolicy;
use App\Modules\Catalog\Policies\ProductSizePolicy;
use App\Modules\Courier\Models\CourierSettlement;
use App\Modules\Courier\Policies\CourierSettlementPolicy;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Policies\CustomerPolicy;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\DamagedStock\Policies\DamageReportPolicy;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Models\ExpenseCategory;
use App\Modules\Expenses\Policies\ExpenseCategoryPolicy;
use App\Modules\Expenses\Policies\ExpensePolicy;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Policies\UserPolicy;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Policies\GarmentPolicy;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Policies\OnlineOrderPolicy;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Organization\Models\StockLocation;
use App\Modules\Organization\Policies\BranchPolicy;
use App\Modules\Organization\Policies\FiscalYearPolicy;
use App\Modules\Organization\Policies\StockLocationPolicy;
use App\Modules\Purchasing\Models\Purchase;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Policies\PurchasePolicy;
use App\Modules\Purchasing\Policies\SupplierPaymentPolicy;
use App\Modules\Purchasing\Policies\SupplierPolicy;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Returns\Policies\ReturnPolicy;
use App\Modules\Sales\Models\PaymentMethod;
use App\Modules\Sales\Models\SaleInvoice;
use App\Modules\Sales\Policies\PaymentMethodPolicy;
use App\Modules\Sales\Policies\SaleInvoicePolicy;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Policies\StockAdjustmentPolicy;
use App\Modules\StockCount\Policies\StockCountPolicy;
use App\Modules\Transfers\Models\TransferDiscrepancy;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Policies\TransferDiscrepancyPolicy;
use App\Modules\Transfers\Policies\TransferRequestPolicy;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Gate;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The model to policy mappings for the application.
     *
     * @var array<string, string>
     */
    protected $policies = [
        User::class => UserPolicy::class,
        Branch::class => BranchPolicy::class,
        StockLocation::class => StockLocationPolicy::class,
        FiscalYear::class => FiscalYearPolicy::class,
        Product::class => ProductPolicy::class,
        ProductSize::class => ProductSizePolicy::class,
        ProductPrice::class => PricePolicy::class,
        Garment::class => GarmentPolicy::class,
        Supplier::class => SupplierPolicy::class,
        Purchase::class => PurchasePolicy::class,
        Customer::class => CustomerPolicy::class,
        SaleInvoice::class => SaleInvoicePolicy::class,
        PaymentMethod::class => PaymentMethodPolicy::class,   // Session 6.8 — the payment-catalog settings surface (decision 14)
        TransferRequest::class => TransferRequestPolicy::class,
        OnlineOrder::class => OnlineOrderPolicy::class,
        CourierSettlement::class => CourierSettlementPolicy::class,
        SalesReturn::class => ReturnPolicy::class,
        DamageReport::class => DamageReportPolicy::class,
        CashAccount::class => CashAccountPolicy::class,       // Session 6.1 — the cash policy surface (docs/23 §3.5)
        CashHandover::class => CashHandoverPolicy::class,     // Session 6.1
        CashClosing::class => CashClosingPolicy::class,       // Session 6.1
        Expense::class => ExpensePolicy::class,               // Session 6.1
        ExpenseCategory::class => ExpenseCategoryPolicy::class, // expense heads, 2026-12-29
        SupplierPayment::class => SupplierPaymentPolicy::class, // Session 6.1 (Purchasing — decision 2)
        StockCount::class => StockCountPolicy::class,         // Session 7.1 — the stock-count policy surface (docs/25 §3.5)
        StockAdjustment::class => StockAdjustmentPolicy::class, // Session 7.1 — the adjustment/recovery/misplaced policy surface
        TransferDiscrepancy::class => TransferDiscrepancyPolicy::class, // Session 7.1 — the Phase 3 hand-off's resolution surface (decision 8)
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        $this->registerPolicies();

        // Gate: Determine if user can view purchase cost (admin only)
        Gate::define('view-purchase-cost', function ($user) {
            return $user->hasRole('main_branch_admin');
        });

        // Gate: Determine if user can view supplier information (admin only)
        Gate::define('view-supplier-info', function ($user) {
            return $user->hasRole('main_branch_admin');
        });

        // Gate: Determine if user can view all-branch historical reports (admin only)
        Gate::define('view-historical-reports', function ($user) {
            return $user->hasRole('main_branch_admin');
        });

        // Gate: Determine if user can view profit reports (admin only)
        Gate::define('view-profit-reports', function ($user) {
            return $user->hasRole('main_branch_admin');
        });

        // Gate: Determine if user can view goods receipts. Admins see all
        // receipts. Main-Branch receiving staff (branch supervisors assigned
        // to the Main Branch) can view receipts — the records of their own
        // receiving workflow (WF-2). Supplier identity and purchase cost are
        // still stripped from these views for non-admins (Security §4.3), so
        // access to the receipts list does not expose sensitive data.
        Gate::define('view-goods-receipts', function ($user) {
            if ($user->hasRole('main_branch_admin')) {
                return true;
            }

            return $user->hasRole('branch_supervisor')
                && $user->assignedBranch?->type === 'main';
        });

        // Gate: Determine if user can print garment labels (admin + receiving
        // staff). Mirrors PurchasePolicy::receive — label printing is part of
        // the goods receiving workflow (WF-2), so the same staff can print.
        Gate::define('print-labels', function ($user) {
            return $user->hasRole(['main_branch_admin', 'branch_supervisor']);
        });

        // Gate: Determine if user can manage printer/barcode settings
        // (admin only — equivalent to the system_settings.manage permission).
        Gate::define('manage-printer-settings', function ($user) {
            return $user->hasRole('main_branch_admin');
        });

        // Gate: The Shop Guide (2026-12-29) — the owner's in-app documentation
        // of the whole workflow, rendered as pages inside the app. The owner's
        // words: "only main branch admin can see this from dashboard". One
        // gate owns the sidebar item, the dashboard banner and both pages.
        Gate::define('view-guide', function ($user) {
            return $user->hasRole('main_branch_admin');
        });
    }
}
