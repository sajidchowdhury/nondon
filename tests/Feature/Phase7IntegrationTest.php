<?php

/*

|--------------------------------------------------------------------------
| Session 7.9 — Phase 7 Integration & Hardening (docs/25 §Session 7.9)
|--------------------------------------------------------------------------
|
| End-to-end proof of the whole Phase 7 vertical through the REAL services
| (the 6.9 pattern — describe blocks, the p7 helpers, beforeEach seeders):
|
|  1. THE COUNT LIFECYCLE E2E — a branch with seeded stock → initiate full
|     + freeze → a POS sale of a frozen garment REFUSED by status (the
|     named copy) → scan findings (present / wrong location / unexpected —
|     the B.3 documented shape: a return restored a sold garment mid-count)
|     → complete (the four derived types exact) → submit with reasons (the
|     missing garment → missing) → the admin decides each line (a
|     location_change, a write_off, a restore) → finalize → the release
|     restores every frozen garment to its EXPECTED status (a clearance
|     garment to clearance) → a POS sale of a released garment SUCCEEDS →
|     every movement row on the counted garments type/from/to/reference
|     EXACT; the three-way projection agreement after EVERY step; ZERO cash
|     rows across the whole vertical (the final sale's own collection is
|     the only delta).
|  2. THE SELECTIVE COUNT (by product) — only the matching garments freeze;
|     a non-matching garment STAYS SELLABLE during the count.
|  3. THE MISSING → RECOVERY LOOP — the count's missing garment → reported
|     → approved → `recovery` → available at the found branch; the ORIGINAL
|     missing_report row still references the count; the history shows both.
|  4. THE MISPLACED FLOW + THE TRANSFER-DISCREPANCY RESOLUTION — the WF-7
|     shortage + excess → the shortage garments missing, the excess
|     received → the discrepancy investigated → resolved → a recovery and
|     a write-off decided; the misplaced report relocated the finding-branch
|     garment by approval.
|  5. PERMISSION MATRIX — all 5 roles × every Phase 7 route + the
|     branch/channel walls.
|  6. AUDIT COMPLETENESS — every Phase 7 verb with category + actor; a
|     forced mid-transaction failure leaves ZERO movements/audit rows; the
|     refused decisions write nothing.
|  7. SENSITIVE DATA — the 777.77 cost absent from every non-admin count
|     screen; the private evidence path never leaks.
|  8. ADR-018 — the count list today pin (crafted ranges ignored); the
|     history reads any date.
|  9. FISCAL-YEAR GATES — the CNT carries the active FY prefix; a closed FY
|     refuses the count by name.
| 10. PERFORMANCE (docs/06) — the 1,000-garment snapshot+freeze within the
|     recorded budget; the scan lookup < 200 ms; the lists' bounded query
|     counts; the binding indexes present.
| 11. CONTENTION CONSOLIDATION — the Phase 7 race suites registered.
| 12. DOCUMENTATION CLOSURE — ADR-031..035 cited from their code; the
|     re-deferred anchors restated where they were parked.
|
| Helpers are p7-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Http\Livewire\Stock\GarmentHistory;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Inventory\Services\MovementHistoryService;
use App\Modules\Inventory\Services\StockQueryService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Organization\Models\StockLocation;
use App\Modules\Sales\Exceptions\GarmentNotAvailableException;
use App\Modules\Sales\Services\SaleService;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Http\Livewire\StockCountList;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Models\StockCountLine;
use App\Modules\StockCount\Services\GarmentRecoveryService;
use App\Modules\StockCount\Services\MisplacedGarmentService;
use App\Modules\StockCount\Services\StockAdjustmentService;
use App\Modules\StockCount\Services\StockCountService;
use App\Modules\Transfers\Models\TransferDiscrepancy;
use App\Modules\Transfers\Services\TransferDiscrepancyService;
use App\Modules\Transfers\Services\TransferService;
use Carbon\Carbon;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use RuntimeException as P7SimulatedFailure;

/** docs/06's recorded sanity ceiling for the 1,000-garment snapshot+freeze (the 7.2 test's constant). */
const P7_FREEZE_CEILING_MS = 10000;

/** docs/06's scan budget. */
const P7_SCAN_BUDGET_MS = 200;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    Storage::fake('local');

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->main = Branch::where('type', 'main')->first();
    $this->online = Branch::where('is_online_channel', true)->first();

    $this->counts = app(StockCountService::class);
    $this->adjustments = app(StockAdjustmentService::class);
    $this->recovery = app(GarmentRecoveryService::class);
    $this->misplaced = app(MisplacedGarmentService::class);
    $this->discrepancies = app(TransferDiscrepancyService::class);
    $this->transfers = app(TransferService::class);
    $this->sales = app(SaleService::class);
    $this->stockQuery = app(StockQueryService::class);

    $this->admin = adminUser();
    $this->supervisor = supervisor($this->b1);
    $this->salesperson = salesperson($this->b1);
    $this->supB2 = supervisor($this->b2);
});

afterEach(function () {
    Carbon::setTestNow();
});

/*
|--------------------------------------------------------------------------
| Helpers (plain functions — never reference $this; the `p7` prefix)
|--------------------------------------------------------------------------
*/

/** A garment at the branch with its projection row (the 7.2 fixture shape). */
function p7Garment(Branch $branch, string $status = Garment::STATUS_AVAILABLE, ?Product $product = null): Garment
{
    return Garment::factory()
        ->atBranch($branch)
        ->forProduct($product ?? Product::factory()->create())
        ->create(['current_status' => $status]);
}

/** The branch's first location (what the factory records) and a second one. */
function p7SecondLocation(Branch $branch): StockLocation
{
    return StockLocation::create([
        'branch_id' => $branch->id,
        'code' => 'P7-'.strtoupper($branch->code).'-B',
        'name' => 'Branch '.$branch->code.' — shelf B',
        'type' => 'retail',
        'is_active' => true,
    ]);
}

/** A REAL count through the 7.2 initiate. */
function p7Count(Branch $branch, object $actor, string $scope = StockCount::SCOPE_FULL, ?array $filter = null, string $freeze = StockCount::FREEZE_NONE): StockCount
{
    return app(StockCountService::class)->initiate($actor, $branch, $scope, $filter, $freeze);
}

function p7LineFor(StockCount $count, Garment $garment): StockCountLine
{
    return StockCountLine::where('stock_count_id', $count->id)->where('garment_id', $garment->id)->firstOrFail();
}

/** Reasons for every discrepant line (the 7.4 shape). */
function p7Reasons(StockCount $count, string $reason = 'The floor told the truth — recounted twice'): array
{
    return StockCountLine::where('stock_count_id', $count->id)
        ->get()
        ->filter(fn ($line) => $line->isDiscrepant())
        ->pluck('id')
        ->mapWithKeys(fn ($id) => [(int) $id => $reason])
        ->all();
}

/** The garment's movement rows as a compact ordered fact list. */
function p7Movements(Garment $garment): array
{
    return InventoryMovement::where('garment_id', $garment->id)->orderBy('id')->get()
        ->map(fn (InventoryMovement $m) => [$m->movement_type, $m->from_status, $m->to_status, $m->reference_type, (int) $m->reference_id])
        ->all();
}

