<?php

/*
|--------------------------------------------------------------------------
| Session 7.3 — StockCountService::recordFinding() + complete(): the
| physical count (WF-17 steps 3-4)
|--------------------------------------------------------------------------
|
| docs/25 §Session 7.3 acceptance criteria:
|
|  1. Every finding shape a named test; the re-scan idempotent; the
|     unexpected line created exactly once.
|  2. The completion derives the four discrepancy types exactly, writes the
|     counts, changes NO balance (the projection's buckets identical
|     before/after).
|  3. The barcode lookup < 200 ms on seeded volume — AND on the index
|     (EXPLAIN names garments_barcode_unique).
|  4. Audit inside / event after (the scan audits, no scan event; the
|     completion audits inside, StockCountCompleted after).
|
| Two rule-2 corrections to the plan's derivation rule, recorded in docs/25:
|   - STATUS BEFORE LOCATION: the plan listed the location comparison
|     first WITH the garment's branch pointer — under that order the plan's
|     own `wrong_status` case (a reserved garment dispatched mid-count: the
|     dispatch moves both the status AND the branch pointer) would derive
|     `wrong_location`. The system-side status fact is the stronger one.
|   - THE COUNT'S OWN FREEZE IS NOT A STATUS DISCREPANCY: the snapshot is
|     written from the pre-freeze truth (expected available/clearance), the
|     freeze then sets the garment frozen — a counter finding it frozen is
|     the NORMAL case (the 7.4 release restores the pre-freeze status).
*/

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Organization\Models\StockLocation;
use App\Modules\StockCount\Events\StockCountCompleted;
use App\Modules\StockCount\Events\StockCountInitiated;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Models\StockCountLine;
use App\Modules\StockCount\Services\StockCountService;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/** docs/06's barcode-lookup budget for one scan on seeded volume. */
const SCC_LOOKUP_BUDGET_MS = 200;

/** The seeded volume for the lookup budget (one branch, raw bulk inserts). */
const SCC_SEEDED_GARMENTS = 5000;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->channel = Branch::where('is_online_channel', true)->first();
    $this->service = app(StockCountService::class);
    $this->counter = salesperson($this->b1);
});

/*
|--------------------------------------------------------------------------
| Fixtures (scc-prefixed — Pest file-scope functions are global)
|--------------------------------------------------------------------------
*/

function sccGarment(Branch $branch, string $status = Garment::STATUS_AVAILABLE, ?Product $product = null): Garment
{
    return Garment::factory()
        ->atBranch($branch)
        ->forProduct($product ?? Product::factory()->create())
        ->create(['current_status' => $status]);
}

/** A REAL count at the branch through the 7.2 initiate (the supervisor; the online supervisor for the channel). */
function sccCount(Branch $branch, string $freeze = StockCount::FREEZE_NONE, ?string $scopeType = null, ?array $filter = null): StockCount
{
    $actor = $branch->isOnlineChannel() ? onlineSupervisor() : supervisor($branch);

    return app(StockCountService::class)->initiate($actor, $branch, $scopeType ?? StockCount::SCOPE_FULL, $filter, $freeze);
}

function sccLineFor(StockCount $count, Garment $garment): ?StockCountLine
{
    return StockCountLine::where('stock_count_id', $count->id)->where('garment_id', $garment->id)->first();
}

function sccExpectRefused(callable $attempt, string $needle): void
{
    try {
        $attempt();
        test()->fail("Expected a refusal naming \"{$needle}\"");
    } catch (StockCountException $e) {
        expect($e->getMessage())->toContain($needle);
    }
}

/** The projection's status buckets for a branch — the "no balance change" fingerprint. */
function sccProjectionFingerprint(Branch $branch): array
{
    return DB::table('garment_current_stock')
        ->where('current_branch_id', $branch->id)
        ->orderBy('garment_id')
        ->get(['garment_id', 'current_status', 'current_branch_id', 'current_location_id'])
        ->map(fn ($row) => (array) $row)
        ->all();
}

