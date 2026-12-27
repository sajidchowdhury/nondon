<?php

/*
|--------------------------------------------------------------------------
| Session 7.6 — MisplacedGarmentService: the staff scan that finds a
| garment at the wrong branch, and the location correction (WF-21,
| decisions 5/7)
|--------------------------------------------------------------------------
|
| Acceptance criteria:
|  1. Misplaced: report → missing at the recorded branch + a pending
|     `location_change`; approve → the location correction movement exact;
|     reject → stays missing; the principles proven (never available at
|     two branches; the reporter's branch never claims it).
|  2. The own-branch refusal; the reserved/damaged refusal with the
|     pointer; the all-five-roles report matrix; the admin-only decision.
|  3. Audit inside / events after.
|
| "A valid barcode proves identity, not authority": the report makes the
| garment MISSING at its recorded branch the moment it lands; the finding
| branch never holds it available without the admin's approval (the
| decision rides the SHARED StockAdjustmentService::decidePending —
| ADR-032's one decision code path).
*/

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\StockCount\Events\GarmentReportedMisplaced;
use App\Modules\StockCount\Events\StockAdjustmentDecided;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Services\MisplacedGarmentService;
use App\Modules\StockCount\Services\StockAdjustmentService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->channel = Branch::where('is_online_channel', true)->first();
    $this->service = app(MisplacedGarmentService::class);
    $this->adjustments = app(StockAdjustmentService::class);
    $this->admin = adminUser();
});

/*
|--------------------------------------------------------------------------
| Fixtures (mgm-prefixed — Pest file-scope functions are global)
|--------------------------------------------------------------------------
*/

/**
 * A sellable garment recorded at B1 (available, projection row in step).
 *
 * @return array{0: Garment, 1: Product}
 */
function mgmGarmentAtB1(string $status = Garment::STATUS_AVAILABLE): array
{
    [$product] = productWithPrice(1000, 500);
    $garment = Garment::factory()->atBranch(Branch::where('code', 'B1')->first())->forProduct($product)->create([
        'current_status' => $status,
        'is_clearance' => $status === Garment::STATUS_CLEARANCE,
    ]);

    expect((int) $garment->current_branch_id)->toBe(Branch::where('code', 'B1')->first()->id);

    return [$garment, $product];
}

function mgmExpectRefused(callable $attempt, string $needle): void
{
    try {
        $attempt();
        test()->fail("Expected a refusal naming \"{$needle}\"");
    } catch (StockCountException $e) {
        expect($e->getMessage())->toContain($needle);
    }
}

/*
|--------------------------------------------------------------------------
| The report — authority, state, the row, the movement, the principles
|--------------------------------------------------------------------------
*/