/** Per-garment three-way agreement: the row == the projection == the latest movement. */
function p7GarmentsAgree(string $step): void
{
    $drift = [];

    foreach (Garment::cursor() as $garment) {
        $projection = GarmentCurrentStock::where('garment_id', $garment->id)->first();

        if ($projection === null || $projection->current_status !== $garment->current_status || (int) $projection->current_branch_id !== (int) $garment->current_branch_id) {
            $drift[] = "garment #{$garment->id}: row says {$garment->current_status}@{$garment->current_branch_id}, projection says {$projection?->current_status}@{$projection?->current_branch_id}";

            continue;
        }

        $latest = InventoryMovement::where('garment_id', $garment->id)->orderByDesc('id')->first();

        if ($latest !== null && ((int) $latest->to_branch_id !== (int) $garment->current_branch_id)) {
            $drift[] = "garment #{$garment->id}: latest movement branch {$latest->to_branch_id} != row {$garment->current_branch_id}";
        }
    }

    expect($drift)->toBe([], "{$step}: the row/projection/ledger disagree — ".implode('; ', $drift));
}

/**
 * The projection-vs-ledger bucket oracle over the MOVED set — every garment
 * whose ledger carries at least one movement must bucket-agree (the 7.7
 * shape, restricted to movement-backed stock: factory-seeded garments have
 * no rows and are covered per-garment by p7GarmentsAgree; the FULL
 * everything-through-real-flows battery lives in ProjectionConsistencyTest).
 */
function p7BucketsAgree(string $step): void
{
    $tracked = [Garment::STATUS_AVAILABLE, Garment::STATUS_RESERVED, Garment::STATUS_IN_TRANSIT, Garment::STATUS_FROZEN, Garment::STATUS_MISSING];

    $movedIds = DB::table('inventory_movements')->select('garment_id')->distinct()->pluck('garment_id')->all();

    if ($movedIds === []) {
        return;
    }

    $projection = GarmentCurrentStock::query()
        ->select(
            'garment_current_stock.current_branch_id',
            'garments.product_id',
            DB::raw("COUNT(*) FILTER (WHERE garment_current_stock.current_status = 'available') as available_count"),
            DB::raw("COUNT(*) FILTER (WHERE garment_current_stock.current_status = 'reserved') as reserved_count"),
            DB::raw("COUNT(*) FILTER (WHERE garment_current_stock.current_status = 'in_transit') as in_transit_count"),
            DB::raw("COUNT(*) FILTER (WHERE garment_current_stock.current_status = 'frozen') as frozen_count"),
            DB::raw("COUNT(*) FILTER (WHERE garment_current_stock.current_status = 'missing') as missing_count"),
        )
        ->join('garments', 'garments.id', '=', 'garment_current_stock.garment_id')
        ->whereIn('garment_current_stock.garment_id', $movedIds)
        ->whereIn('garment_current_stock.current_status', $tracked)
        ->groupBy('garment_current_stock.current_branch_id', 'garments.product_id')
        ->get()
        ->mapWithKeys(fn ($row) => [implode('|', [$row->product_id, $row->current_branch_id]) => [
            'available' => (int) $row->available_count, 'reserved' => (int) $row->reserved_count,
            'in_transit' => (int) $row->in_transit_count, 'frozen' => (int) $row->frozen_count, 'missing' => (int) $row->missing_count,
        ]])
        ->all();

    $ledgerRows = DB::table('inventory_movements as m')
        ->join('garments as g', 'g.id', '=', 'm.garment_id')
        ->whereIn('m.id', DB::table('inventory_movements')->selectRaw('MAX(id)')->groupBy('garment_id'))
        ->select('m.to_status', 'm.to_branch_id', 'g.product_id')
        ->get();

    $ledger = [];

    foreach ($ledgerRows as $row) {
        if (! in_array($row->to_status, $tracked, true)) {
            continue;
        }

        $key = implode('|', [$row->product_id, $row->to_branch_id]);
        $ledger[$key][$row->to_status] = ($ledger[$key][$row->to_status] ?? 0) + 1;
    }

    $keys = collect($projection)->keys()->merge(collect($ledger)->keys())->unique()->values();

    foreach ($keys as $key) {
        foreach ($tracked as $status) {
            expect($projection[$key][$status] ?? 0)->toBe($ledger[$key][$status] ?? 0, "{$step}: projection vs ledger mismatch at {$key} [{$status}]");
        }
    }
}

/** A REAL POS sale (through SaleService); returns the invoice. */
function p7Sale(User $seller, Branch $branch, float $amount, ?Product $product = null): object
{
    [$product] = $product
        ? [$product]
        : productWithPrice($amount, $amount / 2);
    $garment = availableGarmentAtBranch($branch, $product);

    auth()->login($seller);
    $invoice = app(SaleService::class)->complete($seller, $branch, [
        'sale_type' => 'retail',
        'items' => [['garment_id' => $garment->id, 'discount' => 0]],
        'payments' => [['method' => 'cash', 'amount' => $amount]],
    ]);
    auth()->logout();

    return $invoice;
}

/*
|--------------------------------------------------------------------------
| 1. The count lifecycle E2E
|--------------------------------------------------------------------------
*/

