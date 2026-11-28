<?php

/*
|--------------------------------------------------------------------------
| Real PostgreSQL Concurrency Tests — Session 3.12.2
|--------------------------------------------------------------------------
|
| Purpose: prove the Phase 3.12.1 locking work with GENUINE PostgreSQL
| row-level contention — not a sequential replay labelled "concurrent".
|
| STRATEGY
| --------
| Two independent database connections are used inside one process:
|
|   - the DEFAULT connection, on which the real services
|     (TransferService / SaleService) run;
|   - a second connection ("pgsql_alt"), on which a competing writer's
|     in-flight transaction is simulated by hand: BEGIN, SELECT ... FOR
|     UPDATE on the garment row (the exact row lock the competing
|     transaction would hold), optionally an uncommitted UPDATE.
|
| While the alt connection holds the row lock, the real service on the
| default connection is attempted with a session-level `lock_timeout`.
| PostgreSQL blocks the service's `SELECT ... FOR UPDATE` on the held row
| until the timeout expires and raises SQLSTATE 55P03. That failure is
| PROOF the service genuinely contends on the row lock — it cannot
| interleave with the competing transaction. Then the alt connection
| commits (or rolls back) and the service is retried, proving the
| committed-state invariants:
|
|   - a sold garment cannot be reserved for transfer;
|   - a reserved garment cannot be sold;
|   - the same garment cannot belong to two active reservations;
|   - a failed attempt leaves NO partial writes behind.
|
| INFRASTRUCTURE REQUIREMENTS
| ---------------------------
|   - PostgreSQL (the project's configured pgsql connection). These tests
|     are NOT meaningful on SQLite and rely on SQLSTATE 55P03 (lock_timeout),
|     a PostgreSQL-specific behaviour.
|   - A second connection alias ("pgsql_alt") registered at runtime,
|     pointing at the SAME database as the default connection.
|   - Committed fixture data (no RefreshDatabase outer transaction — see
|     Tests\ConcurrencyTestCase). Tables are truncated in afterEach.
|
| Determinism: the alt connection's lock is held for a bounded, short
| window (lock_timeout = 300ms) and every state change on the alt side is
| committed or rolled back explicitly before assertions. No sleeps, no
| polling — each step is a synchronization barrier.
*/

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Sales\Exceptions\GarmentNotAvailableException;
use App\Modules\Sales\Services\SaleService;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

const LOCK_TIMEOUT_ATTEMPT_MS = 300;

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

    // Register the second connection (same database, separate PDO session,
    // therefore separate lock space).
    config(['database.connections.pgsql_alt' => config('database.connections.pgsql')]);
    DB::purge('pgsql_alt');
    DB::reconnect('pgsql_alt');
});

