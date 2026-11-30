<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\Inventory\Http\Livewire\Stock\CrossBranchStockBrowser;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Organization\Services\FiscalYearService;
use App\Modules\Sales\Exceptions\BelowMinimumPriceException;
use App\Modules\Sales\Exceptions\GarmentNotAvailableException;
use App\Modules\Sales\Models\SaleInvoice;
use App\Modules\Sales\Models\SalePayment;
use App\Modules\Sales\Services\SaleService;
use App\Modules\Transfers\Events\TransferDispatched;
use App\Modules\Transfers\Events\TransferReceived;
use App\Modules\Transfers\Events\TransferRequested;
use App\Modules\Transfers\Models\TransferDiscrepancy;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);
});

/*
|--------------------------------------------------------------------------
| Integration helpers (mirrors Phase 1/2 integration conventions)
|--------------------------------------------------------------------------
*/

/**
 * Create $qty available garments for a product at a branch, each with its
 * current-stock projection row — the minimum fixture a POS sale needs.
 *
 * @return Collection<int, Garment>
 */
function createReceivedGarmentsForIntegration(int $qty, Branch $branch, ?Product $product = null): Collection
{
    $product ??= Product::factory()->create();

    return collect(range(1, $qty))->map(
        fn () => availableGarmentAtBranch($branch, $product),
    );
}

/**
 * Create a walk-in customer for integration flows.
 */
function createCustomerForIntegration(string $phone, ?string $name = null): Customer
{
    return Customer::factory()->walkIn()->create(['phone' => $phone, 'name' => $name]);
}

/*
|--------------------------------------------------------------------------
| 1. Navigation — role-appropriate Phase 3 menu
|--------------------------------------------------------------------------
*/

describe('navigation — role-appropriate Phase 3 menu', function () {
    it('admin sees POS, Customers, Transfers, Stock and All-Branch Stock links', function () {
        $admin = adminUser();

        $response = $this->actingAs($admin)->get(route('dashboard'));

        $response->assertStatus(200);
        $response->assertSee('POS', false);
        $response->assertSee(route('pos.index'), false);
        $response->assertSee('Customers', false);
        $response->assertSee(route('customers.index'), false);
        $response->assertSee('Transfers', false);
        $response->assertSee(route('transfers.index'), false);
        $response->assertSee('Stock', false);
        $response->assertSee('All-Branch Stock', false);
        $response->assertSee(route('stock.cross-branch'), false);
    });

    it('branch supervisor sees POS, Customers, Transfers, Stock', function () {
        $supervisor = supervisor(Branch::where('code', 'B1')->first());

        $response = $this->actingAs($supervisor)->get(route('dashboard'));

        $response->assertStatus(200);
        $response->assertSee(route('pos.index'), false);
        $response->assertSee(route('customers.index'), false);
        $response->assertSee(route('transfers.index'), false);
        $response->assertSee(route('stock.cross-branch'), false);
    });

    it('salesperson sees POS, Customers, Stock — but no Transfers link', function () {
        $salesperson = salesperson(Branch::where('code', 'B1')->first());

        $response = $this->actingAs($salesperson)->get(route('dashboard'));

        $response->assertStatus(200);
        $response->assertSee(route('pos.index'), false);
        $response->assertSee(route('customers.index'), false);
        $response->assertSee(route('stock.cross-branch'), false);
        // Salesperson has no transfer permissions → no Transfers nav link
        $response->assertDontSee(route('transfers.index'), false);
    });

    it('online team sees Customers and All-Branch Stock — no POS or Transfers link; the online SUPERVISOR now carries the transfer actors (Session 5.7 grant)', function () {
        // Online team sells via the online-order channel (Phase 4), not the
        // physical POS — doc 05 §4.1 gives online.order.* and NO pos.* or
        // transfer.* tokens. The ONLINE SUPERVISOR, by contrast, gained the
        // docs/05 §4.1 transfer rows ("Approve transfer (from own branch) /
        // Dispatch transfer / Receive transfer — Yes") in Session 5.7 — the
        // WF-11 route-back transfer actors, promised by the 5.6
        // @deferred(5.7) note and landed with the UI session that operates
        // them. The assertions below pin BOTH shapes.
        $team = onlineTeamMember();

        $response = $this->actingAs($team)->get(route('dashboard'));

        $response->assertStatus(200);
        $response->assertSee(route('customers.index'), false);
        $response->assertSee(route('stock.cross-branch'), false);
        $response->assertDontSee(route('pos.index'), false);
        $response->assertDontSee(route('transfers.index'), false);

        // The supervisor: still no POS, but the Transfers surface is theirs
        // now (the route-back transfers are approved + dispatched at the
        // online channel — the list is branch-scoped to their involvement).
        $supervisor = onlineSupervisor();

        $response = $this->actingAs($supervisor)->get(route('dashboard'));

        $response->assertStatus(200);
        $response->assertSee(route('customers.index'), false);
        $response->assertSee(route('stock.cross-branch'), false);
        $response->assertDontSee(route('pos.index'), false);
        $response->assertSee(route('transfers.index'), false);
        $response->assertSee(route('returns.online.index'), false);
    });
});

/*
|--------------------------------------------------------------------------
| 2. Full POS lifecycle — WF-3 end to end
|--------------------------------------------------------------------------
*/

