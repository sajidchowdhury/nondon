<?php

/*
|--------------------------------------------------------------------------
| Session 7.4 — StockCountService::finalize() + cancel(): the whole-count
| decision and THE FREEZE RELEASE (WF-17 step 6, WF-18 step 5), and the
| initiator's cancellation
|--------------------------------------------------------------------------
|
| Acceptance criterion 3: the release restores clearance as clearance and
| available as available; a missing garment is not released; a rejected
| count keeps the missing flags.
|
| Fixture: a count at B1 with a FULL-BRANCH freeze over A (available), C
| (clearance), M (available — never scanned → missing → applied at
| submission) and X (a B2 garment scanned → unexpected → decided before
| finalize). Every finalize starts from a FRESH submitted count.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Sales\Services\SaleService;
use App\Modules\StockCount\Events\StockCountDecided;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Models\StockCountLine;
use App\Modules\StockCount\Services\StockAdjustmentService;
use App\Modules\StockCount\Services\StockCountService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->service = app(StockCountService::class);
    $this->admin = adminUser();
});

/*
|--------------------------------------------------------------------------
| Fixtures (scfin-prefixed — Pest file-scope functions are global)
|--------------------------------------------------------------------------
*/

/**
 * The submitted count of the header. When $decided, the unexpected line has an
 * approved adjustment — the count is ready for finalize(approve).
 *
 * @return array{count: StockCount, garments: array<string, Garment>, lines: array<string, StockCountLine>}
 */
function scfinSubmittedCount(bool $decided = true, ?Product $product = null): array
{
    $b1 = Branch::where('code', 'B1')->first();
    $b2 = Branch::where('code', 'B2')->first();
    $product ??= Product::factory()->create();

    $g = [
        'a' => Garment::factory()->atBranch($b1)->forProduct($product)->create(),
        'c' => Garment::factory()->atBranch($b1)->forProduct($product)->create(['current_status' => Garment::STATUS_CLEARANCE]),
        'm' => Garment::factory()->atBranch($b1)->forProduct($product)->create(),
        'x' => Garment::factory()->atBranch($b2)->forProduct($product)->create(),
    ];

    $counter = salesperson($b1);
    $count = app(StockCountService::class)->initiate(supervisor($b1), $b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH);

    foreach (['a', 'c', 'x'] as $key) {
        app(StockCountService::class)->recordFinding($count, $g[$key]->barcode, $counter);
    }

    $count = app(StockCountService::class)->complete($count->fresh(), $counter);

    $lines = [];
    foreach (['a', 'c', 'm', 'x'] as $key) {
        $lines[$key] = StockCountLine::where('stock_count_id', $count->id)->where('garment_id', $g[$key]->id)->first();
    }

    expect($lines['m']->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_MISSING)
        ->and($lines['x']->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_UNEXPECTED);

    $count = app(StockCountService::class)->submit($count->fresh(), supervisor($b1), [
        $lines['m']->id => 'Not on the shelf',
        $lines['x']->id => 'A Branch 2 garment on our shelf',
    ]);

    if ($decided) {
        // Every discrepancy line is decided: X relocated here; M left missing
        // (the rejected adjustment records WHY it stays).
        app(StockAdjustmentService::class)->decide($lines['x']->fresh(), adminUser(), 'approve', ['adjustment_type' => 'location_change']);
        app(StockAdjustmentService::class)->decide($lines['m']->fresh(), adminUser(), 'reject', [], 'Stays missing — a floor search is open (WF-20 may recover it)');
    }

    expect($g['m']->fresh()->current_status)->toBe(Garment::STATUS_MISSING);

    return ['count' => $count->fresh(), 'garments' => $g, 'lines' => $lines];
}

function scfinExpectRefused(callable $attempt, string $needle): void
{
    try {
        $attempt();
        test()->fail("Expected a refusal naming \"{$needle}\"");
    } catch (StockCountException $e) {
        expect($e->getMessage())->toContain($needle);
    }
}

function scfinReleaseMovements(StockCount $count): Collection
{
    return InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_RELEASE)
        ->where('reference_type', 'stock_count')
        ->where('reference_id', $count->id)
        ->orderBy('garment_id')
        ->get();
}

