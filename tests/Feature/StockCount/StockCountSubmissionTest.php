<?php

/*
|--------------------------------------------------------------------------
| Session 7.4 — StockCountService::submit(): the reasoned submission and
| THE MISSING LINES APPLIED (WF-17 step 5, docs/25 §3.7 decision 3)
|--------------------------------------------------------------------------
|
| Acceptance criterion 1: a missing reason refused by name; the missing
| lines → missing_report movements exactly; the audit + event. Plus the
| private-disk evidence (the 6.5 pattern), the registry's named refusal
| when a missing line's garment left the from-set (a none-freeze count
| that kept trading), and the rollback atomicity (evidence deleted, zero
| movements).
*/

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Sales\Services\SaleService;
use App\Modules\StockCount\Events\GarmentReportedMissing;
use App\Modules\StockCount\Events\StockCountSubmitted;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Models\StockCountLine;
use App\Modules\StockCount\Services\StockCountService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->channel = Branch::where('is_online_channel', true)->first();
    $this->service = app(StockCountService::class);
    $this->supervisor = supervisor($this->b1);
    $this->counter = salesperson($this->b1);
});

/*
|--------------------------------------------------------------------------
| Fixtures (scs-prefixed — Pest file-scope functions are global)
|--------------------------------------------------------------------------
*/

function scsGarment(Branch $branch, string $status = Garment::STATUS_AVAILABLE, ?Product $product = null): Garment
{
    return Garment::factory()->atBranch($branch)->forProduct($product ?? Product::factory()->create())->create(['current_status' => $status]);
}

/**
 * A count at B1 driven to `counted` through the REAL flows: n expected
 * garments, the first $scanned of them found, the rest left as `missing`.
 *
 * @return array{0: StockCount, 1: array<string, Garment>} the count + the garments keyed 'g1'..'gN'
 */
function scsCountedCount(int $garments = 3, int $scanned = 1, string $freeze = StockCount::FREEZE_FULL_BRANCH, ?Product $product = null): array
{
    $product ??= Product::factory()->create();
    $made = [];
    for ($i = 1; $i <= $garments; $i++) {
        // g3 (when present) is clearance stock — the sellable pair is exercised.
        $made["g{$i}"] = scsGarment(Branch::where('code', 'B1')->first(), $i === 3 ? Garment::STATUS_CLEARANCE : Garment::STATUS_AVAILABLE, $product);
    }

    $count = app(StockCountService::class)->initiate(supervisor(Branch::where('code', 'B1')->first()), Branch::where('code', 'B1')->first(), StockCount::SCOPE_FULL, null, $freeze);

    $counter = salesperson(Branch::where('code', 'B1')->first());
    for ($i = 1; $i <= $scanned; $i++) {
        app(StockCountService::class)->recordFinding($count, $made["g{$i}"]->barcode, $counter);
    }

    return [app(StockCountService::class)->complete($count->fresh(), $counter), $made];
}

function scsReasonsFor(StockCount $count, string $reason = 'Not on the shelf — counted twice'): array
{
    return StockCountLine::where('stock_count_id', $count->id)
        ->where('discrepancy_type', '<>', StockCountLine::DISCREPANCY_NONE)
        ->pluck('id')
        ->mapWithKeys(fn ($id) => [(int) $id => $reason])
        ->all();
}

function scsExpectRefused(callable $attempt, string $needle): void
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
| Authority + state
|--------------------------------------------------------------------------
*/

describe('submit — authority and state', function () {
    it('refuses a salesperson (count token only), a supervisor of another branch, and non-counted counts — all by name', function () {
        [$count] = scsCountedCount(2, 1);
        $reasons = scsReasonsFor($count);

        scsExpectRefused(fn () => $this->service->submit($count->fresh(), $this->counter, $reasons), 'stock_count.submit');
        scsExpectRefused(fn () => $this->service->submit($count->fresh(), supervisor($this->b2), $reasons), 'OWN branch only');

        $count->update(['status' => StockCount::STATUS_IN_PROGRESS]);
        scsExpectRefused(fn () => $this->service->submit($count->fresh(), $this->supervisor, $reasons), 'requires counted');

        expect(InventoryMovement::where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)->count())->toBe(0);
    });

    it('lets the admin submit at any branch and the online supervisor submit the channel', function () {
        [$count] = scsCountedCount(2, 1);

        $this->service->submit($count->fresh(), adminUser(), scsReasonsFor($count));
        expect($count->fresh()->status)->toBe(StockCount::STATUS_SUBMITTED);

        $channelGarment = scsGarment($this->channel);
        $channelCount = $this->service->initiate(onlineSupervisor(), $this->channel, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);
        $this->service->recordFinding($channelCount, $channelGarment->barcode, onlineTeamMember());
        $this->service->complete($channelCount->fresh(), onlineTeamMember());

        $submitted = $this->service->submit($channelCount->fresh(), onlineSupervisor(), []);

        expect($submitted->status)->toBe(StockCount::STATUS_SUBMITTED);
    });

    it('refuses a second submission of a submitted count by name', function () {
        [$count] = scsCountedCount(2, 1);
        $this->service->submit($count->fresh(), $this->supervisor, scsReasonsFor($count));

        scsExpectRefused(fn () => $this->service->submit($count->fresh(), $this->supervisor, []), 'requires counted');
    });
});

