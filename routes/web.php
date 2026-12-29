<?php

use App\Http\Livewire\Guide\GuideChapter;
use App\Http\Livewire\Guide\GuideHome;
use App\Modules\Audit\Http\Livewire\AuditLogList;
use App\Modules\Audit\Http\Livewire\AuditLogView;
use App\Modules\Cash\Http\Livewire\Accounts\CashAccountBrowser;
use App\Modules\Cash\Http\Livewire\Accounts\CashLedgerView;
use App\Modules\Cash\Http\Livewire\Closings\CashClosingCreate;
use App\Modules\Cash\Http\Livewire\Closings\CashClosingList;
use App\Modules\Cash\Http\Livewire\Closings\CashClosingView;
use App\Modules\Cash\Http\Livewire\Discrepancies\CashClosingResolve;
use App\Modules\Cash\Http\Livewire\Discrepancies\CashDiscrepancyQueue;
use App\Modules\Cash\Http\Livewire\Discrepancies\CashHandoverResolve;
use App\Modules\Cash\Http\Livewire\Handovers\CashHandoverCreate;
use App\Modules\Cash\Http\Livewire\Handovers\CashHandoverList;
use App\Modules\Cash\Http\Livewire\Handovers\CashHandoverView;
use App\Modules\Catalog\Http\Controllers\ProductSearchController;
use App\Modules\Catalog\Http\Controllers\ProductTemplateController;
use App\Modules\Catalog\Http\Livewire\Products\ProductCreate;
use App\Modules\Catalog\Http\Livewire\Products\ProductEdit;
use App\Modules\Catalog\Http\Livewire\Products\ProductImageUpload;
use App\Modules\Catalog\Http\Livewire\Products\ProductImport;
use App\Modules\Catalog\Http\Livewire\Products\ProductList;
use App\Modules\Catalog\Http\Livewire\Products\ProductView;
use App\Modules\Catalog\Models\Product;
use App\Modules\Courier\Http\Livewire\Settlements\CourierSettlementCreate;
use App\Modules\Courier\Http\Livewire\Settlements\CourierSettlementList;
use App\Modules\Courier\Http\Livewire\Settlements\CourierSettlementView;
use App\Modules\Customers\Http\Livewire\Customers\CustomerCreate;
use App\Modules\Customers\Http\Livewire\Customers\CustomerEdit;
use App\Modules\Customers\Http\Livewire\Customers\CustomerList;
use App\Modules\Customers\Http\Livewire\Customers\CustomerMerge;
use App\Modules\Customers\Http\Livewire\Customers\CustomerView;
use App\Modules\DamagedStock\Http\Controllers\DamageReportController;
use App\Modules\DamagedStock\Http\Livewire\DamagedStockBrowser;
use App\Modules\DamagedStock\Http\Livewire\DamageReportCreate;
use App\Modules\DamagedStock\Http\Livewire\DamageReportList;
use App\Modules\DamagedStock\Http\Livewire\DamageReportView;
use App\Modules\DamagedStock\Http\Livewire\DispositionConsole;
use App\Modules\DamagedStock\Http\Livewire\InspectionBoard;
use App\Modules\Expenses\Http\Controllers\ExpenseEvidenceController;
use App\Modules\Expenses\Http\Livewire\ExpenseCreate;
use App\Modules\Expenses\Http\Livewire\ExpenseList;
use App\Modules\Expenses\Http\Livewire\ExpenseView;
use App\Modules\Identity\Http\Livewire\Auth\Dashboard;
use App\Modules\Identity\Http\Livewire\Auth\Login;
use App\Modules\Identity\Http\Livewire\Auth\RoleSwitcher;
use App\Modules\Identity\Http\Livewire\Password\ForcePasswordChange;
use App\Modules\Identity\Http\Livewire\Password\PasswordChange;
use App\Modules\Identity\Http\Livewire\Roles\PermissionMatrix;
use App\Modules\Identity\Http\Livewire\Users\UserCreate;
use App\Modules\Identity\Http\Livewire\Users\UserEdit;
use App\Modules\Identity\Http\Livewire\Users\UserList;
use App\Modules\Identity\Http\Livewire\Users\UserView;
use App\Modules\Identity\Services\AuthService;
use App\Modules\Inventory\Http\Livewire\Garments\GarmentList;
use App\Modules\Inventory\Http\Livewire\Garments\GarmentLookup;
use App\Modules\Inventory\Http\Livewire\Garments\GarmentView;
use App\Modules\Inventory\Http\Livewire\Stock\CrossBranchStockBrowser;
use App\Modules\Inventory\Http\Livewire\Stock\GarmentHistory;
use App\Modules\Inventory\Http\Livewire\Stock\ReservationBoard;
use App\Modules\Inventory\Http\Livewire\Stock\StockAvailability;
use App\Modules\Inventory\Http\Livewire\Stock\StockOverview;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Online\Http\Controllers\DispatchSlipController;
use App\Modules\Online\Http\Controllers\OnlineOrderController;
use App\Modules\Online\Http\Livewire\Orders\OnlineOrderCreate;
use App\Modules\Online\Http\Livewire\Orders\OnlineOrderList;
use App\Modules\Online\Http\Livewire\Orders\OnlineOrderView;
use App\Modules\Organization\Http\Livewire\Branches\BranchCreate;
use App\Modules\Organization\Http\Livewire\Branches\BranchEdit;
use App\Modules\Organization\Http\Livewire\Branches\BranchList;
use App\Modules\Organization\Http\Livewire\FiscalYears\FiscalYearCreate;
use App\Modules\Organization\Http\Livewire\FiscalYears\FiscalYearList;
use App\Modules\Organization\Http\Livewire\FiscalYears\FiscalYearView;
use App\Modules\Organization\Models\Branch;
use App\Modules\Purchasing\Http\Controllers\LabelPrintSheetController;
use App\Modules\Purchasing\Http\Livewire\Labels\PrintLabels;
use App\Modules\Purchasing\Http\Livewire\Payments\SupplierPaymentCreate;
use App\Modules\Purchasing\Http\Livewire\Payments\SupplierPaymentView;
use App\Modules\Purchasing\Http\Livewire\Purchases\PurchaseCreate;
use App\Modules\Purchasing\Http\Livewire\Purchases\PurchaseEdit;
use App\Modules\Purchasing\Http\Livewire\Purchases\PurchaseList;
use App\Modules\Purchasing\Http\Livewire\Purchases\PurchaseView;
use App\Modules\Purchasing\Http\Livewire\Receiving\GoodsReceiptList;
use App\Modules\Purchasing\Http\Livewire\Receiving\GoodsReceiptView;
use App\Modules\Purchasing\Http\Livewire\Receiving\ReceiveGoods;
use App\Modules\Purchasing\Http\Livewire\Settings\PrinterSettings;
use App\Modules\Purchasing\Http\Livewire\Suppliers\SupplierCreate;
use App\Modules\Purchasing\Http\Livewire\Suppliers\SupplierEdit;
use App\Modules\Purchasing\Http\Livewire\Suppliers\SupplierList;
use App\Modules\Purchasing\Http\Livewire\Suppliers\SupplierView;
use App\Modules\Returns\Http\Controllers\ReturnController;
use App\Modules\Returns\Http\Controllers\ReturnReceiptController;
use App\Modules\Returns\Http\Livewire\OnlineReturnInitiate;
use App\Modules\Returns\Http\Livewire\OnlineReturnList;
use App\Modules\Returns\Http\Livewire\OnlineReturnView;
use App\Modules\Returns\Http\Livewire\ReturnInitiate;
use App\Modules\Returns\Http\Livewire\ReturnList;
use App\Modules\Returns\Http\Livewire\ReturnView;
use App\Modules\Sales\Http\Controllers\PosSearchController;
use App\Modules\Sales\Http\Controllers\ReceiptPrintController;
use App\Modules\Sales\Http\Livewire\POS\PointOfSale;
use App\Modules\Sales\Http\Livewire\POS\PrintReceipt;
use App\Modules\Sales\Http\Livewire\Settings\PaymentMethodManager;
use App\Modules\StockCount\Http\Livewire\StockApprovalQueue;
use App\Modules\StockCount\Http\Livewire\StockCountInitiate;
use App\Modules\StockCount\Http\Livewire\StockCountList;
use App\Modules\StockCount\Http\Livewire\StockCountReview;
use App\Modules\StockCount\Http\Livewire\StockCountSheet;
use App\Modules\Transfers\Http\Livewire\Transfers\TransferCreate;
use App\Modules\Transfers\Http\Livewire\Transfers\TransferDiscrepancyQueue;
use App\Modules\Transfers\Http\Livewire\Transfers\TransferList;
use App\Modules\Transfers\Http\Livewire\Transfers\TransferReceive;
use App\Modules\Transfers\Http\Livewire\Transfers\TransferView;
use App\Modules\Transfers\Models\TransferRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| All web routes for the Nondon ERP application.
| The primary interface is Livewire + Blade (server-rendered).
|
*/

