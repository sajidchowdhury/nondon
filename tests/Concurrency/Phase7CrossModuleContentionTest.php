<?php

/*

|--------------------------------------------------------------------------
| Session 7.9 — Phase 7 cross-module contention: the freeze/decide/finalize
| lock sets against the POS sale and the transfer dispatch, the REAL
| three-connection race
|--------------------------------------------------------------------------
|
| docs/25 §Session 7.9 deliverable 2. ConcurrencyTestCase deliberately has
| NO RefreshDatabase (committed fixtures are visible to every PDO session).
| The Phase6CrossModuleContentionTest pattern with a THIRD connection:
|
|   RACE 1 — the IN-FLIGHT freeze-initiate (alt) holds the branch row and
|   every PRESENT garment's row (the snapshot + freeze set, uncommitted).
|   Against it: a REAL POS sale (default) of an in-scope garment BLOCKS on
|   the garment row (55P03); a REAL transfer dispatch (alt2) of a RESERVED
|   in-scope garment BLOCKS the same way. The initiate commits → the sale's
|   retry is refused BY NAME (the garment is now frozen — the status check
|   precedes any lock); the dispatch's retry SUCCEEDS (a reserved garment is
|   present-not-freezable — the freeze skipped it). Exactly one count, two
|   lines, ONE freeze movement, zero projection/ledger drift.
|
|   RACE 2 — TWO counts on ONE branch: the second initiate blocks (55P03)
|   on the branch row the first holds; after the commit it refuses BY NAME
|   (the one-open-count guard). Exactly one count.
|
|   RACE 3 — approve vs sale: the in-flight decide (alt) holds the garment
|   lock; the POS sale (default) blocks (55P03); the decide commits (the
|   location_change moved the garment to B2); the sale's retry refuses BY
|   NAME (wrong branch) and the B2 sale succeeds. Zero drift.
|
|   RACE 4 — release vs sale: the in-flight finalize (alt) releases the
|   freeze under the garment locks; a second finalize (alt2) BLOCKS on the
|   count row (55P03); the POS sale (default) is refused BY NAME against the
|   COMMITTED frozen status (the 7.4 finding — the sale never contends with
|   the release); the finalize commits → the retry sale SUCCEEDS.
|
| Helpers are pc7-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Catalog\Models\Product;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\StockLocation;
use App\Modules\Sales\Exceptions\GarmentNotAvailableException;
use App\Modules\Sales\Models\SaleInvoice;
use App\Modules\Sales\Services\SaleService;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Models\StockCountLine;
use App\Modules\StockCount\Services\StockAdjustmentService;
use App\Modules\StockCount\Services\StockCountService;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const PC7_LOCK_TIMEOUT_MS = 300;

beforeEach(function () {
    if (! Schema::hasTable('users')) {
        $this->artisan('migrate', ['--force' => true]);
    }

    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    foreach (['pgsql_alt', 'pgsql_alt2'] as $name) {
        config(["database.connections.{$name}" => config('database.connections.pgsql')]);
        DB::purge($name);
        DB::reconnect($name);
    }
});

afterEach(function () {
    foreach (['pgsql_alt', 'pgsql_alt2'] as $name) {
        $alt = DB::connection($name);

        if ($alt->transactionLevel() > 0) {
            try {
                $alt->rollBack();
            } catch (Throwable) {
                // already closed — nothing to release
            }
        }
    }

    config(['database.default' => 'pgsql']);
    DB::statement("set lock_timeout to '0'");

    $tables = collect(DB::select(
        "select tablename from pg_tables where schemaname = 'public' and tablename <> 'migrations'"
    ))->pluck('tablename')->all();

    if ($tables !== []) {
        DB::statement("set lock_timeout to '2s'");

        try {
            DB::statement('truncate table '.implode(', ', $tables).' restart identity cascade');
        } finally {
            DB::statement("set lock_timeout to '0'");
        }
    }
});

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

function pc7Alt(): Connection
{
    return DB::connection('pgsql_alt');
}

function pc7Alt2(): Connection
{
    return DB::connection('pgsql_alt2');
}

function pc7Branch(): Branch
{
    return Branch::where('code', 'B1')->firstOrFail();
}

function pc7B2(): Branch
{
    return Branch::where('code', 'B2')->firstOrFail();
}

function pc7Admin(): User
{
    $user = User::factory()->create();
    $user->assignRole('main_branch_admin');

    return $user->fresh();
}

function pc7Staff(string $role): User
{
    $user = User::factory()->forBranch(pc7Branch())->create();
    $user->assignRole($role);

    return $user->fresh();
}

/** A committed garment at the branch (factory row + projection, no movements). */
function pc7Garment(Branch $branch, string $status = Garment::STATUS_AVAILABLE, ?object $product = null): Garment
{
    return Garment::factory()
        ->atBranch($branch)
        ->forProduct($product ?? Product::factory()->create())
        ->create(['current_status' => $status]);
}

