<?php

/*
|--------------------------------------------------------------------------
| Session 5.2 — Real PostgreSQL contention for the damage-report core
|--------------------------------------------------------------------------
|
| The plan's three contention deliverables (docs/19 §Session 5.2
| deliverable 4), on the same two-connection harness as
| OnlineOrderConcurrencyTest.php — genuine row-level locking, the
| competitor operating on COMMITTED state through its own PDO session:
|
|   1. POS sale versus damage report on the same garment — BOTH
|      directions:
|      (a) the sale completing in-flight holds the garment row lock; the
|          damage report BLOCKS (55P03-bounded), re-validates after the
|          lock; the sale wins → the report retry is REJECTED with the
|          sold status named, zero rows written;
|      (b) the damage report in-flight (full mid-flight mirror: garment +
|          projection + report row + ledger row — exactly what the real
|          reportDamage transaction holds) blocks the POS checkout
|          (55P03); the report commits → the sale retry is rejected by
|          canBeSold() with the damaged status named (GarmentNotAvailable
|          with current_status).
|      Exactly one winner either way — never both, never a
|      damaged-but-sold garment.
|
|   2. Double report race — two concurrent reportDamage calls on the same
|      garment: exactly ONE report; the second rejected with zero side
|      effects (the row-lock re-verification).
|
|   3. Report versus transfer reservation — a garment reserved for a
|      transfer cannot be damage-reported: the in-flight reservation holds
|      the lock, the report blocks (55P03), the committed reservation wins,
|      the report retry loses on the status guard with no orphan report.
|
| The simulation convention (established Session 3.12.2): a competing
| in-flight writer is mirrored with raw SQL on the ALT connection — the
| garment row lock, the uncommitted state flip, the projection mirror, and
| (where the assertion needs it) the uncommitted document + ledger rows.
| The REAL service always runs on the default connection. The 55P03
| assertions prove the block is REAL; the committed-state retries prove
| the re-validation under lock is what decides.
|
| ConcurrencyTestCase (no RefreshDatabase) is deliberate: the outer
| per-test transaction would hide committed fixture rows from the second
| connection. Reference data is committed in beforeEach; tables are
| truncated in afterEach.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\DamagedStock\Services\DamageService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Sales\Events\SaleCompleted;
use App\Modules\Sales\Exceptions\GarmentNotAvailableException;
use App\Modules\Sales\Services\SaleService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

const DMG_LOCK_TIMEOUT_MS = 300;

beforeEach(function () {
    // The schema must exist. `migrate` is idempotent — it is a no-op when
    // another (RefreshDatabase) test already migrated the test database.
    if (! Schema::hasTable('users')) {
        $this->artisan('migrate', ['--force' => true]);
    }

    // Committed reference data — visible to BOTH connections.
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    // Second connection: same database, separate PDO session (separate
    // lock space — the contention is real row-level locking).
    config(['database.connections.pgsql_alt' => config('database.connections.pgsql')]);
    DB::purge('pgsql_alt');
    DB::reconnect('pgsql_alt');

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->damageReporter = User::factory()->forBranch($this->b1)->create();
    $this->damageReporter->assignRole('salesperson');
    $this->damageReporter = $this->damageReporter->fresh();
});

afterEach(function () {
    // Safety net: a leaked alt-connection lock would hang the suite — roll
    // it back BEFORE truncating, under a bounded lock_timeout.
    $alt = dmgAltConnection();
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
| Helpers (dmg-prefixed — Pest file-scope functions are global)
|--------------------------------------------------------------------------
*/

function dmgAltConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

/**
 * Assert the operation fails with a PostgreSQL lock timeout (SQLSTATE
 * 55P03) — i.e. it genuinely blocked on the held row lock.
 */