// Authentication routes
Route::middleware('guest')->group(function () {
    Route::get('/login', Login::class)->name('login');

    // Traditional POST login endpoint (mirrors the Livewire Login component logic).
    // Used by HTTP-level feature tests and any non-Livewire clients. The actual
    // business logic lives in AuthService::login().
    Route::post('/login', function (Request $request, AuthService $authService) {
        $request->validate([
            'username' => ['required', 'string', 'min:3', 'max:100'],
            'password' => ['required', 'string', 'min:8'],
        ]);

        try {
            $user = $authService->login(
                username: $request->input('username'),
                password: $request->input('password'),
                remember: $request->boolean('remember'),
            );

            if ($user->force_password_change) {
                return redirect()->route('password.force-change');
            }

            if ($user->roles->count() > 1 && ! $user->active_role_id) {
                return redirect()->route('role.select');
            }

            return redirect()->route('dashboard');
        } catch (ValidationException $e) {
            throw $e;
        } catch (Exception $e) {
            throw ValidationException::withMessages([
                'username' => __('An error occurred during login. Please try again.'),
            ]);
        }
    });
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', function () {
        app(AuthService::class)->logout();

        return redirect()->route('login');
    })->name('logout');

    Route::get('/dashboard', Dashboard::class)->name('dashboard');

    // The Shop Guide (2026-12-29): the owner's in-app documentation of the
    // whole workflow — plain words and diagrams, a normal non-tech person is
    // the reader. The Main Branch Admin's alone (Gate::view-guide — their
    // words: "only main branch admin can see this from dashboard"). Static
    // paths beside the dashboard; {slug} is its own prefix, no sibling
    // binding ambiguity.
    Route::get('/guide', GuideHome::class)->name('guide.index');
    Route::get('/guide/{slug}', GuideChapter::class)->name('guide.show');

    // POS interface (Session 3.3)
    Route::get('/pos', PointOfSale::class)->name('pos.index');

    // The POS typeahead feed (owner report 2026-12-29): sellable stock at the
    // cashier's branch grouped by product × size — ONE row per dress and size
    // with the piece count, plus the exact piece for a full tag code/serial.
    // A JSON read from Alpine (debounce + AbortController) so a search never
    // re-renders the whole POS; the same create-SaleInvoice gate as the POS.
    // Static path: registered beside /pos, no {param} sibling.
    Route::get('/pos/search', PosSearchController::class)->name('pos.search');

    // Receipt printing (Session 3.5)
    Route::get('/pos/receipts/{invoice}', ReceiptPrintController::class)->name('sales.receipts.print');
    Route::get('/pos/print-receipt/{invoiceId}', PrintReceipt::class)->name('pos.print-receipt');

    // Role switching (for multi-role users)
    Route::get('/role/select', RoleSwitcher::class)->name('role.select');

    // User Management routes (Session 1.1)
    Route::prefix('users')->name('users.')->group(function () {
        Route::get('/', UserList::class)->name('index');
        Route::get('/create', UserCreate::class)->name('create');
        Route::get('/{user}/edit', UserEdit::class)->name('edit');
        Route::get('/{user}', UserView::class)->name('show');
    });

    // Role & Permission Management routes (Session 1.2)
    Route::get('/roles/matrix', PermissionMatrix::class)->name('roles.matrix');

    // Password Management routes (Session 1.3)
    Route::get('/password/change', PasswordChange::class)->name('password.change');
    Route::get('/password/force-change', ForcePasswordChange::class)->name('password.force-change');

    // Branch Management routes (Session 1.5)
    Route::prefix('branches')->name('branches.')->group(function () {
        Route::get('/', BranchList::class)->name('index');
        Route::get('/create', BranchCreate::class)->name('create');
        Route::get('/{branch}/edit', BranchEdit::class)->name('edit');
        Route::get('/{branch}', BranchEdit::class)->name('show');
    });

    // Fiscal Year Management routes (Session 1.6)
    Route::prefix('fiscal-years')->name('fiscal-years.')->group(function () {
        Route::get('/', FiscalYearList::class)->name('index');
        Route::get('/create', FiscalYearCreate::class)->name('create');
        Route::get('/{fiscalYear}', FiscalYearView::class)->name('show');
    });

    // Product Management routes (Session 1.7)
    Route::prefix('products')->name('products.')->group(function () {
        Route::get('/', ProductList::class)->name('index');
        Route::get('/create', ProductCreate::class)->name('create');

        // Bulk setup (owner request, 2026-12-28): the workbook import surface,
        // its template download and the bulk image upload. Fixed paths MUST be
        // registered before the {product} wildcard routes below.
        Route::get('/import', ProductImport::class)->name('import');
        Route::get('/import-template', ProductTemplateController::class)->name('import.template');
        Route::get('/images', ProductImageUpload::class)->name('images');

        // The searchable picker feed (owner request, 2026-12-28): a fast JSON
        // search for the purchase/transfer entry screens — a typed query
        // returns a handful of catalog identity rows, never the 1000-product
        // <select> the entry screens used to carry. Fixed path before the
        // {product} wildcard below.
        Route::get('/search', ProductSearchController::class)->name('search');

        Route::get('/{product}/edit', ProductEdit::class)->name('edit');
        Route::get('/{product}', ProductView::class)->name('show');
    });

    // Garment routes (Session 1.9)
    Route::prefix('garments')->name('garments.')->group(function () {
        Route::get('/', GarmentList::class)->name('index');
        Route::get('/lookup', GarmentLookup::class)->name('lookup');
        Route::get('/{garment}/history', GarmentHistory::class)->name('history');
        Route::get('/{garment}', GarmentView::class)->name('show');
    });

    // Stock visibility routes (Session 1.11 + 3.9)
    Route::prefix('stock')->name('stock.')->group(function () {
        Route::get('/', StockAvailability::class)->name('availability');
        Route::get('/overview', StockOverview::class)->name('overview');
        Route::get('/reservations', ReservationBoard::class)->name('reservations');
        Route::get('/cross-branch', CrossBranchStockBrowser::class)->name('cross-branch');
    });

    // Audit Log routes (Session 1.12)
    Route::prefix('audit')->name('audit.')->group(function () {
        Route::get('/', AuditLogList::class)->name('index');
        Route::get('/{log}', AuditLogView::class)->name('show');
    });

    // Supplier Management routes (Session 2.1)
    Route::prefix('suppliers')->name('suppliers.')->group(function () {
        Route::get('/', SupplierList::class)->name('index');
        Route::get('/create', SupplierCreate::class)->name('create');
        Route::get('/{supplier}/edit', SupplierEdit::class)->name('edit');
        Route::get('/{supplier}', SupplierView::class)->name('show');
    });

    // Purchase Management routes (Session 2.3)
    Route::prefix('purchases')->name('purchases.')->group(function () {
        Route::get('/', PurchaseList::class)->name('index');
        Route::get('/create', PurchaseCreate::class)->name('create');
        Route::get('/{purchase}/edit', PurchaseEdit::class)->name('edit');
        Route::get('/{purchase}/receive', ReceiveGoods::class)->name('receive');
        Route::get('/{purchase}', PurchaseView::class)->name('show');
    });

    // Goods Receipt routes (Session 2.5)
    Route::prefix('goods-receipts')->name('goods-receipts.')->group(function () {
        Route::get('/', GoodsReceiptList::class)->name('index');
        Route::get('/{receipt}', GoodsReceiptView::class)->name('show');
    });

    // Label Printing routes (Session 2.7)
    Route::prefix('labels')->name('labels.')->group(function () {
        Route::get('/print', PrintLabels::class)->name('print');
        Route::get('/print-sheet', LabelPrintSheetController::class)->name('print-sheet');
    });

    // Printer Settings route (Session 2.7)
    Route::get('/settings/printers', PrinterSettings::class)->name('settings.printers');

    // Payment-method management (Session 6.8 — docs/23 §3.7 decision 14): the
    // admin-only POS payment catalog — edit + deactivate only, the last
    // active cash method guarded; gated by PaymentMethodPolicy::manage
    // (system_settings.manage semantics).
    Route::get('/settings/payment-methods', PaymentMethodManager::class)->name('settings.payment-methods');
    // Customer Management routes (Session 3.1 + 3.10)
    Route::prefix('customers')->name('customers.')->group(function () {
        Route::get('/', CustomerList::class)->name('index');
        Route::get('/create', CustomerCreate::class)->name('create');
        Route::get('/merge', CustomerMerge::class)->name('merge');
        Route::get('/{customer}/edit', CustomerEdit::class)->name('edit');
        Route::get('/{customer}', CustomerView::class)->name('show');
    });

    // Online Order routes (Session 4.4 — the full management UI; the 4.1
    // JSON creation endpoint stays for non-Livewire clients)
    Route::prefix('online')->name('online.')->group(function () {
        Route::get('/orders', OnlineOrderList::class)->name('orders.index');
        Route::get('/orders/create', OnlineOrderCreate::class)->name('orders.create');
        Route::get('/orders/{order}', OnlineOrderView::class)->name('orders.show');

        // Courier dispatch slip (Session 4.6 deliverable 4 — WF-9 step 5):
        // printable 80mm + A4 via the Phase 3 print transport; view-gated
        // by the OnlineOrderPolicy inside the controller; post-dispatch
        // states only (the slip carries the courier fields recorded at
        // dispatch). Reprint allowed.
        Route::get('/orders/{order}/dispatch-slip', DispatchSlipController::class)->name('orders.slip');

        Route::post('/orders', [OnlineOrderController::class, 'store'])->name('orders.store');
    });

    // Courier settlement routes (Session 4.8 — WF-16 COD reconciliation).
    // Policy-gated: courier.settlement.reconcile — online_supervisor +
    // main_branch_admin ONLY (docs/17 §3.5 row "Courier settlement");
    // each Livewire component authorizes against CourierSettlementPolicy.
    Route::prefix('courier')->name('courier.')->group(function () {
        Route::get('/settlements', CourierSettlementList::class)->name('settlements.index');
        Route::get('/settlements/create', CourierSettlementCreate::class)->name('settlements.create');
        Route::get('/settlements/{settlement}', CourierSettlementView::class)->name('settlements.show');
    });

    // Returns routes (Sessions 5.5 + 5.7). The ONLINE surfaces (Session
    // 5.7 — WF-11 UI) are registered FIRST, before the parameterized
    // physical show route: /returns/online and /returns/online/{return}
    // must resolve to the online components, never into the physical
    // {return} binding ("online" would otherwise be consumed as a return
    // id and 404). Policy-gated: every Livewire page authorizes against
    // ReturnPolicy in its render()/mount(); the OnlineReturnView binds its
    // return WITHOUT the branch global scope and re-checks viewData itself
    // (the Path B original-branch visibility lives in the policy — the
    // HasBranchScope binding would 404 every online return for the branch
    // that must refund it).
    Route::prefix('returns/online')->name('returns.online.')->group(function () {
        Route::get('/', OnlineReturnList::class)->name('index');
        Route::get('/new', OnlineReturnInitiate::class)->name('initiate');
        // The show route binds the return MANUALLY inside the component
        // (withoutBranchScope — the Path B original branch must reach it);
        // the param is returnId so the Livewire public property never
        // collides with the mount parameter.
        Route::get('/{returnId}', OnlineReturnView::class)->name('show');
    });

    Route::prefix('returns')->name('returns.')->group(function () {
        Route::get('/', ReturnList::class)->name('index');
        Route::get('/new', ReturnInitiate::class)->name('initiate');
        Route::get('/{return}', ReturnView::class)->name('show');

        // Return receipt printing (WF-10 step 6): printable 58mm/80mm/A4
        // via the Phase 3 print transport; view-gated by ReturnPolicy
        // inside the controller; COMPLETED returns only (the receipt
        // carries the refund method/reference recorded at completion).
        // Reprint allowed.
        Route::get('/{return}/receipt', ReturnReceiptController::class)->name('receipt');

        Route::post('/', [ReturnController::class, 'store'])->name('store');
    });

    // Damage-report routes (Session 5.2 — the WF-12 steps 1-3 core surface;
    // Session 5.3 adds the steps 4-6 surface). Policy-gated: POST is the
    // WF-12 reporting endpoint behind DamageReportPolicy::report
    // (damage.report — all five roles) wired to DamageService::reportDamage
    // — the immediate sale block (the 5.1 stub body was replaced in 5.2).
    // verify/route are the supervisor's signed hand-off behind
    // DamageReportPolicy::verify (damage.verify — supervisor + admin,
    // own-branch scope enforced in the service). inspect/disposition/
    // supplier-rejection are the admin-only steps 4-6 (damage.disposition —
    // DamageReportPolicy::inspect/dispose) wired to startInspection /
    // decideDisposition / recordSupplierRejection.
    //
    // Session 5.8 replaces the GET index JSON placeholder with the WF-12 UI
    // surfaces (full-page Livewire components — the 5.5/5.7 convention):
    // the report flow (create), the tracking list (index), the document
    // view (show), the Main-Branch inspection board (board), the admin
    // disposition console (console) and the blocked-garment browser
    // (browser). The POST endpoint surface (the 5.2/5.3 API) stays — its
    // permission matrix is pinned by the 5.2/5.3 route tests.
    Route::prefix('damage-reports')->name('damage-reports.')->group(function () {
        Route::get('/', DamageReportList::class)->name('index');
        Route::get('/new', DamageReportCreate::class)->name('create');
        Route::get('/inspection', InspectionBoard::class)->name('board');
        Route::get('/disposition', DispositionConsole::class)->name('console');
        Route::get('/browser', DamagedStockBrowser::class)->name('browser');
        Route::get('/{reportId}', DamageReportView::class)->name('show');

        Route::post('/', [DamageReportController::class, 'store'])->name('store');
        Route::post('/{report}/verify', [DamageReportController::class, 'verify'])->name('verify');
        Route::post('/{report}/route', [DamageReportController::class, 'routeToMain'])->name('route');
        Route::post('/{report}/inspect', [DamageReportController::class, 'inspect'])->name('inspect');
        Route::post('/{report}/disposition', [DamageReportController::class, 'dispose'])->name('disposition');
        Route::post('/{report}/supplier-rejection', [DamageReportController::class, 'supplierRejection'])->name('supplier-rejection');
    });

    // Transfer Management routes (Session 3.7)
    Route::prefix('transfers')->name('transfers.')->group(function () {
        // The WF-21 discrepancy queue (Session 7.8 deliverable 6 — the
        // disposition surface, decision 8): investigated by the receiving
        // branch's supervisor+, resolved by the admin, documentation-first.
        // TransferDiscrepancyPolicy gates inside the component. The STATIC
        // segment precedes the parameterized {transfer} sibling — the cash
        // discrepancies rule (no binding ambiguity).
        Route::get('/discrepancies', TransferDiscrepancyQueue::class)->name('discrepancies.index');

        Route::get('/', TransferList::class)->name('index');
        Route::get('/create', TransferCreate::class)->name('create');

        // The size-wise quantity picker feed (owner request, 2026-12-28):
        // products the SOURCE branch can actually send, with their size-wise
        // available stock. The create screen's Alpine picker queries it
        // directly — a 1000-product catalog stays instant. Fixed path before
        // the {transfer} wildcard below; gated like the create surface.
        Route::get('/product-search', function (Request $request) {
            abort_unless(auth()->user()?->can('create', TransferRequest::class), 403);

            $fromBranchId = (int) $request->query('from_branch_id', '0');
            $term = trim((string) $request->query('q', ''));

            if ($fromBranchId === 0 || $term === '') {
                return response()->json(['results' => []]);
            }

            $fromBranch = Branch::find($fromBranchId);

            if (! $fromBranch) {
                return response()->json(['results' => []]);
            }

            // Escape LIKE wildcards — a literal "%" is a literal "%".
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

            $products = Product::query()
                ->where(function ($query) use ($like) {
                    $query->where('name', 'ILIKE', $like)
                        ->orWhere('code', 'ILIKE', $like);
                })
                ->whereHas('garments', function ($query) use ($fromBranch) {
                    $query->available()->forBranch($fromBranch->id);
                })
                ->with('sizes:id,product_id,size_label,is_active')
                ->orderBy('code')
                ->limit(12)
                ->get(['id', 'code', 'name']);

            // One aggregate query: available pieces per product/size at the branch.
            $counts = Garment::query()
                ->available()
                ->forBranch($fromBranch->id)
                ->whereIn('product_id', $products->pluck('id'))
                ->selectRaw('product_id, product_size_id, COUNT(*) as cnt')
                ->groupBy('product_id', 'product_size_id')
                ->get();

            $countMap = [];
            foreach ($counts as $row) {
                $countMap[$row->product_id.'|'.($row->product_size_id ?? 0)] = (int) $row->cnt;
            }

            $results = $products->map(function (Product $product) use ($countMap) {
                $activeSizes = $product->sizes->where('is_active', true)->sortBy('id')->values();

                if ($activeSizes->isNotEmpty()) {
                    $sizes = $activeSizes->map(fn ($size) => [
                        'id' => $size->id,
                        'label' => $size->size_label,
                        'stock' => $countMap[$product->id.'|'.$size->id] ?? 0,
                    ])->values();
                } else {
                    // A product without sizes transfers as one sizeless line.
                    $sizes = [[
                        'id' => null,
                        'label' => null,
                        'stock' => $countMap[$product->id.'|0'] ?? 0,
                    ]];
                }

                return [
                    'id' => $product->id,
                    'code' => $product->code,
                    'name' => $product->name,
                    'total_stock' => collect($sizes)->sum('stock'),
                    'sizes' => $sizes,
                ];
            })->values();

            return response()->json(['results' => $results]);
        })->name('product-search');

        Route::get('/{transfer}', TransferView::class)->name('show');
        Route::get('/{transfer}/receive', TransferReceive::class)->name('receive');
        Route::get('/{transfer}/dispatch-note', function (TransferRequest $transfer) {
            abort_unless(auth()->user()?->can('view', $transfer), 403);
            $transfer->load(['fromBranch', 'toBranch', 'dispatchedBy', 'items.garment', 'items.product', 'items.productSize']);

            return view('transfers.dispatch-note', ['transfer' => $transfer]);
        })->name('dispatch-note');

        // The transfer challan (owner request, 2026-12-28): the invoice-style
        // delivery document the challan flow prints at dispatch — product,
        // size, qty, from → to, signature blocks. The from-branch person
        // prints and signs it for the delivery man; the receiving branch
        // signs the same copy and keeps it on file. Grouped qty rows (the
        // challan speaks in quantities, not barcodes).
        Route::get('/{transfer}/challan', function (TransferRequest $transfer) {
            abort_unless(auth()->user()?->can('view', $transfer), 403);
            $transfer->load(['fromBranch', 'toBranch', 'requestedBy', 'items.product', 'items.productSize']);

            $rows = $transfer->items
                ->groupBy(fn ($item) => $item->product_id.'|'.($item->product_size_id ?? ''))
                ->map(fn ($group) => [
                    'product' => $group->first()->product?->name ?? '',
                    'size' => $group->first()->productSize?->size_label,
                    'qty' => $group->count(),
                ])
                ->values()
                ->map(fn ($row, $i) => ['sl' => $i + 1] + $row);

            return view('transfers.challan', [
                'transfer' => $transfer,
                'rows' => $rows,
                'totalPieces' => $transfer->items->count(),
            ]);
        })->name('challan');
    });

    // Expense evidence download (Session 6.5 — WF-22 step 3): the PRIVATE-disk
    // file through an authorized controller — ExpensePolicy::view (submitter
    // own / admin / same-branch supervisor; everyone else 403). The file is
    // never web-reachable directly (no public symlink to storage/app/private).
    // Session 6.5's only route — the expense screens arrive in 6.8.
    // Expense screens (Session 6.8 — WF-22 UI): list + create (expense.submit
    // holders: supervisor / online supervisor / admin; branch-scoped data,
    // today-pinned for non-admins) + view with the admin's approve/reject
    // (expense.approve) — gated inside the components by ExpensePolicy.
    Route::prefix('expenses')->name('expenses.')->group(function () {
        Route::get('/', ExpenseList::class)->name('index');
        Route::get('/new', ExpenseCreate::class)->name('create');
        Route::get('/{expense}', ExpenseView::class)->name('show');
    });

    // Supplier payments (Session 6.8 — WF-23 UI): the new-payment / credit-
    // note form and the payment page with confirm + reversal. Admin-only by
    // SupplierPaymentPolicy (supplier.payment.record) + SupplierPolicy::view.
    Route::get('/suppliers/{supplier}/payments/new', SupplierPaymentCreate::class)->name('supplier-payments.create');
    Route::get('/supplier-payments/{payment}', SupplierPaymentView::class)->name('supplier-payments.show');

    // Stock control (Session 7.8 — the WF-17/18/19/20/21 UI on the
    // component kit). Policy-gated inside every component's render()/mount()
    // (StockCountPolicy / StockAdjustmentPolicy — the docs/25 §3.5 matrix:
    // the admin everything, the supervisor their branch, the online
    // supervisor the channel, the salesperson their counting sheets).
    // ZERO business logic in the components — every write goes through the
    // 7.2-7.6 services; typed refusals render verbatim (the one-open-count
    // refusal, the mandatory reasons, the missing warning). The static
    // segments (`new`, `approvals`) precede the parameterized `{count}` —
    // no binding ambiguity (the cash discrepancies note's rule).
    Route::prefix('stock-counts')->name('stock-counts.')->group(function () {
        Route::get('/', StockCountList::class)->name('index');
        Route::get('/new', StockCountInitiate::class)->name('create');
        Route::get('/approvals', StockApprovalQueue::class)->name('approvals');
        Route::get('/{count}', StockCountSheet::class)->name('show');
        Route::get('/{count}/review', StockCountReview::class)->name('review');
    });

    Route::get('/expenses/{expense}/evidence', ExpenseEvidenceController::class)->name('expenses.evidence');
    // Cash routes (Session 6.7 — the WF-13/WF-14/WF-15 surfaces on the
    // component kit). Policy-gated inside every component's render()/mount()
    // (CashHandoverPolicy / CashClosingPolicy / CashAccountPolicy — the
    // docs/23 §3.5 matrix: salesperson = own handovers + own balance;
    // supervisor = their branch's handovers, closings, accounts;
    // online supervisor = the online channel; admin = everything incl.
    // the discrepancy queue + the opening-balance action). ZERO business
    // logic in the components — every write goes through the 6.2–6.4
    // services; typed refusals render verbatim. The five-role route
    // matrices are pinned by tests/Feature/Cash/CashUiTest.php.
    Route::prefix('cash')->name('cash.')->group(function () {
        Route::prefix('handovers')->name('handovers.')->group(function () {
            Route::get('/', CashHandoverList::class)->name('index');
            Route::get('/new', CashHandoverCreate::class)->name('create');
            Route::get('/{handover}', CashHandoverView::class)->name('show');
        });

        Route::prefix('closings')->name('closings.')->group(function () {
            Route::get('/', CashClosingList::class)->name('index');
            Route::get('/new', CashClosingCreate::class)->name('create');
            Route::get('/{closing}', CashClosingView::class)->name('show');
        });

        // The admin's WF-15 queue + the two resolution screens. The static
        // segments (`closings/`, `handovers/`) precede any parameterized
        // sibling in this group — no binding ambiguity.
        Route::prefix('discrepancies')->name('discrepancies.')->group(function () {
            Route::get('/', CashDiscrepancyQueue::class)->name('index');
            Route::get('/closings/{closing}', CashClosingResolve::class)->name('closings.show');
            Route::get('/handovers/{handover}', CashHandoverResolve::class)->name('handovers.show');
        });

        Route::prefix('accounts')->name('accounts.')->group(function () {
            Route::get('/', CashAccountBrowser::class)->name('index');
            Route::get('/{account}', CashLedgerView::class)->name('ledger');
        });
    });
});
// Root redirect
Route::get('/', function () {
    if (auth()->check()) {
        return redirect()->route('dashboard');
    }

    return redirect()->route('login');
});
