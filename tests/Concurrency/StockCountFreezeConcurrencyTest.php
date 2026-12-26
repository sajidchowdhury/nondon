<?php

/*
|--------------------------------------------------------------------------
| Session 7.2 — Real PostgreSQL contention for the stock-count initiate:
| the snapshot + the freeze
|--------------------------------------------------------------------------
|
| docs/25 §Session 7.2 deliverable 3 — the three contention cases, on the
| same two-connection harness as DamageReportConcurrencyTest.php (genuine
| row-level locking; the competitor operates on COMMITTED state through its
| own PDO session):
|
|   1. POS sale versus the freeze on the same garment — BOTH directions:
|      (a) the sale completing in-flight holds the garment row lock; the
|          initiate BLOCKS (55P03) on the lock set; the sale commits; the
|          retry re-reads the garment `sold` under FOR UPDATE — no line,
|          not frozen, the rest of the branch frozen (decision 1's "wins
|          before the lock" branch: the snapshot reads the locked truth);
|      (b) the freeze in-flight (the full mid-flight mirror: branch lock +
|          garment lock + count row + line + freeze movement + frozen
|          garment + projection) blocks the POS checkout (55P03); the
|          freeze commits; the sale retry is rejected by canBeSold() with
|          GarmentNotAvailable carrying `frozen` and the NAMED copy.
|
|   2. Two concurrent initiates at one branch — exactly one count: the
|      first initiate in-flight holds the BRANCH row lock (the one-open-
|      count guard's serialization point); the second BLOCKS (55P03) before
|      writing anything; the first commits; the retry loses on the guard
|      re-run under the lock with the named refusal — zero lines, zero
|      movements, zero audit, no burned serial.
|
|   3. The freeze versus a transfer dispatch of a RESERVED garment — the
|      decision-2 proof from both sides:
|      (a) the initiate commits first: the reserved garment gets its line
|          (expected `reserved`) and NO freeze movement; the dispatch then
|          proceeds untouched (reserved → in_transit);
|      (b) the dispatch in-flight holds the garment lock; the initiate
|          blocks (the reserved garment is in its lock set — it is PRESENT);
|          the dispatch commits; the retry re-reads the garment `in_transit`
|          — not PRESENT, no line, not frozen; the rest of the branch froze.
|
| The simulation convention (Session 3.12.2): a competing in-flight writer
| is mirrored with raw SQL on the ALT connection — the locks it holds and
| the uncommitted state it has written so far, in the order the real
| transaction writes them. The REAL service always runs on the default
| connection. The 55P03 assertions prove the block is REAL; the
| committed-state retries prove the re-validation under lock decides.
|
| ConcurrencyTestCase (no RefreshDatabase) is deliberate — see
| tests/ConcurrencyTestCase.php.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Sales\Events\SaleCompleted;
use App\Modules\Sales\Exceptions\GarmentNotAvailableException;
use App\Modules\Sales\Services\SaleService;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Models\StockCountLine;
use App\Modules\StockCount\Services\StockCountService;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

const SCF_LOCK_TIMEOUT_MS = 300;

beforeEach(function () {
    if (! Schema::hasTable('users')) {
        $this->artisan('migrate', ['--force' => true]);
    }

    // Committed reference data — visible to BOTH connections.
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    config(['database.connections.pgsql_alt' => config('database.connections.pgsql')]);
    DB::purge('pgsql_alt');
    DB::reconnect('pgsql_alt');

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->supervisor = supervisor($this->b1);
    $this->salesperson = salesperson($this->b1);
    $this->service = app(StockCountService::class);
});

afterEach(function () {
    $alt = scfAltConnection();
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

/*
|--------------------------------------------------------------------------
| Helpers (scf-prefixed — Pest file-scope functions are global)
|--------------------------------------------------------------------------
*/

function scfAltConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

