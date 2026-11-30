<?php

/*
|--------------------------------------------------------------------------
| Session 5.6 — Real PostgreSQL contention for the WF-11 online-return core
|--------------------------------------------------------------------------
|
| The plan's contention deliverables (docs/19 §Session 5.6 deliverable 3),
| on the same two-connection harness as ReturnConcurrencyTest.php —
| genuine row-level locking, the competitor operating on COMMITTED state
| through its own PDO session:
|
|   1. REFUND vs COURIER SETTLEMENT RACE (the COD gate's proof, decision
|      5 / ADR-026): the settlement's serialization point is the ORDER row
|      (confirmSettlement locks claimed orders, then the account). The
|      two orderings:
|        a. the settlement COMMITS first → the refund's COD gate passes on
|           committed cod_settled and the debit chains off the settled
|           balance — balance_after exact;
|        b. the refund RACES the in-flight settlement → the service
|           blocks on the order row (55P03 — the block is real); the
|           settlement rolls back; the retry is rejected by the COD gate
|           with the courier named — ZERO partial money movement, the
|           return stays approved (held).
|   2. DOUBLE-COMPLETION RACE (Path A): the return-row lock serializes;
|      the loser hits the completed state guard — exactly ONE refund
|      debit, ONE restore (the money-integrity core, the 5.4 proof at
|      online scale).
|   3. PATH A vs PATH B DECISION RACE: the path is decided under the
|      return-row lock; the Path B winner (restore + reservation, the
|      return stays approved) leaves the Path A retry facing a garment
|      that is no longer sold — the garment re-verification rejects the
|      loser with ZERO money movement. Exactly one path ever lands.
|   4. RESTORE vs PHANTOM RESTORE (double-restore): a competing
|      restoration commits first; the completion's ascending garment-row
|      lock re-verification fails the WHOLE return (zero partial — the
|      other garment untouched, no debit).
|
| The simulation convention (established Session 3.12.2): a competing
| in-flight writer is mirrored with raw SQL on the ALT connection. The
| REAL service always runs on the default connection. The fixtures reuse
| the OnlineReturnTest helpers (orp-prefixed — Pest evaluates every test
| file, so the definitions are process-global): orders are driven through
| the REAL Phase 4 lifecycle, returns through the REAL 5.6 services.
|
| ConcurrencyTestCase (no RefreshDatabase) is deliberate: the outer
| per-test transaction would hide committed fixture rows from the second
| connection. Reference data is committed in beforeEach; tables are
| truncated in afterEach.
*/

use App\Modules\Courier\Models\CashTransaction;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Organization\Models\Branch;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Returns\Services\OnlineReturnService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

const ORS_LOCK_TIMEOUT_MS = 300;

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
    $this->online = Branch::where('is_online_channel', true)->first();
    $this->service = app(OnlineReturnService::class);
});

