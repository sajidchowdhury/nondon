<?php

/*
|--------------------------------------------------------------------------
| Session 5.1 — Damaged-Stock Data Model, Numbering & Policy Surface
|--------------------------------------------------------------------------
|
| The damage-report half of docs/19 §Session 5.1:
|
|  - SCHEMA CONFORMANCE: every docs/03 §3.13 column, the TWO CHECK enums
|    (the full eight-value disposition vocabulary from day one), FKs, the
|    four named indexes, report_number UNIQUE, and the docs/03
|    timestamp exactness (reported_at ONLY — no created_at/updated_at)
|    asserted against LIVE PostgreSQL;
|  - DMG-YY-NNNNN numbering: advisory offset 9000006, DOC_TYPE
|    'damage_report', sequential within FY, closed FY rejected (the
|    two-connection no-duplicate proof lives in tests/Concurrency/
|    ReturnNumberConcurrencyTest.php);
|  - ZERO BUSINESS BEHAVIOR: creating a damage report registers NOTHING
|    in inventory_movements / garment_current_stock / cash_transactions —
|    the garment is NOT re-statused by a 5.1 document write (the widened
|    damage_report movement arrives with DamageService in 5.2);
|  - the damage.* TOKEN GRANTS matrix (all roles report; supervisor +
|    admin verify; admin disposition);
|  - ROUTES: the minimal test surface — every role authorized to report
|    (the docs/05 §4.1 all-roles row); Session 5.2 replaced the explicit
|    stub contract with the REAL WF-12 flow (the data-model tests remain
|    about the model/policy surface — the flow suite is DamageReportTest);
|  - MODEL behavior: status helpers, display labels, audit wiring,
|    the deliberate ABSENCE of HasBranchScope (routing crosses branches
|    by design — docs/19 §3.5), AuditService::inferCategory evidence.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Services\AuditService;
use App\Modules\DamagedStock\Events\DamageDispositionDecided;
use App\Modules\DamagedStock\Events\DamageReported;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\DamagedStock\Services\DamageReportNumberService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use Carbon\CarbonInterface;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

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
| Helpers (file-local, dmg-prefixed to avoid cross-file collisions)
|--------------------------------------------------------------------------
*/

/**
 * Create a minimal valid damage report — the 5.1 data-model fixture.
 * The number is generated through the REAL service; the document write is
 * a plain Eloquent create that touches NO garment state (the 5.2
 * DamageService::reportDamage flow owns the widened damage_report
 * movement and the immediate sale block).
 */
function createDamageReport(Branch $branch, ?User $reporter = null, ?Garment $garment = null, array $overrides = []): DamageReport
{
    $reporter ??= salesperson($branch);
    $garment ??= availableGarmentAtBranch($branch);
    $number = DB::transaction(
        fn () => app(DamageReportNumberService::class)->generateNextDamageReportNumber(FiscalYear::active()->first())
    );

    return DamageReport::create(array_merge([
        'report_number' => $number,
        'garment_id' => $garment->id,
        'branch_id' => $branch->id,
        'reported_by' => $reporter->id,
        'damage_description' => 'Torn seam on the left shoulder',
        'status' => DamageReport::STATUS_PENDING, // set explicitly — the model has $timestamps = false and no DB-default hydration
        'disposition' => DamageReport::DISPOSITION_PENDING,
    ], $overrides));
}

/** Column metadata from information_schema: name => stdclass row. */
function dmgColumnsOf(string $table): array
{
    return collect(DB::select(
        'select column_name, data_type, character_maximum_length, is_nullable, column_default
         from information_schema.columns where table_name = ? and table_schema = ?',
        [$table, 'public']
    ))->keyBy('column_name')->all();
}

/** CHECK constraint definition (pg_get_constraintdef) by constraint name. */
function dmgCheckConstraint(string $name, string $table): ?string
{
    $row = DB::selectOne(
        "select pg_get_constraintdef(oid) as def from pg_constraint
         where contype = 'c' and conname = ? and conrelid = ?::regclass",
        [$name, $table]
    );

    return $row?->def;
}

