<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductPrice;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Catalog\Services\PriceService;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Purchasing\Http\Livewire\Purchases\PurchaseCreate;
use App\Modules\Purchasing\Http\Livewire\Purchases\PurchaseEdit;
use App\Modules\Purchasing\Http\Livewire\Purchases\PurchaseView;
use App\Modules\Purchasing\Http\Livewire\Receiving\ReceiveGoods;
use App\Modules\Purchasing\Models\GoodsReceipt;
use App\Modules\Purchasing\Models\Purchase;
use App\Modules\Purchasing\Models\PurchaseItem;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Services\PurchasingService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
});

/**
 * Helper: a product with three active sizes — the deferred-size scenario.
 */
function sizedProduct(): Product
{
    $product = Product::factory()->create();

    foreach (['32', '34', '36'] as $label) {
        ProductSize::factory()->forProduct($product)->create(['size_label' => $label]);
    }

    return $product->fresh('sizes');
}

/**
 * Helper: a draft purchase whose single line carries NO size — the buyer
 * knew "50 pcs" but not the breakdown yet.
 */
function draftPurchaseWithSizelessLine(int $qty = 50, float $cost = 400.00, ?Product $product = null): Purchase
{
    test()->actingAs(adminUser());

    $supplier = Supplier::factory()->create();
    $fiscalYear = FiscalYear::active()->first();

    return app(PurchasingService::class)->createPurchase([
        'supplier_id' => $supplier->id,
        'fiscal_year_id' => $fiscalYear->id,
        'purchase_date' => '2025-08-15',
        'items' => [
            ['product_id' => ($product ?? sizedProduct())->id, 'ordered_quantity' => $qty, 'unit_cost' => $cost],
        ],
    ])->fresh('items');
}

