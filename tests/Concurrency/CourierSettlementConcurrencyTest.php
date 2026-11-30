<?php

/*
|--------------------------------------------------------------------------
| Session 4.8 — Real PostgreSQL contention for the settlement confirm
|--------------------------------------------------------------------------
|
| docs/17 §4.8 deliverable 2's concurrency requirement — "the unique claim
| index makes double-settlement of one order impossible even under
| concurrent confirmations (concurrency test on ConcurrencyTestCase)" —
| on the same two-connection harness the 4.2/4.3/4.7 races used:
|
|   A. An in-flight settlement holds the ORDER row lock (the claim
|      serialization point) with the uncommitted cod_settled flip + its
|      claiming line + ledger row + audit — the competing confirm on the
|      default connection genuinely BLOCKS (55P03); the committed
|      settlement wins; the retry loses cleanly on the committed state —
|      ZERO second claim, ZERO second credit, ZERO second audit row. The
|      order is claimed exactly once.
|
|   B. Two settlements crediting ONE account serialize on the ACCOUNT row
|      lock — an in-flight credit blocks the competing confirm (55P03);
|      after it commits, the retry reads the committed balance under the
|      lock and writes an exact balance_after — the fast-read mirror can
|      never drift from its ledger.
|
| The partial unique index courier_settlement_lines_order_claim_unique is
| the DB backstop behind BOTH locks (its 23505 is proven directly by the
| raw-SQL test in CourierSettlementTest — the claim cannot be double-
| written even by a path that skips the locks).
|
| ConcurrencyTestCase (no RefreshDatabase) is deliberate: the outer
| per-test transaction would hide committed fixture rows from the second
| connection. Reference data is committed in beforeEach; tables are
| truncated in afterEach. Helpers are setl-prefixed — Pest file-scope
| functions are global, and the other concurrency files define their own.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Courier\Events\CourierSettlementReconciled;
use App\Modules\Courier\Models\CashAccount;
use App\Modules\Courier\Models\CashTransaction;
use App\Modules\Courier\Models\CourierSettlement;
use App\Modules\Courier\Models\CourierSettlementLine;
use App\Modules\Courier\Services\CourierSettlementService;
use App\Modules\Identity\Models\User;
use App\Modules\Online\Models\OnlineOrder;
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
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

const SETL_LOCK_TIMEOUT_MS = 300;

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

    // Second connection: same database, separate PDO session (separate
    // lock space — the contention is real row-level locking).
    config(['database.connections.pgsql_alt' => config('database.connections.pgsql')]);
    DB::purge('pgsql_alt');
    DB::reconnect('pgsql_alt');
});

afterEach(function () {
    // Safety net: a leaked alt-connection lock would hang the suite — roll
    // it back BEFORE truncating, under a bounded lock_timeout.
    $alt = setlAltConnection();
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
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * The second (competitor) connection — a separate PDO session against the
 * same database.
 */
function setlAltConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

/**
 * Hold the ORDER row lock on the second connection exactly the way an
 * in-flight settlement confirm holds it mid-flight: BEGIN + SELECT … FOR
 * UPDATE on the online_orders row, plus the uncommitted cod_settled flip,
 * the claiming settlement line, the ledger row + balance update, and the
 * audit row — mirroring a real confirm transaction's second half.
 */
function setlHoldOrderInFlight(OnlineOrder $order, User $actor): void
{
    $alt = setlAltConnection();

    $alt->beginTransaction();

    $rows = $alt->select('select id, payment_status from online_orders where id = ? for update', [$order->id]);
    expect($rows)->not()->toBeEmpty('the competing settlement must acquire the order row lock');

    // The uncommitted flip (the confirm's claimed-order write).
    $alt->statement(
        'update online_orders set payment_status = ? where id = ?',
        [OnlineOrder::PAYMENT_STATUS_COD_SETTLED, $order->id],
    );

    // The in-flight settlement header + its claiming line (uncommitted).
    $alt->statement(
        'insert into courier_settlements (settlement_number, online_channel_account_id, settlement_date,'
        .' total_cod_collected, total_courier_charges, total_cod_fees, total_deductions, net_amount_received,'
        .' reconciled_by, reconciled_at, status, created_at, updated_at)'
        ." values ('CS-SIM-00001', ?, current_date, 1500, 0, 0, 0, 1500, ?, now(), 'reconciled', now(), now())",
        [$order->online_channel_account_id ?? setlOnlineAccountId(), $actor->id],
    );
    $settlementId = $alt->table('courier_settlements')->max('id');

    $alt->statement(
        'insert into courier_settlement_lines (courier_settlement_id, online_order_id, courier_tracking_ref,'
        .' cod_collected, courier_charge, cod_fee, net_amount, match_status, created_at, updated_at)'
        ." values (?, ?, 'TRK-RACE-1', 1500, 0, 0, 1500, 'matched', now(), now())",
        [$settlementId, $order->id],
    );

    // The uncommitted credit + ledger row (the confirm's cash writes).
    $accountId = setlOnlineAccountId();
    $alt->statement(
        'insert into cash_transactions (cash_account_id, transaction_type, amount, balance_after,'
        .' reference_type, reference_id, performed_by, performed_at, notes)'
        ." values (?, 'courier_settlement', 1500, 1500, 'courier_settlement', ?, ?, now(), 'in-flight settlement')",
        [$accountId, $settlementId, $actor->id],
    );
    $alt->statement('update cash_accounts set current_balance = current_balance + 1500 where id = ?', [$accountId]);

    // The audit row — atomic with the business write in a real confirm.
    $alt->statement(
        'insert into audit_logs (user_id, action, category, reference_type, reference_id, new_values, performed_at)'
        ." values (?, 'courier.settlement.reconcile', 'courier', 'courier_settlement', ?, ?, now())",
        [$actor->id, $settlementId, json_encode(['settlement_number' => 'CS-SIM-00001'])],
    );
}