describe('full POS lifecycle — WF-3 end to end', function () {
    it('product → price → garments → customer → cart → cash checkout → receipt → audit', function () {
        $branch = Branch::where('code', 'B1')->first();
        $salesperson = salesperson($branch);
        $this->actingAs($salesperson);

        // Product with standard + minimum price
        [$product] = productWithPrice(1000, 800);
        $garments = createReceivedGarmentsForIntegration(2, $branch, $product);
        $garment = $garments->first();

        // Customer created via the service (audited)
        $customer = app(CustomerService::class)->create(
            ['phone' => '01744400001', 'name' => 'Lifecycle Buyer'],
            $salesperson,
        );

        // Complete the sale with cash
        $invoice = app(SaleService::class)->complete($salesperson, $branch, [
            'customer_id' => $customer->id,
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);

        // Invoice state
        expect($invoice->status)->toBe(SaleInvoice::STATUS_COMPLETED)
            ->and($invoice->invoice_number)->toStartWith('INV-')
            ->and($invoice->customer_id)->toBe($customer->id)
            ->and($invoice->total_amount)->toBe('1000.00')
            ->and($invoice->total_paid)->toBe('1000.00')
            ->and($invoice->return_policy_snapshot)->not->toBeNull();

        // Garment state
        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_SOLD);

        // Movement ledger
        $movement = InventoryMovement::where('garment_id', $garment->id)
            ->where('movement_type', InventoryMovement::TYPE_SALE)->first();
        expect($movement)->not->toBeNull()
            ->and($movement->reference_id)->toBe($invoice->id);

        // Payment row
        expect(SalePayment::where('sale_invoice_id', $invoice->id)
            ->where('payment_method', 'cash')->exists())->toBeTrue();

        // SaleCompleted + audit
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'sale.complete',
            'reference_type' => 'sale_invoice',
            'reference_id' => $invoice->id,
        ]);

        // Receipt printing — all 3 formats render, no tax line, no cost
        foreach (['80mm', '58mm', 'a4'] as $format) {
            $response = $this->get(route('sales.receipts.print', ['invoice' => $invoice->id, 'format' => $format]));
            $response->assertOk();
            $html = $response->getContent();

            expect($html)->not->toContain('VAT')
                ->and($html)->not->toContain('Tax')
                ->and($html)->not->toContain('ট্যাক্স')
                ->and($html)->not->toContain('GST')
                ->and($html)->not->toContain('purchase_cost');
        }
    });
});

/*
|--------------------------------------------------------------------------
| 3. POS concurrency — two cashiers, one garment
|--------------------------------------------------------------------------
*/

describe('POS concurrency — two cashiers, one garment', function () {
    it('exactly one of two simultaneous sales of the same garment succeeds', function () {
        $branch = Branch::where('code', 'B1')->first();
        $cashierA = salesperson($branch);
        $cashierB = salesperson($branch);

        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($branch, $product);

        auth()->login($cashierA);
        $invoiceA = app(SaleService::class)->complete($cashierA, $branch, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);

        // Second cashier tries to sell the same garment at the same time:
        // the row lock + status check inside complete() rejects it.
        auth()->login($cashierB);
        expect(fn () => app(SaleService::class)->complete($cashierB, $branch, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]))->toThrow(GarmentNotAvailableException::class);

        // Exactly one invoice exists for the garment; garment is sold.
        expect(SaleInvoice::where('status', SaleInvoice::STATUS_COMPLETED)
            ->whereHas('items', fn ($q) => $q->where('garment_id', $garment->id))->count())->toBe(1)
            ->and($invoiceA->status)->toBe(SaleInvoice::STATUS_COMPLETED)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_SOLD);
    });
});

/*
|--------------------------------------------------------------------------
| 4. Below-minimum-price rejection end to end
|--------------------------------------------------------------------------
*/

describe('below-minimum-price rejection', function () {
    it('discount pushing below minimum is rejected; no invoice is created', function () {
        $branch = Branch::where('code', 'B1')->first();
        $salesperson = salesperson($branch);
        $this->actingAs($salesperson);

        // minimum=900, standard=1000 — a 200 discount lands at 800 < 900.
        [$product] = productWithPrice(1000, 900);
        $garment = availableGarmentAtBranch($branch, $product);

        $before = SaleInvoice::count();

        expect(fn () => app(SaleService::class)->complete($salesperson, $branch, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id, 'discount' => 200]],
            'payments' => [['method' => 'cash', 'amount' => 800]],
        ]))->toThrow(BelowMinimumPriceException::class);

        expect(SaleInvoice::count())->toBe($before)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE);
    });
});

/*
|--------------------------------------------------------------------------
| 5. Multiple payment methods + short payment
|--------------------------------------------------------------------------
*/

describe('payments — mixed methods and short payment', function () {
    it('accepts cash + bkash totalling the invoice amount', function () {
        $branch = Branch::where('code', 'B1')->first();
        $salesperson = salesperson($branch);
        $this->actingAs($salesperson);

        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($branch, $product);

        $invoice = app(SaleService::class)->complete($salesperson, $branch, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [
                ['method' => 'cash', 'amount' => 600],
                ['method' => 'bkash', 'amount' => 400, 'reference' => 'TXN-INT-01'],
            ],
        ]);

        expect($invoice->payments)->toHaveCount(2)
            ->and($invoice->total_paid)->toBe('1000.00')
            ->and($invoice->isCompleted())->toBeTrue();
    });

    it('rejects a short payment (total_paid < total_amount)', function () {
        $branch = Branch::where('code', 'B1')->first();
        $salesperson = salesperson($branch);
        $this->actingAs($salesperson);

        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($branch, $product);

        expect(fn () => app(SaleService::class)->complete($salesperson, $branch, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 800]],
        ]))->toThrow(ValidationException::class);

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE);
    });
});