/*
|--------------------------------------------------------------------------
| The mandatory reason
|--------------------------------------------------------------------------
*/

describe('submit — every discrepancy needs a reason (WF-17 step 5b)', function () {
    it('refuses by name when a discrepant line has no reason — the count, the number undecided and the first line/garment named; zero movements', function () {
        [$count, $g] = scsCountedCount(3, 1);
        $reasons = scsReasonsFor($count);
        $undecidedId = array_key_last($reasons);
        unset($reasons[$undecidedId]);

        $missingLine = StockCountLine::find($undecidedId);

        try {
            $this->service->submit($count->fresh(), $this->supervisor, $reasons);
            $this->fail('a missing reason must refuse');
        } catch (StockCountException $e) {
            expect($e->getMessage())->toContain($count->count_number)
                ->and($e->getMessage())->toContain('1 discrepant line(s) without a reason')
                ->and($e->getMessage())->toContain("line #{$undecidedId}")
                ->and($e->getMessage())->toContain($missingLine->garment->barcode)
                ->and($e->getMessage())->toContain('missing');
        }

        expect($count->fresh()->status)->toBe(StockCount::STATUS_COUNTED)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)->count())->toBe(0)
            ->and($g['g2']->fresh()->current_status)->toBe(Garment::STATUS_FROZEN, 'nothing applied');
    });

    it('a blank reason is no reason', function () {
        [$count] = scsCountedCount(2, 1);
        $reasons = scsReasonsFor($count);
        $reasons[array_key_first($reasons)] = '   ';

        try {
            $this->service->submit($count->fresh(), $this->supervisor, $reasons);
            $this->fail('a blank reason must refuse');
        } catch (StockCountException $e) {
            expect($e->getMessage())->toContain('without a reason');
        }
    });
});

/*
|--------------------------------------------------------------------------
| THE MISSING LINES APPLIED (decision 3)
|--------------------------------------------------------------------------
*/