/*
|--------------------------------------------------------------------------
| Authority + state + the undecided-line gate
|--------------------------------------------------------------------------
*/

describe('finalize — authority, state and the every-line-decided gate', function () {
    it('is the admin\'s decision only; the count must be submitted; a decided count cannot be decided again', function () {
        ['count' => $count, 'lines' => $lines] = scfinSubmittedCount();

        scfinExpectRefused(fn () => $this->service->finalize($count->fresh(), supervisor($this->b1), 'approve'), 'inventory.adjust.approve');

        $count->update(['status' => StockCount::STATUS_COUNTED]);
        scfinExpectRefused(fn () => $this->service->finalize($count->fresh(), $this->admin, 'approve'), 'requires submitted');

        $count->update(['status' => StockCount::STATUS_SUBMITTED]);
        scfinExpectRefused(fn () => $this->service->finalize($count->fresh(), $this->admin, 'maybe'), '"approve" or "reject"');

        expect($count->fresh()->status)->toBe(StockCount::STATUS_SUBMITTED)
            ->and(scfinReleaseMovements($count))->toHaveCount(0);
    });

    it('an approval with an UNDECIDED discrepancy line is refused by name — the freeze holds, nothing changes', function () {
        ['count' => $count, 'garments' => $g] = scfinSubmittedCount(decided: false);

        try {
            $this->service->finalize($count->fresh(), $this->admin, 'approve');
            $this->fail('an undecided line must refuse the approval');
        } catch (StockCountException $e) {
            expect($e->getMessage())->toContain('2 discrepant line(s) without a decision')
                ->and($e->getMessage())->toContain($g['m']->barcode)
                ->and($e->getMessage())->toContain('missing');
        }

        expect($count->fresh()->status)->toBe(StockCount::STATUS_SUBMITTED)
            ->and($count->fresh()->isFrozen())->toBeTrue()
            ->and($g['a']->fresh()->current_status)->toBe(Garment::STATUS_FROZEN)
            ->and(scfinReleaseMovements($count))->toHaveCount(0);
    });
});

/*
|--------------------------------------------------------------------------
| Approve — THE FREEZE RELEASE
|--------------------------------------------------------------------------
*/