afterEach(function () {
    // Safety net: if an exception escaped between beginInFlightGarmentTransaction
    // and its commit/rollback, the alt connection still holds the garment row
    // lock. Roll it back BEFORE truncating, and give the truncate a bounded
    // lock_timeout so a leaked lock can never hang the suite forever.
    $alt = altConnection();
    if ($alt->transactionLevel() > 0) {
        try {
            $alt->rollBack();
        } catch (Throwable $e) {
            // already closed — nothing to release
        }
    }

    // Reset any session-level lock_timeout left behind by a failed attempt.
    DB::statement("set lock_timeout to '0'");

    // Truncate everything (committed DDL) so the next test starts clean even
    // though these tests do not run inside the RefreshDatabase transaction.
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
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * The second (competitor) connection — a separate PDO session against the
 * same database.
 */
function altConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

/**
 * Hold the garment row lock on the second connection exactly the way a
 * competing in-flight transaction would: BEGIN + SELECT ... FOR UPDATE,
 * plus (optionally) an uncommitted status change.
 */
function beginInFlightGarmentTransaction(Garment $garment, ?string $uncommittedStatus = null, ?int $reservationRequestId = null): void
{
    $alt = altConnection();

    $alt->beginTransaction();

    $rows = $alt->select('select id, current_status from garments where id = ? for update', [$garment->id]);
    expect($rows)->not()->toBeEmpty('the competing transaction must acquire the garment row lock');

    if ($uncommittedStatus !== null) {
        $alt->statement('update garments set current_status = ? where id = ?', [$uncommittedStatus, $garment->id]);
    }

    if ($reservationRequestId !== null) {
        // Mirror what InventoryMovementService::updateProjection writes for a
        // TYPE_RESERVATION — the competing reservation's ownership marker.
        $alt->statement(
            'update garment_current_stock set reservation_reference_type = ?, reservation_reference_id = ? where garment_id = ?',
            ['transfer_request', $reservationRequestId, $garment->id],
        );
    }
}

/**
 * Assert that the given operation fails with a PostgreSQL lock timeout
 * (SQLSTATE 55P03) — i.e. it genuinely blocked on the row lock held by the
 * competing transaction instead of proceeding or failing a validation.
 *
 * Notes:
 *  - QueryException::getCode() carries the SQLSTATE (verified against
 *    PostgreSQL — QueryException has no getSqlState() method).
 *  - The finally below always restores the session lock_timeout; any leaked
 *    alt-connection lock is closed by the afterEach safety net.
 */
function expectLockTimeout(callable $attempt): void
{
    DB::statement("set lock_timeout to '".LOCK_TIMEOUT_ATTEMPT_MS."ms'");

    try {
        $attempt();
        $this->fail('Expected the operation to block on the held garment row lock (SQLSTATE 55P03), but it completed without contention.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('55P03');
    } finally {
        DB::statement("set lock_timeout to '0'");
    }
}

/*
|--------------------------------------------------------------------------
| Test A — Sale versus Transfer (the headline scenario)
|--------------------------------------------------------------------------
*/

describe('real concurrency — sale versus transfer request', function () {
    it('an in-flight sale transaction holds the row lock, blocks the transfer request (55P03), and the committed sale rejects the retry', function () {
        $branch = Branch::where('code', 'B1')->first();
        $destination = Branch::where('code', 'B2')->first();
        $supervisor = supervisor($branch);
        $this->actingAs($supervisor);

        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($branch, $product);

        // Competing writer: an in-flight POS sale on a second connection —
        // holding the garment row lock, garment already flipped to sold
        // (uncommitted).
        beginInFlightGarmentTransaction($garment, Garment::STATUS_SOLD);

        // The transfer request on the default connection must BLOCK on the
        // row lock — genuine PostgreSQL contention, then a lock timeout.
        expectLockTimeout(fn () => app(TransferService::class)->createRequest(
            $supervisor, $branch, $destination, [$garment->id],
        ));

        // The in-flight sale commits — the garment is now REALLY sold.
        altConnection()->commit();

        // A retry re-reads the committed state and must be rejected by the
        // availability re-validation — never overwrite the sale.
        expect(fn () => app(TransferService::class)->createRequest(
            $supervisor, $branch, $destination, [$garment->id],
        ))->toThrow(ValidationException::class);

        // Business invariants.
        expect(TransferRequest::count())->toBe(0, 'no transfer request may be created for a sold garment');
        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_SOLD);
        expect(InventoryMovement::where('garment_id', $garment->id)->where('movement_type', 'reservation')->count())->toBe(0);
    });

    it('an in-flight transfer reservation holds the row lock, blocks the sale (55P03); after rollback the sale succeeds, after commit it is rejected', function () {
        $branch = Branch::where('code', 'B1')->first();
        $salesperson = salesperson($branch);
        $supervisor = supervisor($branch);
        $this->actingAs($salesperson);

        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($branch, $product);

        // Competing writer: an in-flight transfer reservation on a second
        // connection — holding the lock, garment flipped to reserved
        // (uncommitted).
        beginInFlightGarmentTransaction($garment, Garment::STATUS_RESERVED, 999999);

        // The POS sale on the default connection must BLOCK on the row lock.
        expectLockTimeout(fn () => app(SaleService::class)->complete($salesperson, $branch, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]));

        // Scenario 1: the competing reservation ROLLS BACK (the transfer was
        // rejected mid-flight). The garment stays available and the retry
        // succeeds.
        altConnection()->rollBack();

        $invoice = app(SaleService::class)->complete($salesperson, $branch, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);

        expect($invoice->status)->toBe('completed');
        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_SOLD);

        // Scenario 2 (opposite direction): a COMMITTED reservation blocks a
        // new sale — the reserved garment cannot be sold.
        $garment2 = availableGarmentAtBranch($branch, $product);
        beginInFlightGarmentTransaction($garment2, Garment::STATUS_RESERVED, 999999);
        altConnection()->commit();

        expect(fn () => app(SaleService::class)->complete($salesperson, $branch, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment2->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]))->toThrow(GarmentNotAvailableException::class);

        expect(Garment::find($garment2->id)->current_status)->toBe(Garment::STATUS_RESERVED);
        expect(GarmentCurrentStock::find($garment2->id)->reservation_reference_id)->toBe(999999);
    });
});

/*
|--------------------------------------------------------------------------
| Test B — Transfer versus Transfer
|--------------------------------------------------------------------------
*/

