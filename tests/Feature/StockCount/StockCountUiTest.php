<?php

/*
|--------------------------------------------------------------------------
| Session 7.8 — Stock Control UI: matrices, flows, hygiene
|--------------------------------------------------------------------------
|
| docs/25 §Session 7.8 acceptance criteria:
|
|  1. Every surface live, routed, policy-gated (the five-role matrices per
|     §3.5 — 200/403 per route, the branch/channel walls on the documents).
|  2. Every service rule surfaced honestly — the one-open-count refusal
|     VERBATIM, the mandatory reasons, the missing-count warning, the
|     identity-not-authority copy, the release status, the frozen refusal
|     rendered on the transfer-create form (deliverable 7 — the POS has
|     it; the transfer surface gains it).
|  3. Kit + hygiene: kit resolution, balanced directives, no off-brand
|     colors / native onclick / wire:confirm, every stock-control view
|     compiled + linted (the 6.7 guard), the sensitive-data sweep (no
|     purchase cost on any count screen; the garment page hides the cost
|     from non-admins), the nav gating per role.
|
| Zero business logic in the components — every flow walks the 7.2-7.6
| services; the refusals render verbatim from the typed shape.
|
| Helpers are scu-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\StockCount\Http\Livewire\GarmentStockActions;
use App\Modules\StockCount\Http\Livewire\StockApprovalQueue;
use App\Modules\StockCount\Http\Livewire\StockCountInitiate;
use App\Modules\StockCount\Http\Livewire\StockCountList;
use App\Modules\StockCount\Http\Livewire\StockCountReview;
use App\Modules\StockCount\Http\Livewire\StockCountSheet;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Models\StockCountLine;
use App\Modules\StockCount\Services\GarmentRecoveryService;
use App\Modules\StockCount\Services\MisplacedGarmentService;
use App\Modules\StockCount\Services\StockCountService;
use App\Modules\Transfers\Http\Livewire\Transfers\TransferCreate;
use App\Modules\Transfers\Http\Livewire\Transfers\TransferDiscrepancyQueue;
use App\Modules\Transfers\Models\TransferDiscrepancy;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\Compilers\BladeCompiler;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    Storage::fake('local');

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->channel = Branch::where('is_online_channel', true)->first();
    $this->service = app(StockCountService::class);
});

/*
|--------------------------------------------------------------------------
| Fixtures (scu-prefixed — Pest file-scope functions are global)
|--------------------------------------------------------------------------
*/

/** Hit a route as an actor; log out afterwards. */
function scuStatus(callable $actorFactory, string $route, array $params = []): int
{
    auth()->login($actorFactory());
    $status = test()->get(route($route, $params))->status();
    auth()->logout();

    return $status;
}

/** A garment in the given status at the branch (the 7.2 fixture shape). */
function scuGarment(Branch $branch, string $status = Garment::STATUS_AVAILABLE, ?object $product = null): Garment
{
    return Garment::factory()
        ->atBranch($branch)
        ->forProduct($product ?? Product::factory()->create())
        ->create(['current_status' => $status]);
}

/**
 * A count at the branch with the given scope/freeze, initiated through the
 * real service.
 */
function scuCount(Branch $branch, object $actor, array $garmentStatuses = ['available'], string $scope = StockCount::SCOPE_FULL, string $freeze = StockCount::FREEZE_NONE): StockCount
{
    foreach ($garmentStatuses as $status) {
        scuGarment($branch, $status);
    }

    return app(StockCountService::class)->initiate($actor, $branch, $scope, null, $freeze, 'scu fixture');
}

/** Reasons for every discrepant line of the count (the 7.4 shape). */
function scuReasons(StockCount $count, string $reason = 'Scanned twice, found short — the shelf was recounted'): array
{
    return StockCountLine::where('stock_count_id', $count->id)
        ->get()
        ->filter(fn ($line) => $line->isDiscrepant())
        ->pluck('id')
        ->mapWithKeys(fn ($id) => [(int) $id => $reason])
        ->all();
}

/**
 * The REAL WF-7 shortage: B1 → B2 dispatched and received WITHOUT the
 * garment — `missing` at B2, the shortage discrepancy row `open`.
 *
 * @return array{0: Garment, 1: TransferDiscrepancy}
 */
function scuShortage(): array
{
    $b1 = Branch::where('code', 'B1')->first();
    $b2 = Branch::where('code', 'B2')->first();
    [$product] = productWithPrice(1000, 500);
    $garment = Garment::factory()->atBranch($b1)->forProduct($product)->create();

    $transfers = app(TransferService::class);
    $request = $transfers->createRequest(supervisor($b1), $b1, $b2, [$garment->id]);
    $transfers->approve($request->fresh(), adminUser());
    $transfers->dispatch($request->fresh(), supervisor($b1));
    auth()->login(adminUser());
    $transfers->receive($request->fresh(), adminUser(), [], 'Not found at receiving');

    $discrepancy = TransferDiscrepancy::where('transfer_request_id', $request->id)->firstOrFail();

    return [$garment->fresh(), $discrepancy];
}

/** The stock-control views the structural guard owns (7.8's new surfaces). */
function scuViews(): array
{
    return array_merge(
        glob(resource_path('views/livewire/stock-count/*.blade.php')),
        glob(resource_path('views/livewire/transfers/discrepancies.blade.php')),
    );
}

/*
|--------------------------------------------------------------------------
| 1. The five-role route matrices
|--------------------------------------------------------------------------
*/

