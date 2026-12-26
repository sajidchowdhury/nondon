<?php

/*

|--------------------------------------------------------------------------
| Session 6.8 — Supplier-payment UI (WF-23 screens): matrices, flows, the
| docs/05 §4.1 supplier wall
|--------------------------------------------------------------------------
|
| docs/23 §Session 6.8 deliverable 2 + the acceptance criteria:
|
|  - ROUTES: the new-payment form, the payment page AND the extended supplier
|    view are the admin's alone — 403 for every other role (incl. the online
|    supervisor and the salesperson); the 403 bodies leak NO supplier field.
|  - FLOWS: the create form shows the live outstanding + the received
|    purchases with their accrued cost; recording flags a same-day duplicate
|    (the banner) and never blocks; the credit-note form records a negative
|    payment with the damage-report linkage; the payment page CONFIRMS (the
|    debit preview values, the success copy direction-exact) and REVERSES
|    (reason mandatory → the counter-row; the credit note reverses with no
|    cash row); the money trail lists the ledger rows.
|  - SENSITIVE-DATA SWEEP (the 5.9 pattern): a poisoned supplier name and a
|    purchase cost never appear in any non-admin-reachable response.
|
| Helpers are spui-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Catalog\Models\Product;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Purchasing\Http\Livewire\Payments\SupplierPaymentCreate;
use App\Modules\Purchasing\Http\Livewire\Payments\SupplierPaymentView;
use App\Modules\Purchasing\Http\Livewire\Suppliers\SupplierView;
use App\Modules\Purchasing\Models\Purchase;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Services\PurchasingService;
use App\Modules\Purchasing\Services\ReceivingService;
use App\Modules\Purchasing\Services\SupplierPaymentService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\View\Compilers\BladeCompiler;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    $this->admin = adminUser();
    $this->b1 = Branch::where('code', 'B1')->first();
});

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

function spuiStatus(callable $actorFactory, string $route, array $params = []): int
{
    auth()->login($actorFactory());
    $status = test()->get(route($route, $params))->status();
    auth()->logout();

    return $status;
}

/** A supplier owed money through the REAL chain: a confirmed purchase, goods received (the accrual). */
function spuiOwedSupplier(string $name = 'Dhaka Fabrics Ltd', float $unitCost = 250, int $qty = 20): array
{
    $admin = adminUser();
    auth()->login($admin);

    $supplier = Supplier::factory()->create(['name' => $name]);
    $product = Product::factory()->create();

    $purchasing = app(PurchasingService::class);
    $purchase = $purchasing->createPurchase([
        'supplier_id' => $supplier->id,
        'fiscal_year_id' => FiscalYear::active()->first()->id,
        'purchase_date' => now()->toDateString(),
        'items' => [['product_id' => $product->id, 'ordered_quantity' => $qty, 'unit_cost' => $unitCost]],
    ]);
    $purchasing->confirmPurchase($purchase);

    $purchase = $purchase->fresh('items');
    app(ReceivingService::class)->receiveGoods($purchase, [$purchase->items->first()->id => $qty], $admin);

    auth()->logout();

    return [$supplier->fresh(), $purchase->fresh('items')];
}

/** A supplier-return damage report (the credit-note linkage). */
function spuiReturnReport(): DamageReport
{
    $branch = Branch::where('code', 'B1')->first();
    $product = Product::factory()->create();
    $garment = Garment::factory()->available()->atBranch($branch)->forProduct($product)->create();

    return DamageReport::create([
        'report_number' => 'DMG-SPUI-'.uniqid(),
        'garment_id' => $garment->id,
        'branch_id' => $branch->id,
        'reported_by' => adminUser()->id,
        'reported_at' => now(),
        'damage_description' => 'Torn seam — return fixture',
        'disposition' => DamageReport::DISPOSITION_RETURN_TO_SUPPLIER,
        'status' => 'pending',
    ]);
}

function spuiDraft(Supplier $supplier, float $amount, ?Purchase $purchase = null): SupplierPayment
{
    return app(SupplierPaymentService::class)->record(adminUser(), $supplier, $purchase, $amount, 'bank_transfer', now()->toDateString(), 'TRX-SPUI-'.uniqid())['payment'];
}

/*
|--------------------------------------------------------------------------
| Routes — the docs/05 §4.1 wall
|--------------------------------------------------------------------------
*/

describe('the supplier surfaces are the admin\'s alone (docs/05 §4.1)', function () {
    it('the new-payment form, the payment page and the supplier view are 403 for every non-admin — with no supplier field in the body', function () {
        [$supplier, $purchase] = spuiOwedSupplier('POISON-SUPPLIER-NAME-XYZ');
        $payment = spuiDraft($supplier, 1000, $purchase);

        $routes = [
            'supplier-payments.create' => ['supplier' => $supplier->id],
            'supplier-payments.show' => ['payment' => $payment->id],
            'suppliers.show' => ['supplier' => $supplier->id],
        ];

        $refused = [
            'branch supervisor' => fn () => supervisor(test()->b1),
            'salesperson' => fn () => salesperson(test()->b1),
            'online supervisor' => fn () => onlineSupervisor(),
            'online team' => fn () => onlineTeamMember(),
        ];

        foreach ($routes as $route => $params) {
            expect(spuiStatus(fn () => adminUser(), $route, $params))->toBe(200, "{$route} as admin");

            foreach ($refused as $role => $factory) {
                auth()->login($factory());
                $response = test()->get(route($route, $params));

                expect($response->status())->toBe(403, "{$route} as {$role}")
                    ->and($response->getContent())->not->toContain('POISON-SUPPLIER-NAME-XYZ', "{$route} as {$role} leaked the supplier name")
                    ->not->toContain('5,000.00', "{$route} as {$role} leaked the outstanding")
                    ->not->toContain('POISON-SUPPLIER');
                auth()->logout();
            }
        }
    });
});