describe('the count lifecycle E2E — initiate → freeze → scan → complete → submit → decide → finalize → release → the sale resumes', function () {
    it('walks the whole WF-17 vertical with every movement row exact and the three-way agreement at every step', function () {
        // The priced product every fixture garment wears (the final sale needs
        // an active price for the product it sells).
        [$productA] = productWithPrice(800, 400);
        $shelfA = $this->b1->stockLocations()->firstOrFail();
        $shelfB = p7SecondLocation($this->b1);

        // The floor: one clearance garment, one available, two PRESENT-NOT-
        // FREEZABLE (damaged, reserved), one SOLD (off the snapshot — then
        // RETURNED to available mid-count, the documented B.3 unexpected),
        // one B2-RECORDED available garment (scanned at B1 → the second
        // unexpected — the FinalizeTest X shape) and one not-yet-missing.
        $gClearance = p7Garment($this->b1, Garment::STATUS_CLEARANCE, $productA);
        $gAvailable = p7Garment($this->b1, Garment::STATUS_AVAILABLE, $productA);
        $gDamaged = p7Garment($this->b1, Garment::STATUS_DAMAGED, $productA);
        $gReserved = p7Garment($this->b1, Garment::STATUS_RESERVED, $productA);
        $gSold = p7Garment($this->b1, Garment::STATUS_SOLD, $productA);
        $gMissing = p7Garment($this->b1, Garment::STATUS_AVAILABLE, $productA);
        $gForeign = p7Garment($this->b2, Garment::STATUS_AVAILABLE, $productA);

        $cashBefore = DB::table('cash_transactions')->count();

        // ── INITIATE: full scope, full-branch freeze ─────────────────────
        $count = $this->counts->initiate($this->supervisor, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH, 'p7 lifecycle');

        $expectedIds = [$gClearance->id, $gAvailable->id, $gDamaged->id, $gReserved->id, $gMissing->id];
        expect($count->status)->toBe(StockCount::STATUS_IN_PROGRESS)
            ->and($count->expected_count)->toBe(5, 'PRESENT only: available + clearance + damaged + reserved + the not-yet-missing one')
            ->and($count->isFrozen())->toBeTrue()
            ->and(StockCountLine::where('stock_count_id', $count->id)->pluck('garment_id')->sort()->values()->all())->toBe(collect($expectedIds)->sort()->values()->all())
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_FREEZE)->where('reference_id', $count->id)->count())->toBe(3, 'the three FREEZABLE — the damaged/reserved stay unfrozen')
            ->and($gDamaged->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and($gReserved->fresh()->current_status)->toBe(Garment::STATUS_RESERVED);

        p7GarmentsAgree('after initiate');
        p7BucketsAgree('after initiate');

        // ── A POS SALE OF A FROZEN GARMENT IS REFUSED BY STATUS ──────────
        auth()->login($this->salesperson);

        try {
            app(SaleService::class)->complete($this->salesperson, $this->b1, [
                'sale_type' => 'retail',
                'items' => [['garment_id' => $gAvailable->id, 'discount' => 0]],
                'payments' => [['method' => 'cash', 'amount' => 500]],
            ]);
            $this->fail('a frozen garment must refuse the sale');
        } catch (GarmentNotAvailableException $e) {
            expect($e->getMessage())->toContain('frozen for stock count')
                ->and($e->currentStatus)->toBe(Garment::STATUS_FROZEN);
        }

        auth()->logout();

        expect(DB::table('cash_transactions')->count())->toBe($cashBefore, 'the refused sale wrote ZERO cash rows');

        // ── SCAN FINDINGS ────────────────────────────────────────────────
        // present (clearance, at its location) / wrong location (available at
        // shelf B) / the damaged + reserved (found, no discrepancy) / the
        // RETURNED sold garment (unexpected — B.3's documented shape).
        $this->counts->recordFinding($count->fresh(), $gClearance->barcode, $this->salesperson, null);
        $this->counts->recordFinding($count->fresh(), $gAvailable->barcode, $this->salesperson, $shelfB->id);
        $this->counts->recordFinding($count->fresh(), $gDamaged->barcode, $this->salesperson, null);
        $this->counts->recordFinding($count->fresh(), $gReserved->barcode, $this->salesperson, null);

        expect(p7LineFor($count, $gClearance)->discrepancy_type)->toBe('none')
            ->and(p7LineFor($count, $gAvailable)->discrepancy_type)->toBe('wrong_location')
            ->and(p7LineFor($count, $gDamaged)->discrepancy_type)->toBe('none', 'present-not-freezable still counts, never a wrong_status for the count it belongs to')
            ->and(p7LineFor($count, $gReserved)->discrepancy_type)->toBe('none');

        // The return: a sold garment restored to available mid-count (B.3's
        // documented limitation — the return path owns the movement; the
        // count's snapshot stays as it was, so the scan lands UNEXPECTED).
        auth()->login($this->admin);
        app(InventoryMovementService::class)->record(
            Garment::whereKey($gSold->id)->lockForUpdate()->firstOrFail(),
            InventoryMovement::TYPE_RETURN_FROM_CUSTOMER,
            ['to_branch_id' => $this->b1->id, 'reference_type' => 'p7_fixture', 'notes' => 'p7 fixture — the return that lands mid-count'],
        );
        auth()->logout();

        $this->counts->recordFinding($count->fresh(), $gSold->barcode, $this->salesperson, null);
        $this->counts->recordFinding($count->fresh(), $gForeign->barcode, $this->salesperson, null);

        expect(p7LineFor($count, $gSold)->isUnexpected())->toBeTrue('expected_* NULL — the garment was SOLD at snapshot time')
            ->and(p7LineFor($count, $gForeign)->isUnexpected())->toBeTrue('recorded at B2 — never on B1\'s snapshot');

        // ── COMPLETE: the four types derived once ────────────────────────
        $count = $this->counts->complete($count->fresh(), $this->salesperson);

        expect($count->status)->toBe(StockCount::STATUS_COUNTED)
            ->and($count->physical_count)->toBe(6, 'the four found expected lines + the two unexpected ones')
            ->and($count->discrepancy_count)->toBe(4, 'wrong_location + two unexpected + missing')
            ->and(p7LineFor($count, $gMissing)->discrepancy_type)->toBe('missing')
            ->and(p7LineFor($count, $gSold)->discrepancy_type)->toBe('unexpected');

        p7GarmentsAgree('after complete');

        // ── SUBMIT: the reasons + the missing flag ───────────────────────
        $reasons = p7Reasons($count);
        $count = $this->counts->submit($count->fresh(), $this->supervisor, $reasons);

        $missingLine = p7LineFor($count, $gMissing);

        expect($count->status)->toBe(StockCount::STATUS_SUBMITTED)
            ->and($gMissing->fresh()->current_status)->toBe(Garment::STATUS_MISSING, 'marked missing at submission')
            ->and($missingLine->reason)->not->toBeNull()
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)->where('reference_type', 'stock_count')->where('reference_id', $count->id)->where('garment_id', $gMissing->id)->count())->toBe(1);

        p7GarmentsAgree('after submit');

        // ── THE ADMIN DECIDES EVERY LINE ─────────────────────────────────
        // The registry is the authority: a FROZEN garment's location_change
        // is refused BY NAME (7.4's from-set) — the honest WF-19 answers it
        // with a reasoned REJECT and lets the release restore the garment;
        // the non-frozen discrepant lines take the real movements.
        auth()->login($this->admin);

        try {
            $this->adjustments->decide(p7LineFor($count, $gAvailable)->fresh(), $this->admin, 'approve', ['adjustment_type' => StockAdjustment::TYPE_LOCATION_CHANGE]);
            $this->fail('a frozen garment must refuse the adjustment');
        } catch (StockCountException $e) {
            expect($e->getMessage())->toContain('in status "frozen"');
        }

        $rejected = $this->adjustments->decide(p7LineFor($count, $gAvailable)->fresh(), $this->admin, 'reject', [], 'Frozen until the release — the scan never moved the garment; the fact stays on the line');
        // the returned garment (available, unfrozen) → write_off → disposed.
        $writtenOff = $this->adjustments->decide(p7LineFor($count, $gSold)->fresh(), $this->admin, 'approve', ['adjustment_type' => StockAdjustment::TYPE_WRITE_OFF]);
        // the foreign garment (available at B2, unfrozen) → location_change
        // to the count's branch (the default target).
        $moved = $this->adjustments->decide(p7LineFor($count, $gForeign)->fresh(), $this->admin, 'approve', ['adjustment_type' => StockAdjustment::TYPE_LOCATION_CHANGE]);
        // missing → restore to B2 (the recovery movement).
        $restored = $this->adjustments->decide($missingLine->fresh(), $this->admin, 'approve', ['adjustment_type' => StockAdjustment::TYPE_RESTORE, 'to_branch_id' => $this->b2->id]);

        auth()->logout();

        expect($rejected->status)->toBe(StockAdjustment::STATUS_REJECTED)
            ->and($writtenOff->status)->toBe(StockAdjustment::STATUS_APPROVED)
            ->and($moved->status)->toBe(StockAdjustment::STATUS_APPROVED)
            ->and($restored->status)->toBe(StockAdjustment::STATUS_APPROVED)
            ->and($gSold->fresh()->current_status)->toBe(Garment::STATUS_DISPOSED, 'the write-off disposed the returned garment')
            ->and((int) $gForeign->fresh()->current_branch_id)->toBe($this->b1->id, 'the location_change moved it to the count\'s branch')
            ->and($gForeign->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($gMissing->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) $gMissing->fresh()->current_branch_id)->toBe($this->b2->id, 'the restore delivered it to B2')
            ->and(InventoryMovement::where('movement_type', 'recovery')->where('garment_id', $gMissing->id)->count())->toBe(1);

        p7GarmentsAgree('after the decisions');

        // ── FINALIZE: the release restores the EXPECTED status ───────────
        $count = $this->counts->finalize($count->fresh(), $this->admin, 'approve');

        expect($count->status)->toBe(StockCount::STATUS_APPROVED)
            ->and($count->isFrozen())->toBeFalse()
            ->and($gClearance->fresh()->current_status)->toBe(Garment::STATUS_CLEARANCE, 'a clearance garment is released AS clearance')
            ->and($gAvailable->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) $gAvailable->fresh()->current_location_id)->toBe($shelfA->id, 'the scan never moved the garment — the release restores it where it was')
            ->and(p7LineFor($count, $gAvailable)->physical_location_id)->toBe($shelfB->id, 'the line still carries the floor\'s fact')
            ->and($gDamaged->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and($gReserved->fresh()->current_status)->toBe(Garment::STATUS_RESERVED)
            ->and($gForeign->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE, 'the approved location_change rides its own movement, never the release')
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_RELEASE)->where('reference_id', $count->id)->count())->toBe(2, 'one release per STILL-frozen garment — the missing one was skipped');

        p7GarmentsAgree('after finalize');
        p7BucketsAgree('after finalize');

        // ── THE MOVEMENT ROWS ARE EXACT ──────────────────────────────────
        expect(p7Movements($gClearance))->toBe([
            ['stock_count_freeze', Garment::STATUS_CLEARANCE, Garment::STATUS_FROZEN, 'stock_count', (int) $count->id],
            ['stock_count_release', Garment::STATUS_FROZEN, Garment::STATUS_CLEARANCE, 'stock_count', (int) $count->id],
        ])->and(p7Movements($gAvailable))->toBe([
            ['stock_count_freeze', Garment::STATUS_AVAILABLE, Garment::STATUS_FROZEN, 'stock_count', (int) $count->id],
            ['stock_count_release', Garment::STATUS_FROZEN, Garment::STATUS_AVAILABLE, 'stock_count', (int) $count->id],
        ])->and(p7Movements($gSold))->toBe([
            ['return_from_customer', Garment::STATUS_SOLD, Garment::STATUS_AVAILABLE, 'p7_fixture', 0],
            ['stock_adjustment', Garment::STATUS_AVAILABLE, Garment::STATUS_DISPOSED, 'stock_adjustment', (int) $writtenOff->id],
        ])->and(p7Movements($gForeign))->toBe([
            ['stock_adjustment', Garment::STATUS_AVAILABLE, Garment::STATUS_AVAILABLE, 'stock_adjustment', (int) $moved->id],
        ])->and(p7Movements($gMissing))->toBe([
            ['stock_count_freeze', Garment::STATUS_AVAILABLE, Garment::STATUS_FROZEN, 'stock_count', (int) $count->id],
            ['missing_report', Garment::STATUS_FROZEN, Garment::STATUS_MISSING, 'stock_count', (int) $count->id],
            ['recovery', Garment::STATUS_MISSING, Garment::STATUS_AVAILABLE, 'stock_adjustment', (int) $restored->id],
        ]);

        // ── A POS SALE OF A RELEASED GARMENT SUCCEEDS ────────────────────
        auth()->login($this->salesperson);
        $invoice = app(SaleService::class)->complete($this->salesperson, $this->b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $gClearance->id, 'discount' => 0]],
            'payments' => [['method' => 'cash', 'amount' => 800]],
        ]);
        auth()->logout();

        expect($invoice->status)->toBe('completed')
            ->and($gClearance->fresh()->current_status)->toBe(Garment::STATUS_SOLD, 'the released clearance garment sold');

        // ZERO cash rows across the count vertical: the only delta is the
        // final sale's own collection.
        expect(DB::table('cash_transactions')->count())->toBe($cashBefore + 1, 'the count wrote no cash rows; the sale wrote exactly its collection');
    });
});

