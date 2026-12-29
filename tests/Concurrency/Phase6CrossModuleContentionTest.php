<?php

/*

|--------------------------------------------------------------------------
| Session 6.9 — Phase 6 cross-module contention: FOUR flows on ONE branch's
| account set, the REAL three-connection race
|--------------------------------------------------------------------------
|
| docs/23 §Session 6.9 deliverable 2. ConcurrencyTestCase deliberately has NO
| RefreshDatabase (committed fixtures are visible to every PDO session). The
| Phase5CrossModuleContentionTest pattern with a THIRD connection:
|
|   The in-flight REAL handover receive (alt) holds the SALESPERSON and the
|   BRANCH account locks with its legs uncommitted. Against it:
|     - a REAL POS cash sale (default): the SALE commits (the invoice is
|       immutable), the collection listener's posting BLOCKS on the
|       salesperson account (55P03) and its own transaction rolls back —
|       the ledger momentarily lags the sale, exactly as ADR-027 promises;
|     - a REAL closing submit (alt2) BLOCKS on the branch account (55P03);
|     - a REAL expense approve (default) BLOCKS on the branch account (55P03).
|   The receive commits → the retry paths land: the collection re-trigger
|   posts, the closing computes with every committed row, the expense debit
|   chains off the fresh balance — mirror == Σ ledger on BOTH accounts, and
|   exactly ONE pair of legs for the handover.
|
| Helpers are pc6-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Cash\Listeners\SaleCollectionListener;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashClosing;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashClosingService;
use App\Modules\Cash\Services\CashHandoverService;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Services\ExpenseService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Sales\Events\SaleCompleted;
use App\Modules\Sales\Models\SaleInvoice;
use App\Modules\Sales\Services\SaleService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const PC6_LOCK_TIMEOUT_MS = 300;

beforeEach(function () {
    if (! Schema::hasTable('users')) {
        $this->artisan('migrate', ['--force' => true]);
    }

    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    foreach (['pgsql_alt', 'pgsql_alt2'] as $name) {
        config(["database.connections.{$name}" => config('database.connections.pgsql')]);
        DB::purge($name);
        DB::reconnect($name);
    }
});

afterEach(function () {
    foreach (['pgsql_alt', 'pgsql_alt2'] as $name) {
        $alt = DB::connection($name);

        if ($alt->transactionLevel() > 0) {
            try {
                $alt->rollBack();
            } catch (Throwable) {
                // already closed — nothing to release
            }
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

function pc6Alt(): Connection
{
    return DB::connection('pgsql_alt');
}

function pc6Alt2(): Connection
{
    return DB::connection('pgsql_alt2');
}

function pc6Branch(): Branch
{
    return Branch::where('code', 'B1')->firstOrFail();
}

function pc6Admin(): User
{
    $user = User::factory()->create();
    $user->assignRole('main_branch_admin');

    return $user->fresh();
}

function pc6Staff(string $role): User
{
    $user = User::factory()->forBranch(pc6Branch())->create();
    $user->assignRole($role);

    return $user->fresh();
}

function pc6Drawer(): CashAccount
{
    return CashAccount::where('account_type', 'branch')->where('branch_id', pc6Branch()->id)->firstOrFail();
}

function pc6LedgerSum(int $accountId): float
{
    return (float) CashTransaction::where('cash_account_id', $accountId)->sum('amount');
}

/** A REAL committed pending handover against a funded salesperson. */
function pc6PendingHandover(CashHandoverService $handovers, CashLedgerService $ledger, User $salesperson, User $supervisor, float $amount): array
{
    $account = DB::transaction(fn () => $ledger->resolveSalespersonAccount($salesperson));

    DB::transaction(fn () => $ledger->post($account, 'opening_balance', $amount, null, null, pc6Admin(), 'pc6 fixture'));

    $handover = $handovers->initiate($salesperson->fresh(), $supervisor->fresh(), $amount);

    return [$handover->fresh(), $account->fresh()];
}

