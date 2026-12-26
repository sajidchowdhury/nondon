<?php

/*
|--------------------------------------------------------------------------
| Session 6.2 — CashHandoverService: REAL PostgreSQL contention
|--------------------------------------------------------------------------
|
| The handover is MONEY MOVEMENT — the concurrency proof is MANDATORY
| (docs/23 §Session 6.2 deliverable 2). Three races on the two-connection
| harness (the CashLedgerConcurrencyTest pattern — ConcurrencyTestCase
| deliberately has NO RefreshDatabase, so committed fixture rows are
| visible to both PDO sessions):
|
|   A. Two concurrent receives of ONE handover — the document row lock
|      serializes them: the in-flight receive (uncommitted legs + status,
|      held mid-flight on the alt connection) genuinely BLOCKS the
|      competing receive (55P03); after it commits, the retry is refused
|      by the STATE GUARD (already matched) — exactly-one-winner, and
|      exactly TWO legs exist for the reference, never four.
|
|   B. Handover-complete vs sale-collection on the SAME salesperson
|      account — both flows serialize on the ACCOUNT row lock: the
|      in-flight collection (uncommitted credit, alt connection) blocks
|      the receive (55P03); after it commits, the receive's custody
|      re-validation reads the FRESH balance under the lock (the
|      collection's credit included) and completes exactly — the mirror
|      never drifts from the ledger.
|
|   C. Handover vs handover on ONE account — the over-handover loser:
|      the in-flight first completion blocks the second receive (55P03);
|      after it commits, the second receive's re-validation under the
|      lock refuses with the NAMED message (counted > fresh balance),
|      writes NOTHING, and the handover stays pending untouched.
|
| Helpers are chnd-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Cash\Exceptions\CashHandoverException;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashHandoverService;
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

const CHND_LOCK_TIMEOUT_MS = 300;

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
    $alt = chndAltConnection();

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

function chndAltConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

/** A real committed actor (the seeders create no users). */
function chndActor(): User
{
    return User::factory()->create();
}

function chndPhysicalBranch(): Branch
{
    return Branch::where('is_online_channel', false)->orderBy('id')->first();
}

function chndBranchAccount(Branch $branch): CashAccount
{
    return CashAccount::where('account_type', CashAccount::TYPE_BRANCH)
        ->where('branch_id', $branch->id)
        ->firstOrFail();
}

/** Fund an account the honest way — an opening_balance row + mirror, via the REAL service. */
function chndFund(CashLedgerService $ledger, CashAccount $account, float $amount): void
{
    DB::transaction(fn () => $ledger->post(
        $account,
        CashTransaction::TYPE_OPENING_BALANCE,
        $amount,
        null,
        null,
        chndActor(),
        'concurrency fixture'
    ));

    $account->refresh();
}

/** The app-side ledger sum for an account — the mirror's truth source. */
function chndLedgerSum(int $accountId): float
{
    return (float) CashTransaction::where('cash_account_id', $accountId)->sum('amount');
}

/**
 * A committed pending handover: funded salesperson, same-branch
 * supervisor, initiated through the REAL service.
 *
 * @return array{0: CashHandover, 1: CashAccount, 2: CashAccount, 3: User, 4: User}
 */
function chndPendingHandover(CashHandoverService $service, CashLedgerService $ledger, float $openingBalance, float $enteredAmount): array
{
    $branch = chndPhysicalBranch();
    $salesperson = User::factory()->forBranch($branch)->create();
    $supervisor = User::factory()->forBranch($branch)->create();

    $salespersonAccount = DB::transaction(fn () => $ledger->resolveSalespersonAccount($salesperson));
    chndFund($ledger, $salespersonAccount, $openingBalance);

    $handover = $service->initiate($salesperson->fresh(), $supervisor->fresh(), $enteredAmount);

    return [$handover->fresh(), $salespersonAccount->fresh(), chndBranchAccount($branch), $salesperson->fresh(), $supervisor->fresh()];
}

/*
|--------------------------------------------------------------------------
| A. Two concurrent receives of ONE handover — exactly-one-winner
|--------------------------------------------------------------------------
*/