/*
|--------------------------------------------------------------------------
| Authority
|--------------------------------------------------------------------------
*/

describe('recordFinding — authority: stock_count.count + the own-branch/channel rule', function () {
    it('lets a salesperson count at their OWN branch (counting staff)', function () {
        $garment = sccGarment($this->b1);
        $count = sccCount($this->b1);

        $line = $this->service->recordFinding($count, $garment->barcode, $this->counter);

        expect($line->was_found)->toBeTrue();
    });

    it('refuses a counter from ANOTHER branch by name — nothing written', function () {
        $garment = sccGarment($this->b1);
        $count = sccCount($this->b1);

        sccExpectRefused(
            fn () => $this->service->recordFinding($count, $garment->barcode, salesperson($this->b2)),
            'OWN branch only'
        );

        expect(StockCountLine::where('was_found', true)->count())->toBe(0)
            ->and(AuditLog::where('action', 'stock_count.count')->count())->toBe(0);
    });

    it('refuses an actor without the count token by name', function () {
        $garment = sccGarment($this->b1);
        $count = sccCount($this->b1);
        $roleless = User::factory()->forBranch($this->b1)->create();

        sccExpectRefused(
            fn () => $this->service->recordFinding($count, $garment->barcode, $roleless),
            'stock_count.count'
        );

        expect(StockCountLine::where('was_found', true)->count())->toBe(0);
    });

    it('lets the admin count at any branch', function () {
        $garment = sccGarment($this->b1);
        $count = sccCount($this->b1);

        expect($this->service->recordFinding($count, $garment->barcode, adminUser())->was_found)->toBeTrue();
    });

    it('the online team counts the channel — and ONLY the channel', function () {
        $channelGarment = sccGarment($this->channel);
        $channelCount = sccCount($this->channel);
        $staff = onlineTeamMember();

        expect($this->service->recordFinding($channelCount, $channelGarment->barcode, $staff)->was_found)->toBeTrue();

        $garment = sccGarment($this->b1);
        $count = sccCount($this->b1);

        sccExpectRefused(
            fn () => $this->service->recordFinding($count, $garment->barcode, $staff),
            'OWN branch only'
        );
    });
});

/*
|--------------------------------------------------------------------------
| State + lookup refusals
|--------------------------------------------------------------------------
*/

describe('recordFinding — the state refusal and the lookup refusals, all named, all zero-side-effect', function () {
    it('refuses a scan on a count that is not in_progress by name (counted / submitted) — nothing written', function () {
        $garment = sccGarment($this->b1);
        $count = sccCount($this->b1);

        $count->update(['status' => StockCount::STATUS_COUNTED]);
        sccExpectRefused(fn () => $this->service->recordFinding($count->fresh(), $garment->barcode, $this->counter), 'requires in_progress');

        $count->update(['status' => StockCount::STATUS_SUBMITTED]);
        sccExpectRefused(fn () => $this->service->recordFinding($count->fresh(), $garment->barcode, $this->counter), 'requires in_progress');

        expect(sccLineFor($count, $garment)->fresh()->was_found)->toBeFalse()
            ->and(AuditLog::where('action', 'stock_count.count')->count())->toBe(0);
    });

    it('refuses an unknown or empty scan by name — nothing written', function () {
        sccGarment($this->b1);
        $count = sccCount($this->b1);

        sccExpectRefused(fn () => $this->service->recordFinding($count, 'NND-NO-SUCH-BARCODE', $this->counter), 'No garment matches');
        sccExpectRefused(fn () => $this->service->recordFinding($count, '   ', $this->counter), 'No garment matches');

        expect(StockCountLine::count())->toBe(1, 'only the snapshot line')
            ->and(StockCountLine::where('was_found', true)->count())->toBe(0);
    });

    it('refuses an AMBIGUOUS serial — the same fiscal_year_serial in two fiscal years — by name', function () {
        $garment = sccGarment($this->b1);
        $count = sccCount($this->b1);
        $fiscalYear = FiscalYear::where('is_active', true)->firstOrFail();
        $otherYear = FiscalYear::factory()->create(['serial_prefix' => 'ZZ']);

        // Two garments carrying the serial "XX-00007" in different fiscal
        // years (the registry guarantees uniqueness per FY only).
        $first = sccGarment($this->b2, Garment::STATUS_SOLD);
        $first->update(['fiscal_year_serial' => 'XX-00007', 'barcode' => 'NND-AMBIG-A', 'fiscal_year_id' => $fiscalYear->id]);
        $second = sccGarment($this->b2, Garment::STATUS_SOLD);
        $second->update(['fiscal_year_serial' => 'XX-00007', 'barcode' => 'NND-AMBIG-B', 'fiscal_year_id' => $otherYear->id]);

        sccExpectRefused(fn () => $this->service->recordFinding($count, 'XX-00007', $this->counter), 'ambiguous');

        expect(StockCountLine::where('was_found', true)->count())->toBe(0);
    });

    it('resolves the garment by barcode, by numeric id and by a UNIQUE fiscal-year serial — the same line each time', function () {
        $garment = sccGarment($this->b1);
        $count = sccCount($this->b1);

        $byBarcode = $this->service->recordFinding($count, $garment->barcode, $this->counter);
        $byId = $this->service->recordFinding($count, (string) $garment->id, $this->counter);
        $bySerial = $this->service->recordFinding($count, $garment->fiscal_year_serial, $this->counter);

        expect($byBarcode->id)->toBe($byId->id)->and($byId->id)->toBe($bySerial->id)
            ->and(StockCountLine::where('was_found', true)->count())->toBe(1);
    });
});

