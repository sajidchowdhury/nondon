<?php

/*
|--------------------------------------------------------------------------
| Session 7.4 — StockAdjustmentService::decide(): the admin's per-line
| decisions (WF-19 steps 2-4) — the ONLY stock_adjustment / recovery writers
|--------------------------------------------------------------------------
|
| Acceptance criterion 2: the four adjustment types → their exact movements
| + projection rows; the admin-only matrix; the once-only decision; the
| rejection leaves the garment untouched.
|
| Fixture (freeze NONE — the branch's garments are in their plain states):
|   M  available at B1, never scanned            → missing  (applied at
|      submission: the garment IS missing when the admin decides)
|   U  a B2 garment scanned at B1                → unexpected
|   W  available at B1, scanned on another shelf → wrong_location
|   S  available at B1, scanned clean, damage-reported mid-count → wrong_status
| Every decision below starts from a FRESH submitted count (one decision
| per line — the UNIQUE backstop).
*/

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\DamagedStock\Services\DamageService;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\StockLocation;
use App\Modules\StockCount\Events\StockAdjustmentDecided;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Models\StockCountLine;
use App\Modules\StockCount\Services\StockAdjustmentService;
use App\Modules\StockCount\Services\StockCountService;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->service = app(StockAdjustmentService::class);
    $this->admin = adminUser();
});

/*
|--------------------------------------------------------------------------
| Fixtures (scadj-prefixed — Pest file-scope functions are global)
|--------------------------------------------------------------------------
*/

function scadjGarment(Branch $branch, ?Product $product = null): Garment
{
    return Garment::factory()->atBranch($branch)->forProduct($product ?? Product::factory()->create())->create();
}

/**
 * The submitted count with the four discrepancy shapes — see the header.
 *
 * @return array{count: StockCount, lines: array<string, StockCountLine>, garments: array<string, Garment>, shelf: StockLocation}
 */
function scadjSubmittedCount(): array
{
    $b1 = Branch::where('code', 'B1')->first();
    $b2 = Branch::where('code', 'B2')->first();

    $g = [
        'm' => scadjGarment($b1),
        'w' => scadjGarment($b1),
        's' => scadjGarment($b1),
        'u' => scadjGarment($b2),
    ];
    $shelf = StockLocation::create(['branch_id' => $b1->id, 'code' => 'SHELF-ADJ', 'name' => 'Branch 1 - Shelf ADJ', 'type' => 'retail', 'is_active' => true]);

    $counter = salesperson($b1);
    $count = app(StockCountService::class)->initiate(supervisor($b1), $b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);

    app(StockCountService::class)->recordFinding($count, $g['u']->barcode, $counter);
    app(StockCountService::class)->recordFinding($count, $g['w']->barcode, $counter, $shelf->id);
    app(StockCountService::class)->recordFinding($count, $g['s']->barcode, $counter);

    // S is damage-reported mid-count (available → damaged): wrong_status at completion.
    app(DamageService::class)->reportDamage($g['s']->fresh(), $counter, 'Torn sleeve — found while counting');

    $count = app(StockCountService::class)->complete($count->fresh(), $counter);

    $lines = [];
    foreach (['m' => 'missing', 'u' => 'unexpected', 'w' => 'wrong_location', 's' => 'wrong_status'] as $key => $type) {
        $lines[$key] = StockCountLine::where('stock_count_id', $count->id)->where('garment_id', $g[$key]->id)->first();
        expect($lines[$key]->discrepancy_type)->toBe($type, "fixture precondition — {$key} is {$type}");
    }

    $reasons = [];
    foreach ($lines as $line) {
        $reasons[$line->id] = "Counted and reasoned: {$line->discrepancy_type}";
    }

    $count = app(StockCountService::class)->submit($count->fresh(), supervisor($b1), $reasons);

    expect($g['m']->fresh()->current_status)->toBe(Garment::STATUS_MISSING, 'the missing line was applied at submission');

    return ['count' => $count, 'lines' => $lines, 'garments' => $g, 'shelf' => $shelf];
}

function scadjExpectRefused(callable $attempt, string $needle): void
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
| Authority, state, shape
|--------------------------------------------------------------------------
*/