describe('submit — the missing lines become missing_report movements inside the submission transaction', function () {
    it('every missing garment (frozen under the count\'s freeze, or clearance) gets ONE missing_report movement; the count is submitted; the audit and the events fire', function () {
        Event::fake([StockCountSubmitted::class, GarmentReportedMissing::class]);
        [$count, $g] = scsCountedCount(4, 1);
        // g1 was found; g2, g3, g4 were never scanned — all frozen by the
        // full-branch freeze at initiation, all `missing` at completion.
        $reasons = scsReasonsFor($count, 'Not found on the shelf');

        expect($g['g2']->fresh()->current_status)->toBe(Garment::STATUS_FROZEN);

        $submitted = $this->service->submit($count->fresh(), $this->supervisor, $reasons);

        expect($submitted->status)->toBe(StockCount::STATUS_SUBMITTED)
            ->and($submitted->submitted_at)->not->toBeNull()
            ->and((int) $submitted->verified_by)->toBe($this->supervisor->id)
            ->and($submitted->approved_at)->toBeNull();

        $missingMovements = InventoryMovement::where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)->orderBy('garment_id')->get();

        expect($missingMovements->count())->toBe(3)
            ->and($missingMovements->pluck('garment_id')->all())->toBe([$g['g2']->id, $g['g3']->id, $g['g4']->id]);

        foreach (['g2', 'g3', 'g4'] as $key) {
            $garment = $g[$key]->fresh();
            expect($garment->current_status)->toBe(Garment::STATUS_MISSING)
                ->and(GarmentCurrentStock::where('garment_id', $garment->id)->value('current_status'))->toBe(Garment::STATUS_MISSING)
                ->and(InventoryMovement::where('garment_id', $garment->id)->where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)->count())->toBe(1);
        }

        $movement = $missingMovements->first();
        expect($movement->from_status)->toBe(Garment::STATUS_FROZEN)
            ->and($movement->to_status)->toBe(Garment::STATUS_MISSING)
            ->and($movement->reference_type)->toBe('stock_count')
            ->and((int) $movement->reference_id)->toBe((int) $count->id)
            ->and((int) $movement->performed_by)->toBe($this->supervisor->id)
            ->and($movement->notes)->toContain('Not found on the shelf');

        // The found garment is untouched; no other movement type was written.
        expect($g['g1']->fresh()->current_status)->toBe(Garment::STATUS_FROZEN)
            ->and(InventoryMovement::where('movement_type', '<>', InventoryMovement::TYPE_STOCK_COUNT_FREEZE)->where('movement_type', '<>', InventoryMovement::TYPE_MISSING_REPORT)->count())->toBe(0);

        // The reasons land on the lines.
        foreach (StockCountLine::where('stock_count_id', $count->id)->where('discrepancy_type', 'missing')->get() as $line) {
            expect($line->reason)->toBe('Not found on the shelf');
        }

        $audit = AuditLog::where('action', 'stock_count.submit')->firstOrFail();

        expect($audit->category)->toBe('stock_count')
            ->and((int) $audit->user_id)->toBe($this->supervisor->id)
            ->and($audit->new_values['discrepancy_count'])->toBe(3)
            ->and($audit->new_values['missing_applied_count'])->toBe(3)
            ->and($audit->new_values['evidence_count'])->toBe(0);

        Event::assertDispatchedTimes(GarmentReportedMissing::class, 3);
        Event::assertDispatched(StockCountSubmitted::class, function (StockCountSubmitted $event) use ($count) {
            return $event->countId === (int) $count->id
                && $event->branchId === (int) $this->b1->id
                && $event->submittedBy === $this->supervisor->id
                && $event->discrepancyCount === 3;
        });
    });

    it('a missing line whose garment left the from-set (sold under a none-freeze count) refuses the whole submission by name — nothing written', function () {
        // A none-freeze count: the branch kept trading — the garments carry a priced product.
        [$product] = productWithPrice(1000, 500);
        [$count, $g] = scsCountedCount(2, 1, StockCount::FREEZE_NONE, $product);

        // g2 was never found, but a POS sale sold it after the completion.
        $seller = salesperson($this->b1);
        $this->actingAs($seller);
        app(SaleService::class)->complete($seller, $this->b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $g['g2']->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);

        expect($g['g2']->fresh()->current_status)->toBe(Garment::STATUS_SOLD);

        scsExpectRefused(fn () => $this->service->submit($count->fresh(), $this->supervisor, scsReasonsFor($count)), 'cannot be applied at submission');

        expect($count->fresh()->status)->toBe(StockCount::STATUS_COUNTED)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)->count())->toBe(0);
    });

    it('a count with no discrepancy submits with no reasons, applies nothing, and reports zero', function () {
        Event::fake([StockCountSubmitted::class]);
        [$count] = scsCountedCount(2, 2);

        $submitted = $this->service->submit($count->fresh(), $this->supervisor, []);

        expect($submitted->status)->toBe(StockCount::STATUS_SUBMITTED)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)->count())->toBe(0)
            ->and(AuditLog::where('action', 'stock_count.submit')->firstOrFail()->new_values['discrepancy_count'])->toBe(0);

        Event::assertDispatched(StockCountSubmitted::class, fn (StockCountSubmitted $e) => $e->discrepancyCount === 0);
    });
});

/*
|--------------------------------------------------------------------------
| Evidence — the private disk (rule 8, the 6.5 pattern)
|--------------------------------------------------------------------------
*/

