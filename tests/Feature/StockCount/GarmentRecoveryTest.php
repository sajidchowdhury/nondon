<?php

/*
|--------------------------------------------------------------------------
| Session 7.5 — GarmentRecoveryService: the missing-garment report and the
| admin-approved recovery (WF-20, decisions 5/6)
|--------------------------------------------------------------------------
|
| Acceptance criteria:
|  1. Missing → report → approve → the `recovery` movement exact
|     (`missing → available` at the found branch) with the original missing
|     report referenced on both rows (the row's missing_movement_id; the
|     recovery movement's reference = the adjustment); the append-only
|     history intact after fresh().
|  2. Reject / double-report / write-off each named; the admin-only matrix.
|  3. Audit inside / events after.
|
| The fixture drives the REAL WF-7 shortage: a transfer dispatched B1 → B2
| and received WITHOUT its garment — the garment is `missing` at B2 with a
| missing_report movement referencing the transfer_request (the Phase 3
| writer). The recovery then reports it FOUND at B1.
*/

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\StockCount\Events\GarmentRecovered;
use App\Modules\StockCount\Events\GarmentRecoveryReported;
use App\Modules\StockCount\Events\StockAdjustmentDecided;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Services\GarmentRecoveryService;
use App\Modules\StockCount\Services\StockAdjustmentService;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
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
    $this->service = app(GarmentRecoveryService::class);
    $this->adjustments = app(StockAdjustmentService::class);
    $this->admin = adminUser();
});

/*
|--------------------------------------------------------------------------
| Fixtures (grec-prefixed — Pest file-scope functions are global)
|--------------------------------------------------------------------------
*/

/**
 * The REAL WF-7 shortage: a transfer B1 → B2 dispatched and received
 * WITHOUT the garment — `missing` at B2, a missing_report movement
 * referencing the transfer_request.
 *
 * @return array{0: Garment, 1: TransferRequest, 2: InventoryMovement}
 */
function grecShortageMissingGarment(): array
{
    $b1 = Branch::where('code', 'B1')->first();
    $b2 = Branch::where('code', 'B2')->first();
    [$product] = productWithPrice(1000, 500);
    $garment = Garment::factory()->atBranch($b1)->forProduct($product)->create();

    $request = app(TransferService::class)->createRequest(supervisor($b1), $b1, $b2, [$garment->id]);
    app(TransferService::class)->approve($request->fresh(), adminUser());
    app(TransferService::class)->dispatch($request->fresh(), supervisor($b1));

    // The shortage — received WITHOUT the garment (the whole shipment missing).
    auth()->login(adminUser());
    app(TransferService::class)->receive($request->fresh(), adminUser(), []);

    $garment = $garment->fresh();
    expect($garment->current_status)->toBe(Garment::STATUS_MISSING)
        ->and((int) $garment->current_branch_id)->toBe($b2->id, 'missing at its recorded branch');

    $missingReport = InventoryMovement::where('garment_id', $garment->id)
        ->where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)->firstOrFail();

    expect($missingReport->reference_type)->toBe('transfer_request');

    return [$garment, $request->fresh(), $missingReport];
}

function grecExpectRefused(callable $attempt, string $needle): void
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
| The report — authority, state, the row, the evidence
|--------------------------------------------------------------------------
*/

