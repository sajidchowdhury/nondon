<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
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
    it('adds lines through the quick-add bar and clears it for the next product', function () {
        $admin = adminUser();
        $product = sizedProduct();

        Livewire::actingAs($admin)
            ->test(PurchaseCreate::class)
            ->set('newProduct', (string) $product->id)
            ->set('newQty', '50')
            ->set('newCost', '400')
            ->call('addLine')
            ->assertSet('items.0.product_id', (string) $product->id)
            ->assertSet('items.0.ordered_quantity', '50')
            ->assertSet('newProduct', '')
            ->assertSet('newQty', '')
            ->assertSet('newCost', '');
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

    it('saves a draft purchase with sizeless lines', function () {
        $admin = adminUser();
        $supplier = Supplier::factory()->create();
        $fiscalYear = FiscalYear::active()->first();
        $product = sizedProduct();

        Livewire::actingAs($admin)
            ->test(PurchaseCreate::class)
            ->set('supplier_id', $supplier->id)
            ->set('fiscal_year_id', $fiscalYear->id)
            ->set('purchase_date', '2025-08-15')
            ->set('newProduct', (string) $product->id)
            ->set('newQty', '50')
            ->set('newCost', '400')
            ->call('addLine')
            ->call('save')
            ->assertHasNoErrors();

        $purchase = Purchase::first();

        expect($purchase->status)->toBe(Purchase::STATUS_DRAFT)
            ->and($purchase->items->count())->toBe(1)
            ->and($purchase->items->first()->product_size_id)->toBeNull();
    });

    it('creates and confirms in one action', function () {
        $admin = adminUser();
        $supplier = Supplier::factory()->create();
        $fiscalYear = FiscalYear::active()->first();
        $product = sizedProduct();

        Livewire::actingAs($admin)
            ->test(PurchaseCreate::class)
            ->set('supplier_id', $supplier->id)
            ->set('fiscal_year_id', $fiscalYear->id)
            ->set('purchase_date', '2025-08-15')
            ->set('newProduct', (string) $product->id)
            ->set('newQty', '50')
            ->set('newCost', '400')
            ->call('addLine')
            ->call('saveAndConfirm')
            ->assertHasNoErrors();

        expect(Purchase::first()->status)->toBe(Purchase::STATUS_CONFIRMED);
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

    it('confirms a draft purchase directly from the invoice', function () {
        $admin = adminUser();
        $purchase = draftPurchaseWithSizelessLine();

        Livewire::actingAs($admin)
            ->test(PurchaseView::class, ['purchase' => $purchase])
            ->call('confirm')
            ->assertHasNoErrors();

        expect($purchase->fresh()->status)->toBe(Purchase::STATUS_CONFIRMED);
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
});