describe('purchase size assignment — service', function () {
    it('splits a sizeless line across sizes at the same unit cost and keeps the remainder unassigned', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $product = sizedProduct();
        $purchase = draftPurchaseWithSizelessLine(50, 400.00, $product);
        $line = $purchase->items->first();

        $size32 = $product->sizes->firstWhere('size_label', '32');
        $size34 = $product->sizes->firstWhere('size_label', '34');

        $result = app(PurchasingService::class)->splitItemSizes($purchase, $line->id, [
            $size32->id => 25,
            $size34->id => 15,
        ])->fresh('items');

        expect($result->items->count())->toBe(3);

        $row32 = $result->items->firstWhere('product_size_id', $size32->id);
        expect($row32->ordered_quantity)->toBe(25)
            ->and((float) $row32->unit_cost)->toBe(400.00);

        $leftover = $result->items->firstWhere('product_size_id', null);
        expect($leftover->ordered_quantity)->toBe(10)
            ->and($leftover->received_quantity)->toBe(0);

        // The redistribution keeps the ordered total unchanged.
        expect((float) $result->total_cost)->toBe(50 * 400.00);
    });

    it('removes the sizeless row when the distribution covers the whole quantity', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $product = sizedProduct();
        $purchase = draftPurchaseWithSizelessLine(50, 400.00, $product);
        $line = $purchase->items->first();

        $size32 = $product->sizes->firstWhere('size_label', '32');
        $size34 = $product->sizes->firstWhere('size_label', '34');

        $result = app(PurchasingService::class)->splitItemSizes($purchase, $line->id, [
            $size32->id => 25,
            $size34->id => 25,
        ])->fresh('items');

        expect($result->items->count())->toBe(2)
            ->and($result->items->filter(fn ($i) => $i->product_size_id === null))->toBeEmpty()
            ->and($result->sizeAssignmentPendingCount())->toBe(0);
    });

    it('lets the leftover unassigned row be split again later', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $product = sizedProduct();
        $purchase = draftPurchaseWithSizelessLine(50, 400.00, $product);
        $line = $purchase->items->first();
        $service = app(PurchasingService::class);

        $size32 = $product->sizes->firstWhere('size_label', '32');
        $size34 = $product->sizes->firstWhere('size_label', '34');

        $first = $service->splitItemSizes($purchase, $line->id, [$size32->id => 25])->fresh('items');
        $leftover = $first->items->firstWhere('product_size_id', null);

        expect($leftover->ordered_quantity)->toBe(25);

        $second = $service->splitItemSizes($purchase, $leftover->id, [$size34->id => 25])->fresh('items');

        expect($second->items->count())->toBe(2)
            ->and($second->items->filter(fn ($i) => $i->product_size_id === null))->toBeEmpty();
    });

    it('rejects a distribution that exceeds the ordered quantity', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $product = sizedProduct();
        $purchase = draftPurchaseWithSizelessLine(50, 400.00, $product);
        $line = $purchase->items->first();

        $size32 = $product->sizes->firstWhere('size_label', '32');
        $size34 = $product->sizes->firstWhere('size_label', '34');

        expect(fn () => app(PurchasingService::class)->splitItemSizes($purchase, $line->id, [
            $size32->id => 40,
            $size34->id => 20,
        ]))->toThrow(ValidationException::class);

        expect($purchase->fresh('items')->items->count())->toBe(1)
            ->and($purchase->fresh('items')->items->first()->ordered_quantity)->toBe(50);
    });

    it('rejects a size that belongs to another product', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $purchase = draftPurchaseWithSizelessLine();
        $line = $purchase->items->first();
        $foreignSize = ProductSize::factory()->create();

        expect(fn () => app(PurchasingService::class)->splitItemSizes($purchase, $line->id, [
            $foreignSize->id => 10,
        ]))->toThrow(ValidationException::class);
    });

    it('refuses to split a line that is already being received', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $product = sizedProduct();
        $purchase = draftPurchaseWithSizelessLine(50, 400.00, $product);
        $purchase->items->first()->update(['received_quantity' => 5]);

        $size32 = $product->sizes->firstWhere('size_label', '32');

        expect(fn () => app(PurchasingService::class)->splitItemSizes(
            $purchase,
            $purchase->fresh('items')->items->first()->id,
            [$size32->id => 10],
        ))->toThrow(ValidationException::class);
    });

    it('refuses to split a purchase that is past confirming', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $product = sizedProduct();
        $purchase = draftPurchaseWithSizelessLine(50, 400.00, $product);
        $purchase->update(['status' => Purchase::STATUS_RECEIVED]);

        $size32 = $product->sizes->firstWhere('size_label', '32');

        expect(fn () => app(PurchasingService::class)->splitItemSizes(
            $purchase,
            $purchase->fresh('items')->items->first()->id,
            [$size32->id => 10],
        ))->toThrow(ValidationException::class);
    });

    it('counts only sizeless lines of sized products as pending', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        // A product without any sizes at all never blocks receiving.
        $plain = Product::factory()->create();
        $purchase = draftPurchaseWithSizelessLine(10, 100.00, $plain);

        expect($purchase->sizeAssignmentPendingCount())->toBe(0);
    });
});

