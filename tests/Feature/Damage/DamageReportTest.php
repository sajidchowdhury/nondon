<?php

/*
|--------------------------------------------------------------------------
| Session 5.2 — DamageReportTest: the WF-12 steps 1-3 core service
|--------------------------------------------------------------------------
|
| The damage-report lifecycle from floor report to Main-Branch custody:
|
|  - reportDamage()  — the IMMEDIATE SALE BLOCK: one transaction (lock →
|    re-verify AFTER the lock → DMG number → report row → widened
|    damage_report movement → audit), DamageReported only after commit;
|  - the WIDENED damage_report governance — floor stock AND clearance stock
|    are damage-reportable; reserved/sold/in_transit/under_inspection/
|    missing/frozen/disposed/returned_to_supplier are NOT (rejected with the
|    status named, ZERO rows written — the 3.12 rejection-test shape);
|  - the block is IMMEDIATE and TOTAL: POS complete() throws
|    GarmentNotAvailableException (damaged named), the online availability
|    query and the cross-branch browser exclude the garment from the
|    instant of commit;
|  - verifyDamage() — the supervisor's signed hand-off: a FACT record
|    (pending → verified + verified_by/at), NO stock event, findings in the
|    audit trail; permission matrix + double-verify state guard;
|  - routeToMain() — the submission fact (disposition = send_to_main): the
|    HONEST-CUSTODY model — the garment stays damaged at the reporting
|    branch, zero movement rows (docs/19 §3.7 decision 8, docs/20 §4.2);
|  - zero side effects on EVERY rejection path (atomicity: a mid-transaction
|    failure after the report row exists destroys everything — savepoint
|    semantics — and no serial is consumed);
|  - fiscal-year boundary: a closed FY rejects the report.
|
| The REAL two-connection contention proofs (POS-vs-report race, double
| report, report-vs-reservation) live in tests/Concurrency/
| DamageReportConcurrencyTest.php.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\DamagedStock\Events\DamageReported;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\DamagedStock\Services\DamageService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Http\Livewire\Stock\CrossBranchStockBrowser;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Inventory\Services\StockQueryService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Sales\Exceptions\GarmentNotAvailableException;
use App\Modules\Sales\Services\SaleService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->onlineBranch = Branch::where('is_online_channel', true)->first();

    $this->service = app(DamageService::class);
});

/*
|--------------------------------------------------------------------------
| Helpers (file-local, rep-prefixed to avoid cross-file collisions)
|--------------------------------------------------------------------------
*/

/** Place a garment on clearance the way 5.3's clearance_mark movement will
 * (a documented simulation — the 5.1 data-model test established it). */
function repClearanceGarment(Branch $branch): Garment
{
    $garment = availableGarmentAtBranch($branch);
    $garment->update(['current_status' => Garment::STATUS_CLEARANCE, 'is_clearance' => true]);
    GarmentCurrentStock::where('garment_id', $garment->id)->update(['current_status' => Garment::STATUS_CLEARANCE]);

    return $garment->fresh();
}

/** Put a garment into an arbitrary non-reportable status (simulation — the
 * factory + projection sync, the InventoryMovementValidationTest shape). */
function repGarmentInStatus(Branch $branch, string $status): Garment
{
    $garment = availableGarmentAtBranch($branch);
    $garment->update(['current_status' => $status]);
    GarmentCurrentStock::where('garment_id', $garment->id)->update(['current_status' => $status]);

    return $garment->fresh();
}

/** The three-way assert: ledger row + garment + projection all agree on
 * damaged AT the given branch. */