afterEach(function () {
    $alt = orsAltConnection();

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
| Helpers (ors-prefixed; the fixtures come from OnlineReturnTest.php)
|--------------------------------------------------------------------------
*/

function orsAltConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

/** Assert the operation fails with a PostgreSQL lock timeout (55P03). */
function orsExpectLockTimeout($testCase, callable $attempt): void
{
    DB::statement("set lock_timeout to '".ORS_LOCK_TIMEOUT_MS."ms'");

    try {
        $attempt();
        $testCase->fail('Expected the operation to block on the held row lock (SQLSTATE 55P03), but it completed without contention.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('55P03');
    } finally {
        DB::statement("set lock_timeout to '0'");
    }
}

/** The route-back reservation state a committed Path B winner leaves. */
function orsCommitPathBWinnerState(Connection $alt, SalesReturn $return, Garment $garment, int $processorId): void
{
    $alt->statement(
        'insert into inventory_movements (garment_id, movement_type, from_branch_id, to_branch_id, from_location_id, to_location_id, from_status, to_status, reference_type, reference_id, performed_by, performed_at, notes) '
        ."values ({$garment->id}, 'return_from_customer', {$return->branch_id}, {$return->branch_id}, NULL, NULL, 'sold', 'available', 'return', {$return->id}, {$processorId}, now(), 'competitor Path B restore')"
    );
    $alt->statement(
        'insert into inventory_movements (garment_id, movement_type, from_branch_id, to_branch_id, from_location_id, to_location_id, from_status, to_status, reference_type, reference_id, performed_by, performed_at, notes) '
        ."values ({$garment->id}, 'reservation', {$return->branch_id}, {$return->branch_id}, NULL, NULL, 'available', 'reserved', 'return', {$return->id}, {$processorId}, now(), 'competitor Path B reservation')"
    );
    $alt->statement('update garments set current_status = ? where id = ?', [Garment::STATUS_RESERVED, $garment->id]);
    $alt->statement('update garment_current_stock set current_status = ? where garment_id = ?', [Garment::STATUS_RESERVED, $garment->id]);
}

/*
|--------------------------------------------------------------------------
| 1 — the refund vs courier settlement race (the COD gate's proof)
|--------------------------------------------------------------------------
*/

describe('refund vs courier settlement — exactly one ordering is legal', function () {
    it('lets the COMMITTED settlement win: the refund rides second and chains off the settled balance — balance_after exact', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 1, 'cod', 1500);
        $return = orpApprovedReturn([$order, $items]);
        $processor = onlineTeamMember();

        $account = orpOnlineAccount();
        orpFundAccount($account, 1000);

        // The competitor: the alt connection holds the ORDER row
        // mid-settlement (confirmSettlement's serialization point).
        $alt = orsAltConnection();
        $alt->beginTransaction();
        $rows = $alt->select('select id from online_orders where id = ? for update', [$order->id]);
        expect($rows)->not()->toBeEmpty('the competitor must acquire the order row lock');

        // The real service BLOCKS on the order lock (55P03).
        orsExpectLockTimeout($this, function () use ($return, $processor) {
            $this->service->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');
        });

        // The competitor COMMITS the settlement's effects (the winner
        // state — exactly what confirmSettlement writes): cod_settled +
        // the credit ledger row + the mirror.
        $alt->statement("update online_orders set payment_status = 'cod_settled' where id = ?", [$order->id]);
        $alt->statement('update cash_accounts set current_balance = current_balance + 1500 where id = ?', [$account->id]);
        $alt->statement(
            'insert into cash_transactions (cash_account_id, transaction_type, amount, balance_after, reference_type, reference_id, performed_by, performed_at, notes) '
            ."values ({$account->id}, 'courier_settlement', 1500, 2500, 'courier_settlement', 1, {$processor->id}, now(), 'competitor settlement (WF-16)')"
        );
        $alt->commit();

        // The service retry: the COD gate passes on the COMMITTED
        // cod_settled; the debit chains off the settled balance.
        $completed = $this->service->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');

        expect($completed->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($order->fresh()->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_REFUNDED);

        $ledger = CashTransaction::orderBy('id')->get();
        expect($ledger)->toHaveCount(3)
            ->and((float) $ledger[0]->amount)->toBe(1000.0) // the opening balance
            ->and((float) $ledger[1]->amount)->toBe(1500.0) // the settlement credit
            ->and((float) $ledger[1]->balance_after)->toBe(2500.0)
            ->and((float) $ledger[2]->amount)->toBe(-1500.0) // the refund debit
            ->and((float) $ledger[2]->balance_after)->toBe(1000.0)
            ->and((float) $account->fresh()->current_balance)->toBe(1000.0)
            ->and((float) DB::table('cash_transactions')->where('cash_account_id', $account->id)->sum('amount'))->toBe((float) $account->fresh()->current_balance, 'the mirror never drifts');
    });

    it('rejects the refund that raced an ABANDONED settlement — the COD gate names the courier, zero partial money movement', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 1, 'cod', 1500);
        $return = orpApprovedReturn([$order, $items]);
        $processor = onlineTeamMember();

        $account = orpOnlineAccount();
        orpFundAccount($account, 5000);

        // The competitor holds the ORDER row mid-settlement — then rolls
        // back (the settlement abandoned; the money stays with the
        // courier).
        $alt = orsAltConnection();
        $alt->beginTransaction();
        $rows = $alt->select('select id from online_orders where id = ? for update', [$order->id]);
        expect($rows)->not()->toBeEmpty();

        orsExpectLockTimeout($this, function () use ($return, $processor) {
            $this->service->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');
        });

        $alt->rollBack();

        // The service retry: the order is STILL cod_pending — the COD
        // gate names the courier; nothing moved.
        try {
            $this->service->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');
            $this->fail('the COD gate must hold the refund while the money is with the courier');
        } catch (ValidationException $e) {
            expect($e->errors()['cod'][0])->toContain('with the courier');
        }

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED, 'the return stays approved — the refund is held')
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_SOLD, 'nothing restored')
            ->and(CashTransaction::where('transaction_type', '!=', 'opening_balance')->count())->toBe(0, 'zero partial money movement')
            ->and((float) $account->fresh()->current_balance)->toBe(5000.0);
    });
});