/** A REAL committed cash sale; returns the invoice. */
function pc6CashSale(User $seller, Branch $branch, float $amount)
{
    [$product] = productWithPrice($amount, $amount / 2);
    $garment = availableGarmentAtBranch($branch, $product);

    auth()->login($seller);
    $invoice = app(SaleService::class)->complete($seller, $branch, [
        'sale_type' => 'retail',
        'items' => [['garment_id' => $garment->id, 'discount' => 0]],
        'payments' => [['method' => 'cash', 'amount' => $amount]],
    ]);
    auth()->logout();

    return $invoice;
}

/*
|--------------------------------------------------------------------------
| The race
|--------------------------------------------------------------------------
*/

describe('the Phase 6 cross-module race — handover receive vs sale collection vs closing submit vs expense approve on ONE branch\'s accounts', function () {
    it('every loser genuinely blocks (55P03) or lags cleanly; after the receive commits every retry lands; mirror == Σ ledger on both accounts', function () {
        $handovers = app(CashHandoverService::class);
        $ledger = app(CashLedgerService::class);
        $salesperson = pc6Staff('salesperson');
        $supervisor = pc6Staff('branch_supervisor');
        $admin = pc6Admin();
        $branch = pc6Branch();

        [$handover, $salespersonAccount] = pc6PendingHandover($handovers, $ledger, $salesperson, $supervisor, 1000);
        $drawer = pc6Drawer();

        // A PRE-DECISION pending expense for the approve leg (committed). Since
        // the owner's decision of 2026-12-29 the real submit records AND pays
        // at once (its own race: ExpenseApprovalConcurrencyTest race C), so
        // the legacy approve leg runs on a row written in the old shape.
        $expense = Expense::create([
            'expense_number' => 'EXP-LEGACY-pc6',
            'branch_id' => $branch->id,
            'category' => expenseHead('Repairs'),
            'amount' => 200,
            'expense_date' => now()->toDateString(),
            'description' => 'pc6 fixture',
            'submitted_by' => $supervisor->id,
            'submitted_at' => now(),
            'created_at' => now(),
            'status' => Expense::STATUS_PENDING,
        ]);

        // ── THE IN-FLIGHT RECEIVE (alt) ──────────────────────────────────
        // The REAL CashHandoverService::receive() on the alt connection: the
        // handover row + BOTH account rows locked, the two legs + the mirrors
        // uncommitted inside the alt transaction.
        $alt = pc6Alt();
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".PC6_LOCK_TIMEOUT_MS."ms'");
        config(['database.default' => 'pgsql_alt']);

        [$inFlight] = $handovers->receive($handover->fresh(), $supervisor->fresh(), 1000);

        config(['database.default' => 'pgsql']);

        expect($inFlight->status)->toBe('matched');

        // ── A REAL POS SALE (default): the sale COMMITS, the collection lags ──
        // The bounded lock_timeout is set FIRST: the listener blocks on the
        // salesperson account, and the bounded wait converts the block into
        // the 55P03 serialization failure instead of hanging.
        DB::statement("set lock_timeout to '".PC6_LOCK_TIMEOUT_MS."ms'");

        $invoice = null;
        $lagged = false;

        try {
            // SaleService::complete() commits the sale, then dispatches the
            // event; the listener's posting blocks on the salesperson
            // account → 55P03 surfaces from complete() AFTER the commit.
            $invoice = pc6CashSale($salesperson->fresh(), $branch, 500);
        } catch (QueryException $e) {
            $lagged = str_contains($e->getMessage(), '55P03');
            $invoice = SaleInvoice::query()->orderByDesc('id')->first();
        }

        expect($lagged)->toBeTrue('the sale collection blocked on the salesperson account the receive holds')
            ->and($invoice)->not->toBeNull()
            ->and($invoice->status)->toBe('completed', 'THE SALE STANDS — the invoice is immutable (ADR-027)')
            ->and(CashTransaction::where('transaction_type', 'sale_collection')->where('reference_id', $invoice->id)->count())->toBe(0, 'the ledger momentarily lags the sale — no partial credit');

        // ── THE CLOSING SUBMIT (alt2) BLOCKS on the branch account ───────
        config(['database.default' => 'pgsql_alt2']);
        pc6Alt2()->statement("set lock_timeout to '".PC6_LOCK_TIMEOUT_MS."ms'");

        $closingBlocked = false;

        try {
            app(CashClosingService::class)->submit($branch, $supervisor->fresh(), now()->toDateString(), 1000);
        } catch (QueryException $e) {
            $closingBlocked = str_contains($e->getMessage(), '55P03');
        }

        config(['database.default' => 'pgsql']);

        expect($closingBlocked)->toBeTrue('the closing submit serialized on the branch account')
            ->and(CashClosing::count())->toBe(0);

        // ── THE EXPENSE APPROVE (default) BLOCKS on the branch account ───
        $expenseBlocked = false;

        try {
            app(ExpenseService::class)->approve($expense->fresh(), $admin);
        } catch (QueryException $e) {
            $expenseBlocked = str_contains($e->getMessage(), '55P03');
        }

        expect($expenseBlocked)->toBeTrue('the expense approve serialized on the branch account')
            ->and($expense->fresh()->status)->toBe('pending', 'the blocked approve rolled back whole')
            ->and(CashTransaction::where('transaction_type', 'expense')->count())->toBe(0);

        // ── THE RECEIVE COMMITS → every retry lands ──────────────────────
        $alt->commit();

        // The collection re-trigger (the manual path from ADR-027): the
        // invoice stands, the posting now succeeds.
        $result = app(SaleCollectionListener::class)->handle(new SaleCompleted($invoice->fresh()));

        expect($result->wasPosted())->toBeTrue()
            ->and((float) $salespersonAccount->fresh()->current_balance)->toBe(500.0, '1,000 − 1,000 handed over + 500 collected');

        // The closing: expected = 0 opening + 1,000 handover_in (the
        // collection is on the SALESPERSON account — never in the drawer).
        $closing = app(CashClosingService::class)->submit($branch, $supervisor->fresh(), now()->toDateString(), 1000);

        expect((float) $closing->expected_closing_cash)->toBe(1000.0, 'the committed handover_in is inside the window')
            ->and((float) $closing->discrepancy)->toBe(0.0);

        // The expense approve: the debit chains off the fresh drawer balance.
        [$approved, $debit] = app(ExpenseService::class)->approve($expense->fresh(), $admin);

        expect((float) $debit->balance_after)->toBe(800.0, '1,000 − 200 under the lock')
            ->and($approved->status)->toBe('approved');

        // ── ZERO DRIFT ───────────────────────────────────────────────────
        $legs = CashTransaction::where('reference_type', 'cash_handover')->where('reference_id', $handover->id)->orderBy('id')->get();

        expect($legs)->toHaveCount(2, 'exactly ONE pair of legs — never four')
            ->and($legs->pluck('amount')->map(fn ($a) => (float) $a)->all())->toBe([-1000.0, 1000.0])
            ->and((float) $salespersonAccount->fresh()->current_balance)->toBe(round(pc6LedgerSum($salespersonAccount->id), 2), 'the salesperson mirror == Σ ledger')
            ->and((float) $drawer->fresh()->current_balance)->toBe(round(pc6LedgerSum($drawer->id), 2), 'the branch mirror == Σ ledger')
            ->and((float) $drawer->fresh()->current_balance)->toBe(800.0)
            ->and(CashTransaction::where('transaction_type', 'sale_collection')->where('reference_id', $invoice->id)->count())->toBe(1, 'the collection posted exactly once')
            ->and(InventoryMovement::where('movement_type', '!=', 'sale')->count())->toBe(0, 'money-only: no movement beyond the sale');
    });
});