function repExpectThreeWayDamaged(Garment $garment, int $branchId, int $reportId): void
{
    $movement = InventoryMovement::where('garment_id', $garment->id)
        ->where('movement_type', InventoryMovement::TYPE_DAMAGE_REPORT)
        ->latest('id')->first();

    expect($movement)->not()->toBeNull('the widened damage_report movement is in the ledger')
        ->and($movement->from_status)->toBeIn([Garment::STATUS_AVAILABLE, Garment::STATUS_CLEARANCE])
        ->and($movement->to_status)->toBe(Garment::STATUS_DAMAGED)
        ->and($movement->reference_type)->toBe('damage_report')
        ->and($movement->reference_id)->toBe($reportId)
        ->and($movement->to_branch_id)->toBe($branchId, 'damaged AT the reporting branch — no custody change')
        ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
        ->and($garment->fresh()->current_branch_id)->toBe($branchId)
        ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe(Garment::STATUS_DAMAGED)
        ->and(GarmentCurrentStock::find($garment->id)->current_branch_id)->toBe($branchId);
}

/** Zero-side-effects assertion on a rejected report: no movement, no report
 * row, no audit row, garment + projection untouched, no serial consumed. */
function repExpectZeroSideEffects(Garment $garment, string $statusBefore): void
{
    expect(InventoryMovement::where('garment_id', $garment->id)
        ->where('movement_type', InventoryMovement::TYPE_DAMAGE_REPORT)->exists())->toBeFalse()
        ->and(DamageReport::where('garment_id', $garment->id)->exists())->toBeFalse()
        ->and(AuditLog::where('action', 'damage.report')->exists())->toBeFalse()
        ->and($garment->fresh()->current_status)->toBe($statusBefore)
        ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe($statusBefore)
        ->and(DB::table('document_sequences')->where('doc_type', 'damage_report')->count())->toBe(0, 'a rejected report burns no serial');
}

/*
|--------------------------------------------------------------------------
| The widening contract — single source of truth with the movement map
|--------------------------------------------------------------------------
*/

describe('the damage_report governance widening (Session 5.2 registration; Session 5.3 union)', function () {
    it('the damage_report movement map is EXACTLY the union of the report path and the supplier-rejection loop — the drift guard', function () {
        $map = (new ReflectionClass(InventoryMovementService::class))
            ->getConstant('ALLOWED_FROM_STATUSES');

        // Session 5.2: reportDamage starts from available|clearance (the
        // widened floor rule). Session 5.3: the supplier-rejection loop
        // (recordSupplierRejection) owns returned_to_supplier → damaged —
        // the ONLY writer of that transition. The map entry is the union of
        // the two entry paths, no more, no less.
        expect($map[InventoryMovement::TYPE_DAMAGE_REPORT])
            ->toBe([
                ...DamageService::REPORTABLE_STATUSES,
                ...DamageService::SUPPLIER_REJECTION_STATUSES,
            ])
            ->and(DamageService::REPORTABLE_STATUSES)->toBe([
                Garment::STATUS_AVAILABLE,
                Garment::STATUS_CLEARANCE,
            ], 'floor stock AND clearance stock are damage-reportable (POS sells clearance)')
            ->and(DamageService::SUPPLIER_REJECTION_STATUSES)->toBe([
                Garment::STATUS_RETURNED_TO_SUPPLIER,
            ], 'the supplier-rejection re-entry is the Session 5.3 widening');
    });
});

/*
|--------------------------------------------------------------------------
| reportDamage — the happy paths (available + the widened clearance)
|--------------------------------------------------------------------------
*/