/*
|--------------------------------------------------------------------------
| 2 — the double-completion race (Path A)
|--------------------------------------------------------------------------
*/

describe('the double-completion race — exactly ONE debit, ONE restore', function () {
    it('serializes on the return-row lock: the loser hits the completed guard with zero side effects', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 1, 'advance', 1000);
        $return = orpApprovedReturn([$order, $items]);
        $processor = onlineTeamMember();

        $account = orpOnlineAccount();
        orpFundAccount($account, 5000);

        // The competitor: holds the RETURN row lock mid-flight, commits
        // the FULL Path A winner state.
        $alt = orsAltConnection();
        $alt->beginTransaction();
        $rows = $alt->select('select id from returns where id = ? for update', [$return->id]);
        expect($rows)->not()->toBeEmpty();

        orsExpectLockTimeout($this, function () use ($return, $processor) {
            $this->service->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');
        });

        $alt->statement("update returns set refund_status = 'completed', completed_at = now(), refund_method = 'cash' where id = ?", [$return->id]);
        $alt->statement('update cash_accounts set current_balance = current_balance - 1000 where id = ?', [$account->id]);
        $alt->statement(
            'insert into cash_transactions (cash_account_id, transaction_type, amount, balance_after, reference_type, reference_id, performed_by, performed_at, notes) '
            ."values ({$account->id}, 'refund_disbursement', -1000, 4000, 'return', {$return->id}, {$processor->id}, now(), 'competitor debit')"
        );
        $alt->statement(
            'insert into inventory_movements (garment_id, movement_type, from_branch_id, to_branch_id, from_location_id, to_location_id, from_status, to_status, reference_type, reference_id, performed_by, performed_at, notes) '
            ."values ({$garments[0]->id}, 'return_from_customer', {$return->branch_id}, {$return->branch_id}, NULL, NULL, 'sold', 'available', 'return', {$return->id}, {$processor->id}, now(), 'competitor restore')"
        );
        $alt->statement('update garments set current_status = ? where id = ?', [Garment::STATUS_AVAILABLE, $garments[0]->id]);
        $alt->statement('update garment_current_stock set current_status = ? where garment_id = ?', [Garment::STATUS_AVAILABLE, $garments[0]->id]);
        $alt->commit();

        // The service retry: the completed state guard names the status.
        try {
            $this->service->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');
            $this->fail('the losing completion must be rejected on the committed completion');
        } catch (ValidationException $e) {
            expect($e->errors()['status'][0])->toContain('already completed');
        }

        // THE MONEY-INTEGRITY CORE: exactly ONE debit, ONE restore.
        $cash = CashTransaction::where('reference_type', 'return')->where('reference_id', $return->id)->get();
        expect($cash)->toHaveCount(1, 'no second refund debit')
            ->and((float) $cash[0]->amount)->toBe(-1000.0)
            ->and((float) $account->fresh()->current_balance)->toBe(4000.0)
            ->and(InventoryMovement::where('movement_type', 'return_from_customer')->count())->toBe(1, 'no second restore movement');
    });
});

/*
|--------------------------------------------------------------------------
| 3 — the Path A vs Path B decision race
|--------------------------------------------------------------------------
*/

