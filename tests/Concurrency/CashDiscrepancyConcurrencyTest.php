<?php

/*

|--------------------------------------------------------------------------
| Session 6.4 — CashDiscrepancyService: REAL PostgreSQL contention
|--------------------------------------------------------------------------
|
| The resolution writes money ONLY through the explicit adjustment — and
| that adjustment must chain off the committed balance under the account
| lock, while the document's resolution must happen exactly once. Two races
| on the two-connection harness (the CashHandoverConcurrencyTest pattern —
| ConcurrencyTestCase deliberately has NO RefreshDatabase, so committed
| fixture rows are visible to both PDO sessions):
|
|   A. Resolution vs a concurrent posting on the SAME salesperson account:
|      the in-flight collection (alt connection: the account row locked,
|      the credit + mirror uncommitted) blocks the resolution's residue
|      debit (55P03) — the whole resolution rolls back (status unchanged,
|      no adjustment, no audit); after it commits, the retry's adjustment
|      chains off the FRESH balance (balance_after exact) and the mirror
|      never drifts from the ledger.
|
|   B. Two concurrent resolutions of ONE closing: the in-flight REAL
|      resolution (alt connection: the closing row locked + the resolution
|      fields + the adjustment + the audit, uncommitted) blocks the
|      competitor (55P03) on the document row; after it commits, the retry
|      is refused by the state guard — exactly one resolution, ONE
|      adjustment row, ONE audit row.
|
| Helpers are cds-c-prefixed (cdsc-).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cash\Exceptions\CashDiscrepancyException;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashClosing;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashClosingService;
use App\Modules\Cash\Services\CashDiscrepancyService;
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

const CDSC_LOCK_TIMEOUT_MS = 300;

const CDSC_DAY = '2026-12-20';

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
    $alt = cdscAltConnection();

    if ($alt->transactionLevel() > 0) {
        try {
            $alt->rollBack();
        } catch (Throwable) {
            // already closed — nothing to release
        }
    }

    config(['database.default' => 'pgsql']);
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

function cdscAltConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

function cdscBranch(): Branch
{
    return Branch::where('code', 'B1')->firstOrFail();
}

function cdscBranchAccount(Branch $branch): CashAccount
{
    return CashAccount::where('account_type', CashAccount::TYPE_BRANCH)->where('branch_id', $branch->id)->firstOrFail();
}

/** A committed admin — WF-15's only participant. */
function cdscAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('main_branch_admin');

    return $user->fresh();
}

function cdscBranchSupervisor(Branch $branch): User
{
    $user = User::factory()->forBranch($branch)->create();
    $user->assignRole('branch_supervisor');

    return $user->fresh();
}

/** A committed staff user (any role) — the ledger fixture's actor. */
function cdscActor(): User
{
    return User::factory()->create();
}

/** The app-side ledger sum for an account — the mirror's truth source. */
function cdscLedgerSum(int $accountId): float
{
    return (float) CashTransaction::where('cash_account_id', $accountId)->sum('amount');
}

/** A back-dated handover_in on the branch drawer (committed). */
function cdscSeedHandoverIn(CashAccount $branchAccount, float $amount): void
{
    $balance = round((float) $branchAccount->fresh()->current_balance + $amount, 2);

    DB::table('cash_transactions')->insert([
        'cash_account_id' => $branchAccount->id,
        'transaction_type' => CashTransaction::TYPE_HANDOVER_IN,
        'amount' => $amount,
        'balance_after' => $balance,
        'reference_type' => CashTransaction::REFERENCE_TYPE_CASH_HANDOVER,
        'reference_id' => 1,
        'performed_by' => cdscActor()->id,
        'performed_at' => CDSC_DAY.' 10:00:00',
        'notes' => 'cdsc fixture',
    ]);

    CashAccount::query()->whereKey($branchAccount->id)->update(['current_balance' => $balance]);
}

/**
 * A COMMITTED mismatched handover: the salesperson funded with $entered,
 * initiated for $entered, received at $counted — the residue stays on the
 * salesperson account.
 *
 * @return array{0: CashHandover, 1: CashAccount, 2: CashAccount}
 */
