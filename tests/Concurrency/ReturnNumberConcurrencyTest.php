<?php

/*
|--------------------------------------------------------------------------
| Session 5.1 — Real PostgreSQL contention for RET / DMG number generation
|--------------------------------------------------------------------------
|
| The Feature suites (tests/Feature/Returns/ReturnDataModelTest.php,
| tests/Feature/Damage/DamageDataModelTest.php) prove sequential
| uniqueness of RET-YY-NNNNN / DMG-YY-NNNNN. This file proves the
| advisory-lock CLAIM in both number-service docblocks with GENUINE
| two-connection contention (same harness as
| OnlineOrderNumberConcurrencyTest.php — the 4.1/4.8 precedent):
|
|   1. While a competing transaction holds pg_advisory_xact_lock
|      (9000005|9000006 + fiscal_year_id), number generation on the
|      default connection BLOCKS (SQLSTATE 55P03 under a bounded
|      lock_timeout) — the lock actually serializes, it is not
|      decorative, and the offsets do not collide with each other or
|      with 9000000-9000004.
|   2. Across two independent committed transactions, the counter
|      advances strictly: two distinct numbers, no duplicate, both
|      committed and visible to the other connection.
|
| ConcurrencyTestCase (no RefreshDatabase) is deliberate: the outer
| per-test transaction would hide committed fixture rows from the second
| connection. Reference data is committed in beforeEach; tables are
| truncated in afterEach.
*/

use App\Modules\DamagedStock\Services\DamageReportNumberService;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Returns\Services\ReturnNumberService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const RET_LOCK_TIMEOUT_MS = 300;

beforeEach(function () {
    if (! Schema::hasTable('users')) {
        $this->artisan('migrate', ['--force' => true]);
    }

    // Committed reference data — visible to BOTH connections.
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    // Second connection: same database, separate PDO session (separate
    // advisory-lock namespace evaluation — locks contend for real).
    config(['database.connections.pgsql_alt' => config('database.connections.pgsql')]);
    DB::purge('pgsql_alt');
    DB::reconnect('pgsql_alt');
});

