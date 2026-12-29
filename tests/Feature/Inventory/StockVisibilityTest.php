<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Inventory\Http\Livewire\Stock\CrossBranchStockBrowser;
use App\Modules\Inventory\Http\Livewire\Stock\StockAvailability;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Inventory\Services\MovementHistoryService;
use App\Modules\Inventory\Services\StockQueryService;
use App\Modules\Organization\Models\Branch;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
});

describe('StockQueryService — available stock', function () {
    it('getAvailableStockForBranch returns only available garments at a branch', function () {
        $branch = Branch::where('code', 'M')->first();
        Garment::factory()->atBranch($branch)->available()->create();
        Garment::factory()->atBranch($branch)->sold()->create();

        $service = app(StockQueryService::class);
        $stock = $service->getAvailableStockForBranch($branch);

        expect($stock->count())->toBe(1);
        expect($stock->first()->current_status)->toBe(Garment::STATUS_AVAILABLE);
    });

    it('getAvailableStockForAllBranches returns available garments grouped by branch', function () {
        $branchA = Branch::where('code', 'M')->first();
        $branchB = Branch::where('code', 'B1')->first();
        Garment::factory()->atBranch($branchA)->available()->create();
        Garment::factory()->atBranch($branchB)->available()->create();
        Garment::factory()->atBranch($branchA)->sold()->create();

        $service = app(StockQueryService::class);
        $stock = $service->getAvailableStockForAllBranches();

        expect($stock->count())->toBe(2); // Only available garments
    });

    it('getStockForProduct returns available garments for a product across branches', function () {
        $branchA = Branch::where('code', 'M')->first();
        $branchB = Branch::where('code', 'B1')->first();
        $product = Product::factory()->create();

        Garment::factory()->forProduct($product)->atBranch($branchA)->available()->create();
        Garment::factory()->forProduct($product)->atBranch($branchB)->available()->create();
        Garment::factory()->forProduct($product)->atBranch($branchA)->sold()->create();

        $service = app(StockQueryService::class);
        $stock = $service->getStockForProduct($product);

        // Grouped by branch, 2 branches
        expect($stock->count())->toBe(2);
    });
});

describe('StockQueryService — search', function () {
    it('searchGarments by barcode', function () {
        $product = Product::factory()->create(['name' => 'Test Dress']);
        $garment = Garment::factory()->forProduct($product)->create([
            'barcode' => 'NND-25-TEST01',
        ]);

        $service = app(StockQueryService::class);
        $results = $service->searchGarments('NND-25-TEST01');

        expect($results->count())->toBe(1);
        expect($results->first()->barcode)->toBe('NND-25-TEST01');
    });

    it('searchGarments by serial', function () {
        $garment = Garment::factory()->create([
            'fiscal_year_serial' => '25-TEST99',
        ]);

        $service = app(StockQueryService::class);
        $results = $service->searchGarments('25-TEST99');

        expect($results->count())->toBeGreaterThanOrEqual(1);
    });

    it('searchGarments by product name', function () {
        $product = Product::factory()->create(['name' => 'Special Summer Dress']);
        Garment::factory()->forProduct($product)->create();

        $service = app(StockQueryService::class);
        $results = $service->searchGarments('Special Summer');

        expect($results->count())->toBeGreaterThanOrEqual(1);
    });
});

describe('StockQueryService — purchase cost never exposed', function () {
    it('purchase_cost is never in available stock results', function () {
        $branch = Branch::where('code', 'M')->first();
        Garment::factory()->atBranch($branch)->available()->create(['purchase_cost' => 500.00]);

        $service = app(StockQueryService::class);
        $stock = $service->getAvailableStockForBranch($branch);

        $array = $stock->first()->toArray();
        expect($array)->not->toHaveKey('purchase_cost');
    });

    it('purchase_cost is never in search results', function () {
        Garment::factory()->create([
            'barcode' => 'NND-SEARCH-01',
            'purchase_cost' => 500.00,
        ]);

        $service = app(StockQueryService::class);
        $results = $service->searchGarments('NND-SEARCH-01');

        $array = $results->first()->toArray();
        expect($array)->not->toHaveKey('purchase_cost');
    });

    it('purchase_cost is never in all-branches results', function () {
        $branch = Branch::where('code', 'M')->first();
        Garment::factory()->atBranch($branch)->available()->create(['purchase_cost' => 500.00]);

        $service = app(StockQueryService::class);
        $stock = $service->getAvailableStockForAllBranches();

        $array = $stock->first()->toArray();
        expect($array)->not->toHaveKey('purchase_cost');
    });
});