describe('report — the supervisor\'s verified recovery report (WF-20 step 3a-d)', function () {
    it('is the recovery-submit surface: a salesperson is refused by name; a foreign-branch supervisor is refused; the admin reports anywhere', function () {
        [$garment] = grecShortageMissingGarment();

        grecExpectRefused(
            fn () => $this->service->report($garment, salesperson($this->b1), 'Found it'),
            'garment.recovery.submit'
        );

        grecExpectRefused(
            fn () => $this->service->report($garment, supervisor($this->b2), 'Found it', null, $this->b1->id),
            'OWN branch only'
        );

        expect(StockAdjustment::count())->toBe(0);
    });

    it('refuses a non-missing garment and a blank explanation by name — zero rows', function () {
        [$product] = productWithPrice(1000, 500);
        $available = Garment::factory()->atBranch($this->b1)->forProduct($product)->create();

        grecExpectRefused(fn () => $this->service->report($available, supervisor($this->b1), 'It is right here'), 'no missing report to recover from');
        grecExpectRefused(fn () => $this->service->report($available->fresh(), supervisor($this->b1), '  '), 'A reason is required');

        expect(StockAdjustment::count())->toBe(0);
    });

    it('creates the PENDING restore adjustment linked to the original missing report — looked up once, stored on the row; audits the report half inside; fires GarmentRecoveryReported after', function () {
        Event::fake([GarmentRecoveryReported::class]);
        [$garment, $request, $missingReport] = grecShortageMissingGarment();
        $reporter = supervisor($this->b1);

        $row = $this->service->report($garment, $reporter, 'Physically verified on our shelf — barcode and condition checked');

        expect($row->status)->toBe(StockAdjustment::STATUS_PENDING)
            ->and($row->adjustment_type)->toBe(StockAdjustment::TYPE_RESTORE)
            ->and($row->stock_count_id)->toBeNull('out of count — the shortage path')
            ->and($row->from_status)->toBe(Garment::STATUS_MISSING)
            ->and($row->to_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) $row->from_branch_id)->toBe($this->b2->id, 'the recorded branch')
            ->and((int) $row->to_branch_id)->toBe($this->b1->id, 'the found branch — where the verifier stands')
            ->and((int) $row->missing_movement_id)->toBe((int) $missingReport->id, 'decision 6 — linked forever')
            ->and((int) $row->submitted_by)->toBe($reporter->id)
            ->and($row->submitted_at)->not->toBeNull()
            ->and($row->approved_by)->toBeNull()
            ->and($row->reason)->toBe('Physically verified on our shelf — barcode and condition checked');

        $audit = AuditLog::where('action', 'garment.recover')->firstOrFail();

        expect($audit->category)->toBe('inventory')
            ->and($audit->reference_type)->toBe('stock_adjustment')
            ->and((int) $audit->reference_id)->toBe((int) $row->id)
            ->and($audit->new_values['decision'])->toBe('reported')
            ->and((int) $audit->user_id)->toBe($reporter->id)
            ->and((int) $audit->branch_id)->toBe($this->b1->id)
            ->and($audit->new_values['missing_movement_id'])->toBe((int) $missingReport->id);

        // The garment is untouched — still missing until the admin approves.
        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_MISSING)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RECOVERY)->count())->toBe(0);

        Event::assertDispatched(GarmentRecoveryReported::class, function (GarmentRecoveryReported $e) use ($row, $garment) {
            return $e->garmentId === $garment->id
                && $e->adjustmentId === (int) $row->id
                && $e->foundBranchId === $this->b1->id;
        });
    });

    it('resolves the garment by BARCODE — the scan entry (the GarmentLookup path is 7.8\'s; the service entry works from a scan)', function () {
        [$garment] = grecShortageMissingGarment();

        $resolved = Garment::where('barcode', $garment->barcode)->firstOrFail();
        $row = $this->service->report($resolved, supervisor($this->b1), 'Scanned on the floor');

        expect($row->isPending())->toBeTrue()
            ->and((int) $row->garment_id)->toBe($garment->id);
    });

    it('stores the evidence on the PRIVATE disk; a refused duplicate leaves no orphan', function () {
        Storage::fake('local');
        [$garment] = grecShortageMissingGarment();

        $this->service->report($garment, supervisor($this->b1), 'Verified with the tag intact', UploadedFile::fake()->image('proof.jpg', 8, 8));

        $row = StockAdjustment::firstOrFail();

        expect($row->evidence_path)->not->toBeNull()
            ->and($row->evidence_path)->toStartWith('recovery-reports/'.$garment->id.'/report-')
            ->and(Storage::disk('local')->exists($row->evidence_path))->toBeTrue()
            ->and(Storage::disk('public')->exists($row->evidence_path))->toBeFalse();

        // The second report is refused (one pending per garment) — and its
        // would-be evidence is deleted, not orphaned.
        try {
            $this->service->report($garment->fresh(), supervisor($this->b1), 'Duplicate attempt', UploadedFile::fake()->image('again.jpg', 8, 8));
            $this->fail('a duplicate report must refuse');
        } catch (StockCountException $e) {
            expect($e->getMessage())->toContain('pending out-of-count report');
        }

        expect(count(Storage::disk('local')->allFiles()))->toBe(1, 'only the first report\'s evidence survives');
    });

    it('refuses a DOUBLE report by name — one pending report per missing garment (the backstop)', function () {
        [$garment] = grecShortageMissingGarment();

        $this->service->report($garment, supervisor($this->b1), 'First verified report');

        grecExpectRefused(
            fn () => $this->service->report($garment->fresh(), supervisor($this->b1), 'Second report'),
            'already carries a pending out-of-count report'
        );

        expect(StockAdjustment::where('status', StockAdjustment::STATUS_PENDING)->count())->toBe(1);
    });

    it('refuses a disallowed evidence type by name — nothing stored', function () {
        Storage::fake('local');
        [$garment] = grecShortageMissingGarment();

        grecExpectRefused(
            fn () => $this->service->report($garment, supervisor($this->b1), 'Verified', UploadedFile::fake()->create('proof.exe', 3, 'application/octet-stream')),
            'is not among'
        );

        expect(StockAdjustment::count())->toBe(0)
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    });
});