/*
|--------------------------------------------------------------------------
| 6. Full transfer lifecycle — WF-6 + WF-7 end to end
|--------------------------------------------------------------------------
*/

describe('full transfer lifecycle — WF-6 + WF-7 end to end', function () {
    it('request → approve → dispatch → receive with movements, events and audit', function () {
        Event::fake([TransferRequested::class, TransferDispatched::class, TransferReceived::class]);

        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $sourceSupervisor = supervisor($main);
        $destSupervisor = supervisor($b1);
        $this->actingAs($sourceSupervisor);

        [$product] = productWithPrice(1000, 500);
        $garments = createReceivedGarmentsForIntegration(2, $main, $product);
        $garmentIds = $garments->pluck('id')->all();

        // 1. Request — garments reserved at source
        $request = app(TransferService::class)->createRequest($sourceSupervisor, $main, $b1, $garmentIds);
        expect($request->status)->toBe(TransferRequest::STATUS_PENDING)
            ->and($request->request_number)->toStartWith('TR-');

        foreach ($garments as $g) {
            expect($g->fresh()->current_status)->toBe(Garment::STATUS_RESERVED);
        }
        Event::assertDispatched(TransferRequested::class);

        // 2. Approve
        $request = app(TransferService::class)->approve($request, $sourceSupervisor);
        expect($request->status)->toBe(TransferRequest::STATUS_APPROVED);

        // 3. Dispatch — garments in transit at destination
        $request = app(TransferService::class)->dispatch($request, $sourceSupervisor);
        expect($request->status)->toBe(TransferRequest::STATUS_DISPATCHED);
        foreach ($garments as $g) {
            expect($g->fresh()->current_status)->toBe(Garment::STATUS_IN_TRANSIT)
                ->and((int) $g->fresh()->current_branch_id)->toBe($b1->id);
        }
        Event::assertDispatched(TransferDispatched::class);

        // 4. Receive — garments available at destination
        $request = app(TransferService::class)->receive($request, $destSupervisor, $garmentIds);
        expect($request->status)->toBe(TransferRequest::STATUS_RECEIVED);
        foreach ($garments as $g) {
            expect($g->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
                ->and((int) $g->fresh()->current_branch_id)->toBe($b1->id);
        }
        Event::assertDispatched(TransferReceived::class);

        // Movements: reservation → transfer_dispatch → transfer_receive per garment
        foreach ($garments as $g) {
            $types = InventoryMovement::where('garment_id', $g->id)
                ->orderBy('id')->pluck('movement_type')->all();

            expect($types)->toContain(InventoryMovement::TYPE_RESERVATION)
                ->and($types)->toContain(InventoryMovement::TYPE_TRANSFER_DISPATCH)
                ->and($types)->toContain(InventoryMovement::TYPE_TRANSFER_RECEIVE);
        }

        // Audit entries for every lifecycle action
        foreach (['transfer.request', 'transfer.approve', 'transfer.dispatch', 'transfer.receive'] as $action) {
            $this->assertDatabaseHas('audit_logs', [
                'action' => $action,
                'reference_type' => 'transfer_request',
                'reference_id' => $request->id,
            ]);
        }
    });
});

/*
|--------------------------------------------------------------------------
| 7. Transfer reservation blocks POS
|--------------------------------------------------------------------------
*/

describe('transfer reservation blocks POS', function () {
    it('a garment reserved by a transfer request cannot be sold until the transfer is cancelled', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        $salesperson = salesperson($main);

        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($main, $product);

        // Request reserves the garment
        auth()->login($supervisor);
        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$garment->id]);

        // POS sale of the reserved garment is rejected
        auth()->login($salesperson);
        expect(fn () => app(SaleService::class)->complete($salesperson, $main, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]))->toThrow(GarmentNotAvailableException::class);

        // Cancel the transfer → reservation released → garment sellable again
        auth()->login($supervisor);
        app(TransferService::class)->cancel($request, $supervisor, 'Customer changed their mind');

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE);

        auth()->login($salesperson);
        $invoice = app(SaleService::class)->complete($salesperson, $main, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);
        expect($invoice->isCompleted())->toBeTrue();
    });
});

/*
|--------------------------------------------------------------------------
| 8. Transfer discrepancy
|--------------------------------------------------------------------------
*/

describe('transfer discrepancy', function () {
    it('dispatch 4 receive 3 → one garment missing, request discrepancy, audit row written', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        $receiver = supervisor($b1);
        $this->actingAs($supervisor);

        [$product] = productWithPrice(1000, 500);
        $garments = createReceivedGarmentsForIntegration(4, $main, $product);
        $garmentIds = $garments->pluck('id')->all();

        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, $garmentIds);
        $request = app(TransferService::class)->approve($request, $supervisor);
        $request = app(TransferService::class)->dispatch($request, $supervisor);

        // Receive only 3 of the 4 dispatched garments.
        $receivedIds = array_slice($garmentIds, 0, 3);
        $missingIds = array_slice($garmentIds, 3);

        $request = app(TransferService::class)->receive(
            $request, $receiver, $receivedIds, 'One carton not found',
        );

        expect($request->status)->toBe(TransferRequest::STATUS_DISCREPANCY);

        // Received garments are available at destination.
        foreach ($receivedIds as $id) {
            expect(Garment::find($id)->current_status)->toBe(Garment::STATUS_AVAILABLE);
        }

        // Missing garment flagged 'missing' — never silently received.
        $missingGarment = Garment::find($missingIds[0]);
        expect($missingGarment->current_status)->toBe(Garment::STATUS_MISSING);
        expect(InventoryMovement::where('garment_id', $missingGarment->id)
            ->where('movement_type', InventoryMovement::TYPE_TRANSFER_RECEIVE)->exists())->toBeFalse();
        expect(InventoryMovement::where('garment_id', $missingGarment->id)
            ->where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)->exists())->toBeTrue();

        // Discrepancy row with the missing garment ids.
        $discrepancy = TransferDiscrepancy::where('transfer_request_id', $request->id)->first();
        expect($discrepancy)->not->toBeNull()
            ->and($discrepancy->discrepancy_type)->toBe(TransferDiscrepancy::TYPE_SHORTAGE)
            ->and($discrepancy->missing_garment_ids)->toBe($missingIds)
            ->and($discrepancy->status)->toBe(TransferDiscrepancy::STATUS_OPEN);
    });
});

