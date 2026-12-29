<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductPrice;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Catalog\Services\PriceService;
use App\Modules\Customers\Models\Customer;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Services\StockQueryService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Sales\Http\Livewire\POS\Checkout;
use App\Modules\Sales\Http\Livewire\POS\PointOfSale;
use App\Modules\Sales\Models\SaleInvoice;
use App\Modules\Sales\Services\SaleService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| Boutique POS layout (docs/30) — the mockup applied with the Nondon kit
|--------------------------------------------------------------------------
|
| The SAME PointOfSale/Checkout components drive two markup sets; this file
| pins the boutique additions (one search box → first hit, size chips,
| stepper, grouped discount, hold, customer attach) and the data behind the
| dress wall (one aggregate for the counts, one batched price query, the
| fast movers, the day's numbers) — plus the two bug fixes that rode along:
| the branch-scoped search and the batched price resolution.
*/

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);
    config(['nondon.pos.layout' => 'boutique']);
});

/**
 * A sellable piece of a product (optionally a size) at a branch, with its
 * projection row in sync — the sized sibling of tests/Pest.php's helper.
 */
function boutiqueSizedGarment(Branch $branch, Product $product, ?ProductSize $size = null): Garment
{
    $garment = Garment::factory()
        ->available()
        ->atBranch($branch)
        ->forProduct($product, $size)
        ->create();

    GarmentCurrentStock::where('garment_id', $garment->id)->update([
        'current_branch_id' => $branch->id,
        'current_status' => Garment::STATUS_AVAILABLE,
    ]);

    return $garment->fresh();
}

/** The openCheckout payload shape the boutique POS emits (with the attached customer). */
function boutiquePayload(array $garments, ?Customer $customer = null): array
{
    $items = [];
    foreach ($garments as $garment) {
        $items[] = [
            'garment_id' => $garment->id,
            'barcode' => $garment->barcode,
            'serial' => $garment->fiscal_year_serial,
            'product_name' => $garment->product?->name ?? '(unknown)',
            'size_label' => $garment->productSize?->size_label,
            'standard_price' => '1000.00',
            'applied_discount' => '0.00',
            'final_price' => '1000.00',
            'minimum_price' => '900.00',
            'is_clearance' => false,
            'at_or_below_minimum' => false,
        ];
    }

    return [
        'items' => $items,
        'saleType' => 'retail',
        'customerId' => $customer?->id,
        'customerName' => $customer?->name,
        'customerPhone' => $customer?->phone,
    ];
}

describe('layout switch', function () {
    it('renders the boutique dress wall by default', function () {
        $branch = Branch::where('code', 'B1')->first();
        [$product, $price] = productWithPrice(1000, 900);
        boutiqueSizedGarment($branch, $product);

        // The fast-movers strip only exists once something sold today (pinned below).
        $this->actingAs(salesperson($branch))
            ->get(route('pos.index'))
            ->assertStatus(200)
            ->assertSee('Point of Sale')
            ->assertSee('Dress wall')
            ->assertSee($product->name)
            ->assertDontSee('Complete Sale'); // the collect pane is closed until "Collect"
    });

    it('falls back to the classic two-column screen when the switch says so', function () {
        config(['nondon.pos.layout' => 'classic']);
        $branch = Branch::where('code', 'B1')->first();
        [$product, $price] = productWithPrice(1000, 900);
        boutiqueSizedGarment($branch, $product);

        // An empty cart shows the classic empty line; the checkout button is
        // inside the cart block and appears with the first piece.
        $this->actingAs(salesperson($branch))
            ->get(route('pos.index'))
            ->assertStatus(200)
            ->assertSee('Point of Sale')
            ->assertSee('Search by product or barcode')
            ->assertSee('Scan a barcode or search to add items.')
            ->assertDontSee('Dress wall')
            ->assertDontSee('Proceed to Checkout');

        Livewire::actingAs(salesperson($branch))
            ->test(PointOfSale::class)
            ->call('addByProductAndSize', $product->id, null)
            ->assertSee('Proceed to Checkout');
    });
});