describe('StockQueryService — reservation counts', function () {
    it('getReservationCounts returns count per branch', function () {
        $branch = Branch::where('code', 'M')->first();
        Garment::factory()->atBranch($branch)->reserved()->create();
        Garment::factory()->atBranch($branch)->reserved()->create();

        $service = app(StockQueryService::class);
        $counts = $service->getReservationCounts();

        $branchCount = $counts->where('id', $branch->id)->first();
        expect($branchCount)->not->toBeNull();
        expect($branchCount->reserved_count)->toBe(2);
    });

    it('branches with no reservations are not included', function () {
        $branch = Branch::where('code', 'B2')->first();
        Garment::factory()->atBranch($branch)->available()->create();

        $service = app(StockQueryService::class);
        $counts = $service->getReservationCounts();

        $branchCount = $counts->where('id', $branch->id)->first();
        expect($branchCount)->toBeNull();
    });
});

describe('MovementHistoryService — garment lifecycle', function () {
    it('getGarmentHistory returns movements in chronological order', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $garment = Garment::factory()->available()->create();
        $movementService = app(InventoryMovementService::class);
        $historyService = app(MovementHistoryService::class);

        // Record multiple movements
        $movementService->record($garment, InventoryMovement::TYPE_RESERVATION, ['reference_type' => 'test', 'reference_id' => 1]);
        usleep(10000);
        $movementService->record($garment, InventoryMovement::TYPE_RESERVATION_RELEASE);
        usleep(10000);
        $movementService->record($garment, InventoryMovement::TYPE_SALE);

        $history = $historyService->getGarmentHistory($garment);

        expect($history->count())->toBe(3);
        // Chronological order (ASC)
        expect($history->first()['movement_type'])->toBe(InventoryMovement::TYPE_RESERVATION);
        expect($history->last()['movement_type'])->toBe(InventoryMovement::TYPE_SALE);
    });

    it('history entries include human-readable descriptions', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $garment = Garment::factory()->available()->create();
        $movementService = app(InventoryMovementService::class);
        $historyService = app(MovementHistoryService::class);

        $movementService->record($garment, InventoryMovement::TYPE_SALE);

        $history = $historyService->getGarmentHistory($garment);
        $firstEntry = $history->first();

        expect($firstEntry['description'])->toBe('Sold');
        expect($firstEntry['from_status'])->toBe('Available');
        expect($firstEntry['to_status'])->toBe('Sold');
        expect($firstEntry['performed_by'])->toBe($admin->display_name);
    });

    it('history includes branch transitions', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $branchA = Branch::where('code', 'M')->first();
        $branchB = Branch::where('code', 'B1')->first();
        $garment = Garment::factory()->atBranch($branchA)->available()->create();
        $movementService = app(InventoryMovementService::class);
        $historyService = app(MovementHistoryService::class);

        $movementService->record($garment, InventoryMovement::TYPE_RESERVATION, ['reference_type' => 'test', 'reference_id' => 1]);
        // Walk the garment through the legal WF-7 prefix before receiving:
        // reserved → dispatched (in_transit) → received at branch B.
        $movementService->record($garment, InventoryMovement::TYPE_TRANSFER_DISPATCH, [
            'to_branch_id' => $branchB->id,
        ]);
        $movementService->record($garment, InventoryMovement::TYPE_TRANSFER_RECEIVE, [
            'to_branch_id' => $branchB->id,
        ]);

        $history = $historyService->getGarmentHistory($garment);

        // The branch TRANSITION (A → B) is captured by the DISPATCH entry:
        // dispatch sets the garment's current branch to the destination
        // (in-transit tracking), so the later receive entry reads B1 → B1.
        $dispatchEntry = $history->firstWhere('movement_type', InventoryMovement::TYPE_TRANSFER_DISPATCH);

        expect($dispatchEntry)->not->toBeNull()
            ->and($dispatchEntry['from_branch'])->toContain($branchA->code)
            ->and($dispatchEntry['to_branch'])->toContain($branchB->code)
            ->and($history->last()['movement_type'])->toBe(InventoryMovement::TYPE_TRANSFER_RECEIVE)
            ->and($history->last()['to_branch'])->toContain($branchB->code);
    });
});