function cdscMismatchedHandover(CashHandoverService $handovers, CashLedgerService $ledger, Branch $branch, float $entered, float $counted): array
{
    $salesperson = User::factory()->forBranch($branch)->create();
    $salesperson->assignRole('salesperson');
    $salesperson->fresh();

    $salespersonAccount = DB::transaction(fn () => $ledger->resolveSalespersonAccount($salesperson));

    DB::transaction(fn () => $ledger->post($salespersonAccount, CashTransaction::TYPE_OPENING_BALANCE, $entered, null, null, cdscAdmin(), 'cdsc fixture opening'));

    $supervisor = cdscBranchSupervisor($branch);

    $handover = $handovers->initiate($salesperson->fresh(), $supervisor, $entered);
    $handovers->receive($handover->fresh(), $supervisor, $counted);

    return [$handover->fresh(), $salespersonAccount->fresh(), cdscBranchAccount($branch)];
}

/*
|--------------------------------------------------------------------------
| A. Resolution vs a concurrent posting on the SAME account
|--------------------------------------------------------------------------
*/

describe('race A — the residue debit serializes with a concurrent posting on the SAME salesperson account', function () {
    it('blocks the resolution (55P03), rolls it back whole; after the posting commits the retry chains off the FRESH balance — mirror never drifts', function () {
        $service = app(CashDiscrepancyService::class);
        [$handover, $salespersonAccount] = cdscMismatchedHandover(app(CashHandoverService::class), app(CashLedgerService::class), cdscBranch(), 500, 450);
        $admin = cdscAdmin();

        expect((float) $salespersonAccount->current_balance)->toBe(50.0, 'the residue on the salesperson account');

        $alt = cdscAltConnection();

        // The in-flight sale-collection posting (the 6.3 listener's exact
        // mid-flight shape — a credited row + the mirror, uncommitted),
        // holding the SALESPERSON ACCOUNT row lock.
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".CDSC_LOCK_TIMEOUT_MS."ms'");
        $alt->select('select id from cash_accounts where id = ? for update', [$salespersonAccount->id]);
        $alt->statement(
            'insert into cash_transactions (cash_account_id, transaction_type, amount, balance_after, reference_type, reference_id, performed_by, performed_at, notes)
             values (?, ?, ?, ?, ?, ?, ?, now(), ?)',
            [$salespersonAccount->id, 'sale_collection', 100, 150, 'sale_invoice', 1, cdscActor()->id, 'alt in-flight collection']
        );
        $alt->statement('update cash_accounts set current_balance = current_balance + 100 where id = ?', [$salespersonAccount->id]);

        // The resolution on the DEFAULT connection: the handover document
        // row locks clean, then the adjustment's ACCOUNT lock BLOCKS on the
        // in-flight collection (55P03, bounded) — the whole resolution
        // rolls back.
        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".CDSC_LOCK_TIMEOUT_MS."ms'");
            $service->resolveMismatch($handover->fresh(), $admin, 'shortage_accepted', 'the 50.00 was lost', [
                ['account' => $salespersonAccount->id, 'amount' => -50, 'reason' => 'shortage accepted'],
            ]);
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03');
        }

        expect($blocked)->toBeTrue('the residue debit serialized on the account row lock the collection writer holds')
            ->and($handover->fresh()->status)->toBe(CashHandover::STATUS_MISMATCHED, 'the blocked resolution rolled back whole')
            ->and(CashTransaction::where('transaction_type', CashTransaction::TYPE_ADJUSTMENT)->count())->toBe(0, 'no partial adjustment')
            ->and(AuditLog::where('action', 'cash.discrepancy.resolve')->count())->toBe(0, 'no partial audit');

        $alt->commit();

        // The retry chains off the FRESH balance: 50 + 100 − 50 = 100.
        [$resolved, $adjustments] = $service->resolveMismatch($handover->fresh(), $admin, 'shortage_accepted', 'the 50.00 was lost', [
            ['account' => $salespersonAccount->id, 'amount' => -50, 'reason' => 'shortage accepted'],
        ]);

        expect($adjustments)->toHaveCount(1)
            ->and((float) $adjustments[0]->balance_after)->toBe(100.0, '150 fresh − 50 — computed UNDER the lock')
            ->and((float) $salespersonAccount->fresh()->current_balance)->toBe(100.0)
            ->and((float) $salespersonAccount->fresh()->current_balance)->toBe(cdscLedgerSum($salespersonAccount->id), 'the mirror never drifts from the ledger')
            ->and($resolved->status)->toBe(CashHandover::STATUS_RESOLVED)
            ->and(CashTransaction::where('transaction_type', CashTransaction::TYPE_ADJUSTMENT)->count())->toBe(1)
            ->and(AuditLog::where('action', 'cash.discrepancy.resolve')->count())->toBe(1);
    });
});