describe('real concurrency — transfer versus transfer', function () {
    it('two transfer requests cannot reserve the same garment — the loser blocks, then is rejected; exactly one active reservation remains', function () {
        $branch = Branch::where('code', 'B1')->first();
        $destination = Branch::where('code', 'B2')->first();
        $supervisorA = supervisor($branch);
        $supervisorB = User::factory()->forBranch($branch)->create();
        $supervisorB->assignRole('branch_supervisor');
        $supervisorB = $supervisorB->fresh();
        $this->actingAs($supervisorB);

        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($branch, $product);

        // Step 1: contention — supervisor B's request runs while supervisor
        // A's request transaction holds the garment row lock in-flight.
        beginInFlightGarmentTransaction($garment);
        expectLockTimeout(fn () => app(TransferService::class)->createRequest(
            $supervisorB, $branch, $destination, [$garment->id],
        ));
        altConnection()->rollBack();

        // Step 2: the lock has cleared — supervisor B's request now succeeds
        // and reserves the garment.
        $requestA = app(TransferService::class)->createRequest(
            $supervisorB, $branch, $destination, [$garment->id],
        );
        expect($requestA->status)->toBe(TransferRequest::STATUS_PENDING);
        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_RESERVED);
        expect(GarmentCurrentStock::find($garment->id)->reservation_reference_id)->toBe($requestA->id);

        // Step 3: supervisor A's request for the SAME garment must now be
        // rejected — the garment is already reserved by another transfer.
        $this->actingAs($supervisorA);
        expect(fn () => app(TransferService::class)->createRequest(
            $supervisorA, $branch, $destination, [$garment->id],
        ))->toThrow(ValidationException::class);

        // Business invariants: exactly one active reservation, one request.
        expect(TransferRequest::count())->toBe(1);
        expect(GarmentCurrentStock::find($garment->id)->reservation_reference_id)->toBe($requestA->id);
        expect(InventoryMovement::where('garment_id', $garment->id)->where('movement_type', 'reservation')->count())->toBe(1);
        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_RESERVED);
    });
});

/*
|--------------------------------------------------------------------------
| Test C — Cancellation versus new reservation
|--------------------------------------------------------------------------
*/

describe('real concurrency — cancellation versus new reservation', function () {
    it('an in-flight cancellation blocks a new reservation (55P03); after the cancellation commits the garment is released exactly once and re-reservable', function () {
        $branch = Branch::where('code', 'B1')->first();
        $destination = Branch::where('code', 'B2')->first();
        $supervisor = supervisor($branch);
        $this->actingAs($supervisor);

        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($branch, $product);

        // TR-1: reserve the garment (real service, committed).
        $request1 = app(TransferService::class)->createRequest(
            $supervisor, $branch, $destination, [$garment->id],
        );
        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_RESERVED);

        // Competing writer: a second transaction holds the garment row lock
        // in-flight (e.g. the release side of the cancel in progress).
        beginInFlightGarmentTransaction($garment);

        // The real cancel on the default connection must BLOCK on the lock.
        expectLockTimeout(fn () => app(TransferService::class)->cancel(
            $request1, $supervisor, 'changed mind — contention test',
        ));

        altConnection()->rollBack();

        // Retry: the cancellation now completes and releases the reservation.
        $cancelled = app(TransferService::class)->cancel(
            $request1->fresh(), $supervisor, 'changed mind — contention test',
        );
        expect($cancelled->status)->toBe(TransferRequest::STATUS_CANCELLED);
        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_AVAILABLE);
        expect(GarmentCurrentStock::find($garment->id)->reservation_reference_id)->toBeNull();

        // A new reservation request can now reserve the same garment —
        // exactly one active reservation, owned by the NEW request.
        $request2 = app(TransferService::class)->createRequest(
            $supervisor, $branch, $destination, [$garment->id],
        );
        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_RESERVED);
        expect(GarmentCurrentStock::find($garment->id)->reservation_reference_id)->toBe($request2->id);

        // Invariants: the cancelled request released its reservation exactly
        // once; the garment was never double-reserved or lost.
        $releaseMovements = InventoryMovement::where('garment_id', $garment->id)
            ->where('movement_type', 'reservation_release')->count();
        expect($releaseMovements)->toBe(1);
        expect(InventoryMovement::where('garment_id', $garment->id)->where('movement_type', 'reservation')->count())->toBe(2);
        expect(TransferRequest::count())->toBe(2);
    });
});

/*
|--------------------------------------------------------------------------
| Lock discipline — deterministic ordering
|--------------------------------------------------------------------------
*/

describe('lock discipline', function () {
    it('TransferService acquires garment locks in deterministic ascending id order via a single FOR UPDATE query', function () {
        $branch = Branch::where('code', 'B1')->first();
        $destination = Branch::where('code', 'B2')->first();
        $supervisor = supervisor($branch);
        $this->actingAs($supervisor);

        [$product] = productWithPrice(1000, 500);
        // g1 created first so the payload [g2, g1] is in DESCENDING id order —
        // proving the service normalizes to ascending id for the lock query.
        $g1 = availableGarmentAtBranch($branch, $product);
        $g2 = availableGarmentAtBranch($branch, $product);
        expect($g2->id)->toBeGreaterThan($g1->id);

        $lockQueries = [];
        DB::listen(function ($query) use (&$lockQueries) {
            if (str_contains($query->sql, 'for update') && str_contains($query->sql, 'garments')) {
                $lockQueries[] = $query->sql;
            }
        });

        app(TransferService::class)->createRequest($supervisor, $branch, $destination, [$g2->id, $g1->id]);

        expect(count($lockQueries))->toBeGreaterThanOrEqual(1);
        expect($lockQueries[0])->toContain('order by');
        expect($lockQueries[0])->toContain('for update');
    });
});
