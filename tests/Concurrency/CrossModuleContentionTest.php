<?php

/*
|--------------------------------------------------------------------------
| Session 4.9 — Cross-module three-way contention (docs/17 §4.9 point 4)
|--------------------------------------------------------------------------
|
| The NEW cross-module case: POS sale vs online confirmation vs physical
| transfer — ALL THREE racing ONE garment, on THREE connections.
|
| The racers:
|   A. POS sale (SaleService's write set) — in-flight on the FIRST alt
|      connection: garment row locked, the full sale write set mirrored
|      uncommitted (garment flip + sale movement + projection), exactly
|      the way InventoryMovementService::record('sale') writes mid-flight.
|   B. Online confirmation (OnlineOrderService::confirmOrder — the REAL
|      service on the default connection): must GENUINELY BLOCK on the
|      held row lock (bounded lock_timeout → SQLSTATE 55P03).
|   C. Physical transfer (TransferService::createRequest's lock
|      acquisition point): GENUINELY BLOCKS on the THIRD connection
|      (bounded lock_timeout → 55P03) — the createRequest transaction
|      takes exactly this SELECT … FOR UPDATE as its first lock.
|
| Then the sale commits — the exactly-one-winner resolution:
|   - the garment is sold EXACTLY ONCE (one sale movement, projection
|     agrees, reservation marker cleared);
|   - the confirmation retry loses CLEANLY on post-lock re-validation
|     (per-item failure, zero transfer requests, zero partial writes);
|   - the transfer retry loses CLEANLY too (zero rows, no reservation);
|   - the order stays pending_confirmation with its item untouched.
|
| ConcurrencyTestCase (no RefreshDatabase) is deliberate: the outer
| per-test transaction would hide committed fixture rows from the second
| and third connections. Reference data is committed in beforeEach;
| tables are truncated in afterEach. Helpers are cm-prefixed — Pest
| file-scope functions are global, and the other concurrency files
| already define their prefixed names.
*/

use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\StockProjectionService;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

const CM_LOCK_TIMEOUT_MS = 300;

beforeEach(function () {
    // The schema must exist. `migrate` is idempotent — it is a no-op when
    // another (RefreshDatabase) test already migrated the test database.
    if (! Schema::hasTable('users')) {
        $this->artisan('migrate', ['--force' => true]);
    }

    // Committed reference data — visible to ALL THREE connections.
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    // Second and third connections: same database, separate PDO sessions
    // (separate lock spaces — the contention is real row-level locking).
    config(['database.connections.pgsql_alt' => config('database.connections.pgsql')]);
    DB::purge('pgsql_alt');
    DB::reconnect('pgsql_alt');

    config(['database.connections.pgsql_alt2' => config('database.connections.pgsql')]);
    DB::purge('pgsql_alt2');
    DB::reconnect('pgsql_alt2');
});