/** Index definition from pg_indexes by index name (null when absent). */
function dmgIndexDef(string $name): ?string
{
    $row = DB::selectOne('select indexdef from pg_indexes where indexname = ?', [$name]);

    return $row?->indexdef;
}

/** Foreign keys on a table: conname => {ref, on_delete}. */
function dmgForeignKeys(string $table): array
{
    return collect(DB::select(
        "select conname, confrelid::regclass as ref, confdeltype
         from pg_constraint where contype = 'f' and conrelid = ?::regclass",
        [$table]
    ))->keyBy('conname')->all();
}

/*
|--------------------------------------------------------------------------
| Schema conformance — docs/03 §3.13 (live PostgreSQL)
|--------------------------------------------------------------------------
*/

describe('schema conformance — damage_reports table', function () {
    it('has every docs/03 §3.13 column with the documented type and nullability', function () {
        $cols = dmgColumnsOf('damage_reports');

        expect($cols)->toHaveKeys([
            'id', 'report_number', 'garment_id', 'branch_id', 'reported_by',
            'reported_at', 'damage_description', 'evidence_path', 'verified_by',
            'verified_at', 'disposition', 'disposition_by', 'disposition_at',
            'disposition_notes', 'status',
        ]);

        expect($cols['report_number']->data_type)->toBe('character varying')
            ->and($cols['report_number']->character_maximum_length)->toBe(50)
            ->and($cols['garment_id']->is_nullable)->toBe('NO')
            ->and($cols['branch_id']->is_nullable)->toBe('NO')
            ->and($cols['reported_by']->is_nullable)->toBe('NO')
            ->and($cols['damage_description']->data_type)->toBe('text')
            ->and($cols['damage_description']->is_nullable)->toBe('NO')
            ->and($cols['evidence_path']->data_type)->toBe('text')
            ->and($cols['evidence_path']->is_nullable)->toBe('YES')
            ->and($cols['verified_by']->is_nullable)->toBe('YES')
            ->and($cols['disposition_by']->is_nullable)->toBe('YES')
            ->and($cols['disposition_notes']->data_type)->toBe('text')
            ->and($cols['disposition_notes']->is_nullable)->toBe('YES');
    });

    it('has reported_at ONLY — docs/03 §3.13 defines no created_at/updated_at', function () {
        $cols = dmgColumnsOf('damage_reports');

        expect($cols)->toHaveKey('reported_at')
            ->and($cols)->not()->toHaveKey('created_at')
            ->and($cols)->not()->toHaveKey('updated_at');
    });

    it('enforces the full eight-value disposition CHECK from day one', function () {
        $check = dmgCheckConstraint('damage_reports_disposition_check', 'damage_reports');

        expect($check)->not()->toBeNull();
        foreach (DamageReport::DISPOSITIONS as $value) {
            expect($check)->toContain($value);
        }
    });

    it('enforces the four-value lifecycle status CHECK with the pending default', function () {
        $check = dmgCheckConstraint('damage_reports_status_check', 'damage_reports');
        $cols = dmgColumnsOf('damage_reports');

        expect($check)->not()->toBeNull()
            ->and($check)->toContain('pending')
            ->and($check)->toContain('verified')
            ->and($check)->toContain('inspected')
            ->and($check)->toContain('disposed')
            ->and($cols['status']->column_default)->toContain('pending')
            ->and($cols['disposition']->column_default)->toContain('pending');
    });

    it('carries the named indexes from the docs/20 §5.1 binding plan', function () {
        expect(dmgIndexDef('idx_damage_reports_garment'))->toContain('(garment_id)')
            ->and(dmgIndexDef('idx_damage_reports_branch_status'))->toContain('(branch_id, status)')
            ->and(dmgIndexDef('idx_damage_reports_reported_at'))->toContain('(reported_at)')
            ->and(dmgIndexDef('idx_damage_reports_disposition'))->toContain('(disposition)')
            ->and(dmgIndexDef('damage_reports_report_number_unique'))->not()->toBeNull();
    });

    it('wires the FKs — garment, branch, and three user columns', function () {
        $fks = dmgForeignKeys('damage_reports');

        expect($fks['damage_reports_garment_id_foreign']->ref)->toBe('garments')
            ->and($fks['damage_reports_garment_id_foreign']->confdeltype)->toBe('r', 'historical damage records restrict garment deletion')
            ->and($fks['damage_reports_branch_id_foreign']->ref)->toBe('branches')
            ->and($fks['damage_reports_reported_by_foreign']->ref)->toBe('users')
            ->and($fks['damage_reports_verified_by_foreign']->ref)->toBe('users')
            ->and($fks['damage_reports_disposition_by_foreign']->ref)->toBe('users');
    });
});