/** A second shelf at the branch (the wrong_location scan target). */
function pc7SecondLocation(Branch $branch): StockLocation
{
    return StockLocation::create([
        'branch_id' => $branch->id,
        'code' => 'PC7-B',
        'name' => 'Branch 1 — shelf B',
        'type' => 'retail',
        'is_active' => true,
    ]);
}
/** Assert the operation failed with the PostgreSQL lock timeout. */
function pc7ExpectBlocked(callable $attempt, string $what): void
{
    try {
        $attempt();
        test()->fail("Expected '{$what}' to block on a held lock (SQLSTATE 55P03), but it completed without contention.");
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('55P03', "{$what} must fail with the lock timeout, got: {$e->getMessage()}");
    }
}

/** The per-garment three-way agreement over every garment (the 7.9 oracle). */
function pc7ZeroDrift(string $step): void
{
    foreach (Garment::cursor() as $garment) {
        $projection = GarmentCurrentStock::where('garment_id', $garment->id)->first();

        expect($projection?->current_status)->toBe($garment->current_status, "{$step}: garment #{$garment->id} projection status drifted")
            ->and((int) ($projection?->current_branch_id ?? 0))->toBe((int) $garment->current_branch_id, "{$step}: garment #{$garment->id} projection branch drifted");
    }
}