/*
|--------------------------------------------------------------------------
| 2. The selective count
|--------------------------------------------------------------------------
*/

describe('the selective count (by product) — the freeze matches the scope', function () {
    it('freezes only the matching garments; a non-matching garment STAYS SELLABLE during the count', function () {
        [$p1] = productWithPrice(800, 400);
        [$p2] = productWithPrice(600, 300);

        $inScopeA = p7Garment($this->b1, Garment::STATUS_AVAILABLE, $p1);
        $inScopeB = p7Garment($this->b1, Garment::STATUS_CLEARANCE, $p1);
        $outScope = p7Garment($this->b1, Garment::STATUS_AVAILABLE, $p2);

        $count = $this->counts->initiate($this->supervisor, $this->b1, StockCount::SCOPE_SELECTIVE, ['products' => [$p1->id]], StockCount::FREEZE_SELECTIVE, 'p7 selective');

        expect($count->expected_count)->toBe(2)
            ->and(StockCountLine::where('stock_count_id', $count->id)->pluck('garment_id')->sort()->values()->all())->toBe([$inScopeA->id, $inScopeB->id])
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_FREEZE)->where('reference_id', $count->id)->count())->toBe(2)
            ->and($inScopeA->fresh()->current_status)->toBe(Garment::STATUS_FROZEN)
            ->and($outScope->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE, 'outside the scope — untouched');

        // The non-matching garment SELLS during the count; the matching one refuses.
        auth()->login($this->salesperson);
        $invoice = app(SaleService::class)->complete($this->salesperson, $this->b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $outScope->id, 'discount' => 0]],
            'payments' => [['method' => 'cash', 'amount' => 600]],
        ]);
        auth()->logout();

        expect($invoice->status)->toBe('completed', 'the out-of-scope garment sold mid-count')
            ->and($outScope->fresh()->current_status)->toBe(Garment::STATUS_SOLD);

        try {
            auth()->login($this->salesperson);
            app(SaleService::class)->complete($this->salesperson, $this->b1, [
                'sale_type' => 'retail',
                'items' => [['garment_id' => $inScopeA->id, 'discount' => 0]],
                'payments' => [['method' => 'cash', 'amount' => 100]],
            ]);
            $this->fail('an in-scope garment must refuse the sale while frozen');
        } catch (GarmentNotAvailableException $e) {
            expect($e->getMessage())->toContain('frozen for stock count');
        }

        auth()->logout();

        p7BucketsAgree('after the selective count freeze + the mid-count sale');
    });
});

/*
|--------------------------------------------------------------------------
| 3. The missing → recovery loop
|--------------------------------------------------------------------------
*/

describe('the missing → recovery loop — history preserved', function () {
    it('recovers a count-reported missing garment; the ORIGINAL missing_report still references the count; the history shows both', function () {
        p7Garment($this->b1);
        $count = p7Count($this->b1, $this->supervisor, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);
        $count = $this->counts->complete($count->fresh(), $this->supervisor);
        $missingLine = StockCountLine::where('stock_count_id', $count->id)->where('discrepancy_type', 'missing')->firstOrFail();
        $garment = Garment::findOrFail($missingLine->garment_id);
        $count = $this->counts->submit($count->fresh(), $this->supervisor, p7Reasons($count));

        $originalReport = InventoryMovement::where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)->where('garment_id', $garment->id)->firstOrFail();

        // The supervisor's verified report → the admin's approval.
        $report = $this->recovery->report($garment->fresh(), $this->supervisor->fresh(), 'Physically verified on our shelf — barcode and condition checked');
        auth()->login($this->admin);
        $this->recovery->decide($report->fresh(), $this->admin, 'approve');
        auth()->logout();

        $recoveryMovement = InventoryMovement::where('movement_type', 'recovery')->where('garment_id', $garment->id)->firstOrFail();

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) $garment->fresh()->current_branch_id)->toBe($this->b1->id, 'found at the reporting branch')
            ->and($originalReport->fresh()->reference_type)->toBe('stock_count')
            ->and((int) $originalReport->fresh()->reference_id)->toBe((int) $count->id, 'the original missing report STILL references the count')
            ->and((int) $recoveryMovement->reference_id)->toBe((int) $report->id, 'the recovery references the approved adjustment row')
            ->and((int) $report->fresh()->missing_movement_id)->toBe((int) $originalReport->id, 'the decision-6 link: the row carries the original report forever');

        // The history list shows BOTH rows (nothing erased).
        $history = app(MovementHistoryService::class)->getGarmentHistory($garment->fresh());
        $types = $history->pluck('movement_type')->all();

        expect(in_array(InventoryMovement::TYPE_MISSING_REPORT, $types, true))->toBeTrue('the original report lives on')
            ->and(in_array('recovery', $types, true))->toBeTrue('the recovery sits beside it');
    });
});