/*
|--------------------------------------------------------------------------
| DMG numbering — advisory-lock offset 9000006
|--------------------------------------------------------------------------
*/

describe('DMG number generation — advisory offset 9000006', function () {
    it('generates DMG-YY-NNNNN numbers sequentially within the fiscal year', function () {
        $first = DB::transaction(fn () => app(DamageReportNumberService::class)->generateNextDamageReportNumber($this->fiscalYear));
        $second = DB::transaction(fn () => app(DamageReportNumberService::class)->generateNextDamageReportNumber($this->fiscalYear));

        expect($first)->toMatch('/^DMG-\d{2}-00001$/')
            ->and($second)->toMatch('/^DMG-\d{2}-00002$/')
            ->and($first)->not()->toBe($second);
    });

    it('documents the offset registry in constants — 9000006 is DMG, DOC_TYPE damage_report', function () {
        expect(DamageReportNumberService::LOCK_OFFSET)->toBe(9000006)
            ->and(DamageReportNumberService::DOC_TYPE)->toBe('damage_report')
            ->and(DamageReportNumberService::PREFIX)->toBe('DMG');
    });

    it('rejects number generation for a closed fiscal year', function () {
        FiscalYear::query()->update(['is_active' => false, 'is_closed' => true]);
        $closed = FiscalYear::first();

        try {
            DB::transaction(fn () => app(DamageReportNumberService::class)->generateNextDamageReportNumber($closed));
            $this->fail('Expected ValidationException (closed fiscal year)');
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKey('fiscal_year')
                ->and($e->errors()['fiscal_year'][0])->toContain('closed');
        }

        expect(DB::table('document_sequences')->where('doc_type', 'damage_report')->count())->toBe(0, 'a rejected generation burns no counter');
    });
});

/*
|--------------------------------------------------------------------------
| Zero business behavior — the create-is-inert contract
|--------------------------------------------------------------------------
*/

describe('zero business behavior — the create-is-inert contract', function () {
    it('registers NOTHING in inventory_movements, garment_current_stock, or cash_transactions when a report is created', function () {
        $garment = availableGarmentAtBranch($this->b1);
        $clearanceGarment = availableGarmentAtBranch($this->b1);
        // Simulation: place a garment on clearance (a state only
        // InventoryMovementService::clearance_mark can produce from 5.3 —
        // the 5.1 data-model test may simulate it, like every documented
        // simulation in this suite).
        $clearanceGarment->update(['current_status' => Garment::STATUS_CLEARANCE]);
        GarmentCurrentStock::where('garment_id', $clearanceGarment->id)->update(['current_status' => Garment::STATUS_CLEARANCE]);

        $movementsBefore = InventoryMovement::count();
        $cashBefore = DB::table('cash_transactions')->count();

        $report = createDamageReport($this->b1, null, $garment);
        // A clearance-stock report (the 5.2 widening's second from-status)
        // is equally inert at the data-model layer.
        $clearanceReport = createDamageReport($this->b1, null, $clearanceGarment);

        expect($report->status)->toBe(DamageReport::STATUS_PENDING)
            ->and($report->disposition)->toBe(DamageReport::DISPOSITION_PENDING)
            ->and($clearanceReport->status)->toBe(DamageReport::STATUS_PENDING)
            ->and(InventoryMovement::count())->toBe($movementsBefore, 'no movement rows — the widened damage_report registration is 5.2 work')
            ->and(DB::table('cash_transactions')->count())->toBe($cashBefore)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE, 'the immediate sale block is the 5.2 service flow, not a document write')
            ->and($clearanceGarment->fresh()->current_status)->toBe(Garment::STATUS_CLEARANCE);
    });

    it('does NOT re-scope reads by branch — the deliberate absence of HasBranchScope (routing crosses branches)', function () {
        $b1Report = createDamageReport($this->b1);
        $b2Report = createDamageReport($this->b2);

        // A B1 salesperson reads the model directly: BOTH reports are
        // visible — damaged-garment routing goes branch → Main Branch BY
        // DESIGN, so the damage module scopes by custody state (per-session
        // read surfaces in 5.8), not by reporting branch.
        $this->actingAs(salesperson($this->b1));
        expect(DamageReport::count())->toBe(2)
            ->and(DamageReport::pluck('id'))->toContain($b1Report->id)
            ->and(DamageReport::pluck('id'))->toContain($b2Report->id);
    });
});

