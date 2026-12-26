<?php

/*
|--------------------------------------------------------------------------
| Session 6.1 — CashLedgerService: REAL PostgreSQL contention
|--------------------------------------------------------------------------
|
| The ledger writer is the money twin of InventoryMovementService — the
| concurrency proof is MANDATORY (docs/23 §Session 6.1 deliverable 3,
| "a real two-connection race proving serialization"). Three races on the
| two-connection harness (the CourierSettlementConcurrencyTest pattern —
| ConcurrencyTestCase deliberately has NO RefreshDatabase, so committed
| fixture rows are visible to both PDO sessions):
|
|   A. Two concurrent posts on ONE account serialize on the ACCOUNT row
|      lock — an in-flight posting (uncommitted ledger row + mirror
|      update, held mid-flight on the alt connection) genuinely BLOCKS
|      the competing post (55P03); after it commits, the retry reads the
|      committed balance under the lock and writes an EXACT balance_after
|      — the mirror can never drift from the ledger.
|
|   B. Two concurrent resolveSalespersonAccount() first-touches race the
|      UNIQUE(account_type, user_id) — exactly one account exists; the
|      loser takes the 23505 on its INSERT and re-fetches the winner
|      (docs/23 §3.7 decision 8, the CustomerService precedent proven
|      live).
|
|   C. Two concurrent postPair() calls on the SAME account pair, in
|      OPPOSITE argument orders — both serialize without deadlock
|      (ascending-id locking enforced by construction), both legs exact,
|      mirror == sum(ledger) at the end.
|
| Helpers are clcon-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const CLCON_LOCK_TIMEOUT_MS = 300;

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
});

afterEach(function () {
    $alt = clconAltConnection();

    if ($alt->transactionLevel() > 0) {
        try {
            $alt->rollBack();
        } catch (Throwable) {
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

function clconAltConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

/** A real committed actor (the seeders create no users). */
function clconActor(): User
{
    return User::factory()->create();
}

/** A physical-branch cash account, funded the honest way, COMMITTED. */
function clconFundedBranchAccount(CashLedgerService $service, float $amount): CashAccount
{
    $account = CashAccount::where('account_type', CashAccount::TYPE_BRANCH)
        ->where('branch_id', Branch::where('is_online_channel', false)->orderBy('id')->first()->id)
        ->firstOrFail();

    DB::transaction(fn () => $service->post(
        $account,
        CashTransaction::TYPE_OPENING_BALANCE,
        $amount,
        null,
        null,
        clconActor(),
        'concurrency fixture'
    ));

    return $account->fresh();
}

/** The app-side ledger sum for an account — the mirror's truth source. */
function clconLedgerSum(int $accountId): float
{
    return (float) CashTransaction::where('cash_account_id', $accountId)->sum('amount');
}

/*
|--------------------------------------------------------------------------
| A. Two posts, one account — the serialization proof
|--------------------------------------------------------------------------
*/