describe('the lookup bar and the header — owner report, 2026-12-29', function () {
    it('shows the title alone: no Retail/Wholesale toggle and no branch-and-today line', function () {
        $branch = Branch::where('code', 'B1')->first();

        $this->actingAs(salesperson($branch))
            ->get(route('pos.index'))
            ->assertStatus(200)
            ->assertSee('Point of Sale')
            ->assertDontSee('Retail')
            ->assertDontSee('Wholesale')
            ->assertDontSee('collected');
    });

    it('feeds the dropdown from /pos/search in Alpine — a keystroke never re-renders the dress wall', function () {
        $branch = Branch::where('code', 'B1')->first();

        $html = $this->actingAs(salesperson($branch))->get(route('pos.index'))->assertStatus(200)->getContent();

        expect($html)->toContain("fetch('".route('pos.search')."?q='")
            ->toContain('@input="search($el.value)"')
            ->toContain('this.$wire.lookupSubmit(value)')                                   // the tag/serial path still goes through the component
            ->toContain('this.$wire.addByProductAndSize(hit.product_id, hit.size_id)')       // one row = product × size, one tap = one piece
            ->not->toContain('wire:model.live')                                              // no Livewire round-trip per keystroke
            ->not->toContain('$wire.searchResults');                                         // the per-piece list is gone from this screen
    });
});

describe('the collect pane renders its payment chips and the note toggle', function () {
    it('shows every active payment method and both note labels — the "Undefined constant noteOpen" crash is gone', function () {
        $branch = Branch::where('code', 'B1')->first();
        [$product, $price] = productWithPrice(1000, 900);
        $garment = boutiqueSizedGarment($branch, $product);

        Livewire::actingAs(salesperson($branch))
            ->test(Checkout::class)
            ->dispatch('openCheckout', boutiquePayload([$garment]))
            ->assertSee('Complete Sale')
            ->assertSee('Collection method')
            ->assertSee('Cash')
            ->assertSee('bKash')
            ->assertSee('Nagad')
            ->assertSee('Card')
            ->assertSee('Add a note (gift wrap, alterations…)')
            ->assertSee('Hide note')
            ->assertSee('e.g. hem shortening by Friday');
    });
});