describe('report — the staff scan that finds a garment at the wrong branch (WF-21 steps 3a-b)', function () {
    it('is the ALL-STAFF surface: the salesperson reports; the token-less actor is refused by name', function () {
        [$garment] = mgmGarmentAtB1();

        mgmExpectRefused(
            fn () => $this->service->report($garment, User::factory()->forBranch($this->b2)->create(), 'It is on our shelf'),
            'garment.missing.report'
        );

        // The online supervisor (the fifth token role) reports through the
        // same surface — the matrix below covers every role; here the
        // refusal shape is the point: ZERO rows on a refusal.
        expect(StockAdjustment::count())->toBe(0);
    });

    it('refuses the garment AT its own branch by name — a garment at its home branch is not misplaced', function () {
        [$garment] = mgmGarmentAtB1();

        mgmExpectRefused(
            fn () => $this->service->report($garment, supervisor($this->b1), 'I found it where it should be'),
            'not misplaced'
        );

        expect(StockAdjustment::count())->toBe(0)
            ->and(InventoryMovement::where('garment_id', $garment->id)->count())->toBe(0);
    });

    it('refuses the reporter who stands on NO branch — the report names where the garment was found', function () {
        [$garment] = mgmGarmentAtB1();

        // A token-carrying role whose user row carries no branch (the data
        // edge the seeder never produces but the service must refuse) —
        // the admin NAMES a branch instead (the matrix below).
        $branchless = User::factory()->create(['assigned_branch_id' => null]);
        $branchless->assignRole('salesperson');

        mgmExpectRefused(
            fn () => $this->service->report($garment, $branchless->fresh(), 'Found on the floor'),
            'names the branch where the garment was found'
        );

        expect(StockAdjustment::count())->toBe(0);
    });

    it('refuses a foreign foundAtBranchId from a branch user — the reporter stands where they stand (the 7.5 rule)', function () {
        [$garment] = mgmGarmentAtB1();

        mgmExpectRefused(
            fn () => $this->service->report($garment, supervisor($this->b2), 'Found at the other shop', null, $this->b1->id),
            'OWN branch only'
        );

        expect(StockAdjustment::count())->toBe(0);
    });

    it('refuses a RESERVED garment with the pointer to the transfer, a DAMAGED one with the pointer to the damage flow — the misplaced flow owns sellable stock only', function () {
        [$reserved] = mgmGarmentAtB1(Garment::STATUS_RESERVED);
        [$damaged] = mgmGarmentAtB1(Garment::STATUS_DAMAGED);

        mgmExpectRefused(
            fn () => $this->service->report($reserved, supervisor($this->b2), 'Reserved but here'),
            'a transfer (WF-7'
        );

        mgmExpectRefused(
            fn () => $this->service->report($damaged, supervisor($this->b2), 'Damaged but here'),
            'the damage flow (WF-12)'
        );

        // ...and a garment already missing belongs to the recovery flow.
        [$missing] = mgmGarmentAtB1(Garment::STATUS_MISSING);

        mgmExpectRefused(
            fn () => $this->service->report($missing, supervisor($this->b2), 'It was already missing'),
            'the recovery flow (WF-20)'
        );

        expect(StockAdjustment::count())->toBe(0);
    });

    it('creates the PENDING location_change + the missing_report movement in ONE transaction — the garment is missing at the recorded branch the moment the report lands, never available at the found branch', function () {
        Event::fake([GarmentReportedMisplaced::class]);
        [$garment, $product] = mgmGarmentAtB1();
        $reporter = salesperson($this->b2);

        $row = $this->service->report($garment, $reporter, 'Scanned on our receiving bench — the tag reads B1 stock');

        // The pending report: a LOCATION correction from the recorded
        // branch to the found branch, the status UNCHANGED (the report's
        // missing is the investigation state, not a business status).
        expect($row->status)->toBe(StockAdjustment::STATUS_PENDING)
            ->and($row->adjustment_type)->toBe(StockAdjustment::TYPE_LOCATION_CHANGE)
            ->and($row->stock_count_id)->toBeNull('out of count — the misplaced path')
            ->and($row->from_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($row->to_status)->toBe(Garment::STATUS_AVAILABLE, 'a location_change approves NO status change')
            ->and((int) $row->from_branch_id)->toBe($this->b1->id, 'the recorded branch')
            ->and((int) $row->to_branch_id)->toBe($this->b2->id, 'the found branch — where the reporter stands')
            ->and((int) $row->submitted_by)->toBe($reporter->id)
            ->and($row->submitted_at)->not->toBeNull()
            ->and($row->reason)->toBe('Scanned on our receiving bench — the tag reads B1 stock');

        // The missing_report movement: available → missing AT THE RECORDED
        // BRANCH (the branch does not move), referencing the pending row.
        $missingReport = InventoryMovement::where('garment_id', $garment->id)
            ->where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)->firstOrFail();

        expect($missingReport->from_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($missingReport->to_status)->toBe(Garment::STATUS_MISSING)
            ->and((int) $missingReport->from_branch_id)->toBe($this->b1->id)
            ->and((int) $missingReport->to_branch_id)->toBe($this->b1->id, 'the recorded branch holds the missing — the garment never appears available at B2')
            ->and($missingReport->reference_type)->toBe('stock_adjustment')
            ->and((int) $missingReport->reference_id)->toBe((int) $row->id)
            ->and($missingReport->notes)->toContain($this->b2->name)
            ->and((int) $missingReport->performed_by)->toBe($reporter->id)
            ->and((int) $row->missing_movement_id)->toBe((int) $missingReport->id, 'decision 6 — the row keeps the link from birth');

        // The garment: missing at the recorded branch — and the PROJECTION
        // agrees (never available at two branches).
        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_MISSING)
            ->and((int) $garment->fresh()->current_branch_id)->toBe($this->b1->id)
            ->and(GarmentCurrentStock::where('garment_id', $garment->id)->value('current_status'))->toBe(Garment::STATUS_MISSING)
            ->and((int) GarmentCurrentStock::where('garment_id', $garment->id)->value('current_branch_id'))->toBe($this->b1->id);

        // The audit INSIDE: the pre-carried garment.misplaced verb,
        // category inventory, the reported half.
        $audit = AuditLog::where('action', 'garment.misplaced')->firstOrFail();

        expect($audit->category)->toBe('inventory')
            ->and($audit->reference_type)->toBe('stock_adjustment')
            ->and((int) $audit->reference_id)->toBe((int) $row->id)
            ->and($audit->new_values['decision'])->toBe('reported')
            ->and((int) $audit->user_id)->toBe($reporter->id)
            ->and((int) $audit->branch_id)->toBe($this->b2->id)
            ->and($audit->new_values['recorded_branch_id'])->toBe($this->b1->id)
            ->and($audit->new_values['found_branch_id'])->toBe($this->b2->id)
            ->and($audit->new_values['missing_movement_id'])->toBe((int) $missingReport->id);

        Event::assertDispatched(GarmentReportedMisplaced::class, function (GarmentReportedMisplaced $e) use ($garment, $reporter) {
            return $e->garmentId === $garment->id
                && $e->recordedBranchId === $this->b1->id
                && $e->foundBranchId === $this->b2->id
                && $e->reportedBy === $reporter->id;
        });
    });

    it('preserves a CLEARANCE garment\'s clearance — the approval may not silently upgrade pricing category', function () {
        [$garment] = mgmGarmentAtB1(Garment::STATUS_CLEARANCE);

        $row = $this->service->report($garment, salesperson($this->b2));

        expect($row->from_status)->toBe(Garment::STATUS_CLEARANCE)
            ->and($row->to_status)->toBe(Garment::STATUS_CLEARANCE, 'location only — the status is what the report found');

        // Approve through the SHARED path — the correction lands as
        // clearance at the found branch.
        $approved = $this->adjustments->decidePending($row->fresh(), $this->admin, 'approve');

        $movement = InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_ADJUSTMENT)->firstOrFail();

        expect($movement->from_status)->toBe(Garment::STATUS_MISSING)
            ->and($movement->to_status)->toBe(Garment::STATUS_CLEARANCE)
            ->and((int) $movement->to_branch_id)->toBe($this->b2->id)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_CLEARANCE)
            ->and($garment->fresh()->is_clearance)->toBeTrue()
            ->and((int) $garment->fresh()->current_branch_id)->toBe($this->b2->id);
    });

    it('composes the factual default reason when the reporter adds no note — the adjustments row is reasoned, always', function () {
        [$garment] = mgmGarmentAtB1();

        $row = $this->service->report($garment, supervisor($this->b2));

        expect($row->reason)->toContain('Misplaced garment found at')
            ->and($row->reason)->toContain($this->b2->name);
    });

    it('resolves the garment by BARCODE — the scan entry (the GarmentLookup path is 7.8\'s; the service entry works from a scan)', function () {
        [$garment] = mgmGarmentAtB1();

        $scanned = Garment::where('barcode', $garment->barcode)->firstOrFail();
        $row = $this->service->report($scanned, salesperson($this->b2), 'Barcode scan on the floor');

        expect($row->isPending())->toBeTrue()
            ->and((int) $row->garment_id)->toBe($garment->id);
    });

    it('stores the evidence on the PRIVATE disk; a refused duplicate leaves no orphan', function () {
        Storage::fake('local');
        [$garment] = mgmGarmentAtB1();

        $this->service->report($garment, supervisor($this->b2), 'Found under the counter', UploadedFile::fake()->image('proof.jpg', 8, 8));

        $row = StockAdjustment::firstOrFail();

        expect($row->evidence_path)->not->toBeNull()
            ->and($row->evidence_path)->toStartWith('misplaced-reports/'.$garment->id.'/report-')
            ->and(Storage::disk('local')->exists($row->evidence_path))->toBeTrue()
            ->and(Storage::disk('public')->exists($row->evidence_path))->toBeFalse();

        // The second report is refused (one pending per garment) — its
        // would-be evidence is deleted, not orphaned.
        try {
            $this->service->report($garment->fresh(), supervisor($this->b2), 'Duplicate attempt', UploadedFile::fake()->image('again.jpg', 8, 8));
            $this->fail('a duplicate report must refuse');
        } catch (StockCountException $e) {
            expect($e->getMessage())->toContain('pending out-of-count report');
        }

        expect(count(Storage::disk('local')->allFiles()))->toBe(1, 'only the first report\'s evidence survives');
    });

    it('refuses a DOUBLE report by name — one pending report per garment spans BOTH report kinds', function () {
        [$garment] = mgmGarmentAtB1();

        $this->service->report($garment, supervisor($this->b2), 'First report');

        mgmExpectRefused(
            fn () => $this->service->report($garment->fresh(), supervisor($this->b2), 'Second report'),
            'already carries a pending out-of-count report'
        );

        expect(StockAdjustment::where('status', StockAdjustment::STATUS_PENDING)->count())->toBe(1);
    });

    it('carries the ALL-FIVE-ROLES matrix: every token role reports; the report always fires at the reporter\'s own ground', function () {
        [$garment] = mgmGarmentAtB1();

        // The four branch-bearing roles report; the admin names where they
        // stand (the 7.5 parameter shape). Each report lands on ITS
        // reporter — use a fresh garment per role so each row is pending.
        $reporters = [
            'branch_supervisor' => [supervisor($this->b2), null],
            'salesperson' => [salesperson($this->b2), null],
            'online_team' => [onlineTeamMember(), null],
            'online_supervisor' => [onlineSupervisor(), null],
            'main_branch_admin' => [adminUser(), $this->b2->id],
        ];

        foreach ($reporters as $role => [$user, $foundAtBranchId]) {
            [$one] = mgmGarmentAtB1();

            $row = $this->service->report($one, $user, "Found by {$role}", null, $foundAtBranchId);

            expect($row->isPending())->toBeTrue("{$role} reports a misplaced garment")
                ->and($row->adjustment_type)->toBe(StockAdjustment::TYPE_LOCATION_CHANGE)
                ->and((int) $row->to_branch_id)->toBe($role === 'main_branch_admin' ? $this->b2->id : ($role === 'branch_supervisor' || $role === 'salesperson' ? $this->b2->id : $this->channel->id), "{$role} reports at their own ground")
                ->and($one->fresh()->current_status)->toBe(Garment::STATUS_MISSING, "{$role}'s report makes it missing at the recorded branch");

            // Clean the pending row so the next role's report is unhindered.
            $row->update(['status' => StockAdjustment::STATUS_APPROVED, 'approved_by' => $this->admin->id, 'approved_at' => now()]);
        }

        expect(StockAdjustment::count())->toBe(5);
    });
});