function dmgExpectLockTimeout($testCase, callable $attempt): void
{
    DB::statement("set lock_timeout to '".DMG_LOCK_TIMEOUT_MS."ms'");

    try {
        $attempt();
        $testCase->fail('Expected the operation to block on the held row lock (SQLSTATE 55P03), but it completed without contention.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('55P03');
    } finally {
        DB::statement("set lock_timeout to '0'");
    }
}

/**
 * Mirror what an in-flight SALE transaction holds mid-flight: the garment
 * row lock on the ALT connection + the uncommitted sold flip + the
 * projection mirror (the ooHoldGarmentInFlight convention — an in-flight
 * sale's invoice/movement rows are written later in ITS transaction and
 * are deliberately not simulated; the assertions scope themselves to the
 * damage report's artifacts).
 */
function dmgHoldSaleInFlight(Garment $garment): void
{
    $alt = dmgAltConnection();
    $alt->beginTransaction();
    $rows = $alt->select('select id, current_status from garments where id = ? for update', [$garment->id]);
    expect($rows)->not()->toBeEmpty('the competing sale must acquire the garment row lock');
    $alt->statement('update garments set current_status = ? where id = ?', [Garment::STATUS_SOLD, $garment->id]);
    $alt->statement('update garment_current_stock set current_status = ? where garment_id = ?', [Garment::STATUS_SOLD, $garment->id]);
}

/**
 * Mirror what an in-flight reportDamage transaction holds mid-flight — the
 * FULL state: garment row lock + the uncommitted damaged flip + the
 * projection mirror + the uncommitted damage_reports row + the uncommitted
 * damage_report ledger row (a complete, three-way-consistent winner state
 * once committed — this is exactly what the real transaction writes, in
 * the same order, under the same lock).
 */
function dmgHoldReportInFlight(Garment $garment, int $reporterId): void
{
    $alt = dmgAltConnection();
    $alt->beginTransaction();
    $rows = $alt->select('select id, current_status from garments where id = ? for update', [$garment->id]);
    expect($rows)->not()->toBeEmpty('the competing damage report must acquire the garment row lock');

    $reportRow = $alt->select(
        'insert into damage_reports (report_number, garment_id, branch_id, reported_by, reported_at, damage_description, status, disposition)'
        ." values ('DMG-99-99001', ?, ?, ?, now(), 'in-flight damage report (race mirror)', 'pending', 'pending') returning id",
        [$garment->id, $garment->current_branch_id, $reporterId],
    );
    $reportId = $reportRow[0]->id;

    $alt->statement('update garments set current_status = ? where id = ?', [Garment::STATUS_DAMAGED, $garment->id]);
    $alt->statement('update garment_current_stock set current_status = ? where garment_id = ?', [Garment::STATUS_DAMAGED, $garment->id]);
    $alt->statement(
        'insert into inventory_movements (garment_id, movement_type, from_branch_id, to_branch_id, from_status, to_status, reference_type, reference_id, performed_by, performed_at, notes)'
        ." values (?, 'damage_report', ?, ?, ?, ?, 'damage_report', ?, ?, now(), 'in-flight damage report (race mirror)')",
        [$garment->id, $garment->current_branch_id, $garment->current_branch_id, $garment->current_status, Garment::STATUS_DAMAGED, $reportId, $reporterId],
    );
}

/**
 * Mirror what an in-flight TRANSFER RESERVATION holds mid-flight: the
 * garment row lock + the uncommitted reserved flip + the projection mirror
 * with the transfer_request ownership marker (the ooHoldGarmentInFlight
 * reservation convention).
 */
function dmgHoldReservationInFlight(Garment $garment, int $transferRequestId): void
{
    $alt = dmgAltConnection();
    $alt->beginTransaction();
    $rows = $alt->select('select id, current_status from garments where id = ? for update', [$garment->id]);
    expect($rows)->not()->toBeEmpty('the competing transfer reservation must acquire the garment row lock');
    $alt->statement('update garments set current_status = ? where id = ?', [Garment::STATUS_RESERVED, $garment->id]);
    $alt->statement('update garment_current_stock set current_status = ?, reservation_reference_type = ?, reservation_reference_id = ? where garment_id = ?', [
        Garment::STATUS_RESERVED, 'transfer_request', $transferRequestId, $garment->id,
    ]);
}

/*
|--------------------------------------------------------------------------
| Contention 1 — POS sale versus damage report (both directions)
|--------------------------------------------------------------------------
*/

describe('POS sale versus damage report — exactly one winner, never a damaged-but-sold garment', function () {
    it('the in-flight SALE holds the lock; the damage report blocks (55P03); the sale wins and the report retry is rejected with the sold status named — zero rows', function () {
        $product = Product::factory()->create();
        $garment = availableGarmentAtBranch($this->b1, $product);

        // Competing writer: an in-flight POS sale on the ALT connection —
        // holding the garment row lock, garment flipped sold (uncommitted).
        dmgHoldSaleInFlight($garment);

        // The REAL damage report on the default connection genuinely BLOCKS.
        dmgExpectLockTimeout($this, fn () => app(DamageService::class)->reportDamage(
            $garment->fresh(),
            $this->damageReporter,
            'Should block first',
        ));

        // The sale commits — the sale won the race.
        dmgAltConnection()->commit();

        // The retry re-reads the committed state under the lock and loses
        // cleanly: the sold status is named, NOTHING is written.
        try {
            app(DamageService::class)->reportDamage($garment->fresh(), $this->damageReporter, 'Retry after the sale won');
            $this->fail('Expected ValidationException naming the sold status');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain('sold');
        }

        // Three-way consistency spot-check: sold exactly once (the sale's
        // state), the report wrote NOTHING, and no damaged-but-sold hybrid.
        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_SOLD)
            ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe(Garment::STATUS_SOLD)
            ->and(DamageReport::where('garment_id', $garment->id)->count())->toBe(0, 'no orphan report for the garment the sale won')
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_DAMAGE_REPORT)->count())->toBe(0)
            ->and(AuditLog::where('action', 'damage.report')->count())->toBe(0)
            ->and(DB::table('document_sequences')->where('doc_type', 'damage_report')->count())->toBe(0, 'the blocked + rejected attempts burned no serial');
    });

    it('the in-flight REPORT holds the lock; the POS checkout blocks (55P03); the report commits and the sale retry is rejected by canBeSold() with damaged named', function () {
        Event::fake();
        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($this->b1, $product);
        $salesperson = salesperson($this->b1);

        // Competing writer: the in-flight damage report (full mid-flight
        // mirror — garment + projection + report row + ledger row).
        dmgHoldReportInFlight($garment, $this->damageReporter->id);

        // The REAL POS checkout on the default connection genuinely BLOCKS
        // (its pre-lock reads passed on committed available stock; the
        // FOR UPDATE lock is where the race is decided).
        dmgExpectLockTimeout($this, fn () => app(SaleService::class)->complete($salesperson, $this->b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]));

        // The report commits — the damage report won the race.
        dmgAltConnection()->commit();

        // The sale retry is rejected by canBeSold() — the damaged status is
        // named (the pre-transaction resolution reads the committed state).
        try {
            app(SaleService::class)->complete($salesperson, $this->b1, [
                'sale_type' => 'retail',
                'items' => [['garment_id' => $garment->id]],
                'payments' => [['method' => 'cash', 'amount' => 1000]],
            ]);
            $this->fail('POS must not sell a garment the damage report blocked');
        } catch (GarmentNotAvailableException $e) {
            expect($e->garmentId)->toBe($garment->id)
                ->and($e->currentStatus)->toBe(Garment::STATUS_DAMAGED);
        }

        // Three-way consistency spot-check on the committed winner state:
        // damaged exactly once, the report row exists exactly once, the
        // sale wrote NOTHING (no invoice, no sale movement — never a
        // damaged-but-sold garment).
        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and(DamageReport::where('garment_id', $garment->id)->count())->toBe(1, 'exactly one report — the committed winner')
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_DAMAGE_REPORT)->count())->toBe(1)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_SALE)->count())->toBe(0, 'no sale movement for the loser')
            ->and(DB::table('sale_invoices')->count())->toBe(0)
            ->and($garment->fresh()->canBeSold())->toBeFalse('the immediate block holds under the committed winner state');

        Event::assertNotDispatched(SaleCompleted::class);
    });
});