/** Assert the operation fails with a PostgreSQL lock timeout (SQLSTATE 55P03). */
function scfExpectLockTimeout($testCase, callable $attempt): void
{
    DB::statement("set lock_timeout to '".SCF_LOCK_TIMEOUT_MS."ms'");

    try {
        $attempt();
        $testCase->fail('Expected the operation to block on a held lock (SQLSTATE 55P03), but it completed without contention.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('55P03');
    } finally {
        DB::statement("set lock_timeout to '0'");
    }
}

/** Mirror an in-flight POS sale: the garment row lock + the uncommitted sold flip + the projection mirror. */
function scfHoldSaleInFlight(Garment $garment): void
{
    $alt = scfAltConnection();
    $alt->beginTransaction();
    $rows = $alt->select('select id, current_status from garments where id = ? for update', [$garment->id]);
    expect($rows)->not()->toBeEmpty('the competing sale must acquire the garment row lock');
    $alt->statement('update garments set current_status = ? where id = ?', [Garment::STATUS_SOLD, $garment->id]);
    $alt->statement('update garment_current_stock set current_status = ? where garment_id = ?', [Garment::STATUS_SOLD, $garment->id]);
}

/**
 * Mirror the REAL initiate transaction mid-flight, in ITS write order: the
 * branch row lock (FOR NO KEY UPDATE — the guard's serialization point),
 * the garment row lock, the uncommitted count row + line, the uncommitted
 * freeze movement, the frozen garment + projection. Once committed this is
 * exactly the state the real transaction leaves.
 *
 * @return int the mirrored count id
 */
function scfHoldInitiateInFlight(Garment $garment, int $supervisorId, int $branchId): int
{
    $alt = scfAltConnection();
    $alt->beginTransaction();

    $alt->statement('select id from branches where id = ? for no key update', [$branchId]);

    $rows = $alt->select('select id, current_status from garments where id = ? for update', [$garment->id]);
    expect($rows)->not()->toBeEmpty('the competing initiate must acquire the garment row lock');

    $countRow = $alt->select(
        'insert into stock_counts (count_number, branch_id, scope_type, scope_filter, freeze_type, freeze_started_at, expected_count, physical_count, discrepancy_count, status, initiated_by, started_at, created_at)'
        ." values ('CNT-99-99001', ?, 'full', null, 'full_branch', now(), 1, 0, 0, 'in_progress', ?, now(), now()) returning id",
        [$branchId, $supervisorId],
    );
    $countId = (int) $countRow[0]->id;

    $alt->statement(
        'insert into stock_count_lines (stock_count_id, garment_id, expected_status, expected_branch_id, expected_location_id, was_found, discrepancy_type, created_at)'
        ." values (?, ?, ?, ?, ?, false, 'none', now())",
        [$countId, $garment->id, $garment->current_status, $garment->current_branch_id, $garment->current_location_id],
    );

    $alt->statement(
        'insert into inventory_movements (garment_id, movement_type, from_branch_id, to_branch_id, from_status, to_status, reference_type, reference_id, performed_by, performed_at, notes)'
        ." values (?, 'stock_count_freeze', ?, ?, ?, ?, 'stock_count', ?, ?, now(), 'in-flight initiate (race mirror)')",
        [$garment->id, $garment->current_branch_id, $garment->current_branch_id, $garment->current_status, Garment::STATUS_FROZEN, $countId, $supervisorId],
    );

    $alt->statement('update garments set current_status = ? where id = ?', [Garment::STATUS_FROZEN, $garment->id]);
    $alt->statement('update garment_current_stock set current_status = ? where garment_id = ?', [Garment::STATUS_FROZEN, $garment->id]);

    return $countId;
}

/** Mirror an in-flight transfer dispatch: the garment lock + the uncommitted in_transit flip + the projection mirror (reservation reference cleared). */
function scfHoldDispatchInFlight(Garment $garment): void
{
    $alt = scfAltConnection();
    $alt->beginTransaction();
    $rows = $alt->select('select id, current_status from garments where id = ? for update', [$garment->id]);
    expect($rows)->not()->toBeEmpty('the competing dispatch must acquire the garment row lock');
    $alt->statement('update garments set current_status = ? where id = ?', [Garment::STATUS_IN_TRANSIT, $garment->id]);
    $alt->statement('update garment_current_stock set current_status = ?, reservation_reference_type = null, reservation_reference_id = null where garment_id = ?', [Garment::STATUS_IN_TRANSIT, $garment->id]);
}

/*
|--------------------------------------------------------------------------
| Contention 1 — POS sale versus the freeze (both directions)
|--------------------------------------------------------------------------
*/

describe('POS sale versus the freeze — exactly one winner; the snapshot reads the locked truth', function () {
    it('(a) the in-flight SALE holds the garment lock; the initiate blocks (55P03); the sale wins and the retry writes NO line and NO freeze for the sold garment — the rest of the branch freezes', function () {
        $product = Product::factory()->create();
        $sold = availableGarmentAtBranch($this->b1, $product);
        $other = availableGarmentAtBranch($this->b1, $product);

        scfHoldSaleInFlight($sold);

        // The REAL initiate blocks on the lock set (the sold garment is in
        // it — the resolve read it available on committed state).
        scfExpectLockTimeout($this, fn () => $this->service->initiate(
            $this->supervisor, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH,
        ));

        // The blocked attempt wrote nothing.
        expect(StockCount::count())->toBe(0)
            ->and(StockCountLine::count())->toBe(0)
            ->and(InventoryMovement::count())->toBe(0)
            ->and(DB::table('document_sequences')->where('doc_type', 'stock_count')->count())->toBe(0, 'the blocked attempt burned no serial');

        // The sale commits — it won the race.
        scfAltConnection()->commit();

        // The retry: the garment is `sold` under FOR UPDATE — not PRESENT,
        // no line, not frozen. The rest of the branch froze.
        $count = $this->service->initiate($this->supervisor, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH);

        expect($count->lines()->pluck('garment_id')->all())->toBe([$other->id])
            ->and($count->expected_count)->toBe(1)
            ->and($sold->fresh()->current_status)->toBe(Garment::STATUS_SOLD)
            ->and(GarmentCurrentStock::where('garment_id', $sold->id)->value('current_status'))->toBe(Garment::STATUS_SOLD)
            ->and(InventoryMovement::where('garment_id', $sold->id)->where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_FREEZE)->count())->toBe(0, 'the sold garment is never frozen')
            ->and($other->fresh()->current_status)->toBe(Garment::STATUS_FROZEN)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_FREEZE)->where('reference_id', $count->id)->count())->toBe(1)
            ->and(StockCount::count())->toBe(1)
            ->and(AuditLog::where('action', 'stock_count.initiate')->count())->toBe(1, 'only the winner audited');
    });

    it('(b) the in-flight FREEZE holds the locks; the POS checkout blocks (55P03); the freeze commits and the sale retry is rejected with `frozen` carried and the named copy', function () {
        Event::fake([SaleCompleted::class]);
        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($this->b1, $product);

        scfHoldInitiateInFlight($garment, $this->supervisor->id, $this->b1->id);

        // The REAL POS checkout blocks — its pre-lock reads passed on the
        // committed available stock; the FOR UPDATE lock decides the race.
        scfExpectLockTimeout($this, fn () => app(SaleService::class)->complete($this->salesperson, $this->b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]));

        // The freeze commits — the freeze won the race.
        scfAltConnection()->commit();

        // The sale retry: refused by canBeSold() with the frozen status
        // carried AND the named copy (decision 16).
        try {
            app(SaleService::class)->complete($this->salesperson, $this->b1, [
                'sale_type' => 'retail',
                'items' => [['garment_id' => $garment->id]],
                'payments' => [['method' => 'cash', 'amount' => 1000]],
            ]);
            $this->fail('POS must not sell a garment the freeze won');
        } catch (GarmentNotAvailableException $e) {
            expect($e->garmentId)->toBe($garment->id)
                ->and($e->currentStatus)->toBe(Garment::STATUS_FROZEN)
                ->and($e->getMessage())->toContain('frozen for stock count');
        }

        // The committed winner state: frozen exactly once, the freeze
        // movement exactly once, the sale wrote NOTHING.
        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_FROZEN)
            ->and(GarmentCurrentStock::where('garment_id', $garment->id)->value('current_status'))->toBe(Garment::STATUS_FROZEN)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_FREEZE)->count())->toBe(1)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_SALE)->count())->toBe(0)
            ->and(DB::table('sale_invoices')->count())->toBe(0)
            ->and($garment->fresh()->canBeSold())->toBeFalse();

        Event::assertNotDispatched(SaleCompleted::class);
    });
});