/*
|--------------------------------------------------------------------------
| B. Two concurrent resolutions of ONE closing
|--------------------------------------------------------------------------
*/

describe('race B — two resolutions of ONE closing serialize on the document row lock', function () {
    it('blocks the competitor mid-flight (55P03); the loser observes the winner — exactly ONE resolution, ONE adjustment, ONE audit', function () {
        $service = app(CashDiscrepancyService::class);
        $branch = cdscBranch();
        $branchAccount = cdscBranchAccount($branch);
        cdscSeedHandoverIn($branchAccount, 500);

        $closing = app(CashClosingService::class)->submit($branch, cdscBranchSupervisor($branch), CDSC_DAY, 450, 'cdsc fixture');
        $admin = cdscAdmin();

        expect((float) $closing->discrepancy)->toBe(-50.0);

        $alt = cdscAltConnection();

        // The in-flight resolution on the alt connection — the REAL
        // service: the closing row lock + the resolution fields + the
        // adjustment + the audit, uncommitted.
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".CDSC_LOCK_TIMEOUT_MS."ms'");
        config(['database.default' => 'pgsql_alt']);

        [$winner] = $service->resolveClosing($closing->fresh(), $admin, 'counting_error', 'the winner\'s resolution', [
            ['account' => $branchAccount->id, 'amount' => 50, 'reason' => 're-align'],
        ]);

        config(['database.default' => 'pgsql']);

        expect($winner->status)->toBe(CashClosing::STATUS_RESOLVED);

        // The competing resolution on the DEFAULT connection BLOCKS on the
        // closing row lock (55P03, bounded).
        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".CDSC_LOCK_TIMEOUT_MS."ms'");
            $service->resolveClosing($closing->fresh(), $admin, 'shortage_accepted', 'the competitor', [
                ['account' => $branchAccount->id, 'amount' => -999, 'reason' => 'the competitor\'s wrong idea'],
            ]);
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03');
        }

        expect($blocked)->toBeTrue('the in-flight resolution genuinely serialized the competitor (55P03)');

        $alt->commit();

        // The retry loses on the STATE GUARD — exactly-one-winner.
        try {
            $service->resolveClosing($closing->fresh(), $admin, 'shortage_accepted', 'the competitor', [
                ['account' => $branchAccount->id, 'amount' => -999, 'reason' => 'the competitor\'s wrong idea'],
            ]);
            $this->fail('the losing resolution must be refused by the state guard');
        } catch (CashDiscrepancyException $e) {
            expect($e->getMessage())->toContain('already resolved');
        }

        $adjustments = CashTransaction::where('transaction_type', CashTransaction::TYPE_ADJUSTMENT)->get();

        expect($adjustments)->toHaveCount(1, 'exactly ONE adjustment — the winner\'s')
            ->and((float) $adjustments->first()->amount)->toBe(50.0, 'the WINNER\'S adjustment, never the competitor\'s −999')
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(550.0)
            ->and($closing->fresh()->resolution_notes)->toBe('the winner\'s resolution')
            ->and(AuditLog::where('action', 'cash.discrepancy.resolve')->count())->toBe(1, 'ONE audit — the loser\'s rolled back with its blocked transaction');
    });
});