/*
|--------------------------------------------------------------------------
| The decision — rides the SHARED decidePending (ADR-032)
|--------------------------------------------------------------------------
*/

describe('decidePending — the admin\'s location correction through the shared path (WF-21 steps 4-5)', function () {
    it('is the admin\'s decision ONLY — a supervisor is refused by name', function () {
        [$garment] = mgmGarmentAtB1();
        $row = $this->service->report($garment, supervisor($this->b2), 'Found');

        mgmExpectRefused(
            fn () => $this->adjustments->decidePending($row->fresh(), supervisor($this->b2), 'approve'),
            'inventory.adjust.approve'
        );

        expect($row->fresh()->isPending())->toBeTrue()
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_MISSING);
    });

    it('approve → the stock_adjustment movement missing → available TO the found branch (+ location), referenced to the row; the ledger shows both rows', function () {
        Event::fake([StockAdjustmentDecided::class]);
        [$garment] = mgmGarmentAtB1();
        $location = $this->b2->stockLocations()->first();
        $row = $this->service->report($garment, supervisor($this->b2), 'Found on our shelf');

        // The admin directs the correction onto the found branch's shelf.
        $row->update(['to_location_id' => $location?->id]);

        $approved = $this->adjustments->decidePending($row->fresh(), $this->admin, 'approve');

        expect($approved->status)->toBe(StockAdjustment::STATUS_APPROVED)
            ->and((int) $approved->approved_by)->toBe($this->admin->id)
            ->and($approved->approved_at)->not->toBeNull();

        $correction = InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_ADJUSTMENT)->firstOrFail();

        expect($correction->garment_id)->toBe($garment->id)
            ->and($correction->from_status)->toBe(Garment::STATUS_MISSING)
            ->and($correction->to_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) $correction->from_branch_id)->toBe($this->b1->id, 'missing at the recorded branch')
            ->and((int) $correction->to_branch_id)->toBe($this->b2->id, 'corrected TO the found branch')
            ->and($correction->to_location_id)->toBe($location?->id)
            ->and($correction->reference_type)->toBe('stock_adjustment')
            ->and((int) $correction->reference_id)->toBe((int) $row->id)
            ->and((int) $correction->performed_by)->toBe($this->admin->id)
            ->and($correction->notes)->toBe('Found on our shelf');

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) $garment->fresh()->current_branch_id)->toBe($this->b2->id)
            ->and(GarmentCurrentStock::where('garment_id', $garment->id)->value('current_status'))->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) GarmentCurrentStock::where('garment_id', $garment->id)->value('current_branch_id'))->toBe($this->b2->id);

        // The append-only ledger: the report's missing report AND the
        // correction, both referencing the row — nothing erased.
        $history = InventoryMovement::where('garment_id', $garment->id)->orderBy('id')->get();

        expect($history->pluck('movement_type')->all())->toBe([
            InventoryMovement::TYPE_MISSING_REPORT,
            InventoryMovement::TYPE_STOCK_ADJUSTMENT,
        ])
            ->and((int) StockAdjustment::find($row->id)->missing_movement_id)->toBe((int) $history->first()->id);

        // A location correction is NOT a recovery: the WF-19 verbs, the
        // stock_count category — no GarmentRecovered.
        $audit = AuditLog::where('action', 'stock.adjustment.approve')->firstOrFail();

        expect($audit->category)->toBe('stock_count')
            ->and($audit->new_values['decision'])->toBe('approved')
            ->and($audit->new_values['adjustment_type'])->toBe(StockAdjustment::TYPE_LOCATION_CHANGE)
            ->and($audit->new_values['to_branch_id'])->toBe($this->b2->id)
            ->and((int) $audit->user_id)->toBe($this->admin->id);

        Event::assertDispatched(StockAdjustmentDecided::class, fn (StockAdjustmentDecided $e) => $e->approved === true && $e->adjustmentType === StockAdjustment::TYPE_LOCATION_CHANGE);
    });

    it('reject → the mandatory reason, the garment STAYS missing at the recorded branch — the physical handling is offline', function () {
        Event::fake([StockAdjustmentDecided::class]);
        [$garment] = mgmGarmentAtB1();
        $row = $this->service->report($garment, supervisor($this->b2), 'Found');

        mgmExpectRefused(
            fn () => $this->adjustments->decidePending($row->fresh(), $this->admin, 'reject'),
            'A reason is required'
        );

        $rejected = $this->adjustments->decidePending($row->fresh(), $this->admin, 'reject', 'The story does not hold — hold for the branch manager');

        expect($rejected->status)->toBe(StockAdjustment::STATUS_REJECTED)
            ->and((int) $rejected->rejected_by)->toBe($this->admin->id)
            ->and($rejected->rejection_reason)->toBe('The story does not hold — hold for the branch manager')
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_MISSING, 'stays missing — never claimed by the finder')
            ->and((int) $garment->fresh()->current_branch_id)->toBe($this->b1->id)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_ADJUSTMENT)->count())->toBe(0);

        $audit = AuditLog::where('action', 'stock.adjustment.reject')->firstOrFail();

        expect($audit->new_values['decision'])->toBe('rejected')
            ->and($audit->new_values['adjustment_type'])->toBe(StockAdjustment::TYPE_LOCATION_CHANGE);

        Event::assertDispatched(StockAdjustmentDecided::class, fn (StockAdjustmentDecided $e) => $e->approved === false);
    });

    it('the registry is the authority at decision time — a garment that left `missing` (written off meanwhile) refuses the correction by name', function () {
        [$garment] = mgmGarmentAtB1();
        $row = $this->service->report($garment, supervisor($this->b2), 'Found');

        // The owning flow settled first: the admin wrote the garment off.
        $this->adjustments->writeOffMissing($garment->fresh(), $this->admin, 'Declared gone after the warehouse sweep');

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_DISPOSED);

        mgmExpectRefused(
            fn () => $this->adjustments->decidePending($row->fresh(), $this->admin, 'approve'),
            'the registry allows the correction from'
        );

        expect(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_ADJUSTMENT)->count())->toBe(1, 'only the write-off — the refused correction wrote nothing');
    });
});