/**
 * Hold the ACCOUNT row lock on the second connection exactly the way an
 * in-flight settlement's credit holds it: BEGIN + SELECT … FOR UPDATE on
 * the cash_accounts row, plus the uncommitted balance write AND its
 * ledger row — the real confirm transaction writes both atomically.
 */
function setlHoldAccountInFlight(CashAccount $account, float $uncommittedCredit, User $actor): void
{
    $alt = setlAltConnection();

    $alt->beginTransaction();

    $rows = $alt->select('select id, current_balance from cash_accounts where id = ? for update', [$account->id]);
    expect($rows)->not()->toBeEmpty('the competing settlement must acquire the account row lock');

    $balanceAfter = (float) $rows[0]->current_balance + $uncommittedCredit;

    $alt->statement(
        'update cash_accounts set current_balance = ? where id = ?',
        [$balanceAfter, $account->id],
    );

    $alt->statement(
        'insert into cash_transactions (cash_account_id, transaction_type, amount, balance_after,'
        .' reference_type, performed_by, performed_at, notes)'
        ." values (?, 'courier_settlement', ?, ?, null, ?, now(), 'in-flight competitor credit')",
        [$account->id, $uncommittedCredit, $balanceAfter, $actor->id],
    );
}

/**
 * Assert that the operation fails with a PostgreSQL lock timeout
 * (SQLSTATE 55P03) — i.e. it genuinely blocked on the held row lock
 * instead of proceeding or failing a validation.
 */
function setlExpectLockTimeout($testCase, callable $attempt): void
{
    DB::statement("set lock_timeout to '".SETL_LOCK_TIMEOUT_MS."ms'");

    try {
        $attempt();
        $testCase->fail('Expected the operation to block on the held row lock (SQLSTATE 55P03), but it completed without contention.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('55P03');
    } finally {
        DB::statement("set lock_timeout to '0'");
    }
}

function setlOnlineAccountId(): int
{
    return (int) CashAccount::query()->where('account_type', 'online_channel')->value('id');
}

/**
 * Drive ONE COD order through the REAL 4.1-4.6 lifecycle to
 * `courier_dispatched` on committed data (the settlement fixture).
 */
function setlDispatchedCodOrder(string $trackingRef, float $unitPrice = 1500.0): OnlineOrder
{
    $b1 = Branch::where('code', 'B1')->first();
    $product = Product::factory()->create();
    availableGarmentAtBranch($b1, $product);

    $staff = onlineTeamMember();

    $order = app(OnlineOrderService::class)->createOrder([
        'phone' => '01712000999',
        'payment_method' => 'cod',
        'items' => [['product_id' => $product->id, 'final_price' => $unitPrice]],
    ], $staff);

    $order = app(OnlineOrderService::class)->confirmOrder($order, $staff);

    $sourceSupervisor = supervisor($b1);

    foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
        $transfer = TransferRequest::findOrFail($item->transfer_request_id);
        app(TransferService::class)->approve($transfer, $sourceSupervisor);
        app(TransferService::class)->dispatch($transfer->fresh(), $sourceSupervisor);
    }

    $receiver = adminUser();
    auth()->login($receiver);

    foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
        $transfer = TransferRequest::findOrFail($item->transfer_request_id);
        app(TransferService::class)->receive($transfer->fresh(), $receiver, [$item->garment_id]);
    }

    auth()->logout();

    return app(OnlineOrderService::class)->dispatchToCourier($order->fresh(), $staff, 'Pathao', $trackingRef)->fresh();
}

function setlLine(string $ref, float $collected, float $charge = 0.0, float $fee = 0.0, ?float $net = null): array
{
    return [
        'courier_tracking_ref' => $ref,
        'cod_collected' => $collected,
        'courier_charge' => $charge,
        'cod_fee' => $fee,
        'net_amount' => $net ?? $collected,
    ];
}

function setlHeader(float $net): array
{
    return [
        'settlement_date' => now()->toDateString(),
        'net_amount_received' => $net,
        'notes' => null,
    ];
}

/*
|--------------------------------------------------------------------------
| Test A — the exactly-one-claim race (docs/17 §4.8 deliverable 2)
|--------------------------------------------------------------------------
*/

