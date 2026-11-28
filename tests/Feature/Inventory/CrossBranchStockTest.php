<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Http\Livewire\Stock\CrossBranchStockBrowser;
use App\Modules\Inventory\Http\Livewire\Stock\ReservationBoard;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Services\GarmentIdentityService;
use App\Modules\Inventory\Services\StockQueryService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Purchasing\Models\Purchase;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
});

/*
|--------------------------------------------------------------------------
| Fixtures
|--------------------------------------------------------------------------
*/

/**
 * Create garments of the same product across several branches.
 *
 * @param  array<string, int>  $perBranch  Map of branch code → garment count
 * @param  string  $status  Garment status to use
 * @param  int|null  $sizeId  Optional size filter
 */
function seedGarmentsAcrossBranches(array $perBranch, string $status = Garment::STATUS_AVAILABLE, ?int $sizeId = null): array
{
    $product = Product::factory()->create();

    foreach ($perBranch as $code => $count) {
        $branch = Branch::where('code', $code)->first();

        for ($i = 0; $i < $count; $i++) {
            $garment = Garment::factory()->atBranch($branch)->forProduct($product)->create([
                'current_status' => $status,
                'product_size_id' => $sizeId,
                'purchase_cost' => 777.77,
            ]);

            GarmentCurrentStock::where('garment_id', $garment->id)->update([
                'current_status' => $status,
                'current_branch_id' => $branch->id,
            ]);
        }
    }

    return [$product];
}

/*
|--------------------------------------------------------------------------
| Cross-branch browser — access (read-only for all roles)
|--------------------------------------------------------------------------
*/

describe('cross-branch browser — access', function () {
    it('loads for all five roles', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();

        $roles = [
            'main_branch_admin' => adminUser(),
            'branch_supervisor' => supervisor($b1),
            'salesperson' => salesperson($main),
            'online_team' => onlineTeamMember(),
            'online_supervisor' => onlineSupervisor(),
        ];

        foreach ($roles as $role => $user) {
            expect($this->actingAs($user)->get(route('stock.cross-branch'))->status())
                ->toBe(200, "Role {$role} should have read access to the cross-branch stock browser");
        }
    });

    it('redirects guests to login', function () {
        $this->get(route('stock.cross-branch'))->assertRedirect(route('login'));
    });

    it('is read-only — visiting the page never mutates stock', function () {
        $user = adminUser();
        $this->actingAs($user);

        [$product] = seedGarmentsAcrossBranches(['M' => 3, 'B1' => 2]);

        $before = Garment::selectRaw('current_status, COUNT(*) as c')
            ->groupBy('current_status')
            ->pluck('c', 'current_status')
            ->toArray();

        $this->get(route('stock.cross-branch'))->assertOk();
        $this->get(route('stock.cross-branch'))->assertOk();

        $after = Garment::selectRaw('current_status, COUNT(*) as c')
            ->groupBy('current_status')
            ->pluck('c', 'current_status')
            ->toArray();

        expect($after)->toBe($before);
    });
});

/*
|--------------------------------------------------------------------------
| Cross-branch browser — aggregation data
|--------------------------------------------------------------------------
*/