describe('decide — authority, state and shape refusals, all named', function () {
    it('is the Main Branch Admin\'s decision ONLY — a branch supervisor is refused by name', function () {
        ['lines' => $lines] = scadjSubmittedCount();

        scadjExpectRefused(fn () => $this->service->decide($lines['m']->fresh(), supervisor($this->b1), 'approve'), 'inventory.adjust.approve');

        expect(StockAdjustment::count())->toBe(0);
    });

    it('requires a SUBMITTED count and a discrepant line', function () {
        ['count' => $count, 'lines' => $lines] = scadjSubmittedCount();
        $count->update(['status' => StockCount::STATUS_COUNTED]);

        scadjExpectRefused(fn () => $this->service->decide($lines['m']->fresh(), $this->admin, 'approve'), 'requires submitted');

        $count->update(['status' => StockCount::STATUS_SUBMITTED]);
        StockCountLine::whereKey($lines['m']->id)->update(['discrepancy_type' => StockCountLine::DISCREPANCY_NONE]);

        scadjExpectRefused(fn () => $this->service->decide($lines['m']->fresh(), $this->admin, 'approve'), 'carries no discrepancy');

        expect(StockAdjustment::count())->toBe(0);
    });

    it('refuses an unknown decision word and an adjustment type outside the line\'s allowed set — by name', function () {
        ['lines' => $lines] = scadjSubmittedCount();

        scadjExpectRefused(fn () => $this->service->decide($lines['w']->fresh(), $this->admin, 'maybe'), '"approve" or "reject"');
        scadjExpectRefused(fn () => $this->service->decide($lines['w']->fresh(), $this->admin, 'approve', ['adjustment_type' => 'status_change']), 'does not correct a wrong_location discrepancy');
        scadjExpectRefused(fn () => $this->service->decide($lines['u']->fresh(), $this->admin, 'approve', ['adjustment_type' => 'restore']), 'does not correct an unexpected discrepancy');
        scadjExpectRefused(fn () => $this->service->decide($lines['u']->fresh(), $this->admin, 'approve', ['adjustment_type' => 'teleport']), 'unknown adjustment type');

        expect(StockAdjustment::count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Rejection
|--------------------------------------------------------------------------
*/

describe('decide — reject: the mandatory reason, the garment untouched', function () {
    it('refuses a rejection without a reason by name', function () {
        ['lines' => $lines] = scadjSubmittedCount();

        scadjExpectRefused(fn () => $this->service->decide($lines['m']->fresh(), $this->admin, 'reject'), 'A reason is required');

        expect(StockAdjustment::count())->toBe(0);
    });

    it('records the rejected row with the reason and leaves the garment, its projection and the ledger untouched', function () {
        Event::fake([StockAdjustmentDecided::class]);
        ['count' => $count, 'lines' => $lines, 'garments' => $g] = scadjSubmittedCount();
        $before = $g['m']->fresh();

        $row = $this->service->decide($lines['m']->fresh(), $this->admin, 'reject', [], 'Shelf tag misread — the garment is still in the back room');

        expect($row->status)->toBe(StockAdjustment::STATUS_REJECTED)
            ->and($row->adjustment_type)->toBe(StockAdjustment::TYPE_WRITE_OFF, 'the declined type is recorded')
            ->and((int) $row->stock_count_line_id)->toBe((int) $lines['m']->id)
            ->and((int) $row->stock_count_id)->toBe((int) $count->id)
            ->and($row->from_status)->toBe(Garment::STATUS_MISSING)
            ->and($row->to_status)->toBeNull()
            ->and((int) $row->rejected_by)->toBe($this->admin->id)
            ->and($row->rejected_at)->not->toBeNull()
            ->and($row->rejection_reason)->toBe('Shelf tag misread — the garment is still in the back room')
            ->and($row->approved_by)->toBeNull()
            ->and((int) $row->submitted_by)->toBe((int) $count->verified_by)
            ->and($row->evidence_path)->toBe($lines['m']->evidence_path);

        expect($g['m']->fresh()->current_status)->toBe($before->current_status)
            ->and($g['m']->fresh()->current_branch_id)->toBe($before->current_branch_id)
            ->and(GarmentCurrentStock::where('garment_id', $g['m']->id)->value('current_status'))->toBe(Garment::STATUS_MISSING)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_ADJUSTMENT)->count())->toBe(0)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RECOVERY)->count())->toBe(0);

        $audit = AuditLog::where('action', 'stock.adjustment.reject')->firstOrFail();

        expect($audit->category)->toBe('stock_count')
            ->and($audit->reference_type)->toBe('stock_adjustment')
            ->and((int) $audit->reference_id)->toBe((int) $row->id)
            ->and((int) $audit->user_id)->toBe($this->admin->id)
            ->and($audit->reason)->toBe('Shelf tag misread — the garment is still in the back room')
            ->and($audit->new_values['discrepancy_type'])->toBe('missing');

        Event::assertDispatched(StockAdjustmentDecided::class, function (StockAdjustmentDecided $e) use ($row, $g) {
            return $e->adjustmentId === (int) $row->id
                && $e->garmentId === $g['m']->id
                && $e->adjustmentType === StockAdjustment::TYPE_WRITE_OFF
                && $e->approved === false
                && $e->decidedBy === $this->admin->id;
        });
    });
});

/*
|--------------------------------------------------------------------------
| Approvals — the four types → their exact movements
|--------------------------------------------------------------------------
*/

describe('decide — approve: the four adjustment types map to their exact movements + projection rows', function () {
    it('missing → write_off (the default): a stock_adjustment movement missing → disposed, referenced to the row', function () {
        Event::fake([StockAdjustmentDecided::class]);
        ['lines' => $lines, 'garments' => $g] = scadjSubmittedCount();

        $row = $this->service->decide($lines['m']->fresh(), $this->admin, 'approve');

        expect($row->status)->toBe(StockAdjustment::STATUS_APPROVED)
            ->and($row->adjustment_type)->toBe(StockAdjustment::TYPE_WRITE_OFF)
            ->and($row->from_status)->toBe(Garment::STATUS_MISSING)
            ->and($row->to_status)->toBe(Garment::STATUS_DISPOSED)
            ->and((int) $row->from_branch_id)->toBe($this->b1->id)
            ->and((int) $row->approved_by)->toBe($this->admin->id)
            ->and($row->approved_at)->not->toBeNull()
            ->and($row->rejected_by)->toBeNull();

        $movement = InventoryMovement::where('garment_id', $g['m']->id)->where('movement_type', InventoryMovement::TYPE_STOCK_ADJUSTMENT)->firstOrFail();

        expect($g['m']->fresh()->current_status)->toBe(Garment::STATUS_DISPOSED)
            ->and(GarmentCurrentStock::where('garment_id', $g['m']->id)->value('current_status'))->toBe(Garment::STATUS_DISPOSED)
            ->and($movement->from_status)->toBe(Garment::STATUS_MISSING)
            ->and($movement->to_status)->toBe(Garment::STATUS_DISPOSED)
            ->and($movement->from_branch_id)->toBe($this->b1->id)
            ->and($movement->to_branch_id)->toBe($this->b1->id)
            ->and($movement->reference_type)->toBe('stock_adjustment')
            ->and((int) $movement->reference_id)->toBe((int) $row->id)
            ->and((int) $movement->performed_by)->toBe($this->admin->id)
            ->and($movement->notes)->toBe('Counted and reasoned: missing', 'the supervisor\'s reason is the movement\'s reason when the admin adds none');

        expect($row->reason)->toBe('Counted and reasoned: missing');

        $audit = AuditLog::where('action', 'stock.adjustment.approve')->firstOrFail();

        expect((int) $audit->reference_id)->toBe((int) $row->id)
            ->and((int) $audit->user_id)->toBe($this->admin->id)
            ->and($audit->new_values['to_status'])->toBe(Garment::STATUS_DISPOSED);

        Event::assertDispatched(StockAdjustmentDecided::class, fn (StockAdjustmentDecided $e) => $e->approved === true && $e->adjustmentType === StockAdjustment::TYPE_WRITE_OFF);
    });

    it('missing → restore: a RECOVERY movement missing → available at the branch where it was found, linked to the original missing report', function () {
        ['count' => $count, 'lines' => $lines, 'garments' => $g] = scadjSubmittedCount();
        $missingReport = InventoryMovement::where('garment_id', $g['m']->id)->where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)->firstOrFail();

        $row = $this->service->decide($lines['m']->fresh(), $this->admin, 'approve', ['adjustment_type' => 'restore', 'to_branch_id' => $this->b2->id], 'Found at Branch 2 behind the counter');

        expect($row->adjustment_type)->toBe(StockAdjustment::TYPE_RESTORE)
            ->and($row->from_status)->toBe(Garment::STATUS_MISSING)
            ->and($row->to_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) $row->to_branch_id)->toBe($this->b2->id)
            ->and((int) $row->missing_movement_id)->toBe((int) $missingReport->id, 'decision 6 — the recovery references the original missing report forever')
            ->and($row->reason)->toBe('Found at Branch 2 behind the counter');

        $recovery = InventoryMovement::where('garment_id', $g['m']->id)->where('movement_type', InventoryMovement::TYPE_RECOVERY)->firstOrFail();

        expect($recovery->from_status)->toBe(Garment::STATUS_MISSING)
            ->and($recovery->to_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) $recovery->to_branch_id)->toBe($this->b2->id)
            ->and($recovery->reference_type)->toBe('stock_adjustment')
            ->and((int) $recovery->reference_id)->toBe((int) $row->id)
            ->and($g['m']->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) $g['m']->fresh()->current_branch_id)->toBe($this->b2->id)
            ->and(GarmentCurrentStock::where('garment_id', $g['m']->id)->value('current_branch_id'))->toBe($this->b2->id)
            ->and(InventoryMovement::where('garment_id', $g['m']->id)->count())->toBe(2, 'the missing report AND the recovery — both rows forever');

        scadjExpectRefused(fn () => $this->service->decide($lines['u']->fresh(), $this->admin, 'approve', ['adjustment_type' => 'restore', 'to_branch_id' => $this->b2->id]), 'does not correct');
    });

    it('missing → restore requires the branch where it was found', function () {
        ['lines' => $lines] = scadjSubmittedCount();

        scadjExpectRefused(fn () => $this->service->decide($lines['m']->fresh(), $this->admin, 'approve', ['adjustment_type' => 'restore']), 'names to_branch_id');
        scadjExpectRefused(fn () => $this->service->decide($lines['m']->fresh(), $this->admin, 'approve', ['adjustment_type' => 'restore', 'to_branch_id' => 999999]), 'names to_branch_id');

        expect(StockAdjustment::count())->toBe(0);
    });

    it('unexpected → status_change to clearance: a stock_adjustment movement available → clearance where the garment sits', function () {
        ['lines' => $lines, 'garments' => $g] = scadjSubmittedCount();

        $row = $this->service->decide($lines['u']->fresh(), $this->admin, 'approve', ['to_status' => Garment::STATUS_CLEARANCE], 'Marked down on the spot');

        expect($row->adjustment_type)->toBe(StockAdjustment::TYPE_STATUS_CHANGE)
            ->and($row->from_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($row->to_status)->toBe(Garment::STATUS_CLEARANCE)
            ->and($g['u']->fresh()->current_status)->toBe(Garment::STATUS_CLEARANCE)
            ->and((int) $g['u']->fresh()->current_branch_id)->toBe($this->b2->id, 'where it sits — unchanged')
            ->and(GarmentCurrentStock::where('garment_id', $g['u']->id)->value('current_status'))->toBe(Garment::STATUS_CLEARANCE);

        $movement = InventoryMovement::where('garment_id', $g['u']->id)->firstOrFail();

        expect($movement->movement_type)->toBe(InventoryMovement::TYPE_STOCK_ADJUSTMENT)
            ->and($movement->from_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($movement->to_status)->toBe(Garment::STATUS_CLEARANCE)
            ->and((int) $movement->to_branch_id)->toBe($this->b2->id)
            ->and((int) $movement->reference_id)->toBe((int) $row->id);
    });

    it('unexpected → location_change: the garment\'s ledger branch moves to the count\'s branch (default), status unchanged', function () {
        ['lines' => $lines, 'garments' => $g] = scadjSubmittedCount();

        $row = $this->service->decide($lines['u']->fresh(), $this->admin, 'approve', ['adjustment_type' => 'location_change'], 'Found on OUR shelf — the ledger said Branch 2');

        expect($row->adjustment_type)->toBe(StockAdjustment::TYPE_LOCATION_CHANGE)
            ->and($row->from_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($row->to_status)->toBeNull()
            ->and((int) $row->from_branch_id)->toBe($this->b2->id)
            ->and((int) $row->to_branch_id)->toBe($this->b1->id)
            ->and($g['u']->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) $g['u']->fresh()->current_branch_id)->toBe($this->b1->id)
            ->and((int) GarmentCurrentStock::where('garment_id', $g['u']->id)->value('current_branch_id'))->toBe($this->b1->id);

        $movement = InventoryMovement::where('garment_id', $g['u']->id)->firstOrFail();

        expect($movement->movement_type)->toBe(InventoryMovement::TYPE_STOCK_ADJUSTMENT)
            ->and($movement->from_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($movement->to_status)->toBe(Garment::STATUS_AVAILABLE, 'status unchanged by a location_change')
            ->and((int) $movement->from_branch_id)->toBe($this->b2->id)
            ->and((int) $movement->to_branch_id)->toBe($this->b1->id);
    });

    it('unexpected → write_off: disposed', function () {
        ['lines' => $lines, 'garments' => $g] = scadjSubmittedCount();

        $row = $this->service->decide($lines['u']->fresh(), $this->admin, 'approve', ['adjustment_type' => 'write_off']);

        expect($row->to_status)->toBe(Garment::STATUS_DISPOSED)
            ->and($g['u']->fresh()->current_status)->toBe(Garment::STATUS_DISPOSED);
    });

    it('wrong_location → location_change: the garment\'s location becomes the counter\'s stated shelf; a foreign location is refused by name', function () {
        ['lines' => $lines, 'garments' => $g, 'shelf' => $shelf] = scadjSubmittedCount();
        $b1 = $this->b1;

        $row = $this->service->decide($lines['w']->fresh(), $this->admin, 'approve');

        expect($row->adjustment_type)->toBe(StockAdjustment::TYPE_LOCATION_CHANGE)
            ->and((int) $row->to_location_id)->toBe((int) $shelf->id)
            ->and((int) $row->to_branch_id)->toBe((int) $b1->id)
            ->and($g['w']->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) $g['w']->fresh()->current_location_id)->toBe((int) $shelf->id)
            ->and((int) GarmentCurrentStock::where('garment_id', $g['w']->id)->value('current_location_id'))->toBe((int) $shelf->id);
    });

    it('wrong_location → location_change naming a location of ANOTHER branch is refused by name — zero rows', function () {
        ['lines' => $lines, 'garments' => $g] = scadjSubmittedCount();

        scadjExpectRefused(
            fn () => $this->service->decide($lines['w']->fresh(), $this->admin, 'approve', ['to_location_id' => StockLocation::where('branch_id', $this->b2->id)->first()->id]),
            'does not belong to branch'
        );

        expect(StockAdjustment::count())->toBe(0)
            ->and($g['w']->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE);
    });

    it('wrong_status → status_change to available: the damage-blocked garment is corrected; bad targets are refused by name', function () {
        ['lines' => $lines, 'garments' => $g] = scadjSubmittedCount();

        scadjExpectRefused(fn () => $this->service->decide($lines['s']->fresh(), $this->admin, 'approve', ['to_status' => 'reserved']), 'names to_status among');
        scadjExpectRefused(fn () => $this->service->decide($lines['s']->fresh(), $this->admin, 'approve', ['to_status' => 'disposed']), 'names to_status among');
        scadjExpectRefused(fn () => $this->service->decide($lines['s']->fresh(), $this->admin, 'approve', ['to_status' => 'frozen']), 'names to_status among');

        $row = $this->service->decide($lines['s']->fresh(), $this->admin, 'approve', ['to_status' => Garment::STATUS_AVAILABLE], 'The tear was the tag, not the sleeve');

        expect($row->from_status)->toBe(Garment::STATUS_DAMAGED)
            ->and($row->to_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($g['s']->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and(GarmentCurrentStock::where('garment_id', $g['s']->id)->value('current_status'))->toBe(Garment::STATUS_AVAILABLE);

        $movement = InventoryMovement::where('garment_id', $g['s']->id)->orderByDesc('id')->first();

        expect($movement->movement_type)->toBe(InventoryMovement::TYPE_STOCK_ADJUSTMENT)
            ->and($movement->from_status)->toBe(Garment::STATUS_DAMAGED)
            ->and($movement->to_status)->toBe(Garment::STATUS_AVAILABLE);
    });

    it('a status_change on an IN_TRANSIT garment (a reserved one dispatched mid-count) is refused by name — the registry owns it; zero rows', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();
        $garment = scadjGarment($b1);
        $request = app(TransferService::class)->createRequest(supervisor($b1), $b1, $b2, [$garment->id]);
        $count = app(StockCountService::class)->initiate(supervisor($b1), $b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);
        $counter = salesperson($b1);

        app(StockCountService::class)->recordFinding($count, $garment->barcode, $counter);
        app(TransferService::class)->approve($request->fresh(), $this->admin);
        app(TransferService::class)->dispatch($request->fresh(), supervisor($b1));

        $count = app(StockCountService::class)->complete($count->fresh(), $counter);
        $line = StockCountLine::where('stock_count_id', $count->id)->where('garment_id', $garment->id)->first();

        expect($line->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_WRONG_STATUS);

        app(StockCountService::class)->submit($count->fresh(), supervisor($b1), [$line->id => 'Dispatched while we counted']);

        scadjExpectRefused(fn () => $this->service->decide($line->fresh(), $this->admin, 'approve', ['to_status' => Garment::STATUS_AVAILABLE]), 'the registry allows the correction from');

        expect(StockAdjustment::count())->toBe(0)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_IN_TRANSIT);
    });
});

