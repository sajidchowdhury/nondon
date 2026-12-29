<?php

/*
|--------------------------------------------------------------------------
| Session 6.1 — Cash & Expenses Data Model: Schema Conformance
|--------------------------------------------------------------------------
|
| Every schema acceptance criterion of docs/23 §Session 6.1 gets a named
| test, asserted against LIVE PostgreSQL (information_schema / pg_catalog
| — the sqlite-free native assertions the plan demands):
|
|  - cash_accounts WIDENING (migration 000094): user_id nullable FK
|    restrict, UNIQUE(account_type, user_id), the CHECK widened to all
|    THREE types ('online_channel','branch','salesperson') — plus the raw
|    23505/23514 backstop proofs (duplicate salesperson account
|    impossible; unknown type impossible; 'salesperson' now insertable);
|  - cash_handovers (000095): every docs/03 §3.10 column, the GENERATED
|    discrepancy_amount STORED (derived fact — direct writes structurally
|    impossible), the status CHECK, the FKs, the docs/24 §5.1 index, NO
|    DB-clock defaults (decision 16 — app-side stamping), and the pending
|    supervisor placeholder (NOT NULL per docs/03, documented in the
|    migration docblock);
|  - cash_closings (000096): columns, GENERATED discrepancy, status
|    CHECK, the UNIQUE(branch_id, closing_date) duplicate backstop proven
|    by raw 23505, the resolution-queue index, no DB defaults;
|  - expenses (000097): columns, status CHECK, the docs/03-named
|    idx_expenses_branch_date (BINDING) + the approval-queue index, no
|    DB defaults;
|  - supplier_payments (000098): columns, status CHECK, the amount <> 0
|    CHECK proven by raw 23514 (zero is meaningless; negative = credit
|    note), the three indexes INCLUDING the PARTIAL dup-check WHERE
|    clause, no DB defaults;
|  - ZERO BUSINESS BEHAVIOR: the migrations create NO accounts beyond
|    the Phase 4/5 seeders' (lazy provisioning — decision 8: no bulk
|    salesperson rows) and expense creation is ledger-inert (the money
|    event is 6.5 approval).
|
| Session 6.1 deliberately implements NO business flow: nothing here
| drives CashHandoverService (it does not exist yet — 6.2).
*/

use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Purchasing\Models\Supplier;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
});

/*
|--------------------------------------------------------------------------
| Helpers (file-local, csh-prefixed)
|--------------------------------------------------------------------------
*/

/** Column metadata from information_schema: name => stdclass row. */
function cshColumnsOf(string $table): array
{
    return collect(DB::select(
        'select column_name, data_type, character_maximum_length, is_nullable, column_default
         from information_schema.columns where table_name = ? and table_schema = ?',
        [$table, 'public']
    ))->keyBy('column_name')->all();
}

/** CHECK constraint definition (pg_get_constraintdef) by constraint name. */
function cshCheckConstraint(string $name, string $table): ?string
{
    $row = DB::selectOne(
        "select pg_get_constraintdef(oid) as def from pg_constraint
         where contype = 'c' and conname = ? and conrelid = ?::regclass",
        [$name, $table]
    );

    return $row?->def;
}

/** Index definition from pg_indexes by index name (null when absent). */
function cshIndexDef(string $name): ?string
{
    $row = DB::selectOne('select indexdef from pg_indexes where indexname = ?', [$name]);

    return $row?->indexdef;
}

/** A GENERATED ALWAYS ... STORED column attests on pg_attribute. */
function cshGeneratedColumn(string $table, string $column): bool
{
    return (bool) DB::selectOne(
        "select 1 from pg_attribute a join pg_class c on c.oid = a.attrelid
         where c.relname = ? and a.attname = ? and a.attgenerated = 's'",
        [$table, $column]
    );
}

/** Foreign keys on a table: conname => {ref, on_delete}. */
function cshForeignKeys(string $table): array
{
    return collect(DB::select(
        "select conname, confrelid::regclass as ref, confdeltype
         from pg_constraint where contype = 'f' and conrelid = ?::regclass",
        [$table]
    ))->keyBy('conname')->all();
}

/** A real user id (raw fixtures need an actor for the ledger FK). */
function cshActorId(): int
{
    return User::factory()->create()->id;
}

/** A physical (non-online) branch id. */
function cshPhysicalBranchId(): int
{
    return Branch::where('is_online_channel', false)->orderBy('id')->first()->id;
}

/*
|--------------------------------------------------------------------------
| cash_accounts widening (000094)
|--------------------------------------------------------------------------
*/