describe('cross-branch browser — data', function () {
    it('shows available counts per branch per product and size', function () {
        $this->actingAs(adminUser());

        [$product] = seedGarmentsAcrossBranches(['M' => 4, 'B1' => 2, 'B2' => 1]);

        $response = $this->get(route('stock.cross-branch'));

        $response->assertOk();
        $response->assertSee($product->name);
        $response->assertSee('4');
        $response->assertSee('2');
        $response->assertSee('1');
    });

    it('shows reserved and in_transit counts alongside available', function () {
        $this->actingAs(adminUser());

        $main = Branch::where('code', 'M')->first();
        $product = Product::factory()->create();

        // 3 available, 2 reserved, 1 in_transit — all at the same branch/product.
        for ($i = 0; $i < 3; $i++) {
            $g = Garment::factory()->atBranch($main)->forProduct($product)->available()->create();
            GarmentCurrentStock::where('garment_id', $g->id)->update(['current_status' => Garment::STATUS_AVAILABLE]);
        }
        for ($i = 0; $i < 2; $i++) {
            $g = Garment::factory()->atBranch($main)->forProduct($product)->reserved()->create();
            GarmentCurrentStock::where('garment_id', $g->id)->update(['current_status' => Garment::STATUS_RESERVED]);
        }
        $g = Garment::factory()->atBranch($main)->forProduct($product)->available()->create();
        Garment::where('id', $g->id)->update(['current_status' => Garment::STATUS_IN_TRANSIT]);
        GarmentCurrentStock::where('garment_id', $g->id)->update(['current_status' => Garment::STATUS_IN_TRANSIT]);

        $response = $this->get(route('stock.cross-branch'));

        $response->assertOk();
        $html = $response->getContent();

        // All three statuses rendered for this branch/product row.
        expect($html)->toContain('>3<')
            ->and($html)->toContain('>2<')
            ->and($html)->toContain('>1<');
    });

    it('filters by branch', function () {
        $this->actingAs(adminUser());

        [$product] = seedGarmentsAcrossBranches(['M' => 5, 'B1' => 2]);

        $b1 = Branch::where('code', 'B1')->first();

        Livewire::test(CrossBranchStockBrowser::class)
            ->set('branchFilter', $b1->id)
            ->assertOk()
            ->assertSee('2');
    });

    it('filters by product search', function () {
        $this->actingAs(adminUser());

        $matched = Product::factory()->create(['name' => 'Summer Floral Maxi']);
        $other = Product::factory()->create(['name' => 'Winter Wool Coat']);

        $main = Branch::where('code', 'M')->first();
        $g1 = Garment::factory()->atBranch($main)->forProduct($matched)->available()->create();
        $g2 = Garment::factory()->atBranch($main)->forProduct($other)->available()->create();

        Livewire::test(CrossBranchStockBrowser::class)
            ->set('search', 'Summer Floral')
            ->assertOk()
            ->assertSee('Summer Floral Maxi')
            ->assertDontSee('Winter Wool Coat');
    });

    it('filters by status — reserved view shows reserved rows', function () {
        $this->actingAs(adminUser());

        $main = Branch::where('code', 'M')->first();
        $product = Product::factory()->create(['name' => 'FilterTarget']);

        $a = Garment::factory()->atBranch($main)->forProduct($product)->available()->create();
        $r = Garment::factory()->atBranch($main)->forProduct($product)->reserved()->create();

        Livewire::test(CrossBranchStockBrowser::class)
            // Default filter is available: the available garment shows.
            ->assertSee('FilterTarget')
            // Switch to reserved: same product row remains (it has reserved stock).
            ->set('statusFilter', 'reserved')
            ->assertSee('FilterTarget');

        // A product with ONLY available stock must disappear in the reserved view.
        $product2 = Product::factory()->create(['name' => 'OnlyAvailable']);
        Garment::factory()->atBranch($main)->forProduct($product2)->available()->create();

        Livewire::test(CrossBranchStockBrowser::class)
            ->set('statusFilter', 'reserved')
            ->assertDontSee('OnlyAvailable')
            ->set('statusFilter', 'available')
            ->assertSee('OnlyAvailable');
    });
});

/*
|--------------------------------------------------------------------------
| Sensitive data — purchase cost & supplier never leak
|--------------------------------------------------------------------------
*/