describe('dress wall data', function () {
    it('builds one tile per product with the sellable count per size at THIS branch', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();
        [$product, $price] = productWithPrice(1000, 900);
        $sizeM = ProductSize::factory()->forProduct($product)->create(['size_label' => 'M']);
        $sizeL = ProductSize::factory()->forProduct($product)->create(['size_label' => 'L']);

        boutiqueSizedGarment($b1, $product, $sizeM);
        boutiqueSizedGarment($b1, $product, $sizeM);
        boutiqueSizedGarment($b1, $product, $sizeL);
        boutiqueSizedGarment($b2, $product, $sizeM);   // another branch — not on this wall's counts
        $sold = boutiqueSizedGarment($b1, $product, $sizeL);
        $sold->update(['current_status' => Garment::STATUS_SOLD]);

        Livewire::actingAs(salesperson($b1))
            ->test(PointOfSale::class)
            ->assertViewHas('tiles', function ($tiles) use ($product, $sizeM, $sizeL) {
                $tile = collect($tiles)->firstWhere('id', $product->id);

                return $tile !== null
                    && $tile['name'] === $product->name
                    && $tile['count'] === 3
                    && $tile['price'] === '1000.00'
                    && collect($tile['sizes'])->firstWhere('id', $sizeM->id)['count'] === 2
                    && collect($tile['sizes'])->firstWhere('id', $sizeL->id)['count'] === 1;
            });
    });

    it('counts sellable pieces per product and size with ONE aggregate query', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();
        [$product] = productWithPrice(1000, 900);
        $size = ProductSize::factory()->forProduct($product)->create();

        boutiqueSizedGarment($b1, $product, $size);
        boutiqueSizedGarment($b1, $product, $size);
        boutiqueSizedGarment($b2, $product, $size);

        $counts = app(StockQueryService::class)->sellableCountsByProductAndSize($b1);

        expect($counts)->toHaveCount(1)
            ->and((int) $counts->first()->cnt)->toBe(2)
            ->and((int) $counts->first()->product_id)->toBe($product->id)
            ->and((int) $counts->first()->product_size_id)->toBe($size->id);
    });

    it('resolves many prices in one query with the same rule as getCurrentPrice', function () {
        $product = Product::factory()->create();
        $size = ProductSize::factory()->forProduct($product)->create();
        ProductPrice::factory()->create([
            'product_id' => $product->id, 'product_size_id' => null, 'standard_price' => 1000, 'minimum_price' => 500,
            'effective_from' => now()->subDays(3), 'effective_to' => null,
        ]);
        ProductPrice::factory()->create([
            'product_id' => $product->id, 'product_size_id' => $size->id, 'standard_price' => 1200, 'minimum_price' => 600,
            'effective_from' => now()->subDays(2), 'effective_to' => null,
        ]);

        $service = app(PriceService::class);
        $map = $service->currentPriceMap([[$product->id, $size->id], [$product->id, null]]);

        expect($map[$product->id.'|'.$size->id]->standard_price)->toBe('1200.00')
            ->and($map[$product->id.'|0']->standard_price)->toBe('1000.00')
            ->and($map[$product->id.'|'.$size->id]->standard_price)->toBe($service->getCurrentPrice($product, $size)->standard_price)
            ->and($service->currentPriceMap([]))->toBe([]);
    });

    it('scopes the search to the branch in SQL — a match behind 30 other-branch matches is still found', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();
        [$product, $price] = productWithPrice(1000, 900);

        for ($i = 0; $i < 30; $i++) {
            boutiqueSizedGarment($b2, $product);
        }
        $mine = boutiqueSizedGarment($b1, $product);

        $component = Livewire::actingAs(salesperson($b1))
            ->test(PointOfSale::class)
            ->set('searchTerm', $product->name)
            ->call('searchProducts');

        $results = collect($component->get('searchResults'));
        expect($results->pluck('garment_id')->values()->all())->toEqual([$mine->id])
            ->and($results->first()['price'])->toBe('1000.00');
    });

    it('lists the fast movers of the day and the cashier\'s own numbers', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $salesperson = salesperson($b1);
        [$product, $price] = productWithPrice(1000, 900);
        $sold = boutiqueSizedGarment($b1, $product);
        boutiqueSizedGarment($b1, $product);

        $this->actingAs($salesperson);
        app(SaleService::class)->complete($salesperson, $b1, [
            'customer_id' => null,
            'sale_type' => 'retail',
            'items' => [['garment_id' => $sold->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);

        Livewire::actingAs($salesperson)
            ->test(PointOfSale::class)
            ->assertSee('Fast movers today')      // the strip appears with the day's first sale
            ->assertSee($product->name)
            ->assertViewHas('fastMovers', fn ($fm) => count($fm) === 1 && $fm[0]['id'] === $product->id && $fm[0]['sold'] === 1)
            ->assertViewHas('todaySales', 1)
            ->assertViewHas('todayCollected', '1000.00');
    });
});

describe('search row — tag code in, dress out', function () {
    it('adds an exact barcode, else the first search hit, else explains', function () {
        $branch = Branch::where('code', 'B1')->first();
        [$product, $price] = productWithPrice(1000, 900);
        $first = boutiqueSizedGarment($branch, $product);
        $second = boutiqueSizedGarment($branch, $product);

        $component = Livewire::actingAs(salesperson($branch))->test(PointOfSale::class);

        // Exact barcode → that piece.
        $component->call('lookupSubmit', $second->barcode);
        expect(collect($component->get('cartItems'))->pluck('garment_id')->values()->all())->toEqual([$second->id]);

        // A name → the first hit at this branch (the remaining piece).
        $component->call('lookupSubmit', $product->name);
        expect(collect($component->get('cartItems'))->pluck('garment_id')->values()->all())->toEqual([$second->id, $first->id]);

        // Nothing → a named message, the cart untouched.
        $component->call('lookupSubmit', 'zzz-nothing-like-this');
        $component->assertSet('scanInput', 'zzz-nothing-like-this');
        expect($component->get('scanError'))->toContain('No dress matches')
            ->and(count($component->get('cartItems')))->toBe(2);
    });
});

