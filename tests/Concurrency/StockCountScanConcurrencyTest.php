<?php

/*
|--------------------------------------------------------------------------
| Session 7.3 — Real PostgreSQL contention for the count's scan surface
|--------------------------------------------------------------------------
|
| Two races the scan surface must win (docs/25 §Session 7.3 — "the
| unexpected line created exactly once"; the completion's state refusal),
| on the two-connection harness of StockCountFreezeConcurrencyTest.php:
|
|   1. Two counters scan the SAME unexpected garment at the same moment.
|      The first scan in-flight (the ALT mirror: the COUNT row lock, the
|      garment row lock, the uncommitted unexpected line) holds the locks;
|      the second (the REAL service) blocks (55P03) on the count row;
|      the first commits; the retry finds the committed line and UPDATES
|      it — exactly ONE line, the UNIQUE(stock_count_id, garment_id)
|      backstop never violated.
|
|   2. A scan racing the COMPLETION. The completion in-flight (the count
|      row lock, the uncommitted `counted` status) blocks the scan before
|      it reads anything; the completion commits; the scan retry is refused
|      BY STATUS — nothing written under a counted document.
|
| Lock order in both methods: the COUNT row first, then the garment row —
| the two actions serialize on the document before touching anything else.
*/

use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Organization\Models\Branch;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Models\StockCountLine;
use App\Modules\StockCount\Services\StockCountService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const SCN_LOCK_TIMEOUT_MS = 300;

beforeEach(function () {
    if (! Schema::hasTable('users')) {
        $this->artisan('migrate', ['--force' => true]);
    }

    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    config(['database.connections.pgsql_alt' => config('database.connections.pgsql')]);
    DB::purge('pgsql_alt');
    DB::reconnect('pgsql_alt');

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->supervisor = supervisor($this->b1);
    $this->counter = salesperson($this->b1);
    $this->service = app(StockCountService::class);
});

afterEach(function () {
    $alt = scnAltConnection();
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

function scnAltConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

/** The line for a garment on a count. */
function scnLineFor(StockCount $count, Garment $garment): ?StockCountLine
{
    return StockCountLine::where('stock_count_id', $count->id)->where('garment_id', $garment->id)->first();
}

function scnExpectLockTimeout($testCase, callable $attempt): void
{
    DB::statement("set lock_timeout to '".SCN_LOCK_TIMEOUT_MS."ms'");

    try {
        $attempt();
        $testCase->fail('Expected the operation to block on a held lock (SQLSTATE 55P03), but it completed without contention.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('55P03');
    } finally {
        DB::statement("set lock_timeout to '0'");
    }
}

/** A real count at B1 over one present garment. */
function scnCountAtB1(): array
{
    $garment = Garment::factory()->atBranch(Branch::where('code', 'B1')->first())->forProduct(Product::factory()->create())->create();
    $count = app(StockCountService::class)->initiate(
        supervisor(Branch::where('code', 'B1')->first()),
        Branch::where('code', 'B1')->first(),
        StockCount::SCOPE_FULL,
        null,
        StockCount::FREEZE_NONE,
    );

    return [$count, $garment];
}

/** Mirror an in-flight scan of an UNEXPECTED garment: count lock → garment lock → the uncommitted line. */
function scnHoldScanInFlight(StockCount $count, Garment $garment): void
{
    $alt = scnAltConnection();
    $alt->beginTransaction();
    $alt->statement('select id from stock_counts where id = ? for update', [$count->id]);
    $rows = $alt->select('select id, current_status from garments where id = ? for update', [$garment->id]);
    expect($rows)->not()->toBeEmpty('the competing scan must acquire the garment row lock');
    $alt->statement(
        'insert into stock_count_lines (stock_count_id, garment_id, expected_status, expected_branch_id, expected_location_id, physical_status, was_found, discrepancy_type, created_at)'
        ." values (?, ?, null, null, null, ?, true, 'unexpected', now())",
        [$count->id, $garment->id, $garment->current_status],
    );
}

/** Mirror an in-flight completion: the count row lock + the uncommitted `counted` status. */
function scnHoldCompletionInFlight(StockCount $count, int $actorId): void
{
    $alt = scnAltConnection();
    $alt->beginTransaction();
    $alt->statement('select id from stock_counts where id = ? for update', [$count->id]);
    $alt->statement("update stock_counts set status = 'counted', physical_count = 0, discrepancy_count = 1, counted_by = ?, completed_at = now() where id = ?", [$actorId, $count->id]);
}

describe('two counters scan the same UNEXPECTED garment — exactly one line', function () {
    it('the in-flight scan holds the locks; the second blocks (55P03); the first commits; the retry UPDATES the same line', function () {
        [$count, $own] = scnCountAtB1();
        $foreign = Garment::factory()->atBranch($this->b2)->forProduct(Product::factory()->create())->create();

        scnHoldScanInFlight($count, $foreign);

        // The REAL second scan blocks on the count row — before it reads anything.
        scnExpectLockTimeout($this, fn () => $this->service->recordFinding($count, $foreign->barcode, $this->counter));

        expect(StockCountLine::where('garment_id', $foreign->id)->count())->toBe(0, 'the in-flight line is uncommitted — invisible; the blocked scan wrote nothing');

        scnAltConnection()->commit();

        // The retry finds the committed line and updates it in place.
        $line = $this->service->recordFinding($count, $foreign->barcode, $this->counter);

        expect(StockCountLine::where('stock_count_id', $count->id)->count())->toBe(2, 'the snapshot line + ONE unexpected line')
            ->and(StockCountLine::where('stock_count_id', $count->id)->where('garment_id', $foreign->id)->count())->toBe(1)
            ->and($line->was_found)->toBeTrue()
            ->and($line->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_UNEXPECTED)
            ->and(scnLineFor($count, $own)->fresh()->was_found)->toBeFalse();

        $this->service->complete($count->fresh(), $this->counter);

        expect((int) $count->fresh()->physical_count)->toBe(1)
            ->and((int) $count->fresh()->discrepancy_count)->toBe(2, 'the unexpected garment + the own garment never scanned');
    });
});

describe('a scan racing the completion — the document\'s status decides', function () {
    it('the in-flight completion holds the count row; the scan blocks (55P03); the completion commits; the scan retry is refused by status', function () {
        [$count, $garment] = scnCountAtB1();

        scnHoldCompletionInFlight($count, $this->supervisor->id);

        scnExpectLockTimeout($this, fn () => $this->service->recordFinding($count, $garment->barcode, $this->counter));

        expect(StockCountLine::where('was_found', true)->count())->toBe(0);

        scnAltConnection()->commit();

        try {
            $this->service->recordFinding($count->fresh(), $garment->barcode, $this->counter);
            $this->fail('a counted document must refuse a scan');
        } catch (StockCountException $e) {
            expect($e->getMessage())->toContain('requires in_progress');
        }

        expect(StockCountLine::where('was_found', true)->count())->toBe(0)
            ->and($count->fresh()->status)->toBe(StockCount::STATUS_COUNTED);
    });
});