describe('purchase quick entry — create screen', function () {
    it('adds cart lines with size, purchase price and sales price, keeping the product for the next size', function () {
        $admin = adminUser();
        $product = sizedProduct();
        $size32 = $product->sizes->firstWhere('size_label', '32');
        $size34 = $product->sizes->firstWhere('size_label', '34');

        Livewire::actingAs($admin)
            ->test(PurchaseCreate::class)
            ->set('newProduct', (string) $product->id)
            ->set('newSize', (string) $size32->id)
            ->set('newQty', '25')
            ->set('newCost', '400')
            ->set('newSalesPrice', '500')
            ->call('addLine')
            ->assertSet('items.0.product_id', (string) $product->id)
            ->assertSet('items.0.product_size_id', (string) $size32->id)
            ->assertSet('items.0.ordered_quantity', '25')
            ->assertSet('items.0.unit_cost', '400')
            ->assertSet('items.0.sales_price', '500')
            // The product and both prices stay — the next size is two
            // fields away; size and quantity reset for the new line.
            ->assertSet('newProduct', (string) $product->id)
            ->assertSet('newSize', '')
            ->assertSet('newQty', '')
            ->assertSet('newCost', '400')
            ->assertSet('newSalesPrice', '500')
            ->set('newSize', (string) $size34->id)
            ->set('newQty', '25')
            ->call('addLine')
            ->assertSet('items.1.product_size_id', (string) $size34->id)
            ->assertSet('items.1.unit_cost', '400')
            ->assertSet('items.1.sales_price', '500')
            // The grand total is purchase cost only — 50 pcs × 400.
            ->assertSet('grandTotal', '20000.00');
    });

    it('rejects an incomplete quick-add entry without adding a line', function () {
        $admin = adminUser();

        Livewire::actingAs($admin)
            ->test(PurchaseCreate::class)
            ->set('newProduct', '')
            ->set('newQty', '5')
            ->call('addLine')
            ->assertHasErrors(['newProduct'])
            ->assertSet('items', []);
    });

    it('saves a draft purchase whose line already carries its size, and applies the sales price', function () {
        $admin = adminUser();
        $supplier = Supplier::factory()->create();
        $fiscalYear = FiscalYear::active()->first();
        $product = sizedProduct();
        $size32 = $product->sizes->firstWhere('size_label', '32');

        Livewire::actingAs($admin)
            ->test(PurchaseCreate::class)
            ->set('supplier_id', $supplier->id)
            ->set('fiscal_year_id', $fiscalYear->id)
            ->set('purchase_date', '2025-08-15')
            ->set('newProduct', (string) $product->id)
            ->set('newSize', (string) $size32->id)
            ->set('newQty', '50')
            ->set('newCost', '400')
            ->set('newSalesPrice', '500')
            ->call('addLine')
            ->call('save')
            ->assertHasNoErrors();

        $purchase = Purchase::first();
        $item = $purchase->items->first();

        expect($purchase->status)->toBe(Purchase::STATUS_DRAFT)
            ->and($item->product_size_id)->toBe((int) $size32->id)
            ->and((float) $item->unit_cost)->toBe(400.00)
            // A draft is NOT the final purchase: nothing is received yet —
            // goods only land the moment the purchase is finalized.
            ->and(GoodsReceipt::count())->toBe(0)
            ->and($purchase->items->first()->received_quantity)->toBe(0);

        // The buying moment set the selling price: a size-specific active
        // price with standard = minimum = the entered sales price.
        $price = app(PriceService::class)->getCurrentPrice($product, $size32);

        expect($price)->not->toBeNull()
            ->and((float) $price->standard_price)->toBe(500.00)
            ->and((float) $price->minimum_price)->toBe(500.00);
    });

    it('creates, confirms and receives in one action — goods are in stock the moment the purchase is final', function () {
        $admin = adminUser();
        $supplier = Supplier::factory()->create();
        $fiscalYear = FiscalYear::active()->first();
        $product = sizedProduct();
        $size32 = $product->sizes->firstWhere('size_label', '32');

        Livewire::actingAs($admin)
            ->test(PurchaseCreate::class)
            ->set('supplier_id', $supplier->id)
            ->set('fiscal_year_id', $fiscalYear->id)
            ->set('purchase_date', '2025-08-15')
            ->set('newProduct', (string) $product->id)
            ->set('newSize', (string) $size32->id)
            ->set('newQty', '50')
            ->set('newCost', '400')
            ->set('newSalesPrice', '500')
            ->call('addLine')
            ->call('saveAndConfirm')
            ->assertHasNoErrors();

        $purchase = Purchase::first();

        expect($purchase->status)->toBe(Purchase::STATUS_RECEIVED)
            ->and($purchase->items->first()->product_size_id)->toBe((int) $size32->id)
            ->and($purchase->items->first()->received_quantity)->toBe(50)
            ->and((float) app(PriceService::class)->getCurrentPrice($product, $size32)->standard_price)->toBe(500.00);

        // The extra step is gone: the finalize click itself produced the
        // goods receipt, one garment identity (with barcode) per piece and
        // the goods_receipt stock movement.
        $receipt = GoodsReceipt::first();

        expect(GoodsReceipt::count())->toBe(1)
            ->and($receipt->purchase_id)->toBe($purchase->id)
            ->and($receipt->received_by)->toBe($admin->id)
            ->and($receipt->total_received_quantity)->toBe(50)
            ->and(Garment::where('purchase_id', $purchase->id)->count())->toBe(50)
            ->and(Garment::where('purchase_id', $purchase->id)->whereNull('barcode')->count())->toBe(0)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_GOODS_RECEIPT)
                ->where('reference_type', 'purchase')->where('reference_id', $purchase->id)->count())->toBe(50);

        // The supplier accrual booked by the auto-receive: 50 pcs × 400.00.
        expect((float) $supplier->fresh()->outstanding_balance)->toBe(20000.00);
    });
});