/*
|--------------------------------------------------------------------------
| 4. The misplaced flow + the transfer-discrepancy resolution
|--------------------------------------------------------------------------
*/

describe('the misplaced flow + the transfer-discrepancy resolution', function () {
    it('walks the WF-7 shortage + excess → investigate → resolve, decides a recovery and a write-off, and relocates a misplaced garment', function () {
        [$product] = productWithPrice(1000, 500);
        $shortageRecover = p7Garment($this->b1, Garment::STATUS_AVAILABLE, $product);
        $shortageWriteOff = p7Garment($this->b1, Garment::STATUS_AVAILABLE, $product);
        $received = p7Garment($this->b1, Garment::STATUS_AVAILABLE, $product);
        $excess = p7Garment($this->b2, Garment::STATUS_AVAILABLE, $product); // the excess is ALREADY at B2 (B.4)

        // The WF-7 trip: dispatched with three, received with one + the excess.
        $request = $this->transfers->createRequest($this->supervisor, $this->b1, $this->b2, [$shortageRecover->id, $shortageWriteOff->id, $received->id]);
        $this->transfers->approve($request->fresh(), $this->admin);
        $this->transfers->dispatch($request->fresh(), $this->supervisor->fresh());
        auth()->login($this->admin);
        $this->transfers->receive($request->fresh(), $this->admin, [$received->id, $excess->id], 'One short, one unexpected');
        auth()->logout();

        expect($shortageRecover->fresh()->current_status)->toBe(Garment::STATUS_MISSING)
            ->and($shortageWriteOff->fresh()->current_status)->toBe(Garment::STATUS_MISSING)
            ->and($excess->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE, 'the excess received at B2');

        // The receive writes TWO rows — one per type (shortage + excess).
        $discrepancy = TransferDiscrepancy::where('transfer_request_id', $request->id)->where('discrepancy_type', TransferDiscrepancy::TYPE_SHORTAGE)->firstOrFail();
        $excessRow = TransferDiscrepancy::where('transfer_request_id', $request->id)->where('discrepancy_type', TransferDiscrepancy::TYPE_EXCESS)->firstOrFail();

        expect($discrepancy->status)->toBe(TransferDiscrepancy::STATUS_OPEN)
            ->and($discrepancy->missing_garment_ids)->toContain($shortageRecover->id)
            ->and($excessRow->excess_garment_ids)->toContain($excess->id);

        // Investigate (the receiving branch's supervisor) → resolve (the admin).
        $this->discrepancies->investigate($discrepancy->fresh(), $this->supB2->fresh(), 'Checked the bench, the manifest and the courier claim');
        $resolved = $this->discrepancies->resolve($discrepancy->fresh(), $this->admin, TransferDiscrepancy::DECISION_FOUND_ELSEWHERE, 'Recovery report + write-off adjustments settle the shortage; the excess was received in error and stays');

        expect($resolved->status)->toBe(TransferDiscrepancy::STATUS_RESOLVED)
            ->and($shortageRecover->fresh()->current_status)->toBe(Garment::STATUS_MISSING, 'the queue moves nothing — the garments\' own flows do');

        // A recovery decided on one shortage garment.
        $recoveryRow = $this->recovery->report($shortageRecover->fresh(), $this->supB2->fresh(), 'Physically verified — it turned up in the back room');
        auth()->login($this->admin);
        $this->recovery->decide($recoveryRow->fresh(), $this->admin, 'approve');
        auth()->logout();

        // A write-off decided on the other.
        $writeOffRow = $this->adjustments->writeOffMissing($shortageWriteOff->fresh(), $this->admin, 'Declared gone after the warehouse sweep (WF-21 resolution)');

        auth()->logout();

        expect($shortageRecover->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) $shortageRecover->fresh()->current_branch_id)->toBe($this->b2->id)
            ->and($shortageWriteOff->fresh()->current_status)->toBe(Garment::STATUS_DISPOSED)
            ->and($writeOffRow->status)->toBe(StockAdjustment::STATUS_APPROVED);

        // The misplaced flow: an available B1 garment scanned by the B2 staff.
        $misplacedTarget = p7Garment($this->b1, Garment::STATUS_AVAILABLE, $product);
        $misplacedRow = $this->misplaced->report($misplacedTarget, $this->supB2->fresh(), 'Scanned on our receiving bench — the tag reads B1 stock');
        auth()->login($this->admin);
        $this->adjustments->decidePending($misplacedRow->fresh(), $this->admin, 'approve');
        auth()->logout();

        expect($misplacedRow->fresh()->status)->toBe(StockAdjustment::STATUS_APPROVED)
            ->and($misplacedTarget->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE, 'a location correction never changes the status')
            ->and((int) $misplacedTarget->fresh()->current_branch_id)->toBe($this->b2->id, 'relocated only by the admin\'s approval');

        p7GarmentsAgree('after the WF-21 vertical');
        p7BucketsAgree('after the WF-21 vertical');
    });
});

/*
|--------------------------------------------------------------------------
| 5. Permission matrix
|--------------------------------------------------------------------------
*/

describe('permission matrix — all 5 roles × every Phase 7 route', function () {
    it('renders the right surfaces per role and walls the branch/channel data', function () {
        p7Garment($this->b1);
        p7Garment($this->b2);
        $count = p7Count($this->b1, $this->supervisor);
        $otherCount = p7Count($this->b2, $this->supB2);

        $allSix = [
            route('stock-counts.index'),
            route('stock-counts.create'),
            route('stock-counts.approvals'),
            route('stock-counts.show', $count),
            route('stock-counts.review', $count),
            route('transfers.discrepancies.index'),
        ];

        foreach ($allSix as $url) {
            expect($this->actingAs($this->admin)->get($url)->getStatusCode())->toBe(200, "admin must render {$url}");
        }

        // The salesperson: the list only.
        expect($this->actingAs($this->salesperson)->get(route('stock-counts.index'))->status())->toBe(200)
            ->and($this->actingAs($this->salesperson)->get(route('stock-counts.create'))->status())->toBe(403)
            ->and($this->actingAs($this->salesperson)->get(route('stock-counts.approvals'))->status())->toBe(403)
            ->and($this->actingAs($this->salesperson)->get(route('stock-counts.show', $count))->status())->toBe(200, 'the branch\'s counting staff reads the sheet')
            ->and($this->actingAs($this->salesperson)->get(route('transfers.discrepancies.index'))->status())->toBe(403);

        // The online supervisor: the channel's surfaces, never a branch count.
        $os = onlineSupervisor();
        expect($this->actingAs($os)->get(route('stock-counts.index'))->status())->toBe(200)
            ->and($this->actingAs($os)->get(route('stock-counts.create'))->status())->toBe(200)
            ->and($this->actingAs($os)->get(route('stock-counts.show', $count))->status())->toBe(403, 'the channel wall')
            ->and($this->actingAs($os)->get(route('stock-counts.show', $otherCount))->status())->toBe(403, 'a branch count is not the channel\'s');

        // The online team: read-only nothing — 403 on create/approvals/discrepancies.
        $ot = onlineTeamMember();
        expect($this->actingAs($ot)->get(route('stock-counts.index'))->status())->toBe(200, 'the counting token implies view')
            ->and($this->actingAs($ot)->get(route('stock-counts.create'))->status())->toBe(403)
            ->and($this->actingAs($ot)->get(route('stock-counts.approvals'))->status())->toBe(403)
            ->and($this->actingAs($ot)->get(route('transfers.discrepancies.index'))->status())->toBe(403);

        // The branch wall on the documents.
        expect($this->actingAs($this->supB2)->get(route('stock-counts.show', $count))->status())->toBe(403)
            ->and($this->actingAs($this->supB2)->get(route('stock-counts.review', $count))->status())->toBe(403)
            ->and($this->actingAs($this->supervisor)->get(route('stock-counts.show', $otherCount))->status())->toBe(403);
    });
});