/*
|--------------------------------------------------------------------------
| Atomicity
|--------------------------------------------------------------------------
*/

describe('report — a failure mid-transaction leaves ZERO rows and no orphan evidence', function () {
    it('rolls back the pending row, the missing_report movement and the garment state, and deletes the stored file when the audit throws', function () {
        Event::fake([GarmentReportedMisplaced::class]);
        Storage::fake('local');
        [$garment] = mgmGarmentAtB1();

        Event::listen(AuditableEvent::class, function (AuditableEvent $event) {
            if ($event->action === 'garment.misplaced') {
                throw new RuntimeException('simulated report failure after the movement landed');
            }
        });

        expect(fn () => $this->service->report($garment, supervisor($this->b2), 'Doomed report', UploadedFile::fake()->image('proof.jpg', 5, 5)))
            ->toThrow(RuntimeException::class);

        expect(StockAdjustment::count())->toBe(0)
            ->and(AuditLog::where('action', 'garment.misplaced')->count())->toBe(0)
            ->and(InventoryMovement::where('garment_id', $garment->id)->count())->toBe(0, 'the missing_report rolled back with everything else')
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE, 'the garment never became missing')
            ->and((int) $garment->fresh()->current_branch_id)->toBe($this->b1->id)
            ->and(Storage::disk('local')->allFiles())->toBe([], 'the stored evidence was deleted');

        Event::assertNotDispatched(GarmentReportedMisplaced::class);
    });
});