describe('submit — per-line evidence on the PRIVATE disk', function () {
    it('stores a valid file under the private disk, records it on the line and in the audit, and never touches the public disk', function () {
        [$count] = scsCountedCount(2, 1);
        $line = StockCountLine::where('stock_count_id', $count->id)->where('discrepancy_type', 'missing')->first();

        // The private disk, faked for test isolation; the CONFIG fact it is the
        // private root (never the public disk or the public symlink) is asserted too.
        Storage::fake('local');

        $this->service->submit($count->fresh(), $this->supervisor, scsReasonsFor($count), [
            $line->id => UploadedFile::fake()->image('shelf.jpg', 10, 10),
        ]);

        $path = $line->fresh()->evidence_path;

        expect($path)->not->toBeNull()
            ->and($path)->toStartWith('stock-counts/'.$count->count_number.'/line-'.$line->id.'-')
            ->and(Storage::disk('local')->exists($path))->toBeTrue()
            ->and(Storage::disk('public')->exists($path))->toBeFalse()
            ->and(config('filesystems.disks.local.root'))->toBe(storage_path('app/private'), 'the local disk IS the private root')
            ->and(config('filesystems.disks.public.root'))->toBe(storage_path('app/public'))
            ->and(AuditLog::where('action', 'stock_count.submit')->firstOrFail()->new_values['evidence_count'])->toBe(1);
    });

    it('refuses a disallowed type and an oversized file by name — nothing stored, the count still counted', function () {
        Storage::fake('local');
        [$count] = scsCountedCount(2, 1);
        $line = StockCountLine::where('stock_count_id', $count->id)->where('discrepancy_type', 'missing')->first();

        scsExpectRefused(
            fn () => $this->service->submit($count->fresh(), $this->supervisor, scsReasonsFor($count), [
                $line->id => UploadedFile::fake()->create('shelf.exe', 5, 'application/octet-stream'),
            ]),
            'is not among'
        );

        config(['nondon.stock_counts.evidence_max_kb' => 1]);

        scsExpectRefused(
            fn () => $this->service->submit($count->fresh(), $this->supervisor, scsReasonsFor($count), [
                $line->id => UploadedFile::fake()->create('shelf.jpg', 2048, 'image/jpeg'),
            ]),
            'exceeds the'
        );

        expect($count->fresh()->status)->toBe(StockCount::STATUS_COUNTED)
            ->and($line->fresh()->evidence_path)->toBeNull()
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    });

    it('ignores evidence keyed to a non-discrepant line and never stores it', function () {
        Storage::fake('local');
        [$count] = scsCountedCount(2, 1);
        $cleanLine = StockCountLine::where('stock_count_id', $count->id)->where('discrepancy_type', 'none')->first();

        $this->service->submit($count->fresh(), $this->supervisor, scsReasonsFor($count), [
            $cleanLine->id => UploadedFile::fake()->image('fine.jpg', 5, 5),
        ]);

        expect($cleanLine->fresh()->evidence_path)->toBeNull()
            ->and(Storage::disk('local')->allFiles())->toBe([]);
    });
});

/*
|--------------------------------------------------------------------------
| Atomicity
|--------------------------------------------------------------------------
*/

describe('submit — a failure mid-transaction leaves ZERO movements, the lines\' reasons unwritten, and the stored evidence deleted', function () {
    it('rolls back everything when the second missing movement\'s audit throws', function () {
        Event::fake([StockCountSubmitted::class, GarmentReportedMissing::class]);
        Storage::fake('local');
        [$count, $g] = scsCountedCount(3, 1);
        $line = StockCountLine::where('stock_count_id', $count->id)->where('discrepancy_type', 'missing')->orderBy('id')->first();
        $reasons = scsReasonsFor($count, 'Doomed submission');

        $movements = 0;
        Event::listen(AuditableEvent::class, function (AuditableEvent $event) use (&$movements) {
            if ($event->action === 'inventory.movement' && str_contains((string) ($event->newValues['movement_type'] ?? ''), 'missing_report') && ++$movements === 2) {
                throw new RuntimeException('simulated submission failure after one missing report landed');
            }
        });

        expect(fn () => $this->service->submit($count->fresh(), $this->supervisor, $reasons, [
            $line->id => UploadedFile::fake()->image('shelf.jpg', 5, 5),
        ]))->toThrow(RuntimeException::class);

        expect($count->fresh()->status)->toBe(StockCount::STATUS_COUNTED)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)->count())->toBe(0)
            ->and($g['g2']->fresh()->current_status)->toBe(Garment::STATUS_FROZEN)
            ->and($g['g3']->fresh()->current_status)->toBe(Garment::STATUS_FROZEN)
            ->and($line->fresh()->reason)->toBeNull()
            ->and($line->fresh()->evidence_path)->toBeNull()
            ->and(Storage::disk('local')->allFiles())->toBe([], 'the stored file was deleted — no orphan')
            ->and(AuditLog::where('action', 'stock_count.submit')->count())->toBe(0);

        Event::assertNotDispatched(StockCountSubmitted::class);
        Event::assertNotDispatched(GarmentReportedMissing::class);
    });
});