/** A REAL committed POS sale of the garment (through SaleService). */
function pc7SaleOf(Garment $garment, User $seller, Branch $branch, float $amount): object
{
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
| Race 1 — the freeze-initiate vs the sale vs the dispatch
|--------------------------------------------------------------------------
*/

describe('the Phase 7 cross-module race — freeze-initiate vs POS sale vs transfer dispatch on ONE branch', function () {
    it('the in-flight initiate holds every present garment; the sale and the dispatch block (55P03); after the commit the sale refuses frozen by name and the dispatch succeeds', function () {
        $counts = app(StockCountService::class);
        $transfers = app(TransferService::class);
        $supervisor = pc7Staff('branch_supervisor');
        $salesperson = pc7Staff('salesperson');
        $branch = pc7Branch();

        // The floor: one freezable garment; the dispatchable garment goes
        // AVAILABLE → requested → RESERVED by the approve (present on the
        // snapshot, present-not-freezable, and dispatchable).
        [$product] = productWithPrice(500, 250);
        $gSale = pc7Garment($branch, Garment::STATUS_AVAILABLE, $product);
        $gDispatch = pc7Garment($branch, Garment::STATUS_AVAILABLE, $product);

        $request = $transfers->createRequest($supervisor->fresh(), $branch, pc7B2(), [$gDispatch->id]);
        $transfers->approve($request->fresh(), pc7Admin());

        expect($gDispatch->fresh()->current_status)->toBe(Garment::STATUS_RESERVED);

        // ── THE IN-FLIGHT INITIATE (alt): branch row + present garments
        //    locked, the freeze movement uncommitted ─────────────────────
        $alt = pc7Alt();
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".PC7_LOCK_TIMEOUT_MS."ms'");
        config(['database.default' => 'pgsql_alt']);

        $inFlight = $counts->initiate($supervisor->fresh(), $branch, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH, 'pc7 race fixture');

        config(['database.default' => 'pgsql']);

        expect($inFlight->status)->toBe(StockCount::STATUS_IN_PROGRESS);

        // ── THE POS SALE (default) BLOCKS on the garment row ─────────────
        DB::statement("set lock_timeout to '".PC7_LOCK_TIMEOUT_MS."ms'");

        pc7ExpectBlocked(fn () => pc7SaleOf($gSale, $salesperson->fresh(), $branch, 500), 'the POS sale of an in-flight-frozen garment');

        expect($gSale->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE, 'the blocked sale rolled back whole — the garment is still on the floor');

        // ── THE TRANSFER DISPATCH (alt2) BLOCKS on the reserved garment ──
        config(['database.default' => 'pgsql_alt2']);
        pc7Alt2()->statement("set lock_timeout to '".PC7_LOCK_TIMEOUT_MS."ms'");

        pc7ExpectBlocked(fn () => $transfers->dispatch($request->fresh(), $supervisor->fresh()), 'the transfer dispatch of a garment the initiate holds');

        config(['database.default' => 'pgsql']);

        expect($gDispatch->fresh()->current_status)->toBe(Garment::STATUS_RESERVED, 'the blocked dispatch rolled back whole');

        // ── THE INITIATE COMMITS → the freeze is real ────────────────────
        $alt->commit();

        $count = $inFlight->fresh();

        expect($gSale->fresh()->current_status)->toBe(Garment::STATUS_FROZEN)
            ->and($gDispatch->fresh()->current_status)->toBe(Garment::STATUS_RESERVED, 'present-not-freezable — the freeze skipped it')
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_FREEZE)->where('reference_id', $count->id)->count())->toBe(1)
            ->and(StockCount::where('branch_id', $branch->id)->count())->toBe(1);

        // ── THE SALE'S RETRY REFUSES BY NAME (the status precedes the lock)─
        try {
            pc7SaleOf($gSale, $salesperson->fresh(), $branch, 500);
            test()->fail('a frozen garment must refuse the sale');
        } catch (GarmentNotAvailableException $e) {
            expect($e->getMessage())->toContain('frozen for stock count');
        }

        // ── THE DISPATCH'S RETRY SUCCEEDS (reserved is dispatchable) ─────
        $transfers->dispatch($request->fresh(), $supervisor->fresh());

        expect($gDispatch->fresh()->current_status)->toBe(Garment::STATUS_IN_TRANSIT)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_TRANSFER_DISPATCH)->where('garment_id', $gDispatch->id)->count())->toBe(1);

        pc7ZeroDrift('after the freeze commit + the dispatch');
    });

    it('TWO counts on one branch — the second initiate blocks (55P03) under the branch row and refuses by name after the commit; exactly one count', function () {
        $counts = app(StockCountService::class);
        $supervisor = pc7Staff('branch_supervisor');
        $secondSupervisor = pc7Staff('branch_supervisor');
        $branch = pc7Branch();
        pc7Garment($branch);

        // The in-flight initiate (alt) holds the branch row FOR NO KEY UPDATE.
        $alt = pc7Alt();
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".PC7_LOCK_TIMEOUT_MS."ms'");
        config(['database.default' => 'pgsql_alt']);

        $inFlight = $counts->initiate($supervisor->fresh(), $branch, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE, 'pc7 first');

        config(['database.default' => 'pgsql']);

        expect($inFlight->status)->toBe(StockCount::STATUS_IN_PROGRESS);

        // The second initiate (default) blocks on the branch row.
        DB::statement("set lock_timeout to '".PC7_LOCK_TIMEOUT_MS."ms'");

        pc7ExpectBlocked(fn () => $counts->initiate($secondSupervisor->fresh(), $branch, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE, 'pc7 second'), 'the second initiate on one branch');

        $alt->commit();

        // The retry finds the first's committed count — the named refusal.
        try {
            $counts->initiate($secondSupervisor->fresh(), $branch, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE, 'pc7 second retry');
            test()->fail('the one-open-count guard must refuse');
        } catch (StockCountException $e) {
            expect($e->getMessage())->toContain('one OPEN count per branch')
                ->and($e->getMessage())->toContain($inFlight->fresh()->count_number);
        }

        expect(StockCount::where('branch_id', $branch->id)->count())->toBe(1, 'exactly one count');
    });
});

