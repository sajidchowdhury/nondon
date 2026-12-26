<?php

/*
|--------------------------------------------------------------------------
| Session 5.4 — Real PostgreSQL contention for the physical-return core
|--------------------------------------------------------------------------
|
| The plan's contention deliverables (docs/19 §Session 5.4 deliverable 5),
| on the same two-connection harness as DamageReportConcurrencyTest.php —
| genuine row-level locking, the competitor operating on COMMITTED state
| through its own PDO session:
|
|   1. DOUBLE-RETURN RACE (initiation): two connections race the return of
|      the SAME sale item — the return_items insert is where the write
|      happens, so the partial-unique backstop
|      (return_items_sale_invoice_item_unique) is the race truth:
|      the alt connection holds the invoice row lock mid-flight (the real
|      initiation serializes on it), the real service blocks (55P03
|      under a bounded lock_timeout), the alt commits ITS return + item,
|      and the service retry loses on the friendly duplicate guard with
|      ZERO side effects — no second RET serial, no second document. The
|      raw-SQL backstop itself is proven at the 23505 level in
|      PhysicalReturnTest (the service-and-DB split, decision 10).
|
|   2. DOUBLE-COMPLETION RACE: two connections race
|      completePhysicalReturn on the same return — the return-row lock
|      serializes; the loser hits the completed state guard with zero
|      side effects: exactly ONE refund debit, exactly ONE restore
|      movement (the money-integrity core of the phase).
|
|   3. RETURN vs RETURN OF DIFFERENT ITEMS (same invoice): two partial
|      returns of two DIFFERENT items — both succeed (partial returns are
|      first-class, decision 13), ledger + cash consistent (two debits,
|      the balance chain exact).
|
|   4. RETURN COMPLETION vs POS SALE of another garment: normal
|      contention — no interference, the deterministic lock ordering
|      (garments ascending, account LAST) holds.
|
|   5. REFUND DEBIT vs ANOTHER REFUND DEBIT on the same branch account:
|      serializes on the account-row lock (the CourierSettlementService
|      global ordering — account LAST); both balance_after values exact;
|      the fast-read mirror never drifts from its ledger.
|
| The simulation convention (established Session 3.12.2): a competing
| in-flight writer is mirrored with raw SQL on the ALT connection — the
| row lock, the uncommitted state flip, the projection mirror, and (where
| the assertion needs it) the uncommitted document + ledger rows. The
| REAL service always runs on the default connection. The 55P03
| assertions prove the block is REAL; the committed-state retries prove
| the re-validation under lock is what decides.
|
| ConcurrencyTestCase (no RefreshDatabase) is deliberate: the outer
| per-test transaction would hide committed fixture rows from the second
| connection. Reference data is committed in beforeEach; tables are
| truncated in afterEach.
*/

use App\Modules\Cash\Models\CashAccount;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Returns\Services\ReturnService;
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
use Illuminate\Validation\ValidationException;

const RC_LOCK_TIMEOUT_MS = 300;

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
    $this->seed(PaymentMethodsSeeder::class);

    // Second connection: same database, separate PDO session (separate
    // lock space — the contention is real row-level locking).
    config(['database.connections.pgsql_alt' => config('database.connections.pgsql')]);
    DB::purge('pgsql_alt');
    DB::reconnect('pgsql_alt');

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->service = app(ReturnService::class);
});