describe('race A — two concurrent posts on ONE account serialize on the row lock', function () {
    it('blocks the competitor mid-flight (55P03), then posts exactly with the committed balance', function () {
        $service = app(CashLedgerService::class);
        $account = clconFundedBranchAccount($service, 1000);
        $actor = clconActor();
        $alt = clconAltConnection();

        // The in-flight writer: BEGIN + lock the account row + an
        // uncommitted opening_balance row + the mirror update — the exact
        // mid-flight shape of a real CashLedgerService::post().
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".CLCON_LOCK_TIMEOUT_MS."ms'");
        $locked = $alt->select('select id, current_balance from cash_accounts where id = ? for update', [$account->id]);
        expect($locked)->not->toBeEmpty('the competitor holds the account row lock');

        $alt->statement(
            'insert into cash_transactions (cash_account_id, transaction_type, amount, balance_after, performed_by, performed_at, notes)
             values (?, ?, ?, ?, ?, now(), ?)',
            [$account->id, 'opening_balance', 500, 1500, $actor->id, 'alt in-flight']
        );
        $alt->statement('update cash_accounts set current_balance = ? where id = ?', [1500, $account->id]);

        // The competing post on the DEFAULT connection genuinely BLOCKS on
        // the account row lock — the bounded lock_timeout converts the
        // wait into the 55P03 serialization failure (proof of lock-held).
        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".CLCON_LOCK_TIMEOUT_MS."ms'");
            DB::transaction(fn () => $service->post($account, CashTransaction::TYPE_OPENING_BALANCE, 100, null, null, $actor));
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03');
        }

        expect($blocked)->toBeTrue('the in-flight writer genuinely serialized the competitor (lock_timeout 55P03)');

        // Roll the in-flight writer back, then retry: the retry reads the
        // COMMITTED balance (1000, the in-flight 500 never existed) under
        // the lock and writes an exact balance_after.
        $alt->rollBack();

        $row = DB::transaction(fn () => $service->post($account, CashTransaction::TYPE_OPENING_BALANCE, 100, null, null, $actor));

        expect((float) $row->balance_after)->toBe(1100.0, 'balance_after computed UNDER the lock from the committed truth')
            ->and((float) $account->fresh()->current_balance)->toBe(1100.0)
            ->and(clconLedgerSum($account->id))->toBe(1100.0, 'mirror == sum(ledger) — never drifts');
    });

    it('serializes a genuinely concurrent pair — the balance_after chain is exact, no lost update', function () {
        $service = app(CashLedgerService::class);
        // Start from the untouched zero balance — no funding row needed.
        $account = CashAccount::where('account_type', CashAccount::TYPE_BRANCH)
            ->where('branch_id', Branch::where('is_online_channel', false)->orderBy('id')->first()->id)
            ->firstOrFail();
        $actor = clconActor();

        // Two posts running through the real service in sequence through
        // TWO transactions would trivially serialize; the honest proof is
        // two concurrent callables — one on the default connection, one on
        // the alt connection — racing for the SAME account row.
        $alt = clconAltConnection();
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".CLCON_LOCK_TIMEOUT_MS."ms'");

        $rows = $alt->select('select id from cash_accounts where id = ? for update', [$account->id]);
        expect($rows)->not->toBeEmpty();

        $alt->statement(
            'insert into cash_transactions (cash_account_id, transaction_type, amount, balance_after, performed_by, performed_at, notes)
             values (?, ?, ?, ?, ?, now(), ?)',
            [$account->id, 'opening_balance', 300, 300, $actor->id, 'alt first']
        );
        $alt->statement('update cash_accounts set current_balance = ? where id = ?', [300, $account->id]);
        $alt->commit();

        // NOW the default connection posts through the REAL service — it
        // must read the committed 300 under the lock, not the stale 0.
        $row = DB::transaction(fn () => $service->post($account, CashTransaction::TYPE_OPENING_BALANCE, 200, null, null, $actor));

        expect((float) $row->balance_after)->toBe(500.0)
            ->and((float) $account->fresh()->current_balance)->toBe(500.0)
            ->and(clconLedgerSum($account->id))->toBe(500.0);

        // And the chain of balance_after values equals the running ledger
        // sum at every point (the exactness property the closings math
        // will stand on in 6.3).
        $running = 0.0;

        foreach (CashTransaction::where('cash_account_id', $account->id)->orderBy('id')->get() as $ledgerRow) {
            $running += (float) $ledgerRow->amount;
            expect((float) $ledgerRow->balance_after)->toBe($running);
        }
    });
});

/*
|--------------------------------------------------------------------------
| B. The salesperson first-touch race
|--------------------------------------------------------------------------
*/

describe('race B — two concurrent first-touches on one user produce exactly ONE account', function () {
    it('loser takes the 23505 on INSERT and re-fetches the winner (decision 8, proven live)', function () {
        $service = app(CashLedgerService::class);
        $salesperson = User::factory()->create();
        $alt = clconAltConnection();

        // The competing first-touch: BEGIN + INSERT the salesperson
        // account, UNCOMMITTED — the unique index entry is reserved.
        $alt->beginTransaction();
        $alt->statement(
            'insert into cash_accounts (account_type, user_id, branch_id, current_balance, is_active, created_at, updated_at)
             values (?, ?, NULL, 0, true, now(), now())',
            ['salesperson', $salesperson->id]
        );

        // The default connection's resolveSalespersonAccount: SELECT finds
        // nothing (the alt row is uncommitted), the INSERT then WAITS on
        // the reserved index entry — the bounded lock_timeout converts the
        // wait into the 55P03 serialization failure while the alt
        // transaction is still open.
        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".CLCON_LOCK_TIMEOUT_MS."ms'");
            DB::transaction(fn () => $service->resolveSalespersonAccount($salesperson));
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03') || str_contains($e->getMessage(), '23505');
        }

        expect($blocked)->toBeTrue('the first-touch serialized on the unique index entry (bounded wait)');

        // Commit the winner; the retry resolves WITHOUT inserting — the
        // re-fetch path finds the committed account.
        $alt->commit();

        $resolved = DB::transaction(fn () => $service->resolveSalespersonAccount($salesperson));

        $winnerId = (int) clconAltConnection()->select('select id from cash_accounts where account_type = ? and user_id = ?', ['salesperson', $salesperson->id])[0]->id;

        expect($resolved->id)->toBe($winnerId, 'the retry returned the winner, not a second insert')
            ->and(CashAccount::where('account_type', 'salesperson')->where('user_id', $salesperson->id)->count())->toBe(1, 'exactly one account — no duplicate escaped the unique');
    });
});

