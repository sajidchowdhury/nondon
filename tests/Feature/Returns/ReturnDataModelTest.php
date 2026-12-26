<?php

/*
|--------------------------------------------------------------------------
| Session 5.1 — Returns Data Model, Numbering & Policy Surface
|--------------------------------------------------------------------------
|
| Every acceptance criterion of docs/19 §Session 5.1 gets a named test:
|
|  - SCHEMA CONFORMANCE: every docs/03 §3.9 column, CHECK enum, FK, index
|    name, and the two partial-unique WHERE clauses asserted against LIVE
|    PostgreSQL (information_schema / pg_catalog), plus the three
|    documented extensions (replacement link, completed_at, returned_at);
|  - RET-YY-NNNNN numbering: advisory offset 9000005, DOC_TYPE 'return',
|    sequential within FY, closed FY rejected (the two-connection
|    no-duplicate proof lives in tests/Concurrency/
|    ReturnNumberConcurrencyTest.php — the 4.1/4.8 split, because
|    RefreshDatabase's outer transaction hides committed fixtures from a
|    second connection);
|  - ZERO BUSINESS BEHAVIOR: creating documents registers NOTHING in
|    inventory_movements, garment_current_stock, or cash_transactions
|    (the create-is-inert contract, the 4.1 precedent);
|  - PERMISSION GRANTS in the seeder: salesperson holds return.initiate;
|    the damage tokens exist with the §3.5 grants; main_branch_admin
|    holds Permission::all();
|  - MODEL behavior: status helpers, HasBranchScope branch scoping,
|    limit-aware canBeApprovedBy, audit prefix/category wiring;
|  - ROUTES: the minimal test surface — 403 matrix + the explicit 5.4
|    stub contract (503, nothing created);
|  - EVENTS: payload shapes; the dispatch-AFTER-commit contract asserted
|    with a rolled-back transaction (ADR-021).
|
| Session 5.1 deliberately implements NO business flow: nothing here
| drives ReturnService (it does not exist yet — 5.4). The duplicate-
| return BACKSTOP tests write raw SQL to prove the indexes, not a
| service.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Catalog\Models\Product;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Purchasing\Models\SystemSetting;
use App\Modules\Returns\Events\ReturnCompleted;
use App\Modules\Returns\Events\ReturnInitiated;
use App\Modules\Returns\Events\ReturnRejected;
use App\Modules\Returns\Models\ReturnItem;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Returns\Services\ReturnNumberService;
use App\Modules\Sales\Models\SaleInvoice;
use App\Modules\Sales\Services\SaleService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->fiscalYear = FiscalYear::active()->first();
});

/*
|--------------------------------------------------------------------------
| Helpers (file-local, ret-prefixed to avoid cross-file collisions)
|--------------------------------------------------------------------------
*/

/**
 * Create a minimal valid physical return document — the 5.1 data-model
 * fixture. The number is generated through the REAL service (inside a
 * transaction, as the future caller will); everything else is a plain
 * Eloquent create. No stock, no cash, no movements — by design (the
 * create-is-inert contract below proves it).
 */
function createPhysicalReturn(Branch $branch, ?User $processor = null, array $overrides = []): SalesReturn
{
    $processor ??= salesperson($branch);
    $number = DB::transaction(
        fn () => app(ReturnNumberService::class)->generateNextReturnNumber(FiscalYear::active()->first())
    );

    return SalesReturn::create(array_merge([
        'return_number' => $number,
        'return_type' => SalesReturn::TYPE_PHYSICAL_POS,
        'branch_id' => $branch->id,
        'processed_by' => $processor->id,
        'total_refund_amount' => 1500.00,
        'refund_status' => SalesReturn::REFUND_STATUS_PENDING, // the machine's start state (decision 11) — set explicitly, not by DB default
        'return_reason' => 'Changed her mind',
    ], $overrides));
}

/** Append one return item row (raw model create — no service exists yet). */
function createReturnItem(SalesReturn $return, Garment $garment, array $overrides = []): ReturnItem
{
    return ReturnItem::create(array_merge([
        'return_id' => $return->id,
        'garment_id' => $garment->id,
        'refund_amount' => 1500.00,
        'disposition' => ReturnItem::DISPOSITION_RESTOCK,
    ], $overrides));
}

/** Column metadata from information_schema: name => stdclass row. */
function retColumnsOf(string $table): array
{
    return collect(DB::select(
        'select column_name, data_type, character_maximum_length, is_nullable, column_default
         from information_schema.columns where table_name = ? and table_schema = ?',
        [$table, 'public']
    ))->keyBy('column_name')->all();
}

/** CHECK constraint definition (pg_get_constraintdef) by constraint name. */
function retCheckConstraint(string $name, string $table): ?string
{
    $row = DB::selectOne(
        "select pg_get_constraintdef(oid) as def from pg_constraint
         where contype = 'c' and conname = ? and conrelid = ?::regclass",
        [$name, $table]
    );

    return $row?->def;
}

/** Index definition from pg_indexes by index name (null when absent). */
function retIndexDef(string $name): ?string
{
    $row = DB::selectOne('select indexdef from pg_indexes where indexname = ?', [$name]);

    return $row?->indexdef;
}