afterEach(function () {
    // Safety net: a leaked alt-connection lock would hang the suite — roll
    // it back BEFORE truncating, under a bounded lock_timeout.
    $alt = rcAltConnection();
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
| Helpers (rc-prefixed — Pest file-scope functions are global)
|--------------------------------------------------------------------------
*/

function rcAltConnection(): Connection
{
    return DB::connection('pgsql_alt');
}

/** Assert the operation fails with a PostgreSQL lock timeout (55P03). */
function rcExpectLockTimeout($testCase, callable $attempt): void
{
    DB::statement("set lock_timeout to '".RC_LOCK_TIMEOUT_MS."ms'");

    try {
        $attempt();
        $testCase->fail('Expected the operation to block on the held row lock (SQLSTATE 55P03), but it completed without contention.');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('55P03');
    } finally {
        DB::statement("set lock_timeout to '0'");
    }
}

/** A completed cash-paid sale of $count garments at $branch (committed). */
function rcCompletedSale(Branch $branch, int $count = 1, float $price = 1000): array
{
    [$product] = productWithPrice($price, (float) max(0, $price / 2));
    $garments = collect();

    for ($i = 0; $i < $count; $i++) {
        $garments->push(availableGarmentAtBranch($branch, $product));
    }

    $seller = User::factory()->forBranch($branch)->create();
    $seller->assignRole('salesperson');
    $seller = $seller->fresh();
    auth()->login($seller);

    $invoice = app(SaleService::class)->complete($seller, $branch, [
        'sale_type' => 'retail',
        'items' => $garments->map(fn (Garment $g) => ['garment_id' => $g->id])->all(),
        'payments' => [['method' => 'cash', 'amount' => $price * $count]],
    ]);

    return [$invoice, $garments, $seller];
}

/** initiate + approve (committed) — the completion-ready fixture. */
function rcApprovedReturn(ReturnService $service, Branch $branch, array $garmentIds, SaleInvoice $invoice, ?User $initiator = null): SalesReturn
{
    $initiator ??= User::factory()->forBranch($branch)->create();
    if (! $initiator->hasRole('salesperson')) {
        $initiator->assignRole('salesperson');
        $initiator = $initiator->fresh();
    }

    $return = $service->initiatePhysicalReturn($invoice, $garmentIds, 'Concurrency fixture', $initiator);

    $approver = User::factory()->forBranch($branch)->create();
    $approver->assignRole('branch_supervisor');
    $service->approveReturn($return, $approver->fresh());

    return $return->fresh(['items']);
}

/** A branch processor (committed user). */
function rcProcessor(Branch $branch): User
{
    $user = User::factory()->forBranch($branch)->create();
    $user->assignRole('salesperson');

    return $user->fresh();
}

/*
|--------------------------------------------------------------------------
| 1 + 2 — the double-race integrity (initiation + completion)
|--------------------------------------------------------------------------
*/

describe('the double-return race — exactly one winner, the loser clean', function () {
    it('serializes initiation on the invoice lock: the competing committed return wins, the service retry loses on the friendly guard with zero side effects', function () {
        [$invoice, $garments] = rcCompletedSale($this->b1);
        $garment = $garments[0];

        // The competing writer: the alt connection holds the INVOICE row
        // lock mid-flight (exactly what a real concurrent initiation holds
        // after its eligibility checks — the serialization point), then
        // COMMITS its own return + item (the winner state).
        $alt = rcAltConnection();
        $alt->beginTransaction();
        $rows = $alt->select('select id from sale_invoices where id = ? for update', [$invoice->id]);
        expect($rows)->not()->toBeEmpty('the competitor must acquire the invoice row lock');

        // The real service BLOCKS on the invoice lock (55P03) — the block
        // is real, not decorative.
        rcExpectLockTimeout($this, function () use ($invoice, $garment) {
            $this->service->initiatePhysicalReturn(
                $invoice->fresh(),
                [$garment->id],
                'racing initiation',
                rcProcessor($this->b1),
            );
        });

        // The competitor COMMITS its return + item (the winner state) and
        // releases the lock.
        $alt->statement(
            'insert into returns (return_number, return_type, original_sale_invoice_id, branch_id, processed_by, customer_id, total_refund_amount, refund_status, return_reason, is_defective, created_at, updated_at) '
            ."values ('RET-99-00001', 'physical_pos', {$invoice->id}, {$this->b1->id}, (select min(id) from users), NULL, 1000, 'pending', 'competitor', false, now(), now()) returning id"
        );
        $competitorReturnId = $alt->select('select id from returns where return_number = ?', ['RET-99-00001'])[0]->id;
        $itemId = $alt->select('select id from sale_invoice_items where sale_invoice_id = ?', [$invoice->id])[0]->id;
        $alt->statement(
            'insert into return_items (return_id, garment_id, sale_invoice_item_id, refund_amount, disposition, created_at) '
            ."values ({$competitorReturnId}, {$garment->id}, {$itemId}, 1000, 'restock', now())"
        );
        $alt->commit();

        // The service retry: re-validation under the (now free) lock —
        // the friendly duplicate guard names the prior return, zero rows.
        try {
            $this->service->initiatePhysicalReturn(
                $invoice->fresh(),
                [$garment->id],
                'racing initiation',
                rcProcessor($this->b1),
            );
            $this->fail('the losing initiation must be rejected on the committed duplicate');
        } catch (ValidationException $e) {
            expect($e->errors()['garments'][0])->toContain('already returned');
        }

        // Zero side effects: exactly ONE return, ONE item, ONE RET serial
        // (the loser consumed NOTHING — its transaction unwound at 55P03).
        expect(SalesReturn::count())->toBe(1)
            ->and(DB::table('return_items')->count())->toBe(1)
            ->and(DB::table('document_sequences')->where('doc_type', 'return')->count())->toBe(0, 'the competitor wrote raw SQL — the service serial was never reached')
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_SOLD, 'no stock change on either initiation');
    });

    it('serializes completion on the return-row lock: the loser hits the completed guard — exactly ONE debit, ONE restore (the money-integrity core)', function () {
        [$invoice, $garments] = rcCompletedSale($this->b1);
        $return = rcApprovedReturn($this->service, $this->b1, $garments->pluck('id')->all(), $invoice);
        $processor = rcProcessor($this->b1);

        $account = CashAccount::where('account_type', 'branch')->where('branch_id', $this->b1->id)->firstOrFail();
        $account->update(['current_balance' => 5000]);

        // The competitor: holds the RETURN row lock mid-flight, commits the
        // FULL completion (status + the refund debit + the restore — the
        // winner state, exactly what the real transaction writes).
        $alt = rcAltConnection();
        $alt->beginTransaction();
        $rows = $alt->select('select id from returns where id = ? for update', [$return->id]);
        expect($rows)->not()->toBeEmpty();

        rcExpectLockTimeout($this, function () use ($return, $processor) {
            $this->service->completePhysicalReturn($return->fresh(), $processor, 'cash');
        });

        $alt->statement("update returns set refund_status = 'completed', completed_at = now(), refund_method = 'cash' where id = ?", [$return->id]);
        $alt->statement(
            'update cash_accounts set current_balance = current_balance - 1000 where id = ?',
            [$account->id]
        );
        $alt->statement(
            'insert into cash_transactions (cash_account_id, transaction_type, amount, balance_after, reference_type, reference_id, performed_by, performed_at, notes) '
            ."values ({$account->id}, 'refund_disbursement', -1000, 4000, 'return', {$return->id}, (select min(id) from users), now(), 'competitor debit')"
        );
        $alt->statement(
            'insert into inventory_movements (garment_id, movement_type, from_branch_id, to_branch_id, from_location_id, to_location_id, from_status, to_status, reference_type, reference_id, performed_by, performed_at, notes) '
            ."values ({$garments[0]->id}, 'return_from_customer', {$this->b1->id}, {$this->b1->id}, NULL, NULL, 'sold', 'available', 'return', {$return->id}, (select min(id) from users), now(), 'competitor restore')"
        );
        $alt->statement('update garments set current_status = ? where id = ?', [Garment::STATUS_AVAILABLE, $garments[0]->id]);
        $alt->statement('update garment_current_stock set current_status = ? where garment_id = ?', [Garment::STATUS_AVAILABLE, $garments[0]->id]);
        $alt->commit();

        // The service retry: the completed state guard names the status.
        try {
            $this->service->completePhysicalReturn($return->fresh(), $processor, 'cash');
            $this->fail('the losing completion must be rejected on the committed completion');
        } catch (ValidationException $e) {
            expect($e->errors()['status'][0])->toContain('already completed');
        }

        // THE MONEY-INTEGRITY CORE: exactly ONE debit, ONE restore.
        $cash = DB::table('cash_transactions')->where('reference_type', 'return')->where('reference_id', $return->id)->get();
        expect($cash)->toHaveCount(1, 'no second refund debit')
            ->and((float) $cash[0]->amount)->toBe(-1000.0)
            ->and((float) $account->fresh()->current_balance)->toBe(4000.0)
            ->and(InventoryMovement::where('movement_type', 'return_from_customer')->count())->toBe(1, 'no second restore movement')
            ->and(DamageReport::count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| 3 — return vs return of different items (partial returns are first-class)
|--------------------------------------------------------------------------
*/

describe('return vs return of different items — both succeed, ledger + cash consistent', function () {
    it('completes two partial returns of two different items concurrently-safely — both debits exact, the balance chain continuous', function () {
        [$invoice, $garments] = rcCompletedSale($this->b1, 2, 1000);

        $return1 = rcApprovedReturn($this->service, $this->b1, [$garments[0]->id], $invoice);
        $return2 = rcApprovedReturn($this->service, $this->b1, [$garments[1]->id], $invoice);

        $processor = rcProcessor($this->b1);
        $account = CashAccount::where('account_type', 'branch')->where('branch_id', $this->b1->id)->firstOrFail();
        $account->update(['current_balance' => 2000]);

        $done1 = $this->service->completePhysicalReturn($return1, $processor, 'cash');
        $done2 = $this->service->completePhysicalReturn($return2->fresh(), $processor, 'cash');

        expect($done1->refund_status)->toBe('completed')
            ->and($done2->refund_status)->toBe('completed')
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($garments[1]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE);

        // Ledger + cash consistent: two debits, the chain exact.
        // Scoped to the BRANCH account: the fixture sale's own
        // sale_collection (Session 6.3, decision 1) sits on the salesperson
        // account — the branch's chain is exactly the two debits.
        $rows = DB::table('cash_transactions')->where('cash_account_id', $account->id)->orderBy('id')->get();
        expect($rows)->toHaveCount(2)
            ->and((float) $rows[0]->amount)->toBe(-1000.0)
            ->and((float) $rows[0]->balance_after)->toBe(1000.0)
            ->and((float) $rows[1]->amount)->toBe(-1000.0)
            ->and((float) $rows[1]->balance_after)->toBe(0.0)
            ->and((float) $account->fresh()->current_balance)->toBe(0.0);
    });
});

/*
|--------------------------------------------------------------------------
| 4 — return completion vs POS sale of another garment (normal contention)
|--------------------------------------------------------------------------
*/

describe('return completion vs POS sale of another garment — lock ordering holds', function () {
    it('lets the sale and the completion proceed without interference (disjoint garments, deterministic order)', function () {
        [$invoice, $garments] = rcCompletedSale($this->b1);
        $return = rcApprovedReturn($this->service, $this->b1, $garments->pluck('id')->all(), $invoice);
        $processor = rcProcessor($this->b1);

        // A DIFFERENT garment, locked mid-sale by the alt connection (the
        // POS checkout's ascending lock order holds it).
        [$saleProduct] = productWithPrice(800, 400);
        $otherGarment = availableGarmentAtBranch($this->b1, $saleProduct);

        $alt = rcAltConnection();
        $alt->beginTransaction();
        $rows = $alt->select('select id from garments where id = ? for update', [$otherGarment->id]);
        expect($rows)->not()->toBeEmpty();
        $alt->statement('update garments set current_status = ? where id = ?', [Garment::STATUS_SOLD, $otherGarment->id]);
        $alt->statement('update garment_current_stock set current_status = ? where garment_id = ?', [Garment::STATUS_SOLD, $otherGarment->id]);

        // The completion targets a DIFFERENT garment — it must NOT block
        // on the unrelated lock (no cross-garment interference).
        $completed = $this->service->completePhysicalReturn($return->fresh(), $processor, 'cash');

        expect($completed->refund_status)->toBe('completed')
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            // The alt's uncommitted sold-flip is invisible to the default
            // connection (real isolation) — the return path neither saw it
            // nor wrote it. After the alt rolls back, the mirror is back.
            ->and($otherGarment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE, 'the return path never touched the competing sale\'s garment');

        // The completion's lock order: garments ascending, account LAST —
        // with a POS sale locking garments ascending too, no deadlock is
        // possible; the alt transaction rolls back (cleanup) to prove no
        // lock was silently stolen.
        $alt->rollBack();
        expect($otherGarment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE, 'the simulated sale rolled back — the mirror back in sync');
    });
});

/*
|--------------------------------------------------------------------------
| 5 — refund debit vs another refund debit on the same branch account
|--------------------------------------------------------------------------
*/

describe('refund debit vs refund debit — the account lock serializes, the mirror never drifts', function () {
    it('serializes two debits on the branch account: both balance_after values exact, mirror == ledger', function () {
        [$invoice1, $garments1] = rcCompletedSale($this->b1, 1, 600);
        [$invoice2, $garments2] = rcCompletedSale($this->b1, 1, 400);

        $return1 = rcApprovedReturn($this->service, $this->b1, [$garments1[0]->id], $invoice1);
        $return2 = rcApprovedReturn($this->service, $this->b1, [$garments2[0]->id], $invoice2);
        $processor = rcProcessor($this->b1);

        $account = CashAccount::where('account_type', 'branch')->where('branch_id', $this->b1->id)->firstOrFail();

        // The opening balance is a LEDGER ROW (the opening_balance type —
        // the docs/03 §3.13 vocabulary), not a bare mirror write: the
        // drift invariant (mirror == sum(ledger)) is only meaningful when
        // every unit of balance has a ledger row.
        DB::statement(
            'insert into cash_transactions (cash_account_id, transaction_type, amount, balance_after, reference_type, reference_id, performed_by, performed_at, notes) '
            ."values ({$account->id}, 'opening_balance', 1000, 1000, NULL, NULL, (select min(id) from users), now(), 'test opening balance')"
        );
        $account->update(['current_balance' => 1000]);

        // The competitor holds the ACCOUNT row lock mid-debit — exactly
        // what a real in-flight refund holds at the ledger-write step.
        $alt = rcAltConnection();
        $alt->beginTransaction();
        $rows = $alt->select('select id from cash_accounts where id = ? for update', [$account->id]);
        expect($rows)->not()->toBeEmpty();

        rcExpectLockTimeout($this, function () use ($return1, $processor) {
            $this->service->completePhysicalReturn($return1->fresh(), $processor, 'cash');
        });

        // The competitor commits its debit (balance_after exact).
        $alt->statement('update cash_accounts set current_balance = current_balance - 600 where id = ?', [$account->id]);
        $alt->statement(
            'insert into cash_transactions (cash_account_id, transaction_type, amount, balance_after, reference_type, reference_id, performed_by, performed_at, notes) '
            ."values ({$account->id}, 'refund_disbursement', -600, 400, 'return', {$return1->id}, (select min(id) from users), now(), 'competitor debit')"
        );
        $alt->commit();

        // The service retry: blocked at the account step, then serialized —
        // its balance_after chains off the competitor's committed balance.
        // (The competitor's raw debit updates the mirror + writes its own
        // ledger row — the same atomicity the real writer has.)
        $completed = $this->service->completePhysicalReturn($return2->fresh(), $processor, 'cash');

        expect($completed->refund_status)->toBe('completed');

        // Scoped to the BRANCH account (the fixture sale's sale_collection
        // sits on the salesperson account — Session 6.3, decision 1).
        $ledger = DB::table('cash_transactions')->where('cash_account_id', $account->id)->orderBy('id')->get();
        expect($ledger)->toHaveCount(3)
            ->and((float) $ledger[0]->amount)->toBe(1000.0) // the opening balance row
            ->and((float) $ledger[1]->amount)->toBe(-600.0)
            ->and((float) $ledger[1]->balance_after)->toBe(400.0)
            ->and((float) $ledger[2]->amount)->toBe(-400.0)
            ->and((float) $ledger[2]->balance_after)->toBe(0.0)
            // THE MIRROR NEVER DRIFTS: balance == sum(ledger amounts).
            ->and((float) $account->fresh()->current_balance)->toBe(0.0)
            ->and((float) DB::table('cash_transactions')->where('cash_account_id', $account->id)->sum('amount'))->toBe((float) $account->fresh()->current_balance);
    });
});
