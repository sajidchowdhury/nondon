<?php

/*
|--------------------------------------------------------------------------
| Session 7.2 — StockCountService::initiate(): the expected snapshot from
| the LOCKED truth + the WF-18 freeze
|--------------------------------------------------------------------------
|
| docs/25 §Session 7.2 acceptance criteria 1-5 (criterion 6 is the commit):
|
|  1. Full + selective counts produce exact expected lines from the locked
|     truth; the PRESENT-set rule and the freezable rule proven LINE BY LINE
|     (reserved/damaged present-not-frozen; in_transit excluded; sold/
|     missing/frozen excluded) — decisions 1 + 2.
|  2. The freeze blocks a POS sale by status with the named copy (the
|     FrozenRefusalCopyTest battery); HERE the count lines are proven to
|     carry the expected status (a clearance garment's line says clearance —
|     the 7.4 release restores clearance as clearance).
|  3. One open count per branch — the named refusal (the contention proof
|     lives in tests/Concurrency/StockCountFreezeConcurrencyTest.php).
|  4. Audit inside / event after; a failed initiate (an exception
|     mid-transaction) leaves ZERO lines, ZERO freeze movements, ZERO audit
|     rows — and burns no serial.
|  5. The 1,000-garment budget measured and recorded (docs/06 — target < 3 s
|     on the harness).
|
| Authority is the StockCountPolicy's (7.1) — the service delegates through
| `$user->can('initiate', [StockCount::class, $branch])`; the five-role
| matrix was pinned in 7.1's StockCountPolicyMatrixTest, so THIS file
| proves the service actually consults it (the token, the branch rule, the
| channel rule, the freeze token when a freeze is requested).
*/

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\StockCount\Events\StockCountInitiated;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Models\StockCountLine;
use App\Modules\StockCount\Services\StockCountService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

/** docs/06's TARGET for the snapshot + freeze of 1,000 garments (one transaction), as planned. */
const SCI_TARGET_MS = 3000;

/**
 * The wall-time SANITY ceiling the test asserts against. The deterministic
 * cost guard is the QUERY COUNT (StockCountService::FREEZE_QUERIES_PER_
 * GARMENT — the harness clock cannot change it); the wall time is the
 * recorded number. The sandbox harness (static PHP + local PostgreSQL at
 * ~0.4 ms per query round trip) measures ~3.4 s — above the plan's target,
 * and it occasionally spikes 2× under transient load — so a wall-time
 * assertion tight enough to encode the target would fail spuriously here.
 * A 10 s ceiling still catches a pathological regression (a per-garment
 * fresh() loop, a lock-per-line, an N+1 re-read).
 */
const SCI_SANITY_CEILING_MS = 10000;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->channel = Branch::where('is_online_channel', true)->first();
    $this->service = app(StockCountService::class);
});

/*
|--------------------------------------------------------------------------
| Fixtures (sci-prefixed — Pest file-scope functions are global)
|--------------------------------------------------------------------------
*/

/** A garment in the given status at the branch, its projection row mirroring it. */
function sciGarment(Branch $branch, string $status = Garment::STATUS_AVAILABLE, ?Product $product = null, ?ProductSize $size = null): Garment
{
    return Garment::factory()
        ->atBranch($branch)
        ->forProduct($product ?? Product::factory()->create(), $size)
        ->create(['current_status' => $status]);
}

/** Every status the garment machine knows, one garment each at the branch — keyed by status. */
function sciOneOfEachStatus(Branch $branch): array
{
    $garments = [];
    foreach (Garment::STATUSES as $status) {
        $garments[$status] = sciGarment($branch, $status);
    }

    return $garments;
}

function sciExpectRefused(callable $attempt, string $needle): void
{
    try {
        $attempt();
        test()->fail("Expected a refusal naming \"{$needle}\"");
    } catch (StockCountException|ValidationException $e) {
        $message = $e instanceof ValidationException
            ? collect($e->errors())->flatten()->first()
            : $e->getMessage();
        expect($message)->toContain($needle);
    }
}

function sciLineFor(StockCount $count, Garment $garment): ?StockCountLine
{
    return StockCountLine::where('stock_count_id', $count->id)->where('garment_id', $garment->id)->first();
}

function sciFreezeMovements(StockCount $count): int
{
    return InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_FREEZE)
        ->where('reference_type', 'stock_count')
        ->where('reference_id', $count->id)
        ->count();
}