describe('the five-role route matrix (docs/25 §3.5)', function () {
    it('COUNT LIST: every count-token holder reads the list — all five roles; the online team sees their (empty) counting sheets', function () {
        $routes = ['stock-counts.index'];
        $allowed = ['salesperson' => fn () => salesperson(test()->b1), 'supervisor' => fn () => supervisor(test()->b1), 'online supervisor' => fn () => onlineSupervisor(), 'admin' => fn () => adminUser(), 'online team' => fn () => onlineTeamMember()];

        foreach ($routes as $route) {
            foreach ($allowed as $role => $factory) {
                expect(scuStatus($factory, $route))->toBe(200, "{$route} as {$role}");
            }
        }
    });

    it('INITIATE: supervisor / online supervisor / admin — salesperson and online team refused (counting staff, not initiators)', function () {
        $route = 'stock-counts.create';

        foreach (['supervisor' => fn () => supervisor(test()->b1), 'online supervisor' => fn () => onlineSupervisor(), 'admin' => fn () => adminUser()] as $role => $factory) {
            expect(scuStatus($factory, $route))->toBe(200, "{$route} as {$role}");
        }

        foreach (['salesperson' => fn () => salesperson(test()->b1), 'online team' => fn () => onlineTeamMember()] as $role => $factory) {
            expect(scuStatus($factory, $route))->toBe(403, "{$route} as {$role}");
        }
    });

    it('APPROVALS: the admin alone — every other role 403', function () {
        expect(scuStatus(fn () => adminUser(), 'stock-counts.approvals'))->toBe(200);

        foreach (['supervisor' => fn () => supervisor(test()->b1), 'online supervisor' => fn () => onlineSupervisor(), 'salesperson' => fn () => salesperson(test()->b1), 'online team' => fn () => onlineTeamMember()] as $role => $factory) {
            expect(scuStatus($factory, 'stock-counts.approvals'))->toBe(403, "approvals as {$role}");
        }
    });

    it('SHEET + REVIEW: the count\'s branch (the supervisor, the branch\'s salesperson, the admin); the wall holds for everyone else', function () {
        $count = scuCount(test()->b1, adminUser());
        $params = ['count' => $count->id];

        expect(scuStatus(fn () => supervisor(test()->b1), 'stock-counts.show', $params))->toBe(200)
            ->and(scuStatus(fn () => salesperson(test()->b1), 'stock-counts.show', $params))->toBe(200, 'the branch\'s counting staff')
            ->and(scuStatus(fn () => adminUser(), 'stock-counts.show', $params))->toBe(200)
            ->and(scuStatus(fn () => supervisor(test()->b2), 'stock-counts.show', $params))->toBe(403, "another branch's supervisor")
            ->and(scuStatus(fn () => onlineSupervisor(), 'stock-counts.show', $params))->toBe(403, 'the online supervisor at a branch count');

        expect(scuStatus(fn () => supervisor(test()->b1), 'stock-counts.review', $params))->toBe(200)
            ->and(scuStatus(fn () => supervisor(test()->b2), 'stock-counts.review', $params))->toBe(403)
            ->and(scuStatus(fn () => salesperson(test()->b1), 'stock-counts.review', $params))->toBe(200, 'read-only for the counting staff');
    });

    it('TRANSFER DISCREPANCIES: supervisor / online supervisor / admin (investigate-or-resolve implies view); salesperson + online team 403', function () {
        expect(scuStatus(fn () => supervisor(test()->b1), 'transfers.discrepancies.index'))->toBe(200)
            ->and(scuStatus(fn () => onlineSupervisor(), 'transfers.discrepancies.index'))->toBe(200)
            ->and(scuStatus(fn () => adminUser(), 'transfers.discrepancies.index'))->toBe(200)
            ->and(scuStatus(fn () => salesperson(test()->b1), 'transfers.discrepancies.index'))->toBe(403)
            ->and(scuStatus(fn () => onlineTeamMember(), 'transfers.discrepancies.index'))->toBe(403);
    });

    it('CHANNEL WALL: the online supervisor reads the channel\'s count, never a branch\'s', function () {
        $channelCount = scuCount(test()->channel, onlineSupervisor());

        expect(scuStatus(fn () => onlineSupervisor(), 'stock-counts.show', ['count' => $channelCount->id]))->toBe(200)
            ->and(scuStatus(fn () => supervisor(test()->b1), 'stock-counts.show', ['count' => $channelCount->id]))->toBe(403, 'a branch supervisor at the channel');
    });
});

/*
|--------------------------------------------------------------------------
| 2. The count list — ADR-018 pin + read scoping
|--------------------------------------------------------------------------
*/

describe('the count list — ADR-018 + the read scope', function () {
    it('scopes by branch for the supervisor, everything for the admin, own counting sheets for the salesperson', function () {
        scuCount(test()->b1, supervisor(test()->b1));
        scuCount(test()->b2, supervisor(test()->b2));

        auth()->login(supervisor(test()->b1));

        Livewire::test(StockCountList::class)
            ->assertViewHas('counts', fn ($page) => $page->total() === 1)
            ->assertViewHas('dateFilterLocked', true);

        auth()->login(supervisor(test()->b2));

        Livewire::test(StockCountList::class)
            ->assertViewHas('counts', fn ($page) => $page->total() === 1);

        auth()->login(adminUser());

        Livewire::test(StockCountList::class)
            ->assertViewHas('counts', fn ($page) => $page->total() === 2)
            ->assertViewHas('dateFilterLocked', false);

        auth()->login(salesperson(test()->b1));

        // A salesperson sees the sheets THEY count on (none yet).
        Livewire::test(StockCountList::class)
            ->assertViewHas('counts', fn ($page) => $page->total() === 0);
    });

    it('pins non-admins to TODAY server-side — a crafted range is ignored (the 6.7 pattern)', function () {
        $count = scuCount(test()->b1, supervisor(test()->b1));
        StockCount::whereKey($count->id)->update(['created_at' => now()->subDay()]);

        auth()->login(supervisor(test()->b1));

        Livewire::test(StockCountList::class)
            ->set('dateFrom', '2020-01-01')
            ->set('dateTo', '2030-01-01')
            ->assertViewHas('counts', fn ($page) => $page->total() === 0, 'yesterday is outside the today pin');

        auth()->login(adminUser());

        Livewire::test(StockCountList::class)
            ->set('dateFrom', now()->subDay()->toDateString())
            ->set('dateTo', now()->toDateString())
            ->assertViewHas('counts', fn ($page) => $page->total() === 1, 'the admin reads any range');
    });
});