/*
|--------------------------------------------------------------------------
| 6. Audit completeness
|--------------------------------------------------------------------------
*/

describe('audit completeness — every Phase 7 verb inside its transaction', function () {
    it('every verb writes its audit row with the right category and actor; a ROLLED-BACK initiate leaves ZERO rows; refused decisions write nothing', function () {
        $s = $this->salesperson;
        $v = $this->supervisor;
        $admin = $this->admin;
        $v2 = $this->supB2;

        p7Garment($this->b1);
        p7Garment($this->b1);
        $count = p7Count($this->b1, $v, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);
        $found = Garment::findOrFail(StockCountLine::where('stock_count_id', $count->id)->orderBy('garment_id')->firstOrFail()->garment_id);
        $this->counts->recordFinding($count->fresh(), $found->barcode, $s);
        $count = $this->counts->complete($count->fresh(), $s);
        $count = $this->counts->submit($count->fresh(), $v, p7Reasons($count));
        $missingLine = StockCountLine::where('stock_count_id', $count->id)->where('discrepancy_type', 'missing')->firstOrFail();

        auth()->login($admin);
        $this->adjustments->decide($missingLine->fresh(), $admin, 'approve', ['adjustment_type' => StockAdjustment::TYPE_WRITE_OFF]);
        $this->counts->finalize($count->fresh(), $admin, 'approve');
        auth()->logout();

        // The cancelled count (the initiator's own pre-submission cancel).
        p7Garment($this->b1);
        $cancel = p7Count($this->b1, $v, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);
        $this->counts->cancel($cancel->fresh(), $v, 'p7 audit fixture — cancelled');

        // The recovery + misplaced verbs at B2.
        p7Garment($this->b2);
        $b2Count = p7Count($this->b2, $v2, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);
        $b2Count = $this->counts->complete($b2Count->fresh(), $v2);
        $b2MissingLine = StockCountLine::where('stock_count_id', $b2Count->id)->where('discrepancy_type', 'missing')->firstOrFail();
        $b2Garment = Garment::findOrFail($b2MissingLine->garment_id);
        $b2Count = $this->counts->submit($b2Count->fresh(), $v2, p7Reasons($b2Count));

        $recoveryRow = $this->recovery->report($b2Garment->fresh(), $v2->fresh(), 'Verified on the shelf (p7 audit)');
        auth()->login($admin);
        $this->recovery->decide($recoveryRow->fresh(), $admin, 'reject', 'The story does not hold (p7 audit)');
        auth()->logout();

        $foreign = p7Garment($this->b1, Garment::STATUS_AVAILABLE);
        $misplacedRow = $this->misplaced->report($foreign, $v2->fresh(), 'Scanned at B2 (p7 audit)');

        // The transfer-discrepancy verbs.
        [$shortGarment, $received, $disc] = p7ShortageFixture();
        $this->discrepancies->investigate($disc->fresh(), $v2->fresh(), 'p7 audit — the manifest checked');
        auth()->login($admin);
        $this->discrepancies->resolve($disc->fresh(), $admin, TransferDiscrepancy::DECISION_NO_ACTION, 'Documented and accepted (p7 audit)');
        auth()->logout();

        $expected = [
            ['stock_count.initiate', 'stock_count', [$v->id]],
            ['stock_count.count', 'stock_count', [$s->id]],
            ['stock_count.complete', 'stock_count', [$s->id]],
            ['stock_count.submit', 'stock_count', [$v->id]],
            ['stock.adjustment.approve', 'stock_count', [$admin->id]],
            ['stock_count.approve', 'stock_count', [$admin->id]],
            ['stock_count.reject', 'stock_count', [$v->id]],
            // The recovery verb carries the REPORT (the verifying supervisor)
            // and the DECISION (the admin) on the same action.
            ['garment.recover', 'inventory', [$v2->id, $admin->id]],
            ['garment.misplaced', 'inventory', [$v2->id]],
            ['transfer.discrepancy.investigate', 'transfers', [$v2->id]],
            ['transfer.discrepancy.resolve', 'transfers', [$admin->id]],
        ];

        foreach ($expected as [$action, $category, $actors]) {
            $rows = AuditLog::where('action', $action);

            expect($rows->count())->toBeGreaterThan(0, "{$action} audited")
                ->and($rows->where('category', '!=', $category)->count())->toBe(0, "{$action} category")
                ->and($rows->whereNotIn('user_id', $actors)->count())->toBe(0, "{$action} actor attribution");

            foreach ($actors as $actorId) {
                expect(AuditLog::where('action', $action)->where('user_id', $actorId)->count())->toBeGreaterThan(0, "{$action} actor #{$actorId} wrote their half");
            }
        }

        // ROLLBACK ATOMICITY: a forced mid-initiate failure (the second
        // freeze movement's audit throws) leaves ZERO documents, movements,
        // audit rows and burns no serial — the 7.2 proof, re-proven as the
        // integration gate.
        $auditsBefore = AuditLog::count();
        $serialsBefore = DB::table('document_sequences')->where('doc_type', 'stock_count')->count();

        Event::listen(AuditableEvent::class, function (AuditableEvent $event) {
            if ($event->action === 'inventory.movement') {
                throw new P7SimulatedFailure('p7 simulated mid-initiate failure');
            }
        });

        try {
            $this->counts->initiate($v, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH);
            $this->fail('the injected failure must propagate');
        } catch (P7SimulatedFailure) {
            // the forced failure
        }

        expect(StockCount::where('branch_id', $this->b1->id)->whereIn('status', StockCount::OPEN_STATUSES)->count())->toBe(0, 'no half-written count at B1 — the two terminal ones are the flow\'s own')
            ->and(AuditLog::count())->toBe($auditsBefore, 'the rolled-back initiate wrote ZERO audit rows')
            ->and(DB::table('document_sequences')->where('doc_type', 'stock_count')->count())->toBe($serialsBefore, 'no serial burned');

        // REFUSED actions write nothing: a second decide on the decided line,
        // a re-submit on a submitted count, a re-finalize on an approved one —
        // every refusal fires BEFORE the transaction, so nothing is audited.
        // (The admin logs in BEFORE the baseline — an auth()->login stamps the
        // user row and the Auditable trait writes a user.update row.)
        auth()->login($admin);
        $auditsBefore = AuditLog::count();

        try {
            $this->adjustments->decide($missingLine->fresh(), $admin, 'approve');
            $this->fail('the already-decided line must refuse');
        } catch (StockCountException) {
        }

        try {
            $this->counts->submit($count->fresh(), $v, p7Reasons($count));
            $this->fail('the submitted count must refuse a re-submit');
        } catch (StockCountException) {
        }

        try {
            $this->counts->finalize($count->fresh(), $admin, 'approve');
            $this->fail('the approved count must refuse a re-finalize');
        } catch (StockCountException) {
        }

        // (No logout before the assertion — a logout stamps the user row and
        // the Auditable trait writes its user.update row.)
        expect(AuditLog::count())->toBe($auditsBefore, 'the refused re-decision / re-submit / re-finalize wrote nothing');

        auth()->logout();
    });
});