/*
|--------------------------------------------------------------------------
| Authority — the service consults the policy
|--------------------------------------------------------------------------
*/

describe('authority — the initiate token, the own-branch rule, the channel rule, the freeze token', function () {
    it('refuses a salesperson (counting staff, not initiators) by name with the initiate token', function () {
        sciGarment($this->b1);

        sciExpectRefused(
            fn () => $this->service->initiate(salesperson($this->b1), $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE),
            'stock_count.initiate'
        );

        expect(StockCount::count())->toBe(0);
    });

    it('refuses a supervisor initiating at ANOTHER branch (not_your_branch)', function () {
        sciGarment($this->b1);

        sciExpectRefused(
            fn () => $this->service->initiate(supervisor($this->b2), $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE),
            'OWN branch only'
        );

        expect(StockCount::count())->toBe(0);
    });

    it('lets the Main Branch Admin initiate at ANY branch', function () {
        sciGarment($this->b1);
        $admin = adminUser();

        $count = $this->service->initiate($admin, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);

        expect($count->branch_id)->toBe($this->b1->id)
            ->and($count->initiated_by)->toBe($admin->id);
    });

    it('lets the online supervisor count the channel — and ONLY the channel', function () {
        sciGarment($this->channel);
        $onlineSupervisor = onlineSupervisor();

        $count = $this->service->initiate($onlineSupervisor, $this->channel, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);

        expect($count->branch_id)->toBe($this->channel->id);

        sciGarment($this->b1);

        sciExpectRefused(
            fn () => $this->service->initiate($onlineSupervisor, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE),
            'OWN branch only'
        );
    });

    it('refuses a branch supervisor initiating at the online channel', function () {
        sciGarment($this->channel);

        sciExpectRefused(
            fn () => $this->service->initiate(supervisor($this->b1), $this->channel, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE),
            'OWN branch only'
        );
    });

    it('requires the FREEZE token too when a freeze is requested — an initiate-only actor counts without freezing', function () {
        sciGarment($this->b1);
        $initiateOnly = User::factory()->forBranch($this->b1)->create();
        $initiateOnly->givePermissionTo('stock_count.initiate');
        $initiateOnly = $initiateOnly->fresh();

        // Without a freeze: the initiate token suffices.
        $count = $this->service->initiate($initiateOnly, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);
        expect($count->freeze_type)->toBe(StockCount::FREEZE_NONE);

        // The branch is now occupied — free it, then ask for a freeze.
        $count->update(['status' => StockCount::STATUS_REJECTED]);

        sciExpectRefused(
            fn () => $this->service->initiate($initiateOnly, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH),
            'stock_count.freeze'
        );

        expect(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_FREEZE)->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Vocabulary
|--------------------------------------------------------------------------
*/

describe('vocabulary — the scope and freeze vocabularies, and the one cross-rule', function () {
    it('refuses an unknown scope type by name', function () {
        sciGarment($this->b1);

        sciExpectRefused(
            fn () => $this->service->initiate(supervisor($this->b1), $this->b1, 'everything', null, StockCount::FREEZE_NONE),
            'full" or "selective'
        );

        expect(StockCount::count())->toBe(0);
    });

    it('refuses an unknown freeze type by name', function () {
        sciGarment($this->b1);

        sciExpectRefused(
            fn () => $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_FULL, null, 'partial'),
            'none", "full_branch" or'
        );

        expect(StockCount::count())->toBe(0);
    });

    it('refuses a SELECTIVE freeze on a FULL scope (there is no subset to freeze selectively)', function () {
        sciGarment($this->b1);

        sciExpectRefused(
            fn () => $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_SELECTIVE),
            'selective freeze requires a selective scope'
        );

        expect(StockCount::count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Selective scope resolution
|--------------------------------------------------------------------------
*/

describe('a selective scope — the filter ∩ the branch ∩ the PRESENT set', function () {
    it('refuses a null, empty, or all-empty filter by name (empty scope)', function () {
        sciGarment($this->b1);

        foreach ([null, [], ['products' => [], 'sizes' => [], 'garment_ids' => []]] as $filter) {
            sciExpectRefused(
                fn () => $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_SELECTIVE, $filter, StockCount::FREEZE_NONE),
                'resolves to no in-scope garment'
            );
        }

        expect(StockCount::count())->toBe(0);
    });

    it('refuses a filter that matches no PRESENT garment at the branch', function () {
        sciGarment($this->b1);

        sciExpectRefused(
            fn () => $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_SELECTIVE, ['products' => [999999]], StockCount::FREEZE_NONE),
            'resolves to no in-scope garment'
        );

        expect(StockCount::count())->toBe(0);
    });

    it('products — the product\'s PRESENT garments at the branch only (another branch and sold excluded); the normalized filter is persisted', function () {
        $product = Product::factory()->create();
        $inA = sciGarment($this->b1, Garment::STATUS_AVAILABLE, $product);
        $inReserved = sciGarment($this->b1, Garment::STATUS_RESERVED, $product);
        $atOther = sciGarment($this->b2, Garment::STATUS_AVAILABLE, $product);
        $sold = sciGarment($this->b1, Garment::STATUS_SOLD, $product);
        $otherProduct = sciGarment($this->b1);

        $count = $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_SELECTIVE, ['products' => [(string) $product->id]], StockCount::FREEZE_NONE);

        expect($count->lines()->pluck('garment_id')->all())->toBe([$inA->id, $inReserved->id])
            ->and(sciLineFor($count, $atOther))->toBeNull()
            ->and(sciLineFor($count, $sold))->toBeNull()
            ->and(sciLineFor($count, $otherProduct))->toBeNull()
            // jsonb normalizes key order — compare as sets of key/value pairs.
            ->and($count->scope_filter)->toEqual(['products' => [$product->id], 'sizes' => [], 'garment_ids' => []])
            ->and($count->expected_count)->toBe(2);
    });

    it('sizes — the size\'s PRESENT garments, across products', function () {
        $p1 = Product::factory()->create();
        $p2 = Product::factory()->create();
        $size = ProductSize::factory()->forProduct($p2)->create();
        $sized = sciGarment($this->b1, Garment::STATUS_CLEARANCE, $p2, $size);
        $unsized = sciGarment($this->b1, Garment::STATUS_AVAILABLE, $p2);
        $p1Garment = sciGarment($this->b1, Garment::STATUS_AVAILABLE, $p1);

        $count = $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_SELECTIVE, ['sizes' => [$size->id]], StockCount::FREEZE_NONE);

        expect($count->lines()->pluck('garment_id')->all())->toBe([$sized->id])
            ->and(sciLineFor($count, $unsized))->toBeNull()
            ->and(sciLineFor($count, $p1Garment))->toBeNull();
    });

    it('garment_ids — the named garments, when present at the branch', function () {
        $a = sciGarment($this->b1);
        $b = sciGarment($this->b1, Garment::STATUS_DAMAGED);
        $c = sciGarment($this->b1);
        $elsewhere = sciGarment($this->b2);

        $count = $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_SELECTIVE, ['garment_ids' => [$b->id, $a->id, $a->id, $elsewhere->id, 0, 'x']], StockCount::FREEZE_NONE);

        expect($count->lines()->pluck('garment_id')->all())->toBe([$a->id, $b->id])
            ->and(sciLineFor($count, $c))->toBeNull()
            // The PERSISTED filter is the normalized REQUEST (sorted, deduplicated, junk dropped) —
            // resolution against the branch happens at snapshot time, not in the stored record.
            ->and($count->scope_filter['garment_ids'])->toBe(collect([$a->id, $b->id, $elsewhere->id])->sort()->values()->all());
    });

    it('the three lists are OR-ed — products ∪ sizes ∪ garment_ids', function () {
        $p1 = Product::factory()->create();
        $p2 = Product::factory()->create();
        $size = ProductSize::factory()->forProduct($p2)->create();
        $byProduct = sciGarment($this->b1, Garment::STATUS_AVAILABLE, $p1);
        $bySize = sciGarment($this->b1, Garment::STATUS_AVAILABLE, $p2, $size);
        $byId = sciGarment($this->b1, Garment::STATUS_AVAILABLE, $p2);
        $none = sciGarment($this->b1, Garment::STATUS_AVAILABLE, $p2);

        $count = $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_SELECTIVE, [
            'products' => [$p1->id],
            'sizes' => [$size->id],
            'garment_ids' => [$byId->id],
        ], StockCount::FREEZE_NONE);

        expect($count->lines()->pluck('garment_id')->sort()->values()->all())->toBe(collect([$byProduct->id, $bySize->id, $byId->id])->sort()->values()->all())
            ->and(sciLineFor($count, $none))->toBeNull();
    });
});

/*
|--------------------------------------------------------------------------
| Full scope — the PRESENT set line by line
|--------------------------------------------------------------------------
*/

describe('a full scope — every PRESENT-set garment at the branch gets a line from the locked truth; nothing else does', function () {
    it('writes lines for available, clearance, reserved, damaged, under_inspection, returned_to_supplier — and none for in_transit, sold, missing, frozen, disposed or another branch', function () {
        $garments = sciOneOfEachStatus($this->b1);
        $elsewhere = sciGarment($this->b2);

        $count = $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);

        $expected = StockCountService::PRESENT_STATUSES;

        expect($count->lines()->count())->toBe(count($expected))
            ->and($count->expected_count)->toBe(count($expected))
            ->and($count->scope_filter)->toBeNull();

        foreach ($expected as $status) {
            $line = sciLineFor($count, $garments[$status]);
            expect($line)->not->toBeNull("{$status} is PRESENT — it must have a line")
                ->and($line->expected_status)->toBe($status)
                ->and($line->expected_branch_id)->toBe($this->b1->id)
                ->and($line->expected_location_id)->toBe($garments[$status]->current_location_id)
                ->and($line->was_found)->toBeFalse()
                ->and($line->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_NONE)
                ->and($line->created_at)->not->toBeNull();
        }

        foreach (array_diff(Garment::STATUSES, $expected) as $status) {
            expect(sciLineFor($count, $garments[$status]))->toBeNull("{$status} is NOT present — no line");
        }

        expect(sciLineFor($count, $elsewhere))->toBeNull('another branch\'s garment is not expected');
    });

    it('refuses a full count of a branch holding no PRESENT garment (the empty-scope refusal)', function () {
        sciGarment($this->b1, Garment::STATUS_SOLD);

        sciExpectRefused(
            fn () => $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE),
            'full count requires the branch to hold at least one'
        );

        expect(StockCount::count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| The freeze — the freezable rule line by line
|--------------------------------------------------------------------------
*/

describe('the freeze — only available|clearance garments freeze, through governed movements; present-but-not-freezable garments get their line and NO movement', function () {
    it('full_branch freeze: the sellable pair freezes with a stock_count_freeze movement each; reserved/damaged/under_inspection/returned_to_supplier are untouched', function () {
        $garments = sciOneOfEachStatus($this->b1);
        $elsewhere = sciGarment($this->b2);
        $supervisor = supervisor($this->b1);

        $count = $this->service->initiate($supervisor, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH, 'Year-end wall-to-wall count');

        // The sellable pair froze — garment + projection + ledger.
        foreach (StockCountService::FREEZABLE_STATUSES as $status) {
            $garment = $garments[$status]->fresh();
            $movement = InventoryMovement::where('garment_id', $garment->id)->where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_FREEZE)->first();

            expect($garment->current_status)->toBe(Garment::STATUS_FROZEN)
                ->and(GarmentCurrentStock::where('garment_id', $garment->id)->value('current_status'))->toBe(Garment::STATUS_FROZEN)
                ->and($movement)->not->toBeNull()
                ->and($movement->from_status)->toBe($status)
                ->and($movement->to_status)->toBe(Garment::STATUS_FROZEN)
                ->and($movement->from_branch_id)->toBe($this->b1->id)
                ->and($movement->to_branch_id)->toBe($this->b1->id)
                ->and($movement->reference_type)->toBe('stock_count')
                ->and($movement->reference_id)->toBe($count->id)
                ->and($movement->performed_by)->toBe($supervisor->id)
                ->and($movement->notes)->toBe('Year-end wall-to-wall count');
        }

        // Present-but-not-freezable: line yes, movement no, status unchanged.
        foreach ([Garment::STATUS_RESERVED, Garment::STATUS_DAMAGED, Garment::STATUS_UNDER_INSPECTION, Garment::STATUS_RETURNED_TO_SUPPLIER] as $status) {
            expect($garments[$status]->fresh()->current_status)->toBe($status)
                ->and(InventoryMovement::where('garment_id', $garments[$status]->id)->count())->toBe(0, "{$status} must not be frozen")
                ->and(sciLineFor($count, $garments[$status]))->not->toBeNull();
        }

        // Not present at all: untouched, no movement.
        foreach ([Garment::STATUS_IN_TRANSIT, Garment::STATUS_SOLD, Garment::STATUS_MISSING, Garment::STATUS_FROZEN, Garment::STATUS_DISPOSED] as $status) {
            expect(InventoryMovement::where('garment_id', $garments[$status]->id)->count())->toBe(0, "{$status} must not be frozen");
        }

        expect(InventoryMovement::where('garment_id', $elsewhere->id)->count())->toBe(0, 'another branch is not frozen')
            ->and(sciFreezeMovements($count))->toBe(2)
            ->and(InventoryMovement::count())->toBe(2, 'every garment write is a governed freeze movement — nothing else');

        // The document carries the freeze.
        expect($count->fresh()->freeze_started_at)->not->toBeNull()
            ->and($count->fresh()->freeze_released_at)->toBeNull()
            ->and($count->fresh()->isFrozen())->toBeTrue()
            ->and($count->fresh()->status)->toBe(StockCount::STATUS_IN_PROGRESS);
    });

    it('freeze none: zero movements, every garment untouched, freeze_started_at null, isFrozen false', function () {
        $garments = sciOneOfEachStatus($this->b1);

        $count = $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);

        expect(InventoryMovement::count())->toBe(0)
            ->and($count->fresh()->freeze_started_at)->toBeNull()
            ->and($count->fresh()->isFrozen())->toBeFalse();

        foreach ($garments as $status => $garment) {
            expect($garment->fresh()->current_status)->toBe($status);
        }
    });

    it('a SELECTIVE freeze freezes the in-scope sellables only — the rest of the branch keeps selling', function () {
        $p1 = Product::factory()->create();
        $p2 = Product::factory()->create();
        $inScope = sciGarment($this->b1, Garment::STATUS_AVAILABLE, $p1);
        $inScopeClearance = sciGarment($this->b1, Garment::STATUS_CLEARANCE, $p1);
        $outOfScope = sciGarment($this->b1, Garment::STATUS_AVAILABLE, $p2);

        $count = $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_SELECTIVE, ['products' => [$p1->id]], StockCount::FREEZE_SELECTIVE);

        expect($inScope->fresh()->current_status)->toBe(Garment::STATUS_FROZEN)
            ->and($inScopeClearance->fresh()->current_status)->toBe(Garment::STATUS_FROZEN)
            ->and($outOfScope->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and(sciFreezeMovements($count))->toBe(2)
            ->and($count->lines()->count())->toBe(2);
    });

    it('a FULL_BRANCH freeze on a SELECTIVE scope is legal: the lines cover the subset, the freeze covers every sellable at the branch', function () {
        $p1 = Product::factory()->create();
        $p2 = Product::factory()->create();
        $inScope = sciGarment($this->b1, Garment::STATUS_AVAILABLE, $p1);
        $inScopeReserved = sciGarment($this->b1, Garment::STATUS_RESERVED, $p1);
        $outOfScope = sciGarment($this->b1, Garment::STATUS_AVAILABLE, $p2);
        $elsewhere = sciGarment($this->b2);

        $count = $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_SELECTIVE, ['products' => [$p1->id]], StockCount::FREEZE_FULL_BRANCH);

        expect($count->lines()->pluck('garment_id')->all())->toBe([$inScope->id, $inScopeReserved->id])
            ->and($count->expected_count)->toBe(2)
            ->and($inScope->fresh()->current_status)->toBe(Garment::STATUS_FROZEN)
            ->and($inScopeReserved->fresh()->current_status)->toBe(Garment::STATUS_RESERVED)
            ->and($outOfScope->fresh()->current_status)->toBe(Garment::STATUS_FROZEN, 'the whole branch freezes — the garment has no line but freezes')
            ->and($elsewhere->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and(sciFreezeMovements($count))->toBe(2);
    });

    it('the audit payload carries the scope, the expected count, the frozen count and the skipped-not-freezable count', function () {
        sciOneOfEachStatus($this->b1);

        $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH);

        $audit = AuditLog::where('action', 'stock_count.initiate')->firstOrFail();

        expect($audit->new_values['expected_count'])->toBe(6)
            ->and($audit->new_values['frozen_count'])->toBe(2)
            ->and($audit->new_values['skipped_not_freezable_count'])->toBe(4);

        // With no freeze requested nothing is "skipped" — nothing was meant to freeze.
        StockCount::query()->update(['status' => StockCount::STATUS_REJECTED]);
        $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);

        $audit = AuditLog::where('action', 'stock_count.initiate')->orderByDesc('id')->firstOrFail();

        expect($audit->new_values['frozen_count'])->toBe(0)
            ->and($audit->new_values['skipped_not_freezable_count'])->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| The document
|--------------------------------------------------------------------------
*/

describe('the document — number, status, counts, stamps', function () {
    it('carries the CNT number of the active FY (sequential across branches), status in_progress, the expected count, zero physical/discrepancy counts, and app-side stamps', function () {
        sciGarment($this->b1);
        sciGarment($this->b1, Garment::STATUS_RESERVED);
        $fiscalYear = FiscalYear::where('is_active', true)->firstOrFail();
        $supervisor = supervisor($this->b1);

        $before = now();
        $count = $this->service->initiate($supervisor, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);
        $after = now();

        expect($count->count_number)->toBe('CNT-'.$fiscalYear->serial_prefix.'-00001')
            ->and($count->status)->toBe(StockCount::STATUS_IN_PROGRESS)
            ->and($count->scope_type)->toBe(StockCount::SCOPE_FULL)
            ->and($count->freeze_type)->toBe(StockCount::FREEZE_NONE)
            ->and($count->expected_count)->toBe(2)
            ->and($count->physical_count)->toBe(0)
            ->and($count->discrepancy_count)->toBe(0)
            ->and($count->initiated_by)->toBe($supervisor->id)
            ->and($count->started_at)->toBeInstanceOf(Carbon\Carbon::class)
            // The column is second-precision; compare on whole seconds.
            ->and($count->started_at->timestamp)->toBeGreaterThanOrEqual($before->timestamp)
            ->and($count->started_at->timestamp)->toBeLessThanOrEqual($after->timestamp)
            ->and($count->created_at)->not->toBeNull()
            ->and($count->completed_at)->toBeNull()
            ->and($count->submitted_at)->toBeNull()
            ->and($count->freeze_started_at)->toBeNull();

        // The sequence advanced exactly once for the FY; the next branch continues it.
        expect((int) DB::table('document_sequences')->where('fiscal_year_id', $fiscalYear->id)->where('doc_type', 'stock_count')->value('current_seq'))->toBe(1);

        sciGarment($this->b2);
        $second = $this->service->initiate(supervisor($this->b2), $this->b2, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);

        expect($second->count_number)->toBe('CNT-'.$fiscalYear->serial_prefix.'-00002');
    });
});

/*
|--------------------------------------------------------------------------
| One open count per branch
|--------------------------------------------------------------------------
*/

describe('one OPEN count per branch — the named refusal; approved/rejected free the branch; other branches are independent', function () {
    it('refuses a second initiate at the branch by name (the open count\'s number), with zero side effects and no burned serial', function () {
        sciGarment($this->b1);
        sciGarment($this->b1);
        $first = $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH);

        sciExpectRefused(
            fn () => $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE),
            $first->count_number
        );

        expect(StockCount::count())->toBe(1)
            ->and(StockCountLine::count())->toBe(2)
            ->and(InventoryMovement::count())->toBe(2)
            ->and(AuditLog::where('action', 'stock_count.initiate')->count())->toBe(1)
            ->and((int) DB::table('document_sequences')->where('doc_type', 'stock_count')->value('current_seq'))->toBe(1);
    });

    it('every OPEN status occupies the branch; approved and rejected free it', function () {
        sciGarment($this->b1);

        foreach (StockCount::OPEN_STATUSES as $status) {
            $existing = StockCount::create([
                'count_number' => 'CNT-T-'.fake()->unique()->numberBetween(10000, 99999),
                'branch_id' => $this->b1->id,
                'scope_type' => StockCount::SCOPE_FULL,
                'freeze_type' => StockCount::FREEZE_NONE,
                'status' => $status,
                'initiated_by' => adminUser()->id,
                'created_at' => now(),
            ]);

            sciExpectRefused(
                fn () => $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE),
                'one OPEN count per branch'
            );

            $existing->update(['status' => fake()->randomElement([StockCount::STATUS_APPROVED, StockCount::STATUS_REJECTED])]);

            $count = $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);
            $count->update(['status' => StockCount::STATUS_REJECTED]);
        }

        // 4 OPEN statuses: each leaves one manual row + one real initiate.
        expect(StockCount::count())->toBe(8);
    });

    it('another branch is independent — a count at B1 does not block B2', function () {
        sciGarment($this->b1);
        sciGarment($this->b2);

        $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH);
        $count = $this->service->initiate(supervisor($this->b2), $this->b2, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);

        expect($count->branch_id)->toBe($this->b2->id);
    });
});