/** Foreign keys on a table: conname => {ref, on_delete}. */
function retForeignKeys(string $table): array
{
    return collect(DB::select(
        "select conname, confrelid::regclass as ref, confdeltype
         from pg_constraint where contype = 'f' and conrelid = ?::regclass",
        [$table]
    ))->keyBy('conname')->all();
}

/** The counts the create-is-inert contract guards. */
function retInertSnapshot(): array
{
    return [
        'movements' => InventoryMovement::count(),
        'projection_rows' => GarmentCurrentStock::count(),
        'projection_status_rows' => GarmentCurrentStock::where('current_status', '!=', Garment::STATUS_AVAILABLE)->count(),
        'cash' => DB::table('cash_transactions')->count(),
        'transfers' => DB::table('transfer_requests')->count(),
    ];
}

/*
|--------------------------------------------------------------------------
| Schema conformance — docs/03 §3.9 + documented extensions (live PostgreSQL)
|--------------------------------------------------------------------------
*/

describe('schema conformance — returns table', function () {
    it('has every docs/03 §3.9 column with the documented type and nullability, plus the three extensions', function () {
        $cols = retColumnsOf('returns');

        // docs/03 §3.9 columns
        expect($cols)->toHaveKeys([
            'id', 'return_number', 'return_type', 'original_sale_invoice_id',
            'original_online_order_id', 'branch_id', 'processed_by', 'customer_id',
            'total_refund_amount', 'refund_method', 'refund_status', 'approved_by',
            'approved_at', 'return_reason', 'is_defective', 'created_at', 'updated_at',
        ]);

        expect($cols['return_number']->data_type)->toBe('character varying')
            ->and($cols['return_number']->character_maximum_length)->toBe(50)
            ->and($cols['return_type']->data_type)->toBe('character varying')
            ->and($cols['return_type']->character_maximum_length)->toBe(20)
            ->and($cols['return_type']->is_nullable)->toBe('NO')
            ->and($cols['original_sale_invoice_id']->data_type)->toBe('bigint')
            ->and($cols['original_sale_invoice_id']->is_nullable)->toBe('YES')
            ->and($cols['original_online_order_id']->data_type)->toBe('bigint')
            ->and($cols['original_online_order_id']->is_nullable)->toBe('YES')
            ->and($cols['branch_id']->data_type)->toBe('bigint')
            ->and($cols['branch_id']->is_nullable)->toBe('NO')
            ->and($cols['processed_by']->data_type)->toBe('bigint')
            ->and($cols['processed_by']->is_nullable)->toBe('NO')
            ->and($cols['customer_id']->data_type)->toBe('bigint')
            ->and($cols['customer_id']->is_nullable)->toBe('YES')
            ->and($cols['total_refund_amount']->data_type)->toBe('numeric')
            ->and($cols['refund_method']->data_type)->toBe('character varying')
            ->and($cols['refund_method']->character_maximum_length)->toBe(30)
            ->and($cols['refund_method']->is_nullable)->toBe('YES')
            ->and($cols['return_reason']->data_type)->toBe('character varying')
            ->and($cols['return_reason']->character_maximum_length)->toBe(255)
            ->and($cols['return_reason']->is_nullable)->toBe('YES')
            ->and($cols['is_defective']->data_type)->toBe('boolean');

        // The refund two-phase machine starts at pending (docs/19 §Session 5.1
        // deliverable 1: "default pending").
        expect($cols['refund_status']->column_default)->toContain('pending');

        // Documented extension 1: replacement_sale_invoice_id (docs/20 §4.1
        // crux A — created once here, unused until 5.4).
        expect($cols)->toHaveKey('replacement_sale_invoice_id')
            ->and($cols['replacement_sale_invoice_id']->data_type)->toBe('bigint')
            ->and($cols['replacement_sale_invoice_id']->is_nullable)->toBe('YES');

        // Documented extension 2: completed_at (docs/19 §3.7 decision 11 —
        // approved_at alone cannot mark completion).
        expect($cols)->toHaveKey('completed_at')
            ->and($cols['completed_at']->is_nullable)->toBe('YES');
    });

    it('enforces the exact CHECK enums — return_type and refund_status', function () {
        $typeCheck = retCheckConstraint('returns_type_check', 'returns');
        $statusCheck = retCheckConstraint('returns_refund_status_check', 'returns');

        expect($typeCheck)->not()->toBeNull()
            ->and($typeCheck)->toContain('physical_pos')
            ->and($typeCheck)->toContain('online')
            ->and($typeCheck)->not()->toContain('exchange')
            ->and($statusCheck)->not()->toBeNull()
            ->and($statusCheck)->toContain('pending')
            ->and($statusCheck)->toContain('approved')
            ->and($statusCheck)->toContain('rejected')
            ->and($statusCheck)->toContain('completed');
    });

    it('enforces the exact CHECK enums — return_items disposition', function () {
        $check = retCheckConstraint('return_items_disposition_check', 'return_items');

        expect($check)->not()->toBeNull();
        foreach (ReturnItem::DISPOSITIONS as $value) {
            expect($check)->toContain($value);
        }
    });

    it('carries the named indexes from the docs/20 §5.1 binding plan', function () {
        // (branch_id, created_at) — the return list query
        expect(retIndexDef('idx_returns_branch_date'))->toContain('(branch_id, created_at)')
            ->and(retIndexDef('idx_returns_original_invoice'))->toContain('(original_sale_invoice_id)')
            ->and(retIndexDef('idx_returns_original_order'))->toContain('(original_online_order_id)')
            ->and(retIndexDef('idx_returns_refund_status'))->toContain('(refund_status)')
            ->and(retIndexDef('idx_returns_customer'))->toContain('(customer_id)');
    });

    it('backs return_number with a UNIQUE index (the duplicate-number backstop)', function () {
        expect(retIndexDef('returns_return_number_unique'))->not()->toBeNull();
    });

    it('wires every FK — two links into sale_invoices, online_orders, branches, users, customers', function () {
        $fks = retForeignKeys('returns');

        expect($fks)->toHaveKey('returns_original_sale_invoice_id_foreign')
            ->and($fks['returns_original_sale_invoice_id_foreign']->ref)->toBe('sale_invoices')
            ->and($fks)->toHaveKey('returns_replacement_sale_invoice_id_foreign')
            ->and($fks['returns_replacement_sale_invoice_id_foreign']->ref)->toBe('sale_invoices', 'the exchange link is an INDEPENDENT FK into sale_invoices')
            ->and($fks)->toHaveKey('returns_original_online_order_id_foreign')
            ->and($fks['returns_original_online_order_id_foreign']->ref)->toBe('online_orders')
            ->and($fks)->toHaveKey('returns_branch_id_foreign')
            ->and($fks['returns_branch_id_foreign']->ref)->toBe('branches')
            ->and($fks)->toHaveKey('returns_processed_by_foreign')
            ->and($fks['returns_processed_by_foreign']->ref)->toBe('users')
            ->and($fks)->toHaveKey('returns_approved_by_foreign')
            ->and($fks['returns_approved_by_foreign']->ref)->toBe('users')
            ->and($fks)->toHaveKey('returns_customer_id_foreign')
            ->and($fks['returns_customer_id_foreign']->ref)->toBe('customers');
    });

    it('gives return_items every docs/03 §3.9 column, created_at ONLY, plus returned_at', function () {
        $cols = retColumnsOf('return_items');

        expect($cols)->toHaveKeys([
            'id', 'return_id', 'garment_id', 'sale_invoice_item_id',
            'online_order_item_id', 'refund_amount', 'disposition', 'created_at',
        ]);

        expect($cols['refund_amount']->is_nullable)->toBe('NO')
            ->and($cols['disposition']->column_default)->toContain('restock')
            // docs/03 §3.9 defines created_at ONLY — append-only fact.
            ->and($cols)->not()->toHaveKey('updated_at')
            // Documented extension 3: returned_at (Path B receives the
            // garment days before the refund completes).
            ->and($cols)->toHaveKey('returned_at')
            ->and($cols['returned_at']->is_nullable)->toBe('YES');
    });

    it('wires the return_items FKs with the documented delete behaviors', function () {
        $fks = retForeignKeys('return_items');

        expect($fks['return_items_return_id_foreign']->ref)->toBe('returns')
            ->and($fks['return_items_return_id_foreign']->confdeltype)->toBe('c', 'return_items cascade with their return')
            ->and($fks['return_items_garment_id_foreign']->ref)->toBe('garments')
            ->and($fks['return_items_garment_id_foreign']->confdeltype)->toBe('r', 'historical return lines restrict garment deletion')
            ->and($fks['return_items_sale_invoice_item_id_foreign']->ref)->toBe('sale_invoice_items')
            ->and($fks['return_items_online_order_item_id_foreign']->ref)->toBe('online_order_items');
    });
});