describe('purchase one-step entry — size and sales price decided on the cart', function () {
    it('requires a size for a product that has sizes', function () {
        $admin = adminUser();
        $product = sizedProduct();

        Livewire::actingAs($admin)
            ->test(PurchaseCreate::class)
            ->set('newProduct', (string) $product->id)
            ->set('newQty', '10')
            ->set('newCost', '400')
            ->set('newSalesPrice', '500')
            ->call('addLine')
            ->assertHasErrors(['newSize'])
            ->assertSet('items', []);
    });

    it('adds a sizeless line for a product without sizes and prices it at product level', function () {
        $admin = adminUser();
        $supplier = Supplier::factory()->create();
        $fiscalYear = FiscalYear::active()->first();
        $plain = Product::factory()->create(); // no sizes at all

        Livewire::actingAs($admin)
            ->test(PurchaseCreate::class)
            ->set('supplier_id', $supplier->id)
            ->set('fiscal_year_id', $fiscalYear->id)
            ->set('purchase_date', '2025-08-15')
            ->set('newProduct', (string) $plain->id)
            ->set('newQty', '10')
            ->set('newCost', '100')
            ->set('newSalesPrice', '150')
            ->call('addLine')
            ->assertHasNoErrors()
            ->call('save')
            ->assertHasNoErrors();

        $item = Purchase::first()->items->first();

        expect($item->product_size_id)->toBeNull();

        // No size on the line → the price lands on the product level.
        $price = app(PriceService::class)->getCurrentPrice($plain);

        expect($price)->not->toBeNull()
            ->and((float) $price->standard_price)->toBe(150.00)
            ->and((float) $price->minimum_price)->toBe(150.00);
    });

    it('prefills the sales price from the current price and resets the row when a product is picked', function () {
        $admin = adminUser();
        $product = sizedProduct();

        ProductPrice::factory()->forProduct($product)->create([
            'standard_price' => 550.00,
            'minimum_price' => 500.00,
        ]);

        Livewire::actingAs($admin)
            ->test(PurchaseCreate::class)
            ->set('newQty', '5')
            ->set('newCost', '400')
            ->set('newProduct', (string) $product->id)
            ->assertSet('newSalesPrice', '550.00')
            ->assertSet('newQty', '')
            ->assertSet('newCost', '')
            ->assertSet('newSize', '');
    });

    it('rejects a size picked from another product', function () {
        $admin = adminUser();
        $product = sizedProduct();
        $foreignSize = ProductSize::factory()->create(); // belongs to a different product

        Livewire::actingAs($admin)
            ->test(PurchaseCreate::class)
            ->set('newProduct', (string) $product->id)
            ->set('newSize', (string) $foreignSize->id)
            ->set('newQty', '10')
            ->set('newCost', '400')
            ->set('newSalesPrice', '500')
            ->call('addLine')
            ->assertHasErrors(['newSize'])
            ->assertSet('items', []);
    });

    it('refuses two different sales prices for the same product and size', function () {
        $admin = adminUser();
        $supplier = Supplier::factory()->create();
        $fiscalYear = FiscalYear::active()->first();
        $product = sizedProduct();
        $size32 = $product->sizes->firstWhere('size_label', '32');

        Livewire::actingAs($admin)
            ->test(PurchaseCreate::class)
            ->set('supplier_id', $supplier->id)
            ->set('fiscal_year_id', $fiscalYear->id)
            ->set('purchase_date', '2025-08-15')
            ->set('newProduct', (string) $product->id)
            ->set('newSize', (string) $size32->id)
            ->set('newQty', '25')
            ->set('newCost', '400')
            ->set('newSalesPrice', '500')
            ->call('addLine')
            ->set('newSize', (string) $size32->id)
            ->set('newQty', '25')
            ->set('newSalesPrice', '520')
            ->call('addLine')
            ->call('save')
            ->assertHasErrors(['items.1.sales_price']);

        // The conflict aborts the whole purchase — nothing was created.
        expect(Purchase::count())->toBe(0);
    });

    it('moves the selling price when a later purchase buys the same size at a new price', function () {
        $admin = adminUser();
        $supplier = Supplier::factory()->create();
        $fiscalYear = FiscalYear::active()->first();
        $product = sizedProduct();
        $size32 = $product->sizes->firstWhere('size_label', '32');

        $buyAt = function (string $salesPrice) use ($admin, $supplier, $fiscalYear, $product, $size32) {
            Livewire::actingAs($admin)
                ->test(PurchaseCreate::class)
                ->set('supplier_id', $supplier->id)
                ->set('fiscal_year_id', $fiscalYear->id)
                ->set('purchase_date', '2025-08-15')
                ->set('newProduct', (string) $product->id)
                ->set('newSize', (string) $size32->id)
                ->set('newQty', '10')
                ->set('newCost', '400')
                ->set('newSalesPrice', $salesPrice)
                ->call('addLine')
                ->call('save')
                ->assertHasNoErrors();
        };

        $buyAt('500');
        $first = app(PriceService::class)->getCurrentPrice($product, $size32);
        expect((float) $first->standard_price)->toBe(500.00);

        $buyAt('520');
        $second = app(PriceService::class)->getCurrentPrice($product, $size32);
        expect((float) $second->standard_price)->toBe(520.00)
            // History preserved: the earlier price row is closed, not deleted.
            ->and(ProductPrice::forProduct($product->id)->forSize($size32->id)->count())->toBe(2);
    });

    it('does not duplicate the price row when re-ordering at the unchanged price', function () {
        $admin = adminUser();
        $supplier = Supplier::factory()->create();
        $fiscalYear = FiscalYear::active()->first();
        $product = sizedProduct();
        $size32 = $product->sizes->firstWhere('size_label', '32');

        $buyAt = function () use ($admin, $supplier, $fiscalYear, $product, $size32) {
            Livewire::actingAs($admin)
                ->test(PurchaseCreate::class)
                ->set('supplier_id', $supplier->id)
                ->set('fiscal_year_id', $fiscalYear->id)
                ->set('purchase_date', '2025-08-15')
                ->set('newProduct', (string) $product->id)
                ->set('newSize', (string) $size32->id)
                ->set('newQty', '10')
                ->set('newCost', '400')
                ->set('newSalesPrice', '500')
                ->call('addLine')
                ->call('save')
                ->assertHasNoErrors();
        };

        $buyAt();
        $buyAt();

        expect(ProductPrice::forProduct($product->id)->forSize($size32->id)->count())->toBe(1);
    });

    it('lets the service reject a size that does not belong to the product', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $supplier = Supplier::factory()->create();
        $fiscalYear = FiscalYear::active()->first();
        $product = Product::factory()->create();
        $foreignSize = ProductSize::factory()->create();

        expect(fn () => app(PurchasingService::class)->createPurchase([
            'supplier_id' => $supplier->id,
            'fiscal_year_id' => $fiscalYear->id,
            'purchase_date' => '2025-08-15',
            'items' => [
                ['product_id' => $product->id, 'product_size_id' => $foreignSize->id, 'ordered_quantity' => 10, 'unit_cost' => 100.0],
            ],
        ]))->toThrow(ValidationException::class);
    });

    it('shows no size-assignment banner when every line was entered with its size', function () {
        $admin = adminUser();
        $supplier = Supplier::factory()->create();
        $fiscalYear = FiscalYear::active()->first();
        $product = sizedProduct();
        $size32 = $product->sizes->firstWhere('size_label', '32');

        Livewire::actingAs($admin)
            ->test(PurchaseCreate::class)
            ->set('supplier_id', $supplier->id)
            ->set('fiscal_year_id', $fiscalYear->id)
            ->set('purchase_date', '2025-08-15')
            ->set('newProduct', (string) $product->id)
            ->set('newSize', (string) $size32->id)
            ->set('newQty', '50')
            ->set('newCost', '400')
            ->set('newSalesPrice', '500')
            ->call('addLine')
            ->call('saveAndConfirm')
            ->assertHasNoErrors();

        $response = $this->actingAs($admin)->get(route('purchases.show', Purchase::first()));

        $response->assertStatus(200);
        $response->assertDontSee('Size assignment pending');
        $response->assertDontSee('Assign sizes');
    });
});

