<?php

/*
|--------------------------------------------------------------------------
| Session 7.1 — Stock-Control Data Model: Schema Conformance
|--------------------------------------------------------------------------
|
| Every schema acceptance criterion of docs/25 §Session 7.1 gets a named
| test, asserted against LIVE PostgreSQL (information_schema / pg_catalog
| — the sqlite-free native assertions the plan demands; the CashSchemaTest
| pattern, Session 6.1):
|
|  - stock_counts (000100): every docs/03 §3.12 column + the decision-5
|    extension columns (rejected_by/at, rejection_reason), the THREE CHECK
|    vocabularies proven by raw 23514 (unknown word-list values refused by
|    the DATABASE, not just the app), the count_number UNIQUE backstop by
|    raw 23505, the FKs (all RESTRICT), the docs/26 §5.1 indexes, NO
|    DB-clock defaults (decision 13/16 — app-side stamping), zero seeded
|    rows, and the model constants mirror the CHECK vocabularies;
|  - stock_count_lines (000101): columns (incl. the expected_location_id
|    extension — docs/25 §Session 7.1 deliverable 1), garment_id NULLABLE,
|    the discrepancy CHECK + raw 23514, the idempotent-scan backstop
|    UNIQUE(stock_count_id, garment_id) by raw 23505, the count CASCADE +
|    the rest RESTRICT, the PARTIAL discrepant-lines index (WHERE clause
|    verbatim), no defaults, zero rows, model-constant mirror;
|  - stock_adjustments (000102): columns, approved_by NULLABLE (the
|    decision-5 amendment — the raw INSERT with approved_by NULL passes),
|    the type/status CHECKs + raw 23514, BOTH partial-UNIQUE backstops by
|    raw 23505 (a line decided once; ONE pending out-of-count report per
|    garment) with their negative controls (a second pending report on
|    ANOTHER garment inserts fine; two PENDING in-count rows for one
|    garment insert fine — the partial predicate exempts them), the
|    missing_movement_id FK → inventory_movements RESTRICT (live: the
|    referenced ledger row cannot be deleted), no defaults, zero rows,
|    model-constant mirror;
|  - the models carry NO garment-writer surface (garment state writes go
|    through InventoryMovementService — the GarmentWriterGuard allow-list
|    does not grow).
|
| Session 7.1 deliberately implements NO business flow: nothing here
| drives StockCountService (it does not exist yet — 7.2).
*/

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Models\StockCountLine;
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
| Helpers (file-local, scs-prefixed)
|--------------------------------------------------------------------------
*/

/** Column metadata from information_schema: name => stdclass row. */
function scsColumnsOf(string $table): array
{
    return collect(DB::select(
        'select column_name, data_type, character_maximum_length, is_nullable, column_default
         from information_schema.columns where table_name = ? and table_schema = ?',
        [$table, 'public']
    ))->keyBy('column_name')->all();
}

/** CHECK constraint definition (pg_get_constraintdef) by constraint name. */
function scsCheckConstraint(string $name, string $table): ?string
{
    $row = DB::selectOne(
        "select pg_get_constraintdef(oid) as def from pg_constraint
         where contype = 'c' and conname = ? and conrelid = ?::regclass",
        [$name, $table]
    );

    return $row?->def;
}

/** Index definition from pg_indexes by index name (null when absent). */
function scsIndexDef(string $name): ?string
{
    $row = DB::selectOne('select indexdef from pg_indexes where indexname = ?', [$name]);

    return $row?->indexdef;
}

/** Foreign keys on a table: conname => {ref, on_delete}. */
function scsForeignKeys(string $table): array
{
    return collect(DB::select(
        "select conname, confrelid::regclass as ref, confdeltype as on_delete
         from pg_constraint where contype = 'f' and conrelid = ?::regclass",
        [$table]
    ))->keyBy('conname')->all();
}

/**
 * The SQLSTATE a raw statement dies with ('OK' when it unexpectedly
 * succeeds — the caller asserts the expected state and reads 'OK' as the
 * failure). The statement runs inside a NESTED DB::transaction — a
 * SAVEPOINT: the failed statement rolls back to the savepoint and the
 * test's wrapping transaction stays healthy (the CashSchemaTest /
 * ReturnDataModelTest backstop pattern).
 */