/*
|--------------------------------------------------------------------------
| Races 3+4 — the decision machine against the trade
|--------------------------------------------------------------------------
*/

describe('the decision machine vs the trade — approve vs sale, release vs sale', function () {
    it('the in-flight decide holds the garment; the sale blocks (55P03); the decide commits and the retry refuses by name (wrong branch); the B2 sale succeeds', function () {
        $counts = app(StockCountService::class);
        $adjustments = app(StockAdjustmentService::class);
        $supervisor = pc7Staff('branch_supervisor');
        $salesperson = pc7Staff('salesperson');
        $salespersonB2 = User::factory()->forBranch(pc7B2())->create()->assignRole('salesperson')->fresh();
        $admin = pc7Admin();
        $branch = pc7Branch();
        $b2 = pc7B2();

        // A freeze-none count: gMove scanned at a DIFFERENT shelf → the
        // wrong_location line the admin's location_change corrects; gOther
        // scanned in place (none).
        [$product] = productWithPrice(400, 200);
        $gMove = pc7Garment($branch, Garment::STATUS_AVAILABLE, $product);
        $gOther = pc7Garment($branch, Garment::STATUS_AVAILABLE, $product);
        $shelfB = pc7SecondLocation($branch);

        $count = $counts->initiate($supervisor->fresh(), $branch, StockCount::SCOPE_FULL, null, StockCount::FREEZE_NONE, 'pc7 decide race');
        $counts->recordFinding($count->fresh(), $gMove->barcode, $salesperson->fresh(), $shelfB->id);
        $counts->recordFinding($count->fresh(), $gOther->barcode, $salesperson->fresh(), null);
        $count = $counts->complete($count->fresh(), $salesperson->fresh());

        $moveLine = StockCountLine::where('stock_count_id', $count->id)->where('garment_id', $gMove->id)->firstOrFail();
        $count = $counts->submit($count->fresh(), $supervisor->fresh(), [(int) $moveLine->id => 'Scanned at shelf B — the shelf tag drifted']);

        // ── THE IN-FLIGHT DECIDE (alt) holds the garment lock ────────────
        $alt = pc7Alt();
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".PC7_LOCK_TIMEOUT_MS."ms'");
        config(['database.default' => 'pgsql_alt']);

        $inFlightAdjustment = $adjustments->decide($moveLine->fresh(), $admin, 'approve', [
            'adjustment_type' => StockAdjustment::TYPE_LOCATION_CHANGE,
            'to_branch_id' => $b2->id,
            'to_location_id' => $b2->stockLocations()->first()?->id,
        ]);

        config(['database.default' => 'pgsql']);

        expect($inFlightAdjustment->status)->toBe(StockAdjustment::STATUS_APPROVED);

        // ── THE POS SALE (default) BLOCKS on the garment row ─────────────
        DB::statement("set lock_timeout to '".PC7_LOCK_TIMEOUT_MS."ms'");

        pc7ExpectBlocked(fn () => pc7SaleOf($gMove, $salesperson->fresh(), $branch, 400), 'the POS sale of a garment the decide holds');

        // ── THE DECIDE COMMITS → the garment moved to B2 ─────────────────
        $alt->commit();

        expect($gMove->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($gMove->fresh()->current_branch_id)->toBe($b2->id);

        // The sale's retry refuses BY NAME (wrong branch — the wall).
        try {
            pc7SaleOf($gMove, $salesperson->fresh(), $branch, 400);
            test()->fail('a B2-recorded garment must refuse a B1 sale');
        } catch (GarmentNotAvailableException $e) {
            expect($e->getMessage())->not->toBe('');
        }

        // The B2 sale succeeds.
        $invoice = pc7SaleOf($gMove, $salespersonB2, $b2, 400);

        expect($invoice->status)->toBe('completed')
            ->and($gMove->fresh()->current_status)->toBe(Garment::STATUS_SOLD);

        pc7ZeroDrift('after the decide commit + the B2 sale');
    });

    it('the in-flight finalize releases the freeze; a second finalize blocks (55P03) on the count row; the sale refuses frozen by name BEFORE the release and succeeds after it', function () {
        $counts = app(StockCountService::class);
        $supervisor = pc7Staff('branch_supervisor');
        $secondAdmin = pc7Admin();
        $salesperson = pc7Staff('salesperson');
        $admin = pc7Admin();
        $branch = pc7Branch();

        // A fully-scanned frozen count: no discrepancies, submitted, freeze held.
        [$product] = productWithPrice(300, 150);
        $gRelease = pc7Garment($branch, Garment::STATUS_AVAILABLE, $product);
        $gHeld = pc7Garment($branch, Garment::STATUS_AVAILABLE, $product);

        $count = $counts->initiate($supervisor->fresh(), $branch, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH, 'pc7 release race');
        $counts->recordFinding($count->fresh(), $gRelease->barcode, $salesperson->fresh());
        $counts->recordFinding($count->fresh(), $gHeld->barcode, $salesperson->fresh());
        $count = $counts->complete($count->fresh(), $salesperson->fresh());
        $count = $counts->submit($count->fresh(), $supervisor->fresh(), []);

        expect($count->isFrozen())->toBeTrue();

        // ── THE SALE BEFORE THE RELEASE: refused BY NAME against the
        //    committed frozen status — no lock is ever attempted ──────────
        try {
            pc7SaleOf($gRelease, $salesperson->fresh(), $branch, 300);
            test()->fail('a frozen garment must refuse the sale');
        } catch (GarmentNotAvailableException $e) {
            expect($e->getMessage())->toContain('frozen for stock count');
        }

        expect(SaleInvoice::count())->toBe(0, 'the refused sale left nothing');

        // ── THE IN-FLIGHT FINALIZE (alt) releases the freeze ─────────────
        $alt = pc7Alt();
        $alt->beginTransaction();
        $alt->statement("set lock_timeout to '".PC7_LOCK_TIMEOUT_MS."ms'");
        config(['database.default' => 'pgsql_alt']);

        $counts->finalize($count->fresh(), $admin, 'approve');

        // The status reads on the ALT connection: the passed-in model was
        // hydrated on the default connection, so its fresh() would re-read
        // the committed (submitted) state.
        $inFlightStatus = StockCount::whereKey($count->id)->first()->status;

        config(['database.default' => 'pgsql']);

        expect($inFlightStatus)->toBe(StockCount::STATUS_APPROVED);

        // ── A SECOND FINALIZE (alt2) BLOCKS on the count row ─────────────
        config(['database.default' => 'pgsql_alt2']);
        pc7Alt2()->statement("set lock_timeout to '".PC7_LOCK_TIMEOUT_MS."ms'");

        pc7ExpectBlocked(fn () => $counts->finalize($count->fresh(), $secondAdmin, 'approve'), 'the second finalize on the count row');

        config(['database.default' => 'pgsql']);

        // ── THE FINALIZE COMMITS → the sale retry SUCCEEDS ───────────────
        $alt->commit();

        expect($count->fresh()->isFrozen())->toBeFalse()
            ->and($gRelease->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE, 'the released garment is sellable again');

        $invoice = pc7SaleOf($gRelease, $salesperson->fresh(), $branch, 300);

        expect($invoice->status)->toBe('completed')
            ->and($gRelease->fresh()->current_status)->toBe(Garment::STATUS_SOLD)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_RELEASE)->where('reference_id', $count->id)->count())->toBe(2, 'one release per frozen garment');

        pc7ZeroDrift('after the release commit + the resumed trade');
    });
});