describe('reportDamage — the immediate sale block (WF-12 step 1)', function () {
    it('reports an available garment damaged — ledger + garment + projection three-way, report row correct, audit + event', function () {
        Event::fake([DamageReported::class]);

        $reporter = salesperson($this->b1);
        $this->actingAs($reporter);
        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($this->b1, $product);

        $report = $this->service->reportDamage($garment, $reporter, 'Torn seam on the left shoulder', 'evidence/dmg-1.jpg');

        // The report row: DMG-YY-NNNNN, pending, the garment's CURRENT branch,
        // the reporter recorded, evidence preserved.
        expect($report->status)->toBe(DamageReport::STATUS_PENDING)
            ->and($report->disposition)->toBe(DamageReport::DISPOSITION_PENDING)
            ->and($report->report_number)->toMatch('/^DMG-\d{2}-\d{5}$/')
            ->and($report->branch_id)->toBe($this->b1->id, 'branch_id is the garment\'s current branch')
            ->and($report->reported_by)->toBe($reporter->id)
            ->and($report->damage_description)->toBe('Torn seam on the left shoulder')
            ->and($report->evidence_path)->toBe('evidence/dmg-1.jpg');

        // The three-way immediate block.
        repExpectThreeWayDamaged($garment, $this->b1->id, $report->id);

        // Audit INSIDE the transaction: damage.report, category damaged_stock,
        // the actor, the reference, the status flip recorded.
        $log = AuditLog::where('action', 'damage.report')->latest('id')->first();
        expect($log)->not()->toBeNull()
            ->and($log->category)->toBe('damaged_stock')
            ->and($log->reference_type)->toBe('damage_report')
            ->and($log->reference_id)->toBe($report->id)
            ->and($log->user_id)->toBe($reporter->id)
            ->and($log->new_values['garment_status'])->toBe(Garment::STATUS_DAMAGED)
            ->and($log->new_values['report_number'])->toBe($report->report_number);

        // The domain event fired exactly once, AFTER commit, with ids.
        Event::assertDispatchedTimes(DamageReported::class, 1);
        Event::assertDispatched(DamageReported::class, fn (DamageReported $e) => $e->reportId === $report->id
            && $e->garmentId === $garment->id
            && $e->branchId === $this->b1->id);
    });

    it('reports a CLEARANCE garment damaged — the widened rule; POS then rejects the damaged garment', function () {
        Event::fake([DamageReported::class]);

        $reporter = salesperson($this->b1);
        $this->actingAs($reporter);
        $garment = repClearanceGarment($this->b1);
        expect($garment->canBeSold())->toBeTrue('clearance stock is sellable — that is why it must be blockable');

        $report = $this->service->reportDamage($garment, $reporter, 'Fabric pill and torn lining');

        repExpectThreeWayDamaged($garment, $this->b1->id, $report->id);
        expect($report->fresh()->branch_id)->toBe($this->b1->id);

        // The block holds against the POS contract: canBeSold() is false NOW.
        expect($garment->fresh()->canBeSold())->toBeFalse('damaged is in NON_SALEABLE_STATUSES');

        Event::assertDispatchedTimes(DamageReported::class, 1);
    });
});

/*
|--------------------------------------------------------------------------
| The immediate block is TOTAL — POS, online availability, browser
|--------------------------------------------------------------------------
*/

describe('the immediate block — POS, online availability, cross-branch browser', function () {
    it('rejects a POS sale of the damaged garment with the damaged status named (GarmentNotAvailableException)', function () {
        $reporter = salesperson($this->b1);
        $this->actingAs($reporter);
        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($this->b1, $product);
        $this->service->reportDamage($garment, $reporter, 'Zipper jammed');

        $salesperson = salesperson($this->b1);
        $this->actingAs($salesperson);

        try {
            app(SaleService::class)->complete($salesperson, $this->b1, [
                'sale_type' => 'retail',
                'items' => [['garment_id' => $garment->id]],
                'payments' => [['method' => 'cash', 'amount' => 1000]],
            ]);
            $this->fail('POS must not sell a damaged garment');
        } catch (GarmentNotAvailableException $e) {
            expect($e->garmentId)->toBe($garment->id)
                ->and($e->currentStatus)->toBe(Garment::STATUS_DAMAGED, 'the damaged status is named in the rejection payload')
                ->and($e->toPayload()['current_status'])->toBe(Garment::STATUS_DAMAGED);
        }

        // Zero invoice rows: the sale never happened.
        expect(DB::table('sale_invoices')->count())->toBe(0)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_SALE)->count())->toBe(0);
    });

    it('excludes the damaged garment from the online availability query and the cross-branch browser from the instant of commit', function () {
        $reporter = salesperson($this->b1);
        $this->actingAs($reporter);
        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($this->b1, $product);

        // Before the report, the garment IS in both read surfaces.
        $byBranch = app(StockQueryService::class)->getStockForProduct($product, null);
        expect($byBranch->get($this->b1->id)?->count())->toBe(1);

        $this->service->reportDamage($garment, $reporter, 'Colour run');

        // Online availability (the sourcing recommendation query surface):
        // the damaged garment is gone from the branch's sellable stock.
        $after = app(StockQueryService::class)->getStockForProduct($product, null);
        expect($after->get($this->b1->id)?->count() ?? 0)->toBe(0, 'the online availability path excludes the damaged garment');

        // Cross-branch browser (the stock UI aggregate): the damaged garment
        // leaves the tracked buckets — all three views agree (the R3 oracle's
        // damage case also lives in ProjectionConsistencyTest).
        $rows = app(CrossBranchStockBrowser::class)->aggregateRows()
            ->firstWhere('product_id', $product->id);
        if ($rows !== null) {
            expect((int) $rows->available_count)->toBe(0, 'the browser aggregate no longer counts the damaged garment');
        } else {
            expect(true)->toBeTrue('no bucket remains for the product at all — equally excluded');
        }
    });
});