/*
|--------------------------------------------------------------------------
| 3. The initiate form — deliverable 1
|--------------------------------------------------------------------------
*/

describe('the initiate form — the snapshot, the freeze choice, the open-count refusal', function () {
    it('initiates a full frozen count through the form and redirects to the sheet', function () {
        scuGarment($this->b1);
        scuGarment($this->b1);
        auth()->login(supervisor($this->b1)->fresh());

        Livewire::test(StockCountInitiate::class)
            ->set('freezeType', StockCount::FREEZE_FULL_BRANCH)
            // No apostrophe in the needle — Blade escapes it (assertSee with
            // escape=false searches the raw string, the render carries &#039;).
            ->assertSee('sellable stock cannot be sold while frozen', false)
            ->call('initiate')
            ->assertRedirect(route('stock-counts.show', StockCount::first()));

        $count = StockCount::first();

        expect($count->scope_type)->toBe(StockCount::SCOPE_FULL)
            ->and($count->freeze_type)->toBe(StockCount::FREEZE_FULL_BRANCH)
            ->and($count->status)->toBe(StockCount::STATUS_IN_PROGRESS)
            ->and($count->expected_count)->toBe(2);
    });

    it('initiates a selective count from the pickers (products + scanned garments)', function () {
        $product = Product::factory()->create();
        $inScope = scuGarment($this->b1, Garment::STATUS_AVAILABLE, $product);
        scuGarment($this->b1);
        auth()->login(supervisor($this->b1)->fresh());

        Livewire::test(StockCountInitiate::class)
            ->set('scopeType', StockCount::SCOPE_SELECTIVE)
            ->set('selectedProducts', [$product->id])
            ->set('garmentScan', $inScope->barcode)
            ->call('addGarment')
            ->assertSet('selectedGarments', [$inScope->id])
            ->set('freezeType', StockCount::FREEZE_SELECTIVE)
            ->call('initiate')
            ->assertRedirect();

        $count = StockCount::first();

        expect($count->scope_type)->toBe(StockCount::SCOPE_SELECTIVE)
            ->and($count->freeze_type)->toBe(StockCount::FREEZE_SELECTIVE)
            ->and($count->scope_filter)->toHaveKey('products', [$product->id])
            ->and($count->scope_filter)->toHaveKey('garment_ids', [$inScope->id])
            ->and($count->expected_count)->toBe(1, 'the product match and the named garment are the SAME garment — the union dedupes');
    });

    it('renders the one-open-count refusal VERBATIM and never creates a second count', function () {
        scuGarment($this->b1);
        $first = scuCount($this->b1, supervisor($this->b1), [], StockCount::SCOPE_FULL, StockCount::FREEZE_NONE);
        auth()->login(supervisor($this->b1)->fresh());

        Livewire::test(StockCountInitiate::class)
            ->set('freezeType', StockCount::FREEZE_FULL_BRANCH)
            ->call('initiate')
            ->assertSet('errorMessage', fn ($m) => $m !== null && str_contains($m, 'one OPEN count per branch'))
            ->assertSee('one OPEN count per branch', false)
            ->assertSee($first->count_number, false);

        expect(StockCount::count())->toBe(1);
    });
});

/*
|--------------------------------------------------------------------------
| 4. The count sheet — deliverable 2
|--------------------------------------------------------------------------
*/

describe('the count sheet — the scan box, the lines, the progress, the complete', function () {
    it('records a finding through the scan box, clears the input, shows the live line', function () {
        $garment = scuGarment($this->b1);
        $count = scuCount($this->b1, supervisor($this->b1), []);
        auth()->login(supervisor($this->b1)->fresh());

        Livewire::test(StockCountSheet::class, ['count' => $count])
            ->assertSet('scanInput', '')
            ->set('scanInput', $garment->barcode)
            ->call('scan')
            ->assertSet('scanInput', '', 'the box clears for the next garment')
            ->assertViewHas('foundCount', 1);

        expect(StockCountLine::where('stock_count_id', $count->id)->where('garment_id', $garment->id)->where('was_found', true)->count())->toBe(1);
    });

    it('renders the service\'s garment-not-found refusal verbatim', function () {
        $count = scuCount($this->b1, supervisor($this->b1), ['available'], StockCount::SCOPE_FULL, StockCount::FREEZE_NONE);
        auth()->login(supervisor($this->b1)->fresh());

        Livewire::test(StockCountSheet::class, ['count' => $count])
            ->set('scanInput', 'NOPE-0000')
            ->call('scan')
            ->assertSet('errorMessage', fn ($m) => $m !== null && str_contains($m, 'No garment matches'))
            ->assertSee('No garment matches', false);
    });

    it('completes the count and lands on the review; a scan after completion refuses by name', function () {
        $garment = scuGarment($this->b1);
        $count = scuCount($this->b1, supervisor($this->b1), []);
        $service = app(StockCountService::class);
        $supervisor = supervisor($this->b1)->fresh();
        auth()->login($supervisor);

        $component = Livewire::test(StockCountSheet::class, ['count' => $count])
            ->set('scanInput', $garment->barcode)
            ->call('scan')
            ->call('complete')
            ->assertRedirect(route('stock-counts.review', $count->fresh()));

        expect($count->fresh()->status)->toBe(StockCount::STATUS_COUNTED);

        Livewire::test(StockCountSheet::class, ['count' => $count->fresh()])
            ->set('scanInput', $garment->barcode)
            ->call('scan')
            ->assertSet('errorMessage', fn ($m) => $m !== null && str_contains($m, 'requires in_progress'));
    });
});

