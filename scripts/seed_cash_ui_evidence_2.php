<?php

/**
 * Session 6.8 — browser-evidence fixtures for the expense / supplier-payment
 * / payment-method surfaces (the scope-G/H pattern, continuing
 * seed_cash_ui_evidence.php): known users + a realistic money state through
 * the REAL services. Run with the app env (APP_KEY + DB_* exported).
 */

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

use App\Modules\Catalog\Models\Product;
use App\Modules\Expenses\Services\ExpenseService;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Services\PurchasingService;
use App\Modules\Purchasing\Services\ReceivingService;
use App\Modules\Purchasing\Services\SupplierPaymentService;
use Illuminate\Contracts\Console\Kernel;

$admin = User::where('username', 'cashadmin')->firstOrFail();
$supervisor = User::where('username', 'cashsup')->firstOrFail();
$branch = Branch::where('code', 'B1')->first();

$expenses = app(ExpenseService::class);

// Two pending expenses (one with evidence) + one approved + one rejected.
$expenses->submit($supervisor->fresh(), $branch, 'Shop rent', 15000, now()->toDateString(), 'July shop rent — paid in cash');
$withEvidence = $expenses->submit($supervisor->fresh(), $branch, 'Repairs', 2400, now()->toDateString(), 'Fan + light repair', null);
$expenses->approve($expenses->submit($supervisor->fresh(), $branch, 'Electricity', 3200, now()->toDateString(), 'June bill'), $admin);
$expenses->reject($expenses->submit($supervisor->fresh(), $branch, 'Misc', 500, now()->toDateString(), 'Tea for the staff'), $admin, 'Personal purchase — not a branch expense');

// A supplier owed money, a confirmed payment, a flagged draft, a credit note.
$supplier = Supplier::factory()->create(['name' => 'Dhaka Fabrics Ltd', 'code' => 'SUP-DF']);
$product = Product::factory()->create();

$purchasing = app(PurchasingService::class);
$purchase = $purchasing->createPurchase([
    'supplier_id' => $supplier->id,
    'fiscal_year_id' => FiscalYear::active()->first()->id,
    'purchase_date' => now()->toDateString(),
    'items' => [['product_id' => $product->id, 'ordered_quantity' => 40, 'unit_cost' => 250]],
]);
$purchasing->confirmPurchase($purchase);
$purchase = $purchase->fresh('items');
app(ReceivingService::class)->receiveGoods($purchase, [$purchase->items->first()->id => 40], $admin);

$payments = app(SupplierPaymentService::class);
$confirmed = $payments->record($admin, $supplier->fresh(), $purchase->fresh(), 4000, 'bank_transfer', now()->toDateString(), 'BANK-7001', 'First installment')['payment'];
$payments->confirm($confirmed->fresh(), $admin);
$flagged = $payments->record($admin, $supplier->fresh(), $purchase->fresh(), 4000, 'cash', now()->toDateString(), null, 'Second installment — same day, same amount')['payment'];
$payments->record($admin, $supplier->fresh(), null, -1500, 'cash', now()->toDateString(), null, 'Defective stock returned');

echo "OK pending={$withEvidence->id} supplier={$supplier->id} confirmed={$confirmed->id} flagged={$flagged->id}\n";