/*
|--------------------------------------------------------------------------
| The state machine — every non-reportable from-status, zero side effects
|--------------------------------------------------------------------------
*/

describe('damage report rejections — the non-reportable statuses (zero rows written)', function () {
    // reserved/sold/in_transit/under_inspection/missing/frozen/disposed/
    // returned_to_supplier — every NON_SALEABLE status except damaged
    // (a damaged garment already has its report; the double-report guard
    // rejects it the same way).
    $rejected = [
        Garment::STATUS_RESERVED,
        Garment::STATUS_SOLD,
        Garment::STATUS_IN_TRANSIT,
        Garment::STATUS_UNDER_INSPECTION,
        Garment::STATUS_MISSING,
        Garment::STATUS_FROZEN,
        Garment::STATUS_DISPOSED,
        Garment::STATUS_RETURNED_TO_SUPPLIER,
        Garment::STATUS_DAMAGED,
    ];

    foreach ($rejected as $status) {
        it("rejects a damage report on a {$status} garment — the status named, zero rows", function () use ($status) {
            $reporter = salesperson($this->b1);
            $this->actingAs($reporter);
            $garment = repGarmentInStatus($this->b1, $status);

            try {
                $this->service->reportDamage($garment, $reporter, 'Should be rejected');
                $this->fail("Expected ValidationException for a {$status} garment");
            } catch (ValidationException $e) {
                $message = collect($e->errors())->flatten()->first();
                expect($message)->toContain($status); // the rejection names the committed status
            }

            repExpectZeroSideEffects($garment, $status);
        });
    }
});

/*
|--------------------------------------------------------------------------
| Permissions — the service-level matrix
|--------------------------------------------------------------------------
*/

describe('permissions — service-level matrix (docs/05 §4.1)', function () {
    it('refuses reportDamage to a user without damage.report (role-less) with zero side effects', function () {
        $roleless = User::factory()->forBranch($this->b1)->create();
        $garment = availableGarmentAtBranch($this->b1);

        expect(fn () => $this->service->reportDamage($garment, $roleless, 'No permission'))
            ->toThrow(AuthorizationException::class);

        repExpectZeroSideEffects($garment, Garment::STATUS_AVAILABLE);
    });

    it('refuses verifyDamage to a salesperson (no damage.verify token)', function () {
        $reporter = salesperson($this->b1);
        $this->actingAs($reporter);
        $garment = availableGarmentAtBranch($this->b1);
        $report = $this->service->reportDamage($garment, $reporter, 'Broken strap');

        $salesperson = salesperson($this->b1);

        expect(fn () => $this->service->verifyDamage($report->fresh(), $salesperson, 'not allowed'))
            ->toThrow(AuthorizationException::class);

        expect($report->fresh()->status)->toBe(DamageReport::STATUS_PENDING)
            ->and($report->fresh()->verified_by)->toBeNull();
    });

    it('refuses verifyDamage to a supervisor of ANOTHER branch (own-branch scope) — admin is exempt', function () {
        $reporter = salesperson($this->b1);
        $this->actingAs($reporter);
        $garment = availableGarmentAtBranch($this->b1);
        $report = $this->service->reportDamage($garment, $reporter, 'Broken strap');

        // B2 supervisor: right token, wrong branch.
        expect(fn () => $this->service->verifyDamage($report->fresh(), supervisor($this->b2), 'wrong branch'))
            ->toThrow(AuthorizationException::class);
        expect($report->fresh()->status)->toBe(DamageReport::STATUS_PENDING);

        // Admin: all-branch authority verifies a B1 report.
        $admin = adminUser();
        $verified = $this->service->verifyDamage($report->fresh(), $admin, 'admin verified');
        expect($verified->status)->toBe(DamageReport::STATUS_VERIFIED)
            ->and($verified->verified_by)->toBe($admin->id);
    });
});

