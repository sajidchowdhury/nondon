<?php

/*
|--------------------------------------------------------------------------
| Session 7.4 — Real PostgreSQL contention for the stock-control decisions
|--------------------------------------------------------------------------
|
| docs/25 §Session 7.4 deliverable 6 — on the two-connection harness of
| StockCountFreezeConcurrencyTest.php (genuine row locks; the competitor on
| committed state through its own PDO session):
|
|   1. Approve vs POS sale on the garment — the SALE wins: the in-flight sale
|      holds the garment lock; the approval blocks (55P03); the sale
|      commits (sold); the approval retry is refused BY NAME (the registry:
|      sold is outside the stock_adjustment from-set) — zero rows.
|   2. Approve vs POS sale — the ADJUSTMENT wins (adjusted-to-missing):
|      the in-flight approval (count lock → garment lock → uncommitted
|      `missing` flip) blocks the sale (55P03); the approval commits; the
|      sale retry is refused — GarmentNotAvailable carrying `missing`.
|   3. Two approvals of ONE line: the in-flight decision holds the count
|      row; the second blocks (55P03) before reading; the first commits;
|      the retry is refused by name (already decided) — exactly one row.
|   4. Release vs sale: a sale BEFORE the release is refused frozen (the
|      named copy) — the committed status decides, no lock is ever
|      contested; an in-flight release (count lock → garment lock →
|      uncommitted release) blocks a second finalize (55P03) on the count
|      row; after the commit the retry finalize completes (the garment is
|      already released → skipped) and the POS sale goes through — the
|      release makes the garment sellable.
*/

use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\StockLocation;
use App\Modules\Sales\Exceptions\GarmentNotAvailableException;
use App\Modules\Sales\Services\SaleService;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Models\StockCountLine;
use App\Modules\StockCount\Services\StockAdjustmentService;
use App\Modules\StockCount\Services\StockCountService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const SCAC_LOCK_TIMEOUT_MS = 300;

beforeEach(function () {
    if (! Schema::hasTable('users')) {
        $this->artisan('migrate', ['--force' => true]);
    }

    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    config(['database.connections.pgsql_alt' => config('database.connections.pgsql')]);
    DB::purge('pgsql_alt');
    DB::reconnect('pgsql_alt');

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->admin = adminUser();
    $this->adjustments = app(StockAdjustmentService::class);
    $this->counts = app(StockCountService::class);
});

afterEach(function () {
    $alt = scacAltConnection();
    if ($alt->transactionLevel() > 0) {
        try {
            $alt->rollBack();
        } catch (Throwable $e) {
            // already closed — nothing to release
        }
    }

    DB::statement("set lock_timeout to '0'");

    $tables = collect(DB::select(
        "select tablename from pg_tables where schemaname = 'public' and tablename <> 'migrations'"
    ))->pluck('tablename')->all();

    if ($tables !== []) {
        DB::statement("set lock_timeout to '2s'");
        try {
            DB::statement('truncate table '.implode(', ', $tables).' restart identity cascade');
        } finally {
            DB::statement("set lock_timeout to '0'");
        }
    }
});

function scacAltConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