/** The WF-7 shortage fixture: B1 → B2 dispatched with two, received with one. */
function p7ShortageFixture(): array
{
    [$product] = productWithPrice(1000, 500);
    $shortGarment = p7Garment(Branch::where('code', 'B1')->firstOrFail(), Garment::STATUS_AVAILABLE, $product);
    $receivedGarment = p7Garment(Branch::where('code', 'B1')->firstOrFail(), Garment::STATUS_AVAILABLE, $product);

    $transfers = app(TransferService::class);
    $request = $transfers->createRequest(supervisor(Branch::where('code', 'B1')->firstOrFail())->fresh(), Branch::where('code', 'B1')->firstOrFail(), Branch::where('code', 'B2')->firstOrFail(), [$shortGarment->id, $receivedGarment->id]);
    $transfers->approve($request->fresh(), adminUser());
    $transfers->dispatch($request->fresh(), supervisor(Branch::where('code', 'B1')->firstOrFail())->fresh());
    auth()->login(adminUser());
    $transfers->receive($request->fresh(), adminUser(), [$receivedGarment->id], 'p7 audit fixture');
    auth()->logout();

    return [$shortGarment->fresh(), $receivedGarment->fresh(), TransferDiscrepancy::where('transfer_request_id', $request->id)->firstOrFail()];
}

/*
|--------------------------------------------------------------------------
| 7. Sensitive data
|--------------------------------------------------------------------------
*/

describe('sensitive data — the count screens', function () {
    it('keeps the 777.77 cost and the private evidence path off every non-admin Phase 7 screen', function () {
        Garment::query()->update(['purchase_cost' => 777.77]);
        p7Garment($this->b1);

        $count = p7Count($this->b1, $this->supervisor, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);
        $count = $this->counts->complete($count->fresh(), $this->supervisor);
        $count = $this->counts->submit($count->fresh(), $this->supervisor, p7Reasons($count), [
            (int) StockCountLine::where('stock_count_id', $count->id)->where('discrepancy_type', 'missing')->firstOrFail()->id => UploadedFile::fake()->image('shelf.jpg', 10, 10),
        ]);

        $paths = [
            route('stock-counts.index'),
            route('stock-counts.create'),
            route('stock-counts.show', $count),
            route('stock-counts.review', $count),
            route('transfers.discrepancies.index'),
        ];

        foreach ([$this->supervisor, $this->salesperson] as $actor) {
            foreach ($paths as $path) {
                $html = $this->actingAs($actor)->get($path)->getContent();

                expect($html)->not->toContain('777.77', "cost leaked on {$path}")
                    ->not->toContain('purchase_cost', "cost key leaked on {$path}")
                    ->not->toContain('stock-counts/CNT-', "an evidence path leaked on {$path}")
                    ->not->toContain(storage_path(), "a storage path leaked on {$path}");
            }
        }

        // The stored evidence is on the PRIVATE disk, never the public one.
        $evidencePath = StockCountLine::whereNotNull('evidence_path')->firstOrFail()->evidence_path;

        expect(Storage::disk('local')->exists($evidencePath))->toBeTrue()
            ->and(str_contains($evidencePath, 'public'))->toBeFalse('the private disk, never the public symlink');
    });
});

/*
|--------------------------------------------------------------------------
| 8. ADR-018 — date rules
|--------------------------------------------------------------------------
*/

describe('ADR-018 — the count list pin + the history any date', function () {
    it('pins the count list to today for non-admins (a crafted window is ignored) and lets the garment history read any date', function () {
        Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00', config('app.timezone')));
        p7Garment($this->b1);
        $yesterday = p7Count($this->b1, $this->supervisor);
        $this->counts->cancel($yesterday->fresh(), $this->supervisor, 'p7 ADR-018 fixture');
        StockCount::whereKey($yesterday->id)->update(['created_at' => now()->subDay()]);

        Carbon::setTestNow(Carbon::parse('2026-12-21 10:00:00', config('app.timezone')));
        p7Garment($this->b1);
        $today = p7Count($this->b1, $this->supervisor);

        auth()->login($this->supervisor);

        Livewire::test(StockCountList::class)
            ->set('dateFrom', '2026-01-01')
            ->set('dateTo', '2026-12-31')
            ->assertViewHas('counts', fn ($page) => $page->getCollection()->pluck('id')->all() === [$today->id], 'pinned to today — the crafted window ignored');

        auth()->logout();

        // The history is a transactional search: any date (the moved rows render).
        auth()->login($this->admin);
        $garment = Garment::findOrFail(StockCountLine::where('stock_count_id', $today->id)->firstOrFail()->garment_id);

        Livewire::test(GarmentHistory::class, ['garment' => $garment])
            ->assertSee($garment->barcode, false);
    });
});

/*
|--------------------------------------------------------------------------
| 9. Fiscal-year gates
|--------------------------------------------------------------------------
*/

describe('fiscal-year gates — the CNT prefix + the closed FY refuses', function () {
    it('stamps CNT with the active FY prefix; closing the active FY refuses the count by name', function () {
        $fy = FiscalYear::active()->firstOrFail();
        p7Garment($this->b1);

        $count = p7Count($this->b1, $this->supervisor);
        expect($count->count_number)->toBe("CNT-{$fy->serial_prefix}-00001", 'the CNT carries the active FY prefix');

        // Terminal-ise the standing count (the open-count guard would
        // otherwise refuse BEFORE the FY check fires).
        $this->counts->cancel($count->fresh(), $this->supervisor, 'p7 fy fixture');

        FiscalYear::whereKey($fy->id)->update(['is_closed' => true]);

        try {
            $this->counts->initiate($this->supervisor->fresh(), $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);
            $this->fail('a closed FY must refuse the count');
        } catch (ValidationException $e) {
            expect($e->errors()['fiscal_year'][0])->toContain('closed fiscal year');
        }
    });
});

/*
|--------------------------------------------------------------------------
| 10. Performance — docs/06
|--------------------------------------------------------------------------
*/