/*
|--------------------------------------------------------------------------
| verifyDamage — the fact record (WF-12 step 2)
|--------------------------------------------------------------------------
*/

describe('verifyDamage — the supervisor\'s signed hand-off (fact, not stock)', function () {
    it('verifies a pending report: pending → verified with verified_by/at, ZERO movement rows (fact-vs-stock separation), audit with findings', function () {
        $reporter = salesperson($this->b1);
        $this->actingAs($reporter);
        $garment = availableGarmentAtBranch($this->b1);
        $report = $this->service->reportDamage($garment, $reporter, 'Torn seam');
        expect($report->fresh()->status)->toBe(DamageReport::STATUS_PENDING);

        $movementsBefore = InventoryMovement::where('garment_id', $garment->id)->count();

        $supervisor = supervisor($this->b1);
        $this->actingAs($supervisor);
        $verified = $this->service->verifyDamage($report->fresh(), $supervisor, 'Physically confirmed: seam torn, garment unsaleable');

        expect($verified->status)->toBe(DamageReport::STATUS_VERIFIED)
            ->and($verified->verified_by)->toBe($supervisor->id)
            ->and($verified->verified_at)->not()->toBeNull();

        // FACT VS STOCK: verification recorded ZERO movement rows — the
        // garment's ledger state is exactly what the report left it at.
        expect(InventoryMovement::where('garment_id', $garment->id)->count())->toBe($movementsBefore)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_DAMAGE_REPORT)->count())->toBe(1)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe(Garment::STATUS_DAMAGED);

        // The findings live in the audit trail (damage.verify).
        $log = AuditLog::where('action', 'damage.verify')->latest('id')->first();
        expect($log)->not()->toBeNull()
            ->and($log->category)->toBe('damaged_stock')
            ->and($log->reference_id)->toBe($report->id)
            ->and($log->user_id)->toBe($supervisor->id)
            ->and($log->new_values['verification_notes'])->toBe('Physically confirmed: seam torn, garment unsaleable')
            ->and($log->reason)->toBe('Physically confirmed: seam torn, garment unsaleable');
    });

    it('rejects a double verify (state guard) with zero side effects', function () {
        $reporter = salesperson($this->b1);
        $this->actingAs($reporter);
        $garment = availableGarmentAtBranch($this->b1);
        $report = $this->service->reportDamage($garment, $reporter, 'Torn seam');

        $supervisor = supervisor($this->b1);
        $first = $this->service->verifyDamage($report->fresh(), $supervisor, 'first verification');
        expect($first->status)->toBe(DamageReport::STATUS_VERIFIED);

        // The second verification attempt: rejected, nothing changed.
        try {
            $this->service->verifyDamage($report->fresh(), $supervisor, 'second attempt');
            $this->fail('Expected ValidationException on double verify');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain('verified'); // the rejection names the current status
        }

        expect($report->fresh()->verified_by)->toBe($supervisor->id, 'the FIRST verifier is unchanged')
            ->and(AuditLog::where('action', 'damage.verify')->count())->toBe(1, 'no second audit row from the rejected verify');
    });
});