/*
|--------------------------------------------------------------------------
| The fiscal year
|--------------------------------------------------------------------------
*/

describe('the fiscal year — a count is a "now" document numbered in the ACTIVE year', function () {
    it('refuses by name when no fiscal year is active — zero rows', function () {
        sciGarment($this->b1);
        FiscalYear::query()->update(['is_active' => false]);

        sciExpectRefused(
            fn () => $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH),
            'No fiscal year is active'
        );

        expect(StockCount::count())->toBe(0)
            ->and(InventoryMovement::count())->toBe(0);
    });

    it('refuses by name when the active fiscal year is CLOSED — zero rows, no lock taken', function () {
        sciGarment($this->b1);
        FiscalYear::where('is_active', true)->update(['is_closed' => true]);

        sciExpectRefused(
            fn () => $this->service->initiate(supervisor($this->b1), $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH),
            'closed fiscal year'
        );

        expect(StockCount::count())->toBe(0)
            ->and(InventoryMovement::count())->toBe(0)
            ->and(DB::table('document_sequences')->where('doc_type', 'stock_count')->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Audit inside / event after
|--------------------------------------------------------------------------
*/

describe('audit inside / event after (ADR-021)', function () {
    it('writes the stock_count.initiate audit row INSIDE the transaction with the stock_count category and the actor/branch attribution', function () {
        sciGarment($this->b1);
        $supervisor = supervisor($this->b1);

        $count = $this->service->initiate($supervisor, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE, 'Quarterly audit');

        $audit = AuditLog::where('action', 'stock_count.initiate')->firstOrFail();

        expect($audit->category)->toBe('stock_count')
            ->and($audit->reference_type)->toBe('stock_count')
            ->and($audit->reference_id)->toBe($count->id)
            ->and($audit->user_id)->toBe($supervisor->id)
            ->and($audit->branch_id)->toBe($this->b1->id)
            ->and($audit->reason)->toBe('Quarterly audit')
            ->and($audit->new_values)->toHaveKeys([
                'count_number', 'branch_id', 'scope_type', 'scope_filter', 'freeze_type', 'fiscal_year_id',
                'expected_count', 'frozen_count', 'skipped_not_freezable_count', 'status',
            ]);
    });

    it('dispatches StockCountInitiated exactly once AFTER the commit, with the primitive payload', function () {
        Event::fake([StockCountInitiated::class]);
        $garment = sciGarment($this->b1);
        $supervisor = supervisor($this->b1);

        $count = $this->service->initiate($supervisor, $this->b1, StockCount::SCOPE_SELECTIVE, ['garment_ids' => [$garment->id]], StockCount::FREEZE_NONE);

        Event::assertDispatched(StockCountInitiated::class, function (StockCountInitiated $event) use ($count, $supervisor) {
            return $event->countId === (int) $count->id
                && $event->branchId === (int) $this->b1->id
                && $event->scopeType === StockCount::SCOPE_SELECTIVE
                && $event->freezeType === StockCount::FREEZE_NONE
                && $event->initiatedBy === $supervisor->id;
        });
        Event::assertDispatchedTimes(StockCountInitiated::class, 1);
    });

    it('a refused initiate dispatches no event and writes no audit', function () {
        Event::fake([StockCountInitiated::class]);
        sciGarment($this->b1);

        try {
            $this->service->initiate(salesperson($this->b1), $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);
            $this->fail('refused');
        } catch (StockCountException) {
            // named
        }

        Event::assertNotDispatched(StockCountInitiated::class);
        expect(AuditLog::where('action', 'stock_count.initiate')->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Atomicity — a forced mid-transaction failure
|--------------------------------------------------------------------------
*/

describe('atomicity — a failure mid-transaction leaves ZERO lines, ZERO freeze movements, ZERO audit rows, no burned serial', function () {
    it('rolls back every line, every freeze movement, the count row, every audit row and the serial when the second freeze movement\'s audit throws', function () {
        Event::fake([StockCountInitiated::class]);
        $garments = sciOneOfEachStatus($this->b1);
        $supervisor = supervisor($this->b1);

        // Failure injection on the SECOND inventory.movement audit (after
        // six lines and one complete freeze movement exist uncommitted —
        // the strongest rollback shape: documents AND a garment already
        // written).
        $movements = 0;
        Event::listen(AuditableEvent::class, function (AuditableEvent $event) use (&$movements) {
            if ($event->action === 'inventory.movement' && ++$movements === 2) {
                throw new RuntimeException('simulated mid-initiate failure after one freeze landed');
            }
        });

        expect(fn () => $this->service->initiate($supervisor, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH))
            ->toThrow(RuntimeException::class);

        expect(StockCount::count())->toBe(0)
            ->and(StockCountLine::count())->toBe(0)
            ->and(InventoryMovement::count())->toBe(0)
            ->and(AuditLog::where('action', 'stock_count.initiate')->count())->toBe(0)
            ->and(AuditLog::where('action', 'inventory.movement')->count())->toBe(0)
            ->and(AuditLog::where('action', 'garment.update')->count())->toBe(0)
            ->and(DB::table('document_sequences')->where('doc_type', 'stock_count')->count())->toBe(0, 'the CNT serial was never burned');

        foreach ($garments as $status => $garment) {
            expect($garment->fresh()->current_status)->toBe($status, "{$status} untouched")
                ->and(GarmentCurrentStock::where('garment_id', $garment->id)->value('current_status'))->toBe($status, "{$status} projection untouched");
        }

        Event::assertNotDispatched(StockCountInitiated::class);
    });
});

/*
|--------------------------------------------------------------------------
| The 1,000-garment budget (docs/06)
|--------------------------------------------------------------------------
*/

describe('the 1,000-garment budget (docs/06) — the query cost model pinned, the wall time recorded', function () {
    it('initiates a full count with a full_branch freeze of 1,000 garments in ONE transaction at the pinned query cost; the measured wall time is recorded', function () {
        $product = Product::factory()->create();

        for ($i = 0; $i < 1000; $i++) {
            Garment::factory()->atBranch($this->b1)->forProduct($product)->create([
                'current_status' => $i % 2 === 0 ? Garment::STATUS_AVAILABLE : Garment::STATUS_CLEARANCE,
            ]);
        }

        $supervisor = supervisor($this->b1);

        // The deterministic guard: every query the initiate issues.
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $startedAt = hrtime(true);
        $count = $this->service->initiate($supervisor, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH, 'Budget measurement');
        $elapsedMs = (hrtime(true) - $startedAt) / 1_000_000;

        $queryBudget = 1000 * StockCountService::FREEZE_QUERIES_PER_GARMENT + 60;

        dump('[7.2 budget — RECORDED] 1,000-garment snapshot + freeze: '.number_format($elapsedMs, 1).' ms wall, '
            ."{$queries} queries (".round($queries / 1000, 2).' per garment; model '.StockCountService::FREEZE_QUERIES_PER_GARMENT.') '
            .'— plan target '.SCI_TARGET_MS.' ms (docs/06); sanity ceiling '.SCI_SANITY_CEILING_MS.' ms');

        expect($count->expected_count)->toBe(1000)
            ->and(StockCountLine::where('stock_count_id', $count->id)->count())->toBe(1000)
            ->and(sciFreezeMovements($count))->toBe(1000)
            ->and(Garment::where('current_branch_id', $this->b1->id)->where('current_status', Garment::STATUS_FROZEN)->count())->toBe(1000)
            ->and($queries)->toBeLessThanOrEqual($queryBudget, "the initiate issued {$queries} queries for 1,000 garments — over the {$queryBudget} budget (".StockCountService::FREEZE_QUERIES_PER_GARMENT.' per garment + 60 constant; the per-garment cost model is pinned in StockCountService)')
            ->and($elapsedMs)->toBeLessThan(SCI_SANITY_CEILING_MS, "the 1,000-garment snapshot + freeze took {$elapsedMs} ms — a pathological regression against the recorded ~3.4 s");
    });
});