/*
|--------------------------------------------------------------------------
| Flows
|--------------------------------------------------------------------------
*/

describe('the supplier-payment screens walk the real service path', function () {
    it('CREATE shows the live outstanding + the received purchase with its accrued cost; recording flags a same-day duplicate and never blocks', function () {
        [$supplier, $purchase] = spuiOwedSupplier(); // owed 5,000

        $first = spuiDraft($supplier, 2000);
        app(SupplierPaymentService::class)->confirm($first->fresh(), $this->admin);

        auth()->login($this->admin);

        Livewire::test(SupplierPaymentCreate::class, ['supplier' => $supplier->fresh()])
            ->assertSet('outstanding', 3000.0)
            ->assertSet('creditNote', false)
            ->assertSee(number_format($purchase->accruedCost(), 2), false)
            ->set('amount', '2000')
            ->set('referenceNumber', 'BANK-2')
            ->call('recordPayment')
            ->assertRedirect(route('supplier-payments.show', SupplierPayment::where('needs_review', true)->first()));

        $flagged = SupplierPayment::where('needs_review', true)->first();

        expect($flagged)->not->toBeNull()
            ->and($flagged->status)->toBe(SupplierPayment::STATUS_DRAFT, 'FLAGGED, not blocked');

        // The flag renders on the payment page as the banner.
        Livewire::test(SupplierPaymentView::class, ['payment' => $flagged->fresh()])
            ->assertSee('Possible duplicate');
    });

    it('the CREDIT NOTE form records a negative payment with the damage-report linkage; confirming reduces what we owe with NO cash row', function () {
        [$supplier] = spuiOwedSupplier(); // owed 5,000
        $report = spuiReturnReport();

        auth()->login($this->admin);

        Livewire::withQueryParams(['credit' => 1])
            ->test(SupplierPaymentCreate::class, ['supplier' => $supplier->fresh()])
            ->assertSet('creditNote', true)
            ->assertSee('New Credit Note')
            ->assertSee('no cash moves')
            ->set('amount', '300')
            ->set('damageReportId', $report->id)
            ->set('notes', 'Defective stock returned')
            ->call('recordPayment')
            ->assertRedirect(route('supplier-payments.show', SupplierPayment::first()));

        $credit = SupplierPayment::first();

        expect((float) $credit->amount)->toBe(-300.0, 'the magnitude typed, the sign is the instrument\'s')
            ->and($credit->damage_report_id)->toBe($report->id)
            ->and($credit->needs_review)->toBeFalse();

        $cashBefore = CashTransaction::count();

        Livewire::test(SupplierPaymentView::class, ['payment' => $credit->fresh()])
            ->assertSee('Credit Note')
            ->assertSee('REVERSES the owed balance')
            ->call('confirmPayment');

        $credit->refresh();

        expect($credit->status)->toBe(SupplierPayment::STATUS_CONFIRMED)
            ->and(CashTransaction::count())->toBe($cashBefore, 'NO cash row for a credit note')
            ->and((float) $supplier->fresh()->outstanding_balance)->toBe(4700.0, 'what we owe went DOWN by 300');
    });

    it('the payment page CONFIRMS with the debit preview and the exact success copy; the money trail lists the row', function () {
        [$supplier, $purchase] = spuiOwedSupplier(); // owed 5,000
        $draft = spuiDraft($supplier, 2000, $purchase);

        auth()->login($this->admin);

        Livewire::test(SupplierPaymentView::class, ['payment' => $draft->fresh()])
            ->assertViewHas('isDraft', true)
            ->assertSee('Leaves the Main Branch drawer')
            ->assertSee('3,000.00', false)
            ->assertSee('REDUCES what we owe')
            ->call('confirmPayment')
            ->assertSet('errorMessage', null);

        $draft->refresh();

        expect($draft->status)->toBe(SupplierPayment::STATUS_CONFIRMED)
            ->and(CashTransaction::where('transaction_type', 'supplier_payment')->count())->toBe(1)
            ->and((float) $supplier->fresh()->outstanding_balance)->toBe(3000.0);

        $row = CashTransaction::where('transaction_type', 'supplier_payment')->first();

        Livewire::test(SupplierPaymentView::class, ['payment' => $draft->fresh()])
            ->assertViewHas('ledgerRows', fn ($rows) => $rows->count() === 1 && (int) $rows->first()->id === (int) $row->id)
            ->assertSee('Ledger rows for this payment');
    });

    it('REVERSE needs a reason; a payment reverses with the counter-row and the outstanding restored; a credit note reverses with no cash', function () {
        [$supplier] = spuiOwedSupplier(); // owed 5,000
        $payment = spuiDraft($supplier, 2000);
        app(SupplierPaymentService::class)->confirm($payment->fresh(), $this->admin);

        auth()->login($this->admin);

        Livewire::test(SupplierPaymentView::class, ['payment' => $payment->fresh()])
            ->assertViewHas('isConfirmed', true)
            ->assertSee('Outstanding after reversal')
            ->call('reversePayment')
            ->assertHasErrors(['reversalReason'])
            ->set('reversalReason', 'Paid the wrong supplier')
            ->call('reversePayment');

        $payment->refresh();

        expect($payment->status)->toBe(SupplierPayment::STATUS_REVERSED)
            ->and($payment->reversal_reason)->toBe('Paid the wrong supplier')
            ->and(CashTransaction::where('transaction_type', 'supplier_payment')->count())->toBe(2, 'the debit + its counter-row')
            ->and(CashTransaction::where('transaction_type', 'supplier_payment')->orderBy('id')->get()->pluck('amount')->map(fn ($a) => (float) $a)->all())->toBe([-2000.0, 2000.0])
            ->and((float) $supplier->fresh()->outstanding_balance)->toBe(5000.0);

        $credit = spuiDraft($supplier, -300);
        app(SupplierPaymentService::class)->confirm($credit->fresh(), $this->admin);

        $cashBefore = CashTransaction::count();

        Livewire::test(SupplierPaymentView::class, ['payment' => $credit->fresh()])
            ->set('reversalReason', 'Return cancelled')
            ->call('reversePayment');

        expect($credit->fresh()->status)->toBe(SupplierPayment::STATUS_REVERSED)
            ->and(CashTransaction::count())->toBe($cashBefore, 'a credit note has no cash leg to reverse')
            ->and((float) $supplier->fresh()->outstanding_balance)->toBe(5000.0);
    });

    it('the SUPPLIER VIEW shows the live outstanding, the payment history and the received purchases with their cost — and links the two new forms', function () {
        [$supplier, $purchase] = spuiOwedSupplier();
        $payment = spuiDraft($supplier, 1000);

        auth()->login($this->admin);

        Livewire::test(SupplierView::class, ['supplier' => $supplier->fresh()])
            ->assertSee('Outstanding — what we owe')
            ->assertSee('5,000.00', false)
            ->assertSee($payment->payment_number)
            ->assertSee($purchase->purchase_number)
            ->assertSee(route('supplier-payments.create', $supplier))
            ->assertSee(route('supplier-payments.create', ['supplier' => $supplier, 'credit' => 1]))
            ->assertSee('Received purchases')
            ->assertDontSee('will appear here once the Purchase module is built', 'the Phase 2 placeholder is gone');
    });
});

