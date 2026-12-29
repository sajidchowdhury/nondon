<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Organization\Models\Branch;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;

/*
|--------------------------------------------------------------------------
| The POS typeahead feed (GET /pos/search) — owner report, 2026-12-29
|--------------------------------------------------------------------------
|
| "The search shows the same item ten times … it should show Product A size 34
| in ONE row, then select it by its unique number or scan the number."
|
| The boutique lookup bar reads this JSON feed from Alpine (200 ms debounce,
| an AbortController, no Livewire round-trip per keystroke — the dress wall
| never re-renders for a search). It answers ONE row per product × size with
| the piece count at the cashier's branch, plus the exact piece when the typed
| text is a full tag code or serial. Identity + price only; never purchase cost.
*/

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
});

/** A sellable piece of a product (optionally a size) at a branch, projection row in sync. */
function feedPiece(Branch $branch, Product $product, ?ProductSize $size = null): Garment
{
    $garment = Garment::factory()->available()->atBranch($branch)->forProduct($product, $size)->create();

    GarmentCurrentStock::where('garment_id', $garment->id)->update([
        'current_branch_id' => $branch->id,
        'current_status' => Garment::STATUS_AVAILABLE,
    ]);

    return $garment->fresh();
}

/** The feed as a B1 salesperson sees it. */
function feedSearch(string $q): array
{
    return test()->actingAs(salesperson(Branch::where('code', 'B1')->first()))
        ->getJson(route('pos.search', ['q' => $q]))
        ->assertOk()
        ->json();
}

describe('grouped rows — one line per dress and size', function () {
    it('returns ONE row per product × size with the piece count, never one row per piece', function () {
        $b1 = Branch::where('code', 'B1')->first();
        [$product] = productWithPrice(1000, 900);
        $size34 = ProductSize::factory()->forProduct($product)->create(['size_label' => '34']);
        $size36 = ProductSize::factory()->forProduct($product)->create(['size_label' => '36']);

        foreach (range(1, 10) as $i) {
            feedPiece($b1, $product, $size34);   // ten pieces of size 34 …
        }
        feedPiece($b1, $product, $size36);        // … two of size 36
        feedPiece($b1, $product, $size36);

        $json = feedSearch($product->name);

        expect($json['results'])->toHaveCount(2)
            ->and($json['results'][0])->toMatchArray([
                'key' => $product->id.'-'.$size34->id,
                'product_id' => $product->id,
                'size_id' => $size34->id,
                'product_name' => $product->name,
                'product_code' => $product->code,
                'size_label' => '34',
                'available' => 10,
                'price' => '1000.00',
            ])
            ->and($json['results'][1]['size_label'])->toBe('36')
            ->and($json['results'][1]['available'])->toBe(2)
            ->and($json['exact'])->toBeNull();
    });

    it('keeps products and sizes apart and orders by name, then size', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $alpha = Product::factory()->create(['name' => 'Alpha Dress', 'code' => 'PRD-ALPHA']);
        $beta = Product::factory()->create(['name' => 'Beta Dress', 'code' => 'PRD-BETA']);
        $sizeM = ProductSize::factory()->forProduct($alpha)->create(['size_label' => 'M']);
        $sizeL = ProductSize::factory()->forProduct($alpha)->create(['size_label' => 'L']);
        ProductSize::factory()->forProduct($beta)->create(['size_label' => 'M']);

        feedPiece($b1, $alpha, $sizeM);
        feedPiece($b1, $alpha, $sizeM);
        feedPiece($b1, $alpha, $sizeL);
        feedPiece($b1, $beta);                      // a sizeless product groups under size null
        feedPiece($b1, $beta);

        $rows = feedSearch('Dress')['results'];

        expect(array_map(fn ($r) => $r['product_name'].' / '.($r['size_label'] ?? '—'), $rows))->toBe(['Alpha Dress / L', 'Alpha Dress / M', 'Beta Dress / —'])
            ->and(array_map(fn ($r) => $r['available'], $rows))->toBe([1, 2, 2])
            ->and($rows[2]['size_id'])->toBeNull()
            ->and($rows[2]['key'])->toBe($beta->id.'-0');
    });

    it('counts only the sellable pieces at THIS branch', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();
        [$product] = productWithPrice(1000, 900);
        $size34 = ProductSize::factory()->forProduct($product)->create(['size_label' => '34']);
        $size36 = ProductSize::factory()->forProduct($product)->create(['size_label' => '36']);

        feedPiece($b1, $product, $size34);
        $sold = feedPiece($b1, $product, $size34);
        $sold->update(['current_status' => Garment::STATUS_SOLD]);
        $damaged = feedPiece($b1, $product, $size36);
        $damaged->update(['current_status' => Garment::STATUS_DAMAGED]);
        feedPiece($b2, $product, $size34);         // another branch's stock is not on this wall
        foreach (range(1, 30) as $i) {
            feedPiece($b2, $product, $size36);
        }
        $clearance = feedPiece($b1, $product, $size36);
        $clearance->update(['is_clearance' => true]);

        $rows = feedSearch($product->name)['results'];

        expect($rows)->toHaveCount(2)
            ->and(array_map(fn ($r) => $r['size_label'].':'.$r['available'], $rows))->toBe(['34:1', '36:1']);
    });

    it('matches a name, a product code, a tag-code fragment and a serial fragment', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $rose = Product::factory()->create(['name' => 'Rose Bloom', 'code' => 'PRD-RB01']);
        $tulip = Product::factory()->create(['name' => 'Tulip Stem', 'code' => 'PRD-TS01']);
        $piece = feedPiece($b1, $rose);
        feedPiece($b1, $tulip);

        $ids = fn (string $q) => array_map(fn ($r) => $r['product_id'], feedSearch($q)['results']);

        expect($ids('rose'))->toBe([$rose->id])                                    // name, any case
            ->and($ids('rb01'))->toBe([$rose->id])                                 // product code fragment
            ->and($ids(substr($piece->barcode, 0, -1)))->toBe([$rose->id])   // tag code fragment (NND-25-0004)
            ->and($ids(substr($piece->fiscal_year_serial, 3)))->toBe([$rose->id]); // serial fragment
    });

    it('treats % and _ as literal characters, not wildcards', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $literal = Product::factory()->create(['name' => 'Rose_Bloom 100%']);
        $lookalike = Product::factory()->create(['name' => 'RoseXBloom 100Y']);
        feedPiece($b1, $literal);
        feedPiece($b1, $lookalike);

        $ids = fn (string $q) => array_map(fn ($r) => $r['product_id'], feedSearch($q)['results']);

        expect($ids('Rose_Bloom'))->toBe([$literal->id])
            ->and($ids('100%'))->toBe([$literal->id])
            ->and($ids('RoseXBloom'))->toBe([$lookalike->id]);
    });

    it('caps the feed at 12 rows and answers nothing for a blank query', function () {
        $b1 = Branch::where('code', 'B1')->first();
        foreach (range(1, 15) as $i) {
            feedPiece($b1, Product::factory()->create(['name' => 'Zeta Dress '.str_pad((string) $i, 2, '0', STR_PAD_LEFT)]));
        }

        expect(feedSearch('Zeta Dress')['results'])->toHaveCount(12)
            ->and(feedSearch('Zeta Dress')['results'][0]['product_name'])->toBe('Zeta Dress 01')
            ->and(feedSearch('   '))->toBe(['results' => [], 'exact' => null])
            ->and(feedSearch('zzz-nothing-like-this'))->toBe(['results' => [], 'exact' => null]);
    });

    it('carries identity and price only — never the purchase cost', function () {
        $b1 = Branch::where('code', 'B1')->first();
        [$product] = productWithPrice(1250, 900);
        feedPiece($b1, $product);

        $row = feedSearch($product->name)['results'][0];

        expect(array_keys($row))->toBe(['key', 'product_id', 'size_id', 'product_name', 'product_code', 'size_label', 'available', 'price'])
            ->and($row['price'])->toBe('1250.00')
            ->and(json_encode($row))->not->toContain('purchase_cost');
    });
});