/*
|--------------------------------------------------------------------------
| 5. The review + submit — deliverable 3
|--------------------------------------------------------------------------
*/

describe('the review + submit — mandatory reasons, the missing warning, the evidence', function () {
    it('shows the missing-count warning naming the garments, refuses an undecided line verbatim, then submits', function () {
        $present = scuGarment($this->b1);
        $absent = scuGarment($this->b1);
        $count = scuCount($this->b1, supervisor($this->b1), []);
        $service = app(StockCountService::class);
        $supervisor = supervisor($this->b1)->fresh();

        $service->recordFinding($count->fresh(), $present->barcode, $supervisor);
        $count = $service->complete($count->fresh(), $supervisor);

        $missingLine = StockCountLine::where('stock_count_id', $count->id)->where('discrepancy_type', 'missing')->firstOrFail();

        auth()->login($supervisor);

        Livewire::test(StockCountReview::class, ['count' => $count])
            ->assertSee('will be marked missing', false)
            ->assertSee($absent->barcode, false)
            ->call('submit')
            ->assertSet('errorMessage', fn ($m) => $m !== null && str_contains($m, 'without a reason'))
            ->assertSee('without a reason', false);

        expect(StockCount::whereKey($count->id)->first()->status)->toBe(StockCount::STATUS_COUNTED);

        Livewire::test(StockCountReview::class, ['count' => $count->fresh()])
            ->set("reasons.{$missingLine->id}", 'The shelf was recounted twice — the garment is gone')
            ->call('submit')
            ->assertRedirect(route('stock-counts.review', $count->fresh()));

        expect($count->fresh()->status)->toBe(StockCount::STATUS_SUBMITTED)
            ->and($missingLine->fresh()->reason)->toBe('The shelf was recounted twice — the garment is gone')
            ->and($absent->fresh()->current_status)->toBe(Garment::STATUS_MISSING, 'marked missing at submission');
    });

    it('stores the per-line evidence on the PRIVATE disk (the 6.5 pattern)', function () {
        // Scan NOTHING — the expected garment resolves `missing` at complete,
        // which is the discrepant line the evidence rides.
        $count = scuCount($this->b1, supervisor($this->b1), ['available']);
        $supervisor = supervisor($this->b1)->fresh();
        $service = app(StockCountService::class);
        $count = $service->complete($count->fresh(), $supervisor);

        $missingLine = StockCountLine::where('stock_count_id', $count->id)->where('discrepancy_type', 'missing')->firstOrFail();

        auth()->login($supervisor);

        Livewire::test(StockCountReview::class, ['count' => $count->fresh()])
            ->set("reasons.{$missingLine->id}", 'Gone from the shelf — photo attached')
            ->set("evidence.{$missingLine->id}", UploadedFile::fake()->image('shelf.jpg', 10, 10))
            ->call('submit')
            ->assertRedirect();

        $line = $missingLine->fresh();

        expect($line->evidence_path)->not->toBeNull()
            ->and(Storage::disk('local')->exists($line->evidence_path))->toBeTrue('the PRIVATE disk')
            ->and(Storage::disk('public')->exists($line->evidence_path))->toBeFalse();
    });
});

/*
|--------------------------------------------------------------------------
| 6. The admin's decisions + finalize — deliverable 4
|--------------------------------------------------------------------------
*/