/*
|--------------------------------------------------------------------------
| routeToMain — the honest-custody model (WF-12 step 3)
|--------------------------------------------------------------------------
*/

describe('routeToMain — the submission fact (docs/20 §4.2 crux B)', function () {
    it('routes a verified report to Main: disposition = send_to_main, the garment STAYS damaged at the reporting branch, zero movement rows, audit complete', function () {
        $reporter = salesperson($this->b1);
        $this->actingAs($reporter);
        $garment = availableGarmentAtBranch($this->b1);
        $report = $this->service->reportDamage($garment, $reporter, 'Broken zipper');

        $supervisor = supervisor($this->b1);
        $this->service->verifyDamage($report->fresh(), $supervisor, 'Confirmed');

        $movementsBefore = InventoryMovement::count();

        $routed = $this->service->routeToMain($report->fresh(), $supervisor);

        // The submission fact.
        expect($routed->disposition)->toBe(DamageReport::DISPOSITION_SEND_TO_MAIN)
            ->and($routed->status)->toBe(DamageReport::STATUS_VERIFIED, 'routing does not change the report lifecycle — inspection does (5.3)')
            ->and($routed->disposition_by)->toBeNull('disposition_by/at are the ADMIN\'s decision columns (5.3); routing is carried by verified_by + audit');

        // THE HONEST-CUSTODY MODEL: no invented in-transit state — the
        // garment stays damaged AT the reporting branch.
        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and($garment->fresh()->current_branch_id)->toBe($this->b1->id)
            ->and(InventoryMovement::count())->toBe($movementsBefore, 'routing recorded ZERO movement rows — custody changes hands in 5.3');

        // Audit complete.
        $log = AuditLog::where('action', 'damage.route')->latest('id')->first();
        expect($log)->not()->toBeNull()
            ->and($log->category)->toBe('damaged_stock')
            ->and($log->reference_id)->toBe($report->id)
            ->and($log->user_id)->toBe($supervisor->id)
            ->and($log->new_values['disposition'])->toBe(DamageReport::DISPOSITION_SEND_TO_MAIN)
            ->and($log->previous_values['disposition'])->toBe(DamageReport::DISPOSITION_PENDING);
    });

    it('refuses to route a PENDING report (routing without the signed hand-off) and refuses a double route', function () {
        $reporter = salesperson($this->b1);
        $this->actingAs($reporter);
        $garment = availableGarmentAtBranch($this->b1);
        $report = $this->service->reportDamage($garment, $reporter, 'Broken zipper');

        // Unverified: routing refused.
        try {
            $this->service->routeToMain($report->fresh(), supervisor($this->b1));
            $this->fail('Expected ValidationException routing an unverified report');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain('pending');
        }

        expect($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_PENDING)
            ->and(AuditLog::where('action', 'damage.route')->count())->toBe(0);

        // Verify, route, then attempt a second route: refused.
        $supervisor = supervisor($this->b1);
        $this->service->verifyDamage($report->fresh(), $supervisor, 'Confirmed');
        $this->service->routeToMain($report->fresh(), $supervisor);

        try {
            $this->service->routeToMain($report->fresh(), $supervisor);
            $this->fail('Expected ValidationException on double route');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain('send_to_main'); // the rejection names the already-set disposition
        }

        expect(AuditLog::where('action', 'damage.route')->count())->toBe(1, 'no second audit row from the rejected route');
    });
});

/*
|--------------------------------------------------------------------------
| Zero side effects — the atomicity proof (savepoint semantics)
|--------------------------------------------------------------------------
*/