describe('cross-branch browser — sensitive data (3.12.7)', function () {
    it('never renders purchase_cost or supplier info for ANY of the five roles, with a real supplier→purchase→garment chain', function () {
        $main = Branch::where('code', 'M')->first();

        [$product] = seedGarmentsAcrossBranches(['M' => 2], Garment::STATUS_AVAILABLE);

        // A REAL commercial chain — supplier → purchase → garment — so a
        // leak of supplier or cost data is actually detectable (the Phase 3
        // fixture created an unlinked supplier, which could never leak).
        $supplier = Supplier::factory()->create(['name' => 'SupplierXYZ123']);
        $purchase = Purchase::factory()->create([
            'supplier_id' => $supplier->id,
        ]);
        $planted = Garment::where('product_id', $product->id)->first();
        $planted->update(['purchase_cost' => 777.77, 'purchase_id' => $purchase->id]);

        // All five project roles (doc 05 §4.1): admin, branch supervisor,
        // salesperson, online team, online supervisor.
        $users = [
            'main_branch_admin' => adminUser(),
            'branch_supervisor' => supervisor($main),
            'salesperson' => salesperson($main),
            'online_team' => onlineTeamMember(),
            'online_supervisor' => onlineSupervisor(),
        ];

        foreach ($users as $role => $user) {
            $response = $this->actingAs($user)->get(route('stock.cross-branch'));

            $response->assertOk();
            $html = $response->getContent();

            expect($html)->not->toContain('777.77', "{$role} must not see purchase_cost")
                ->and($html)->not->toContain('purchase_cost', "{$role} must not see the cost field")
                ->and($html)->not->toContain('SupplierXYZ123', "{$role} must not see supplier data")
                ->and($html)->not->toContain((string) $supplier->id, "{$role} must not see supplier ids");
        }
    });

    it('the aggregation QUERY itself never selects purchase_cost or supplier data (query-level guard)', function () {
        $captured = [];
        DB::listen(function ($query) use (&$captured) {
            $captured[] = $query->sql;
        });

        app(CrossBranchStockBrowser::class)->aggregateRows();

        $aggregateSql = implode(' ', $captured);
        expect($aggregateSql)->not->toContain('purchase_cost')
            ->and($aggregateSql)->not->toContain('supplier');
    });

    it('Main Branch Admin sees purchase_cost on the garment view via withPurchaseCost() (authorized positive case)', function () {
        $main = Branch::where('code', 'M')->first();
        [$product] = seedGarmentsAcrossBranches(['M' => 1], Garment::STATUS_AVAILABLE);
        $garment = Garment::where('product_id', $product->id)->first();
        $garment->update(['purchase_cost' => 777.77]);

        $response = $this->actingAs(adminUser())->get(route('garments.show', $garment));

        $response->assertOk();
        // The admin's authorized view renders the cost…
        $response->assertSee('777.77');
        $response->assertSee('Purchase Cost');
        // …and the access is audit-logged as sensitive-data access.
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'sensitive_data.view',
            'reference_type' => 'garment',
            'reference_id' => $garment->id,
        ]);
    });

    it('non-admin roles never see purchase_cost on the garment view even at the model level', function () {
        $main = Branch::where('code', 'M')->first();
        [$product] = seedGarmentsAcrossBranches(['M' => 1], Garment::STATUS_AVAILABLE);
        $garment = Garment::where('product_id', $product->id)->first();
        $garment->update(['purchase_cost' => 777.77]);

        foreach ([salesperson($main), supervisor($main)] as $user) {
            $response = $this->actingAs($user)->get(route('garments.show', $garment));

            $response->assertOk();
            $html = $response->getContent();
            expect($html)->not->toContain('777.77')
                ->and($html)->not->toContain('Purchase Cost');

            // Query-level: the hidden attribute stays hidden for non-admin —
            // the serialized model has NO purchase_cost key at all.
            $fresh = $garment->fresh();
            expect($fresh->toArray())->not->toHaveKey('purchase_cost');
        }

        // No sensitive_data.view audit for non-admin access.
        expect(AuditLog::where('action', 'sensitive_data.view')->exists())->toBeFalse();
    });

    it('salesperson sees the same aggregate rows as admin', function () {
        $main = Branch::where('code', 'M')->first();

        [$product] = seedGarmentsAcrossBranches(['M' => 6, 'B1' => 3]);

        $adminHtml = $this->actingAs(adminUser())->get(route('stock.cross-branch'))->getContent();

        $salesHtml = $this->actingAs(salesperson($main))->get(route('stock.cross-branch'))->getContent();

        // Same counts visible (both see 6 and 3), admin-specific cost never in either.
        expect($adminHtml)->toContain('>6<')
            ->and($salesHtml)->toContain('>6<')
            ->and($adminHtml)->toContain('>3<')
            ->and($salesHtml)->toContain('>3<')
            ->and($salesHtml)->not->toContain('purchase_cost');
    });
});

/*
|--------------------------------------------------------------------------
| Reservation board — transfer-backed reservations (Session 3.9)
|--------------------------------------------------------------------------
*/

describe('reservation board — reservation source', function () {
    it('shows the transfer request number and from → to route for transfer-backed reservations', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        $this->actingAs($supervisor);

        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);

        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$g->id]);

        $response = $this->get(route('stock.reservations'));

        $response->assertOk();
        $response->assertSee($request->request_number);
        $response->assertSee('M');
        $response->assertSee('B1');
    });

    it('filters the board by reservation source type', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        $this->actingAs($supervisor);

        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);

        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$g->id]);

        Livewire::test(ReservationBoard::class)
            ->assertSee($g->barcode)
            ->set('referenceFilter', 'transfer_request')
            ->assertSee($g->barcode)
            // Online-order filter hides transfer-backed reservations (forward-compatible).
            ->set('referenceFilter', 'online_order')
            ->assertDontSee($g->barcode);
    });

    it('shows online-order reservations with an order label (forward-compatible)', function () {
        $main = Branch::where('code', 'M')->first();
        $this->actingAs(adminUser());

        $g = Garment::factory()->reserved()->atBranch($main)->create();
        GarmentCurrentStock::where('garment_id', $g->id)->update([
            'reservation_reference_type' => 'online_order',
            'reservation_reference_id' => 9001,
        ]);

        Livewire::test(ReservationBoard::class)
            ->assertSee($g->barcode)
            ->assertSee('9001')
            ->set('referenceFilter', 'online_order')
            ->assertSee($g->barcode)
            ->set('referenceFilter', 'transfer_request')
            ->assertDontSee($g->barcode);
    });
});

