<?php

/*

|--------------------------------------------------------------------------
| Session 6.3 — SaleCollectionListener: REAL PostgreSQL contention
|--------------------------------------------------------------------------
|
| The listener is a LEDGER WRITER — two races on the two-connection harness
| (the CashHandoverConcurrencyTest pattern — ConcurrencyTestCase deliberately
| has NO RefreshDatabase, so committed fixture rows are visible to both PDO
| sessions):
|
|   A. Double dispatch — two concurrent handlings of ONE invoice: the
|      in-flight REAL listener (alt connection) holds the INVOICE row lock
|      with its credit + mirror uncommitted; the competing handling BLOCKS
|      on that lock (55P03); after it commits, the retry's re-record guard
|      finds the rows and posts NOTHING — exactly the invoice's cash legs,
|      never doubled (idempotent per invoice under REAL contention).
|
|   B. The REAL listener vs a handover receive on the SAME salesperson
|      account — the in-flight collection (alt connection: the account row
|      locked, the credit + mirror uncommitted) blocks the receive (55P03)
|      after its document-row lock; after it commits, the receive's custody
|      re-validation reads the FRESH balance (the collection's credit
|      included) and completes exactly — the mirror never drifts from the
|      ledger on either account.
|
| Helpers are sclc-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Cash\Listeners\SaleCollectionListener;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashHandoverService;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Identity\Models\User;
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
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

const SCLC_LOCK_TIMEOUT_MS = 300;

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
});

afterEach(function () {
    $alt = sclcAltConnection();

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

function sclcAltConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

function sclcBranch(): Branch
{
    return Branch::where('code', 'B1')->firstOrFail();
}

/** The app-side ledger sum for an account — the mirror's truth source. */
function sclcLedgerSum(int $accountId): float
{
    return (float) CashTransaction::where('cash_account_id', $accountId)->sum('amount');
}

/** The sale_collection rows of one invoice. */
function sclcRows(int $invoiceId)
{
    return CashTransaction::query()
        ->where('transaction_type', CashTransaction::TYPE_SALE_COLLECTION)
        ->where('reference_id', $invoiceId)
        ->orderBy('id')
        ->get();
}

/**
 * A COMMITTED completed sale with ONE cash payment by the given seller (a
 * fresh salesperson when null), with SaleCompleted faked for the sale —
 * the listener does NOT run inside the sale; the race drives it explicitly.
 *
 * @return array{0: SaleInvoice, 1: User}
 */
function sclcCashSale(float $cash, ?User $seller = null): array
{
    $branch = sclcBranch();

    if ($seller === null) {
        $seller = User::factory()->forBranch($branch)->create();
        $seller->assignRole('salesperson');
        $seller->fresh();
    }

    [$product] = productWithPrice($cash, $cash / 2);
    $garment = availableGarmentAtBranch($branch, $product);

    Event::fake([SaleCompleted::class]);

    $invoice = app(SaleService::class)->complete($seller->fresh(), $branch, [
        'sale_type' => 'retail',
        'items' => [['garment_id' => $garment->id, 'discount' => 0]],
        'payments' => [['method' => 'cash', 'amount' => $cash]],
    ]);

    return [$invoice->fresh(), $seller->fresh()];
}

/*
|--------------------------------------------------------------------------
| A. Double dispatch — two handlings of ONE invoice
|--------------------------------------------------------------------------
*/