describe('atomicity — a rolled-back report leaves NOTHING behind', function () {
    it('destroys the whole report when a mid-transaction failure hits after the report row was created (savepoint semantics) — no serial consumed', function () {
        Event::fake([DamageReported::class]);
        $reporter = salesperson($this->b1);
        $this->actingAs($reporter);
        $garment = availableGarmentAtBranch($this->b1);

        // Failure injection on the movement step (the same convention as the
        // Phase 4 confirmation's mid-transaction rollback test): the report
        // row exists, then the transaction explodes — the outer rollback must
        // destroy the report row, the number increment and the audit alike.
        $real = app(InventoryMovementService::class);
        $this->mock(InventoryMovementService::class, function ($mock) use ($real) {
            $mock->shouldReceive('record')->andReturnUsing(function ($garment, $type, $context = []) use ($real) {
                if ($type === InventoryMovement::TYPE_DAMAGE_REPORT) {
                    throw new RuntimeException('simulated mid-report failure after the report row was created');
                }

                return $real->record($garment, $type, $context);
            });
        });

        expect(fn () => app(DamageService::class)->reportDamage($garment, $reporter, 'Simulated failure'))
            ->toThrow(RuntimeException::class);

        repExpectZeroSideEffects($garment, Garment::STATUS_AVAILABLE);
        expect(DamageReport::count())->toBe(0, 'the report row created before the failure was destroyed by the rollback');

        Event::assertNotDispatched(DamageReported::class, 'the domain event never fires on a rolled-back report');
    });

    it('rejects a report in a CLOSED fiscal year — no serial consumed, zero rows', function () {
        $reporter = salesperson($this->b1);
        $this->actingAs($reporter);
        $garment = availableGarmentAtBranch($this->b1);

        // Close every fiscal year AFTER the fixtures exist.
        FiscalYear::query()->update(['is_active' => false, 'is_closed' => true]);

        try {
            $this->service->reportDamage($garment, $reporter, 'Closed FY');
            $this->fail('Expected ValidationException for a closed fiscal year');
        } catch (ValidationException $e) {
            $keys = array_keys($e->errors());
            $messages = collect($e->errors())->flatten()->implode(' ');
            expect($messages)->toContain('fiscal year');
        }

        repExpectZeroSideEffects($garment, Garment::STATUS_AVAILABLE);
    });
});

/*
|--------------------------------------------------------------------------
| The HTTP surface — policy wiring end-to-end (docs/05 §4.1 matrix)
|--------------------------------------------------------------------------
*/