function scsRejectState(string $sql, array $bindings = []): string
{
    try {
        DB::transaction(fn () => DB::statement($sql, $bindings));

        return 'OK';
    } catch (QueryException $e) {
        return $e->getCode();
    }
}

/** Minimal valid stock_counts row; overrides merge on top. */
function scsInsertCount(array $overrides = []): int
{
    $branch = Branch::where('code', 'M')->first();

    return (int) DB::table('stock_counts')->insertGetId(array_merge([
        'count_number' => 'CNT-T-'.fake()->unique()->numberBetween(10000, 99999),
        'branch_id' => $branch->id,
        'scope_type' => 'full',
        'scope_filter' => null,
        'freeze_type' => 'none',
        'status' => 'planned',
        'created_at' => now(),
    ], $overrides));
}

/** Minimal valid stock_count_lines row for a count. */
function scsInsertLine(int $countId, array $overrides = []): int
{
    $garment = Garment::factory()->available()->create();

    return (int) DB::table('stock_count_lines')->insertGetId(array_merge([
        'stock_count_id' => $countId,
        'garment_id' => $garment->id,
        'expected_status' => Garment::STATUS_AVAILABLE,
        'discrepancy_type' => 'none',
        'was_found' => false,
        'created_at' => now(),
    ], $overrides));
}

/** Minimal valid stock_adjustments row; overrides merge on top. */
function scsInsertAdjustment(array $overrides = []): int
{
    $garment = Garment::factory()->available()->create();
    $user = User::factory()->create();

    return (int) DB::table('stock_adjustments')->insertGetId(array_merge([
        'garment_id' => $garment->id,
        'adjustment_type' => 'status_change',
        'reason' => 'test fixture',
        'submitted_by' => $user->id,
        'status' => 'pending',
        'created_at' => now(),
    ], $overrides));
}

/*
|--------------------------------------------------------------------------
| stock_counts — columns, CHECKs, UNIQUE, FKs, indexes, defaults
|--------------------------------------------------------------------------
*/