/*
|--------------------------------------------------------------------------
| 9. Cross-branch stock visibility after transfers
|--------------------------------------------------------------------------
*/

describe('cross-branch stock visibility', function () {
    it('browser reflects counts through the transfer lifecycle; no cost leaks', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        $receiver = supervisor($b1);
        $this->actingAs($supervisor);

        [$product] = productWithPrice(1000, 500);
        $garments = createReceivedGarmentsForIntegration(3, $main, $product);
        $garmentIds = $garments->pluck('id')->all();

        // Reserved: source branch shows reserved count 3.
        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, $garmentIds);

        $rows = Livewire::test(CrossBranchStockBrowser::class)->instance()->aggregateRows();
        $sourceRow = collect($rows)->first(fn ($r) => $r->product_id === $product->id && $r->current_branch_id === $main->id);
        expect($sourceRow)->not->toBeNull()->and($sourceRow->reserved_count)->toBe(3);

        // Dispatched: in transit at destination.
        $request = app(TransferService::class)->approve($request, $supervisor);
        $request = app(TransferService::class)->dispatch($request, $supervisor);

        $rows = Livewire::test(CrossBranchStockBrowser::class)->instance()->aggregateRows();
        $destRow = collect($rows)->first(fn ($r) => $r->product_id === $product->id && $r->current_branch_id === $b1->id);
        expect($destRow)->not->toBeNull()->and($destRow->in_transit_count)->toBe(3);

        // Received: available at destination.
        $request = app(TransferService::class)->receive($request, $receiver, $garmentIds);

        $rows = Livewire::test(CrossBranchStockBrowser::class)->instance()->aggregateRows();
        $destRow = collect($rows)->first(fn ($r) => $r->product_id === $product->id && $r->current_branch_id === $b1->id);
        expect($destRow)->not->toBeNull()->and($destRow->available_count)->toBe(3);

        // No sensitive data in the rendered browser for any role.
        $html = $this->actingAs(salesperson($b1))->get(route('stock.cross-branch'))->getContent();
        expect($html)->not->toContain('purchase_cost');
    });
});

/*
|--------------------------------------------------------------------------
| 10. Permission matrix — all 5 roles on Phase 3 routes
|--------------------------------------------------------------------------
*/