describe('race A — two concurrent handlings of ONE invoice serialize on the invoice row lock', function () {
    it('blocks the competitor mid-flight (55P03); after the winner commits the retry posts NOTHING — exactly the cash legs, never doubled', function () {
        $listener = app(SaleCollectionListener::class);
        $ledger = app(CashLedgerService::class);
        [$invoice, $seller] = sclcCashSale(1000);

        $account = DB::transaction(fn () => $ledger->resolveSalespersonAccount($seller));

        $alt = sclcAltConnection();

        // The in-flight handling on the alt connection — the REAL
        // listener: the invoice row lock + the credit + the mirror,
        // uncommitted inside the alt transaction.
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".SCLC_LOCK_TIMEOUT_MS."ms'");
        config(['database.default' => 'pgsql_alt']);

        $inFlight = $listener->handle(new SaleCompleted($invoice));

        config(['database.default' => 'pgsql']);

        expect($inFlight->wasPosted())->toBeTrue()
            ->and($inFlight->postedTotal())->toBe(1000.0);

        // The competing handling on the DEFAULT connection genuinely BLOCKS
        // on the invoice row lock — the bounded lock_timeout converts the
        // wait into the 55P03 serialization failure (proof of lock-held).
        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".SCLC_LOCK_TIMEOUT_MS."ms'");
            $listener->handle(new SaleCompleted($invoice->fresh()));
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03');
        }

        expect($blocked)->toBeTrue('the in-flight handling genuinely serialized the competitor (55P03)');

        // The alt transaction (the winner) commits.
        $alt->commit();

        // The retry loses on the RE-RECORD GUARD — exactly the cash legs.
        $retry = $listener->handle(new SaleCompleted($invoice->fresh()));

        $rows = sclcRows($invoice->id);

        expect($retry->status)->toBe('already_recorded')
            ->and($retry->rows)->toBe([])
            ->and($rows)->toHaveCount(1, 'exactly one credit — never doubled')
            ->and((float) $rows->first()->amount)->toBe(1000.0)
            ->and((float) $account->fresh()->current_balance)->toBe(1000.0)
            ->and((float) $account->fresh()->current_balance)->toBe(sclcLedgerSum($account->id), 'the mirror never drifts from the ledger');
    });
});

/*
|--------------------------------------------------------------------------
| B. The REAL listener vs a handover receive on the SAME account
|--------------------------------------------------------------------------
*/

describe('race B — the REAL collection listener serializes with a handover receive on the SAME salesperson account', function () {
    it('blocks the receive on the account row lock (55P03), then the receive completes against the FRESH balance — mirrors never drift', function () {
        $listener = app(SaleCollectionListener::class);
        $handovers = app(CashHandoverService::class);
        $ledger = app(CashLedgerService::class);
        $branch = sclcBranch();

        // A funded drawer (400 opening) with a PENDING handover of 300
        // against it — initiate is a claim, no money moves.
        $seller = User::factory()->forBranch($branch)->create();
        $seller->assignRole('salesperson');
        $seller->fresh();

        $account = DB::transaction(fn () => $ledger->resolveSalespersonAccount($seller));

        DB::transaction(fn () => $ledger->post($account, CashTransaction::TYPE_OPENING_BALANCE, 400, null, null, $seller, 'race fixture'));
        $account->refresh();

        $receiver = User::factory()->forBranch($branch)->create();
        $handover = $handovers->initiate($seller->fresh(), $receiver->fresh(), 300);
        $branchAccount = CashAccount::where('account_type', CashAccount::TYPE_BRANCH)->where('branch_id', $branch->id)->firstOrFail();

        // A cash sale by the SAME seller (+200) — SaleCompleted was faked for
        // the sale, so its collection is what the race centres on: posted by
        // the REAL listener on the alt connection, uncommitted, holding the
        // salesperson-account row lock.
        [$secondInvoice] = sclcCashSale(200, $seller);

        $alt = sclcAltConnection();
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".SCLC_LOCK_TIMEOUT_MS."ms'");
        config(['database.default' => 'pgsql_alt']);

        $inFlight = $listener->handle(new SaleCompleted($secondInvoice));

        config(['database.default' => 'pgsql']);

        expect($inFlight->postedTotal())->toBe(200.0);

        // The receive on the DEFAULT connection: the handover document row
        // locks clean, then the ACCOUNTS lock — it BLOCKS on the salesperson
        // account (55P03, bounded).
        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".SCLC_LOCK_TIMEOUT_MS."ms'");
            $handovers->receive($handover->fresh(), $receiver->fresh(), 300);
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03');
        }

        expect($blocked)->toBeTrue('the receive serialized on the account row lock the REAL listener holds');

        $alt->commit();

        // The retry re-validates the custody rule under the lock against
        // the FRESH balance (400 + 200 = 600 ≥ 300) and completes exactly.
        [, $outLeg, $inLeg] = $handovers->receive($handover->fresh(), $receiver->fresh(), 300);

        expect((float) $outLeg->balance_after)->toBe(300.0, '600 fresh − 300 moved — computed UNDER the lock')
            ->and((float) $inLeg->balance_after)->toBe(300.0)
            ->and((float) $account->fresh()->current_balance)->toBe(300.0)
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(300.0)
            ->and((float) $account->fresh()->current_balance)->toBe(sclcLedgerSum($account->id), 'the salesperson mirror never drifts from the ledger')
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(sclcLedgerSum($branchAccount->id), 'the branch mirror never drifts from the ledger');
    });
});