describe('stock_counts schema (migration 000100)', function () {
    it('carries every docs/03 §3.12 column with the right type, plus the decision-5 extension columns', function () {
        $cols = scsColumnsOf('stock_counts');

        $expect = [
            'count_number' => 'character varying',
            'branch_id' => 'bigint',
            'scope_type' => 'character varying',
            'scope_filter' => 'jsonb',
            'freeze_type' => 'character varying',
            'freeze_started_at' => 'timestamp without time zone',
            'freeze_released_at' => 'timestamp without time zone',
            'expected_count' => 'integer',
            'physical_count' => 'integer',
            'discrepancy_count' => 'integer',
            'status' => 'character varying',
            'initiated_by' => 'bigint',
            'counted_by' => 'bigint',
            'verified_by' => 'bigint',
            'approved_by' => 'bigint',
            'started_at' => 'timestamp without time zone',
            'completed_at' => 'timestamp without time zone',
            'submitted_at' => 'timestamp without time zone',
            'approved_at' => 'timestamp without time zone',
            'created_at' => 'timestamp without time zone',
            // decision-5 extensions:
            'rejected_by' => 'bigint',
            'rejected_at' => 'timestamp without time zone',
            'rejection_reason' => 'character varying',
        ];
        foreach ($expect as $name => $type) {
            expect(isset($cols[$name]))->toBeTrue("column {$name} missing");
            expect($cols[$name]->data_type)->toBe($type, "column {$name} type");
        }

        // Nullability: branch_id NOT NULL; every other column nullable.
        expect($cols['branch_id']->is_nullable)->toBe('NO');
        foreach (['scope_filter', 'initiated_by', 'approved_by', 'created_at', 'rejected_by', 'rejection_reason'] as $nullable) {
            expect($cols[$nullable]->is_nullable)->toBe('YES', "column {$nullable} must be nullable");
        }
        // varchar(50) on the number; varchar(255) on the reason.
        expect($cols['count_number']->character_maximum_length)->toBe(50);
        expect($cols['rejection_reason']->character_maximum_length)->toBe(255);
    });

    it('enforces the three CHECK vocabularies — raw 23514 proves the DATABASE refuses unknown word-list values', function () {
        $countId = scsInsertCount();

        expect(scsRejectState('UPDATE stock_counts SET scope_type = ? WHERE id = ?', ['everything', $countId]))
            ->toBe('23514', 'unknown scope_type refused by the CHECK');
        expect(scsRejectState('UPDATE stock_counts SET freeze_type = ? WHERE id = ?', ['everything', $countId]))
            ->toBe('23514', 'unknown freeze_type refused by the CHECK');
        expect(scsRejectState('UPDATE stock_counts SET status = ? WHERE id = ?', ['cancelled', $countId]))
            ->toBe('23514', '"cancelled" is rejected WITH reason — never a sixth status word');

        // The three named constraints exist and carry the full vocabularies.
        expect(scsCheckConstraint('stock_counts_scope_type_check', 'stock_counts'))
            ->toContain("'full'")->toContain("'selective'");
        expect(scsCheckConstraint('stock_counts_freeze_type_check', 'stock_counts'))
            ->toContain("'none'")->toContain("'full_branch'")->toContain("'selective'");
        expect(scsCheckConstraint('stock_counts_status_check', 'stock_counts'))
            ->toContain("'planned'")->toContain("'in_progress'")->toContain("'counted'")
            ->toContain("'submitted'")->toContain("'approved'")->toContain("'rejected'");
    });

    it('makes a duplicate count_number structurally impossible — raw 23505', function () {
        $id = scsInsertCount(['count_number' => 'CNT-T-DUP001']);
        expect($id)->toBeInt();

        expect(scsRejectState(
            'INSERT INTO stock_counts (count_number, branch_id, scope_type, freeze_type, status, created_at)
             SELECT ?, branch_id, scope_type, freeze_type, status, created_at FROM stock_counts WHERE id = ?',
            ['CNT-T-DUP001', $id]
        ))->toBe('23505', 'unique_violation — the duplicate-number backstop');
    });

    it('RESTRICT-deletes every reference: no count reference is hard-deleted away', function () {
        $fks = scsForeignKeys('stock_counts');

        expect(count($fks))->toBe(6, 'branch + four decision users + rejected_by');
        foreach ($fks as $fk) {
            expect($fk->on_delete)->toBe('r', "FK {$fk->conname} must be RESTRICT");
        }
        expect(isset($fks['stock_counts_branch_id_foreign']))->toBeTrue();
    });

    it('carries the docs/26 §5.1 binding indexes', function () {
        expect(scsIndexDef('idx_stock_counts_branch_status'))
            ->toContain('stock_counts')->toContain('(branch_id, status)')->toContain('btree');
        expect(scsIndexDef('idx_stock_counts_status_submitted'))
            ->toContain('(status, submitted_at)');
    });

    it('applies NO DB-clock defaults — every timestamp is stamped app-side (decision 13/16)', function () {
        $cols = scsColumnsOf('stock_counts');
        foreach (['freeze_started_at', 'freeze_released_at', 'started_at', 'completed_at', 'submitted_at', 'approved_at', 'rejected_at', 'created_at'] as $ts) {
            expect($cols[$ts]->column_default)->toBeNull("column {$ts} must have NO default");
        }
    });
});

/*
|--------------------------------------------------------------------------
| stock_count_lines — columns, CHECK, the scan backstop, partial index
|--------------------------------------------------------------------------
*/