describe('tiles, chips and the stepper', function () {
    it('adds ONE piece per size-chip tap and refuses when that size runs out', function () {
        $branch = Branch::where('code', 'B1')->first();
        [$product, $price] = productWithPrice(1000, 900);
        $sizeM = ProductSize::factory()->forProduct($product)->create(['size_label' => 'M']);
        boutiqueSizedGarment($branch, $product, $sizeM);
        boutiqueSizedGarment($branch, $product, $sizeM);

        $component = Livewire::actingAs(salesperson($branch))->test(PointOfSale::class);

        $component->call('addByProductAndSize', $product->id, $sizeM->id);
        $component->call('addByProductAndSize', $product->id, $sizeM->id);
        expect(count($component->get('cartItems')))->toBe(2);

        $component->call('addByProductAndSize', $product->id, $sizeM->id);
        expect(count($component->get('cartItems')))->toBe(2)
            ->and($component->get('scanError'))->toContain('No more pieces');
    });

    it('adds a sizeless product with a null size', function () {
        $branch = Branch::where('code', 'B1')->first();
        [$product, $price] = productWithPrice(1000, 900);
        boutiqueSizedGarment($branch, $product);

        $component = Livewire::actingAs(salesperson($branch))
            ->test(PointOfSale::class)
            ->call('addByProductAndSize', $product->id, null);

        expect(count($component->get('cartItems')))->toBe(1);
    });

    it('the stepper adds another piece of the SAME size', function () {
        $branch = Branch::where('code', 'B1')->first();
        [$product, $price] = productWithPrice(1000, 900);
        $sizeM = ProductSize::factory()->forProduct($product)->create(['size_label' => 'M']);
        $sizeL = ProductSize::factory()->forProduct($product)->create(['size_label' => 'L']);
        $first = boutiqueSizedGarment($branch, $product, $sizeM);
        boutiqueSizedGarment($branch, $product, $sizeM);
        boutiqueSizedGarment($branch, $product, $sizeL);

        $component = Livewire::actingAs(salesperson($branch))
            ->test(PointOfSale::class)
            ->set('scanInput', $first->barcode)
            ->call('scanBarcode')
            ->call('addAnother', $first->id);

        $cart = collect($component->get('cartItems'));
        expect($cart)->toHaveCount(2)
            ->and($cart->pluck('size_label')->unique()->values()->all())->toEqual(['M']);
    });

    it('a row discount applies to every piece of that product + size, and the floor still holds', function () {
        $branch = Branch::where('code', 'B1')->first();
        [$product, $price] = productWithPrice(1000, 900);
        $sizeM = ProductSize::factory()->forProduct($product)->create(['size_label' => 'M']);
        $first = boutiqueSizedGarment($branch, $product, $sizeM);
        $second = boutiqueSizedGarment($branch, $product, $sizeM);

        $component = Livewire::actingAs(salesperson($branch))
            ->test(PointOfSale::class)
            ->set('scanInput', $first->barcode)->call('scanBarcode')
            ->set('scanInput', $second->barcode)->call('scanBarcode')
            ->set("discountInputs.{$first->id}", '100')
            ->call('applyDiscountToGroup', $first->id);

        $cart = collect($component->get('cartItems'));
        $payable = $cart->reduce(fn ($sum, $row) => bcadd($sum, $row['final_price'], 2), '0.00'); // the public rows carry the net price
        expect($cart->pluck('applied_discount')->unique()->values()->all())->toEqual(['100.00'])
            ->and($payable)->toBe('1800.00');

        $component->set("discountInputs.{$first->id}", '200')
            ->call('applyDiscountToGroup', $first->id)
            ->assertHasErrors(["discount.{$first->id}"]);
    });
});

describe('hold — park a sale without touching the database', function () {
    it('holds, keeps selling, and resumes with nothing lost', function () {
        $branch = Branch::where('code', 'B1')->first();
        [$product, $price] = productWithPrice(1000, 900);
        $g1 = boutiqueSizedGarment($branch, $product);
        $g2 = boutiqueSizedGarment($branch, $product);
        $g3 = boutiqueSizedGarment($branch, $product);

        $component = Livewire::actingAs(salesperson($branch))->test(PointOfSale::class);

        $component->call('holdSale');
        expect($component->get('scanError'))->toContain('Nothing to hold');

        $component->set('scanInput', $g1->barcode)->call('scanBarcode')
            ->set('scanInput', $g2->barcode)->call('scanBarcode')
            ->call('holdSale')
            ->assertSet('cartItems', []);

        expect(count($component->get('heldSales')))->toBe(1)
            ->and(SaleInvoice::count())->toBe(0);

        // Keep selling while the first one waits.
        $component->set('scanInput', $g3->barcode)->call('scanBarcode');
        expect(count($component->get('cartItems')))->toBe(1);

        // Resume: the held pair comes back; the newer single piece is parked in turn.
        $component->call('resumeHeld', 0);
        $cart = collect($component->get('cartItems'));
        expect($cart->pluck('garment_id')->sort()->values()->all())->toEqual(collect([$g1->id, $g2->id])->sort()->values()->all())
            ->and(count($component->get('heldSales')))->toBe(1);

        $component->call('discardHeld', 0);
        expect($component->get('heldSales'))->toBe([]);
    });
});

