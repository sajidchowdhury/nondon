<?php

/*

|--------------------------------------------------------------------------
| Session 6.5 — ExpenseService: REAL PostgreSQL contention
|--------------------------------------------------------------------------
|
| The approval is the MONEY EVENT — two races on the two-connection harness
| (the CashHandoverConcurrencyTest pattern — ConcurrencyTestCase deliberately
| has NO RefreshDatabase, so committed fixture rows are visible to both PDO
| sessions):
|
|   A. Expense-approve vs closing-submit on ONE branch (docs/23 §Session 6.5
|      deliverable 5 — window stability): the in-flight REAL approval (alt
|      connection: the expense row + the branch account locked, the debit +
|      the mirror uncommitted) blocks the closing submit on the account lock
|      (55P03) — no closing row is written mid-flight; after it commits, the
|      retry computes expected WITH the expense inside the window (opening +
|      handover_in − expense) and the stored expected equals the ledger
|      afterward. The debit landed inside the closing's computed window — the
|      other ordering (the closing first, the expense after) is the same
|      arithmetic one day later: both outcomes leave expected/counted
|      coherent.
|
|   B. Two approvals of ONE expense: the in-flight REAL approval (alt
|      connection: the expense row locked, status + debit + audit
|      uncommitted) blocks the competitor (55P03) on the document row; after
|      it commits, the retry is refused by the state guard — exactly one
|      debit, ONE audit, the status written once.
|
| Helpers are expc-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashClosing;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashClosingService;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Expenses\Exceptions\ExpenseException;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Services\ExpenseNumberService;
use App\Modules\Expenses\Services\ExpenseService;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Services\FiscalYearService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const EXPC_LOCK_TIMEOUT_MS = 300;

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
    $alt = expcAltConnection();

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

function expcAltConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

function expcBranch(): Branch
{
    return Branch::where('code', 'B1')->firstOrFail();
}

function expcBranchAccount(Branch $branch): CashAccount
{
    return CashAccount::where('account_type', CashAccount::TYPE_BRANCH)->where('branch_id', $branch->id)->firstOrFail();
}

/** A committed admin — the approval's only actor. */
function expcAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('main_branch_admin');

    return $user->fresh();
}

/** A committed supervisor of the branch — the submitter. */
function expcSupervisor(Branch $branch): User
{
    $user = User::factory()->forBranch($branch)->create();
    $user->assignRole('branch_supervisor');

    return $user->fresh();
}

/** A committed staff user — the ledger fixture's actor. */
function expcActor(): User
{
    return User::factory()->create();
}

/** The app-side ledger sum for an account — the mirror's truth source. */
function expcLedgerSum(int $accountId): float
{
    return (float) CashTransaction::where('cash_account_id', $accountId)->sum('amount');
}

/** A committed handover_in on the branch drawer TODAY (inside the closing window). */
function expcSeedHandoverInToday(CashAccount $branchAccount, float $amount): void
{
    $balance = round((float) $branchAccount->fresh()->current_balance + $amount, 2);

    DB::table('cash_transactions')->insert([
        'cash_account_id' => $branchAccount->id,
        'transaction_type' => CashTransaction::TYPE_HANDOVER_IN,
        'amount' => $amount,
        'balance_after' => $balance,
        'reference_type' => CashTransaction::REFERENCE_TYPE_CASH_HANDOVER,
        'reference_id' => 1,
        'performed_by' => expcActor()->id,
        'performed_at' => now()->setTime(9, 0)->toDateTimeString(),
        'notes' => 'expc fixture',
    ]);

    CashAccount::query()->whereKey($branchAccount->id)->update(['current_balance' => $balance]);
}

/**
 * A COMMITTED pending expense in the PRE-DECISION shape. Since the owner's
 * decision of 2026-12-29 the REAL submit records AND pays (races C and D
 * below), so the legacy approval races A and B run on a row written exactly
 * as the old submit wrote it.
 */
function expcPendingExpense(ExpenseService $service, Branch $branch, User $supervisor, float $amount): Expense
{
    $today = now()->toDateString();
    $number = DB::transaction(fn () => app(ExpenseNumberService::class)->generateNextExpenseNumber(app(FiscalYearService::class)->findContainingDate($today)));

    return Expense::create([
        'expense_number' => $number,
        'branch_id' => $branch->id,
        'category' => expenseHead('Shop rent'),
        'amount' => $amount,
        'expense_date' => $today,
        'description' => 'expc fixture',
        'submitted_by' => $supervisor->id,
        'submitted_at' => now(),
        'created_at' => now(),
        'status' => Expense::STATUS_PENDING,
    ]);
}

/*
|--------------------------------------------------------------------------
| A. Expense-approve vs closing-submit on one branch
|--------------------------------------------------------------------------
*/

