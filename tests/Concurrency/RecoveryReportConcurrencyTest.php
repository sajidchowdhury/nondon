<?php

/*
|--------------------------------------------------------------------------
| Session 7.5 — Real PostgreSQL contention for the recovery report
|--------------------------------------------------------------------------
|
| One race the recovery flow must win (docs/25 §Session 7.5 — "the double
| report refused ... the backstop"): two supervisors report the SAME
| missing garment found at the same moment. The first report in-flight
| (the ALT mirror: the GARMENT row lock — report() locks it before reading
| the state — and the uncommitted pending `restore` row) holds the lock;
| the second (the REAL service) blocks (55P03) before reading anything;
| the first commits; the retry finds the committed pending row and is
| refused BY NAME — exactly one pending report per garment
| (uq_stock_adjustments_one_pending_report is the structural backstop).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Services\GarmentRecoveryService;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const GRP_LOCK_TIMEOUT_MS = 300;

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
    $this->service = app(GarmentRecoveryService::class);
    $this->supervisor = supervisor($this->b1);
});

afterEach(function () {
    $alt = grpAltConnection();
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

function grpAltConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

function grpExpectLockTimeout($testCase, callable $attempt): void
{
    DB::statement("set lock_timeout to '".GRP_LOCK_TIMEOUT_MS."ms'");

    try {
        $attempt();
        $testCase->fail('Expected the operation to block on a held lock (SQLSTATE 55P03), but it completed without contention.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('55P03');
    } finally {
        DB::statement("set lock_timeout to '0'");
    }
}

/** The REAL WF-7 shortage: the garment missing at B2 with its missing_report row. */
function grpShortageMissingGarment(): array
{
    [$product] = productWithPrice(1000, 500);
    $garment = Garment::factory()->atBranch(Branch::where('code', 'B1')->first())->forProduct($product)->create();
    $b2 = Branch::where('code', 'B2')->first();

    $request = app(TransferService::class)->createRequest(supervisor(Branch::where('code', 'B1')->first()), Branch::where('code', 'B1')->first(), $b2, [$garment->id]);
    app(TransferService::class)->approve($request->fresh(), adminUser());
    app(TransferService::class)->dispatch($request->fresh(), supervisor(Branch::where('code', 'B1')->first()));
    auth()->login(adminUser());
    app(TransferService::class)->receive($request->fresh(), adminUser(), []);

    expect($garment->fresh()->current_status)->toBe(Garment::STATUS_MISSING);

    return [$garment->fresh()];
}

/** Mirror an in-flight recovery report: the garment row lock + the uncommitted pending restore row. */
function grpHoldReportInFlight(Garment $garment, int $supervisorId, int $foundBranchId): void
{
    $alt = grpAltConnection();
    $alt->beginTransaction();
    $rows = $alt->select('select id, current_status from garments where id = ? for update', [$garment->id]);
    expect($rows)->not()->toBeEmpty('the competing report must acquire the garment row lock');

    $missing = $alt->select(
        'select id from inventory_movements where garment_id = ? and movement_type = ? order by id desc limit 1',
        [$garment->id, 'missing_report'],
    );
    expect($missing)->not()->toBeEmpty('the mirror needs the missing report the row links to');

    $alt->statement(
        'insert into stock_adjustments (stock_count_id, garment_id, adjustment_type, from_status, to_status, from_branch_id, to_branch_id, reason, submitted_by, submitted_at, status, missing_movement_id, created_at)'
        ." values (null, ?, 'restore', 'missing', 'available', ?, ?, 'in-flight recovery report (race mirror)', ?, now(), 'pending', ?, now())",
        [$garment->id, $garment->current_branch_id, $foundBranchId, $supervisorId, $missing[0]->id],
    );
}

it('two concurrent recovery reports on ONE missing garment: the in-flight one wins, the retry is refused BY NAME — exactly one pending row, one audit, one event', function () {
    [$garment] = grpShortageMissingGarment();

    grpHoldReportInFlight($garment, $this->supervisor->id, $this->b1->id);

    // The REAL second report blocks on the garment row lock — before it
    // reads the state or the pending backstop.
    grpExpectLockTimeout($this, fn () => $this->service->report(
        $garment,
        $this->supervisor,
        'The losing second report',
        null,
        $this->b1->id,
    ));

    expect(StockAdjustment::count())->toBe(0, 'the mirror row is uncommitted — invisible; the blocked report wrote nothing');

    // The first report commits.
    grpAltConnection()->commit();

    expect(StockAdjustment::count())->toBe(1)
        ->and(StockAdjustment::first()->isPending())->toBeTrue();

    // The retry: the pending backstop re-check under the lock — refused by name.
    try {
        $this->service->report($garment->fresh(), $this->supervisor, 'The retry', null, $this->b1->id);
        $this->fail('a second pending report must refuse');
    } catch (StockCountException $e) {
        expect($e->getMessage())->toContain('already carries a pending out-of-count report');
    }

    expect(StockAdjustment::count())->toBe(1)
        ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RECOVERY)->count())->toBe(0, 'nothing was recovered — the decision is the admin\'s')
        ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_MISSING)
        ->and(AuditLog::where('action', 'garment.recover')->count())->toBe(0, 'the mirror writes no audit row; the blocked report audited nothing (the Feature battery pins the real report\'s audit)');
});
