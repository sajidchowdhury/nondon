<?php

/*

|--------------------------------------------------------------------------
| Session 6.6 — SupplierPaymentService: REAL PostgreSQL contention
|--------------------------------------------------------------------------
|
| The supplier's outstanding balance has TWO writers (the receiving accrual
| and the payment confirm/reverse) — they must serialize on the SUPPLIER row
| lock, and a payment must settle exactly once. Three races on the
| two-connection harness (ConcurrencyTestCase deliberately has NO
| RefreshDatabase, so committed fixture rows are visible to both PDO sessions):
|
|   A. Two confirms of ONE payment: the in-flight confirm (alt connection:
|      the payment row + the supplier row + the Main account locked, the
|      debit + the settlement uncommitted) blocks the competitor (55P03) on
|      the payment row; after it commits, the retry is refused by the state
|      guard — exactly ONE debit, ONE settlement.
|
|   B. Confirm vs the receiving accrual on ONE supplier: the in-flight REAL
|      receiveGoods (alt connection: garments + receipt + the SUPPLIER row
|      locked, the accrual uncommitted) blocks the confirm's supplier lock
|      (55P03) — the confirm rolls back whole (draft, no debit); after the
|      receive commits, the retry settles against the FRESH outstanding:
|      accrued − paid, exact; the Main mirror never drifts.
|
|   C. Confirm vs reversal of one confirmed payment: the in-flight reversal
|      (alt connection: the payment row locked, the counter-row +
|      the restore uncommitted) blocks the competing confirm (55P03); after
|      it commits, the retry is refused by the state guard (the payment is
|      now `reversed` — terminal) and the ledger holds exactly the original
|      debit + ONE counter-row.
|
| Helpers are spmc-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Catalog\Models\Product;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Purchasing\Exceptions\SupplierPaymentException;
use App\Modules\Purchasing\Models\Purchase;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Services\PurchasingService;
use App\Modules\Purchasing\Services\ReceivingService;
use App\Modules\Purchasing\Services\SupplierPaymentService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const SPMC_LOCK_TIMEOUT_MS = 300;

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
    $alt = spmcAltConnection();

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

function spmcAltConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

/** A committed admin — the payment flow's only actor. */
function spmcAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('main_branch_admin');

    return $user->fresh();
}

/** A committed receiving clerk (any user who may receive at Main). */
function spmcReceiver(): User
{
    $user = User::factory()->create();
    $user->assignRole('main_branch_admin');

    return $user->fresh();
}

function spmcMainAccount(): CashAccount
{
    return CashAccount::where('account_type', CashAccount::TYPE_BRANCH)
        ->where('branch_id', Branch::where('type', 'main')->firstOrFail()->id)
        ->firstOrFail();
}

/** The app-side ledger sum for an account — the mirror's truth source. */
function spmcLedgerSum(int $accountId): float
{
    return (float) CashTransaction::where('cash_account_id', $accountId)->sum('amount');
}

/**
 * A committed confirmed purchase for a fresh supplier (nothing received yet).
 *
 * @return array{0: Supplier, 1: Purchase}
 */
function spmcSupplierWithPurchase(float $unitCost, int $qty): array
{
    $admin = spmcAdmin();
    auth()->login($admin);

    $supplier = Supplier::factory()->create();
    $product = Product::factory()->create();

    $purchase = app(PurchasingService::class)->createPurchase([
        'supplier_id' => $supplier->id,
        'fiscal_year_id' => FiscalYear::active()->first()->id,
        'purchase_date' => now()->toDateString(),
        'items' => [['product_id' => $product->id, 'ordered_quantity' => $qty, 'unit_cost' => $unitCost]],
    ]);
    app(PurchasingService::class)->confirmPurchase($purchase);

    auth()->logout();

    return [$supplier->fresh(), $purchase->fresh('items')];
}

/** A committed DRAFT payment through the REAL service. */
function spmcDraft(SupplierPaymentService $service, User $admin, Supplier $supplier, float $amount): SupplierPayment
{
    return $service->record($admin, $supplier, null, $amount, 'cash', now()->toDateString())['payment'];
}