describe('finalize — approve: the release restores each garment to its pre-freeze status', function () {
    it('releases available as available and clearance AS CLEARANCE, skips the missing garment, stamps the document, audits and fires the event', function () {
        Event::fake([StockCountDecided::class]);
        [$product] = productWithPrice(1000, 500);
        ['count' => $count, 'garments' => $g] = scfinSubmittedCount(true, $product);

        expect($g['a']->fresh()->current_status)->toBe(Garment::STATUS_FROZEN)
            ->and($g['c']->fresh()->current_status)->toBe(Garment::STATUS_FROZEN)
            ->and($g['m']->fresh()->current_status)->toBe(Garment::STATUS_MISSING);

        $approved = $this->service->finalize($count->fresh(), $this->admin, 'approve');

        expect($approved->status)->toBe(StockCount::STATUS_APPROVED)
            ->and((int) $approved->approved_by)->toBe($this->admin->id)
            ->and($approved->approved_at)->not->toBeNull()
            ->and($approved->freeze_released_at)->not->toBeNull()
            ->and($approved->freeze_started_at)->not->toBeNull()
            ->and($approved->isFrozen())->toBeFalse()
            ->and($approved->rejected_at)->toBeNull();

        // The released pair — exactly their pre-freeze statuses.
        expect($g['a']->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and(GarmentCurrentStock::where('garment_id', $g['a']->id)->value('current_status'))->toBe(Garment::STATUS_AVAILABLE)
            ->and($g['c']->fresh()->current_status)->toBe(Garment::STATUS_CLEARANCE, 'clearance comes back as clearance — decision 1')
            ->and(GarmentCurrentStock::where('garment_id', $g['c']->id)->value('current_status'))->toBe(Garment::STATUS_CLEARANCE);

        // The missing garment is NOT released — its truth stands.
        expect($g['m']->fresh()->current_status)->toBe(Garment::STATUS_MISSING)
            ->and(InventoryMovement::where('garment_id', $g['m']->id)->where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_RELEASE)->count())->toBe(0);

        $releases = scfinReleaseMovements($count);

        expect($releases)->toHaveCount(2)
            ->and($releases->pluck('garment_id')->all())->toBe([$g['a']->id, $g['c']->id])
            ->and($releases->first()->from_status)->toBe(Garment::STATUS_FROZEN)
            ->and($releases->first()->to_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($releases->last()->from_status)->toBe(Garment::STATUS_FROZEN)
            ->and($releases->last()->to_status)->toBe(Garment::STATUS_CLEARANCE)
            ->and((int) $releases->first()->performed_by)->toBe($this->admin->id)
            ->and((int) $releases->first()->from_branch_id)->toBe($this->b1->id)
            ->and((int) $releases->first()->to_branch_id)->toBe($this->b1->id);

        $audit = AuditLog::where('action', 'stock_count.approve')->firstOrFail();

        expect($audit->category)->toBe('stock_count')
            ->and((int) $audit->user_id)->toBe($this->admin->id)
            ->and($audit->new_values['released_count'])->toBe(2)
            ->and($audit->new_values['adjustments_by_decision'])->toEqual(['approved' => 1, 'rejected' => 1])
            ->and($audit->new_values['missing_kept'])->toBeFalse();

        Event::assertDispatched(StockCountDecided::class, function (StockCountDecided $e) use ($count) {
            return $e->countId === (int) $count->id && $e->approved === true && $e->decidedBy === $this->admin->id;
        });

        // The released garment is sellable again — the POS sale goes through.
        $seller = salesperson($this->b1);
        $this->actingAs($seller);
        app(SaleService::class)->complete($seller, $this->b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $g['a']->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);

        expect($g['a']->fresh()->current_status)->toBe(Garment::STATUS_SOLD);
    });

    it('a full-branch freeze on a SELECTIVE scope releases garments WITHOUT lines too — the release is driven by the freeze movements', function () {
        $b1 = Branch::where('code', 'B1')->first();
        $p1 = Product::factory()->create();
        $p2 = Product::factory()->create();
        $inScope = Garment::factory()->atBranch($b1)->forProduct($p1)->create();
        $outOfScope = Garment::factory()->atBranch($b1)->forProduct($p2)->create();

        $counter = salesperson($b1);
        $count = $this->service->initiate(supervisor($b1), $b1, StockCount::SCOPE_SELECTIVE, ['products' => [$p1->id]], StockCount::FREEZE_FULL_BRANCH);

        expect($count->lines()->count())->toBe(1)
            ->and($outOfScope->fresh()->current_status)->toBe(Garment::STATUS_FROZEN, 'frozen without a line');

        $this->service->recordFinding($count, $inScope->barcode, $counter);
        $count = $this->service->complete($count->fresh(), $counter);
        $count = $this->service->submit($count->fresh(), supervisor($b1), []);

        $this->service->finalize($count->fresh(), $this->admin, 'approve');

        expect($inScope->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($outOfScope->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE, 'released although it had no line')
            ->and(scfinReleaseMovements($count))->toHaveCount(2);
    });
});

/*
|--------------------------------------------------------------------------
| Reject — the whole count; the missing flags STAY
|--------------------------------------------------------------------------
*/

describe('finalize — reject: the mandatory reason, the freeze released, the missing flags kept', function () {
    it('refuses a rejection without a reason by name', function () {
        ['count' => $count] = scfinSubmittedCount();

        scfinExpectRefused(fn () => $this->service->finalize($count->fresh(), $this->admin, 'reject'), 'A reason is required');

        expect($count->fresh()->status)->toBe(StockCount::STATUS_SUBMITTED);
    });

    it('rejects the count with the reason, releases the freeze, and KEEPS the missing flags', function () {
        Event::fake([StockCountDecided::class]);
        ['count' => $count, 'garments' => $g] = scfinSubmittedCount();

        $rejected = $this->service->finalize($count->fresh(), $this->admin, 'reject', 'The count sheet was copied from last year — recount next week');

        expect($rejected->status)->toBe(StockCount::STATUS_REJECTED)
            ->and((int) $rejected->rejected_by)->toBe($this->admin->id)
            ->and($rejected->rejected_at)->not->toBeNull()
            ->and($rejected->rejection_reason)->toBe('The count sheet was copied from last year — recount next week')
            ->and($rejected->approved_at)->toBeNull()
            ->and($rejected->freeze_released_at)->not->toBeNull()
            ->and($rejected->isFrozen())->toBeFalse();

        expect($g['a']->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($g['c']->fresh()->current_status)->toBe(Garment::STATUS_CLEARANCE)
            ->and($g['m']->fresh()->current_status)->toBe(Garment::STATUS_MISSING, 'the missing report is a fact — it stays')
            ->and(scfinReleaseMovements($count))->toHaveCount(2);

        $audit = AuditLog::where('action', 'stock_count.reject')->firstOrFail();

        expect($audit->new_values['missing_kept'])->toBeTrue()
            ->and($audit->new_values['released_count'])->toBe(2)
            ->and($audit->reason)->toBe('The count sheet was copied from last year — recount next week');

        Event::assertDispatched(StockCountDecided::class, fn (StockCountDecided $e) => $e->approved === false);
    });
});

/*
|--------------------------------------------------------------------------
| Cancel — the initiator's pre-submission cancellation
|--------------------------------------------------------------------------
*/

describe('cancel — the initiator\'s cancellation before submission releases the freeze and keeps the lines', function () {
    it('the initiator cancels an in_progress count with a mandatory reason: rejected, freeze released, lines retained', function () {
        Event::fake([StockCountDecided::class]);
        $initiator = supervisor($this->b1);
        $garment = Garment::factory()->atBranch($this->b1)->create();
        $count = $this->service->initiate($initiator, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH);

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_FROZEN);

        scfinExpectRefused(fn () => $this->service->cancel($count->fresh(), $initiator, '  '), 'A reason is required');

        $cancelled = $this->service->cancel($count->fresh(), $initiator, 'Freeze was wrong — the transfer must dispatch tonight');

        expect($cancelled->status)->toBe(StockCount::STATUS_REJECTED)
            ->and((int) $cancelled->rejected_by)->toBe($initiator->id)
            ->and($cancelled->rejection_reason)->toBe('Freeze was wrong — the transfer must dispatch tonight')
            ->and($cancelled->freeze_released_at)->not->toBeNull()
            ->and($cancelled->isFrozen())->toBeFalse()
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and(scfinReleaseMovements($count))->toHaveCount(1)
            ->and(StockCountLine::where('stock_count_id', $count->id)->count())->toBe(1, 'the lines are history');

        $audit = AuditLog::where('action', 'stock_count.reject')->firstOrFail();

        expect($audit->new_values['cancelled'])->toBeTrue()
            ->and($audit->new_values['cancelled_by_initiator'])->toBeTrue()
            ->and($audit->new_values['released_count'])->toBe(1)
            ->and($audit->new_values['lines_retained'])->toBe(1);

        Event::assertDispatched(StockCountDecided::class, fn (StockCountDecided $e) => $e->approved === false);
    });

    it('refuses another branch supervisor by name, lets the admin cancel, and refuses a submitted count (the rejection path owns it)', function () {
        $initiator = supervisor($this->b1);
        $garment = Garment::factory()->atBranch($this->b1)->create();
        $count = $this->service->initiate($initiator, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH);

        // A DIFFERENT supervisor of the same branch is not the initiator.
        scfinExpectRefused(fn () => $this->service->cancel($count->fresh(), supervisor($this->b1), 'Not mine to cancel'), 'may be cancelled only by its initiator');

        $count->update(['status' => StockCount::STATUS_COUNTED]);
        $cancelled = $this->service->cancel($count->fresh(), $this->admin, 'Admin cancelled a stuck count');

        expect($cancelled->status)->toBe(StockCount::STATUS_REJECTED)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE);

        $other = $this->service->initiate($initiator, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);
        $other->update(['status' => StockCount::STATUS_SUBMITTED]);

        scfinExpectRefused(fn () => $this->service->cancel($other->fresh(), $initiator, 'Too late'), 'requires planned|in_progress|counted');
    });
});