describe('race A — an in-flight expense approval vs the closing submit on ONE branch', function () {
    it('blocks the submit on the account lock (55P03); after the approval commits the window INCLUDES the expense — stored expected == the ledger afterward', function () {
        $service = app(ExpenseService::class);
        $branch = expcBranch();
        $branchAccount = expcBranchAccount($branch);
        $supervisor = expcSupervisor($branch);
        $admin = expcAdmin();

        expcSeedHandoverInToday($branchAccount, 2000);

        $expense = expcPendingExpense($service, $branch, $supervisor, 1200);

        $alt = expcAltConnection();

        // The in-flight approval on the alt connection — the REAL service:
        // the expense row + the branch account locked, status + debit +
        // mirror + audit uncommitted.
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".EXPC_LOCK_TIMEOUT_MS."ms'");
        config(['database.default' => 'pgsql_alt']);

        [$inFlight] = $service->approve($expense->fresh(), $admin);

        config(['database.default' => 'pgsql']);

        expect($inFlight->status)->toBe(Expense::STATUS_APPROVED);

        // The closing submit on the DEFAULT connection blocks on the
        // branch-account lock (55P03, bounded) — nothing is written mid-flight.
        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".EXPC_LOCK_TIMEOUT_MS."ms'");
            app(CashClosingService::class)->submit($branch, $supervisor, now()->toDateString(), 800);
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03');
        }

        expect($blocked)->toBeTrue('the in-flight approval serialized the closing submit on the account lock')
            ->and(CashClosing::count())->toBe(0, 'no closing row while the approval is mid-flight');

        $alt->commit();

        // The retry computes the window WITH the committed expense: opening 0
        // + handover_in 2000 − expense 1200 = 800 — the counted drawer.
        $closing = app(CashClosingService::class)->submit($branch, $supervisor, now()->toDateString(), 800);
        $afterward = app(CashClosingService::class)->computeExpected($branch, now()->toDateString());

        expect((float) $closing->expected_closing_cash)->toBe(800.0, 'the expense debit landed inside the closing\'s computed window')
            ->and((float) $closing->discrepancy)->toBe(0.0, 'expected == counted — coherent')
            ->and((float) $afterward['expenses'])->toBe(1200.0, 'ADR-028: every row on the closing account counts — the expense term is live')
            ->and((float) $afterward['expected_closing_cash'])->toBe((float) $closing->expected_closing_cash, 'the stored expected matches the ledger afterward')
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(800.0)
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(expcLedgerSum($branchAccount->id), 'the mirror never drifts from the ledger')
            ->and($expense->fresh()->status)->toBe(Expense::STATUS_APPROVED)
            ->and(CashTransaction::where('transaction_type', CashTransaction::TYPE_EXPENSE)->count())->toBe(1)
            ->and(AuditLog::where('action', 'expense.approve')->count())->toBe(1);
    });
});

/*
|--------------------------------------------------------------------------
| B. Two approvals of ONE expense
|--------------------------------------------------------------------------
*/

describe('race B — two approvals of ONE expense serialize on the document row lock', function () {
    it('blocks the competitor mid-flight (55P03); the loser observes the winner — exactly ONE debit, ONE audit', function () {
        $service = app(ExpenseService::class);
        $branch = expcBranch();
        $expense = expcPendingExpense($service, $branch, expcSupervisor($branch), 1200);
        $admin = expcAdmin();
        $branchAccount = expcBranchAccount($branch);

        $alt = expcAltConnection();

        // The in-flight approval on the alt connection — the REAL service:
        // the expense row locked, status + debit + audit uncommitted.
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".EXPC_LOCK_TIMEOUT_MS."ms'");
        config(['database.default' => 'pgsql_alt']);

        [$winner] = $service->approve($expense->fresh(), $admin, 'the winner');

        config(['database.default' => 'pgsql']);

        expect($winner->status)->toBe(Expense::STATUS_APPROVED);

        // The competing approval on the DEFAULT connection BLOCKS on the
        // expense row lock (55P03, bounded).
        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".EXPC_LOCK_TIMEOUT_MS."ms'");
            $service->approve($expense->fresh(), $admin, 'the competitor');
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03');
        }

        expect($blocked)->toBeTrue('the in-flight approval genuinely serialized the competitor (55P03)');

        $alt->commit();

        // The retry loses on the STATE GUARD — exactly-one-winner.
        try {
            $service->approve($expense->fresh(), $admin, 'the competitor');
            $this->fail('the losing approval must be refused by the state guard');
        } catch (ExpenseException $e) {
            expect($e->getMessage())->toContain('already approved');
        }

        $debits = CashTransaction::where('transaction_type', CashTransaction::TYPE_EXPENSE)->get();

        expect($debits)->toHaveCount(1, 'exactly ONE debit — never two')
            ->and((float) $debits->first()->balance_after)->toBe(-1200.0)
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(-1200.0, 'the drawer was debited ONCE')
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(expcLedgerSum($branchAccount->id))
            ->and(AuditLog::where('action', 'expense.approve')->count())->toBe(1, 'ONE audit — the loser\'s rolled back with its blocked transaction');
    });
});