describe('permission matrix — all 5 roles', function () {
    it('main_branch_admin has full Phase 3 access', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $branch = Branch::where('code', 'B1')->first();
        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($branch, $product);
        $customer = createCustomerForIntegration('01745500001');

        // POS + stock
        expect($this->get(route('pos.index'))->status())->toBe(200);
        expect($this->get(route('stock.cross-branch'))->status())->toBe(200);

        // Customers: create, edit and merge all allowed
        expect($admin->can('create', $customer))->toBeTrue();
        expect($admin->can('update', $customer))->toBeTrue();
        expect($admin->can('merge', Customer::class))->toBeTrue();
        expect($this->get(route('customers.merge'))->status())->toBe(200);

        // Transfers: every action
        expect($admin->can('viewAny', TransferRequest::class))->toBeTrue();
        expect($admin->can('create', TransferRequest::class))->toBeTrue();
    });

    it('branch_supervisor — transfer actions on own branch, no customer edit/merge', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);

        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($main, $product);
        $customer = createCustomerForIntegration('01745500002');

        // Transfer create/approve/dispatch on own branch
        auth()->login($supervisor);
        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$garment->id]);
        expect($supervisor->can('approve', $request))->toBeTrue()
            ->and($supervisor->can('dispatch', $request))->toBeTrue()
            ->and($supervisor->can('create', TransferRequest::class))->toBeTrue();

        // Customer edit and merge are admin-only
        expect($supervisor->can('update', $customer))->toBeFalse()
            ->and($supervisor->can('merge', Customer::class))->toBeFalse();

        $this->actingAs($supervisor);
        expect($this->get(route('customers.merge'))->status())->toBe(403);

        // POS + stock pages allowed
        expect($this->get(route('pos.index'))->status())->toBe(200);
        expect($this->get(route('stock.cross-branch'))->status())->toBe(200);
    });

    it('salesperson — POS allowed, transfer actions and customer edit/merge denied', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $salesperson = salesperson($b1);
        $this->actingAs($salesperson);

        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($b1, $product);
        $customer = createCustomerForIntegration('01745500003');

        // POS works
        $invoice = app(SaleService::class)->complete($salesperson, $b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);
        expect($invoice->isCompleted())->toBeTrue();

        // No transfer permissions at all
        expect($salesperson->can('create', TransferRequest::class))->toBeFalse()
            ->and($salesperson->can('approve', new TransferRequest))->toBeFalse()
            ->and($salesperson->can('dispatch', new TransferRequest))->toBeFalse()
            ->and($salesperson->can('receive', new TransferRequest))->toBeFalse();

        // Customer create yes; edit/merge no
        expect($salesperson->can('create', $customer))->toBeTrue()
            ->and($salesperson->can('update', $customer))->toBeFalse()
            ->and($salesperson->can('merge', Customer::class))->toBeFalse();

        expect($this->get(route('customers.merge'))->status())->toBe(403);
        expect($this->get(route('transfers.index'))->status())->toBe(403);
    });

    it('online_team can create customers but cannot sell via POS and has no transfer permissions', function () {
        $member = onlineTeamMember();
        $this->actingAs($member);

        $onlineBranch = Branch::where('is_online_channel', true)->first();
        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($onlineBranch, $product);
        $customer = createCustomerForIntegration('01745500004');

        // POS selling is denied — online roles sell via online orders (Phase 4).
        expect(fn () => app(SaleService::class)->complete($member, $onlineBranch, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]))->toThrow(ValidationException::class);

        expect($member->can('create', $customer))->toBeTrue()
            ->and($member->can('create', TransferRequest::class))->toBeFalse()
            ->and($member->can('merge', Customer::class))->toBeFalse()
            ->and($this->get(route('transfers.index'))->status())->toBe(403)
            ->and($this->get(route('pos.index'))->status())->toBe(403);
    });

    it('online_supervisor has online-channel customer authority but no POS and no transfer permissions', function () {
        $supervisor = onlineSupervisor();
        $this->actingAs($supervisor);

        $onlineBranch = Branch::where('is_online_channel', true)->first();
        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($onlineBranch, $product);

        // No POS selling
        expect(fn () => app(SaleService::class)->complete($supervisor, $onlineBranch, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]))->toThrow(ValidationException::class);

        // No transfer creation at all (transfers belong to branch supervisors + admin)
        expect(fn () => app(TransferService::class)->createRequest(
            $supervisor, $onlineBranch, Branch::where('code', 'M')->first(), [$garment->id],
        ))->toThrow(AuthorizationException::class);

        // Cannot approve a transfer whose source is another branch
        $main = Branch::where('code', 'M')->first();
        $otherGarment = availableGarmentAtBranch($main, $product);
        $otherRequest = app(TransferService::class)->createRequest(supervisor($main), $main, $onlineBranch, [$otherGarment->id]);
        expect($supervisor->can('approve', $otherRequest))->toBeFalse();

        // Stock browser + customers are allowed
        expect($this->get(route('stock.cross-branch'))->status())->toBe(200)
            ->and($this->get(route('pos.index'))->status())->toBe(403);
    });
});

/*
|--------------------------------------------------------------------------
| 11. Sensitive data — purchase cost & supplier hidden across Phase 3 paths
|--------------------------------------------------------------------------
*/

describe('sensitive data hidden across Phase 3 paths', function () {
    it('purchase_cost and supplier info never leak through POS, transfers, stock browser or customer views', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();

        [$product] = productWithPrice(1000, 500);
        $garments = createReceivedGarmentsForIntegration(2, $main, $product);
        foreach ($garments as $g) {
            Garment::where('id', $g->id)->update(['purchase_cost' => 250.00]);
        }

        $customer = createCustomerForIntegration('01746600001', 'Sensitive Buyer');

        // Non-admin roles browse every Phase 3 page they can access.
        $salesperson = salesperson($main);
        $this->actingAs($salesperson);

        $paths = [
            route('pos.index'),
            route('stock.cross-branch'),
            route('stock.reservations'),
            route('customers.show', $customer),
            route('customers.index'),
        ];

        foreach ($paths as $path) {
            $html = $this->get($path)->getContent();
            expect($html)->not->toContain('250.00')
                ->and($html)->not->toContain('purchase_cost');
        }

        // Supervisor browsing a transfer view (own branch involved) — no cost.
        $supervisor = supervisor($main);
        auth()->login($supervisor);
        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$garments[0]->id]);

        $html = $this->actingAs($supervisor)->get(route('transfers.show', $request))->getContent();
        expect($html)->not->toContain('250.00')
            ->and($html)->not->toContain('purchase_cost');

        // Admin sees cost only through the dedicated cost-bearing views (Phase 2);
        // the serialized garment for non-admin never carries the key.
        $array = Garment::find($garments[0]->id)->toArray();
        expect($array)->not->toHaveKey('purchase_cost');
    });
});

/*
|--------------------------------------------------------------------------
| 12. Sensitive data access is audit-logged
|--------------------------------------------------------------------------
*/

describe('sensitive data access is audit-logged', function () {
    it('admin viewing garment cost logs sensitive_data.view; Phase 3 pages never log for non-admin', function () {
        $admin = adminUser();
        $branch = Branch::where('code', 'B1')->first();

        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($branch, $product);
        $customer = createCustomerForIntegration('01746600002');

        AuditLog::query()->delete();

        // Admin garment view → logged (purchase_cost data type)
        $this->actingAs($admin)->get(route('garments.show', $garment))->assertStatus(200);
        $entry = AuditLog::where('action', 'sensitive_data.view')
            ->where('reference_type', 'garment')
            ->where('reference_id', $garment->id)->first();
        expect($entry)->not->toBeNull()
            ->and($entry->category)->toBe('security')
            ->and($entry->user_id)->toBe($admin->id);

        // Non-admin browsing Phase 3 pages → no sensitive-data entries at all.
        AuditLog::query()->delete();
        $salesperson = salesperson($branch);
        $this->actingAs($salesperson);
        $this->get(route('pos.index'))->assertStatus(200);
        $this->get(route('stock.cross-branch'))->assertStatus(200);
        $this->get(route('customers.show', $customer))->assertStatus(200);
        $this->get(route('garments.show', $garment))->assertStatus(200);

        expect(AuditLog::where('action', 'sensitive_data.view')->exists())->toBeFalse();
    });
});