describe('stock visibility — UI access', function () {
    it('all authenticated users can view stock availability', function () {
        $admin = adminUser();
        $branch = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($branch);
        $salesperson = salesperson($branch);

        expect($this->actingAs($admin)->get(route('stock.availability'))->status())->toBe(200);
        expect($this->actingAs($supervisor)->get(route('stock.availability'))->status())->toBe(200);
        expect($this->actingAs($salesperson)->get(route('stock.availability'))->status())->toBe(200);
    });

    it('all authenticated users can view stock overview', function () {
        $admin = adminUser();
        $response = $this->actingAs($admin)->get(route('stock.overview'));
        $response->assertStatus(200);
        $response->assertSee('Stock Overview');
    });

    it('all authenticated users can view reservation board', function () {
        $admin = adminUser();
        $response = $this->actingAs($admin)->get(route('stock.reservations'));
        $response->assertStatus(200);
        $response->assertSee('Reservation Board');
    });

    it('guest redirected from stock availability', function () {
        $response = $this->get(route('stock.availability'));
        $response->assertRedirect(route('login'));
    });
});

describe('garment history — UI access', function () {
    it('authenticated user can view garment history', function () {
        $admin = adminUser();
        $garment = Garment::factory()->available()->create();

        $response = $this->actingAs($admin)->get(route('garments.history', $garment));

        $response->assertStatus(200);
        $response->assertSee('Movement History');
    });

    it('shows lifecycle timeline with movements', function () {
        $admin = adminUser();
        $this->actingAs($admin);

        $garment = Garment::factory()->available()->create();
        $movementService = app(InventoryMovementService::class);
        $movementService->record($garment, InventoryMovement::TYPE_DAMAGE_REPORT);

        $response = $this->get(route('garments.history', $garment));

        $response->assertStatus(200);
        $response->assertSee('Lifecycle Timeline');
        $response->assertSee('Damaged');
    });
});