describe('cash_accounts widening — the salesperson surface', function () {
    it('adds nullable user_id with a restrict FK to users', function () {
        $columns = cshColumnsOf('cash_accounts');

        expect($columns)->toHaveKey('user_id')
            ->and($columns['user_id']->is_nullable)->toBe('YES')
            ->and($columns['user_id']->data_type)->toBe('bigint');

        $userFk = collect(cshForeignKeys('cash_accounts'))
            ->first(fn ($fk) => str_contains((string) $fk->ref, 'users'));

        expect($userFk)->not->toBeNull('the user_id FK exists')
            ->and($userFk->confdeltype)->toBe('r', 'restrictOnDelete per docs/23 §Session 6.1');
    });

    it('adds UNIQUE(account_type, user_id) — one salesperson account per user', function () {
        $index = cshIndexDef('cash_accounts_type_user_unique');

        expect($index)->not->toBeNull()
            ->and(str_contains($index, 'UNIQUE'))->toBeTrue()
            ->and($index)->toContain('account_type')
            ->and($index)->toContain('user_id');
    });

    it('widens the account_type CHECK to all three kinds (the 000093 drop+re-add pattern)', function () {
        $check = cshCheckConstraint('cash_accounts_type_check', 'cash_accounts');

        expect($check)->not->toBeNull()
            ->and($check)->toContain('online_channel')
            ->and($check)->toContain('branch')
            ->and($check)->toContain('salesperson');
    });

    it('accepts a salesperson account and rejects a duplicate (salesperson, user) pair via raw 23505', function () {
        $user = User::factory()->create();

        $account = CashAccount::create([
            'account_type' => CashAccount::TYPE_SALESPERSON,
            'user_id' => $user->id,
            'branch_id' => null,
            'current_balance' => 0,
            'is_active' => true,
        ]);

        expect($account->exists)->toBeTrue();

        // The 23505 backstop: a second account for the SAME user is
        // structurally impossible — even for a path that skips the
        // service's retry logic.
        $duplicate = fn () => DB::table('cash_accounts')->insert([
            'account_type' => 'salesperson',
            'user_id' => $user->id,
            'branch_id' => null,
            'current_balance' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        expect($duplicate)->toThrow(QueryException::class);
    });

    it('keeps PostgreSQL NULL semantics — multiple branch accounts coexist under the user unique', function () {
        // Two branch accounts (different branches, both user_id NULL) do
        // NOT collide on UNIQUE(account_type, user_id) — NULLs never
        // collide; the two uniques partition the table by account kind.
        $branchAccounts = CashAccount::where('account_type', 'branch')->get();

        expect($branchAccounts->count())->toBeGreaterThan(1)
            ->and($branchAccounts->every(fn ($a) => $a->user_id === null))->toBeTrue();
    });

    it('rejects an unknown account type (the widened CHECK is still a closed vocabulary)', function () {
        $bogus = fn () => DB::table('cash_accounts')->insert([
            'account_type' => 'owner_safe',
            'branch_id' => null,
            'user_id' => null,
            'current_balance' => 0,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        expect($bogus)->toThrow(QueryException::class);
    });

    it('seeds NOTHING beyond the Phase 4/5 accounts — lazy provisioning (decision 8)', function () {
        expect(CashAccount::where('account_type', 'salesperson')->count())->toBe(0, 'no bulk salesperson rows')
            ->and(CashAccount::where('account_type', 'branch')->count())
            ->toBe(Branch::where('is_online_channel', false)->where('is_active', true)->count())
            ->and(CashAccount::where('account_type', 'online_channel')->count())->toBe(1);
    });
});

/*
|--------------------------------------------------------------------------
| cash_handovers (000095)
|--------------------------------------------------------------------------
*/

describe('cash_handovers — the WF-13 document (docs/03 §3.10 EXACTLY)', function () {
    it('carries every docs/03 §3.10 column with the exact nullability', function () {
        $columns = cshColumnsOf('cash_handovers');

        foreach (['from_user_id', 'to_user_id', 'branch_id', 'salesperson_entered_amount', 'supervisor_entered_amount', 'status'] as $required) {
            expect($columns)->toHaveKey($required)
                ->and($columns[$required]->is_nullable, "{$required} NOT NULL per docs/03")->toBe('NO');
        }

        foreach (['salesperson_confirmed_at', 'supervisor_confirmed_at', 'resolution_notes', 'resolved_by', 'resolved_at', 'created_at', 'discrepancy_amount'] as $optional) {
            expect($columns)->toHaveKey($optional)
                ->and($columns[$optional]->is_nullable, "{$optional} nullable")->toBe('YES');
        }
    });

    it('derives discrepancy_amount as a GENERATED ALWAYS STORED column (salesperson - supervisor)', function () {
        expect(cshGeneratedColumn('cash_handovers', 'discrepancy_amount'))->toBeTrue();

        $user = User::factory()->create();

        $handover = CashHandover::create([
            'from_user_id' => $user->id,
            'to_user_id' => $user->id, // fixture only — the dual-confirmation rule is 6.2's service
            'branch_id' => cshPhysicalBranchId(),
            'salesperson_entered_amount' => 500,
            'supervisor_entered_amount' => 450,
            'status' => 'mismatched',
            'created_at' => now(),
        ]);

        expect((float) $handover->fresh()->discrepancy_amount)->toBe(50.0);
    });

    it('makes the generated column structurally unwritable (GENERATED ALWAYS)', function () {
        $user = User::factory()->create();

        $write = fn () => DB::table('cash_handovers')->insert([
            'from_user_id' => $user->id,
            'to_user_id' => $user->id,
            'branch_id' => cshPhysicalBranchId(),
            'salesperson_entered_amount' => 500,
            'supervisor_entered_amount' => 450,
            'discrepancy_amount' => 999, // nobody decides the discrepancy
            'status' => 'pending',
            'created_at' => now(),
        ]);

        expect($write)->toThrow(QueryException::class);
    });

    it('enforces the four-state status CHECK and carries the pending supervisor placeholder', function () {
        $check = cshCheckConstraint('cash_handovers_status_check', 'cash_handovers');

        expect($check)->toContain('pending')
            ->and($check)->toContain('matched')
            ->and($check)->toContain('mismatched')
            ->and($check)->toContain('resolved');

        // The documented pending placeholder (migration 000095 docblock):
        // supervisor_entered_amount = 0 satisfies docs/03's NOT NULL until
        // receive() writes the counted value (6.2).
        $user = User::factory()->create();

        $pending = CashHandover::create([
            'from_user_id' => $user->id,
            'to_user_id' => $user->id,
            'branch_id' => cshPhysicalBranchId(),
            'salesperson_entered_amount' => 500,
            'supervisor_entered_amount' => 0,
            'status' => 'pending',
            'created_at' => now(),
        ]);

        expect($pending->exists)->toBeTrue();

        $badStatus = fn () => DB::table('cash_handovers')->insert([
            'from_user_id' => $user->id,
            'to_user_id' => $user->id,
            'branch_id' => cshPhysicalBranchId(),
            'salesperson_entered_amount' => 500,
            'supervisor_entered_amount' => 0,
            'status' => 'approved', // not a handover state
            'created_at' => now(),
        ]);

        expect($badStatus)->toThrow(QueryException::class);
    });

    it('has the docs/24 §5.1 pending-queue index and NO DB-clock defaults (decision 16)', function () {
        $index = cshIndexDef('idx_cash_handovers_branch_status');

        expect($index)->not->toBeNull()
            ->and($index)->toContain('branch_id')
            ->and($index)->toContain('status')
            ->and($index)->toContain('created_at');

        expect(cshColumnsOf('cash_handovers')['created_at']->column_default)
            ->toBeNull('created_at is stamped APP-SIDE — the 5.9 lesson');
    });

    it('restrict-deletes its actors and branch', function () {
        $fks = cshForeignKeys('cash_handovers');

        expect(collect($fks)->first(fn ($fk) => str_contains((string) $fk->ref, 'branches'))->confdeltype)->toBe('r')
            ->and(collect($fks)->first(fn ($fk) => str_contains((string) $fk->ref, 'users'))->confdeltype)->toBe('r');
    });
});

/*
|--------------------------------------------------------------------------
| cash_closings (000096)
|--------------------------------------------------------------------------
*/

describe('cash_closings — the WF-14 document (docs/03 §3.10 EXACTLY)', function () {
    it('carries the docs/03 columns with the submitted default and status CHECK', function () {
        $columns = cshColumnsOf('cash_closings');

        foreach (['branch_id', 'closing_date', 'opening_cash', 'expected_closing_cash', 'counted_cash', 'status', 'submitted_by', 'submitted_at', 'investigated_by', 'resolution_notes', 'resolved_at'] as $required) {
            expect($columns)->toHaveKey($required);
        }

        expect(str_contains($columns['status']->column_default, 'submitted'))->toBeTrue("docs/03 DEFAULT 'submitted'")
            ->and(cshCheckConstraint('cash_closings_status_check', 'cash_closings'))
            ->toContain('submitted')->toContain('investigating')->toContain('resolved');

        expect($columns)->not->toHaveKey('created_at', 'docs/03 §3.10 defines NO created_at on closings');
    });

    it('derives discrepancy as GENERATED ALWAYS STORED (counted - expected)', function () {
        expect(cshGeneratedColumn('cash_closings', 'discrepancy'))->toBeTrue();

        $closingId = DB::table('cash_closings')->insertGetId([
            'branch_id' => cshPhysicalBranchId(),
            'closing_date' => now()->toDateString(),
            'opening_cash' => 100,
            'expected_closing_cash' => 900,
            'counted_cash' => 850,
            'status' => 'submitted',
            'submitted_by' => cshActorId(),
            'submitted_at' => now(),
        ]);

        expect((float) DB::table('cash_closings')->find($closingId)->discrepancy)->toBe(-50.0);
    });

    it('enforces UNIQUE(branch_id, closing_date) — the duplicate backstop, proven by raw 23505', function () {
        $index = cshIndexDef('cash_closings_branch_date_unique');

        expect($index)->not->toBeNull()->and(str_contains($index, 'UNIQUE'))->toBeTrue();

        $day = now()->toDateString();

        $row = [
            'branch_id' => cshPhysicalBranchId(),
            'closing_date' => $day,
            'opening_cash' => 0,
            'expected_closing_cash' => 100,
            'counted_cash' => 100,
            'status' => 'submitted',
            'submitted_by' => cshActorId(),
            'submitted_at' => now(),
        ];

        DB::table('cash_closings')->insert($row);

        // Nested DB::transaction = a SAVEPOINT: the failed statement rolls
        // back to the savepoint (the wrapper transaction stays healthy —
        // the ReturnDataModelTest backstop pattern), and the SQLSTATE is
        // asserted exactly.
        try {
            DB::transaction(fn () => DB::table('cash_closings')->insert($row));
            $this->fail('one closing per branch per day must be structurally impossible');
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('23505', 'unique_violation — the duplicate-closing backstop');
        }

        // A different branch, same day — fine.
        $otherBranch = Branch::where('is_online_channel', false)->where('id', '!=', $row['branch_id'])->first();

        if ($otherBranch !== null) {
            DB::table('cash_closings')->insert(array_replace($row, ['branch_id' => $otherBranch->id]));
            expect(DB::table('cash_closings')->where('closing_date', $day)->count())->toBe(2);
        }
    });

    it('has the resolution-queue index and NO DB-clock default on submitted_at (decision 16)', function () {
        $index = cshIndexDef('idx_cash_closings_status');

        expect($index)->not->toBeNull()
            ->and($index)->toContain('status')
            ->and($index)->toContain('submitted_at');

        expect(cshColumnsOf('cash_closings')['submitted_at']->column_default)->toBeNull('app-side stamping');
    });
});

/*
|--------------------------------------------------------------------------
| expenses (000097)
|--------------------------------------------------------------------------
*/

describe('expenses — the WF-22 document (docs/03 §3.14 EXACTLY)', function () {
    it('carries every docs/03 §3.14 column', function () {
        $columns = cshColumnsOf('expenses');

        foreach ([
            'expense_number', 'branch_id', 'category', 'amount', 'expense_date',
            'description', 'evidence_path', 'submitted_by', 'submitted_at',
            'approved_by', 'approved_at', 'rejected_by', 'rejected_at',
            'rejection_reason', 'status', 'created_at',
        ] as $required) {
            expect($columns)->toHaveKey($required);
        }

        expect($columns)->not->toHaveKey('updated_at', 'docs/03 §3.14 defines created_at only');
    });

    it('carries paid_from — the paying cash box (migration 000106): nullable, a closed two-word vocabulary', function () {
        expect(cshColumnsOf('expenses'))->toHaveKey('paid_from')
            ->and(cshColumnsOf('expenses')['paid_from']->is_nullable)->toBe('YES', 'NULL = a row from before the owner\'s decision — those were paid from the drawer')
            ->and(cshCheckConstraint('expenses_paid_from_check', 'expenses'))->toContain("'till'")->toContain("'drawer'");
    });

    it('enforces the three-state status CHECK with the docs/03 pending default', function () {
        expect(cshCheckConstraint('expenses_status_check', 'expenses'))
            ->toContain('pending')->toContain('approved')->toContain('rejected')
            ->and(cshColumnsOf('expenses')['status']->column_default)->toContain('pending');
    });

    it('carries the docs/03-named branch-date index (BINDING) and the approval-queue index', function () {
        expect(cshIndexDef('idx_expenses_branch_date'))->toContain('branch_id')->toContain('expense_date')
            ->and(cshIndexDef('idx_expenses_status'))->toContain('status')->toContain('submitted_at');
    });

    it('has unique expense_number and no DB-clock defaults (decision 16)', function () {
        $uniques = collect(DB::select(
            "select indexdef from pg_indexes where tablename = 'expenses' and indexdef like '%UNIQUE%'"
        ))->pluck('indexdef')->implode(' ');

        expect($uniques)->toContain('expense_number');

        expect(cshColumnsOf('expenses')['submitted_at']->column_default)->toBeNull()
            ->and(cshColumnsOf('expenses')['created_at']->column_default)->toBeNull();
    });

    it('is create-inert — an expense row writes NO ledger row (the money event is 6.5 approval)', function () {
        $user = User::factory()->create();

        Expense::create([
            'expense_number' => 'EXP-TEST-00001',
            'branch_id' => cshPhysicalBranchId(),
            'category' => 'Shop rent',
            'amount' => 1200,
            'expense_date' => now()->toDateString(),
            'status' => 'pending',
            'submitted_by' => $user->id,
            'submitted_at' => now(),
            'created_at' => now(),
        ]);

        expect(DB::table('cash_transactions')->count())->toBe(0, 'submission moves NO money');
    });
});

/*
|--------------------------------------------------------------------------
| supplier_payments (000098)
|--------------------------------------------------------------------------
*/

describe('supplier_payments — the WF-23 document (docs/03 §3.15 EXACTLY + the plan amount CHECK)', function () {
    it('carries every docs/03 §3.15 column', function () {
        $columns = cshColumnsOf('supplier_payments');

        foreach ([
            'payment_number', 'supplier_id', 'purchase_id', 'amount', 'payment_method',
            'reference_number', 'payment_date', 'recorded_by', 'confirmed_by',
            'confirmed_at', 'status', 'notes', 'created_at',
        ] as $required) {
            expect($columns)->toHaveKey($required);
        }

        expect($columns)->not->toHaveKey('updated_at', 'docs/03 §3.15 defines created_at only');
    });

    it('enforces the status CHECK and the amount <> 0 CHECK (zero meaningless, negative = credit note)', function () {
        expect(cshCheckConstraint('supplier_payments_status_check', 'supplier_payments'))
            ->toContain('draft')->toContain('confirmed')->toContain('reversed')
            ->and(cshCheckConstraint('supplier_payments_amount_check', 'supplier_payments'))
            ->toContain('amount');

        $supplierId = Supplier::factory()->create()->id;

        $base = [
            'payment_number' => 'SPAY-TEST-00001',
            'supplier_id' => $supplierId,
            'purchase_id' => null,
            'amount' => 750,
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
            'recorded_by' => cshActorId(),
            'status' => 'draft',
            'created_at' => now(),
        ];

        try {
            DB::transaction(fn () => DB::table('supplier_payments')->insert(array_replace($base, ['amount' => 0])));
            $this->fail('the amount <> 0 CHECK must fire app-independently');
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('23514', 'check_violation — zero is meaningless (decision 11)');
        }

        // Negative is LEGAL — the credit-note instrument (decision 11).
        DB::table('supplier_payments')->insert(array_replace($base, [
            'payment_number' => 'SPAY-TEST-00002',
            'amount' => -500,
        ]));

        expect((float) DB::table('supplier_payments')->where('payment_number', 'SPAY-TEST-00002')->value('amount'))->toBe(-500.0);
    });

    it('carries the three docs/24 §5.1 indexes INCLUDING the partial dup-check WHERE clause', function () {
        $history = cshIndexDef('idx_supplier_payments_supplier_date');
        $status = cshIndexDef('idx_supplier_payments_status');
        $partial = cshIndexDef('idx_supplier_payments_dup_check');

        expect($history)->toContain('supplier_id')->toContain('payment_date')
            ->and($status)->toContain('status')
            ->and($partial)->not->toBeNull('the partial duplicate-detection index exists')
            ->and($partial)->toContain('supplier_id')->toContain('amount')->toContain('payment_date')
            ->and(str_contains($partial, 'WHERE'))->toBeTrue('partial index — confirmed payments only')
            ->and($partial)->toContain('confirmed');
    });

    it('has no DB-clock defaults (decision 16)', function () {
        expect(cshColumnsOf('supplier_payments')['confirmed_at']->column_default)->toBeNull()
            ->and(cshColumnsOf('supplier_payments')['created_at']->column_default)->toBeNull();
    });
});