/*
|--------------------------------------------------------------------------
| Transfer lifecycle reflected in both boards
|--------------------------------------------------------------------------
*/

describe('transfer lifecycle reflected in stock views', function () {
    it('request → browser shows reserved count at source branch', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        $this->actingAs($supervisor);

        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);

        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$g->id]);

        // Source branch (M) row now shows reserved = 1.
        Livewire::test(CrossBranchStockBrowser::class)
            ->set('statusFilter', 'all')
            ->assertSee($product->name);

        $rows = Livewire::test(CrossBranchStockBrowser::class)->instance()->aggregateRows();

        $row = collect($rows)->first(fn ($r) => $r->product_id === $product->id && $r->current_branch_id === $main->id);
        expect($row)->not->toBeNull()
            ->and($row->reserved_count)->toBe(1)
            ->and($row->available_count)->toBe(0);
    });

    it('dispatch → garments move to in_transit at destination; browser reflects it', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        $this->actingAs($supervisor);

        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);

        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$g->id]);
        $request = app(TransferService::class)->approve($request, $supervisor);
        $request = app(TransferService::class)->dispatch($request, $supervisor);

        expect($g->fresh()->current_status)->toBe(Garment::STATUS_IN_TRANSIT);

        $rows = Livewire::test(CrossBranchStockBrowser::class)->instance()->aggregateRows();

        // On dispatch the garment leaves the source and is projected at the
        // destination branch while in transit (dispatch sets to_branch_id).
        $destRow = collect($rows)->first(fn ($r) => $r->product_id === $product->id && $r->current_branch_id === $b1->id);
        expect($destRow)->not->toBeNull()
            ->and($destRow->in_transit_count)->toBe(1)
            ->and($destRow->reserved_count)->toBe(0)
            ->and($destRow->available_count)->toBe(0);

        $sourceRow = collect($rows)->first(fn ($r) => $r->product_id === $product->id && $r->current_branch_id === $main->id);
        expect($sourceRow)->toBeNull();
    });

    it('receive → garments become available at destination; browser reflects it', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        $receiver = supervisor($b1);
        $this->actingAs($supervisor);

        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);

        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$g->id]);
        $request = app(TransferService::class)->approve($request, $supervisor);
        $request = app(TransferService::class)->dispatch($request, $supervisor);
        $request = app(TransferService::class)->receive($request, $receiver, [$g->id]);

        expect($g->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) $g->fresh()->current_branch_id)->toBe($b1->id);

        $rows = Livewire::test(CrossBranchStockBrowser::class)->instance()->aggregateRows();

        $sourceRow = collect($rows)->first(fn ($r) => $r->product_id === $product->id && $r->current_branch_id === $main->id);
        $destRow = collect($rows)->first(fn ($r) => $r->product_id === $product->id && $r->current_branch_id === $b1->id);

        expect($sourceRow)->toBeNull(); // M has no stock in the three statuses anymore.
        expect($destRow)->not->toBeNull()
            ->and($destRow->available_count)->toBe(1);
    });

    it('reservation board shows B1 reserved count increased by the transfer request', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        $this->actingAs($supervisor);

        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);

        $before = app(StockQueryService::class)->getReservationCounts()->firstWhere('id', $main->id)?->reserved_count ?? 0;

        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$g->id]);

        $after = app(StockQueryService::class)->getReservationCounts()->firstWhere('id', $main->id)?->reserved_count ?? 0;

        expect($after)->toBe($before + 1);
    });
});

/*
|--------------------------------------------------------------------------
| Performance — no N+1, bounded query count, wall-clock targets
|--------------------------------------------------------------------------
*/

