<?php

/*
|--------------------------------------------------------------------------
| Session 7.7 (docs/16 R3) — the projection migration's own read tests
|--------------------------------------------------------------------------
|
| The docs/16 R3 migration landed: CrossBranchStockBrowser's aggregate and
| StockProjectionService::getAvailableStockForBranch() read the
| `garment_current_stock` projection (docs/11 Phase 7's deferred item),
| gated by the extended consistency battery
| (tests/Feature/Inventory/ProjectionConsistencyTest.php). THIS file
| carries the migration's two remaining acceptance criteria:
|
|  1. THE SEEDED PARITY TEST — the stock screens must render IDENTICAL
|     numbers before/after the migration. "Before" is the base table: the
|     test seeds a mixed-status scenario through the sanctioned movement
|     service, then asserts the browser's projection-driven aggregate rows
|     equal a direct base-table aggregation bucket for bucket, and the
|     migrated per-branch available list returns exactly the base table's
|     available garment ids (same order, relations resolved).
|
|  2. THE EXPLAIN/toSql EVIDENCE — the migrated queries' SQL must show the
|     state predicates riding the projection (gcs.current_status /
|     gcs.current_branch_id — `idx_gcs_status_branch`), with `garments`
|     joined only for the product/size keys and the per-garment attributes;
|     and the plans are recorded (EXPLAIN ANALYZE) on a bulk-seeded
|     volume — the numbers quoted in docs/25 §Session 7.7 execution notes
|     and the commit message.
*/

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Http\Livewire\Stock\CrossBranchStockBrowser;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Inventory\Services\StockProjectionService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    if (! auth()->check()) {
        auth()->login(User::factory()->create());
    }

    $this->movementService = app(InventoryMovementService::class);
    $this->projectionService = app(StockProjectionService::class);
    $this->main = Branch::where('code', 'M')->firstOrFail();
    $this->b1 = Branch::where('code', 'B1')->firstOrFail();
    $this->b2 = Branch::where('code', 'B2')->firstOrFail();
});

/**
 * EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) a query and return the decoded
 * root plan node — the recording helper for the Session 7.7 evidence.
 */