describe('real concurrency — the settlement claim race', function () {
    it('an in-flight settlement holds the order row lock, blocks the competing confirm (55P03); the committed settlement wins, the retry loses cleanly — the order is claimed exactly once', function () {
        Event::fake([CourierSettlementReconciled::class]);

        $order = setlDispatchedCodOrder('TRK-RACE-1');
        $supervisor = onlineSupervisor();
        $service = app(CourierSettlementService::class);

        // The competing settlement is CLASSIFIED while the order is still
        // cod_pending — its line matches.
        $statement = $service->createSettlement(setlHeader(1500.0), [setlLine('TRK-RACE-1', 1500)], $supervisor);
        expect($statement->lines[0]->match_status)->toBe('matched');

        // Competing in-flight settlement: holds the ORDER row lock with
        // the uncommitted flip + claiming line + credit + audit (the real
        // confirm transaction's second half, mid-flight).
        setlHoldOrderInFlight($order, $supervisor);

        // The confirm on the default connection must genuinely BLOCK on
        // the row lock — bounded lock_timeout turns the wait into 55P03.
        setlExpectLockTimeout($this, fn () => $service->confirmSettlement($statement, $supervisor));

        // The in-flight settlement commits — it won the race.
        setlAltConnection()->commit();

        // The retry re-reads the committed state and must lose cleanly —
        // never double-settle, never double-credit.
        try {
            $service->confirmSettlement($statement, $supervisor);
            $this->fail('the retry must be rejected on the committed state');
        } catch (ValidationException $e) {
            expect($e->errors()['orders'][0])->toContain('no longer settleable');
        }

        // Exactly ONE claim, ONE credit, ONE ledger row, ONE audit row.
        $fresh = $order->fresh();
        expect($fresh->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_COD_SETTLED)
            ->and(CourierSettlement::count())->toBe(1, 'only the winner persisted a settlement')
            ->and(CourierSettlementLine::where('online_order_id', $order->id)
                ->whereIn('match_status', ['matched', 'short', 'excess'])->count())
            ->toBe(1, 'the order is claimed exactly once across all settlements')
            ->and(CashTransaction::count())->toBe(1)
            ->and((float) CashAccount::find(setlOnlineAccountId())->current_balance)->toBe(1500.0, 'credited exactly once')
            ->and(AuditLog::where('action', 'courier.settlement.reconcile')->count())->toBe(1, 'the loser wrote nothing');
    });
});

/*
|--------------------------------------------------------------------------
| Test B — the account credit serializes on the account row lock
|--------------------------------------------------------------------------
*/

describe('real concurrency — the cash-account credit', function () {
    it('concurrent credits on ONE account serialize on the account row lock — balance_after is exact and the mirror never drifts from its ledger', function () {
        Event::fake([CourierSettlementReconciled::class]);

        $a = setlDispatchedCodOrder('TRK-ACCT-1');
        $b = setlDispatchedCodOrder('TRK-ACCT-2');
        $supervisor = onlineSupervisor();
        $service = app(CourierSettlementService::class);
        $account = CashAccount::find(setlOnlineAccountId());

        // The first settlement — committed, balance 1500.
        $service->confirmSettlement(
            $service->createSettlement(setlHeader(1500.0), [setlLine('TRK-ACCT-1', 1500)], $supervisor),
            $supervisor
        );
        expect((float) $account->fresh()->current_balance)->toBe(1500.0);

        // Competing in-flight credit on the SAME account (another
        // settlement's cash write, mid-flight: the uncommitted balance
        // write AND its ledger row — the way the real confirm writes both).
        setlHoldAccountInFlight($account, 1000.0, $supervisor);

        // The second settlement's confirm genuinely BLOCKS on the account
        // row lock (55P03) — the credits serialize.
        $statement = $service->createSettlement(setlHeader(1500.0), [setlLine('TRK-ACCT-2', 1500)], $supervisor);
        setlExpectLockTimeout($this, fn () => $service->confirmSettlement($statement, $supervisor));

        // The in-flight credit commits.
        setlAltConnection()->commit();

        // The retry reads the COMMITTED balance under the lock and writes
        // the exact balance_after.
        $service->confirmSettlement($statement, $supervisor);

        $fresh = $account->fresh();
        expect((float) $fresh->current_balance)->toBe(4000.0, '1500 + the in-flight 1000 + the retry 1500')
            ->and(CashTransaction::count())->toBe(3);

        // The mirror agrees with its ledger — sum of credits == balance,
        // and the LAST row's balance_after is the account balance.
        $ledgerSum = (float) CashTransaction::where('cash_account_id', $account->id)->sum('amount');
        $lastBalanceAfter = (float) CashTransaction::where('cash_account_id', $account->id)->orderByDesc('id')->value('balance_after');

        expect($ledgerSum)->toBe(4000.0)
            ->and($lastBalanceAfter)->toBe((float) $fresh->current_balance, 'the fast-read mirror can never drift from its ledger');
    });
});