/*
|--------------------------------------------------------------------------
| C. A BOOKING (paid at once) vs the closing submit — the owner's decision
|    of 2026-12-29 made the booking the money event
|--------------------------------------------------------------------------
*/

describe('race C — an in-flight BOOKING vs the closing submit on ONE branch', function () {
    it('blocks the submit on the account lock (55P03); after the booking commits the window INCLUDES the expense — stored expected == the ledger afterward', function () {
        $service = app(ExpenseService::class);
        $branch = expcBranch();
        $branchAccount = expcBranchAccount($branch);
        $supervisor = expcSupervisor($branch);

        expcSeedHandoverInToday($branchAccount, 2000);
        expenseHead('Shop rent');

        $alt = expcAltConnection();

        // The in-flight BOOKING on the alt connection — the REAL service: the
        // document row + the drawer debit + audit uncommitted (no cash box →
        // the drawer pays).
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".EXPC_LOCK_TIMEOUT_MS."ms'");
        config(['database.default' => 'pgsql_alt']);

        $inFlight = $service->submit($supervisor, $branch, 'Shop rent', 1200, now()->toDateString(), 'expc in-flight');

        config(['database.default' => 'pgsql']);

        expect($inFlight->status)->toBe(Expense::STATUS_APPROVED);

        // The closing submit on the DEFAULT connection blocks on the
        // branch-account lock (55P03, bounded) — nothing is written mid-flight.
        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".EXPC_LOCK_TIMEOUT_MS."ms'");
            app(CashClosingService::class)->submit($branch, $supervisor, now()->toDateString(), 800);
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03');
        }

        expect($blocked)->toBeTrue('the in-flight booking serialized the closing submit on the account lock')
            ->and(CashClosing::count())->toBe(0, 'no closing row while the booking is mid-flight');

        $alt->commit();

        // The retry computes the window WITH the committed expense: opening 0
        // + handover_in 2000 − expense 1200 = 800 — the counted drawer.
        $closing = app(CashClosingService::class)->submit($branch, $supervisor, now()->toDateString(), 800);
        $afterward = app(CashClosingService::class)->computeExpected($branch, now()->toDateString());

        expect((float) $closing->expected_closing_cash)->toBe(800.0, 'the booked expense landed inside the closing\'s computed window')
            ->and((float) $closing->discrepancy)->toBe(0.0, 'expected == counted — coherent')
            ->and((float) $afterward['expenses'])->toBe(1200.0)
            ->and((float) $afterward['expected_closing_cash'])->toBe((float) $closing->expected_closing_cash, 'the stored expected matches the ledger afterward')
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(800.0)
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(expcLedgerSum($branchAccount->id), 'the mirror never drifts from the ledger')
            ->and(CashTransaction::where('transaction_type', CashTransaction::TYPE_EXPENSE)->count())->toBe(1)
            ->and(AuditLog::where('action', 'expense.submit')->count())->toBe(1);
    });
});

/*
|--------------------------------------------------------------------------
| D. A till-paid BOOKING reads the cash box UNDER its lock
|--------------------------------------------------------------------------
*/

describe('race D — a till-paid BOOKING reads the cash box under the lock', function () {
    it('waits for an in-flight writer holding the box (55P03); the retry pays from the box at its serialized balance — 120 → 110', function () {
        $service = app(ExpenseService::class);
        $branch = expcBranch();
        $supervisor = expcSupervisor($branch);

        $till = app(CashLedgerService::class)->resolveSalespersonAccount($supervisor);
        app(CashLedgerService::class)->post($till, CashTransaction::TYPE_SALE_COLLECTION, 120, 'sale', 9000001, $supervisor, 'expc fixture — cash in hand');
        expenseHead('Shop rent');

        $alt = expcAltConnection();

        // An in-flight writer holds the booker's cash box — the row lock every
        // ledger writer takes on that account (a handover receive mid-flight).
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".EXPC_LOCK_TIMEOUT_MS."ms'");
        $alt->table('cash_accounts')->where('id', $till->id)->lockForUpdate()->first();

        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".EXPC_LOCK_TIMEOUT_MS."ms'");
            $service->submit($supervisor, $branch, 'Shop rent', 10, now()->toDateString(), 'expc till');
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03');
        }

        expect($blocked)->toBeTrue('the booking waited on the cash box — the payer decision is never a stale read')
            ->and(Expense::count())->toBe(0, 'nothing written while blocked');

        $alt->commit();

        $expense = $service->submit($supervisor, $branch, 'Shop rent', 10, now()->toDateString(), 'expc till');

        expect($expense->paid_from)->toBe(Expense::PAID_FROM_TILL)
            ->and((float) $till->fresh()->current_balance)->toBe(110.0)
            ->and((float) $till->fresh()->current_balance)->toBe(expcLedgerSum($till->id), 'the mirror never drifts from the ledger')
            ->and(CashTransaction::where('transaction_type', CashTransaction::TYPE_EXPENSE)->count())->toBe(1);
    });
});