function scacExpectLockTimeout($testCase, callable $attempt): void
{
    DB::statement("set lock_timeout to '".SCAC_LOCK_TIMEOUT_MS."ms'");

    try {
        $attempt();
        $testCase->fail('Expected the operation to block on a held lock (SQLSTATE 55P03), but it completed without contention.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('55P03');
    } finally {
        DB::statement("set lock_timeout to '0'");
    }
}

/**
 * A submitted freeze-NONE count at B1: A scanned clean, W scanned on another
 * shelf (wrong_location — UNDECIDED), M never scanned (missing, applied).
 * The garments carry a priced product so a POS sale can be driven.
 *
 * @return array{count: StockCount, lines: array<string, StockCountLine>, garments: array<string, Garment>}
 */
function scacSubmittedCount(): array
{
    $b1 = Branch::where('code', 'B1')->first();
    [$product] = productWithPrice(1000, 500);

    $g = [];
    foreach (['a', 'w', 'm'] as $key) {
        $g[$key] = Garment::factory()->atBranch($b1)->forProduct($product)->create();
    }
    $shelf = StockLocation::create(['branch_id' => $b1->id, 'code' => 'SHELF-C', 'name' => 'Branch 1 - Shelf C', 'type' => 'retail', 'is_active' => true]);

    $counter = salesperson($b1);
    $count = app(StockCountService::class)->initiate(supervisor($b1), $b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);
    app(StockCountService::class)->recordFinding($count, $g['a']->barcode, $counter);
    app(StockCountService::class)->recordFinding($count, $g['w']->barcode, $counter, $shelf->id);
    $count = app(StockCountService::class)->complete($count->fresh(), $counter);

    $lines = [];
    foreach (['a', 'w', 'm'] as $key) {
        $lines[$key] = StockCountLine::where('stock_count_id', $count->id)->where('garment_id', $g[$key]->id)->first();
    }

    $count = app(StockCountService::class)->submit($count->fresh(), supervisor($b1), [
        $lines['w']->id => 'Found on another shelf',
        $lines['m']->id => 'Not found',
    ]);

    expect($lines['w']->fresh()->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_WRONG_LOCATION);

    return ['count' => $count->fresh(), 'lines' => $lines, 'garments' => $g];
}

/** Mirror an in-flight POS sale: the garment lock + the uncommitted sold flip + the projection. */
function scacHoldSaleInFlight(Garment $garment): void
{
    $alt = scacAltConnection();
    $alt->beginTransaction();
    $rows = $alt->select('select id, current_status from garments where id = ? for update', [$garment->id]);
    expect($rows)->not()->toBeEmpty('the competing sale must acquire the garment row lock');
    $alt->statement('update garments set current_status = ? where id = ?', [Garment::STATUS_SOLD, $garment->id]);
    $alt->statement('update garment_current_stock set current_status = ? where garment_id = ?', [Garment::STATUS_SOLD, $garment->id]);
}

/**
 * Mirror the REAL decision transaction mid-flight in its write order: the
 * COUNT row lock, the garment lock, the uncommitted adjustment row, the
 * uncommitted status flip + projection.
 */
function scacHoldDecisionInFlight(StockCount $count, StockCountLine $line, Garment $garment, int $adminId, string $flipTo): void
{
    $alt = scacAltConnection();
    $alt->beginTransaction();
    $alt->statement('select id from stock_counts where id = ? for update', [$count->id]);
    $rows = $alt->select('select id, current_status from garments where id = ? for update', [$garment->id]);
    expect($rows)->not()->toBeEmpty('the competing decision must acquire the garment row lock');

    $alt->statement(
        'insert into stock_adjustments (stock_count_id, garment_id, adjustment_type, from_status, to_status, from_branch_id, to_branch_id, reason, approved_by, approved_at, status, stock_count_line_id, created_at)'
        ." values (?, ?, 'status_change', ?, ?, ?, ?, 'in-flight decision (race mirror)', ?, now(), 'approved', ?, now())",
        [$count->id, $garment->id, $garment->current_status, $flipTo, $garment->current_branch_id, $garment->current_branch_id, $adminId, $line->id],
    );

    $alt->statement('update garments set current_status = ? where id = ?', [$flipTo, $garment->id]);
    $alt->statement('update garment_current_stock set current_status = ? where garment_id = ?', [$flipTo, $garment->id]);
}

/**
 * Mirror the REAL finalize transaction mid-flight: the COUNT row lock, the
 * garment lock, the uncommitted release movement, the uncommitted available
 * flip + projection. (The count's own status flip is written later in the
 * real transaction — deliberately not mirrored; the assertions scope to
 * the garment.)
 */
function scacHoldReleaseInFlight(StockCount $count, Garment $garment, int $adminId): void
{
    $alt = scacAltConnection();
    $alt->beginTransaction();
    $alt->statement('select id from stock_counts where id = ? for update', [$count->id]);
    $rows = $alt->select('select id, current_status from garments where id = ? for update', [$garment->id]);
    expect($rows)->not()->toBeEmpty('the competing release must acquire the garment row lock');

    $alt->statement(
        'insert into inventory_movements (garment_id, movement_type, from_branch_id, to_branch_id, from_status, to_status, reference_type, reference_id, performed_by, performed_at, notes)'
        ." values (?, 'stock_count_release', ?, ?, ?, ?, 'stock_count', ?, ?, now(), 'in-flight release (race mirror)')",
        [$garment->id, $garment->current_branch_id, $garment->current_branch_id, Garment::STATUS_FROZEN, Garment::STATUS_AVAILABLE, $count->id, $adminId],
    );

    $alt->statement('update garments set current_status = ? where id = ?', [Garment::STATUS_AVAILABLE, $garment->id]);
    $alt->statement('update garment_current_stock set current_status = ? where garment_id = ?', [Garment::STATUS_AVAILABLE, $garment->id]);
}

describe('approve vs POS sale on the same garment — exactly one winner', function () {
    it('the in-flight SALE holds the garment lock; the approval blocks (55P03); the sale commits; the approval retry is refused BY NAME (sold is outside the from-set) — zero rows', function () {
        ['count' => $count, 'lines' => $lines, 'garments' => $g] = scacSubmittedCount();

        scacHoldSaleInFlight($g['w']);

        scacExpectLockTimeout($this, fn () => $this->adjustments->decide($lines['w']->fresh(), $this->admin, 'approve'));

        expect(StockAdjustment::count())->toBe(0, 'the blocked approval wrote nothing');

        scacAltConnection()->commit();

        expect($g['w']->fresh()->current_status)->toBe(Garment::STATUS_SOLD);

        try {
            $this->adjustments->decide($lines['w']->fresh(), $this->admin, 'approve');
            $this->fail('a sold garment cannot be adjusted');
        } catch (StockCountException $e) {
            expect($e->getMessage())->toContain('the registry allows the correction from')
                ->and($e->getMessage())->toContain('sold');
        }

        expect(StockAdjustment::count())->toBe(0)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_ADJUSTMENT)->count())->toBe(0)
            ->and($g['w']->fresh()->current_status)->toBe(Garment::STATUS_SOLD);
    });

    it('the in-flight ADJUSTMENT holds the locks; the POS sale blocks (55P03); the adjustment commits (missing); the sale retry is refused — adjusted-to-missing cannot be sold', function () {
        ['count' => $count, 'lines' => $lines, 'garments' => $g] = scacSubmittedCount();

        scacHoldDecisionInFlight($count, $lines['w'], $g['w'], $this->admin->id, Garment::STATUS_MISSING);

        $seller = salesperson($this->b1);
        $this->actingAs($seller);

        scacExpectLockTimeout($this, fn () => app(SaleService::class)->complete($seller, $this->b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $g['w']->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]));

        expect(DB::table('sale_invoices')->count())->toBe(0);

        scacAltConnection()->commit();

        expect($g['w']->fresh()->current_status)->toBe(Garment::STATUS_MISSING);

        try {
            app(SaleService::class)->complete($seller, $this->b1, [
                'sale_type' => 'retail',
                'items' => [['garment_id' => $g['w']->id]],
                'payments' => [['method' => 'cash', 'amount' => 1000]],
            ]);
            $this->fail('a missing garment cannot be sold');
        } catch (GarmentNotAvailableException $e) {
            expect($e->currentStatus)->toBe(Garment::STATUS_MISSING);
        }

        expect(DB::table('sale_invoices')->count())->toBe(0)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_SALE)->count())->toBe(0)
            ->and(StockAdjustment::count())->toBe(1, 'the committed winner — exactly one decision');
    });
});