/*
|--------------------------------------------------------------------------
| Structural checks
|--------------------------------------------------------------------------
*/

describe('structural checks — kit + hygiene + compile', function () {
    it('every x-ui component resolves; directives balance; no off-brand / onclick / wire:confirm; every view compiles', function () {
        $kit = [];

        foreach (glob(resource_path('views/components/ui/*.blade.php')) as $file) {
            $kit[] = basename($file, '.blade.php');
        }

        foreach (glob(resource_path('views/components/ui/*/*.blade.php')) as $file) {
            $kit[] = basename(dirname($file)).'.'.basename($file, '.blade.php');
        }

        $compiler = new BladeCompiler(app('files'), storage_path('framework/views'));
        $views = array_merge(glob(resource_path('views/livewire/purchasing/payments/*.blade.php')), [resource_path('views/livewire/purchasing/suppliers/view.blade.php')]);

        foreach ($views as $view) {
            $source = file_get_contents($view);

            preg_match_all('/<x-ui\.([a-z.-]+)/', $source, $matches);

            foreach ($matches[1] as $used) {
                expect(in_array($used, $kit, true))->toBeTrue(basename($view).' uses x-ui.'.$used);
            }

            foreach (['@if' => '@endif', '@foreach' => '@endforeach', '@forelse' => '@endforelse', '@php' => '@endphp', '@can' => '@endcan'] as $open => $close) {
                expect(substr_count($source, $open))->toBe(substr_count($source, $close), basename($view)." {$open}/{$close}");
            }

            expect(preg_match('/(indigo|blue|purple|teal|orange|slate|green|yellow)-[0-9]/', $source))->toBe(0, basename($view).' off-brand')
                ->and(preg_match('/\bonclick\s*=/', $source))->toBe(0)
                ->and(str_contains($source, 'wire:confirm'))->toBeFalse();

            $tmp = tempnam(sys_get_temp_dir(), 'spui').'.php';
            file_put_contents($tmp, $compiler->compileString($source));
            exec('php -l '.escapeshellarg($tmp).' 2>&1', $out, $code);
            @unlink($tmp);
            expect($code)->toBe(0, basename($view).' compiles: '.trim(implode(' ', $out)));
        }
    });
});