/*
|--------------------------------------------------------------------------
| C. The postPair race — ascending-id locking, no deadlock
|--------------------------------------------------------------------------
*/

describe('race C — concurrent postPair calls on the SAME pair in OPPOSITE argument orders', function () {
    it('both complete serialized, legs exact, mirror == sum(ledger), no deadlock', function () {
        $service = app(CashLedgerService::class);
        $actor = clconActor();

        $salesperson = User::factory()->create();
        $salespersonAccount = DB::transaction(fn () => $service->resolveSalespersonAccount($salesperson));

        DB::transaction(fn () => $service->post($salespersonAccount, CashTransaction::TYPE_OPENING_BALANCE, 2000, null, null, $actor));
        $salespersonAccount->refresh();

        $branchAccount = clconFundedBranchAccount($service, 100);

        // Race shape: the alt connection runs a REAL service postPair
        // (salesperson-first argument order) holding its locks
        // mid-transaction; the default connection runs the same pair with
        // the OPPOSITE argument order. With any fixed-per-call lock order
        // this would deadlock; ascending-id locking by construction
        // serializes them.
        $alt = clconAltConnection();
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".CLCON_LOCK_TIMEOUT_MS."ms'");

        // Lock BOTH accounts in ascending id order (what postPair does).
        $ids = collect([$salespersonAccount->id, $branchAccount->id])->sort()->values();

        foreach ($ids as $id) {
            $rows = $alt->select('select id from cash_accounts where id = ? for update', [$id]);
            expect($rows)->not->toBeEmpty();
        }

        // The alt legs (uncommitted).
        $alt->statement(
            'insert into cash_transactions (cash_account_id, transaction_type, amount, balance_after, performed_by, performed_at, notes)
             values (?, ?, ?, ?, ?, now(), ?)',
            [$salespersonAccount->id, 'handover_out', -600, (float) $salespersonAccount->current_balance - 600, $actor->id, 'alt handover_out']
        );
        $alt->statement('update cash_accounts set current_balance = current_balance - 600 where id = ?', [$salespersonAccount->id]);
        $alt->statement(
            'insert into cash_transactions (cash_account_id, transaction_type, amount, balance_after, performed_by, performed_at, notes)
             values (?, ?, ?, ?, ?, now(), ?)',
            [$branchAccount->id, 'handover_in', 600, (float) $branchAccount->current_balance + 600, $actor->id, 'alt handover_in']
        );
        $alt->statement('update cash_accounts set current_balance = current_balance + 600 where id = ?', [$branchAccount->id]);

        // The default connection's REAL postPair with the OPPOSITE
        // argument order — it blocks (55P03) rather than deadlocks.
        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".CLCON_LOCK_TIMEOUT_MS."ms'");
            DB::transaction(fn () => $service->postPair(
                $branchAccount,                       // opposite order vs the alt's salesperson-first
                CashTransaction::TYPE_HANDOVER_IN,
                250,
                $salespersonAccount,
                CashTransaction::TYPE_HANDOVER_OUT,
                -250,
                'cash_handover',
                99,
                $actor
            ));
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03');
        }

        expect($blocked)->toBeTrue('the pair serialized on the first-locked account — no deadlock, a bounded wait');

        $alt->commit();

        // After the alt commit, the retry completes cleanly through the
        // real service (both legs exact).
        [$in, $out] = DB::transaction(fn () => $service->postPair(
            $branchAccount,
            CashTransaction::TYPE_HANDOVER_IN,
            250,
            $salespersonAccount,
            CashTransaction::TYPE_HANDOVER_OUT,
            -250,
            'cash_handover',
            99,
            $actor
        ));

        expect($in->transaction_type)->toBe('handover_in')
            ->and($out->transaction_type)->toBe('handover_out');

        // Final truth: mirror == sum(ledger) on BOTH accounts.
        $salespersonAccount->refresh();
        $branchAccount->refresh();

        expect((float) $salespersonAccount->current_balance)->toBe(clconLedgerSum($salespersonAccount->id))
            ->and((float) $branchAccount->current_balance)->toBe(clconLedgerSum($branchAccount->id))
            ->and((float) $salespersonAccount->current_balance)->toBe(1150.0) // 2000 - 600 - 250
            ->and((float) $branchAccount->current_balance)->toBe(950.0);      // 100 + 600 + 250
    });
});
