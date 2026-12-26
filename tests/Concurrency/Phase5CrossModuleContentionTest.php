<?php

/*
|--------------------------------------------------------------------------
| Session 5.9 — Cross-module three-way contention (docs/19 §Session 5.9)
|--------------------------------------------------------------------------
|
| The NEW Phase 5 cross-module case: POS sale vs damage report vs
| physical return completion — ALL THREE racing ONE garment, on THREE
| connections, one winner per garment lifetime state.
|
| The racers (the garment starts SOLD — a completed POS sale fixture):
|   A. Physical return completion (ReturnService's write set) —
|      in-flight on the FIRST alt connection: garment row locked, the
|      full return write set mirrored uncommitted (the restore movement
|      return_from_customer sold → available, the garment flip, the
|      projection update, the branch refund debit) — exactly the way
|      ReturnService::completePhysicalReturn writes mid-flight.
|   B. Damage report (DamageService::reportDamage — the REAL service on
|      the default connection): must GENUINELY BLOCK on the held row
|      lock (bounded lock_timeout → SQLSTATE 55P03).
|   C. POS sale (the sale's lock acquisition point): GENUINELY BLOCKS on
|      the THIRD connection (bounded lock_timeout → 55P03) —
|      SaleService's completion takes exactly this SELECT … FOR UPDATE
|      as its first garment lock.
|
| Then the completion commits — the exactly-one-winner resolution per
| garment lifetime state:
|   - SOLD → AVAILABLE exactly ONCE (the return is the sold state's only
|     legal writer): one restore movement, one refund debit, ledger +
|     projection agree;
|   - both blocked attempts wrote NOTHING (their transactions aborted on
|     the 55P03 before any write);
|   - the new AVAILABLE state's legal writer then wins exactly once (the
|     damage report — a fresh race, not a retry of the aborted one), and
|     the POS sale loses the DAMAGED state cleanly (canBeSold false);
|   - the projection reports zero drift.
|
| ConcurrencyTestCase (no RefreshDatabase) is deliberate: the outer
| per-test transaction would hide committed fixture rows from the second
| and third connections. Reference data is committed in beforeEach;
| tables are truncated in afterEach. Helpers are pc5-prefixed — Pest
| file-scope functions are global, and the other concurrency files
| already define their prefixed names.
*/

use App\Modules\Courier\Models\CashAccount;
use App\Modules\DamagedStock\Services\DamageService;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\StockProjectionService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Returns\Services\ReturnService;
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

const PC5_LOCK_TIMEOUT_MS = 300;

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
    // The refund rails (the completion resolves the 'cash' PaymentMethod).
    $this->seed(PaymentMethodsSeeder::class);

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

function pc5Alt1(): Connection
{
    return DB::connection('pgsql_alt');
}

function pc5Alt2(): Connection
{
    return DB::connection('pgsql_alt2');
}

/**
 * Racer A — the return completion in-flight on the FIRST alt connection:
 * BEGIN + the garment row lock + the full completion write set mirrored
 * uncommitted (the exact writes ReturnService::completePhysicalReturn
 * performs: the restore movement sold → available, the garment flip, the
 * projection update, the branch refund debit). Mirroring the FULL write
 * set keeps the exactly-once and consistency assertions honest — the
 * committed winner leaves a state indistinguishable from a real
 * completion's.
 */
function pc5HoldReturnInFlight(Garment $garment, int $branchId, int $performedBy, int $returnId, int $accountId): void
{
    $alt = pc5Alt1();

    $alt->beginTransaction();

    $rows = $alt->select('select id, current_status from garments where id = ? for update', [$garment->id]);
    expect($rows)->not()->toBeEmpty('the competing completion must acquire the garment row lock');

    // The restore movement row (the ledger write).
    $alt->statement(
        'insert into inventory_movements (garment_id, movement_type, from_branch_id, to_branch_id, from_status, to_status, reference_type, reference_id, performed_by, performed_at)'
        ." values (?, 'return_from_customer', ?, ?, 'sold', 'available', 'return', ?, ?, now())",
        [$garment->id, $branchId, $branchId, $returnId, $performedBy],
    );

    // The garment flip.
    $alt->statement(
        'update garments set current_status = ? where id = ?',
        [Garment::STATUS_AVAILABLE, $garment->id],
    );

    // The projection update.
    $alt->statement(
        'update garment_current_stock set current_status = ?, updated_at = now() where garment_id = ?',
        [Garment::STATUS_AVAILABLE, $garment->id],
    );

    // The branch refund debit (the money-integrity leg) + the account
    // mirror — the exact way the completion writes both inside its
    // transaction.
    $alt->statement(
        'insert into cash_transactions (cash_account_id, transaction_type, amount, balance_after, reference_type, reference_id, performed_by, performed_at)'
        ." values (?, 'refund_disbursement', -1200, 3800, 'return', ?, ?, now())",
        [$accountId, $returnId, $performedBy],
    );

    $alt->statement(
        'update cash_accounts set current_balance = ? where id = ?',
        [3800, $accountId],
    );
}

/**
 * Racer B — the REAL damage report on the default connection must
 * genuinely BLOCK on the held row lock (bounded lock_timeout → 55P03).
 * Takes the test case explicitly: plain Pest file-scope functions have
 * no $this.
 */