afterEach(function () {
    // Safety net: leaked alt-connection locks would hang the suite — roll
    // both back BEFORE truncating.
    foreach (['pgsql_alt', 'pgsql_alt2'] as $name) {
        $alt = DB::connection($name);

        if ($alt->transactionLevel() > 0) {
            try {
                $alt->rollBack();
            } catch (Throwable $e) {
                // already closed — nothing to release
            }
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
| Helpers
|--------------------------------------------------------------------------
*/

function cmAlt1(): Connection
{
    return DB::connection('pgsql_alt');
}

function cmAlt2(): Connection
{
    return DB::connection('pgsql_alt2');
}

/**
 * Racer A — the POS sale in-flight on the FIRST alt connection: BEGIN +
 * the garment row lock + the full sale write set mirrored uncommitted
 * (the exact writes InventoryMovementService::record('sale') performs:
 * movement row, garment flip, projection update with the reservation
 * marker cleared). Mirroring the FULL write set keeps the exactly-once
 * and consistency assertions honest — the committed winner leaves a
 * state indistinguishable from a real POS sale's.
 */
function cmHoldSaleInFlight(Garment $garment, Branch $branch, int $performedBy): void
{
    $alt = cmAlt1();

    $alt->beginTransaction();

    $rows = $alt->select('select id, current_status from garments where id = ? for update', [$garment->id]);
    expect($rows)->not()->toBeEmpty('the competing sale must acquire the garment row lock');

    // The sale movement row (the ledger write).
    $alt->statement(
        'insert into inventory_movements (garment_id, movement_type, from_branch_id, to_branch_id, from_status, to_status, reference_type, performed_by, performed_at)'
        ." values (?, 'sale', ?, ?, 'available', 'sold', 'sale_invoice', ?, now())",
        [$garment->id, $branch->id, $branch->id, $performedBy],
    );

    // The garment flip.
    $alt->statement(
        'update garments set current_status = ? where id = ?',
        [Garment::STATUS_SOLD, $garment->id],
    );

    // The projection update (sale clears the reservation marker).
    $alt->statement(
        'update garment_current_stock set current_status = ?, reservation_reference_type = null, reservation_reference_id = null, updated_at = now() where garment_id = ?',
        [Garment::STATUS_SOLD, $garment->id],
    );
}

/**
 * Racer C — the physical transfer's lock-acquisition attempt on the
 * THIRD connection: TransferService::createRequest takes exactly this
 * SELECT … FOR UPDATE as its first garment lock. The attempt must
 * genuinely BLOCK on racer A's held lock (bounded lock_timeout → 55P03).
 */
function cmExpectAltLockTimeout(Garment $garment): void
{
    $alt = cmAlt2();
    $alt->statement("set lock_timeout to '".CM_LOCK_TIMEOUT_MS."ms'");

    try {
        $alt->select('select id from garments where id = ? for update', [$garment->id]);
        fail('Expected the transfer lock acquisition to block on the held row lock (SQLSTATE 55P03), but it completed without contention.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('55P03');
    } finally {
        $alt->statement("set lock_timeout to '0'");
    }
}

/**
 * Racer B — the REAL online confirmation on the default connection must
 * genuinely BLOCK on the held row lock (bounded lock_timeout → 55P03).
 * Takes the test case explicitly: plain Pest file-scope functions have
 * no $this.
 */
function cmExpectDefaultLockTimeout($testCase, callable $attempt): void
{
    DB::statement("set lock_timeout to '".CM_LOCK_TIMEOUT_MS."ms'");

    try {
        $attempt();
        $testCase->fail('Expected the operation to block on the held row lock (SQLSTATE 55P03), but it completed without contention.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('55P03');
    } finally {
        DB::statement("set lock_timeout to '0'");
    }
}

/*
|--------------------------------------------------------------------------
| The three-way race — exactly one winner, three connections
|--------------------------------------------------------------------------
*/

describe('cross-module three-way contention — one garment, three connections', function () {
    it('POS sale vs online confirmation vs physical transfer: every loser genuinely blocks (55P03), the committed sale wins exactly once, the retries lose cleanly, ledger and projection agree', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();

        $product = Product::factory()->create();
        $garment = availableGarmentAtBranch($b1, $product);

        // The online order (the confirmation's claim) — committed fixture
        // through the real Session 4.1 service.
        $staff = onlineTeamMember();
        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000990',
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'final_price' => 1500]],
        ], $staff);

        $beforeSaleMovements = InventoryMovement::where('movement_type', 'sale')->count();

        // Racer A: the POS sale in-flight on connection 1.
        cmHoldSaleInFlight($garment, $b1, $staff->id);

        // Racer B: the REAL confirmation on the default connection
        // genuinely blocks on the held lock.
        cmExpectDefaultLockTimeout($this, fn () => app(OnlineOrderService::class)->confirmOrder($order, $staff));

        // Racer C: the transfer's lock acquisition on connection 3
        // genuinely blocks on the SAME held lock.
        cmExpectAltLockTimeout($garment);

        // The sale commits — racer A wins the race.
        cmAlt1()->commit();

        // The confirmation retry re-reads the committed state and loses
        // CLEANLY — never overwrite the sale, zero partial writes.
        expect(fn () => app(OnlineOrderService::class)->confirmOrder($order, $staff))
            ->toThrow(ValidationException::class);

        // The transfer retry loses cleanly too.
        $supervisor = supervisor($b1);
        expect(fn () => app(TransferService::class)->createRequest($supervisor, $b1, $b2, [$garment->id]))
            ->toThrow(ValidationException::class);

        // EXACTLY ONE WINNER: sold exactly once, reserved exactly never.
        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_SOLD)
            ->and(InventoryMovement::where('garment_id', $garment->id)
                ->where('movement_type', 'sale')->count())->toBe($beforeSaleMovements + 1, 'exactly one sale movement — the winner\'s')
            ->and(InventoryMovement::where('garment_id', $garment->id)
                ->where('movement_type', 'reservation')->count())->toBe(0, 'no reservation survived the race')
            ->and(InventoryMovement::where('movement_type', 'sale')->count())->toBe($beforeSaleMovements + 1);

        // Ledger and projection agree — the three-way spot-check.
        $projection = GarmentCurrentStock::find($garment->id);
        expect($projection->current_status)->toBe(Garment::STATUS_SOLD)
            ->and($projection->reservation_reference_id)->toBeNull('the confirmation never reserved the sold garment');

        // No orphan claims anywhere.
        expect(TransferRequest::count())->toBe(0, 'no transfer request survived the race')
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION)
            ->and($order->fresh()->items()->first()->status)->toBe(OnlineOrderItem::STATUS_PENDING)
            ->and($order->fresh()->items()->first()->garment_id)->toBeNull();

        // The projection reports zero drift — the mirrored winner left the
        // three sources exactly consistent.
        expect(app(StockProjectionService::class)->reconcile())->toBeEmpty();
    });
});