describe('customer tab', function () {
    it('looks up a customer by phone, attaches her to the sale and hands her to the checkout', function () {
        $branch = Branch::where('code', 'B1')->first();
        $salesperson = salesperson($branch);
        [$product, $price] = productWithPrice(1000, 900);
        $garment = boutiqueSizedGarment($branch, $product);
        $customer = Customer::factory()->walkIn()->create(['phone' => '01711112222', 'name' => 'Alice']);

        $pos = Livewire::actingAs($salesperson)
            ->test(PointOfSale::class)
            ->set('customerPhone', '01711112222')
            ->call('lookupPosCustomer')
            ->assertSet('customerCard.found', true)
            ->assertSet('customerCard.name', 'Alice')
            ->call('attachCustomer')
            ->assertSet('attachedCustomerId', $customer->id)
            ->set('scanInput', $garment->barcode)
            ->call('scanBarcode')
            ->call('proceedToCheckout')
            ->assertDispatched('openCheckout');

        // The checkout takes the attached customer from the payload — no phone re-typing.
        Livewire::actingAs($salesperson)
            ->test(Checkout::class)
            ->assertSet('isOpen', false)
            ->dispatch('openCheckout', boutiquePayload([$garment], $customer))
            ->assertSet('isOpen', true)
            ->assertSet('customerId', $customer->id)
            ->assertSet('foundCustomerName', 'Alice')
            ->assertSet('walkIn', false)
            ->assertSee('Complete Sale');

        $pos->call('detachCustomer')->assertSet('attachedCustomerId', null);
    });

    it('says so when the number is unknown (the record is created at completion)', function () {
        $branch = Branch::where('code', 'B1')->first();

        Livewire::actingAs(salesperson($branch))
            ->test(PointOfSale::class)
            ->set('customerPhone', '01799998888')
            ->call('lookupPosCustomer')
            ->assertSet('customerCard.found', false);
    });
});

describe('collect pane', function () {
    it('closes back to the cart without clearing it, then reopens clean', function () {
        $branch = Branch::where('code', 'B1')->first();
        [$product, $price] = productWithPrice(1000, 900);
        $garment = boutiqueSizedGarment($branch, $product);

        $component = Livewire::actingAs(salesperson($branch))
            ->test(Checkout::class)
            ->dispatch('openCheckout', boutiquePayload([$garment]))
            ->assertSee('Complete Sale')
            ->call('closeCheckout')
            ->assertSet('isOpen', false)
            ->assertDontSee('Complete Sale');

        expect(count($component->get('cartItems')))->toBe(1);

        $component->dispatch('openCheckout', boutiquePayload([$garment]))
            ->assertSet('isOpen', true)
            ->assertSet('payments', [['method' => 'cash', 'amount' => '', 'reference' => null]]);
    });

    it('freezes the change to return at completion and shows it on the celebration card', function () {
        $branch = Branch::where('code', 'B1')->first();
        [$product, $price] = productWithPrice(1000, 900);
        $garment = boutiqueSizedGarment($branch, $product);

        $component = Livewire::actingAs(salesperson($branch))
            ->test(Checkout::class)
            ->dispatch('openCheckout', boutiquePayload([$garment]))
            ->set('walkIn', true)
            ->set('payments', [['method' => 'cash', 'amount' => '1500', 'reference' => null]])
            ->call('completeSale')
            ->assertNotSet('completedInvoiceId', null)
            ->assertSet('completedSaleTotal', '1000.00')
            ->assertSet('changeToReturn', '500.00')
            ->assertSee('Sale completed')
            ->assertSee('Return this change to the customer')
            ->assertSee('500.00')
            ->assertDontSee('Complete Sale');

        $component->call('backToPos')->assertSet('isOpen', false);
    });
});