/*
|--------------------------------------------------------------------------
| Contention 2 — the double report race
|--------------------------------------------------------------------------
*/

describe('double report race — exactly one report', function () {
    it('two concurrent reportDamage calls on the same garment: the in-flight one wins, the retry is rejected on the row-lock re-verification with zero side effects', function () {
        $product = Product::factory()->create();
        $garment = availableGarmentAtBranch($this->b1, $product);

        // The FIRST report in-flight on the ALT connection (the full mirror).
        dmgHoldReportInFlight($garment, $this->damageReporter->id);

        // The SECOND report (real service, default connection) blocks (55P03).
        dmgExpectLockTimeout($this, fn () => app(DamageService::class)->reportDamage(
            $garment->fresh(),
            $this->damageReporter,
            'The losing second report',
        ));

        // The first report commits.
        dmgAltConnection()->commit();

        // The retry: re-verification under the lock sees damaged — rejected,
        // zero side effects.
        try {
            app(DamageService::class)->reportDamage($garment->fresh(), $this->damageReporter, 'The retry');
            $this->fail('Expected ValidationException naming the damaged status');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain('damaged');
        }

        // Exactly one report, one movement, no audit duplicates, no burned
        // serials beyond the winner.
        expect(DamageReport::count())->toBe(1)
            ->and(DamageReport::first()->report_number)->toBe('DMG-99-99001')
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_DAMAGE_REPORT)->count())->toBe(1)
            ->and(AuditLog::where('action', 'damage.report')->count())->toBe(0, 'the rejected second attempt audited nothing')
            ->and(DB::table('document_sequences')->where('doc_type', 'damage_report')->count())->toBe(0, 'the loser consumed no serial');
    });
});