function pc5ExpectDefaultLockTimeout($testCase, callable $attempt): void
{
    DB::statement("set lock_timeout to '".PC5_LOCK_TIMEOUT_MS."ms'");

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
 * Racer C — the POS sale's lock-acquisition attempt on the THIRD
 * connection: SaleService's completion takes exactly this SELECT … FOR
 * UPDATE as its first garment lock. The attempt must genuinely BLOCK on
 * racer A's held lock (bounded lock_timeout → 55P03).
 */
function pc5ExpectAltLockTimeout(Garment $garment): void
{
    $alt = pc5Alt2();
    $alt->statement("set lock_timeout to '".PC5_LOCK_TIMEOUT_MS."ms'");

    try {
        $alt->select('select id from garments where id = ? for update', [$garment->id]);
        fail('Expected the sale lock acquisition to block on the held row lock (SQLSTATE 55P03), but it completed without contention.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('55P03');
    } finally {
        $alt->statement("set lock_timeout to '0'");
    }
}

/*
|--------------------------------------------------------------------------
| The three-way race — one garment, three connections, one winner per state
|--------------------------------------------------------------------------
*/

describe('Phase 5 cross-module three-way contention — one garment, three connections', function () {
    it('POS sale vs damage report vs return completion: every loser genuinely blocks (55P03), the committed return wins the SOLD state exactly once, the new AVAILABLE state\'s damage report wins exactly once, ledger projection and cash agree', function () {
        $b1 = DB::table('branches')->where('code', 'B1')->first();
        $branch = Branch::findOrFail($b1->id);

        [$product] = productWithPrice(1500, 800);
        $garment = availableGarmentAtBranch($branch, $product);

        // The fixture sale — the garment starts SOLD (lifetime state 2),
        // through the REAL service.
        $salesperson = salesperson($branch);
        auth()->login($salesperson);
        $invoice = app(SaleService::class)->complete($salesperson, $branch, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1500]],
        ]);

        // The approved return — the completion's fixture.
        $return = app(ReturnService::class)->initiatePhysicalReturn(
            $invoice->fresh(),
            [$garment->id],
            'Phase 5 contention fixture',
            $salesperson,
        );
        app(ReturnService::class)->approveReturn($return->fresh(), supervisor($branch));

        // The branch cash account (the completion debits it) — funded the
        // honest way (opening_balance ledger row + mirror update).
        $account = CashAccount::where('account_type', 'branch')->where('branch_id', $branch->id)->firstOrFail();
        orpFundAccount($account, 5000);

        $salesMovementsBefore = InventoryMovement::where('movement_type', 'sale')->count();
        $damageReportsBefore = DB::table('damage_reports')->count();

        // Racer A: the return completion in-flight on connection 1.
        pc5HoldReturnInFlight($garment, $branch->id, $salesperson->id, $return->id, $account->id);

        // Racer B: the REAL damage report on the default connection
        // genuinely blocks on the held lock (the SOLD garment cannot be
        // reported — and it cannot even REACH the re-verification while
        // the row is held).
        $supervisor = supervisor($branch);
        pc5ExpectDefaultLockTimeout($this, fn () => app(DamageService::class)->reportDamage($garment->fresh(), $supervisor, 'Racing the sold state'));

        // Racer C: the POS sale's lock acquisition on connection 3
        // genuinely blocks on the SAME held lock.
        pc5ExpectAltLockTimeout($garment);

        // The completion commits — racer A wins the SOLD state.
        pc5Alt1()->commit();

        // The damage-report retry re-reads the committed state — the
        // garment is now AVAILABLE, so this is the NEW lifetime state's
        // legal writer, and it wins EXACTLY ONCE (a fresh race, not the
        // aborted attempt).
        $report = app(DamageService::class)->reportDamage($garment->fresh(), $supervisor, 'The new state\'s legal winner');
        expect($report->exists)->toBeTrue()
            ->and(DB::table('damage_reports')->count())->toBe($damageReportsBefore + 1, 'exactly one damage report — the new state\'s winner');

        // The POS sale retry loses CLEANLY on the DAMAGED state
        // (canBeSold false — the GarmentNotAvailableException guard).
        expect(fn () => app(SaleService::class)->complete($salesperson, $branch, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1500]],
        ]))->toThrow(GarmentNotAvailableException::class);

        // EXACTLY ONE WINNER PER LIFETIME STATE: sold → available exactly
        // once (the return's restore), available → damaged exactly once
        // (the damage report), and the fixture sale exactly once.
        expect(Garment::find($garment->id)->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and(InventoryMovement::where('garment_id', $garment->id)
                ->where('movement_type', 'sale')->count())->toBe($salesMovementsBefore, 'the sale retry wrote nothing')
            ->and(InventoryMovement::where('garment_id', $garment->id)
                ->where('movement_type', 'return_from_customer')->count())->toBe(1, 'exactly one restore — the winner\'s')
            ->and(InventoryMovement::where('garment_id', $garment->id)
                ->where('movement_type', 'damage_report')->count())->toBe(1);

        // The refund debit — exactly one, the winner's (5000 - 1200).
        $debit = DB::table('cash_transactions')->where('transaction_type', 'refund_disbursement')->first();
        expect($debit)->not()->toBeNull()
            ->and((float) $debit->amount)->toBe(-1200.0)
            ->and((float) $debit->balance_after)->toBe(3800.0)
            ->and((float) $account->fresh()->current_balance)->toBe(3800.0);

        // Ledger and projection agree — the three-way spot-check.
        $projection = GarmentCurrentStock::find($garment->id);
        expect($projection->current_status)->toBe(Garment::STATUS_DAMAGED);

        // The projection reports zero drift — the mirrored winner left the
        // three sources exactly consistent.
        expect(app(StockProjectionService::class)->reconcile())->toBeEmpty();
    });
});