/*
|--------------------------------------------------------------------------
| 13. Audit completeness — all Phase 3 actions
|--------------------------------------------------------------------------
*/

describe('audit completeness — all Phase 3 actions', function () {
    it('every Phase 3 action writes an audit row with the correct category, actor and movement types', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $admin = adminUser();
        $supervisor = supervisor($main);
        $salesperson = salesperson($main);
        AuditLog::query()->delete();

        // customer.create
        auth()->login($salesperson);
        $customer = app(CustomerService::class)->create(['phone' => '01747700001', 'name' => 'Audit Flow'], $salesperson);

        // customer.update (Auditable model trait — changed values recorded)
        auth()->login($admin);
        app(CustomerService::class)->update($customer, ['name' => 'Audit Flow Updated'], $admin);

        // sale.complete
        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($main, $product);
        auth()->login($salesperson);
        $invoice = app(SaleService::class)->complete($salesperson, $main, [
            'customer_id' => $customer->id,
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);

        // inventory.movement (sale)
        $this->assertDatabaseHas('audit_logs', ['action' => 'inventory.movement', 'category' => 'inventory']);

        // transfer.request → reject (covers transfer.request + transfer.reject
        // + the reservation / reservation_release movement audits)
        auth()->login($supervisor);
        $garment2 = availableGarmentAtBranch($main, $product);
        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$garment2->id]);
        app(TransferService::class)->reject($request, $supervisor, 'Not needed');

        // transfer.request → approve → dispatch → receive (full lifecycle)
        $garment3 = availableGarmentAtBranch($main, $product);
        $request2 = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$garment3->id]);
        app(TransferService::class)->approve($request2, $supervisor);
        app(TransferService::class)->dispatch($request2, $supervisor);
        app(TransferService::class)->receive($request2->fresh(), supervisor($b1), [$garment3->id]);

        // transfer.cancel (requester cancels their own request)
        $garment4 = availableGarmentAtBranch($main, $product);
        $request3 = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$garment4->id]);
        app(TransferService::class)->cancel($request3, $supervisor, 'Cancel audit flow');

        // shortage receive → missing_report movement audit
        $shortageGarments = [
            availableGarmentAtBranch($main, $product),
            availableGarmentAtBranch($main, $product),
        ];
        $request4 = app(TransferService::class)->createRequest(
            $supervisor, $main, $b1, collect($shortageGarments)->pluck('id')->all(),
        );
        app(TransferService::class)->approve($request4, $supervisor);
        app(TransferService::class)->dispatch($request4, $supervisor);
        app(TransferService::class)->receive(
            $request4->fresh(), supervisor($b1), [$shortageGarments[0]->id], 'one lost in transit',
        );

        // customer.merge
        auth()->login($admin);
        $primary = createCustomerForIntegration('01747700002', 'Merge Primary');
        $duplicate = createCustomerForIntegration('01747700003', 'Merge Dup');
        app(CustomerService::class)->merge($primary, $duplicate, $admin);

        // Assert each audited action with its inferred category
        $expected = [
            'customer.create' => 'customers',
            'customer.update' => 'customers',
            'sale.complete' => 'sales',
            'inventory.movement' => 'inventory',
            'transfer.request' => 'transfers',
            'transfer.approve' => 'transfers',
            'transfer.reject' => 'transfers',
            'transfer.dispatch' => 'transfers',
            'transfer.receive' => 'transfers',
            'transfer.cancel' => 'transfers',
            'customer.merge' => 'customers',
        ];

        foreach ($expected as $action => $category) {
            $exists = AuditLog::where('action', $action)->where('category', $category)->exists();
            expect($exists)->toBeTrue("Expected an audit row for {$action} ({$category})");
        }

        // Actor attribution on the actions that carry a distinct actor.
        expect(AuditLog::where('action', 'sale.complete')->where('user_id', $salesperson->id)->exists())->toBeTrue()
            ->and(AuditLog::where('action', 'customer.update')->where('user_id', $admin->id)->exists())->toBeTrue()
            ->and(AuditLog::where('action', 'transfer.cancel')->where('user_id', $supervisor->id)->exists())->toBeTrue();

        // Every inventory movement TYPE in the Phase 3 flows was audited:
        // sale, reservation, reservation_release, transfer_dispatch,
        // transfer_receive, missing_report.
        $movementTypes = AuditLog::where('action', 'inventory.movement')
            ->get()
            ->pluck('new_values.movement_type')
            ->filter()
            ->unique()
            ->values();

        foreach ([
            'sale',
            'reservation',
            'reservation_release',
            'transfer_dispatch',
            'transfer_receive',
            'missing_report',
        ] as $type) {
            expect($movementTypes)->toContain($type);
        }

        // customer.update records the changed field in before/after values.
        $updateAudit = AuditLog::where('action', 'customer.update')
            ->where('reference_type', 'customer')
            ->where('reference_id', $customer->id)
            ->latest('id')->first();
        expect($updateAudit)->not->toBeNull()
            ->and($updateAudit->previous_values['name'] ?? null)->toBe('Audit Flow')
            ->and($updateAudit->new_values['name'] ?? null)->toBe('Audit Flow Updated');
    });

    it('a rolled-back transaction writes no audit rows (audit is atomic with the business write)', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        auth()->login($supervisor);
        AuditLog::query()->delete();

        // 1. Below-minimum sale → rolled back → no sale.complete audit and
        //    no inventory.movement audit for that garment.
        [$product] = productWithPrice(1000, 900);
        $garment = availableGarmentAtBranch($main, $product);

        $salesperson = salesperson($main);
        auth()->login($salesperson);
        expect(fn () => app(SaleService::class)->complete($salesperson, $main, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id, 'discount' => 200]],
            'payments' => [['method' => 'cash', 'amount' => 800]],
        ]))->toThrow(BelowMinimumPriceException::class);

        expect(AuditLog::where('action', 'sale.complete')->exists())->toBeFalse()
            ->and(AuditLog::where('action', 'inventory.movement')
                ->where('reference_type', 'garment')
                ->where('reference_id', $garment->id)->exists())->toBeFalse();

        // 2. Receiving a non-dispatched transfer → rolled back → no
        //    transfer.receive audit. The DESTINATION supervisor is authorized
        //    (policy passes) so the STATUS guard is what rejects the attempt.
        auth()->login($supervisor);
        $garment2 = availableGarmentAtBranch($main, $product);
        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$garment2->id]);

        expect(fn () => app(TransferService::class)->receive($request, supervisor($b1), [$garment2->id]))
            ->toThrow(ValidationException::class);

        expect(AuditLog::where('action', 'transfer.receive')
            ->where('reference_type', 'transfer_request')
            ->where('reference_id', $request->id)->exists())->toBeFalse();

        // 3. A receive that fails MID-TRANSACTION: the dispatched garment
        //    was sold by a concurrent committed sale after dispatch (the
        //    realistic race). The receive rejects it inside the lock, the
        //    whole transaction rolls back — the garment keeps sold, the
        //    request stays dispatched, and NO receive audit is written.
        $garment3 = availableGarmentAtBranch($main, $product);
        $request2 = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$garment3->id]);
        app(TransferService::class)->approve($request2, $supervisor);
        app(TransferService::class)->dispatch($request2, $supervisor);

        $garment3->update(['current_status' => Garment::STATUS_SOLD]);
        GarmentCurrentStock::where('garment_id', $garment3->id)->update(['current_status' => Garment::STATUS_SOLD]);

        expect(fn () => app(TransferService::class)->receive($request2->fresh(), supervisor($b1), [$garment3->id]))
            ->toThrow(ValidationException::class);

        // Rolled back: no transfer.receive audit, garment NOT left available.
        expect(AuditLog::where('action', 'transfer.receive')->exists())->toBeFalse()
            ->and($garment3->fresh()->current_status)->toBe(Garment::STATUS_SOLD)
            ->and($request2->fresh()->status)->toBe(TransferRequest::STATUS_DISPATCHED);
    });

    it('the transfer.cancel audit row is complete, correctly attributed and not duplicated', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        auth()->login($supervisor);
        AuditLog::query()->delete();

        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($main, $product);
        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$garment->id]);
        app(TransferService::class)->cancel($request, $supervisor, 'Customer changed mind');

        $rows = AuditLog::where('action', 'transfer.cancel')
            ->where('reference_type', 'transfer_request')
            ->where('reference_id', $request->id)
            ->get();

        // Exactly one cancel audit entry — no duplicates.
        expect($rows->count())->toBe(1);

        $audit = $rows->first();
        expect($audit->category)->toBe('transfers')
            ->and($audit->user_id)->toBe($supervisor->id)
            ->and($audit->reason)->toBe('Customer changed mind')
            ->and($audit->performed_at)->not->toBeNull()
            ->and($audit->performed_at->greaterThan(now()->subMinute()))->toBeTrue()
            ->and($audit->new_values['request_number'] ?? null)->toBe($request->request_number);
    });
});