/*
|--------------------------------------------------------------------------
| The finding shapes
|--------------------------------------------------------------------------
*/

describe('recordFinding — the finding shapes', function () {
    it('a present garment scanned → was_found, physical_status = the current status, the stated location, the live preview none; the expected side intact; the scan audits inside; no event', function () {
        $garment = sccGarment($this->b1);
        $count = sccCount($this->b1);
        // Stated at the garment's EXPECTED location (the snapshot's) — the clean scan.
        $locationId = (int) $garment->current_location_id;

        // Only the SCAN is under test — the initiate's own event is not.
        Event::fake([StockCountInitiated::class, StockCountCompleted::class]);

        $line = $this->service->recordFinding($count, $garment->barcode, $this->counter, $locationId);

        expect($line->was_found)->toBeTrue()
            ->and($line->physical_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) $line->physical_location_id)->toBe($locationId)
            ->and($line->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_NONE)
            ->and($line->expected_status)->toBe(Garment::STATUS_AVAILABLE, 'the expected side is the snapshot\'s — never rewritten')
            ->and((int) $line->expected_branch_id)->toBe($this->b1->id);

        $audit = AuditLog::where('action', 'stock_count.count')->firstOrFail();

        expect($audit->category)->toBe('stock_count')
            ->and($audit->reference_type)->toBe('stock_count')
            ->and((int) $audit->reference_id)->toBe((int) $count->id)
            ->and((int) $audit->user_id)->toBe($this->counter->id)
            ->and((int) $audit->branch_id)->toBe($this->b1->id)
            ->and($audit->new_values['stock_count_line_id'])->toBe($line->id)
            ->and($audit->new_values['barcode'])->toBe($garment->barcode)
            ->and($audit->new_values['expected'])->toBeTrue()
            ->and($audit->new_values['physical_status'])->toBe(Garment::STATUS_AVAILABLE)
            ->and($audit->new_values['discrepancy_type'])->toBe(StockCountLine::DISCREPANCY_NONE);

        Event::assertNotDispatched(StockCountInitiated::class);
        Event::assertNotDispatched(StockCountCompleted::class);
    });

    it('a re-scan is idempotent — the SAME line is updated (the UNIQUE backstop), the new stated location recorded, one audit per scan', function () {
        $garment = sccGarment($this->b1);
        $count = sccCount($this->b1);
        $other = StockLocation::create(['branch_id' => $this->b1->id, 'code' => 'SHELF-2', 'name' => 'Branch 1 - Shelf 2', 'type' => 'retail', 'is_active' => true]);

        $first = $this->service->recordFinding($count, $garment->barcode, $this->counter);
        $second = $this->service->recordFinding($count, $garment->barcode, $this->counter, $other->id);

        expect($second->id)->toBe($first->id)
            ->and((int) $second->physical_location_id)->toBe($other->id)
            ->and($second->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_WRONG_LOCATION, 'found on another shelf — the live preview names it')
            ->and(StockCountLine::where('stock_count_id', $count->id)->count())->toBe(1, 'one line per garment per count')
            ->and(AuditLog::where('action', 'stock_count.count')->count())->toBe(2, 'each scan is an action');
    });

    it('a garment of ANOTHER branch scanned → an unexpected line (expected_* NULL), created exactly once, re-scans update it', function () {
        $foreign = sccGarment($this->b2);
        $own = sccGarment($this->b1);
        $count = sccCount($this->b1);

        $first = $this->service->recordFinding($count, $foreign->barcode, $this->counter);
        $second = $this->service->recordFinding($count, $foreign->barcode, $this->counter);

        expect($first->expected_status)->toBeNull()
            ->and($first->expected_branch_id)->toBeNull()
            ->and($first->expected_location_id)->toBeNull()
            ->and((int) $first->garment_id)->toBe($foreign->id)
            ->and($first->was_found)->toBeTrue()
            ->and($first->physical_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($first->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_UNEXPECTED)
            ->and($second->id)->toBe($first->id)
            ->and(StockCountLine::where('stock_count_id', $count->id)->count())->toBe(2, 'the snapshot\'s own line + ONE unexpected line')
            ->and(sccLineFor($count, $own)->fresh()->was_found)->toBeFalse();
    });

    it('a non-present garment (sold) scanned → an unexpected line', function () {
        $sold = sccGarment($this->b1, Garment::STATUS_SOLD);
        sccGarment($this->b1);
        $count = sccCount($this->b1);

        $line = $this->service->recordFinding($count, $sold->barcode, $this->counter);

        expect($line->expected_status)->toBeNull()
            ->and($line->physical_status)->toBe(Garment::STATUS_SOLD)
            ->and($line->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_UNEXPECTED);
    });

    it('a garment FROZEN by the count\'s own freeze scans as none — the freeze is the count\'s status block, not a discrepancy', function () {
        $garment = sccGarment($this->b1);
        sccGarment($this->b1, Garment::STATUS_CLEARANCE);
        $count = sccCount($this->b1, StockCount::FREEZE_FULL_BRANCH);

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_FROZEN)
            ->and(sccLineFor($count, $garment)->expected_status)->toBe(Garment::STATUS_AVAILABLE, 'the snapshot is the pre-freeze truth');

        $line = $this->service->recordFinding($count, $garment->barcode, $this->counter);

        expect($line->physical_status)->toBe(Garment::STATUS_FROZEN)
            ->and($line->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_NONE);

        $this->service->complete($count->fresh(), $this->counter);

        expect(sccLineFor($count, $garment)->fresh()->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_NONE, 'the completion agrees');
    });

    it('a present garment scanned at ANOTHER location → wrong_location (live and final)', function () {
        $garment = sccGarment($this->b1);
        $count = sccCount($this->b1);
        $other = StockLocation::create(['branch_id' => $this->b1->id, 'code' => 'SHELF-3', 'name' => 'Branch 1 - Shelf 3', 'type' => 'retail', 'is_active' => true]);

        $line = $this->service->recordFinding($count, $garment->barcode, $this->counter, $other->id);

        expect($line->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_WRONG_LOCATION);

        $this->service->complete($count->fresh(), $this->counter);

        expect($line->fresh()->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_WRONG_LOCATION);
    });

    it('a garment RECEIVED at another branch mid-count scans as wrong_location — the status matches, the ledger branch pointer moved', function () {
        $garment = sccGarment($this->b1);
        $count = sccCount($this->b1, StockCount::FREEZE_NONE);

        // The real transfer: available at B1 → reserved → dispatched → received at B2.
        $request = app(TransferService::class)->createRequest(supervisor($this->b1), $this->b1, $this->b2, [$garment->id]);
        app(TransferService::class)->approve($request->fresh(), adminUser());
        app(TransferService::class)->dispatch($request->fresh(), supervisor($this->b1));
        app(TransferService::class)->receive($request->fresh(), adminUser(), [$garment->id]);

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) $garment->fresh()->current_branch_id)->toBe($this->b2->id);

        $line = $this->service->recordFinding($count, $garment->barcode, $this->counter);

        expect($line->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_WRONG_LOCATION);
    });

    it('a RESERVED garment dispatched mid-count scans as wrong_status — the status fact outranks the branch pointer the dispatch also moved', function () {
        $garment = sccGarment($this->b1);
        $request = app(TransferService::class)->createRequest(supervisor($this->b1), $this->b1, $this->b2, [$garment->id]);
        $count = sccCount($this->b1, StockCount::FREEZE_FULL_BRANCH);

        expect(sccLineFor($count, $garment)->expected_status)->toBe(Garment::STATUS_RESERVED);

        app(TransferService::class)->approve($request->fresh(), adminUser());
        app(TransferService::class)->dispatch($request->fresh(), supervisor($this->b1));

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_IN_TRANSIT);

        // The counter found it on the shelf — physically here, in the system on a truck.
        $line = $this->service->recordFinding($count, $garment->barcode, $this->counter);

        expect($line->physical_status)->toBe(Garment::STATUS_IN_TRANSIT)
            ->and($line->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_WRONG_STATUS);
    });

    it('a scan without a stated location records physical_location_id NULL — the location rule then rests on the branch pointer alone', function () {
        $garment = sccGarment($this->b1);
        $count = sccCount($this->b1);

        $line = $this->service->recordFinding($count, $garment->barcode, $this->counter);

        expect($line->physical_location_id)->toBeNull()
            ->and($line->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_NONE);
    });
});