describe('race A — two concurrent receives of one handover serialize on the document row lock', function () {
    it('blocks the competitor mid-flight (55P03); the loser observes the winner — exactly ONE pair of legs', function () {
        $service = app(CashHandoverService::class);
        $ledger = app(CashLedgerService::class);
        [$handover, $salespersonAccount, $branchAccount, , $supervisor] = chndPendingHandover($service, $ledger, 500, 500);
        $alt = chndAltConnection();

        // The in-flight receive: BEGIN + lock the HANDOVER row + the
        // receive facts + the two legs + the mirrors — the exact
        // mid-flight shape of a real CashHandoverService::receive().
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".CHND_LOCK_TIMEOUT_MS."ms'");
        $locked = $alt->select('select id from cash_handovers where id = ? for update', [$handover->id]);
        expect($locked)->not->toBeEmpty('the in-flight receive holds the document row lock');

        $alt->statement(
            'update cash_handovers set supervisor_entered_amount = ?, status = ?, supervisor_confirmed_at = now() where id = ?',
            [500, 'matched', $handover->id]
        );
        $alt->statement(
            'insert into cash_transactions (cash_account_id, transaction_type, amount, balance_after, reference_type, reference_id, performed_by, performed_at, notes)
             values (?, ?, ?, ?, ?, ?, ?, now(), ?)',
            [$salespersonAccount->id, 'handover_out', -500, 0, 'cash_handover', $handover->id, $supervisor->id, 'alt in-flight out leg']
        );
        $alt->statement('update cash_accounts set current_balance = current_balance - 500 where id = ?', [$salespersonAccount->id]);
        $alt->statement(
            'insert into cash_transactions (cash_account_id, transaction_type, amount, balance_after, reference_type, reference_id, performed_by, performed_at, notes)
             values (?, ?, ?, ?, ?, ?, ?, now(), ?)',
            [$branchAccount->id, 'handover_in', 500, 500, 'cash_handover', $handover->id, $supervisor->id, 'alt in-flight in leg']
        );
        $alt->statement('update cash_accounts set current_balance = current_balance + 500 where id = ?', [$branchAccount->id]);

        // The competing receive on the DEFAULT connection genuinely BLOCKS
        // on the handover row lock — the bounded lock_timeout converts the
        // wait into the 55P03 serialization failure (proof of lock-held).
        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".CHND_LOCK_TIMEOUT_MS."ms'");
            $service->receive($handover->fresh(), $supervisor, 500);
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03');
        }

        expect($blocked)->toBeTrue('the in-flight receive genuinely serialized the competitor (55P03)');

        // The alt receive WINS (commits).
        $alt->commit();

        // The retry loses on the STATE GUARD — exactly-one-winner.
        try {
            $service->receive($handover->fresh(), $supervisor, 500);
            $this->fail('the losing receive must be refused by the state guard');
        } catch (CashHandoverException $e) {
            expect($e->getMessage())->toContain('already matched');
        }

        // The winner's truth: EXACTLY two legs on the reference, the
        // receive facts written once, and mirror == sum(ledger) on BOTH
        // accounts (the loser wrote nothing).
        $legs = CashTransaction::where('reference_type', 'cash_handover')->where('reference_id', $handover->id)->orderBy('id')->get();

        expect($legs)->toHaveCount(2, 'exactly one pair of legs — never four')
            ->and($legs->pluck('transaction_type')->all())->toBe(['handover_out', 'handover_in'], 'id order: the out leg first, the in leg second')
            ->and($handover->fresh()->status)->toBe('matched')
            ->and((float) $handover->fresh()->supervisor_entered_amount)->toBe(500.0)
            ->and((float) $salespersonAccount->fresh()->current_balance)->toBe(0.0)
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(500.0)
            ->and((float) $salespersonAccount->fresh()->current_balance)->toBe(chndLedgerSum($salespersonAccount->id))
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(chndLedgerSum($branchAccount->id));
    });
});

/*
|--------------------------------------------------------------------------
| B. Handover-complete vs sale-collection on the SAME salesperson account
|--------------------------------------------------------------------------
*/

describe('race B — the receive serializes with a sale-collection posting on the SAME account', function () {
    it('blocks on the account row lock (55P03), then completes against the FRESH balance — the mirror never drifts', function () {
        $service = app(CashHandoverService::class);
        $ledger = app(CashLedgerService::class);
        [$handover, $salespersonAccount, $branchAccount, $salesperson, $supervisor] = chndPendingHandover($service, $ledger, 400, 400);
        $alt = chndAltConnection();

        // The in-flight sale-collection posting (the 6.3 listener's exact
        // mid-flight shape — a credited row + the mirror, uncommitted),
        // holding the SALESPERSON ACCOUNT row lock.
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".CHND_LOCK_TIMEOUT_MS."ms'");
        $locked = $alt->select('select id from cash_accounts where id = ? for update', [$salespersonAccount->id]);
        expect($locked)->not->toBeEmpty('the collection writer holds the account row lock');

        $alt->statement(
            'insert into cash_transactions (cash_account_id, transaction_type, amount, balance_after, reference_type, reference_id, performed_by, performed_at, notes)
             values (?, ?, ?, ?, ?, ?, ?, now(), ?)',
            [$salespersonAccount->id, 'sale_collection', 100, 500, 'sale_invoice', 1, $salesperson->id, 'alt in-flight collection']
        );
        $alt->statement('update cash_accounts set current_balance = current_balance + 100 where id = ?', [$salespersonAccount->id]);

        // The receive on the DEFAULT connection: the document row locks
        // clean (no conflict), then the ACCOUNTS lock — it BLOCKS on the
        // salesperson account (55P03, bounded).
        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".CHND_LOCK_TIMEOUT_MS."ms'");
            $service->receive($handover->fresh(), $supervisor, 400);
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03');
        }

        expect($blocked)->toBeTrue('the receive serialized on the account row lock — the same lock the ledger writer holds');

        $alt->commit();

        // The retry re-validates under the lock against the FRESH balance
        // (500 = 400 + the collection credit) and completes exactly.
        [, $outLeg, $inLeg] = $service->receive($handover->fresh(), $supervisor, 400);

        expect((float) $outLeg->balance_after)->toBe(100.0, '500 fresh - 400 moved — computed UNDER the lock')
            ->and((float) $inLeg->balance_after)->toBe(400.0)
            ->and((float) $salespersonAccount->fresh()->current_balance)->toBe(100.0)
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(400.0)
            ->and((float) $salespersonAccount->fresh()->current_balance)->toBe(chndLedgerSum($salespersonAccount->id), 'the mirror never drifts from the ledger')
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(chndLedgerSum($branchAccount->id));
    });
});