/*
|--------------------------------------------------------------------------
| The decision — approve → the recovery movement; reject → stays missing
|--------------------------------------------------------------------------
*/

describe('decide — the admin\'s approval restores the garment through the recovery movement (WF-20 step 3f)', function () {
    it('is the admin\'s decision ONLY — a supervisor is refused by name', function () {
        [$garment] = grecShortageMissingGarment();
        $row = $this->service->report($garment, supervisor($this->b1), 'Verified');

        grecExpectRefused(fn () => $this->service->decide($row->fresh(), supervisor($this->b1), 'approve'), 'inventory.adjust.approve');

        expect($row->fresh()->isPending())->toBeTrue();
    });

    it('approve → the recovery movement missing → available at the FOUND branch, referenced to the adjustment; the ledger shows BOTH rows; the history survives fresh()', function () {
        Event::fake([GarmentRecovered::class, StockAdjustmentDecided::class]);
        [$garment, $request, $missingReport] = grecShortageMissingGarment();
        $row = $this->service->report($garment, supervisor($this->b1), 'Verified on our shelf');

        $approved = $this->service->decide($row->fresh(), $this->admin, 'approve');

        expect($approved->status)->toBe(StockAdjustment::STATUS_APPROVED)
            ->and((int) $approved->approved_by)->toBe($this->admin->id)
            ->and($approved->approved_at)->not->toBeNull()
            ->and((int) $approved->missing_movement_id)->toBe((int) $missingReport->id);

        $recovery = InventoryMovement::where('movement_type', InventoryMovement::TYPE_RECOVERY)->firstOrFail();

        expect($recovery->garment_id)->toBe($garment->id)
            ->and($recovery->from_status)->toBe(Garment::STATUS_MISSING)
            ->and($recovery->to_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) $recovery->from_branch_id)->toBe($this->b2->id)
            ->and((int) $recovery->to_branch_id)->toBe($this->b1->id)
            ->and($recovery->reference_type)->toBe('stock_adjustment')
            ->and((int) $recovery->reference_id)->toBe((int) $row->id)
            ->and((int) $recovery->performed_by)->toBe($this->admin->id)
            ->and($recovery->notes)->toBe('Verified on our shelf');

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) $garment->fresh()->current_branch_id)->toBe($this->b1->id)
            ->and(GarmentCurrentStock::where('garment_id', $garment->id)->value('current_status'))->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) GarmentCurrentStock::where('garment_id', $garment->id)->value('current_branch_id'))->toBe($this->b1->id);

        // The append-only history: the shortage's missing report AND the
        // recovery, referencing each other THROUGH the adjustment — and
        // both survive a fresh read.
        $history = InventoryMovement::where('garment_id', $garment->id)->orderBy('id')->get();

        expect($history->count())->toBe(4, 'reservation → dispatch → missing_report → recovery')
            ->and($history->pluck('movement_type')->all())->toBe([
                InventoryMovement::TYPE_RESERVATION,
                InventoryMovement::TYPE_TRANSFER_DISPATCH,
                InventoryMovement::TYPE_MISSING_REPORT,
                InventoryMovement::TYPE_RECOVERY,
            ])
            ->and((int) StockAdjustment::find($row->id)->missing_movement_id)->toBe((int) $missingReport->id)
            ->and((int) InventoryMovement::find($recovery->id)->reference_id)->toBe((int) $row->id);

        $audit = AuditLog::where('action', 'garment.recover')->orderByDesc('id')->firstOrFail();

        expect($audit->new_values['decision'])->toBe('approved')
            ->and($audit->category)->toBe('inventory')
            ->and((int) $audit->user_id)->toBe($this->admin->id)
            ->and($audit->new_values['to_branch_id'])->toBe($this->b1->id);

        Event::assertDispatched(GarmentRecovered::class, function (GarmentRecovered $e) use ($row, $garment) {
            return $e->garmentId === $garment->id
                && $e->adjustmentId === (int) $row->id
                && $e->recoveredToBranchId === $this->b1->id;
        });
        Event::assertDispatched(StockAdjustmentDecided::class, fn (StockAdjustmentDecided $e) => $e->approved === true);
    });

    it('reject → the mandatory reason, the garment STAYS missing, the row rejected — decision 6 honoured', function () {
        Event::fake([GarmentRecovered::class, StockAdjustmentDecided::class]);
        [$garment] = grecShortageMissingGarment();
        $row = $this->service->report($garment, supervisor($this->b1), 'Verified');

        grecExpectRefused(fn () => $this->service->decide($row->fresh(), $this->admin, 'reject'), 'A reason is required');

        $rejected = $this->service->decide($row->fresh(), $this->admin, 'reject', 'The tag does not match our records — investigate offline');

        expect($rejected->status)->toBe(StockAdjustment::STATUS_REJECTED)
            ->and((int) $rejected->rejected_by)->toBe($this->admin->id)
            ->and($rejected->rejection_reason)->toBe('The tag does not match our records — investigate offline')
            ->and($rejected->approved_by)->toBeNull()
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_MISSING)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RECOVERY)->count())->toBe(0);

        $audit = AuditLog::where('action', 'garment.recover')->orderByDesc('id')->firstOrFail();

        expect($audit->new_values['decision'])->toBe('rejected')
            ->and($audit->reason)->toBe('The tag does not match our records — investigate offline');

        Event::assertNotDispatched(GarmentRecovered::class);
        Event::assertDispatched(StockAdjustmentDecided::class, fn (StockAdjustmentDecided $e) => $e->approved === false);
    });

    it('a decided report is immutable — the named already_decided refusal', function () {
        [$garment] = grecShortageMissingGarment();
        $row = $this->service->report($garment, supervisor($this->b1), 'Verified');
        $this->service->decide($row->fresh(), $this->admin, 'approve');

        grecExpectRefused(fn () => $this->service->decide($row->fresh(), $this->admin, 'reject', 'Second thoughts'), 'already "approved"');

        expect(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RECOVERY)->count())->toBe(1);
    });

    it('the registry is the authority at decision time — a garment that left `missing` (written off meanwhile) refuses the recovery by name', function () {
        [$garment] = grecShortageMissingGarment();
        $row = $this->service->report($garment, supervisor($this->b1), 'Verified');

        // The owning flow settled first: the admin wrote the garment off.
        $this->adjustments->writeOffMissing($garment->fresh(), $this->admin, 'Declared gone after the warehouse sweep');

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_DISPOSED);

        grecExpectRefused(fn () => $this->service->decide($row->fresh(), $this->admin, 'approve'), 'the registry allows the correction from');

        expect(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RECOVERY)->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| The write-off (deliverable 3)
|--------------------------------------------------------------------------
*/

describe('writeOffMissing — the missing garment declared gone for good', function () {
    it('is the admin\'s decision with a mandatory reason; the movement is missing → disposed and the history is complete', function () {
        Event::fake([StockAdjustmentDecided::class]);
        [$garment, $request, $missingReport] = grecShortageMissingGarment();

        grecExpectRefused(fn () => $this->adjustments->writeOffMissing($garment, supervisor($this->b1), 'Not mine to decide'), 'inventory.adjust.approve');
        grecExpectRefused(fn () => $this->adjustments->writeOffMissing($garment, $this->admin, '   '), 'A reason is required');

        $row = $this->adjustments->writeOffMissing($garment->fresh(), $this->admin, 'Declared gone after the warehouse sweep');

        expect($row->status)->toBe(StockAdjustment::STATUS_APPROVED)
            ->and($row->adjustment_type)->toBe(StockAdjustment::TYPE_WRITE_OFF)
            ->and($row->stock_count_id)->toBeNull()
            ->and($row->from_status)->toBe(Garment::STATUS_MISSING)
            ->and($row->to_status)->toBe(Garment::STATUS_DISPOSED)
            ->and((int) $row->approved_by)->toBe($this->admin->id)
            ->and($row->reason)->toBe('Declared gone after the warehouse sweep');

        $disposal = InventoryMovement::where('garment_id', $garment->id)->where('movement_type', InventoryMovement::TYPE_STOCK_ADJUSTMENT)->firstOrFail();

        expect($disposal->from_status)->toBe(Garment::STATUS_MISSING)
            ->and($disposal->to_status)->toBe(Garment::STATUS_DISPOSED)
            ->and($disposal->reference_type)->toBe('stock_adjustment')
            ->and((int) $disposal->reference_id)->toBe((int) $row->id)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DISPOSED)
            ->and(GarmentCurrentStock::where('garment_id', $garment->id)->value('current_status'))->toBe(Garment::STATUS_DISPOSED);

        // The history is complete: the shortage's missing report, the
        // adjustment row, the disposal — nothing erased.
        expect(InventoryMovement::where('garment_id', $garment->id)->orderBy('id')->get()->pluck('movement_type')->all())->toBe([
            InventoryMovement::TYPE_RESERVATION,
            InventoryMovement::TYPE_TRANSFER_DISPATCH,
            InventoryMovement::TYPE_MISSING_REPORT,
            InventoryMovement::TYPE_STOCK_ADJUSTMENT,
        ])
            ->and(InventoryMovement::find($missingReport->id))->not->toBeNull();

        $audit = AuditLog::where('action', 'stock.adjustment.approve')->firstOrFail();

        expect($audit->new_values['adjustment_type'])->toBe('write_off')
            ->and($audit->new_values['decision'])->toBe('approved')
            ->and((int) $audit->user_id)->toBe($this->admin->id);

        Event::assertDispatched(StockAdjustmentDecided::class, fn (StockAdjustmentDecided $e) => $e->approved === true && $e->adjustmentType === StockAdjustment::TYPE_WRITE_OFF);
    });

    it('refuses a write-off outside the registry\'s from-set by name — a sold garment is not the admin\'s to dispose', function () {
        [$product] = productWithPrice(1000, 500);
        $sold = Garment::factory()->atBranch($this->b1)->forProduct($product)->create(['current_status' => Garment::STATUS_SOLD]);

        grecExpectRefused(fn () => $this->adjustments->writeOffMissing($sold, $this->admin, 'It is sold, not missing'), 'the registry allows the correction from');

        expect(StockAdjustment::count())->toBe(0)
            ->and($sold->fresh()->current_status)->toBe(Garment::STATUS_SOLD);
    });

    it('a pending recovery report is decided FIRST — the write-off does not silently bypass it', function () {
        [$garment] = grecShortageMissingGarment();
        $row = $this->service->report($garment, supervisor($this->b1), 'Verified');

        // The pending report does not block the write-off mechanically (the
        // backstop is one PENDING report per garment; the write-off is a
        // separate decision) — but the flow is: reject the report, then
        // write off. Both rows land; the report's rejection stands recorded.
        $this->service->decide($row->fresh(), $this->admin, 'reject', 'Physical search continues');
        $writtenOff = $this->adjustments->writeOffMissing($garment->fresh(), $this->admin, 'Search concluded — declared gone');

        expect($row->fresh()->status)->toBe(StockAdjustment::STATUS_REJECTED)
            ->and($writtenOff->status)->toBe(StockAdjustment::STATUS_APPROVED)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DISPOSED)
            ->and(StockAdjustment::count())->toBe(2);
    });
});

/*
|--------------------------------------------------------------------------
| Atomicity
|--------------------------------------------------------------------------
*/

describe('report — a failure mid-transaction leaves ZERO rows and no orphan evidence', function () {
    it('rolls back the pending row and deletes the stored file when the report audit throws', function () {
        Event::fake([GarmentRecoveryReported::class]);
        Storage::fake('local');
        [$garment] = grecShortageMissingGarment();

        Event::listen(AuditableEvent::class, function (AuditableEvent $event) {
            if ($event->action === 'garment.recover') {
                throw new RuntimeException('simulated report failure after the row landed');
            }
        });

        expect(fn () => $this->service->report($garment, supervisor($this->b1), 'Doomed report', UploadedFile::fake()->image('proof.jpg', 5, 5)))
            ->toThrow(RuntimeException::class);

        expect(StockAdjustment::count())->toBe(0)
            ->and(AuditLog::where('action', 'garment.recover')->count())->toBe(0)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_MISSING)
            ->and(Storage::disk('local')->allFiles())->toBe([], 'the stored evidence was deleted');

        Event::assertNotDispatched(GarmentRecoveryReported::class);
    });
});