describe('stock availability — the aggregate grid (owner request 2026-12-29: "/stock just like /stock/cross-branch")', function () {
    /** A piece at a branch in a given status, its projection row in sync. */
    function stockPiece(Branch $branch, Product $product, ?ProductSize $size = null, string $status = Garment::STATUS_AVAILABLE): Garment
    {
        $garment = Garment::factory()->atBranch($branch)->forProduct($product, $size)->create(['current_status' => $status]);

        GarmentCurrentStock::where('garment_id', $garment->id)->update([
            'current_branch_id' => $branch->id,
            'current_status' => $status,
        ]);

        return $garment->fresh();
    }

    /** The column headers of a rendered page's table(s), as text. */
    function tableHeaders(string $html): array
    {
        preg_match_all('/<th[^>]*>(.*?)<\/th>/s', $html, $matches);

        return array_map(fn ($h) => trim(strip_tags($h)), $matches[1]);
    }

    it('shows one row per product × size × branch with the pieces by status — not one row per piece', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $product = Product::factory()->create(['name' => 'Rose Bloom', 'code' => 'PRD-RB01']);
        $size34 = ProductSize::factory()->forProduct($product)->create(['size_label' => '34']);

        foreach (range(1, 3) as $i) {
            stockPiece($b1, $product, $size34);
        }
        $reserved = stockPiece($b1, $product, $size34, Garment::STATUS_RESERVED);

        $html = $this->actingAs(salesperson($b1))->get(route('stock.availability'))
            ->assertStatus(200)
            ->assertSee('Stock Availability')
            ->assertSee('Rose Bloom')
            ->assertSee('PRD-RB01')
            ->assertSee('B1')
            ->assertDontSee($reserved->barcode)
            ->assertDontSee('Serial')
            ->getContent();

        // ONE row for the four pieces: 3 available + 1 reserved in the same <tr>.
        preg_match('/<tr[^>]*>(?:(?!<\/tr>).)*Rose Bloom(?:(?!<\/tr>).)*<\/tr>/s', $html, $row);
        expect($row)->toHaveCount(1)
            ->and($row[0])->toContain('>3<')->toContain('>1<')->toContain('>0<');
    });

    it('is the same grid as All-Branch Stock — identical column headers and filters', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $admin = adminUser();
        $product = Product::factory()->create(['name' => 'Rose Bloom', 'code' => 'PRD-RB01']);
        stockPiece($b1, $product);

        $stock = $this->actingAs($admin)->get(route('stock.availability'))->assertStatus(200)->getContent();
        $cross = $this->actingAs($admin)->get(route('stock.cross-branch'))->assertStatus(200)->getContent();

        expect(tableHeaders($stock))->toBe(tableHeaders($cross))
            ->and(tableHeaders($stock))->toBe(['Product', 'Size', 'Branch', 'Available', 'Reserved', 'In Transit', 'Frozen', 'Missing'])
            ->and($stock)->toContain('All sizes')->toContain('All statuses')
            ->and($stock)->toContain('<h1 class="text-2xl font-bold text-gray-900 dark:text-white">Stock Availability</h1>')
            ->and($cross)->toContain('<h1 class="text-2xl font-bold text-gray-900 dark:text-white">All-Branch Stock</h1>');
    });

    it('a typed tag jumps to its row — whatever the status filter says', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();
        $product = Product::factory()->create(['name' => 'Rose Bloom', 'code' => 'PRD-RB01']);
        $size34 = ProductSize::factory()->forProduct($product)->create(['size_label' => '34']);
        $piece = stockPiece($b1, $product, $size34, Garment::STATUS_RESERVED);   // not "available"
        stockPiece($b2, $product, $size34);                                       // the same dress elsewhere

        foreach ([StockAvailability::class, CrossBranchStockBrowser::class] as $component) {
            Livewire::actingAs(salesperson($b1))
                ->test($component)
                ->assertSet('statusFilter', 'available')
                ->set('search', $piece->barcode)
                ->assertViewHas('rows', fn ($rows) => $rows->total() === 1
                    && $rows->first()->branch_code === 'B1'
                    && $rows->first()->size_label === '34'
                    && (int) $rows->first()->reserved_count === 1
                    && (int) $rows->first()->available_count === 0);

            Livewire::actingAs(salesperson($b1))->test($component)->set('search', 'NND-99-99999')
                ->assertViewHas('rows', fn ($rows) => $rows->total() === 0);
        }
    });

    it('treats % and _ as literal characters in the search', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $literal = Product::factory()->create(['name' => 'Rose_Bloom 100%', 'code' => 'PRD-RB01']);
        $lookalike = Product::factory()->create(['name' => 'RoseXBloom 100Y', 'code' => 'PRD-TS01']);
        $plain = Product::factory()->create(['name' => 'Tulip Stem', 'code' => 'PRD-TS02']);
        foreach ([$literal, $lookalike, $plain] as $product) {
            stockPiece($b1, $product);
        }

        $rows = fn (string $q) => Livewire::actingAs(salesperson($b1))->test(StockAvailability::class)->set('search', $q)->viewData('rows');

        // A bare "%" matches the ONE dress whose name really has a percent sign — not everything.
        expect($rows('%')->total())->toBe(1)
            ->and($rows('%')->first()->product_code)->toBe('PRD-RB01')
            ->and($rows('_')->first()->product_code)->toBe('PRD-RB01')
            ->and($rows('Rose_Bloom')->first()->product_code)->toBe('PRD-RB01')
            ->and($rows('rosexbloom')->first()->product_code)->toBe('PRD-TS01')
            ->and($rows('rb01')->first()->product_code)->toBe('PRD-RB01');
    });

    it('carries counts and names only — never the purchase cost', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $product = Product::factory()->create(['name' => 'Rose Bloom', 'code' => 'PRD-RB01']);
        stockPiece($b1, $product);

        $html = $this->actingAs(salesperson($b1))->get(route('stock.availability'))->assertStatus(200)->getContent();

        expect($html)->not->toContain('purchase_cost');

        $row = Livewire::actingAs(salesperson($b1))->test(StockAvailability::class)->viewData('rows')->first();
        expect(array_keys((array) $row))->toBe(['product_id', 'product_size_id', 'current_branch_id', 'product_name', 'product_code', 'size_label', 'branch_code', 'branch_name', 'available_count', 'reserved_count', 'in_transit_count', 'frozen_count', 'missing_count']);
    });
});