describe('the exact tag — the scan path', function () {
    it('returns the exact piece when the typed text is its full tag code or serial', function () {
        $b1 = Branch::where('code', 'B1')->first();
        [$product] = productWithPrice(1000, 900);
        $size = ProductSize::factory()->forProduct($product)->create(['size_label' => '38']);
        $piece = feedPiece($b1, $product, $size);
        feedPiece($b1, $product, $size);

        $byTag = feedSearch($piece->barcode);
        $bySerial = feedSearch($piece->fiscal_year_serial);

        expect($byTag)->toBe(['results' => [], 'exact' => [
            'garment_id' => $piece->id,
            'barcode' => $piece->barcode,
            'serial' => $piece->fiscal_year_serial,
            'product_name' => $product->name,
            'size_label' => '38',
        ]])                                                 // that tag alone — not the same piece again as a "1 pc" row
            ->and($bySerial['exact']['garment_id'])->toBe($piece->id)
            ->and($bySerial['results'])->toBe([]);
    });

    it('does not offer a tag that is sold or at another branch', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();
        [$product] = productWithPrice(1000, 900);
        $sold = feedPiece($b1, $product);
        $sold->update(['current_status' => Garment::STATUS_SOLD]);
        $elsewhere = feedPiece($b2, $product);

        expect(feedSearch($sold->barcode))->toBe(['results' => [], 'exact' => null])
            ->and(feedSearch($elsewhere->barcode))->toBe(['results' => [], 'exact' => null]);
    });
});

describe('access', function () {
    it('is closed to guests and to a user who may not create a sale', function () {
        $b1 = Branch::where('code', 'B1')->first();

        $this->getJson(route('pos.search', ['q' => 'x']))->assertUnauthorized();

        $this->actingAs(User::factory()->forBranch($b1)->create())      // a branch user with no role
            ->getJson(route('pos.search', ['q' => 'x']))->assertForbidden();

        $this->actingAs(onlineTeamMember())                              // online channel: no pos.sale.create
            ->getJson(route('pos.search', ['q' => 'x']))->assertForbidden();
    });

    it('serves the roles that may create a sale, scoped to their own branch', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();
        [$product] = productWithPrice(1000, 900);
        feedPiece($b1, $product);

        $admin = User::factory()->forBranch($b1)->create();
        $admin->assignRole('main_branch_admin');

        $search = fn (User $user) => $this->actingAs($user)
            ->getJson(route('pos.search', ['q' => $product->name]))
            ->assertOk()
            ->json('results');

        expect($search($admin->fresh()))->toHaveCount(1)          // the same branch resolution as the POS screen
            ->and($search(supervisor($b1)))->toHaveCount(1)
            ->and($search(salesperson($b1)))->toHaveCount(1)
            ->and($search(salesperson($b2)))->toBe([]);           // B2's cashier never sees B1's stock
    });
});