/*
|--------------------------------------------------------------------------
| Contention 2 — two concurrent initiates at one branch
|--------------------------------------------------------------------------
*/

describe('two concurrent initiates at one branch — exactly one count (the open-count guard under the branch lock)', function () {
    it('the in-flight initiate holds the branch lock; the second blocks (55P03) before writing; the first commits; the retry loses on the guard with the named refusal — zero side effects, no burned serial', function () {
        $garment = availableGarmentAtBranch($this->b1);

        scfHoldInitiateInFlight($garment, $this->supervisor->id, $this->b1->id);

        // The REAL second initiate blocks on the BRANCH row lock — the
        // guard's serialization point (before any garment lock, before any
        // write).
        scfExpectLockTimeout($this, fn () => $this->service->initiate(
            $this->supervisor, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE,
        ));

        // The mirror's row is still UNCOMMITTED (invisible here); the
        // blocked attempt wrote nothing visible or not.
        expect(StockCount::count())->toBe(0, 'the in-flight mirror is uncommitted and the blocked attempt wrote nothing')
            ->and(StockCountLine::count())->toBe(0)
            ->and(DB::table('document_sequences')->where('doc_type', 'stock_count')->count())->toBe(0, 'the blocked attempt burned no serial');

        // The first initiate commits — the branch is occupied.
        scfAltConnection()->commit();

        expect(StockCount::count())->toBe(1, 'the committed winner — exactly one count');

        // The retry: the guard re-run under the lock sees the committed open
        // count and refuses BY NAME (its number).
        try {
            $this->service->initiate($this->supervisor, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);
            $this->fail('the second initiate must refuse — one OPEN count per branch');
        } catch (StockCountException $e) {
            expect($e->getMessage())->toContain('one OPEN count per branch')
                ->and($e->getMessage())->toContain('CNT-99-99001');
        }

        expect(StockCount::count())->toBe(1)
            ->and(StockCountLine::count())->toBe(1)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_FREEZE)->count())->toBe(1, 'the mirror\'s freeze only')
            ->and(AuditLog::where('action', 'stock_count.initiate')->count())->toBe(0, 'the refused attempts audited nothing')
            ->and(DB::table('document_sequences')->where('doc_type', 'stock_count')->count())->toBe(0, 'the loser consumed no serial');
    });
});