/*
|--------------------------------------------------------------------------
| C. Handover vs handover on ONE account — the over-handover loser
|--------------------------------------------------------------------------
*/

describe('race C — handover vs handover on one account: the balance re-validation under the lock', function () {
    it('refuses the over-handover loser with the NAMED message, writing nothing', function () {
        $service = app(CashHandoverService::class);
        $ledger = app(CashLedgerService::class);

        $branch = chndPhysicalBranch();
        $salesperson = User::factory()->forBranch($branch)->create();
        $supervisor = User::factory()->forBranch($branch)->create();

        $salespersonAccount = DB::transaction(fn () => $ledger->resolveSalespersonAccount($salesperson));
        chndFund($ledger, $salespersonAccount, 1000);

        // Two pending claims against one drawer: 800 + 500 = 1300 > 1000 —
        // BOTH initiate cleanly (initiate is a claim; no money moves), the
        // receive-time truth decides.
        $first = $service->initiate($salesperson->fresh(), $supervisor->fresh(), 800)->fresh();
        $second = $service->initiate($salesperson->fresh(), $supervisor->fresh(), 500)->fresh();
        $branchAccount = chndBranchAccount($branch);

        $alt = chndAltConnection();

        // The FIRST handover completes mid-flight on the alt connection
        // (accounts locked ascending — the real flow's lock order), legs +
        // mirrors + status uncommitted.
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".CHND_LOCK_TIMEOUT_MS."ms'");

        $ids = collect([$salespersonAccount->id, $branchAccount->id])->sort()->values();

        foreach ($ids as $id) {
            $rows = $alt->select('select id from cash_accounts where id = ? for update', [$id]);
            expect($rows)->not->toBeEmpty();
        }

        $alt->statement(
            'insert into cash_transactions (cash_account_id, transaction_type, amount, balance_after, reference_type, reference_id, performed_by, performed_at, notes)
             values (?, ?, ?, ?, ?, ?, ?, now(), ?)',
            [$salespersonAccount->id, 'handover_out', -800, 200, 'cash_handover', $first->id, $supervisor->id, 'alt first-handover out leg']
        );
        $alt->statement('update cash_accounts set current_balance = current_balance - 800 where id = ?', [$salespersonAccount->id]);
        $alt->statement(
            'insert into cash_transactions (cash_account_id, transaction_type, amount, balance_after, reference_type, reference_id, performed_by, performed_at, notes)
             values (?, ?, ?, ?, ?, ?, ?, now(), ?)',
            [$branchAccount->id, 'handover_in', 800, 800, 'cash_handover', $first->id, $supervisor->id, 'alt first-handover in leg']
        );
        $alt->statement('update cash_accounts set current_balance = current_balance + 800 where id = ?', [$branchAccount->id]);
        $alt->statement('update cash_handovers set supervisor_entered_amount = ?, status = ?, supervisor_confirmed_at = now() where id = ?', [800, 'matched', $first->id]);

        // The SECOND receive on the DEFAULT connection blocks on the
        // account locks (55P03, bounded).
        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".CHND_LOCK_TIMEOUT_MS."ms'");
            $service->receive($second->fresh(), $supervisor, 500);
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03');
        }

        expect($blocked)->toBeTrue('the second receive serialized on the account row locks');

        $alt->commit();

        // The retry re-validates under the lock: counted 500 > fresh
        // balance 200 — the NAMED refusal, nothing written.
        try {
            $service->receive($second->fresh(), $supervisor, 500);
            $this->fail('the over-handover loser must refuse under the lock');
        } catch (CashHandoverException $e) {
            expect($e->getMessage())->toContain('500.00')
                ->toContain('200.00')
                ->toContain('under the account lock');
        }

        // The loser's handover is untouched; only the winner's two legs exist.
        $legs = CashTransaction::where('reference_type', 'cash_handover')->orderBy('id')->get();

        expect($second->fresh()->status)->toBe('pending')
            ->and((float) $second->fresh()->supervisor_entered_amount)->toBe(0.0, 'the pending placeholder is untouched by a refusal')
            ->and($legs)->toHaveCount(2)
            ->and($legs->pluck('reference_id')->map(fn ($id) => (int) $id)->unique()->all())->toBe([$first->id])
            ->and((float) $salespersonAccount->fresh()->current_balance)->toBe(200.0)
            ->and((float) $salespersonAccount->fresh()->current_balance)->toBe(chndLedgerSum($salespersonAccount->id))
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(chndLedgerSum($branchAccount->id));
    });
});