/*
|--------------------------------------------------------------------------
| 14. Branch scope — sales and transfers
|--------------------------------------------------------------------------
*/

describe('branch scope — sales and transfers', function () {
    it('a salesperson cannot sell a garment held at another branch', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();
        $salesperson = salesperson($b1);
        $this->actingAs($salesperson);

        [$product] = productWithPrice(1000, 500);
        $garmentAtB2 = availableGarmentAtBranch($b2, $product);

        expect(fn () => app(SaleService::class)->complete($salesperson, $b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garmentAtB2->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]))->toThrow(GarmentNotAvailableException::class);

        expect($garmentAtB2->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE);
    });

    it('a supervisor cannot transfer a garment from a branch they do not supervise', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();
        $b1Supervisor = supervisor($b1);

        [$product] = productWithPrice(1000, 500);
        $garmentAtB2 = availableGarmentAtBranch($b2, $product);

        expect($b1Supervisor->can('create', TransferRequest::class))->toBeTrue();

        auth()->login($b1Supervisor);
        expect(fn () => app(TransferService::class)->createRequest(
            $b1Supervisor, $b2, $b1, [$garmentAtB2->id],
        ))->toThrow(AuthorizationException::class);
    });

    it('cross-branch stock view is read-only and allowed for every role', function () {
        foreach ([adminUser(), supervisor(Branch::where('code', 'B1')->first()), salesperson(Branch::where('code', 'B2')->first())] as $user) {
            expect($this->actingAs($user)->get(route('stock.cross-branch'))->status())->toBe(200);
        }
    });
});