/*
|--------------------------------------------------------------------------
| The completion
|--------------------------------------------------------------------------
*/

describe('complete — the four discrepancy types derived once from the final state; the counts; no balance change', function () {
    it('derives none / missing / unexpected / wrong_location / wrong_status exactly, writes the counts, stamps the document, audits inside, fires the event after', function () {
        Event::fake([StockCountCompleted::class]);

        // A: present, scanned → none.  D: present, scanned elsewhere → wrong_location.
        $a = sccGarment($this->b1);
        $d = sccGarment($this->b1);
        $b = sccGarment($this->b1, Garment::STATUS_CLEARANCE);
        $other = StockLocation::create(['branch_id' => $this->b1->id, 'code' => 'SHELF-4', 'name' => 'Branch 1 - Shelf 4', 'type' => 'retail', 'is_active' => true]);
        $count = sccCount($this->b1, StockCount::FREEZE_FULL_BRANCH);
        $foreign = sccGarment($this->b2);

        $this->service->recordFinding($count, $a->barcode, $this->counter);
        $this->service->recordFinding($count, $d->barcode, $this->counter, $other->id);
        $this->service->recordFinding($count, $foreign->barcode, $this->counter);
        // B is never scanned → missing.

        $fingerprint = sccProjectionFingerprint($this->b1);
        $statuses = Garment::pluck('current_status', 'id')->all();

        $completed = $this->service->complete($count->fresh(), $this->counter);

        expect($completed->status)->toBe(StockCount::STATUS_COUNTED)
            ->and((int) $completed->expected_count)->toBe(3, 'the snapshot: A, D and B')
            ->and((int) $completed->physical_count)->toBe(3, 'found: A, D and the unexpected foreign garment')
            ->and((int) $completed->discrepancy_count)->toBe(3, 'missing B + unexpected + wrong_location')
            ->and($completed->completed_at)->not->toBeNull()
            ->and((int) $completed->counted_by)->toBe($this->counter->id)
            ->and($completed->submitted_at)->toBeNull()
            ->and($completed->isFrozen())->toBeTrue('the freeze holds until the 7.4 release');

        expect(sccLineFor($count, $a)->fresh()->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_NONE)
            ->and(sccLineFor($count, $b)->fresh()->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_MISSING, 'a frozen garment never scanned is missing — the freeze is not a status fact')
            ->and(sccLineFor($count, $b)->fresh()->was_found)->toBeFalse()
            ->and(sccLineFor($count, $foreign)->fresh()->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_UNEXPECTED)
            ->and(sccLineFor($count, $d)->fresh()->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_WRONG_LOCATION);

        // NO balance change: the projection and the garments are untouched.
        expect(sccProjectionFingerprint($this->b1))->toBe($fingerprint)
            ->and(Garment::pluck('current_status', 'id')->all())->toBe($statuses)
            ->and(InventoryMovement::count())->toBe(3, 'only the freeze movements — the count wrote none');

        $audit = AuditLog::where('action', 'stock_count.complete')->firstOrFail();

        expect($audit->category)->toBe('stock_count')
            ->and((int) $audit->user_id)->toBe($this->counter->id)
            ->and($audit->new_values['missing'])->toBe(1)
            ->and($audit->new_values['unexpected'])->toBe(1)
            ->and($audit->new_values['wrong_location'])->toBe(1)
            ->and($audit->new_values['wrong_status'])->toBe(0)
            ->and($audit->new_values['none'])->toBe(1)
            ->and($audit->new_values['physical_count'])->toBe(3)
            ->and($audit->new_values['discrepancy_count'])->toBe(3);

        Event::assertDispatched(StockCountCompleted::class, function (StockCountCompleted $event) use ($count) {
            return $event->countId === (int) $count->id
                && $event->branchId === (int) $this->b1->id
                && $event->expectedCount === 3
                && $event->physicalCount === 3
                && $event->discrepancyCount === 3;
        });
    });

    it('re-derives from the FINAL state: a reserved garment scanned clean BEFORE its dispatch becomes wrong_status at completion', function () {
        $garment = sccGarment($this->b1);
        $request = app(TransferService::class)->createRequest(supervisor($this->b1), $this->b1, $this->b2, [$garment->id]);
        $count = sccCount($this->b1);

        $line = $this->service->recordFinding($count, $garment->barcode, $this->counter);

        expect($line->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_NONE, 'reserved here, reserved in the ledger — clean at scan time');

        app(TransferService::class)->approve($request->fresh(), adminUser());
        app(TransferService::class)->dispatch($request->fresh(), supervisor($this->b1));

        $completed = $this->service->complete($count->fresh(), $this->counter);

        expect($line->fresh()->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_WRONG_STATUS, 'the final state decides — the scan preview was never the record')
            ->and((int) $completed->discrepancy_count)->toBe(1)
            ->and((int) $completed->physical_count)->toBe(1);
    });

    it('refuses a second completion, a scan after completion, and a foreign actor — all by name, nothing changed', function () {
        $garment = sccGarment($this->b1);
        $count = sccCount($this->b1);

        sccExpectRefused(fn () => $this->service->complete($count, salesperson($this->b2)), 'OWN branch only');

        $completed = $this->service->complete($count->fresh(), $this->counter);
        expect($completed->status)->toBe(StockCount::STATUS_COUNTED);

        sccExpectRefused(fn () => $this->service->complete($count->fresh(), $this->counter), 'requires in_progress');
        sccExpectRefused(fn () => $this->service->recordFinding($count->fresh(), $garment->barcode, $this->counter), 'requires in_progress');

        expect(sccLineFor($count, $garment)->fresh()->was_found)->toBeFalse()
            ->and(StockCountLine::where('was_found', true)->count())->toBe(0)
            ->and(AuditLog::where('action', 'stock_count.complete')->count())->toBe(1)
            ->and(AuditLog::where('action', 'stock_count.count')->count())->toBe(0);
    });

    it('a rolled-back completion leaves the lines and the document untouched and no audit (a forced mid-transaction failure)', function () {
        Event::fake([StockCountCompleted::class]);
        $garment = sccGarment($this->b1);
        $count = sccCount($this->b1);

        Event::listen(AuditableEvent::class, function (AuditableEvent $event) {
            if ($event->action === 'stock_count.complete') {
                throw new RuntimeException('simulated completion failure');
            }
        });

        expect(fn () => $this->service->complete($count->fresh(), $this->counter))->toThrow(RuntimeException::class);

        expect($count->fresh()->status)->toBe(StockCount::STATUS_IN_PROGRESS)
            ->and($count->fresh()->physical_count)->toBe(0)
            ->and(sccLineFor($count, $garment)->fresh()->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_NONE, 'the derived `missing` was rolled back')
            ->and(AuditLog::where('action', 'stock_count.complete')->count())->toBe(0);

        Event::assertNotDispatched(StockCountCompleted::class);
    });
});