/*
|--------------------------------------------------------------------------
| A. Two confirms of ONE payment
|--------------------------------------------------------------------------
*/

describe('race A — two confirms of ONE payment serialize on the payment row lock', function () {
    it('blocks the competitor mid-flight (55P03); the loser observes the winner — exactly ONE debit and ONE settlement', function () {
        $service = app(SupplierPaymentService::class);
        [$supplier, $purchase] = spmcSupplierWithPurchase(250, 20);

        auth()->login(spmcReceiver());
        app(ReceivingService::class)->receiveGoods($purchase, [$purchase->items->first()->id => 20], auth()->user());
        auth()->logout();

        $payment = spmcDraft($service, spmcAdmin(), $supplier, 2000);
        $admin = spmcAdmin();
        $main = spmcMainAccount();

        expect((float) $supplier->fresh()->outstanding_balance)->toBe(5000.0);

        $alt = spmcAltConnection();

        // The in-flight confirm on the alt connection — the REAL service:
        // payment row + supplier row + Main account locked, the debit +
        // the settlement uncommitted.
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".SPMC_LOCK_TIMEOUT_MS."ms'");
        config(['database.default' => 'pgsql_alt']);

        $inFlight = $service->confirm($payment->fresh(), $admin);

        config(['database.default' => 'pgsql']);

        expect($inFlight['outstanding_after'])->toBe(3000.0);

        // The competing confirm on the DEFAULT connection BLOCKS on the
        // payment row lock (55P03, bounded).
        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".SPMC_LOCK_TIMEOUT_MS."ms'");
            $service->confirm($payment->fresh(), $admin);
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03');
        }

        expect($blocked)->toBeTrue('the in-flight confirm genuinely serialized the competitor (55P03)');

        $alt->commit();

        // The retry loses on the STATE GUARD — exactly-one-winner.
        try {
            $service->confirm($payment->fresh(), $admin);
            $this->fail('the losing confirm must be refused by the state guard');
        } catch (SupplierPaymentException $e) {
            expect($e->getMessage())->toContain('already confirmed');
        }

        expect(CashTransaction::where('reference_type', 'supplier_payment')->count())->toBe(1, 'exactly ONE debit')
            ->and((float) $supplier->fresh()->outstanding_balance)->toBe(3000.0, 'settled ONCE')
            ->and((float) $main->fresh()->current_balance)->toBe(-2000.0)
            ->and((float) $main->fresh()->current_balance)->toBe(spmcLedgerSum($main->id), 'the mirror never drifts')
            ->and(AuditLog::where('action', 'supplier.payment.confirm')->count())->toBe(1);
    });
});

/*
|--------------------------------------------------------------------------
| B. Confirm vs the receiving accrual on ONE supplier
|--------------------------------------------------------------------------
*/

