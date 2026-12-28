<?php

use App\Modules\Catalog\Http\Livewire\Products\ProductCreate;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductPrice;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Catalog\Services\PriceService;
use App\Modules\Catalog\Services\ProductService;
use App\Modules\Organization\Models\Branch;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
});

describe('price at product setup (owner request, 2026-12-28)', function () {
    it('creates the product AND its one product-level price in one step', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $product = app(ProductService::class)->create([
            'code' => 'D-PRICE-1',
            'name' => 'Priced Dress',
            'description' => null,
            'category' => 'Dresses',
            'sizes' => ['32', '34', '36'],
            'standard_price' => 1200.0,
            'minimum_price' => 950.0,
        ]);

        // One ACTIVE price row at the PRODUCT level (product_size_id null) —
        // every size of the product sells at it, size-wise pricing never needed.
        $price = ProductPrice::query()
            ->where('product_id', $product->id)
            ->whereNull('product_size_id')
            ->whereNull('effective_to')
            ->first();

        expect($price)->not()->toBeNull();
        expect((float) $price->standard_price)->toBe(1200.0);
        expect((float) $price->minimum_price)->toBe(950.0);

        // Resolution: every size resolves to that product-level price.
        $service = app(PriceService::class);

        foreach ($product->fresh('sizes')->sizes as $size) {
            expect($service->getCurrentPrice($product, $size)->id)->toBe($price->id);
        }
    });

    it('rejects a minimum price higher than the standard price', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        expect(fn () => app(ProductService::class)->create([
            'code' => 'D-PRICE-2',
            'name' => 'Bad Price Dress',
            'sizes' => ['32'],
            'standard_price' => 500.0,
            'minimum_price' => 900.0,
        ]))->toThrow(ValidationException::class);

        // Nothing persisted — the price write shares the product transaction.
        expect(Product::where('code', 'D-PRICE-2')->exists())->toBeFalse();
    });

    it('still creates fine without a price (the optional path is intact)', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $product = app(ProductService::class)->create([
            'code' => 'D-PRICE-3',
            'name' => 'Unpriced Dress',
            'sizes' => ['32'],
        ]);

        expect(ProductPrice::where('product_id', $product->id)->exists())->toBeFalse();
    });
});

describe('product create screen — sizes and price wiring', function () {
    it('explodes a comma-separated size entry into separate sizes', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        Livewire::test(ProductCreate::class)
            ->set('newSize', '32,34,36')
            ->call('addSize')
            ->assertSet('sizes', ['32', '34', '36']);

        // The original "one size per Enter" pattern still works.
        Livewire::test(ProductCreate::class)
            ->set('newSize', '40')
            ->call('addSize')
            ->assertSet('sizes', ['40']);
    });

    it('trims whitespace around exploded size labels and drops duplicates', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        Livewire::test(ProductCreate::class)
            ->set('newSize', ' 32 , 34 , 34 ')
            ->call('addSize')
            ->assertSet('sizes', ['32', '34']);
    });

    it('keeps the input when one label breaks the 20-character ceiling', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        Livewire::test(ProductCreate::class)
            ->set('newSize', '32,XXXXXXXXXXXXXXXXXXXXXXXXXXXX')
            ->call('addSize')
            ->assertHasErrors(['newSize'])
            ->assertSet('sizes', []);
    });

    it('creates the product with sizes AND its price from the form', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        Livewire::test(ProductCreate::class)
            ->set('code', 'D-FORM-1')
            ->set('name', 'Form Dress')
            ->set('category', 'Dresses')
            ->set('standard_price', '1200')
            ->set('minimum_price', '950')
            ->set('newSize', '32,34,36')
            ->call('addSize')
            ->call('create')
            ->assertHasNoErrors();

        $product = Product::where('code', 'D-FORM-1')->firstOrFail();

        expect(ProductSize::where('product_id', $product->id)->count())->toBe(3);

        $price = ProductPrice::query()
            ->where('product_id', $product->id)
            ->whereNull('product_size_id')
            ->whereNull('effective_to')
            ->first();

        expect($price)->not()->toBeNull();
        expect((float) $price->standard_price)->toBe(1200.0);
    });

    it('blocks the form when the price fields fail their rules', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        Livewire::test(ProductCreate::class)
            ->set('code', 'D-FORM-2')
            ->set('name', 'Form Dress 2')
            ->set('standard_price', '500')
            ->set('minimum_price', '900')
            ->set('newSize', '32')
            ->call('addSize')
            ->call('create')
            ->assertHasErrors(['minimum_price']);

        expect(Product::where('code', 'D-FORM-2')->exists())->toBeFalse();
    });
});