/*
|--------------------------------------------------------------------------
| The duplicate-return backstop — DB-enforced partial unique indexes
|--------------------------------------------------------------------------
*/

describe('duplicate-return backstop — partial unique indexes (docs/19 §3.7 decision 10)', function () {
    it('rejects a second return_items row for the same sale_invoice_item_id with SQLSTATE 23505 — even via raw SQL', function () {
        $garment = availableGarmentAtBranch($this->b1);
        $invoice = SaleInvoice::factory()->create();
        $invoiceItem = DB::table('sale_invoice_items')->insertGetId([
            'sale_invoice_id' => $invoice->id,
            'garment_id' => $garment->id,
            'product_id' => $garment->product_id,
            'product_size_id' => $garment->product_size_id,
            'standard_price' => 1500,
            'applied_discount' => 0,
            'final_price' => 1500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $return = createPhysicalReturn($this->b1);
        createReturnItem($return, $garment, ['sale_invoice_item_id' => $invoiceItem]);

        // A SECOND return (another visit) tries to claim the same sold line
        // — raw SQL, bypassing any future service. The partial unique index
        // must make it structurally impossible. Nested DB::transaction = a
        // SAVEPOINT: the failed statement rolls back to the savepoint (the
        // wrapper transaction stays healthy) — the OnlinePaymentTest
        // backstop pattern.
        $return2 = createPhysicalReturn($this->b1);

        expect(fn () => DB::transaction(fn () => DB::statement(
            'insert into return_items (return_id, garment_id, sale_invoice_item_id, refund_amount, disposition, created_at)
             values (?, ?, ?, ?, ?, now())',
            [$return2->id, $garment->id, $invoiceItem, 1500, 'restock']
        )))->toThrow(QueryException::class);

        try {
            DB::transaction(fn () => DB::statement(
                'insert into return_items (return_id, garment_id, sale_invoice_item_id, refund_amount, disposition, created_at)
                 values (?, ?, ?, ?, ?, now())',
                [$return2->id, $garment->id, $invoiceItem, 1500, 'restock']
            ));
            $this->fail('the per-line backstop must reject a second claim');
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('23505', 'unique_violation — the duplicate-return backstop');
        }

        expect(DB::table('return_items')->where('sale_invoice_item_id', $invoiceItem)->count())->toBe(1);
    });

    it('rejects a second return_items row for the same online_order_item_id with SQLSTATE 23505', function () {
        // A real online order + item (the FK to online_order_items is
        // NOT NULL-validating — the backstop must be proven against a
        // row that satisfies the FK, not one it rejects earlier).
        $staff = onlineTeamMember();
        $orderId = DB::table('online_orders')->insertGetId([
            'order_number' => 'ORD-'.sprintf('%02d', now()->format('y')).'-99998',
            'online_staff_id' => $staff->id,
            'status' => 'delivered',
            'payment_status' => 'cod_settled',
            'payment_method' => 'cod',
            'advance_amount' => 0,
            'total_amount' => 1500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $orderItemId = DB::table('online_order_items')->insertGetId([
            'online_order_id' => $orderId,
            'garment_id' => null,
            'product_id' => Product::factory()->create()->id,
            'source_branch_id' => $this->b1->id,
            'final_price' => 1500,
            'status' => 'delivered',
            'created_at' => now(), // docs/03 §3.8: created_at only (no updated_at)
        ]);

        $garment = availableGarmentAtBranch($this->b1);
        $return = createPhysicalReturn($this->b1);
        createReturnItem($return, $garment, ['online_order_item_id' => $orderItemId]);

        $return2 = createPhysicalReturn($this->b1);

        try {
            DB::transaction(fn () => DB::statement(
                'insert into return_items (return_id, garment_id, online_order_item_id, refund_amount, disposition, created_at)
                 values (?, ?, ?, ?, ?, now())',
                [$return2->id, $garment->id, $orderItemId, 1500, 'restock']
            ));
            $this->fail('the online-order-line backstop must reject a second claim');
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('23505');
        }

        expect(DB::table('return_items')->where('online_order_item_id', $orderItemId)->count())->toBe(1);
    });

    it('does NOT enforce garment-lifetime uniqueness — the same garment CAN be returned twice across its life', function () {
        // docs/19 §3.7 decision 10: "a garment can be sold → returned →
        // resold → returned again". Only per-LINE uniqueness holds; this
        // test documents the absence so a future session does not "fix"
        // it backwards. Two DIFFERENT sale lines for the same garment
        // (i.e. two separate sale invoices) both return cleanly.
        $garment = availableGarmentAtBranch($this->b1);
        $invoice1 = SaleInvoice::factory()->create();
        $invoice2 = SaleInvoice::factory()->create();
        $line1 = DB::table('sale_invoice_items')->insertGetId([
            'sale_invoice_id' => $invoice1->id,
            'garment_id' => $garment->id,
            'product_id' => $garment->product_id,
            'product_size_id' => $garment->product_size_id,
            'standard_price' => 1500,
            'applied_discount' => 0,
            'final_price' => 1500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $line2 = DB::table('sale_invoice_items')->insertGetId([
            'sale_invoice_id' => $invoice2->id,
            'garment_id' => $garment->id,
            'product_id' => $garment->product_id,
            'product_size_id' => $garment->product_size_id,
            'standard_price' => 1500,
            'applied_discount' => 0,
            'final_price' => 1500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $first = createPhysicalReturn($this->b1);
        createReturnItem($first, $garment, ['sale_invoice_item_id' => $line1]);

        $second = createPhysicalReturn($this->b1);
        createReturnItem($second, $garment, ['sale_invoice_item_id' => $line2]);

        expect(DB::table('return_items')->where('garment_id', $garment->id)->count())->toBe(2);
    });
});

/*
|--------------------------------------------------------------------------
| RET numbering — advisory-lock offset 9000005
|--------------------------------------------------------------------------
*/

describe('RET number generation — advisory offset 9000005', function () {
    it('generates RET-YY-NNNNN numbers sequentially within the fiscal year', function () {
        $first = DB::transaction(fn () => app(ReturnNumberService::class)->generateNextReturnNumber($this->fiscalYear));
        $second = DB::transaction(fn () => app(ReturnNumberService::class)->generateNextReturnNumber($this->fiscalYear));

        expect($first)->toMatch('/^RET-\d{2}-00001$/')
            ->and($second)->toMatch('/^RET-\d{2}-00002$/')
            ->and($first)->not()->toBe($second);
    });

    it('keeps the RET counter separate from the other document types', function () {
        // The registry: returns use doc_type 'return' — the INV/TR/ORD/CS
        // counters (and the future DMG counter) are untouched.
        DB::transaction(fn () => app(ReturnNumberService::class)->generateNextReturnNumber($this->fiscalYear));

        expect(DB::table('document_sequences')->where('doc_type', 'return')->count())->toBe(1)
            ->and(DB::table('document_sequences')->whereIn('doc_type', ['sale_invoice', 'transfer_request', 'online_order', 'courier_settlement', 'damage_report'])->count())->toBe(0);
    });

    it('documents the offset registry in constants — 9000005 is RET, DOC_TYPE return', function () {
        expect(ReturnNumberService::LOCK_OFFSET)->toBe(9000005)
            ->and(ReturnNumberService::DOC_TYPE)->toBe('return')
            ->and(ReturnNumberService::PREFIX)->toBe('RET');
    });

    it('rejects number generation for a closed fiscal year', function () {
        FiscalYear::query()->update(['is_active' => false, 'is_closed' => true]);
        $closed = FiscalYear::first();

        try {
            DB::transaction(fn () => app(ReturnNumberService::class)->generateNextReturnNumber($closed));
            $this->fail('Expected ValidationException (closed fiscal year)');
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKey('fiscal_year')
                ->and($e->errors()['fiscal_year'][0])->toContain('closed');
        }

        expect(DB::table('document_sequences')->where('doc_type', 'return')->count())->toBe(0, 'a rejected generation burns no counter');
    });
});

/*
|--------------------------------------------------------------------------
| Zero business behavior — the create-is-inert contract (4.1 precedent)
|--------------------------------------------------------------------------
*/

describe('zero business behavior — the create-is-inert contract', function () {
    it('registers NOTHING in inventory_movements, garment_current_stock, or cash_transactions when documents are created', function () {
        $garment1 = availableGarmentAtBranch($this->b1);
        $garment2 = availableGarmentAtBranch($this->b1);
        $garment3 = availableGarmentAtBranch($this->b2);
        $before = retInertSnapshot();

        // A physical return with two items, an online-type return, and a
        // damage report — the module's full document vocabulary — NONE of
        // it may touch stock, the ledger, or cash.
        $physical = createPhysicalReturn($this->b1);
        createReturnItem($physical, $garment1);
        createReturnItem($physical, $garment2, ['disposition' => ReturnItem::DISPOSITION_DAMAGED]);

        $online = createPhysicalReturn($this->b2, salesperson($this->b2), [
            'return_type' => SalesReturn::TYPE_ONLINE,
            'original_online_order_id' => null,
        ]);

        $after = retInertSnapshot();

        expect($after)->toBe($before, 'document creation is a pure write — zero stock/ledger/cash impact')
            ->and($garment1->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($garment2->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($garment3->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($online->return_type)->toBe(SalesReturn::TYPE_ONLINE)
            ->and(InventoryMovement::count())->toBe(0)
            ->and(DB::table('cash_transactions')->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Permission grants — the seeder corrections (docs/19 §3.5)
|--------------------------------------------------------------------------
*/

describe('permission grants — the seeder corrections', function () {
    it('grants salesperson return.initiate (docs/05 §4.1 — the Phase 1 omission fixed)', function () {
        $seller = salesperson($this->b1);
        expect($seller->can('return.initiate'))->toBeTrue();
    });

    it('grants damage.report to ALL five roles (docs/19 §3.5 row)', function () {
        $roles = [
            'main_branch_admin' => adminUser(),
            'branch_supervisor' => supervisor($this->b1),
            'salesperson' => salesperson($this->b1),
            'online_team' => onlineTeamMember(),
            'online_supervisor' => onlineSupervisor(),
        ];

        foreach ($roles as $roleName => $user) {
            expect($user->can('damage.report'))->toBeTrue("{$roleName} holds damage.report");
        }
    });

    it('grants damage.verify to supervisor + admin ONLY, damage.disposition to admin ONLY', function () {
        $admin = adminUser();
        $supervisor = supervisor($this->b1);
        $seller = salesperson($this->b1);
        $team = onlineTeamMember();
        $onlineSup = onlineSupervisor();

        expect($admin->can('damage.verify'))->toBeTrue()
            ->and($supervisor->can('damage.verify'))->toBeTrue()
            ->and($seller->can('damage.verify'))->toBeFalse()
            ->and($team->can('damage.verify'))->toBeFalse()
            ->and($onlineSup->can('damage.verify'))->toBeFalse()
            ->and($admin->can('damage.disposition'))->toBeTrue()
            ->and($supervisor->can('damage.disposition'))->toBeFalse()
            ->and($seller->can('damage.disposition'))->toBeFalse()
            ->and($team->can('damage.disposition'))->toBeFalse()
            ->and($onlineSup->can('damage.disposition'))->toBeFalse();
    });

    it('grants main_branch_admin every permission in the system (Permission::all())', function () {
        $admin = adminUser();
        $all = Permission::all()->pluck('name');

        expect($all->count())->toBeGreaterThan(45, 'the seeder defines the full token surface');

        foreach ($all as $name) {
            expect($admin->can($name))->toBeTrue("admin holds {$name}");
        }
    });

    it('grants the online roles return.initiate — the Session 5.6 correction (docs/19 §3.5 correction 2 + the §3.5 grant table)', function () {
        // REPLACED (rule 7, documented in the Session 5.6 commit): the 5.1
        // test pinned the deferral of the online_team grant to "the session
        // that first enforces the online path". Session 5.6 IS that
        // session — the grant is live now, for BOTH online roles (the
        // §3.5 matrix row "Initiate online return: YES / no / no / YES /
        // YES"; the plan's correction list named only the team — the
        // supervisor's grant was missing from the seeder too, the
        // plan-vs-reality note is in the session commit). The channel
        // scoping stays the policy's job (initiatePhysical vs
        // initiateOnline) — the token is ONE, decision 12.
        expect(onlineTeamMember()->can('return.initiate'))->toBeTrue()
            ->and(onlineSupervisor()->can('return.initiate'))->toBeTrue()
            ->and(salesperson($this->b1)->can('return.initiate'))->toBeTrue('the physical grant is untouched');
    });
});

/*
|--------------------------------------------------------------------------
| Routes — the minimal test surface, policy wiring end-to-end
|--------------------------------------------------------------------------
*/

describe('routes — policy wiring end-to-end', function () {
    it('gates GET /returns by viewAny across all five roles', function () {
        $cases = [
            [adminUser(), 200],
            [supervisor($this->b1), 200],
            [salesperson($this->b1), 200],
            [onlineTeamMember(), 200], // the 5.6 grant is live — return.initiate implies viewAny
            [onlineSupervisor(), 200], // online.refund.approve.limited implies view
        ];

        foreach ($cases as [$user, $status]) {
            $this->actingAs($user);
            $response = $this->getJson('/returns');
            expect($response->status())->toBe($status, (string) $user->id);
        }
    });

    it('gates POST /returns by initiatePhysical — physical roles authorized, online roles 403', function () {
        // Session 5.4 replaced the 503 stub with the real WF-10 initiation:
        // an authorized role with an EMPTY payload now reaches the
        // controller's validation (422 — authorization passed, the payload
        // shape is missing), while the online roles still hit the policy
        // gate first (403). The authorized-with-real-payload happy path
        // (201, document created) is proven by PhysicalReturnTest.
        $cases = [
            [adminUser(), 422],
            [supervisor($this->b1), 422],
            [salesperson($this->b1), 422], // the corrected seeder grant, live
            [onlineTeamMember(), 403],
            [onlineSupervisor(), 403],    // initiatePhysical is physical-branch scope
        ];

        foreach ($cases as [$user, $status]) {
            $this->actingAs($user);
            $response = $this->postJson('/returns');
            expect($response->status())->toBe($status, (string) $user->id);
        }
    });

    it('wired POST /returns to the real WF-10 initiation in Session 5.4 — the pending document is created, NOTHING else', function () {
        // REPLACED (rule 7, documented in the Session 5.4 commit): the 5.1
        // stub contract asserted the 503 + create-is-inert placeholder. The
        // stub's own docblock promised "Session 5.4 replaces the stub body
        // with ReturnService::initiate()" — this test now pins the REAL
        // contract at the same route: the pending return document EXISTS
        // (the eligible happy path), and NOTHING else happened yet (no
        // movement, no cash, no projection change — a pending return
        // changes nothing, asserted at the HTTP boundary too). The full
        // service-level initiation suite lives in PhysicalReturnTest.
        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($this->b1, $product);
        $seller = salesperson($this->b1);
        $this->seed(PaymentMethodsSeeder::class);

        $this->actingAs($seller);
        $invoice = app(SaleService::class)->complete($seller, $this->b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);

        // Session 6.3 (docs/23 §3.7 decision 1, ADR-027): the cash sale posts
        // its own `sale_collection` row — the initiation guard below reads a
        // baseline taken AFTER the sale, so it asserts exactly the intent.
        $cashRowsBeforeReturn = DB::table('cash_transactions')->count();

        $response = $this->postJson('/returns', [
            'original_sale_invoice_id' => $invoice->id,
            'garment_ids' => [$garment->id],
            'reason' => 'Changed mind at the counter',
        ]);

        $response->assertStatus(201);
        $return = SalesReturn::where('return_number', $response->json('return.return_number'))->firstOrFail();

        expect($return->refund_status)->toBe('pending')
            ->and($return->return_type)->toBe('physical_pos')
            ->and($return->branch_id)->toBe($this->b1->id)
            ->and((float) $return->total_refund_amount)->toBe(1000.0)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_SOLD, 'a pending return restores NOTHING')
            ->and(InventoryMovement::where('reference_type', 'return')->count())->toBe(0, 'no stock movement on initiation')
            ->and(DB::table('cash_transactions')->count())->toBe($cashRowsBeforeReturn, 'no cash movement on initiation — the sale\'s own sale_collection (Session 6.3) is untouched')
            ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe(Garment::STATUS_SOLD);
    });
});

/*
|--------------------------------------------------------------------------
| Model behavior — SalesReturn / ReturnItem
|--------------------------------------------------------------------------
*/

describe('model behavior — SalesReturn', function () {
    it('exposes the refund-status helpers for the two-phase machine (decision 11)', function () {
        $return = createPhysicalReturn($this->b1);

        expect($return->isPending())->toBeTrue()
            ->and($return->isApproved())->toBeFalse()
            ->and($return->isRejected())->toBeFalse()
            ->and($return->isCompleted())->toBeFalse();

        $return->update(['refund_status' => SalesReturn::REFUND_STATUS_APPROVED]);
        expect($return->isApproved())->toBeTrue()->and($return->isPending())->toBeFalse();

        $return->update(['refund_status' => SalesReturn::REFUND_STATUS_REJECTED]);
        expect($return->isRejected())->toBeTrue();

        $return->update(['refund_status' => SalesReturn::REFUND_STATUS_COMPLETED]);
        expect($return->isCompleted())->toBeTrue();
    });

    it('scopes queries by branch via HasBranchScope — own branch for staff, all branches for admin', function () {
        createPhysicalReturn($this->b1);
        createPhysicalReturn($this->b2);

        $sellerB1 = salesperson($this->b1);
        $this->actingAs($sellerB1);
        expect(SalesReturn::count())->toBe(1)
            ->and(SalesReturn::first()->branch_id)->toBe($this->b1->id);

        $supB1 = supervisor($this->b1);
        $this->actingAs($supB1);
        expect(SalesReturn::count())->toBe(1);

        $this->actingAs(adminUser());
        expect(SalesReturn::count())->toBe(2, 'Main Branch Admin sees every branch');
    });

    it('writes audit rows with the return prefix and the returns category — atomic with the business write', function () {
        $this->actingAs(salesperson($this->b1));

        $return = createPhysicalReturn($this->b1);

        $log = AuditLog::where('action', 'return.create')->latest('id')->first();
        expect($log)->not()->toBeNull()
            ->and($log->category)->toBe('returns', 'the auditCategory wiring')
            ->and($log->reference_id)->toBe($return->id);

        // The inferCategory safety net maps return.* → returns too (the
        // Phase 4 gate's verified evidence — recorded, not changed).
        $inferred = app(AuditService::class)->log('return.completed');
        expect($inferred->category)->toBe('returns');
    });

    it('links the exchange columns as two DISTINCT sale-invoice relations (docs/20 §4.1 crux A)', function () {
        $original = SaleInvoice::factory()->create();
        $replacement = SaleInvoice::factory()->create();

        $return = createPhysicalReturn($this->b1, null, [
            'original_sale_invoice_id' => $original->id,
            'replacement_sale_invoice_id' => $replacement->id, // unused until 5.4 — the column exists and links
        ]);

        expect($return->originalSaleInvoice->id)->toBe($original->id)
            ->and($return->replacementSaleInvoice->id)->toBe($replacement->id)
            ->and($return->originalSaleInvoice->is($return->replacementSaleInvoice))->toBeFalse();
    });

    it('resolves the original online order and customer relations', function () {
        // Minimal online order row (no factory exists — Phase 4 built the
        // order documents through the service; here only the FK matters).
        $staff = onlineTeamMember();
        $orderId = DB::table('online_orders')->insertGetId([
            'order_number' => 'ORD-'.sprintf('%02d', now()->format('y')).'-99999',
            'online_staff_id' => $staff->id,
            'status' => 'delivered',
            'payment_status' => 'cod_settled',
            'payment_method' => 'cod',
            'advance_amount' => 0,
            'total_amount' => 1500,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $customer = Customer::factory()->create();
        $processor = salesperson($this->b1);
        $return = createPhysicalReturn($this->b1, $processor, [
            'return_type' => SalesReturn::TYPE_ONLINE,
            'original_online_order_id' => $orderId,
            'customer_id' => $customer->id,
        ]);

        expect($return->originalOnlineOrder->id)->toBe($orderId)
            ->and($return->customer->id)->toBe($customer->id)
            ->and($return->processor->id)->toBe($processor->id)
            ->and($return->return_type)->toBe(SalesReturn::TYPE_ONLINE);
    });

    it('computes limit-aware approval eligibility (canBeApprovedBy — the policy surface 5.4 enforces)', function () {
        $admin = adminUser();
        $supervisorUser = supervisor($this->b1);
        $seller = salesperson($this->b1);

        $withinLimit = createPhysicalReturn($this->b1, null, ['total_refund_amount' => 4000]);
        $aboveLimit = createPhysicalReturn($this->b1, null, ['total_refund_amount' => 6000]);

        // Default fallback limit: config('nondon.refund_approval_limit') = 5000.
        expect($admin->can('return.approve.unlimited'))->toBeTrue()
            ->and($withinLimit->canBeApprovedBy($admin))->toBeTrue()
            ->and($aboveLimit->canBeApprovedBy($admin))->toBeTrue('unlimited approves any amount')
            ->and($withinLimit->canBeApprovedBy($supervisorUser))->toBeTrue()
            ->and($aboveLimit->canBeApprovedBy($supervisorUser))->toBeFalse('supervisor is limit-bound')
            ->and($withinLimit->canBeApprovedBy($seller))->toBeFalse('initiate is not approve');

        // The system_settings override wins (decision 7 — the admin-editable home).
        SystemSetting::setValue('returns.refund_approval_limit', '100');
        expect($withinLimit->canBeApprovedBy($supervisorUser))->toBeFalse();
        SystemSetting::setValue('returns.refund_approval_limit', '5000');
    });

    it('binds ReturnPolicy to the model so Gate resolves the permission methods', function () {
        $return = createPhysicalReturn($this->b1);
        $seller = salesperson($this->b1);
        $supervisorUser = supervisor($this->b1);
        $admin = adminUser();
        $team = onlineTeamMember();

        expect($seller->can('initiatePhysical', SalesReturn::class))->toBeTrue()
            ->and($supervisorUser->can('initiatePhysical', SalesReturn::class))->toBeTrue()
            ->and($admin->can('initiatePhysical', SalesReturn::class))->toBeTrue()
            ->and($team->can('initiatePhysical', SalesReturn::class))->toBeFalse()
            ->and($admin->can('initiateOnline', SalesReturn::class))->toBeTrue()
            ->and($seller->can('initiateOnline', SalesReturn::class))->toBeFalse('physical staff is not the online channel')
            ->and($seller->can('approveLimited', $return))->toBeFalse()
            ->and($supervisorUser->can('approveLimited', $return))->toBeTrue()
            ->and($supervisorUser->can('approveUnlimited', $return))->toBeFalse()
            ->and($admin->can('approveUnlimited', $return))->toBeTrue()
            ->and($seller->can('view', $return))->toBeTrue()
            ->and($team->can('viewAny', SalesReturn::class))->toBeTrue('the 5.6 grant implies viewAny')
            ->and($team->can('initiateOnline', SalesReturn::class))->toBeTrue('the 5.6 online scope')
            ->and($team->can('completePhysical', $return))->toBeFalse('online staff never completes PHYSICAL refunds');
    });
});

/*
|--------------------------------------------------------------------------
| Events — payload shapes + the dispatch-after-commit contract
|--------------------------------------------------------------------------
*/

describe('events — payload shapes and the ADR-021 contract', function () {
    it('carries ids and counts as the payload (not models)', function () {
        $initiated = new ReturnInitiated(returnId: 41, itemCount: 2, isDefective: true);
        expect($initiated->returnId)->toBe(41)
            ->and($initiated->itemCount)->toBe(2)
            ->and($initiated->isDefective)->toBeTrue();

        $completed = new ReturnCompleted(returnId: 41, itemCount: 2, totalRefundAmount: 3000.0, replacementSaleInvoiceId: 77);
        expect($completed->totalRefundAmount)->toBe(3000.0)
            ->and($completed->replacementSaleInvoiceId)->toBe(77);

        $rejected = new ReturnRejected(returnId: 41, rejectedBy: 9, reason: 'Beyond the 7-day window');
        expect($rejected->reason)->toBe('Beyond the 7-day window')
            ->and($rejected->rejectedBy)->toBe(9);
    });

    it('never lets a rolled-back write leak state — the dispatch-after-commit discipline (ADR-021)', function () {
        $garment = availableGarmentAtBranch($this->b1);

        // (a) A rolled-back creation leaves NO durable state — no return
        // row, no audit row (audit is atomic with the business write).
        $this->actingAs(salesperson($this->b1));
        DB::beginTransaction();
        $return = createPhysicalReturn($this->b1);
        expect(SalesReturn::count())->toBe(1, 'visible inside the open transaction');
        DB::rollBack();
        expect(SalesReturn::count())->toBe(0)
            ->and(AuditLog::where('action', 'return.create')->count())->toBe(0);

        // (b) A naive dispatch INSIDE the transaction would fire even when
        // the transaction rolls back — exactly why services dispatch AFTER
        // commit (ADR-021; the 4.1 precedent's documented constraint).
        Event::fake();
        DB::beginTransaction();
        event(new ReturnInitiated(returnId: 999, itemCount: 1, isDefective: false));
        DB::rollBack();
        Event::assertDispatchedTimes(ReturnInitiated::class, 1);

        // (c) The sanctioned pattern — commit first, dispatch after — fires
        // exactly once with the real payload and observes durable state.
        Event::fake();
        $committed = DB::transaction(function () use ($garment) {
            $r = createPhysicalReturn($this->b1);
            createReturnItem($r, $garment);

            return $r;
        });
        event(new ReturnInitiated(returnId: $committed->id, itemCount: 1, isDefective: false));
        Event::assertDispatchedTimes(ReturnInitiated::class, 1);
        Event::assertDispatched(ReturnInitiated::class, fn (ReturnInitiated $e) => $e->returnId === $committed->id && $e->itemCount === 1 && $e->isDefective === false);
    });
});