describe('race B — the confirm serializes with the receiving accrual on the SUPPLIER row lock', function () {
    it('blocks the confirm (55P03) and rolls it back whole; after the receive commits the retry settles the FRESH outstanding exactly', function () {
        $service = app(SupplierPaymentService::class);
        [$supplier, $purchase] = spmcSupplierWithPurchase(250, 20);
        $admin = spmcAdmin();

        // The supplier is already owed 2,500 from an earlier receive, so the
        // payment (1,500) is a legitimate partial settlement.
        auth()->login(spmcReceiver());
        app(ReceivingService::class)->receiveGoods($purchase, [$purchase->items->first()->id => 10], auth()->user());
        auth()->logout();

        $purchase = $purchase->fresh('items');
        $payment = spmcDraft($service, $admin, $supplier, 1500);

        expect((float) $supplier->fresh()->outstanding_balance)->toBe(2500.0);

        $alt = spmcAltConnection();

        // The in-flight receive on the alt connection — the REAL
        // receiveGoods: garments + receipt + the SUPPLIER row locked, the
        // accrual (+2,500) uncommitted.
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".SPMC_LOCK_TIMEOUT_MS."ms'");
        config(['database.default' => 'pgsql_alt']);

        auth()->login(spmcAdmin());
        app(ReceivingService::class)->receiveGoods($purchase, [$purchase->items->first()->id => 10], auth()->user());
        auth()->logout();

        config(['database.default' => 'pgsql']);

        // The confirm on the DEFAULT connection: the payment row locks clean,
        // then the SUPPLIER row BLOCKS on the in-flight receive (55P03).
        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".SPMC_LOCK_TIMEOUT_MS."ms'");
            $service->confirm($payment->fresh(), $admin);
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03');
        }

        expect($blocked)->toBeTrue('the confirm serialized on the supplier row lock the accrual holds')
            ->and($payment->fresh()->status)->toBe(SupplierPayment::STATUS_DRAFT, 'the blocked confirm rolled back whole')
            ->and(CashTransaction::where('transaction_type', CashTransaction::TYPE_SUPPLIER_PAYMENT)->count())->toBe(0, 'no partial debit');

        $alt->commit();

        // The retry settles against the FRESH outstanding: 2,500 + 2,500 − 1,500.
        $result = $service->confirm($payment->fresh(), $admin);

        expect($result['outstanding_after'])->toBe(3500.0, 'accrued 5,000 − paid 1,500 — exact under the supplier lock')
            ->and((float) $supplier->fresh()->outstanding_balance)->toBe(3500.0)
            ->and($purchase->fresh()->accruedCost())->toBe(5000.0)
            ->and(CashTransaction::where('transaction_type', CashTransaction::TYPE_SUPPLIER_PAYMENT)->count())->toBe(1);
    });
});

/*
|--------------------------------------------------------------------------
| C. Confirm vs reversal of one confirmed payment
|--------------------------------------------------------------------------
*/

describe('race C — confirm vs reversal of ONE confirmed payment: the state-guard loser refuses', function () {
    it('blocks the competing confirm on the payment row (55P03); after the reversal commits the retry is refused — the ledger holds the debit + ONE counter-row', function () {
        $service = app(SupplierPaymentService::class);
        [$supplier, $purchase] = spmcSupplierWithPurchase(250, 20);

        auth()->login(spmcReceiver());
        app(ReceivingService::class)->receiveGoods($purchase, [$purchase->items->first()->id => 20], auth()->user());
        auth()->logout();

        $admin = spmcAdmin();
        $payment = spmcDraft($service, $admin, $supplier, 2000);
        $service->confirm($payment->fresh(), $admin);

        expect($payment->fresh()->status)->toBe(SupplierPayment::STATUS_CONFIRMED);

        $alt = spmcAltConnection();

        // The in-flight reversal on the alt connection — the REAL service:
        // the payment row + the supplier + the Main account locked, the
        // counter-row + the restore uncommitted.
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".SPMC_LOCK_TIMEOUT_MS."ms'");
        config(['database.default' => 'pgsql_alt']);

        $inFlight = $service->reverse($payment->fresh(), $admin, 'the fixture reversal');

        config(['database.default' => 'pgsql']);

        expect($inFlight['outstanding_after'])->toBe(5000.0);

        // The competing confirm on the DEFAULT connection BLOCKS on the
        // payment row lock (55P03, bounded).
        $blocked = false;

        try {
            DB::statement("set lock_timeout to '".SPMC_LOCK_TIMEOUT_MS."ms'");
            $service->confirm($payment->fresh(), $admin);
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '55P03');
        }

        expect($blocked)->toBeTrue('the in-flight reversal genuinely serialized the competitor (55P03)');

        $alt->commit();

        try {
            $service->confirm($payment->fresh(), $admin);
            $this->fail('confirming a reversed payment must be refused');
        } catch (SupplierPaymentException $e) {
            expect($e->getMessage())->toContain('already reversed');
        }

        $rows = CashTransaction::where('reference_type', 'supplier_payment')->orderBy('id')->get();

        expect($rows)->toHaveCount(2, 'the original debit + ONE counter-row — never a third')
            ->and($rows->pluck('amount')->map(fn ($a) => (float) $a)->all())->toBe([-2000.0, 2000.0])
            ->and($payment->fresh()->status)->toBe(SupplierPayment::STATUS_REVERSED)
            ->and((float) $supplier->fresh()->outstanding_balance)->toBe(5000.0);
    });
});