/*
|--------------------------------------------------------------------------
| Routes — the minimal test surface, policy wiring end-to-end
|--------------------------------------------------------------------------
*/

describe('routes — policy wiring end-to-end', function () {
    it('gates GET /damage-reports by viewAny — every damage.* holder can view', function () {
        $cases = [
            [adminUser(), 200],
            [supervisor($this->b1), 200],
            [salesperson($this->b1), 200],
            [onlineTeamMember(), 200],
            [onlineSupervisor(), 200],
        ];

        foreach ($cases as [$user, $status]) {
            $this->actingAs($user);
            $response = $this->getJson('/damage-reports');
            expect($response->status())->toBe($status, (string) $user->id);
        }
    });

    it('gates POST /damage-reports by report — ALL five roles authorized (docs/05 §4.1 all-roles row)', function () {
        // Session 5.2 replaced the 5.1 stub body with the REAL flow, so an
        // authorized caller with an EMPTY payload now passes the policy and
        // hits validation (422) — the policy passage per role is what this
        // test proves (an unauthorized caller would get 403 BEFORE
        // validation; all five roles hold damage.report).
        $cases = [
            [adminUser(), 422],
            [supervisor($this->b1), 422],
            [salesperson($this->b1), 422],
            [onlineTeamMember(), 422],
            [onlineSupervisor(), 422],
        ];

        foreach ($cases as [$user, $status]) {
            $this->actingAs($user);
            $response = $this->postJson('/damage-reports');
            expect($response->status())->toBe($status, (string) $user->id);
        }
    });

    it('runs the REAL WF-12 flow through the authorized POST — Session 5.2 replaced the 5.1 stub (201 + document + immediate block)', function () {
        $this->actingAs(salesperson($this->b1));
        $garment = availableGarmentAtBranch($this->b1);

        $response = $this->postJson('/damage-reports', [
            'garment_id' => $garment->id,
            'damage_description' => 'Torn seam on the left shoulder',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('report.status', DamageReport::STATUS_PENDING)
            ->assertJsonPath('report.garment_current_status', Garment::STATUS_DAMAGED);

        expect(DamageReport::count())->toBe(1, 'the real flow creates the document')
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_DAMAGE_REPORT)->count())->toBe(1, 'the widened movement is recorded')
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED, 'the immediate sale block landed')
            ->and(DB::table('document_sequences')->where('doc_type', 'damage_report')->value('current_seq'))->toBe(1, 'the DMG serial was consumed by a COMMITTED report');
    });
});

/*
|--------------------------------------------------------------------------
| Model behavior — DamageReport
|--------------------------------------------------------------------------
*/