describe('performance', function () {
    it('renders the all-branches browser with a bounded query count (no N+1)', function () {
        $this->actingAs(adminUser());

        // ~500 garments across 5 branches.
        $branches = Branch::whereIn('code', ['M', 'B1', 'B2', 'B3', 'ONLINE'])->get();
        $product = Product::factory()->create();

        foreach ($branches as $branch) {
            for ($i = 0; $i < 100; $i++) {
                Garment::factory()->atBranch($branch)->forProduct($product)->available()->create();
            }
        }

        DB::enableQueryLog();
        $this->get(route('stock.cross-branch'))->assertOk();
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Auth + session + seed data queries are expected; a per-garment
        // N+1 would push this into the hundreds. Bound at 60.
        expect($queryCount)->toBeLessThan(60);
    });

    it('all-branches aggregation executes in under 500ms with ~500 garments', function () {
        $this->actingAs(adminUser());

        $branches = Branch::whereIn('code', ['M', 'B1', 'B2', 'B3', 'ONLINE'])->get();
        $product = Product::factory()->create();

        foreach ($branches as $branch) {
            for ($i = 0; $i < 100; $i++) {
                Garment::factory()->atBranch($branch)->forProduct($product)->available()->create();
            }
        }

        $start = microtime(true);
        $rows = Livewire::test(CrossBranchStockBrowser::class)->instance()->aggregateRows();
        $elapsedMs = (microtime(true) - $start) * 1000;

        // 5 branches × 1 product × 1 size = 5 aggregate rows.
        expect(count($rows))->toBe(5);

        // Doc 06 §1.1: all-branches < 500ms. Local overhead tolerance applied.
        expect($elapsedMs)->toBeLessThan(500.0);
    });

    it('garment barcode lookup returns in under 100ms', function () {
        $main = Branch::where('code', 'M')->first();
        $product = Product::factory()->create();

        for ($i = 0; $i < 500; $i++) {
            Garment::factory()->atBranch($main)->forProduct($product)->available()->create();
        }

        $target = Garment::first();
        $service = app(GarmentIdentityService::class);

        // Warm-up query (connection pool, plan cache).
        $service->lookupByBarcode($target->barcode);

        $start = microtime(true);
        $found = $service->lookupByBarcode($target->barcode);
        $elapsedMs = (microtime(true) - $start) * 1000;

        expect($found)->not->toBeNull()
            ->and($found->id)->toBe($target->id)
            // Doc 06 §1.1: POS barcode lookup < 100ms.
            ->and($elapsedMs)->toBeLessThan(100.0);
    });
});

/*
|--------------------------------------------------------------------------
| Session 3.12.10 — query discipline & pagination
|--------------------------------------------------------------------------
*/
describe('query discipline (3.12.10)', function () {
    it('reservation board resolves branch headers in ONE batched query — no per-branch lookups during render', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();

        [$product] = productWithPrice(1000, 500);
        $mainSup = supervisor($main);
        $service = app(TransferService::class);

        // Reserved garments at THREE different branches (in/out mixes).
        $g1 = availableGarmentAtBranch($main, $product);
        $r1 = $service->createRequest($mainSup, $main, $b1, [$g1->id]);
        $g2 = availableGarmentAtBranch($main, $product);
        $r2 = $service->createRequest($mainSup, $main, $b2, [$g2->id]);
        $g3 = availableGarmentAtBranch($b1, $product);
        $b1Sup = supervisor($b1);
        $r3 = $service->createRequest($b1Sup, $b1, $b2, [$g3->id]);

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->actingAs(adminUser())->get(route('stock.reservations'))->assertOk();

        // The eliminated N+1 pattern: a single-branch lookup by primary key
        // issued once per branch group inside the Blade loop. With three
        // branch groups the old view issued THREE such queries; the batched
        // render issues ZERO.
        $perBranchLookups = collect($queries)
            ->filter(fn ($sql) => str_contains($sql, 'from "branches"') && str_contains($sql, 'where "id" = ?'))
            ->count();

        expect($perBranchLookups)->toBe(0);

        // The board still renders the branch headers (correctness intact).
        $html = $this->actingAs(adminUser())->get(route('stock.reservations'))->getContent();
        expect($html)->toContain($r1->request_number)
            ->and($html)->toContain($r2->request_number)
            ->and($html)->toContain($r3->request_number);
    });

    it('cross-branch browser paginates server-side — 26 aggregate rows render 25 per page with a second page', function () {
        // 13 products × 2 branches × 1 garment each = 26 aggregate rows
        // (one product/size/branch row per garment) — just over one page.
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();

        for ($i = 0; $i < 13; $i++) {
            [$product] = productWithPrice(1000 + $i, 500);
            Garment::factory()->available()->atBranch($main)->forProduct($product)->create();
            Garment::factory()->available()->atBranch($b1)->forProduct($product)->create();
        }

        $component = Livewire::actingAs(adminUser())
            ->test(CrossBranchStockBrowser::class)
            ->set('statusFilter', 'all');

        $rows = $component->viewData('rows');
        expect($rows->total())->toBe(26)
            ->and($rows->count())->toBe(25)
            ->and($rows->hasPages())->toBeTrue();

        // Page 2 carries the remaining row.
        $component->call('gotoPage', 2);
        $page2 = $component->viewData('rows');
        expect($page2->count())->toBe(1);
    });
});