afterEach(function () {
    // Safety net: a leaked alt-connection advisory lock would hang the
    // suite — roll it back BEFORE truncating, under a bounded lock_timeout.
    $alt = retAltConnection();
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

function retAltConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

describe('RET number generation under real contention (advisory lock offset 9000005)', function () {
    it('blocks (55P03) while a competing transaction holds the advisory lock, then succeeds after it releases', function () {
        $fiscalYear = FiscalYear::active()->first();
        $lockKey = ReturnNumberService::LOCK_OFFSET + $fiscalYear->id;

        // Competing writer: BEGIN + pg_advisory_xact_lock on the ALT
        // connection (transaction-scoped, held open).
        $alt = retAltConnection();
        $alt->beginTransaction();
        $alt->statement('SELECT pg_advisory_xact_lock(?)', [$lockKey]);

        // Number generation on the default connection must genuinely BLOCK
        // on the advisory lock — bounded lock_timeout turns the wait into
        // SQLSTATE 55P03.
        DB::statement("set lock_timeout to '".RET_LOCK_TIMEOUT_MS."ms'");
        try {
            DB::transaction(fn () => app(ReturnNumberService::class)->generateNextReturnNumber($fiscalYear));
            throw new RuntimeException(
                'Expected return-number generation to block on the held advisory lock (SQLSTATE 55P03), but it completed without contention.'
            );
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('55P03');
        } finally {
            DB::statement("set lock_timeout to '0'");
        }

        // No counter row persisted by the blocked (rolled back) attempt.
        expect(DB::table('document_sequences')->where('doc_type', 'return')->count())->toBe(0);

        // The competing transaction rolls back — the lock is released.
        $alt->rollBack();

        // The retry now succeeds: the first number of the fiscal year.
        $number = DB::transaction(fn () => app(ReturnNumberService::class)->generateNextReturnNumber($fiscalYear));
        expect($number)->toMatch('/^RET-\d{2}-00001$/');
    });

    it('never duplicates numbers across two independent committed transactions', function () {
        $fiscalYear = FiscalYear::active()->first();

        // Two SEPARATE transactions on the default connection (the service
        // always runs there — callers open the transaction). The advisory
        // lock is transaction-scoped, so each call acquires and releases
        // its own lock; the counter must advance strictly across commits.
        $first = DB::transaction(fn () => app(ReturnNumberService::class)->generateNextReturnNumber($fiscalYear));
        $second = DB::transaction(fn () => app(ReturnNumberService::class)->generateNextReturnNumber($fiscalYear));

        expect($first)->toMatch('/^RET-\d{2}-00001$/');
        expect($second)->toMatch('/^RET-\d{2}-00002$/');
        expect($first)->not()->toBe($second);

        // The committed counter state is visible to the OTHER connection —
        // both increments are durable, not session-local.
        $seq = retAltConnection()->table('document_sequences')
            ->where('doc_type', 'return')
            ->value('current_seq');
        expect((int) $seq)->toBe(2);
    });
});

describe('DMG number generation under real contention (advisory lock offset 9000006)', function () {
    it('blocks (55P03) while a competing transaction holds the advisory lock, then succeeds after it releases', function () {
        $fiscalYear = FiscalYear::active()->first();
        $lockKey = DamageReportNumberService::LOCK_OFFSET + $fiscalYear->id;

        $alt = retAltConnection();
        $alt->beginTransaction();
        $alt->statement('SELECT pg_advisory_xact_lock(?)', [$lockKey]);

        DB::statement("set lock_timeout to '".RET_LOCK_TIMEOUT_MS."ms'");
        try {
            DB::transaction(fn () => app(DamageReportNumberService::class)->generateNextDamageReportNumber($fiscalYear));
            throw new RuntimeException(
                'Expected damage-report-number generation to block on the held advisory lock (SQLSTATE 55P03), but it completed without contention.'
            );
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('55P03');
        } finally {
            DB::statement("set lock_timeout to '0'");
        }

        expect(DB::table('document_sequences')->where('doc_type', 'damage_report')->count())->toBe(0);

        $alt->rollBack();

        $number = DB::transaction(fn () => app(DamageReportNumberService::class)->generateNextDamageReportNumber($fiscalYear));
        expect($number)->toMatch('/^DMG-\d{2}-00001$/');
    });

    it('never duplicates numbers across two independent committed transactions', function () {
        $fiscalYear = FiscalYear::active()->first();

        $first = DB::transaction(fn () => app(DamageReportNumberService::class)->generateNextDamageReportNumber($fiscalYear));
        $second = DB::transaction(fn () => app(DamageReportNumberService::class)->generateNextDamageReportNumber($fiscalYear));

        expect($first)->toMatch('/^DMG-\d{2}-00001$/');
        expect($second)->toMatch('/^DMG-\d{2}-00002$/');
        expect($first)->not()->toBe($second);

        $seq = retAltConnection()->table('document_sequences')
            ->where('doc_type', 'damage_report')
            ->value('current_seq');
        expect((int) $seq)->toBe(2);
    });
});

describe('the offset registry — RET and DMG locks are independent', function () {
    it('the two services never contend with each other (distinct offsets)', function () {
        $fiscalYear = FiscalYear::active()->first();

        // Hold the RET lock on the alt connection...
        $alt = retAltConnection();
        $alt->beginTransaction();
        $alt->statement('SELECT pg_advisory_xact_lock(?)', [ReturnNumberService::LOCK_OFFSET + $fiscalYear->id]);

        // ...and DMG generation on the default connection proceeds
        // UNBLOCKED — distinct offsets, no cross-service serialization.
        $dmgNumber = DB::transaction(fn () => app(DamageReportNumberService::class)->generateNextDamageReportNumber($fiscalYear));
        expect($dmgNumber)->toMatch('/^DMG-\d{2}-00001$/');

        $alt->rollBack();
    });
});
