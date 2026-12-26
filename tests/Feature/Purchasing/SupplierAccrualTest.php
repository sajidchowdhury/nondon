<?php

/*

|--------------------------------------------------------------------------
| Session 6.6 — THE RECEIVING ACCRUAL: the supplier-money loop's first writer
|--------------------------------------------------------------------------
|
| docs/23 §Session 6.6 deliverable 3 (§3.7 decision 10, ADR-030): inside the
| EXISTING receive-confirm transaction, Σ received_qty × unit_cost of the
| lines THIS receipt books is added to `suppliers.outstanding_balance` under
| the supplier row lock (taken AFTER the garments and the receipt — the
| global ordering). `purchases.total_cost` is NOT touched (the plan-vs-
| reality correction: it is the ORDERED cost PurchasingService writes — the
| Phase 2 tests pin it); the received cost is DERIVED (Purchase::accruedCost()).
|
|  - Single receive, partial accumulation, multi-line, zero-cost edge.
|  - THE MONEY-ONLY RULE: the accrual writes NO cash row (goods in ≠ cash
|    out — the cash row fires only at payment confirm) and no garment or
|    movement change beyond the Phase 2 `goods_receipt` shape.
|  - The receipt audit carries the accrual (cost + outstanding before/after).
|  - The Phase 2 deactivation guard (`outstanding_balance != 0` refuses)
|    gains its first meaningful test: an owed supplier cannot be
|    deactivated; once a payment settles the balance it can.
|  - The regression proof (the Phase 2 receiving suite green UNCHANGED) is
|    the full suite's job — this file only ADDS assertions.
|
| Helpers are sac-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Purchasing\Models\GoodsReceipt;
use App\Modules\Purchasing\Models\Purchase;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Services\PurchasingService;
use App\Modules\Purchasing\Services\ReceivingService;
use App\Modules\Purchasing\Services\SupplierPaymentService;
use App\Modules\Purchasing\Services\SupplierService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    $this->admin = adminUser();
    $this->actingAs($this->admin);
});

/*
|--------------------------------------------------------------------------
| Helpers (file-local, sac-prefixed)
|--------------------------------------------------------------------------
*/

/**
 * A confirmed purchase with the given lines — through the REAL
 * PurchasingService (the Phase 2 fixture shape).
 *
 * @param  array<int, array{product_id: int, ordered_quantity: int, unit_cost: float}>  $items
 */
function sacPurchase(Supplier $supplier, array $items): Purchase
{
    $purchase = app(PurchasingService::class)->createPurchase([
        'supplier_id' => $supplier->id,
        'fiscal_year_id' => FiscalYear::active()->first()->id,
        'purchase_date' => now()->toDateString(),
        'items' => $items,
    ]);

    app(PurchasingService::class)->confirmPurchase($purchase);

    return $purchase->fresh('items');
}

/** One line: [product, qty, unit cost]. */
function sacLine(float $unitCost, int $qty): array
{
    return ['product_id' => Product::factory()->create()->id, 'ordered_quantity' => $qty, 'unit_cost' => $unitCost];
}

/*
|--------------------------------------------------------------------------
| The accrual
|--------------------------------------------------------------------------
*/