describe('routes — the WF-12 steps 1-3 surface, permission matrix per role', function () {
    it('answers POST /damage-reports with a REAL report for every role holding damage.report (all five roles)', function () {
        $cases = [
            ['admin', fn () => adminUser(), $this->b1],
            ['supervisor', fn () => supervisor($this->b1), $this->b1],
            ['salesperson', fn () => salesperson($this->b1), $this->b1],
            ['online_team', fn () => onlineTeamMember(), $this->onlineBranch],
            ['online_supervisor', fn () => onlineSupervisor(), $this->onlineBranch],
        ];

        foreach ($cases as [$label, $userFactory, $branch]) {
            $user = $userFactory();
            $this->actingAs($user);
            $garment = availableGarmentAtBranch($branch);

            $response = $this->postJson('/damage-reports', [
                'garment_id' => $garment->id,
                'damage_description' => "Reported by {$label}",
            ]);

            expect($response->status())->toBe(201, $label)
                ->and(DamageReport::where('garment_id', $garment->id)->first())->not()->toBeNull($label)
                ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED, $label.' — the immediate block landed via the real service');
        }
    });

    it('answers POST /damage-reports with a validation error (not 403) for an authorized caller with a missing payload — the policy passed', function () {
        $this->actingAs(salesperson($this->b1));

        $response = $this->postJson('/damage-reports', []);

        expect($response->status())->toBe(422, 'the authorized caller passed the policy and hit validation')
            ->and(DamageReport::count())->toBe(0)
            ->and(InventoryMovement::count())->toBe(0);
    });

    it('gates POST /damage-reports/{report}/verify — supervisor (own branch) 200, admin 200; salesperson/online roles 403; other-branch supervisor 403', function () {
        $reporter = salesperson($this->b1);
        $this->actingAs($reporter);
        $garment = availableGarmentAtBranch($this->b1);
        $report = $this->service->reportDamage($garment, $reporter, 'Matrix fixture');

        // Authorized: own-branch supervisor.
        $this->actingAs(supervisor($this->b1));
        $response = $this->postJson("/damage-reports/{$report->id}/verify", ['notes' => 'Confirmed on the floor']);
        expect($response->status())->toBe(200)
            ->and($report->fresh()->status)->toBe(DamageReport::STATUS_VERIFIED)
            ->and(AuditLog::where('action', 'damage.verify')->where('reference_id', $report->id)->exists())->toBeTrue();

        // The 403 matrix: wrong token (salesperson, online team) and wrong
        // branch (B2 supervisor). Fresh pending report per case.
        $cases = [
            ['salesperson', fn () => salesperson($this->b1)],
            ['online_team', fn () => onlineTeamMember()],
            ['online_supervisor', fn () => onlineSupervisor()],
            ['other-branch supervisor', fn () => supervisor($this->b2)],
        ];

        foreach ($cases as [$label, $userFactory]) {
            $g = availableGarmentAtBranch($this->b1);
            $r = $this->service->reportDamage($g, $reporter, "403 fixture: {$label}");

            $this->actingAs($userFactory());
            $response = $this->postJson("/damage-reports/{$r->id}/verify", ['notes' => 'denied']);
            expect($response->status())->toBe(403, $label)
                ->and($r->fresh()->status)->toBe(DamageReport::STATUS_PENDING, $label.' — zero side effects');
        }

        // Admin verifies anywhere.
        $g = availableGarmentAtBranch($this->b1);
        $r = $this->service->reportDamage($g, $reporter, 'Admin verify fixture');
        $this->actingAs(adminUser());
        expect($this->postJson("/damage-reports/{$r->id}/verify", ['notes' => 'admin'])->status())->toBe(200);
    });

    it('gates POST /damage-reports/{report}/route — supervisor (own branch) 200, admin 200; salesperson/online roles 403; other-branch supervisor 403', function () {
        $reporter = salesperson($this->b1);

        // Authorized: own-branch supervisor routes a verified report.
        $this->actingAs($reporter);
        $garment = availableGarmentAtBranch($this->b1);
        $report = $this->service->reportDamage($garment, $reporter, 'Route fixture');
        $this->service->verifyDamage($report->fresh(), supervisor($this->b1), 'Confirmed');

        $this->actingAs(supervisor($this->b1));
        $response = $this->postJson("/damage-reports/{$report->id}/route");
        expect($response->status())->toBe(200)
            ->and($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_SEND_TO_MAIN)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED, 'no garment movement at HTTP level either')
            ->and($garment->fresh()->current_branch_id)->toBe($this->b1->id);

        // The 403 matrix on fresh verified reports.
        $cases = [
            ['salesperson', fn () => salesperson($this->b1)],
            ['online_team', fn () => onlineTeamMember()],
            ['online_supervisor', fn () => onlineSupervisor()],
            ['other-branch supervisor', fn () => supervisor($this->b2)],
        ];

        foreach ($cases as [$label, $userFactory]) {
            $g = availableGarmentAtBranch($this->b1);
            $r = $this->service->reportDamage($g, $reporter, "Route 403 fixture: {$label}");
            $this->service->verifyDamage($r->fresh(), supervisor($this->b1), 'Confirmed');

            $this->actingAs($userFactory());
            $response = $this->postJson("/damage-reports/{$r->id}/route");
            expect($response->status())->toBe(403, $label)
                ->and($r->fresh()->disposition)->toBe(DamageReport::DISPOSITION_PENDING, $label.' — zero side effects');
        }

        // Admin routes anywhere.
        $g = availableGarmentAtBranch($this->b1);
        $r = $this->service->reportDamage($g, $reporter, 'Admin route fixture');
        $this->service->verifyDamage($r->fresh(), supervisor($this->b1), 'Confirmed');
        $this->actingAs(adminUser());
        expect($this->postJson("/damage-reports/{$r->id}/route")->status())->toBe(200);
    });
});