describe('model behavior — DamageReport', function () {
    it('exposes the lifecycle status helpers (pending → verified → inspected → disposed)', function () {
        $report = createDamageReport($this->b1);

        expect($report->isPending())->toBeTrue()
            ->and($report->isVerified())->toBeFalse()
            ->and($report->isInspected())->toBeFalse()
            ->and($report->isDisposed())->toBeFalse();

        $report->update(['status' => DamageReport::STATUS_VERIFIED]);
        expect($report->isVerified())->toBeTrue()->and($report->isPending())->toBeFalse();

        $report->update(['status' => DamageReport::STATUS_INSPECTED]);
        expect($report->isInspected())->toBeTrue();

        $report->update(['status' => DamageReport::STATUS_DISPOSED]);
        expect($report->isDisposed())->toBeTrue();
    });

    it('writes audit rows with the damage_report prefix and the damaged_stock category', function () {
        $this->actingAs(salesperson($this->b1));

        $report = createDamageReport($this->b1);

        $log = AuditLog::where('action', 'damage_report.create')->latest('id')->first();
        expect($log)->not()->toBeNull()
            ->and($log->category)->toBe('damaged_stock', 'the auditCategory wiring')
            ->and($log->reference_id)->toBe($report->id);
    });

    it('routes service-level damage.* and return.* actions into the right audit categories (inferCategory evidence)', function () {
        $service = app(AuditService::class);

        $verify = $service->log('damage.verify');
        $decide = $service->log('damage.disposition');
        $complete = $service->log('return.completed');

        expect($verify->category)->toBe('damaged_stock')
            ->and($decide->category)->toBe('damaged_stock')
            ->and($complete->category)->toBe('returns');
    });

    it('resolves the garment, branch, reporter, verifier and dispositioner relations', function () {
        $garment = availableGarmentAtBranch($this->b1);
        $reporter = salesperson($this->b1);
        $report = createDamageReport($this->b1, $reporter, $garment, [
            'verified_by' => supervisor($this->b1)->id,
            'verified_at' => now(),
            'disposition' => DamageReport::DISPOSITION_SEND_TO_MAIN,
            'disposition_by' => adminUser()->id,
            'disposition_at' => now(),
        ]);

        expect($report->garment->id)->toBe($garment->id)
            ->and($report->branch->id)->toBe($this->b1->id)
            ->and($report->reporter->id)->toBe($reporter->id)
            ->and($report->verifier)->toBeInstanceOf(User::class)
            ->and($report->dispositionBy)->toBeInstanceOf(User::class)
            ->and($report->statusLabels()[DamageReport::STATUS_PENDING])->toBe('Pending')
            ->and($report->dispositionLabels()[DamageReport::DISPOSITION_SEND_TO_MAIN])->toBe('Send to Main Branch')
            ->and($report->dispositionLabels()[DamageReport::DISPOSITION_REJECTED_BY_SUPPLIER])->toBe('Rejected by supplier');
    });

    it('records reported_at from the DB default without touching timestamps ($timestamps = false)', function () {
        $report = createDamageReport($this->b1);

        // reported_at carries the DB DEFAULT CURRENT_TIMESTAMP — the column
        // is omitted from the INSERT, so only the persisted row has it
        // (Eloquent does not hydrate server defaults into the in-memory
        // instance).
        expect($report->timestamps)->toBeFalse()
            ->and($report->fresh()->reported_at)->not()->toBeNull()
            ->and($report->fresh()->reported_at)->toBeInstanceOf(CarbonInterface::class);
    });
});

/*
|--------------------------------------------------------------------------
| Events — payload shapes + the dispatch-after-commit contract
|--------------------------------------------------------------------------
*/

describe('events — payload shapes and the ADR-021 contract', function () {
    it('carries ids and the decision as the payload (not models)', function () {
        $reported = new DamageReported(reportId: 61, garmentId: 88, branchId: 3);
        expect($reported->reportId)->toBe(61)
            ->and($reported->garmentId)->toBe(88)
            ->and($reported->branchId)->toBe(3);

        $decided = new DamageDispositionDecided(reportId: 61, disposition: DamageReport::DISPOSITION_RETURN_TO_SUPPLIER, decidedBy: 1);
        expect($decided->disposition)->toBe('return_to_supplier')
            ->and($decided->decidedBy)->toBe(1);
    });

    it('fires the sanctioned commit-then-dispatch pattern exactly once', function () {
        Event::fake();
        $garment = availableGarmentAtBranch($this->b1);

        $committed = DB::transaction(fn () => createDamageReport($this->b1, null, $garment));
        event(new DamageReported(reportId: $committed->id, garmentId: $garment->id, branchId: $this->b1->id));

        Event::assertDispatchedTimes(DamageReported::class, 1);
        Event::assertDispatched(DamageReported::class, fn (DamageReported $e) => $e->reportId === $committed->id && $e->garmentId === $garment->id && $e->branchId === $this->b1->id);
    });
});