describe('purchase invoice — deferred size assignment', function () {
    it('shows the size-assignment banner and the assign action for a sizeless line', function () {
        $admin = adminUser();
        $purchase = draftPurchaseWithSizelessLine();

        $response = $this->actingAs($admin)->get(route('purchases.show', $purchase));

        $response->assertStatus(200);
        $response->assertSee('Size assignment pending');
        $response->assertSee('Assign sizes');
        $response->assertSee('Unassigned');
    });

    it('assigns sizes from the invoice and keeps the same price on every row', function () {
        $admin = adminUser();
        $product = sizedProduct();
        $purchase = draftPurchaseWithSizelessLine(50, 400.00, $product);
        $line = $purchase->items->first();

        $size32 = $product->sizes->firstWhere('size_label', '32');
        $size34 = $product->sizes->firstWhere('size_label', '34');

        Livewire::actingAs($admin)
            ->test(PurchaseView::class, ['purchase' => $purchase])
            ->call('startSplit', $line->id)
            ->assertSet('splittingItemId', $line->id)
            ->set('splitQuantities.'.$size32->id, '25')
            ->set('splitQuantities.'.$size34->id, '25')
            ->call('saveSplit')
            ->assertHasNoErrors();

        $items = $purchase->fresh('items')->items;

        expect($items->count())->toBe(2)
            ->and($items->filter(fn ($i) => $i->product_size_id === null))->toBeEmpty();

        foreach ($items as $item) {
            expect((float) $item->unit_cost)->toBe(400.00);
        }
    });

    it('keeps the unassigned remainder splittable again', function () {
        $admin = adminUser();
        $product = sizedProduct();
        $purchase = draftPurchaseWithSizelessLine(50, 400.00, $product);
        $line = $purchase->items->first();

        $size32 = $product->sizes->firstWhere('size_label', '32');

        Livewire::actingAs($admin)
            ->test(PurchaseView::class, ['purchase' => $purchase])
            ->call('startSplit', $line->id)
            ->set('splitQuantities.'.$size32->id, '25')
            ->call('saveSplit')
            ->assertHasNoErrors();

        $leftover = $purchase->fresh('items')->items->firstWhere('product_size_id', null);

        expect($leftover->ordered_quantity)->toBe(25);
    });

    it('confirms and auto-receives a fully-sized draft straight from the invoice', function () {
        $admin = adminUser();
        $product = sizedProduct();
        $size32 = $product->sizes->firstWhere('size_label', '32');

        test()->actingAs($admin);

        $purchase = app(PurchasingService::class)->createPurchase([
            'supplier_id' => Supplier::factory()->create()->id,
            'fiscal_year_id' => FiscalYear::active()->first()->id,
            'purchase_date' => '2025-08-15',
            'items' => [
                ['product_id' => $product->id, 'product_size_id' => $size32->id, 'ordered_quantity' => 20, 'unit_cost' => 400.00],
            ],
        ])->fresh(['items', 'supplier']);

        Livewire::actingAs($admin)
            ->test(PurchaseView::class, ['purchase' => $purchase])
            ->call('confirm')
            ->assertHasNoErrors();

        expect($purchase->fresh()->status)->toBe(Purchase::STATUS_RECEIVED)
            ->and($purchase->items->first()->fresh()->received_quantity)->toBe(20)
            ->and(GoodsReceipt::count())->toBe(1)
            ->and(GoodsReceipt::first()->total_received_quantity)->toBe(20)
            ->and(Garment::where('purchase_id', $purchase->id)->count())->toBe(20);
    });

    it('refuses to confirm a draft whose sized line still has no size — it stays a draft', function () {
        $admin = adminUser();
        $purchase = draftPurchaseWithSizelessLine();

        Livewire::actingAs($admin)
            ->test(PurchaseView::class, ['purchase' => $purchase])
            ->call('confirm')
            ->assertHasErrors(['purchase']);

        // The refusal happens BEFORE confirming: the purchase keeps its
        // draft state (its sizes can still be assigned on the invoice, the
        // legacy path) instead of landing confirmed-but-unreceivable.
        expect($purchase->fresh()->status)->toBe(Purchase::STATUS_DRAFT)
            ->and(GoodsReceipt::count())->toBe(0);
    });

    it('blocks receiving on a line that still needs sizes', function () {
        $admin = adminUser();
        $purchase = draftPurchaseWithSizelessLine();
        app(PurchasingService::class)->confirmPurchase($purchase);

        $line = $purchase->fresh('items')->items->first();

        Livewire::actingAs($admin)
            ->test(ReceiveGoods::class, ['purchase' => $purchase->fresh()])
            ->set('receivedQuantities.'.$line->id, '10')
            ->call('receive')
            ->assertHasErrors(['receivedQuantities.'.$line->id]);
    });

    it('receives normally once the sizes are assigned', function () {
        $admin = adminUser();
        $product = sizedProduct();
        $purchase = draftPurchaseWithSizelessLine(50, 400.00, $product);

        $size32 = $product->sizes->firstWhere('size_label', '32');
        $size34 = $product->sizes->firstWhere('size_label', '34');

        app(PurchasingService::class)->splitItemSizes($purchase, $purchase->items->first()->id, [
            $size32->id => 25,
            $size34->id => 25,
        ]);

        app(PurchasingService::class)->confirmPurchase($purchase);

        $row32 = $purchase->fresh('items')->items->firstWhere('product_size_id', $size32->id);

        Livewire::actingAs($admin)
            ->test(ReceiveGoods::class, ['purchase' => $purchase->fresh()])
            ->set('receivedQuantities.'.$row32->id, '10')
            ->call('receive')
            ->assertHasNoErrors();

        expect(GoodsReceipt::count())->toBe(1);
    });
});