describe('the path-decision race — exactly one path ever lands', function () {
    it('lets the committed Path B winner (routing, no refund) face the Path A retry — the garment re-verification rejects the loser with ZERO money movement', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 1, 'advance', 1000);
        $return = orpApprovedReturn([$order, $items]);
        $processor = onlineTeamMember();

        $account = orpOnlineAccount();
        orpFundAccount($account, 5000);

        // The competitor: holds the RETURN row lock mid-flight and commits
        // the PATH B winner state — the garments routed (restore +
        // reservation), the return STILL approved (Path B never completes).
        $alt = orsAltConnection();
        $alt->beginTransaction();
        $rows = $alt->select('select id from returns where id = ? for update', [$return->id]);
        expect($rows)->not()->toBeEmpty();

        orsExpectLockTimeout($this, function () use ($return, $processor) {
            $this->service->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');
        });

        orsCommitPathBWinnerState($alt, $return, $garments[0], $processor->id);
        $alt->commit();

        // The Path A retry: the return is still `approved` (the state
        // guard passes), but the garment re-verification under the
        // ascending garment-row lock fails — the winner already restored
        // the garment. The WHOLE completion rejects; zero money moved.
        try {
            $this->service->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');
            $this->fail('the losing path must be rejected on the committed routing');
        } catch (ValidationException $e) {
            expect($e->errors()['garments'][0])->toContain('no longer sold');
        }

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED, 'the Path B winner leaves the return open for the branch refund')
            ->and(CashTransaction::where('transaction_type', '!=', 'opening_balance')->count())->toBe(0, 'no refund debit ever happened')
            ->and(InventoryMovement::where('movement_type', 'return_from_customer')->count())->toBe(1, 'exactly one restore')
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_RESERVED);
    });
});

/*
|--------------------------------------------------------------------------
| 4 — restore vs phantom restore (double-restore)
|--------------------------------------------------------------------------
*/

describe('restore vs phantom restore — the garment re-verification is whole-or-nothing', function () {
    it('fails the WHOLE completion when a racing restoration restored one garment first — the other garment untouched, no debit (zero partial)', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 2, 'advance', 1000);
        $return = orpApprovedReturn([$order, $items]);
        $processor = onlineTeamMember();

        $account = orpOnlineAccount();
        orpFundAccount($account, 5000);

        // The competitor: holds the FIRST garment's row lock mid-restore,
        // then commits a full restoration of it (the phantom restore —
        // exactly what a racing duplicate completion writes).
        $alt = orsAltConnection();
        $alt->beginTransaction();
        $rows = $alt->select('select id from garments where id = ? for update', [$garments[0]->id]);
        expect($rows)->not()->toBeEmpty();

        orsExpectLockTimeout($this, function () use ($return, $processor) {
            $this->service->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');
        });

        $alt->statement(
            'insert into inventory_movements (garment_id, movement_type, from_branch_id, to_branch_id, from_location_id, to_location_id, from_status, to_status, reference_type, reference_id, performed_by, performed_at, notes) '
            ."values ({$garments[0]->id}, 'return_from_customer', {$return->branch_id}, {$return->branch_id}, NULL, NULL, 'sold', 'available', 'return', {$return->id}, {$processor->id}, now(), 'competitor phantom restore')"
        );
        $alt->statement('update garments set current_status = ? where id = ?', [Garment::STATUS_AVAILABLE, $garments[0]->id]);
        $alt->statement('update garment_current_stock set current_status = ? where garment_id = ?', [Garment::STATUS_AVAILABLE, $garments[0]->id]);
        $alt->commit();

        // The service retry: the ascending garment-row lock re-verification
        // fails on garment[0] — the WHOLE return rejects (zero partial):
        // garment[1] untouched, no debit, the return still approved.
        try {
            $this->service->completeOnlineReturnPathA($return->fresh(), $processor, 'cash');
            $this->fail('the phantom restore must fail the whole completion');
        } catch (ValidationException $e) {
            expect($e->errors()['garments'][0])->toContain('no longer sold');
        }

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED)
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE, 'the competitor restore stands')
            ->and($garments[1]->fresh()->current_status)->toBe(Garment::STATUS_SOLD, 'zero partial — the second garment untouched')
            ->and(CashTransaction::where('transaction_type', '!=', 'opening_balance')->count())->toBe(0, 'no debit on the failed completion')
            ->and(InventoryMovement::where('movement_type', 'return_from_customer')->count())->toBe(1, 'only the phantom restore exists');
    });
});
