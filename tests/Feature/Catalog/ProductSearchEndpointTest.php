<?php

use App\Modules\Catalog\Models\Product;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
});

/*
|--------------------------------------------------------------------------
| /products/search — the searchable picker feed (owner request, 2026-12-28)
|--------------------------------------------------------------------------
|
| The purchase entry screen used to render the WHOLE catalog as a <select>
| on every page load; the picker replaces it with a typed search. These
| tests pin the feed contract the Alpine picker depends on: literal-match
| search over name and code, active products only, a hard limit, catalog
| identity only (never purchase_cost/supplier) and an auth gate.
*/

describe('product search endpoint', function () {
    it('matches by product name', function () {
        Product::factory()->create(['name' => 'Floral Summer Gown', 'code' => 'FLR-001']);
        Product::factory()->create(['name' => 'Winter Shawl', 'code' => 'WNT-001']);

        $response = $this->actingAs(adminUser())
            ->getJson(route('products.search', ['q' => 'summer']));

        $response->assertOk();
        $names = collect($response->json('results'))->pluck('name');
        expect($names)->toContain('Floral Summer Gown')
            ->and($names)->not->toContain('Winter Shawl');
    });

    it('matches by product code', function () {
        Product::factory()->create(['name' => 'Unrelated Name', 'code' => 'FLR-042']);

        $response = $this->actingAs(adminUser())
            ->getJson(route('products.search', ['q' => 'FLR-04']));

        $response->assertOk();
        $results = $response->json('results');
        expect(count($results))->toBe(1)
            ->and($results[0]['code'])->toBe('FLR-042')
            ->and($results[0]['name'])->toBe('Unrelated Name')
            ->and($results[0])->toHaveKey('id');
    });

    it('treats LIKE wildcards literally', function () {
        Product::factory()->create(['name' => 'Silk Abaya', 'code' => 'SLK-001']);
        Product::factory()->create(['name' => 'Cotton Kaftan', 'code' => 'CTN-001']);

        // A bare "%" must not match everything — it is a literal character.
        $response = $this->actingAs(adminUser())
            ->getJson(route('products.search', ['q' => '%']));

        expect(count($response->json('results')))->toBe(0);
    });

    it('returns only active products', function () {
        $active = Product::factory()->create(['name' => 'Active Dress', 'code' => 'ACT-001']);
        $inactive = Product::factory()->create(['name' => 'Retired Dress', 'code' => 'ACT-002', 'is_active' => false]);

        $response = $this->actingAs(adminUser())
            ->getJson(route('products.search', ['q' => 'ACT-00']));

        $codes = collect($response->json('results'))->pluck('code');
        expect($codes)->toContain('ACT-001')
            ->and($codes)->not->toContain('ACT-002');
    });

    it('caps the result list at the picker limit', function () {
        for ($i = 1; $i <= 25; $i++) {
            Product::factory()->create(['name' => 'Bulk Gown '.$i, 'code' => sprintf('BLK-%03d', $i)]);
        }

        $response = $this->actingAs(adminUser())
            ->getJson(route('products.search', ['q' => 'Bulk Gown']));

        expect(count($response->json('results')))->toBeLessThanOrEqual(15);
    });

    it('never exposes purchase_cost or supplier data', function () {
        Product::factory()->create(['name' => 'Priced Dress', 'code' => 'PRC-001']);

        $response = $this->actingAs(adminUser())
            ->getJson(route('products.search', ['q' => 'Priced']));

        $rows = $response->json('results');
        expect($rows)->not->toBeEmpty();
        foreach ($rows as $row) {
            expect($row)->not->toHaveKey('purchase_cost')
                ->and($row)->not->toHaveKey('supplier')
                ->and($row)->not->toHaveKey('supplier_id');
        }
    });

    it('returns an empty list for a blank query', function () {
        $response = $this->actingAs(adminUser())
            ->getJson(route('products.search', ['q' => '   ']));

        $response->assertOk();
        expect($response->json('results'))->toBe([]);
    });

    it('requires authentication', function () {
        $this->getJson(route('products.search', ['q' => 'gown']))
            ->assertStatus(401);
    });
});