describe('the admin approval console — the per-line decisions, the finalize, the release', function () {
    it('decides a missing line with the default write-off, refuses a second decision, then finalizes and releases the freeze', function () {
        $count = scuCount($this->b1, supervisor($this->b1), ['available', 'available', 'available'], StockCount::SCOPE_FULL, StockCount::FREEZE_FULL_BRANCH);
        $supervisor = supervisor($this->b1)->fresh();

        // Nothing scanned — two garments stay missing, one is scanned.
        $garments = Garment::where('current_branch_id', $this->b1->id)->orderBy('id')->get();
        $scanned = $garments->first();
        $service = app(StockCountService::class);
        $service->recordFinding($count->fresh(), $scanned->barcode, $supervisor);
        $count = $service->complete($count->fresh(), $supervisor);
        $count = $service->submit($count->fresh(), $supervisor, scuReasons($count));

        $missingLines = StockCountLine::where('stock_count_id', $count->id)->where('discrepancy_type', 'missing')->orderBy('id')->get();
        $scannedLine = StockCountLine::where('stock_count_id', $count->id)->where('garment_id', $scanned->id)->firstOrFail();

        expect($count->status)->toBe(StockCount::STATUS_SUBMITTED)
            ->and($count->isFrozen())->toBeTrue('the freeze holds through the decision')
            ->and($scanned->fresh()->current_status)->toBe(Garment::STATUS_FROZEN, 'the scanned garment froze at initiate')
            ->and($missingLines)->toHaveCount(2);

        auth()->login(adminUser());

        Livewire::test(StockCountReview::class, ['count' => $count->fresh()])
            ->assertViewHas('canDecide', true)
            ->call('decideLine', $missingLines[0]->id)
            ->assertSet('errorMessage', null);

        expect(StockAdjustment::where('stock_count_line_id', $missingLines[0]->id)->first()->status)->toBe(StockAdjustment::STATUS_APPROVED)
            ->and($scannedLine->fresh()->discrepancy_type)->toBe('none', 'the count\'s own freeze is never a wrong_status (7.3)');

        // Once-only: a second decision refuses by name.
        Livewire::test(StockCountReview::class, ['count' => $count->fresh()])
            ->call('decideLine', $missingLines[0]->id)
            ->assertSet('errorMessage', fn ($m) => $m !== null && str_contains($m, 'is already'));

        // Finalize refuses while a line is undecided.
        Livewire::test(StockCountReview::class, ['count' => $count->fresh()])
            ->call('finalize')
            ->assertSet('errorMessage', fn ($m) => $m !== null && str_contains($m, 'without a decision'));

        // The second line: a RESTORE with the target branch.
        Livewire::test(StockCountReview::class, ['count' => $count->fresh()])
            ->set('decisions.'.$missingLines[1]->id, 'approve')
            ->set('types.'.$missingLines[1]->id, StockAdjustment::TYPE_RESTORE)
            ->set('toBranch.'.$missingLines[1]->id, $this->b2->id)
            ->call('decideLine', $missingLines[1]->id)
            ->assertSet('errorMessage', null);

        Livewire::test(StockCountReview::class, ['count' => $count->fresh()])
            ->call('finalize')
            ->assertRedirect();

        $count = $count->fresh();

        expect($count->status)->toBe(StockCount::STATUS_APPROVED)
            ->and($count->isFrozen())->toBeFalse('the release happened on finalize')
            ->and($count->freeze_released_at)->not->toBeNull()
            ->and($scanned->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE, 'the release restores the frozen garment')
            ->and($missingLines[1]->fresh()->garment->fresh()->current_branch_id)->toBe($this->b2->id, 'the restore delivered it to the named branch')
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_RELEASE)->where('reference_id', $count->id)->count())->toBe(1, 'one release per STILL-frozen garment — the missing ones are skipped');
    });

    it('rejects a line only with the mandatory note, and the whole count reject releases too', function () {
        $count = scuCount($this->b1, supervisor($this->b1), ['available'], StockCount::SCOPE_FULL, StockCount::FREEZE_FULL_BRANCH);
        $supervisor = supervisor($this->b1)->fresh();
        $service = app(StockCountService::class);
        $count = $service->complete($count->fresh(), $supervisor);
        $count = $service->submit($count->fresh(), $supervisor, scuReasons($count));

        $missingLine = StockCountLine::where('stock_count_id', $count->id)->where('discrepancy_type', 'missing')->firstOrFail();

        auth()->login(adminUser());

        Livewire::test(StockCountReview::class, ['count' => $count->fresh()])
            ->set('decisions.'.$missingLine->id, 'reject')
            ->call('decideLine', $missingLine->id)
            ->assertSet('errorMessage', fn ($m) => $m !== null && str_contains($m, 'A reason is required'));

        Livewire::test(StockCountReview::class, ['count' => $count->fresh()])
            ->set('decisions.'.$missingLine->id, 'reject')
            ->set('notes.'.$missingLine->id, 'The shelf tag was misread — the garment is in the back room')
            ->call('decideLine', $missingLine->id)
            ->assertSet('errorMessage', null);

        Livewire::test(StockCountReview::class, ['count' => $count->fresh()])
            ->set('finalizeDecision', 'reject')
            ->call('finalize')
            ->assertSet('errorMessage', fn ($m) => $m !== null && str_contains($m, 'A reason is required'));

        Livewire::test(StockCountReview::class, ['count' => $count->fresh()])
            ->set('finalizeDecision', 'reject')
            ->set('finalizeNote', 'The sheet does not match the floor — recount next week')
            ->call('finalize')
            ->assertRedirect();

        $count = $count->fresh();

        expect($count->status)->toBe(StockCount::STATUS_REJECTED)
            ->and($count->isFrozen())->toBeFalse('the release rides BOTH decisions')
            ->and($count->freeze_released_at)->not->toBeNull('the frozen garment was released on the reject too')
            ->and($missingLine->fresh()->garment->current_status)->toBe(Garment::STATUS_MISSING, 'a rejected adjustment leaves the garment missing');
    });

    it('is the admin alone — the supervisor cannot decide or finalize (assertForbidden)', function () {
        $count = scuCount($this->b1, supervisor($this->b1), ['available']);
        $supervisor = supervisor($this->b1)->fresh();
        $service = app(StockCountService::class);
        $count = $service->complete($count->fresh(), $supervisor);
        $count = $service->submit($count->fresh(), $supervisor, scuReasons($count));
        $line = StockCountLine::where('stock_count_id', $count->id)->where('discrepancy_type', 'missing')->firstOrFail();

        auth()->login($supervisor);

        Livewire::test(StockCountReview::class, ['count' => $count->fresh()])
            ->assertViewHas('canDecide', false)
            ->call('decideLine', $line->id)
            ->assertForbidden();

        // A fresh instance for the second action — the forbidden request
        // leaves no component snapshot to chain another call onto.
        Livewire::test(StockCountReview::class, ['count' => $count->fresh()])
            ->call('finalize')
            ->assertForbidden();

        expect($count->fresh()->status)->toBe(StockCount::STATUS_SUBMITTED)
            ->and(StockAdjustment::count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| 7. The approval queue — deliverables 4+5 (the out-of-count reports)
|--------------------------------------------------------------------------
*/

describe('the approval queue — the pending recovery + misplaced reports', function () {
    it('lists the pending reports and approves a recovery — the recovery movement books, the garment is available at the found branch', function () {
        [$missingGarment] = scuShortage();
        $report = app(GarmentRecoveryService::class)->report(
            $missingGarment,
            supervisor($this->b2)->fresh(),
            'Physically verified on our shelf — barcode and condition checked',
        );

        auth()->login(adminUser());

        Livewire::test(StockApprovalQueue::class)
            ->assertSee($missingGarment->barcode, false)
            ->assertSee('Recovery (WF-20)', false)
            ->call('decideReport', $report->id, 'approve')
            ->assertSet('errorMessage', null);

        expect($report->fresh()->status)->toBe(StockAdjustment::STATUS_APPROVED)
            ->and($missingGarment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($missingGarment->fresh()->current_branch_id)->toBe($this->b2->id, 'the found branch')
            ->and(InventoryMovement::where('movement_type', 'recovery')->where('reference_id', $report->id)->count())->toBe(1);
    });

    it('rejects a report only with the note — the garment stays missing, the state shows on the queue', function () {
        [$missingGarment] = scuShortage();
        $report = app(GarmentRecoveryService::class)->report(
            $missingGarment,
            supervisor($this->b2)->fresh(),
            'Found behind the counter',
        );

        auth()->login(adminUser());

        Livewire::test(StockApprovalQueue::class)
            ->call('decideReport', $report->id, 'reject')
            ->assertSet('errorMessage', fn ($m) => $m !== null && str_contains($m, 'A reason is required'));

        Livewire::test(StockApprovalQueue::class)
            ->set('notes.'.$report->id, 'The tag does not match our records — investigate offline')
            ->call('decideReport', $report->id, 'reject')
            ->assertSet('errorMessage', null)
            ->assertViewHas('decidedReports', fn ($page) => $page->total() === 1);

        expect($report->fresh()->status)->toBe(StockAdjustment::STATUS_REJECTED)
            ->and($report->fresh()->rejection_reason)->toBe('The tag does not match our records — investigate offline')
            ->and($missingGarment->fresh()->current_status)->toBe(Garment::STATUS_MISSING, 'stays missing');
    });

    it('approves a misplaced location correction through the same decidePending path', function () {
        [$product] = productWithPrice(1000, 500);
        $garment = scuGarment($this->b1, Garment::STATUS_AVAILABLE, $product);
        $report = app(MisplacedGarmentService::class)->report(
            $garment,
            supervisor($this->b2)->fresh(),
            'Scanned on our receiving bench — the tag reads B1 stock',
        );

        auth()->login(adminUser());

        Livewire::test(StockApprovalQueue::class)
            ->assertSee('Misplaced (WF-21)', false)
            ->call('decideReport', $report->id, 'approve')
            ->assertSet('errorMessage', null);

        expect($report->fresh()->status)->toBe(StockAdjustment::STATUS_APPROVED)
            ->and($report->fresh()->adjustment_type)->toBe(StockAdjustment::TYPE_LOCATION_CHANGE)
            ->and($garment->fresh()->current_branch_id)->toBe($this->b2->id, 'the finding branch, admin-approved')
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE, 'the status never changes on a location correction');
    });
});

/*
|--------------------------------------------------------------------------
| 8. The garment lookup hooks — deliverable 5
|--------------------------------------------------------------------------
*/

describe('the garment hooks — recovery, misplaced, the pending/rejected states', function () {
    it('offers the recovery report on a missing garment to the supervisor, files it with evidence, shows the pending state', function () {
        [$missingGarment] = scuShortage();
        auth()->login(supervisor($this->b2)->fresh());

        Livewire::test(GarmentStockActions::class, ['garment' => $missingGarment])
            ->assertSee('Report the recovery (WF-20)', false)
            ->assertSee('WF-20 step 3d', false)
            ->call('reportRecovery')
            ->assertHasErrors(['explanation']);

        Livewire::test(GarmentStockActions::class, ['garment' => $missingGarment])
            ->set('explanation', 'Physically verified on our shelf — barcode and condition checked')
            ->set('recoveryEvidence', UploadedFile::fake()->image('proof.jpg', 8, 8))
            ->call('reportRecovery')
            ->assertSet('errorMessage', null)
            ->assertSee('Pending', false);

        $report = StockAdjustment::where('garment_id', $missingGarment->id)->firstOrFail();

        expect($report->status)->toBe(StockAdjustment::STATUS_PENDING)
            ->and($report->adjustment_type)->toBe(StockAdjustment::TYPE_RESTORE)
            ->and($report->evidence_path)->not->toBeNull()
            ->and(Storage::disk('local')->exists($report->evidence_path))->toBeTrue()
            ->and($missingGarment->fresh()->current_status)->toBe(Garment::STATUS_MISSING, 'untouched until the approval');
    });

    it('refuses the recovery form to a salesperson (the supervisor-verified report — assertForbidden)', function () {
        [$missingGarment] = scuShortage();
        auth()->login(salesperson($this->b2)->fresh());

        Livewire::test(GarmentStockActions::class, ['garment' => $missingGarment])
            ->assertDontSee('File the recovery report')
            ->call('reportRecovery')
            ->assertForbidden();

        expect(StockAdjustment::count())->toBe(0);
    });

    it('offers the misplaced report under the identity-not-authority copy — any staff files it, the garment goes missing at its recorded branch', function () {
        [$product] = productWithPrice(1000, 500);
        $garment = scuGarment($this->b1, Garment::STATUS_AVAILABLE, $product);
        auth()->login(salesperson($this->b2)->fresh());

        Livewire::test(GarmentStockActions::class, ['garment' => $garment])
            ->assertSee('valid barcode proves identity, not authority', false)
            ->assertSee('Report the misplaced garment (WF-21)', false)
            ->set('misplacedNote', 'Scanned on our receiving bench — the tag reads B1 stock')
            ->call('reportMisplaced')
            ->assertSet('errorMessage', null)
            ->assertSee('Pending', false);

        $report = StockAdjustment::where('garment_id', $garment->id)->firstOrFail();

        expect($report->status)->toBe(StockAdjustment::STATUS_PENDING)
            ->and($report->adjustment_type)->toBe(StockAdjustment::TYPE_LOCATION_CHANGE)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_MISSING, 'missing AT THE RECORDED branch')
            ->and($garment->fresh()->current_branch_id)->toBe($this->b1->id, 'the branch is unchanged')
            ->and(InventoryMovement::where('garment_id', $garment->id)->where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)->count())->toBe(1);
    });

    it('never offers the misplaced report for a garment AT its own branch (the service refusal renders verbatim)', function () {
        [$product] = productWithPrice(1000, 500);
        $garment = scuGarment($this->b1, Garment::STATUS_AVAILABLE, $product);
        auth()->login(salesperson($this->b1)->fresh());

        Livewire::test(GarmentStockActions::class, ['garment' => $garment])
            ->assertDontSee('Report the misplaced garment (WF-21)');
    });

    it('renders the hooks on the garment page + the lookup, and hides the purchase cost from non-admins', function () {
        [$product] = productWithPrice(1000, 500);
        $garment = scuGarment($this->b1, Garment::STATUS_AVAILABLE, $product);
        $garment->update(['purchase_cost' => 777.77]);

        auth()->login(supervisor($this->b2)->fresh());

        $this->get(route('garments.show', $garment))
            ->assertOk()
            ->assertSee('Report the misplaced garment (WF-21)', false)
            ->assertDontSee('777.77', false);

        $this->get(route('garments.lookup'))
            ->assertOk();

        auth()->login(adminUser());

        $this->get(route('garments.show', $garment))
            ->assertOk()
            ->assertSee('777.77', false, 'the admin sees the audited cost');
    });
});

/*
|--------------------------------------------------------------------------
| 9. The transfer-discrepancy queue — deliverable 6
|--------------------------------------------------------------------------
*/

describe('the transfer-discrepancy queue — investigate, resolve, the garment links', function () {
    it('shows the receiving branch\'s discrepancies with garment links, investigates with notes, refuses a blank note inline', function () {
        [$garment, $discrepancy] = scuShortage();
        auth()->login(supervisor($this->b2)->fresh());

        Livewire::test(TransferDiscrepancyQueue::class)
            ->assertSee($discrepancy->transferRequest->request_number, false)
            ->assertSee("#{$garment->id}", false)
            ->call('investigate', $discrepancy->id)
            ->assertSet('rowErrors', fn ($rowErrors) => str_contains($rowErrors[$discrepancy->id] ?? '', 'investigation requires notes'))
            ->assertSee('investigation requires notes', false);

        expect($discrepancy->fresh()->status)->toBe(TransferDiscrepancy::STATUS_OPEN);

        Livewire::test(TransferDiscrepancyQueue::class)
            ->set('investigateNotes.'.$discrepancy->id, 'Checked the receiving bench and the courier manifest — the box was sealed short')
            ->call('investigate', $discrepancy->id)
            ->assertSet('rowErrors', fn ($rowErrors) => ($rowErrors[$discrepancy->id] ?? null) === null);

        expect($discrepancy->fresh()->status)->toBe(TransferDiscrepancy::STATUS_INVESTIGATING);
    });

    it('the receiving-branch wall: another branch\'s supervisor sees an empty queue — the row is the receiving branch\'s', function () {
        [$garment, $discrepancy] = scuShortage();

        auth()->login(supervisor($this->b1)->fresh());

        Livewire::test(TransferDiscrepancyQueue::class)
            ->assertViewHas('discrepancies', fn ($page) => $page->total() === 0, 'branch-scoped by the RECEIVING branch');

        auth()->logout();
        auth()->login(onlineSupervisor());

        Livewire::test(TransferDiscrepancyQueue::class)
            ->assertViewHas('discrepancies', fn ($page) => $page->total() === 0, 'the channel is not the receiving branch');
    });

    it('resolves once with the named decision — the admin alone, the skip-from-open allowed', function () {
        [$garment, $discrepancy] = scuShortage();
        auth()->login(supervisor($this->b2)->fresh());

        // The supervisor cannot resolve (the inline policy refusal).
        Livewire::test(TransferDiscrepancyQueue::class)
            ->set('resolveDecisions.'.$discrepancy->id, 'found_here')
            ->set('resolveNotes.'.$discrepancy->id, 'The box was sealed short — the paperwork gap')
            ->call('resolve', $discrepancy->id)
            // assertSet reads the COMPONENT's snapshot (the inline rowErrors
            // state); assertViewHas would read the view data, which does not
            // carry the per-row error bag.
            ->assertSet('rowErrors', fn ($rowErrors) => str_contains($rowErrors[$discrepancy->id] ?? '', 'Main Branch Admin'));

        expect($discrepancy->fresh()->status)->toBe(TransferDiscrepancy::STATUS_OPEN);

        auth()->login(adminUser());

        Livewire::test(TransferDiscrepancyQueue::class)
            ->set('resolveDecisions.'.$discrepancy->id, 'found_here')
            ->set('resolveNotes.'.$discrepancy->id, 'The garments turned up in the back room — adjustments settle them')
            ->call('resolve', $discrepancy->id)
            ->assertSet('rowErrors', fn ($rowErrors) => ($rowErrors[$discrepancy->id] ?? null) === null);

        expect($discrepancy->fresh()->status)->toBe(TransferDiscrepancy::STATUS_RESOLVED)
            ->and($discrepancy->fresh()->resolution_decision)->toBe(TransferDiscrepancy::DECISION_FOUND_HERE)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_MISSING, 'the queue moves nothing (decision 8)');

        // Once-only: the resolved row's resolve refuses by name, inline.
        Livewire::test(TransferDiscrepancyQueue::class)
            ->set('resolveDecisions.'.$discrepancy->id, 'no_action')
            ->set('resolveNotes.'.$discrepancy->id, 'A second resolution attempt')
            ->call('resolve', $discrepancy->id)
            ->assertSet('rowErrors', fn ($rowErrors) => str_contains($rowErrors[$discrepancy->id] ?? '', 'is already resolved'));
    });
});