/*
|--------------------------------------------------------------------------
| The lookup budget (docs/06)
|--------------------------------------------------------------------------
*/

describe('the barcode lookup budget — < 200 ms on seeded volume, on the index', function () {
    it('resolves a scan among 5,000 seeded garments in under the budget; EXPLAIN proves the garments_barcode_unique index', function () {
        $fiscalYear = FiscalYear::where('is_active', true)->firstOrFail();
        $product = Product::factory()->create();
        $targetBarcode = null;

        foreach (range(0, SCC_SEEDED_GARMENTS / 500 - 1) as $batch) {
            $rows = [];

            foreach (range(1, 500) as $i) {
                $n = $batch * 500 + $i;
                $barcode = 'BUD-'.str_pad((string) $n, 6, '0', STR_PAD_LEFT);
                $targetBarcode ??= $barcode;

                $rows[] = [
                    'internal_id' => (string) Str::uuid(),
                    'barcode' => $barcode,
                    'fiscal_year_id' => $fiscalYear->id,
                    'fiscal_year_serial' => 'ZZ-'.str_pad((string) $n, 6, '0', STR_PAD_LEFT),
                    'product_id' => $product->id,
                    'product_size_id' => null,
                    'current_status' => Garment::STATUS_AVAILABLE,
                    'current_branch_id' => $this->b2->id,
                    'current_location_id' => $this->b2->stockLocations()->first()?->id,
                    'is_clearance' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            DB::table('garments')->insert($rows);
        }

        expect(DB::table('garments')->count())->toBeGreaterThanOrEqual(SCC_SEEDED_GARMENTS);

        sccGarment($this->b1);
        $count = sccCount($this->b1);

        $startedAt = hrtime(true);
        $line = $this->service->recordFinding($count, $targetBarcode, $this->counter);
        $elapsedMs = (hrtime(true) - $startedAt) / 1_000_000;

        dump('[7.3 budget — RECORDED] one scan (lookup + lock + line + audit) among '.number_format(SCC_SEEDED_GARMENTS).' seeded garments: '.number_format($elapsedMs, 2).' ms (budget '.SCC_LOOKUP_BUDGET_MS.' ms — docs/06)');

        $plan = collect(DB::select('explain analyze select * from garments where barcode = ?', [$targetBarcode]))->pluck('QUERY PLAN')->implode("\n");

        expect($line->discrepancy_type)->toBe(StockCountLine::DISCREPANCY_UNEXPECTED, 'a B2 garment on B1\'s sheet')
            ->and($elapsedMs)->toBeLessThan(SCC_LOOKUP_BUDGET_MS, "the scan took {$elapsedMs} ms — over the ".SCC_LOOKUP_BUDGET_MS.' ms barcode-lookup budget (docs/06)')
            ->and($plan)->toContain('Index Scan')
            ->and($plan)->toContain('garments_barcode_unique');
    });
});