describe('purchase edit — ghost rows', function () {
    it('drops untouched ghost rows when saving the edit form', function () {
        $admin = adminUser();
        $purchase = draftPurchaseWithSizelessLine();

        Livewire::actingAs($admin)
            ->test(PurchaseEdit::class, ['purchase' => $purchase])
            ->call('addItem')
            ->assertSet('items.1.product_id', '')
            ->call('update')
            ->assertHasNoErrors();

        expect($purchase->fresh('items')->items->count())->toBe(1);
    });

    it('confirms and auto-receives from the edit screen too', function () {
        $admin = adminUser();
        $product = sizedProduct();
        $size32 = $product->sizes->firstWhere('size_label', '32');

        test()->actingAs($admin);

        $purchase = app(PurchasingService::class)->createPurchase([
            'supplier_id' => Supplier::factory()->create()->id,
            'fiscal_year_id' => FiscalYear::active()->first()->id,
            'purchase_date' => '2025-08-15',
            'items' => [
                ['product_id' => $product->id, 'product_size_id' => $size32->id, 'ordered_quantity' => 10, 'unit_cost' => 250.00],
            ],
        ])->fresh('items');

        Livewire::actingAs($admin)
            ->test(PurchaseEdit::class, ['purchase' => $purchase])
            ->call('confirm')
            ->assertHasNoErrors();

        expect($purchase->fresh()->status)->toBe(Purchase::STATUS_RECEIVED)
            ->and(GoodsReceipt::count())->toBe(1)
            ->and(Garment::where('purchase_id', $purchase->id)->count())->toBe(10);
    });
});