/*
|--------------------------------------------------------------------------
| 15. Date restriction — ADR-018
|--------------------------------------------------------------------------
*/

describe('date restriction — ADR-018', function () {
    it('supervisor can view today sale but not a 3-days-ago sale; single-customer lookup any date', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $salesperson = salesperson($b1);
        $supervisor = supervisor($b1);

        [$product] = productWithPrice(1000, 500);
        $garmentToday = availableGarmentAtBranch($b1, $product);
        $garmentOld = availableGarmentAtBranch($b1, $product);

        auth()->login($salesperson);
        $invoiceToday = app(SaleService::class)->complete($salesperson, $b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garmentToday->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);
        $invoiceOld = app(SaleService::class)->complete($salesperson, $b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garmentOld->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);
        SaleInvoice::where('id', $invoiceOld->id)->update(['completed_at' => now()->subDays(3)]);

        // Today's invoice: supervisor allowed.
        $this->actingAs($supervisor);
        expect($this->get(route('pos.print-receipt', $invoiceToday))->status())->toBe(200);

        // 3-days-ago invoice: supervisor blocked (403) — today-only rule.
        expect($this->get(route('pos.print-receipt', $invoiceOld->fresh()))->status())->toBe(403);

        // Admin can view the old invoice.
        expect($this->actingAs(adminUser())->get(route('pos.print-receipt', $invoiceOld->fresh()))->status())->toBe(200);

        // Single-customer history lookup is allowed any date for branch staff.
        $customer = $invoiceOld->customer ?? createCustomerForIntegration('01748800001');
        SaleInvoice::where('id', $invoiceOld->id)->update(['customer_id' => $customer->id]);
        expect($this->actingAs($supervisor)->get(route('customers.show', $customer))->status())->toBe(200);
    });
});

/*
|--------------------------------------------------------------------------
| 16. Fiscal-year boundary
|--------------------------------------------------------------------------
*/

describe('fiscal-year boundary', function () {
    it('sales and transfers use the FY serial prefix (INV-YY- / TR-YY-)', function () {
        $branch = Branch::where('code', 'B1')->first();
        $salesperson = salesperson($branch);
        $supervisor = supervisor(Branch::where('code', 'M')->first());
        $this->actingAs($salesperson);

        $prefix = FiscalYear::active()->first()->serial_prefix;

        [$product] = productWithPrice(1000, 500);
        $garmentForSale = availableGarmentAtBranch($branch, $product);
        $garmentForTransfer = availableGarmentAtBranch(Branch::where('code', 'M')->first(), $product);

        $invoice = app(SaleService::class)->complete($salesperson, $branch, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garmentForSale->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);
        expect($invoice->invoice_number)->toBe("INV-{$prefix}-".sprintf('%05d', (int) substr($invoice->invoice_number, -5)));

        auth()->login($supervisor);
        $request = app(TransferService::class)->createRequest(
            $supervisor,
            Branch::where('code', 'M')->first(),
            $branch,
            [$garmentForTransfer->id],
        );
        expect($request->request_number)->toBe("TR-{$prefix}-".sprintf('%05d', (int) substr($request->request_number, -5)));
    });

    it('a closed fiscal year blocks new sales and transfers', function () {
        $branch = Branch::where('code', 'B1')->first();
        $salesperson = salesperson($branch);
        $supervisor = supervisor(Branch::where('code', 'M')->first());
        $this->actingAs($salesperson);

        [$product] = productWithPrice(1000, 500);
        $garmentForSale = availableGarmentAtBranch($branch, $product);
        $garmentForTransfer = availableGarmentAtBranch(Branch::where('code', 'M')->first(), $product);

        // Close the only active fiscal year.
        $fy = FiscalYear::active()->first();
        app(FiscalYearService::class)->close($fy);
        expect(FiscalYear::active()->exists())->toBeFalse();

        // Sale blocked
        auth()->login($salesperson);
        expect(fn () => app(SaleService::class)->complete($salesperson, $branch, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garmentForSale->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]))->toThrow(ValidationException::class);

        // Transfer blocked
        auth()->login($supervisor);
        expect(fn () => app(TransferService::class)->createRequest(
            $supervisor,
            Branch::where('code', 'M')->first(),
            $branch,
            [$garmentForTransfer->id],
        ))->toThrow(ValidationException::class);
    });
});

/*
|--------------------------------------------------------------------------
| 17. Receipt compliance — no tax line (ADR-010)
|--------------------------------------------------------------------------
*/

describe('receipt compliance — no tax line', function () {
    it('all three receipt formats contain no VAT/Tax/ট্যাক্স/GST strings', function () {
        $branch = Branch::where('code', 'B1')->first();
        $salesperson = salesperson($branch);
        $this->actingAs($salesperson);

        [$product] = productWithPrice(1250, 900);
        $garment = availableGarmentAtBranch($branch, $product);

        $invoice = app(SaleService::class)->complete($salesperson, $branch, [
            'sale_type' => 'wholesale',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1250]],
        ]);

        foreach (['80mm', '58mm', 'a4'] as $format) {
            $html = $this->get(route('sales.receipts.print', ['invoice' => $invoice->id, 'format' => $format]))
                ->assertOk()
                ->getContent();

            expect($html)->not->toContain('VAT')
                ->and($html)->not->toContain('Tax')
                ->and($html)->not->toContain('tax')
                ->and($html)->not->toContain('ট্যাক্স')
                ->and($html)->not->toContain('GST');
        }
    });
});