/*
|--------------------------------------------------------------------------
| Contention 3 — report versus transfer reservation
|--------------------------------------------------------------------------
*/

describe('report versus transfer reservation — the transfer wins cleanly', function () {
    it('a garment reserved for a transfer cannot be damage-reported: the in-flight reservation holds the lock, the report blocks (55P03), the committed reservation wins, no orphan report', function () {
        $product = Product::factory()->create();
        $garment = availableGarmentAtBranch($this->b1, $product);

        // Competing writer: the in-flight transfer reservation (uncommitted
        // reserved flip + the transfer_request ownership marker).
        dmgHoldReservationInFlight($garment, 987654);

        // The REAL damage report blocks (55P03).
        dmgExpectLockTimeout($this, fn () => app(DamageService::class)->reportDamage(
            $garment->fresh(),
            $this->damageReporter,
            'Should lose to the transfer',
        ));

        // The reservation commits — the transfer won the race.
        dmgAltConnection()->commit();

        // The retry is rejected on the status guard (reserved is not
        // damage-reportable) with zero side effects.
        try {
            app(DamageService::class)->reportDamage($garment->fresh(), $this->damageReporter, 'Retry against the reservation');
            $this->fail('Expected ValidationException naming the reserved status');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain('reserved');
        }

        // The transfer won cleanly: the reservation stands, the projection
        // keeps its ownership marker, and there is NO orphan report.
        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_RESERVED)
            ->and(GarmentCurrentStock::find($garment->id)->reservation_reference_type)->toBe('transfer_request')
            ->and((int) GarmentCurrentStock::find($garment->id)->reservation_reference_id)->toBe(987654)
            ->and(DamageReport::where('garment_id', $garment->id)->count())->toBe(0, 'no orphan report for a reserved garment')
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_DAMAGE_REPORT)->count())->toBe(0)
            ->and(AuditLog::where('action', 'damage.report')->count())->toBe(0)
            ->and(DB::table('document_sequences')->where('doc_type', 'damage_report')->count())->toBe(0);
    });
});