describe('performance — docs/06 targets', function () {
    it('the 1,000-garment snapshot+freeze completes within the recorded budget; the scan lookup stays under 200ms', function () {
        $product = Product::factory()->create();
        $now = now();

        $garmentRows = [];
        $projectionRows = [];

        foreach (range(1, 1000) as $i) {
            $garmentRows[] = [
                'internal_id' => (string) Str::uuid(),
                'barcode' => 'NND-P7-'.str_pad((string) $i, 6, '0', STR_PAD_LEFT),
                'fiscal_year_id' => FiscalYear::active()->firstOrFail()->id,
                'fiscal_year_serial' => 'P7-'.str_pad((string) $i, 6, '0', STR_PAD_LEFT),
                'product_id' => $product->id,
                'product_size_id' => null,
                'purchase_cost' => 10,
                'current_status' => Garment::STATUS_AVAILABLE,
                'current_branch_id' => $this->b1->id,
                'current_location_id' => $this->b1->stockLocations()->first()?->id,
                'is_clearance' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($garmentRows, 250) as $chunk) {
            DB::table('garments')->insert($chunk);
        }

        foreach (DB::table('garments')->where('fiscal_year_serial', 'like', 'P7-%')->pluck('id') as $id) {
            $projectionRows[] = [
                'garment_id' => $id,
                'current_status' => Garment::STATUS_AVAILABLE,
                'current_branch_id' => $this->b1->id,
                'current_location_id' => $this->b1->stockLocations()->first()?->id,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($projectionRows, 250) as $chunk) {
            DB::table('garment_current_stock')->insert($chunk);
        }

        $start = hrtime(true);
        $count = $this->counts->initiate($this->admin, $this->b1, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH, 'p7 perf fixture');
        $elapsedMs = (hrtime(true) - $start) / 1e6;

        expect($count->expected_count)->toBe(1000)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_FREEZE)->where('reference_id', $count->id)->count())->toBe(1000)
            ->and($elapsedMs)->toBeLessThan(P7_FREEZE_CEILING_MS, "the 1,000-garment snapshot+freeze took {$elapsedMs}ms — the docs/06 recorded budget");

        // The scan lookup (the sheet's recordFinding path) under the 200ms budget.
        $firstLineGarment = Garment::where('fiscal_year_serial', 'like', 'P7-%')->orderBy('id')->firstOrFail();

        auth()->login(salesperson($this->b1));
        $start = hrtime(true);
        $this->counts->recordFinding($count->fresh(), $firstLineGarment->barcode, salesperson($this->b1));
        $scanMs = (hrtime(true) - $start) / 1e6;
        auth()->logout();

        expect($scanMs)->toBeLessThan(P7_SCAN_BUDGET_MS, "the scan lookup took {$scanMs}ms — docs/06 budget 200ms");

        // Terminal-ise the standing count — the one-open-count guard would
        // otherwise block the sibling bounded-queries test.
        auth()->login($this->admin);
        $this->counts->cancel($count->fresh(), $this->admin, 'p7 perf fixture closed');
        auth()->logout();
    });

    it('renders the count list and the sheet with a bounded query count — no N+1 — and the binding indexes are present', function () {
        p7Garment($this->b1);

        foreach (range(1, 10) as $i) {
            $c = p7Count($this->b1, $this->supervisor, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE);
            $this->counts->cancel($c->fresh(), $this->supervisor, 'p7 list fixture');
        }

        $sheet = StockCount::orderByDesc('id')->firstOrFail();

        auth()->login($this->supervisor);

        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });

        $this->get(route('stock-counts.index'))->assertStatus(200);
        $listQueries = count($queries);

        $queries = [];
        $this->get(route('stock-counts.show', $sheet))->assertStatus(200);
        $sheetQueries = count($queries);

        auth()->logout();

        expect($listQueries)->toBeLessThan(40, "the count list ran {$listQueries} queries — eager loading missing")
            ->and($sheetQueries)->toBeLessThan(40, "the sheet ran {$sheetQueries} queries — eager loading missing");

        $indexes = collect(DB::select("select indexname from pg_indexes where schemaname = 'public'"))->pluck('indexname')->all();

        foreach (['idx_stock_counts_branch_status', 'idx_stock_counts_status_submitted', 'idx_stock_count_lines_garment', 'uq_stock_count_lines_count_garment', 'idx_stock_adjustments_garment', 'idx_stock_adjustments_status', 'uq_stock_adjustments_one_pending_report'] as $index) {
            expect(in_array($index, $indexes, true))->toBeTrue("the binding index {$index} is missing");
        }
    });
});

/*
|--------------------------------------------------------------------------
| 11. Contention suite consolidation
|--------------------------------------------------------------------------
*/

describe('contention suite consolidation', function () {
    it('the named Phase 7 contention suites are registered — the roadmap exit-criteria tests cannot be silently deleted', function () {
        foreach ([
            'tests/Concurrency/StockCountFreezeConcurrencyTest.php',
            'tests/Concurrency/StockCountScanConcurrencyTest.php',
            'tests/Concurrency/StockAdjustmentConcurrencyTest.php',
            'tests/Concurrency/RecoveryReportConcurrencyTest.php',
            'tests/Concurrency/Phase7CrossModuleContentionTest.php',
        ] as $file) {
            expect(file_exists(base_path($file)))->toBeTrue("the contention suite {$file} is missing");

            $source = file_get_contents(base_path($file));

            expect(str_contains($source, 'pgsql_alt'))->toBeTrue("{$file} must use the real two-connection harness")
                ->and(str_contains($source, '55P03'))->toBeTrue("{$file} must prove the lock-held serialization");
        }

        // The exactly-one-winner proofs, by name.
        expect(file_get_contents(base_path('tests/Concurrency/StockCountFreezeConcurrencyTest.php')))->toContain('exactly one count')
            ->and(file_get_contents(base_path('tests/Concurrency/StockAdjustmentConcurrencyTest.php')))->toContain('exactly one decision');
    });
});

/*
|--------------------------------------------------------------------------
| 12. Documentation closure
|--------------------------------------------------------------------------
*/

describe('documentation closure — ADR cross-refs + the re-deferred anchors', function () {
    it('ADR-031..035 are cited from the Phase 7 code that implements them; the bulk-clearance anchor restated where it was parked', function () {
        $countService = file_get_contents(base_path('app/Modules/StockCount/Services/StockCountService.php'));
        $adjustmentService = file_get_contents(base_path('app/Modules/StockCount/Services/StockAdjustmentService.php'));
        $recoveryService = file_get_contents(base_path('app/Modules/StockCount/Services/GarmentRecoveryService.php'));
        $misplacedService = file_get_contents(base_path('app/Modules/StockCount/Services/MisplacedGarmentService.php'));
        $discrepancyService = file_get_contents(base_path('app/Modules/Transfers/Services/TransferDiscrepancyService.php'));
        $projectionService = file_get_contents(base_path('app/Modules/Inventory/Services/StockProjectionService.php'));
        $movementService = file_get_contents(base_path('app/Modules/Inventory/Services/InventoryMovementService.php'));

        expect($countService)->toContain('ADR-031')
            ->and($countService)->toContain('ADR-032')
            ->and($adjustmentService)->toContain('ADR-032')
            ->and($recoveryService)->toContain('ADR-033')
            ->and($misplacedService)->toContain('ADR-033')
            ->and($discrepancyService)->toContain('ADR-034')
            ->and($projectionService)->toContain('ADR-035')
            ->and($movementService)->toContain('ADR-020')
            ->and($countService)->toContain('ADR-021');

        // The re-deferred bulk-clearance anchor: parked in the movement
        // service (the decision-17 paper trail) with the Phase 9/10 pointer.
        expect($movementService)->toContain('Phase 9/10')
            ->and($movementService)->toContain('clearance_mark');

        // The ADR summary carries the five Phase 7 rows.
        $adrs = file_get_contents(base_path('docs/10-architecture-decisions.md'));

        foreach (['ADR-031', 'ADR-032', 'ADR-033', 'ADR-034', 'ADR-035'] as $adr) {
            expect($adrs)->toContain("| {$adr} |");
        }
    });
});