/*
|--------------------------------------------------------------------------
| 10. The freeze refusal on the operational screens — deliverable 7
|--------------------------------------------------------------------------
*/

describe('the freeze refusal on the operational screens', function () {
    it('TransferCreate cannot move count-frozen stock — frozen pieces are not stock the size board can send', function () {
        $garment = scuGarment($this->b1);
        scuCount($this->b1, supervisor($this->b1), [], StockCount::SCOPE_FULL, StockCount::FREEZE_FULL_BRANCH);

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_FROZEN);

        auth()->login(supervisor($this->b1)->fresh());

        // The size-quantity flow refuses in counts: the frozen piece is
        // invisible to the transferable-stock count, so the transfer of it
        // is refused before any lock — frozen stock can never leave.
        $component = Livewire::test(TransferCreate::class)
            ->set('fromBranchId', $this->b1->id)
            ->set('toBranchId', $this->b2->id)
            ->call('submitLines', [
                ['product_id' => $garment->product_id, 'product_size_id' => $garment->product_size_id, 'qty' => 1],
            ])
            ->assertHasErrors(['garments']);

        expect($component->errors()->first('garments'))->toContain('only 0')
            ->and(TransferRequest::count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| 11. The nav gating + structural hygiene
|--------------------------------------------------------------------------
*/

describe('the nav gating + structural checks — kit + hygiene (the 6.7 guard)', function () {
    it('the Stock Control group gates per role: the salesperson sees Counts only; the admin adds Approvals + the queue', function () {
        auth()->login(salesperson($this->b1));

        $this->get(route('stock-counts.index'))
            ->assertOk()
            ->assertSee('Stock Counts')
            ->assertDontSee('Stock Approvals', false)
            ->assertDontSee('Transfer Discrepancies', false);

        auth()->logout();
        auth()->login(adminUser());

        $this->get(route('stock-counts.index'))
            ->assertOk()
            ->assertSee('Stock Approvals', false)
            ->assertSee('Transfer Discrepancies', false);
    });

    it('every x-ui component resolves; directives balance; no off-brand / onclick / wire:confirm; every view compiles + lints', function () {
        $kit = [];

        foreach (glob(resource_path('views/components/ui/*.blade.php')) as $file) {
            $kit[] = basename($file, '.blade.php');
        }

        foreach (glob(resource_path('views/components/ui/*/*.blade.php')) as $file) {
            $kit[] = basename(dirname($file)).'.'.basename($file, '.blade.php');
        }

        $compiler = new BladeCompiler(app('files'), storage_path('framework/views'));

        foreach (scuViews() as $view) {
            $source = file_get_contents($view);

            preg_match_all('/<x-ui\.([a-z.-]+)/', $source, $matches);

            foreach ($matches[1] as $used) {
                expect(in_array($used, $kit, true))->toBeTrue(basename($view).' uses x-ui.'.$used);
            }

            foreach (['@if' => '@endif', '@foreach' => '@endforeach', '@forelse' => '@endforelse', '@php' => '@endphp'] as $open => $close) {
                expect(substr_count($source, $open))->toBe(substr_count($source, $close), basename($view)." {$open}/{$close}");
            }

            expect(preg_match('/(indigo|blue|purple|teal|orange|slate|green|yellow)-[0-9]/', $source))->toBe(0, basename($view).' off-brand')
                ->and(preg_match('/\bonclick\s*=/', $source))->toBe(0)
                ->and(str_contains($source, 'wire:confirm'))->toBeFalse();

            $compiled = $compiler->compileString($source);
            $tmp = tempnam(sys_get_temp_dir(), 'scu').'.php';
            file_put_contents($tmp, $compiled);
            exec('php -l '.escapeshellarg($tmp).' 2>&1', $out, $code);
            @unlink($tmp);
            expect($code)->toBe(0, basename($view).' compiles: '.trim(implode(' ', $out)));
        }
    });

    it('no supplier or cost strings reach the stock-control screens (the sensitive-data sweep)', function () {
        foreach (scuViews() as $view) {
            expect(preg_match('/supplier|purchase_cost|unit_cost|total_cost/i', file_get_contents($view)))->toBe(0, basename($view));
        }
    });

    it('the count sheet + review render zero cost strings for a non-admin (the §4.1 rule at the render level)', function () {
        $product = Product::factory()->create();
        $garment = scuGarment($this->b1, Garment::STATUS_AVAILABLE, $product);
        $garment->update(['purchase_cost' => 777.77]);
        $count = scuCount($this->b1, supervisor($this->b1), []);
        $supervisor = supervisor($this->b1)->fresh();
        $service = app(StockCountService::class);
        $service->recordFinding($count->fresh(), $garment->barcode, $supervisor);
        $count = $service->complete($count->fresh(), $supervisor);

        auth()->login($supervisor);

        $this->get(route('stock-counts.show', $count->fresh()))
            ->assertOk()
            ->assertDontSee('777.77', false);

        $this->get(route('stock-counts.review', $count->fresh()))
            ->assertOk()
            ->assertDontSee('777.77', false);
    });
});
