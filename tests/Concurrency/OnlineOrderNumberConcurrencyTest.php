<?php

/*
|--------------------------------------------------------------------------
| Session 4.1 — Real PostgreSQL contention for ORD number generation
|--------------------------------------------------------------------------
|
| The Feature suite (tests/Feature/Online/OnlineOrderCreationTest.php)
| proves sequential uniqueness of ORD-YY-NNNNN. This file proves the
| advisory-lock CLAIM in the OnlineOrderNumberService docblock with
| GENUINE two-connection contention (same harness as
| TransferConcurrencyTest.php — docs/17 §3.3):
|
|   1. While a competing transaction holds pg_advisory_xact_lock
|      (9000003 + fiscal_year_id), number generation on the default
|      connection BLOCKS (SQLSTATE 55P03 under a bounded lock_timeout) —
|      the lock actually serializes, it is not decorative.
|   2. Across two independent committed transactions, the counter
|      advances strictly: two distinct numbers, no duplicate, both
|      committed and visible to the other connection.
|
| ConcurrencyTestCase (no RefreshDatabase) is deliberate: the outer
| per-test transaction would hide committed fixture rows from the second
| connection. Reference data is committed in beforeEach; tables are
| truncated in afterEach.
*/

use App\Modules\Online\Services\OnlineOrderNumberService;
use App\Modules\Organization\Models\FiscalYear;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const ORD_LOCK_TIMEOUT_MS = 300;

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
    $alt = ordAltConnection();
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

function ordAltConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

describe('ORD number generation under real contention (advisory lock offset 9000003)', function () {
    it('blocks (55P03) while a competing transaction holds the advisory lock, then succeeds after it releases', function () {
        $fiscalYear = FiscalYear::active()->first();
        $lockKey = OnlineOrderNumberService::LOCK_OFFSET + $fiscalYear->id;

        // Competing writer: BEGIN + pg_advisory_xact_lock on the ALT
        // connection (transaction-scoped, held open).
        $alt = ordAltConnection();
        $alt->beginTransaction();
        $alt->statement('SELECT pg_advisory_xact_lock(?)', [$lockKey]);

        // Number generation on the default connection must genuinely BLOCK
        // on the advisory lock — bounded lock_timeout turns the wait into
        // SQLSTATE 55P03.
        DB::statement("set lock_timeout to '".ORD_LOCK_TIMEOUT_MS."ms'");
        try {
            DB::transaction(fn () => app(OnlineOrderNumberService::class)->generateNextOrderNumber($fiscalYear));
            throw new RuntimeException(
                'Expected number generation to block on the held advisory lock (SQLSTATE 55P03), but it completed without contention.'
            );
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('55P03');
        } finally {
            DB::statement("set lock_timeout to '0'");
        }

        // No counter row persisted by the blocked (rolled back) attempt.
        expect(DB::table('document_sequences')->where('doc_type', 'online_order')->count())->toBe(0);

        // The competing transaction rolls back — the lock is released.
        $alt->rollBack();

        // The retry now succeeds: the first number of the fiscal year.
        $number = DB::transaction(fn () => app(OnlineOrderNumberService::class)->generateNextOrderNumber($fiscalYear));
        expect($number)->toMatch('/^ORD-\d{2}-00001$/');
    });

    it('never duplicates numbers across two independent committed transactions', function () {
        $fiscalYear = FiscalYear::active()->first();

        // Two SEPARATE transactions on the default connection (the service
        // always runs there — callers open the transaction). The advisory
        // lock is transaction-scoped, so each call acquires and releases
        // its own lock; the counter must advance strictly across commits.
        $first = DB::transaction(fn () => app(OnlineOrderNumberService::class)->generateNextOrderNumber($fiscalYear));
        $second = DB::transaction(fn () => app(OnlineOrderNumberService::class)->generateNextOrderNumber($fiscalYear));

        expect($first)->toMatch('/^ORD-\d{2}-00001$/');
        expect($second)->toMatch('/^ORD-\d{2}-00002$/');
        expect($first)->not()->toBe($second);

        // The committed counter state is visible to the OTHER connection —
        // both increments are durable, not session-local.
        $seq = ordAltConnection()->table('document_sequences')
            ->where('doc_type', 'online_order')
            ->value('current_seq');
        expect((int) $seq)->toBe(2);
    });
});