/*
|--------------------------------------------------------------------------
| Once-only + atomicity
|--------------------------------------------------------------------------
*/

describe('decide — a line is decided exactly once; a failure rolls back row, movement and garment alike', function () {
    it('a second decision on the same line is refused by name with the existing row — no second row, no second movement', function () {
        ['lines' => $lines, 'garments' => $g] = scadjSubmittedCount();
        $first = $this->service->decide($lines['m']->fresh(), $this->admin, 'approve');

        try {
            $this->service->decide($lines['m']->fresh(), $this->admin, 'reject', [], 'Changed my mind');
            $this->fail('a decided line is immutable');
        } catch (StockCountException $e) {
            expect($e->getMessage())->toContain('#'.$first->id)
                ->and($e->getMessage())->toContain('approved');
        }

        expect(StockAdjustment::count())->toBe(1)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_ADJUSTMENT)->count())->toBe(1)
            ->and($g['m']->fresh()->current_status)->toBe(Garment::STATUS_DISPOSED);
    });

    it('rolls back the row, the movement and the garment when the approval\'s audit throws', function () {
        Event::fake([StockAdjustmentDecided::class]);
        ['lines' => $lines, 'garments' => $g] = scadjSubmittedCount();

        Event::listen(AuditableEvent::class, function (AuditableEvent $event) {
            if ($event->action === 'stock.adjustment.approve') {
                throw new RuntimeException('simulated decision failure after the movement landed');
            }
        });

        expect(fn () => $this->service->decide($lines['m']->fresh(), $this->admin, 'approve'))->toThrow(RuntimeException::class);

        expect(StockAdjustment::count())->toBe(0)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_ADJUSTMENT)->count())->toBe(0)
            ->and($g['m']->fresh()->current_status)->toBe(Garment::STATUS_MISSING)
            ->and(GarmentCurrentStock::where('garment_id', $g['m']->id)->value('current_status'))->toBe(Garment::STATUS_MISSING)
            ->and(AuditLog::where('action', 'stock.adjustment.approve')->count())->toBe(0);

        Event::assertNotDispatched(StockAdjustmentDecided::class);
    });
});