describe('stock_count_lines schema (migration 000101)', function () {
    it('carries every docs/03 §3.12 column, garment_id NULLABLE, plus the expected_location_id extension', function () {
        $cols = scsColumnsOf('stock_count_lines');

        $expect = [
            'stock_count_id' => 'bigint',
            'garment_id' => 'bigint',
            'expected_status' => 'character varying',
            'expected_branch_id' => 'bigint',
            'expected_location_id' => 'bigint', // the documented extension
            'physical_status' => 'character varying',
            'physical_location_id' => 'bigint',
            'was_found' => 'boolean',
            'discrepancy_type' => 'character varying',
            'reason' => 'character varying',
            'evidence_path' => 'text',
            'created_at' => 'timestamp without time zone',
        ];
        foreach ($expect as $name => $type) {
            expect(isset($cols[$name]))->toBeTrue("column {$name} missing");
            expect($cols[$name]->data_type)->toBe($type, "column {$name} type");
        }
        // docs/03: garment_id NULLABLE (an unexpected line still carries the
        // scanned garment's id; expected_status NULL marks "unexpected").
        expect($cols['garment_id']->is_nullable)->toBe('YES');
        expect($cols['expected_status']->is_nullable)->toBe('YES');
        expect($cols['created_at']->is_nullable)->toBe('YES');
    });

    it('enforces the discrepancy vocabulary — raw 23514 refuses an unknown word', function () {
        $countId = scsInsertCount();
        $lineId = scsInsertLine($countId);

        expect(scsRejectState('UPDATE stock_count_lines SET discrepancy_type = ? WHERE id = ?', ['vanished', $lineId]))
            ->toBe('23514');

        expect(scsCheckConstraint('stock_count_lines_discrepancy_type_check', 'stock_count_lines'))
            ->toContain("'none'")->toContain("'missing'")->toContain("'unexpected'")
            ->toContain("'wrong_location'")->toContain("'wrong_status'");
    });

    it('makes a double scan of one garment in one count structurally impossible — raw 23505', function () {
        $countId = scsInsertCount();
        $garment = Garment::factory()->available()->create();
        scsInsertLine($countId, ['garment_id' => $garment->id]);

        expect(scsRejectState(
            'INSERT INTO stock_count_lines (stock_count_id, garment_id, discrepancy_type, was_found, created_at)
             VALUES (?, ?, ?, ?, ?)',
            [$countId, $garment->id, 'none', false, now()]
        ))->toBe('23505', 'unique_violation — the idempotent-scan backstop');
        expect(scsIndexDef('uq_stock_count_lines_count_garment'))
            ->toContain('UNIQUE')->toContain('(stock_count_id, garment_id)');
    });

    it('cascades count deletion to the lines and RESTRICTs every other reference', function () {
        $fks = scsForeignKeys('stock_count_lines');
        expect($fks['stock_count_lines_stock_count_id_foreign']->on_delete)->toBe('c', 'docs/03 literal: ON DELETE CASCADE');
        foreach (['garment_id', 'expected_branch_id', 'expected_location_id', 'physical_location_id'] as $col) {
            $name = "stock_count_lines_{$col}_foreign";
            expect(isset($fks[$name]))->toBeTrue("FK {$name} missing");
            expect($fks[$name]->on_delete)->toBe('r', "FK {$name} must be RESTRICT");
        }

        // The CASCADE, live: deleting the count removes its lines.
        $countId = scsInsertCount();
        $lineId = scsInsertLine($countId);
        DB::table('stock_counts')->where('id', $countId)->delete();
        expect(DB::table('stock_count_lines')->where('id', $lineId)->exists())->toBeFalse();
    });

    it('carries the PARTIAL discrepant-lines index with the exact WHERE clause, plus the garment-history index', function () {
        expect(scsIndexDef('idx_stock_count_lines_discrepancy')
            ?? '')
            ->toContain('stock_count_id')
            ->toContain("WHERE ((discrepancy_type)::text <> 'none'::text)");
        expect(scsIndexDef('idx_stock_count_lines_garment'))
            ->toContain('(garment_id)');
    });

    it('applies NO DB-clock defaults and seeds ZERO rows', function () {
        $cols = scsColumnsOf('stock_count_lines');
        expect($cols['created_at']->column_default)->toBeNull();
        expect((int) DB::table('stock_count_lines')->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| stock_adjustments — the amendment, the CHECKs, the two backstops
|--------------------------------------------------------------------------
*/

describe('stock_adjustments schema (migration 000102)', function () {
    it('carries every docs/03 §3.12 column plus the decision-5 extension columns', function () {
        $cols = scsColumnsOf('stock_adjustments');

        $expect = [
            'stock_count_id' => 'bigint',
            'garment_id' => 'bigint',
            'adjustment_type' => 'character varying',
            'from_status' => 'character varying',
            'to_status' => 'character varying',
            'from_branch_id' => 'bigint',
            'to_branch_id' => 'bigint',
            'from_location_id' => 'bigint',
            'to_location_id' => 'bigint',
            'reason' => 'character varying',
            'submitted_by' => 'bigint',
            'approved_by' => 'bigint',
            'approved_at' => 'timestamp without time zone',
            'status' => 'character varying',
            'submitted_at' => 'timestamp without time zone',
            'rejected_by' => 'bigint',
            'rejected_at' => 'timestamp without time zone',
            'rejection_reason' => 'character varying',
            'stock_count_line_id' => 'bigint',
            'evidence_path' => 'text',
            'missing_movement_id' => 'bigint',
            'created_at' => 'timestamp without time zone',
        ];
        foreach ($expect as $name => $type) {
            expect(isset($cols[$name]))->toBeTrue("column {$name} missing");
            expect($cols[$name]->data_type)->toBe($type, "column {$name} type");
        }

        // THE AMENDMENT (decision 5): approved_by NULLABLE — a PROPOSED
        // adjustment exists before the admin decides it. reason NOT NULL.
        // status is NOT NULL DEFAULT 'pending' (the refund_status precedent
        // — decision 13 bans CLOCK defaults, not status defaults).
        expect($cols['approved_by']->is_nullable)->toBe('YES');
        expect($cols['reason']->is_nullable)->toBe('NO');
        expect($cols['status']->is_nullable)->toBe('NO')
            ->and($cols['status']->column_default)->toContain('pending');
    });

    it('accepts a PROPOSED adjustment (approved_by NULL) — the decision-5 amendment, proven by a live insert', function () {
        $id = scsInsertAdjustment(['approved_by' => null, 'approved_at' => null]);
        $row = DB::table('stock_adjustments')->where('id', $id)->first();
        expect($row->approved_by)->toBeNull()
            ->and($row->status)->toBe('pending');
    });

    it('enforces the type and status CHECK vocabularies — raw 23514', function () {
        $id = scsInsertAdjustment();

        expect(scsRejectState('UPDATE stock_adjustments SET adjustment_type = ? WHERE id = ?', ['teleport', $id]))
            ->toBe('23514');
        expect(scsRejectState('UPDATE stock_adjustments SET status = ? WHERE id = ?', ['deferred', $id]))
            ->toBe('23514');

        expect(scsCheckConstraint('stock_adjustments_type_check', 'stock_adjustments'))
            ->toContain("'status_change'")->toContain("'location_change'")
            ->toContain("'write_off'")->toContain("'restore'");
        expect(scsCheckConstraint('stock_adjustments_status_check', 'stock_adjustments'))
            ->toContain("'pending'")->toContain("'approved'")->toContain("'rejected'");
    });

    it('decides a count line EXACTLY once — the partial UNIQUE by raw 23505, with the NULL exemption control', function () {
        $countId = scsInsertCount();
        $lineId = scsInsertLine($countId);
        $first = scsInsertAdjustment(['stock_count_line_id' => $lineId, 'status' => 'approved']);
        expect($first)->toBeInt();

        // A SECOND decision on the SAME line — refused by the partial UNIQUE.
        expect(scsRejectState(
            'INSERT INTO stock_adjustments (garment_id, adjustment_type, reason, status, stock_count_line_id, created_at)
             SELECT garment_id, adjustment_type, reason, status, stock_count_line_id, created_at FROM stock_adjustments WHERE id = ?',
            [$first]
        ))->toBe('23505', 'unique_violation — a line is decided exactly once');

        // Out-of-count rows (stock_count_line_id NULL) are exempt — two coexist.
        $a = scsInsertAdjustment(['status' => 'approved']);
        $b = scsInsertAdjustment(['status' => 'rejected', 'rejection_reason' => 'not ours']);
        expect($a)->toBeInt()->and($b)->toBeInt();
        expect(scsIndexDef('uq_stock_adjustments_line_decided'))
            ->toContain('UNIQUE')->toContain('(stock_count_line_id)')
            ->toContain('WHERE (stock_count_line_id IS NOT NULL)');
    });

    it('allows ONE pending out-of-count report per garment — the partial UNIQUE by raw 23505, with the negative controls', function () {
        $garment = Garment::factory()->missing()->create();
        $first = scsInsertAdjustment(['garment_id' => $garment->id, 'adjustment_type' => 'restore', 'status' => 'pending']);
        expect($first)->toBeInt();

        // A second PENDING OUT-OF-COUNT report for the SAME garment — refused.
        expect(scsRejectState(
            'INSERT INTO stock_adjustments (garment_id, adjustment_type, reason, status, created_at)
             VALUES (?, ?, ?, ?, ?)',
            [$garment->id, 'location_change', 'second report', 'pending', now()]
        ))->toBe('23505', 'unique_violation — one undecided report per garment');

        // Control 1: a pending report for a DIFFERENT garment inserts fine.
        $otherGarment = Garment::factory()->missing()->create();
        expect(scsInsertAdjustment(['garment_id' => $otherGarment->id, 'adjustment_type' => 'restore']))->toBeInt();

        // Control 2: once the first report is DECIDED, a new pending one is fine
        // (the predicate only holds while the old row is pending).
        DB::table('stock_adjustments')->where('id', $first)->update(['status' => 'approved']);
        expect(scsInsertAdjustment(['garment_id' => $garment->id, 'adjustment_type' => 'restore']))->toBeInt();

        // Control 3: the backstop does NOT touch in-count rows — two PENDING
        // count-driven adjustments for ONE garment (different lines) coexist;
        // the predicate requires stock_count_id IS NULL.
        $countId = scsInsertCount();
        $lineA = scsInsertLine($countId);
        $lineB = scsInsertLine($countId);
        $inCountA = scsInsertAdjustment(['stock_count_id' => $countId, 'stock_count_line_id' => $lineA, 'status' => 'pending']);
        $inCountB = scsInsertAdjustment(['stock_count_id' => $countId, 'stock_count_line_id' => $lineB, 'status' => 'pending']);
        expect($inCountA)->toBeInt()->and($inCountB)->toBeInt();

        expect(scsIndexDef('uq_stock_adjustments_one_pending_report'))
            ->toContain('UNIQUE')->toContain('(garment_id)')
            ->toContain("WHERE (((status)::text = 'pending'::text) AND (stock_count_id IS NULL))");
    });

    it('RESTRICT-deletes every reference — including missing_movement_id into the append-only ledger', function () {
        $fks = scsForeignKeys('stock_adjustments');
        $restrict = [
            'stock_adjustments_stock_count_id_foreign',
            'stock_adjustments_garment_id_foreign',
            'stock_adjustments_from_branch_id_foreign',
            'stock_adjustments_to_branch_id_foreign',
            'stock_adjustments_from_location_id_foreign',
            'stock_adjustments_to_location_id_foreign',
            'stock_adjustments_submitted_by_foreign',
            'stock_adjustments_approved_by_foreign',
            'stock_adjustments_rejected_by_foreign',
            'stock_adjustments_stock_count_line_id_foreign',
            'stock_adjustments_missing_movement_id_foreign',
        ];
        foreach ($restrict as $name) {
            expect(isset($fks[$name]))->toBeTrue("FK {$name} missing");
            expect($fks[$name]->on_delete)->toBe('r', "FK {$name} must be RESTRICT");
        }
        expect((string) $fks['stock_adjustments_missing_movement_id_foreign']->ref)->toContain('inventory_movements');

        // The RESTRICT, live: a movement referenced by a recovery adjustment
        // cannot be deleted (23503 foreign_key_violation).
        $garment = Garment::factory()->missing()->create();
        $user = User::factory()->create();
        $movementId = (int) DB::table('inventory_movements')->insertGetId([
            'garment_id' => $garment->id,
            'movement_type' => InventoryMovement::TYPE_MISSING_REPORT,
            'from_status' => Garment::STATUS_AVAILABLE,
            'to_status' => Garment::STATUS_MISSING,
            'performed_by' => $user->id,
            'performed_at' => now(),
        ]);
        $adjId = scsInsertAdjustment([
            'garment_id' => $garment->id,
            'adjustment_type' => 'restore',
            'missing_movement_id' => $movementId,
        ]);
        expect(scsRejectState('DELETE FROM inventory_movements WHERE id = ?', [$movementId]))
            ->toBe('23503', 'foreign_key_violation — the ledger is append-only, referenced forever');
        expect(DB::table('stock_adjustments')->where('id', $adjId)->exists())->toBeTrue();
    });

    it('carries the docs/26 §5.1 queue and history indexes', function () {
        expect(scsIndexDef('idx_stock_adjustments_status'))->toContain('(status, submitted_at)');
        expect(scsIndexDef('idx_stock_adjustments_garment'))->toContain('(garment_id)');
    });

    it('applies NO DB-clock defaults and seeds ZERO rows', function () {
        $cols = scsColumnsOf('stock_adjustments');
        foreach (['approved_at', 'submitted_at', 'rejected_at', 'created_at'] as $ts) {
            expect($cols[$ts]->column_default)->toBeNull("column {$ts} must have NO default");
        }
        expect((int) DB::table('stock_adjustments')->count())->toBe(0);
        expect((int) DB::table('stock_counts')->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Model ↔ schema mirroring + the no-writer surface
|--------------------------------------------------------------------------
*/

describe('models mirror the schema', function () {
    it('mirrors the stock_counts vocabularies', function () {
        expect(StockCount::STATUSES)->toBe(['planned', 'in_progress', 'counted', 'submitted', 'approved', 'rejected'])
            ->and(StockCount::SCOPE_TYPES)->toBe(['full', 'selective'])
            ->and(StockCount::FREEZE_TYPES)->toBe(['none', 'full_branch', 'selective'])
            ->and(StockCount::OPEN_STATUSES)->toBe(['planned', 'in_progress', 'counted', 'submitted']);
    });

    it('mirrors the stock_count_lines vocabulary', function () {
        expect(StockCountLine::DISCREPANCY_TYPES)->toBe(['none', 'missing', 'unexpected', 'wrong_location', 'wrong_status']);
    });

    it('mirrors the stock_adjustments vocabularies', function () {
        expect(StockAdjustment::TYPES)->toBe(['status_change', 'location_change', 'write_off', 'restore'])
            ->and(StockAdjustment::STATUSES)->toBe(['pending', 'approved', 'rejected']);
    });

    it('carries NO automatic timestamps on any of the three models (docs/03 has created_at only — app-side stamping)', function () {
        expect((new StockCount)->timestamps)->toBeFalse()
            ->and((new StockCountLine)->timestamps)->toBeFalse()
            ->and((new StockAdjustment)->timestamps)->toBeFalse();
    });

    it('exposes no garment-writer surface — the models are documents, not state writers', function () {
        // The guard (tests/Unit/Architecture/GarmentWriterGuardTest) enforces
        // this mechanically against app/; this test pins the INTENT for the
        // module: the stock-control models expose no legacy mutator for
        // garment state and never reference the movement service directly
        // (the 7.2+ flows call it — the models never do).
        $forbidden = ['reserve', 'releaseReservation', 'markSold', 'markDamaged', 'markMissing', 'relocate'];
        foreach ([StockCount::class, StockCountLine::class, StockAdjustment::class] as $model) {
            $methods = get_class_methods($model);
            foreach ($forbidden as $mutator) {
                expect(in_array($mutator, $methods))->toBeFalse("{$model} must not expose {$mutator}");
            }
            expect(str_contains((string) file_get_contents((new ReflectionClass($model))->getFileName()), 'InventoryMovementService'))
                ->toBeFalse("{$model} must not call the movement service directly (flows call it — 7.2+)");
        }
    });
});