describe('two approvals of ONE line — exactly one decision', function () {
    it('the in-flight decision holds the count row; the second blocks (55P03) before reading; the first commits; the retry is refused by name', function () {
        ['count' => $count, 'lines' => $lines, 'garments' => $g] = scacSubmittedCount();

        scacHoldDecisionInFlight($count, $lines['w'], $g['w'], $this->admin->id, Garment::STATUS_MISSING);

        scacExpectLockTimeout($this, fn () => $this->adjustments->decide($lines['w']->fresh(), $this->admin, 'reject', [], 'The second decision'));

        expect(StockAdjustment::count())->toBe(0, 'the mirror row is uncommitted — invisible; the blocked decision wrote nothing');

        scacAltConnection()->commit();

        expect(StockAdjustment::count())->toBe(1);

        try {
            $this->adjustments->decide($lines['w']->fresh(), $this->admin, 'reject', [], 'The second decision');
            $this->fail('a decided line is immutable');
        } catch (StockCountException $e) {
            expect($e->getMessage())->toContain('already "approved"');
        }

        expect(StockAdjustment::count())->toBe(1)
            ->and($g['w']->fresh()->current_status)->toBe(Garment::STATUS_MISSING);
    });
});

describe('release vs sale — the committed state decides; the release makes the garment sellable', function () {
    it('a sale BEFORE the release is refused frozen (the named copy); an in-flight release blocks a second finalize (55P03); after the commit the retry finalize completes and the sale goes through', function () {
        $b1 = Branch::where('code', 'B1')->first();
        [$product] = productWithPrice(1000, 500);
        $frozen = Garment::factory()->atBranch($b1)->forProduct($product)->create();
        $missing = Garment::factory()->atBranch($b1)->forProduct($product)->create();

        $counter = salesperson($b1);
        $count = $this->counts->initiate(supervisor($b1), $b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH);
        $this->counts->recordFinding($count, $frozen->barcode, $counter);
        $count = $this->counts->complete($count->fresh(), $counter);
        $missingLine = StockCountLine::where('stock_count_id', $count->id)->where('garment_id', $missing->id)->first();
        $count = $this->counts->submit($count->fresh(), supervisor($b1), [$missingLine->id => 'Not found']);
        $this->adjustments->decide($missingLine->fresh(), $this->admin, 'reject', [], 'Stays missing');

        expect($frozen->fresh()->current_status)->toBe(Garment::STATUS_FROZEN)
            ->and($count->fresh()->status)->toBe(StockCount::STATUS_SUBMITTED);

        // (a) A sale before the release: refused frozen, by name.
        $seller = salesperson($b1);
        $this->actingAs($seller);

        try {
            app(SaleService::class)->complete($seller, $b1, [
                'sale_type' => 'retail',
                'items' => [['garment_id' => $frozen->id]],
                'payments' => [['method' => 'cash', 'amount' => 1000]],
            ]);
            $this->fail('a frozen garment cannot be sold');
        } catch (GarmentNotAvailableException $e) {
            expect($e->currentStatus)->toBe(Garment::STATUS_FROZEN)
                ->and($e->getMessage())->toContain('frozen for stock count');
        }

        // (b) The release in-flight: a second finalize blocks on the count row.
        scacHoldReleaseInFlight($count, $frozen, $this->admin->id);

        scacExpectLockTimeout($this, fn () => $this->counts->finalize($count->fresh(), $this->admin, 'approve'));

        scacAltConnection()->commit();

        expect($frozen->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE);

        // The retry completes: the garment is already released (skipped),
        // the count is approved, no second release movement.
        $approved = $this->counts->finalize($count->fresh(), $this->admin, 'approve');

        expect($approved->status)->toBe(StockCount::STATUS_APPROVED)
            ->and($approved->isFrozen())->toBeFalse()
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_RELEASE)->count())->toBe(1);

        // The committed state is `available` — the sale goes through now.
        $invoice = app(SaleService::class)->complete($seller, $b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $frozen->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);

        expect($frozen->fresh()->current_status)->toBe(Garment::STATUS_SOLD)
            ->and($invoice)->not->toBeNull()
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_RELEASE)->count())->toBe(1, 'only the mirror\'s release — the retry skipped the already-released garment');
    });
});