function prmExplainPlan(string $sql, array $bindings): array
{
    $rows = DB::select('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$sql, $bindings);

    return json_decode(collect($rows)->pluck('QUERY PLAN')->implode(''), true)[0] ?? [];
}

/**
 * Every relation name a plan (recursively) scans.
 */
function prmPlanRelations(array $node, array &$names = []): array
{
    if (isset($node['Relation Name'])) {
        $names[] = $node['Relation Name'];
    }

    foreach ($node['Plans'] ?? [] as $child) {
        prmPlanRelations($child, $names);
    }

    return $names;
}

test('parity: the projection-driven browser renders IDENTICAL numbers to the base table, bucket for bucket', function () {
    $this->seed(RolePermissionSeeder::class);

    $productA = Product::factory()->create();
    $sizeA = ProductSize::factory()->for($productA)->create();
    $productB = Product::factory()->create();
    $sizeB = ProductSize::factory()->for($productB)->create();
    $service = $this->movementService;

    $make = function (Branch $branch, Product $product, ProductSize $size) use ($service) {
        $garment = Garment::factory()->for($product)->for($size)->create(['current_branch_id' => $branch->id]);
        $service->record($garment, InventoryMovement::TYPE_GOODS_RECEIPT, ['to_branch_id' => $branch->id]);

        return $garment->fresh();
    };

    // The mixed-status scenario, per branch, across two products:
    // 2 available (one per product), 1 reserved, 1 in_transit toward the
    // NEXT branch, 1 frozen, 1 missing — plus two sizeless garments.
    $inTransitDestination = ['M' => $this->b1->id, 'B1' => $this->b2->id, 'B2' => $this->main->id];

    foreach ([$this->main, $this->b1, $this->b2] as $index => $branch) {
        $available = $make($branch, $productA, $sizeA);
        $make($branch, $productB, $sizeB);

        $reserved = $make($branch, $productA, $sizeA);
        $service->record($reserved, InventoryMovement::TYPE_RESERVATION, [
            'reference_type' => 'transfer_request',
            'reference_id' => 100 + $index,
        ]);

        $transit = $make($branch, $productB, $sizeB);
        $service->record($transit, InventoryMovement::TYPE_RESERVATION, [
            'reference_type' => 'transfer_request',
            'reference_id' => 200 + $index,
        ]);
        $service->record($transit, InventoryMovement::TYPE_TRANSFER_DISPATCH, ['to_branch_id' => $inTransitDestination[$branch->code]]);

        $frozen = $make($branch, $productA, $sizeA);
        $service->record($frozen, InventoryMovement::TYPE_STOCK_COUNT_FREEZE, ['notes' => 'parity fixture: count freeze']);

        $missing = $make($branch, $productB, $sizeB);
        $service->record($missing, InventoryMovement::TYPE_MISSING_REPORT, ['notes' => 'parity fixture: missing']);

        // Two sizeless garments (the LEFT JOIN shape must survive): one
        // available, one missing — at Main and B1 only.
        if ($index < 2) {
            $sizeless = Garment::factory()->for($productA)->create(['current_branch_id' => $branch->id]);
            $service->record($sizeless, InventoryMovement::TYPE_GOODS_RECEIPT, ['to_branch_id' => $branch->id]);

            $sizelessMissing = Garment::factory()->for($productB)->create(['current_branch_id' => $branch->id]);
            $service->record($sizelessMissing, InventoryMovement::TYPE_GOODS_RECEIPT, ['to_branch_id' => $branch->id]);
            $service->record($sizelessMissing->fresh(), InventoryMovement::TYPE_MISSING_REPORT, ['notes' => 'parity fixture: sizeless missing']);
        }
    }

    // THE BASE TABLE (what the screens rendered BEFORE the migration).
    $statuses = [
        Garment::STATUS_AVAILABLE,
        Garment::STATUS_RESERVED,
        Garment::STATUS_IN_TRANSIT,
        Garment::STATUS_FROZEN,
        Garment::STATUS_MISSING,
    ];

    $baseRows = Garment::query()
        ->select(
            'garments.product_id',
            'garments.product_size_id',
            'garments.current_branch_id',
            DB::raw("COUNT(*) FILTER (WHERE garments.current_status = 'available') as available_count"),
            DB::raw("COUNT(*) FILTER (WHERE garments.current_status = 'reserved') as reserved_count"),
            DB::raw("COUNT(*) FILTER (WHERE garments.current_status = 'in_transit') as in_transit_count"),
            DB::raw("COUNT(*) FILTER (WHERE garments.current_status = 'frozen') as frozen_count"),
            DB::raw("COUNT(*) FILTER (WHERE garments.current_status = 'missing') as missing_count"),
        )
        ->whereIn('garments.current_status', $statuses)
        ->groupBy('garments.product_id', 'garments.product_size_id', 'garments.current_branch_id')
        ->get()
        ->keyBy(fn ($row) => implode('|', [$row->product_id, $row->product_size_id, $row->current_branch_id]));

    // THE MIGRATED BROWSER (projection-driven) — identical numbers per row.
    $browserRows = app(CrossBranchStockBrowser::class)->aggregateRows()
        ->keyBy(fn ($row) => implode('|', [$row->product_id, $row->product_size_id, $row->current_branch_id]));

    expect($browserRows->keys()->sort()->values()->all())
        ->toBe($baseRows->keys()->sort()->values()->all(), 'the browser shows exactly the base table buckets');

    foreach ($baseRows as $key => $base) {
        $row = $browserRows[$key];

        expect((int) $row->available_count)->toBe((int) $base->available_count, "available differs at {$key}")
            ->and((int) $row->reserved_count)->toBe((int) $base->reserved_count, "reserved differs at {$key}")
            ->and((int) $row->in_transit_count)->toBe((int) $base->in_transit_count, "in_transit differs at {$key}")
            ->and((int) $row->frozen_count)->toBe((int) $base->frozen_count, "frozen differs at {$key}")
            ->and((int) $row->missing_count)->toBe((int) $base->missing_count, "missing differs at {$key}");
    }

    // THE MIGRATED PER-BRANCH LIST — identical ids, same order.
    foreach ([$this->main, $this->b1] as $branch) {
        $migrated = $this->projectionService->getAvailableStockForBranch($branch)->pluck('id')->all();
        $baseTable = Garment::where('current_status', Garment::STATUS_AVAILABLE)
            ->where('current_branch_id', $branch->id)
            ->orderBy('fiscal_year_serial')->pluck('id')->all();

        expect($migrated)->toBe($baseTable, "the available list differs at {$branch->code}");
    }

    $first = $this->projectionService->getAvailableStockForBranch($this->main)->first();
    expect($first)->not->toBeNull()
        ->and($first->relationLoaded('product'))->toBeTrue('the base-table relations still resolve')
        ->and($first->product->id)->toBe($first->product_id);

    // THE SCREEN: the rendered numbers ARE the base table's numbers. The
    // default (available) view shows one available garment per bucket.
    $component = Livewire::test(CrossBranchStockBrowser::class);
    $html = $component->html();

    expect($html)->toContain($productA->name)
        ->and($html)->toContain('>1<');

    $component->set('statusFilter', 'frozen');
    expect($component->html())->toContain('>1<');

    $component->set('statusFilter', 'missing');
    expect($component->html())->toContain('>1<');
});

test('evidence: the migrated queries ride the projection (toSql) and the plans are recorded (EXPLAIN ANALYZE)', function () {
    // Bulk seed a measurement volume (the R4.3 procedure shape — one
    // generate_series insert, a realistic status mix, two branches).
    $fy = FiscalYear::active()->firstOrFail();
    $product = Product::factory()->create();
    $size = ProductSize::factory()->for($product)->create();

    DB::statement(
        "INSERT INTO garments (internal_id, barcode, fiscal_year_id, fiscal_year_serial, product_id, product_size_id, purchase_cost, current_status, current_branch_id, is_clearance, created_at, updated_at)
         SELECT gen_random_uuid(), 'NND-EXPLAIN-' || g, :fy::bigint, 'EX77-' || lpad(g::text, 6, '0'), :pid::bigint,
                (CASE WHEN g % 3 = 0 THEN NULL ELSE :psid::bigint END), 250.00,
                (ARRAY['available','available','available','reserved','in_transit','frozen','missing'])[1 + (g % 7)],
                (CASE WHEN g % 2 = 0 THEN :main::bigint ELSE :b1::bigint END),
                false, now(), now()
         FROM generate_series(1, 900) g",
        [
            'fy' => $fy->id, 'pid' => $product->id, 'psid' => $size->id,
            'main' => $this->main->id, 'b1' => $this->b1->id,
        ]
    );

    DB::statement(
        "INSERT INTO garment_current_stock (garment_id, current_status, current_branch_id, current_location_id, updated_at)
         SELECT id, current_status, current_branch_id, current_location_id, now() FROM garments WHERE barcode LIKE 'NND-EXPLAIN-%'"
    );

    expect(Garment::where('barcode', 'like', 'NND-EXPLAIN-%')->count())->toBe(900);

    // ── The browser aggregate: toSql evidence ──────────────────────────
    $browser = app(CrossBranchStockBrowser::class);
    $method = new ReflectionMethod($browser, 'aggregateQueryBuilder');
    $query = $method->invoke($browser);
    $sql = $query->toSql();
    $bindings = $query->getBindings();

    expect($sql)->toContain('"garment_current_stock" as "gcs"')
        ->and($sql)->toContain('"gcs"."current_status" in (?, ?, ?, ?, ?)')
        ->and(substr_count($sql, 'FILTER (WHERE gcs.current_status ='))->toBe(5, 'the five tracked status buckets ride the projection')
        ->and($sql)->not->toContain("g.current_status = 'available'")
        ->and($sql)->not->toContain('"g"."current_status"');

    $plan = prmExplainPlan($sql, $bindings);
    $relations = prmPlanRelations($plan['Plan']);

    expect($relations)->toContain('garment_current_stock')
        ->and($relations)->toContain('garments');

    // ── The per-branch available list: the EXECUTED sql, captured ──────
    DB::enableQueryLog();
    $this->projectionService->getAvailableStockForBranch($this->main);
    $entry = collect(DB::getQueryLog())->first(fn ($q) => str_contains($q['query'], 'garment_current_stock'));

    expect($entry)->not->toBeNull('the migrated read must query the projection')
        ->and($entry['query'])->toContain('"gcs"."current_status" = ?')
        ->and($entry['query'])->toContain('"gcs"."current_branch_id" = ?')
        ->and($entry['query'])->not->toContain('"garments"."current_status" = ?');

    $listPlan = prmExplainPlan($entry['query'], $entry['bindings']);
    $listRelations = prmPlanRelations($listPlan['Plan']);

    expect($listRelations)->toContain('garment_current_stock');

    // ── The recorded numbers (docs/25 §Session 7.7 execution notes) ────
    dump('7.7 browser aggregate — planning: '.$plan['Planning Time'].' ms, execution: '.$plan['Execution Time']
        .' ms, root node: '.$plan['Plan']['Node Type'].' (cost '.$plan['Plan']['Total Cost'].', rows '.$plan['Plan']['Plan Rows'].')'
        .' — relations: '.implode(', ', array_unique($relations)));
    dump('7.7 available-for-branch — planning: '.$listPlan['Planning Time'].' ms, execution: '.$listPlan['Execution Time']
        .' ms, root node: '.$listPlan['Plan']['Node Type'].' (cost '.$listPlan['Plan']['Total Cost'].', rows '.$listPlan['Plan']['Plan Rows'].')'
        .' — relations: '.implode(', ', array_unique($listRelations))
        .' — shared hit/read blocks: '.$listPlan['Plan']['Shared Hit Blocks'].'/'.$listPlan['Plan']['Shared Read Blocks']);

    // The migrated list read still returns Garment models with relations.
    $list = $this->projectionService->getAvailableStockForBranch($this->main);
    expect($list)->not->toBeEmpty()
        ->and($list->first()->relationLoaded('product'))->toBeTrue();
});