describe('the receiving accrual — outstanding_balance finally accrues', function () {
    it('a single receive accrues Σ received × unit_cost under the supplier lock; total_cost stays the ORDERED cost; NO cash row; the Phase 2 garment shape unchanged', function () {
        $supplier = Supplier::factory()->create();
        $purchase = sacPurchase($supplier, [sacLine(250, 10)]);

        expect((float) $purchase->total_cost)->toBe(2500.0, 'the ORDERED cost — Phase 2 semantics')
            ->and((float) $supplier->outstanding_balance)->toBe(0.0);

        $cashBefore = CashTransaction::count();
        $movementsBefore = InventoryMovement::count();

        $receipt = app(ReceivingService::class)->receiveGoods($purchase, [$purchase->items->first()->id => 10], $this->admin);

        expect((float) $supplier->fresh()->outstanding_balance)->toBe(2500.0, '10 × 250 — owed from the moment the goods are received')
            ->and((float) $purchase->fresh()->total_cost)->toBe(2500.0, 'UNTOUCHED by the accrual — the ordered cost (the plan correction)')
            ->and($purchase->fresh()->accruedCost())->toBe(2500.0, 'the received cost is DERIVED, never stored twice')
            ->and(CashTransaction::count())->toBe($cashBefore, 'goods in ≠ cash out — NO cash row from receiving')
            ->and(InventoryMovement::count())->toBe($movementsBefore + 10, 'exactly the Phase 2 goods_receipt movements — nothing else')
            ->and(InventoryMovement::where('reference_type', 'purchase')->where('reference_id', $purchase->id)->where('movement_type', '!=', InventoryMovement::TYPE_GOODS_RECEIPT)->count())->toBe(0)
            ->and($receipt->total_received_quantity)->toBe(10)
            ->and($purchase->fresh()->status)->toBe(Purchase::STATUS_RECEIVED);

        // The receipt audit carries the accrual.
        $audit = AuditLog::where('action', 'purchase.receive')->where('reference_type', 'goods_receipt')->where('reference_id', $receipt->id)->firstOrFail();

        expect((float) $audit->new_values['accrued_cost'])->toBe(2500.0)
            ->and((int) $audit->new_values['supplier_id'])->toBe((int) $supplier->id)
            ->and((float) $audit->new_values['supplier_outstanding_before'])->toBe(0.0)
            ->and((float) $audit->new_values['supplier_outstanding_after'])->toBe(2500.0);
    });

    it('accumulates INCREMENTALLY across partial receives — 4 then 6 of 10 — while total_cost stays the ordered figure', function () {
        $supplier = Supplier::factory()->create();
        $purchase = sacPurchase($supplier, [sacLine(250, 10)]);
        $itemId = $purchase->items->first()->id;

        app(ReceivingService::class)->receiveGoods($purchase, [$itemId => 4], $this->admin);

        expect((float) $supplier->fresh()->outstanding_balance)->toBe(1000.0, '4 × 250 after the first partial receive')
            ->and((float) $purchase->fresh()->total_cost)->toBe(2500.0);

        app(ReceivingService::class)->receiveGoods($purchase->fresh(), [$itemId => 6], $this->admin);

        expect((float) $supplier->fresh()->outstanding_balance)->toBe(2500.0, '4 × 250 + 6 × 250 — partial receives accumulate')
            ->and($purchase->fresh()->accruedCost())->toBe(2500.0)
            ->and((float) $purchase->fresh()->total_cost)->toBe(2500.0, 'still the ordered cost')
            ->and(GoodsReceipt::where('purchase_id', $purchase->id)->count())->toBe(2);
    });

    it('sums MULTIPLE lines with different costs — Σ over the lines THIS receipt books', function () {
        $supplier = Supplier::factory()->create();
        $purchase = sacPurchase($supplier, [sacLine(100, 5), sacLine(400, 3)]);
        $lines = $purchase->items->sortBy('id')->values();

        app(ReceivingService::class)->receiveGoods($purchase, [$lines[0]->id => 5, $lines[1]->id => 2], $this->admin);

        expect((float) $supplier->fresh()->outstanding_balance)->toBe(1300.0, '5 × 100 + 2 × 400')
            ->and($purchase->fresh()->accruedCost())->toBe(1300.0)
            ->and((float) $purchase->fresh()->total_cost)->toBe(1700.0, '5 × 100 + 3 × 400 — the ORDERED cost');
    });

    it('the ZERO-COST edge: unit_cost 0 accrues nothing — arithmetic honesty, the receipt audit carries 0', function () {
        $supplier = Supplier::factory()->create();
        $purchase = sacPurchase($supplier, [sacLine(0, 6)]);

        $receipt = app(ReceivingService::class)->receiveGoods($purchase, [$purchase->items->first()->id => 6], $this->admin);

        expect((float) $supplier->fresh()->outstanding_balance)->toBe(0.0)
            ->and($purchase->fresh()->accruedCost())->toBe(0.0)
            ->and((float) AuditLog::where('action', 'purchase.receive')->where('reference_type', 'goods_receipt')->where('reference_id', $receipt->id)->firstOrFail()->new_values['accrued_cost'])->toBe(0.0);
    });
});

/*
|--------------------------------------------------------------------------
| The loop closes + the guard that waited three phases
|--------------------------------------------------------------------------
*/

describe('the supplier-money loop and the deactivation guard', function () {
    it('accrue → pay → reverse: the outstanding tracks every step; the cash row fires ONLY at payment confirm', function () {
        $supplier = Supplier::factory()->create();
        $purchase = sacPurchase($supplier, [sacLine(250, 20)]);
        app(ReceivingService::class)->receiveGoods($purchase, [$purchase->items->first()->id => 20], $this->admin);

        $payments = app(SupplierPaymentService::class);
        $reads = app(SupplierService::class);

        expect($reads->getOutstandingBalance($supplier->fresh()))->toBe(5000.0);

        $payment = $payments->record($this->admin, $supplier, $purchase, 2000, 'cash', now()->toDateString())['payment'];
        $payments->confirm($payment->fresh(), $this->admin);

        expect($reads->getOutstandingBalance($supplier->fresh()))->toBe(3000.0)
            ->and(CashTransaction::where('transaction_type', CashTransaction::TYPE_SUPPLIER_PAYMENT)->count())->toBe(1, 'the FIRST and only cash row of the whole loop');

        $payments->reverse($payment->fresh(), $this->admin, 'fixture reversal');

        expect($reads->getOutstandingBalance($supplier->fresh()))->toBe(5000.0)
            ->and(CashTransaction::where('transaction_type', CashTransaction::TYPE_SUPPLIER_PAYMENT)->count())->toBe(2, 'the debit + its counter-row — still no cash from receiving');
    });

    it('the Phase 2 deactivation guard becomes MEANINGFUL: a supplier with an accrued balance cannot be deactivated; once settled to zero, it can', function () {
        $supplier = Supplier::factory()->create();
        $purchase = sacPurchase($supplier, [sacLine(250, 4)]);
        app(ReceivingService::class)->receiveGoods($purchase, [$purchase->items->first()->id => 4], $this->admin);

        try {
            app(SupplierService::class)->deactivate($supplier->fresh());
            $this->fail('a supplier we owe must not be deactivatable');
        } catch (ValidationException $e) {
            expect($e->errors()['is_active'][0])->toContain('outstanding balance')
                ->toContain('1,000.00');
        }

        expect($supplier->fresh()->is_active)->toBeTrue();

        // Settle in full through the REAL payment flow → deactivation succeeds.
        $payments = app(SupplierPaymentService::class);
        $payment = $payments->record($this->admin, $supplier, $purchase, 1000, 'cash', now()->toDateString())['payment'];
        $payments->confirm($payment->fresh(), $this->admin);

        expect((float) $supplier->fresh()->outstanding_balance)->toBe(0.0);

        app(SupplierService::class)->deactivate($supplier->fresh());

        expect($supplier->fresh()->is_active)->toBeFalse('the guard that waited three phases now protects real money');
    });
});