/*
|--------------------------------------------------------------------------
| Contention 3 — the freeze versus a transfer dispatch of a reserved garment
|--------------------------------------------------------------------------
*/

describe('the freeze versus a transfer dispatch of a RESERVED garment — the reserved garment is never frozen (decision 2)', function () {
    it('(a) the initiate commits first: the reserved garment gets its line and NO freeze; the dispatch then proceeds untouched', function () {
        $garment = availableGarmentAtBranch($this->b1);
        $request = app(TransferService::class)->createRequest($this->supervisor, $this->b1, $this->b2, [$garment->id]);
        app(TransferService::class)->approve($request->fresh(), adminUser());

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_RESERVED);

        $count = $this->service->initiate($this->supervisor, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH);

        // The line records the locked truth: the garment is present, reserved.
        $line = StockCountLine::where('stock_count_id', $count->id)->where('garment_id', $garment->id)->firstOrFail();

        expect($line->expected_status)->toBe(Garment::STATUS_RESERVED)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_RESERVED, 'a reserved garment belongs to its transfer — never frozen')
            ->and(InventoryMovement::where('garment_id', $garment->id)->count())->toBe(1, 'only the reservation movement')
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_FREEZE)->count())->toBe(0);

        // The dispatch proceeds — the in-flight transfer completes under the freeze.
        app(TransferService::class)->dispatch($request->fresh(), $this->supervisor);

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_IN_TRANSIT)
            ->and($request->fresh()->status)->toBe('dispatched');
    });

    it('(b) the dispatch in-flight holds the garment lock; the initiate blocks (55P03); the dispatch commits; the retry re-reads in_transit — no line, not frozen; the rest of the branch froze', function () {
        $product = Product::factory()->create();
        $reserved = availableGarmentAtBranch($this->b1, $product);
        $other = availableGarmentAtBranch($this->b1, $product);

        $request = app(TransferService::class)->createRequest($this->supervisor, $this->b1, $this->b2, [$reserved->id]);
        app(TransferService::class)->approve($request->fresh(), adminUser());

        scfHoldDispatchInFlight($reserved);

        // The REAL initiate blocks: the reserved garment is PRESENT — it is
        // in the lock set for its line.
        scfExpectLockTimeout($this, fn () => $this->service->initiate(
            $this->supervisor, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH,
        ));

        // The dispatch commits.
        scfAltConnection()->commit();

        // The retry: the garment is `in_transit` — at no branch, not PRESENT.
        $count = $this->service->initiate($this->supervisor, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH);

        expect($count->lines()->pluck('garment_id')->all())->toBe([$other->id])
            ->and($reserved->fresh()->current_status)->toBe(Garment::STATUS_IN_TRANSIT)
            ->and(InventoryMovement::where('garment_id', $reserved->id)->where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_FREEZE)->count())->toBe(0)
            ->and($other->fresh()->current_status)->toBe(Garment::STATUS_FROZEN)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_FREEZE)->count())->toBe(1)
            ->and(StockCount::count())->toBe(1);
    });
});
