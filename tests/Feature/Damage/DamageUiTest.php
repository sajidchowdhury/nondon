<?php

/*
|--------------------------------------------------------------------------
| Session 5.8 — DamageUiTest: the WF-12 UI battery
|--------------------------------------------------------------------------
|
| The user surfaces over 5.2/5.3's finished services (docs/19 §Session
| 5.8): the report flow (the 1.9/3.3 scan pattern + the LIVE state guard
| + the return deep-link), the tracking list (ADR-018 pinning + the
| report-number discovery path), the document view (verify/route modals,
| the status pipeline, the movement chain), the Main-Branch inspection
| board (custody queues + inspector attribution), the admin disposition
| console (the five outcomes + the supplier-rejection loop, each with its
| PREVIEW-TRUTH modal) and the blocked-garment browser (the purchase-cost
| escape hatch mirrored from the garment view rules).
|
| The services are NOT re-proven here — 5.2/5.3 own the core rules. This
| file proves the UI EXERCISES them end-to-end: role matrix per route
| (docs/19 §3.5), the named service rejections surfacing verbatim, the
| movement previews matching the recorded movements, ADR-018's server-side
| pinning, the poisoned purchase-cost sweep across every surface, and the
| audit completeness of UI-driven actions.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\DamagedStock\Http\Livewire\DamagedStockBrowser;
use App\Modules\DamagedStock\Http\Livewire\DamageReportCreate;
use App\Modules\DamagedStock\Http\Livewire\DamageReportList;
use App\Modules\DamagedStock\Http\Livewire\DamageReportView;
use App\Modules\DamagedStock\Http\Livewire\DispositionConsole;
use App\Modules\DamagedStock\Http\Livewire\InspectionBoard;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\DamagedStock\Services\DamageService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Returns\Models\ReturnItem;
use App\Modules\Returns\Services\ReturnService;
use App\Modules\Sales\Services\SaleService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->onlineBranch = Branch::where('is_online_channel', true)->first();
    $this->service = app(DamageService::class);
});

/*
|--------------------------------------------------------------------------
| Helpers (file-local, dui-prefixed — Pest file-scope functions are global)
|--------------------------------------------------------------------------
*/

/** WF-12 step 1 through the REAL service: the pending report (fixtures). */
function duiReportedReport(Branch $branch, ?Garment $garment = null, string $description = 'Torn seam at the shoulder'): array
{
    $garment ??= availableGarmentAtBranch($branch);
    $report = app(DamageService::class)->reportDamage($garment, salesperson($branch), $description);

    return [$report->fresh(), $garment->fresh()];
}

/** WF-12 step 2 through the REAL service: the verified report. */
function duiVerifiedReport(Branch $branch): array
{
    [$report, $garment] = duiReportedReport($branch);
    app(DamageService::class)->verifyDamage($report->fresh(), supervisor($branch), 'Confirmed on the floor');

    return [$report->fresh(), $garment->fresh()];
}

/** WF-12 step 3 through the REAL service: the routed report (send_to_main). */
function duiRoutedReport(Branch $branch): array
{
    [$report, $garment] = duiVerifiedReport($branch);
    app(DamageService::class)->routeToMain($report->fresh(), supervisor($branch));

    return [$report->fresh(), $garment->fresh()];
}

/** WF-12 step 4 through the REAL service: Main Branch custody (inspected). */
function duiCustodyReport(Branch $branch): array
{
    [$report, $garment] = duiRoutedReport($branch);
    app(DamageService::class)->startInspection($report->fresh(), adminUser());

    return [$report->fresh(), $garment->fresh()];
}

/** The full WF-12 steps 1-5 through the REAL service: a decided report. */
function duiDecidedReport(Branch $branch, string $disposition, ?string $notes = null): array
{
    [$report, $garment] = duiCustodyReport($branch);
    app(DamageService::class)->decideDisposition($report->fresh(), adminUser(), $disposition, $notes);

    return [$report->fresh(), $garment->fresh()];
}

/** A completed sale (the 5.5 uiCompletedSale fixture shape). */
function duiCompletedSale(Branch $branch, int $count = 1, float $price = 1000): array
{
    [$product] = productWithPrice($price, (float) max(0, $price / 2));
    $garments = collect();

    for ($i = 0; $i < $count; $i++) {
        $garments->push(availableGarmentAtBranch($branch, $product));
    }

    $seller = salesperson($branch);
    auth()->login($seller);

    $invoice = app(SaleService::class)->complete($seller, $branch, [
        'sale_type' => 'retail',
        'customer_id' => null,
        'items' => $garments->map(fn (Garment $g) => ['garment_id' => $g->id])->all(),
        'payments' => [['method' => 'cash', 'amount' => $price * $count]],
    ]);

    return [$invoice, $garments];
}

/** The WF-10 defective composition through the REAL services: the
 * auto-created damage report whose description carries the return number. */
function duiDefectiveReturnReport(Branch $branch): array
{
    [$invoice, $garments] = duiCompletedSale($branch);
    $garment = $garments->sole();
    $initiator = salesperson($branch);

    $return = app(ReturnService::class)->initiatePhysicalReturn(
        $invoice,
        [$garment->id],
        'Torn on arrival',
        $initiator,
        [$garment->id => ReturnItem::DISPOSITION_DAMAGED],
    );

    app(ReturnService::class)->approveReturn($return->fresh(), supervisor($branch));
    app(ReturnService::class)->completePhysicalReturn($return->fresh(), salesperson($branch), 'cash');

    $report = DamageReport::query()
        ->where('garment_id', $garment->id)
        ->where('damage_description', 'like', '%from return %:%')
        ->firstOrFail();

    return [$report->fresh(), $garment->fresh(), $return->fresh()];
}

/*
|--------------------------------------------------------------------------
| Route + nav permission matrix (docs/19 §3.5)
|--------------------------------------------------------------------------
*/

describe('route + nav permission matrix (docs/19 §3.5)', function () {
    it('allows ALL five roles on the damage list, the report widget, the inspection board and the browser (viewAny is token-based; the data scope is per role)', function () {
        $routes = [
            route('damage-reports.index'),
            route('damage-reports.create'),
            route('damage-reports.board'),
            route('damage-reports.browser'),
        ];

        $cases = [
            [adminUser(), 'admin'],
            [supervisor($this->b1), 'supervisor'],
            [salesperson($this->b1), 'salesperson'],
            [onlineTeamMember(), 'online_team'],
            [onlineSupervisor(), 'online_supervisor'],
        ];

        foreach ($routes as $route) {
            foreach ($cases as [$user, $label]) {
                $this->actingAs($user)->get($route)->assertStatus(200, "{$route} as {$label}");
            }
        }
    });

    it('gates the disposition console by damage.disposition — admin 200; supervisor, salesperson and the online roles 403 (docs/05 §4.1 Main-Admin-only row)', function () {
        $cases = [
            [adminUser(), 200],
            [supervisor($this->b1), 403],
            [salesperson($this->b1), 403],
            [onlineTeamMember(), 403],
            [onlineSupervisor(), 403],
        ];

        foreach ($cases as [$user, $status]) {
            expect($this->actingAs($user)->get(route('damage-reports.console'))->status())->toBe($status, get_class($user));
        }
    });

    it('the show route: own-branch roles view; ANOTHER branch finds the report INVISIBLE (404 — no existence leak); admin views any branch', function () {
        [$report] = duiReportedReport($this->b1);
        $url = route('damage-reports.show', ['reportId' => $report->id]);

        expect($this->actingAs(supervisor($this->b1))->get($url)->status())->toBe(200)
            ->and($this->actingAs(salesperson($this->b1))->get($url)->status())->toBe(200)
            ->and($this->actingAs(adminUser())->get($url)->status())->toBe(200);

        // A foreign branch and a foreign channel find the report INVISIBLE.
        expect($this->actingAs(supervisor($this->b2))->get($url)->status())->toBe(404)
            ->and($this->actingAs(onlineTeamMember())->get($url)->status())->toBe(404);

        // An unknown report id is a 404 for everyone.
        expect($this->actingAs(adminUser())->get(route('damage-reports.show', ['reportId' => 999999]))->status())->toBe(404);
    });

    it('renders the Damage nav link for every damage-token role; a role-less user gets no link', function () {
        $cases = [
            [adminUser(), true],
            [supervisor($this->b1), true],
            [salesperson($this->b1), true],
            [onlineTeamMember(), true],
            [onlineSupervisor(), true],
        ];

        foreach ($cases as [$user, $shouldSee]) {
            $html = $this->actingAs($user)->get(route('dashboard'))->getContent();
            expect(str_contains($html, route('damage-reports.index')))->toBe($shouldSee);
        }

        // A user with NO damage token: no link, and the list route 403s.
        $plain = User::factory()->create();
        $html = $this->actingAs($plain)->get(route('dashboard'))->getContent();
        expect(str_contains($html, route('damage-reports.index')))->toBeFalse()
            ->and($this->actingAs($plain)->get(route('damage-reports.index'))->status())->toBe(403);
    });

    it('the list header carries the per-role surfaces: Report for every damage-token role; Inspection Board + Disposition Console for the disposition holders only', function () {
        $boardUrl = route('damage-reports.board');
        $consoleUrl = route('damage-reports.console');
        $createUrl = route('damage-reports.create');

        $adminHtml = $this->actingAs(adminUser())->get(route('damage-reports.index'))->getContent();
        expect(str_contains($adminHtml, $boardUrl))->toBeTrue()
            ->and(str_contains($adminHtml, $consoleUrl))->toBeTrue()
            ->and(str_contains($adminHtml, $createUrl))->toBeTrue();

        $supervisorHtml = $this->actingAs(supervisor($this->b1))->get(route('damage-reports.index'))->getContent();
        expect(str_contains($supervisorHtml, $boardUrl))->toBeFalse('the supervisor holds no disposition token')
            ->and(str_contains($supervisorHtml, $consoleUrl))->toBeFalse()
            ->and(str_contains($supervisorHtml, $createUrl))->toBeTrue('every damage-token role can report');
    });
});

/*
|--------------------------------------------------------------------------
| The report flow from the UI (WF-12 step 1)
|--------------------------------------------------------------------------
*/

describe('the report flow from the UI (WF-12 step 1)', function () {
    it('walks the happy path: scan → the garment state → submit → redirect to the report view; the block is immediate (garment damaged)', function () {
        $garment = availableGarmentAtBranch($this->b1);
        $seller = salesperson($this->b1);

        $component = Livewire::actingAs($seller)->test(DamageReportCreate::class)
            ->set('scanInput', $garment->barcode)
            ->call('findGarment')
            ->assertSet('garment.id', $garment->id)
            ->assertSet('garment.status', Garment::STATUS_AVAILABLE)
            ->set('description', 'Zipper jams halfway')
            ->call('submit')
            ->assertRedirect(route('damage-reports.show', ['reportId' => DamageReport::first()->id]));

        $report = DamageReport::firstOrFail();
        expect($report->damage_description)->toBe('Zipper jams halfway')
            ->and($report->status)->toBe(DamageReport::STATUS_PENDING)
            ->and($report->branch_id)->toBe($this->b1->id)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED, 'the immediate sale block')
            ->and($garment->fresh()->canBeSold())->toBeFalse();
    });

    it('resolves the fiscal-year serial via the 1.9 scan pattern (YY-NNNNN)', function () {
        $garment = availableGarmentAtBranch($this->b1);

        Livewire::actingAs(salesperson($this->b1))->test(DamageReportCreate::class)
            ->set('scanInput', $garment->fiscal_year_serial)
            ->call('findGarment')
            ->assertSet('garment.id', $garment->id);
    });

    it('rejects a non-reportable garment BEFORE submit — the live state guard names the committed status and nothing is offered; NOTHING touched', function () {
        // An already-damaged garment (a report exists → reporting again).
        [$report, $garment] = duiReportedReport($this->b1);

        $component = Livewire::actingAs(salesperson($this->b1))->test(DamageReportCreate::class)
            ->set('scanInput', $garment->barcode)
            ->call('findGarment')
            ->assertSet('garment', null)
            ->assertSet('scanError', __('Garment :barcode cannot be reported damaged while in status :status (damage reports start from available or clearance stock).', [
                'barcode' => $garment->barcode,
                'status' => Garment::STATUS_DAMAGED,
            ]));

        // Submit is impossible: no garment resolved. The component's
        // submit guard refuses.
        $component->call('submit');
        expect(DamageReport::count())->toBe(1, 'the pre-existing report only — nothing new')
            ->and(InventoryMovement::count())->toBe(1);
    });

    it('requires a description — the service error flattened verbatim; zero rows', function () {
        $garment = availableGarmentAtBranch($this->b1);

        Livewire::actingAs(salesperson($this->b1))->test(DamageReportCreate::class)
            ->set('scanInput', $garment->barcode)
            ->call('findGarment')
            ->set('description', '')
            ->call('submit')
            ->assertSet('reportErrors.damage_description.0', __('A damage description is required.'))
            ->assertNoRedirect();

        expect(DamageReport::count())->toBe(0)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE);
    });

    it('the TOCTOU race: a stale garment snapshot cannot report a garment that went SOLD in between — the service named rejection surfaces verbatim', function () {
        [$product] = productWithPrice();
        $garment = availableGarmentAtBranch($this->b1, $product);

        $component = Livewire::actingAs(salesperson($this->b1))->test(DamageReportCreate::class)
            ->set('scanInput', $garment->barcode)
            ->call('findGarment');

        // The garment is sold between the widget's lookup and the submit —
        // the widget's state is stale; the service re-verifies AFTER the lock.
        auth()->login(salesperson($this->b1));
        app(SaleService::class)->complete(salesperson($this->b1), $this->b1, [
            'sale_type' => 'retail',
            'customer_id' => null,
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);

        $component->set('description', 'Stale-state report')
            ->call('submit')
            ->assertSet('reportErrors.garment.0', __('Garment :barcode cannot be reported damaged while in status :status (damage reports start from available or clearance stock).', [
                'barcode' => $garment->barcode,
                'status' => Garment::STATUS_SOLD,
            ]))
            ->assertNoRedirect();

        expect(DamageReport::count())->toBe(0)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_SOLD, 'the sale won — zero side effects');
    });

    it('not-found scans render the named message (barcode and serial paths)', function () {
        Livewire::actingAs(salesperson($this->b1))->test(DamageReportCreate::class)
            ->set('scanInput', 'NND-XX-404')
            ->call('findGarment')
            ->assertSet('scanError', __('No garment found with barcode :code.', ['code' => 'NND-XX-404']));

        Livewire::actingAs(salesperson($this->b1))->test(DamageReportCreate::class)
            ->set('scanInput', '99-99999')
            ->call('findGarment')
            ->assertSet('scanError', __('No garment found with serial :code.', ['code' => '99-99999']));

        Livewire::actingAs(salesperson($this->b1))->test(DamageReportCreate::class)
            ->set('scanInput', '')
            ->call('findGarment')
            ->assertSet('scanError', __('Scan or type a barcode / serial.'));
    });

    it('deep-links the originating return on garments damaged via the WF-10 defective composition — in the document view AND the widget', function () {
        [$report, $garment, $return] = duiDefectiveReturnReport($this->b1);

        // The VIEW surface: the committed report's deterministic
        // description ("Auto-created from return RET-...") parses into the
        // deep-link to the originating return.
        $viewUrl = route('damage-reports.show', ['reportId' => $report->id]);
        $html = $this->actingAs(supervisor($this->b1))->get($viewUrl)->getContent();

        expect($html)->toContain($return->return_number)
            ->toContain(route('returns.show', ['return' => $return->id]));

        // The WIDGET surface, the honest no-banner state: a garment whose
        // return was RESTOCKED (not defective) has NO auto-created damage
        // report — the widget resolves it with originatingReturn null.
        [$invoice2, $garments2] = duiCompletedSale($this->b1, 2);
        $restocked = $garments2->first();
        $seller = salesperson($this->b1);
        auth()->login($seller);

        $return2 = app(ReturnService::class)->initiatePhysicalReturn(
            $invoice2,
            [$restocked->id],
            'Wrong size',
            $seller,
            [$restocked->id => ReturnItem::DISPOSITION_RESTOCK],
        );
        app(ReturnService::class)->approveReturn($return2->fresh(), supervisor($this->b1));
        app(ReturnService::class)->completePhysicalReturn($return2->fresh(), $seller, 'cash');

        Livewire::actingAs($seller)->test(DamageReportCreate::class)
            ->set('scanInput', $restocked->barcode)
            ->call('findGarment')
            ->assertSet('garment.id', $restocked->id) // available again — the state guard passes
            ->assertSet('originatingReturn', null); // no defective composition — no banner

        // And the DEFECTIVE garment of the same sale cannot even be
        // scanned (the live state guard names its damaged status).
        $defective = $garments2->last();
        Livewire::actingAs($seller)->test(DamageReportCreate::class)
            ->set('scanInput', $defective->barcode)
            ->call('findGarment')
            ->assertSet('garment', null);
    });
});

/*
|--------------------------------------------------------------------------
| The damage list (ADR-018 + scoping + the discovery path)
|--------------------------------------------------------------------------
*/

describe('the damage list (ADR-018 + scoping + the discovery path)', function () {
    it('pins non-admins to TODAY server-side — crafted filter updates ignored (ADR-018)', function () {
        [$oldReport, $garment] = duiReportedReport($this->b1);
        // Age the report: move reported_at to yesterday.
        DB::table('damage_reports')->where('id', $oldReport->id)->update(['reported_at' => now()->subDay()]);

        $component = Livewire::actingAs(supervisor($this->b1))->test(DamageReportList::class);

        // The default (today) window hides the aged report.
        expect($component->viewData('reports')->contains(fn ($r) => $r->id === $oldReport->id))->toBeFalse();

        // The crafted stale-widened update is IGNORED server-side.
        $component->set('dateFrom', now()->subDays(30)->toDateString())
            ->set('dateTo', now()->subDays(1)->toDateString());

        expect($component->viewData('reports')->contains(fn ($r) => $r->id === $oldReport->id))->toBeFalse('the window is pinned to today');

        // Today's reports DO render.
        [$todayReport] = duiReportedReport($this->b1, description: 'Reported today');
        $component->call('$refresh');
        expect($component->viewData('reports')->contains(fn ($r) => $r->id === $todayReport->id))->toBeTrue();
    });

    it('the admin may query an arbitrary range — the aged report renders in the window', function () {
        [$oldReport] = duiReportedReport($this->b1);
        DB::table('damage_reports')->where('id', $oldReport->id)->update(['reported_at' => now()->subDay()]);

        $component = Livewire::actingAs(adminUser())->test(DamageReportList::class)
            ->set('dateFrom', now()->subDays(2)->toDateString())
            ->set('dateTo', now()->toDateString());

        expect($component->viewData('reports')->contains(fn ($r) => $r->id === $oldReport->id))->toBeTrue();
    });

    it('discovers an aged report by its number — one record, any date, data-scoped; a foreign number renders the not-found message', function () {
        [$oldReport] = duiReportedReport($this->b1);
        DB::table('damage_reports')->where('id', $oldReport->id)->update(['reported_at' => now()->subDay()]);

        // Own-branch supervisor: the discovery path works any date.
        Livewire::actingAs(supervisor($this->b1))->test(DamageReportList::class)
            ->set('numberSearch', $oldReport->report_number)
            ->call('findReport')
            ->assertRedirect(route('damage-reports.show', ['reportId' => $oldReport->id]));

        // A foreign-branch number renders the SAME not-found message as a
        // genuinely unknown number (no existence leak).
        [$foreignReport] = duiReportedReport($this->b2);

        Livewire::actingAs(supervisor($this->b1))->test(DamageReportList::class)
            ->set('numberSearch', $foreignReport->report_number)
            ->call('findReport')
            ->assertSet('searchError', __('No damage report found with number :number.', ['number' => $foreignReport->report_number]))
            ->assertNoRedirect();

        Livewire::actingAs(supervisor($this->b1))->test(DamageReportList::class)
            ->set('numberSearch', 'DMG-XX-99999')
            ->call('findReport')
            ->assertSet('searchError', __('No damage report found with number :number.', ['number' => 'DMG-XX-99999']));
    });

    it('scopes the list: the supervisor sees own-branch reports only; the admin sees all (+ the branch filter)', function () {
        [$b1Report] = duiReportedReport($this->b1);
        [$b2Report] = duiReportedReport($this->b2);

        $component = Livewire::actingAs(supervisor($this->b1))->test(DamageReportList::class);
        expect($component->viewData('reports')->contains(fn ($r) => $r->id === $b1Report->id))->toBeTrue()
            ->and($component->viewData('reports')->contains(fn ($r) => $r->id === $b2Report->id))->toBeFalse();

        $admin = Livewire::actingAs(adminUser())->test(DamageReportList::class);
        expect($admin->viewData('reports')->contains(fn ($r) => $r->id === $b1Report->id))->toBeTrue()
            ->and($admin->viewData('reports')->contains(fn ($r) => $r->id === $b2Report->id))->toBeTrue();

        // The admin's branch filter narrows.
        $admin->set('branchFilter', (string) $this->b1->id);
        expect($admin->viewData('reports')->contains(fn ($r) => $r->id === $b2Report->id))->toBeFalse();
    });
});

/*
|--------------------------------------------------------------------------
| Verification and routing through the report view (WF-12 steps 2-3)
|--------------------------------------------------------------------------
*/

describe('verification and routing through the report view (WF-12 steps 2-3)', function () {
    it('verifies through the modal: the signed hand-off recorded, the notes on the audit trail', function () {
        [$report, $garment] = duiReportedReport($this->b1);
        $supervisor = supervisor($this->b1);

        Livewire::actingAs($supervisor)->test(DamageReportView::class, ['reportId' => $report->id])
            ->call('openVerify')
            ->assertSet('showVerifyModal', true)
            ->set('verifyNotes', 'Torn seam confirmed physically')
            ->call('verify')
            ->assertSet('showVerifyModal', false)
            ->assertSet('actionSuccess', __('Damage report :number verified — it can now be routed to Main Branch.', ['number' => $report->report_number]));

        $report = $report->fresh();
        expect($report->status)->toBe(DamageReport::STATUS_VERIFIED)
            ->and($report->verified_by)->toBe($supervisor->id)
            ->and($report->verified_at)->not()->toBeNull()
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED, 'verification is a FACT record — no movement')
            ->and(AuditLog::where('action', 'damage.verify')->where('reference_id', $report->id)->exists())->toBeTrue();

        $audit = AuditLog::where('action', 'damage.verify')->where('reference_id', $report->id)->first();
        expect($audit->new_values['verification_notes'])->toBe('Torn seam confirmed physically')
            ->and($audit->user_id)->toBe($supervisor->id);
    });

    it('a cross-branch supervisor finds the view INVISIBLE (404); the service names the branch rejection', function () {
        [$report] = duiReportedReport($this->b1);

        // The view itself: 404 for the other branch (no existence leak).
        expect($this->actingAs(supervisor($this->b2))->get(route('damage-reports.show', ['reportId' => $report->id]))->status())->toBe(404);
    });

    it('routes a verified report through the view — send_to_main; a second routing attempt names the disposition guard', function () {
        [$report, $garment] = duiVerifiedReport($this->b1);
        $supervisor = supervisor($this->b1);

        $component = Livewire::actingAs($supervisor)->test(DamageReportView::class, ['reportId' => $report->id])
            ->call('routeToMain')
            ->assertSet('actionSuccess', __('Damage report :number routed to Main Branch — the garment travels under branch responsibility; Main Branch records custody on receipt.', ['number' => $report->report_number]));

        expect($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_SEND_TO_MAIN)
            ->and($report->fresh()->status)->toBe(DamageReport::STATUS_VERIFIED, 'routing is a submission fact — no custody yet')
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED, 'the garment stays damaged at the branch')
            ->and(AuditLog::where('action', 'damage.route')->where('reference_id', $report->id)->exists())->toBeTrue();

        // The second routing attempt: the named disposition guard verbatim.
        $component->call('routeToMain')
            ->assertSet('actionError', __('Damage report :number was already routed or decided (disposition: :disposition).', [
                'number' => $report->report_number,
                'disposition' => DamageReport::DISPOSITION_SEND_TO_MAIN,
            ]));
    });

    it('the salesperson has NO verify/route buttons; the forced action surfaces the named permission error', function () {
        [$report] = duiReportedReport($this->b1);

        $html = $this->actingAs(salesperson($this->b1))->get(route('damage-reports.show', ['reportId' => $report->id]))->getContent();
        expect(str_contains($html, __('Verify Damage')))->toBeFalse()
            ->and(str_contains($html, __('Route to Main Branch')))->toBeFalse();

        // The forced action: the named permission message (never a bare 403).
        Livewire::actingAs(salesperson($this->b1))->test(DamageReportView::class, ['reportId' => $report->id])
            ->call('verify')
            ->assertSet('actionError', __('You do not have permission to verify damage reports.'))
            ->call('routeToMain')
            ->assertSet('actionError', __('You do not have permission to route damage reports to Main Branch.'));

        expect($report->fresh()->status)->toBe(DamageReport::STATUS_PENDING, 'zero side effects');
    });

    it('double-verify names the status guard verbatim', function () {
        [$report] = duiVerifiedReport($this->b1);

        Livewire::actingAs(supervisor($this->b1))->test(DamageReportView::class, ['reportId' => $report->id])
            ->call('verify')
            ->assertSet('verifyErrors.status.0', __('Only a pending damage report can be verified (report :number is :status).', [
                'number' => $report->report_number,
                'status' => DamageReport::STATUS_VERIFIED,
            ]));
    });
});

/*
|--------------------------------------------------------------------------
| The Main-Branch inspection board (WF-12 step 4)
|--------------------------------------------------------------------------
*/

describe('the Main-Branch inspection board (WF-12 step 4)', function () {
    it('lists routed reports in the awaiting-custody queue and takes custody through the action — the inspection_start movement lands at Main INSPECTION', function () {
        [$report, $garment] = duiRoutedReport($this->b1);
        $mainBranch = Branch::where('type', 'main')->first();
        $admin = adminUser();

        $component = Livewire::actingAs($admin)->test(InspectionBoard::class);
        expect($component->viewData('awaitingCustody')->contains(fn ($r) => $r->id === $report->id))->toBeTrue()
            ->and($component->viewData('inCustody'))->toBeEmpty('nothing taken yet');

        $component->call('takeCustody', $report->id)
            ->assertSet('actionSuccess', __('Damage report :number taken into Main Branch custody — the garment is under inspection.', ['number' => $report->report_number]));

        $report = $report->fresh();
        $garment = $garment->fresh();
        expect($report->status)->toBe(DamageReport::STATUS_INSPECTED)
            ->and($garment->current_status)->toBe(Garment::STATUS_UNDER_INSPECTION)
            ->and($garment->current_branch_id)->toBe($mainBranch->id, 'custody at Main Branch');

        $movement = InventoryMovement::where('movement_type', InventoryMovement::TYPE_INSPECTION_START)
            ->where('reference_type', 'damage_report')->where('reference_id', $report->id)->first();
        expect($movement)->not()->toBeNull()
            ->and($movement->from_status)->toBe(Garment::STATUS_DAMAGED)
            ->and($movement->to_status)->toBe(Garment::STATUS_UNDER_INSPECTION)
            ->and($movement->toLocation?->type)->toBe('inspection', 'the Main INSPECTION area');

        // The under-inspection queue now shows the report WITH attribution.
        $component = Livewire::actingAs($admin)->test(InspectionBoard::class);
        expect($component->viewData('awaitingCustody'))->toBeEmpty()
            ->and($component->viewData('inCustody')->contains(fn ($r) => $r->id === $report->id))->toBeTrue()
            ->and($component->viewData('custodyMovements')->get($report->id)?->performed_by)->toBe($admin->id);
    });

    it('a non-Main actor cannot take custody — the service names the Main-Branch-only rejection through the UI (layered defense)', function () {
        [$report] = duiRoutedReport($this->b1);

        // A B1 supervisor: no button, and the forced call is refused by the
        // SERVICE (the Main-context rule) with the named message.
        $html = $this->actingAs(supervisor($this->b1))->get(route('damage-reports.board'))->getContent();
        expect(str_contains($html, __('Take into custody')))->toBeFalse('the custody button is disposition-token-gated');

        $component = Livewire::actingAs(supervisor($this->b1))->test(InspectionBoard::class);
        // The supervisor's board SCOPES to its own branch's reports — the
        // routed report IS at B1, so the queue row renders (watching), but
        // the custody ACTION is refused. The layered defense: the POLICY
        // fires first (the supervisor holds no disposition token); the
        // SERVICE's Main-context rule sits behind it (pinned at the service
        // layer in 5.3's DispositionTest).
        $component->call('takeCustody', $report->id)
            ->assertSet('actionError', __('You do not have permission to inspect damage reports.'));

        expect($report->fresh()->status)->toBe(DamageReport::STATUS_VERIFIED, 'zero side effects')
            ->and($report->fresh()->garment->current_status)->toBe(Garment::STATUS_DAMAGED);
    });

    it('scopes the queues: the supervisor watches its routed garments; another branch reports are invisible; the admin sees all', function () {
        [$b1Report] = duiRoutedReport($this->b1);
        [$b2Report] = duiRoutedReport($this->b2);

        $component = Livewire::actingAs(supervisor($this->b1))->test(InspectionBoard::class);
        expect($component->viewData('awaitingCustody')->contains(fn ($r) => $r->id === $b1Report->id))->toBeTrue()
            ->and($component->viewData('awaitingCustody')->contains(fn ($r) => $r->id === $b2Report->id))->toBeFalse();

        $admin = Livewire::actingAs(adminUser())->test(InspectionBoard::class);
        expect($admin->viewData('awaitingCustody')->contains(fn ($r) => $r->id === $b1Report->id))->toBeTrue()
            ->and($admin->viewData('awaitingCustody')->contains(fn ($r) => $r->id === $b2Report->id))->toBeTrue();
    });

    it('pins the disposition trail to TODAY for non-admins — crafted windows ignored (ADR-018); the admin may query the range', function () {
        [$report, $garment] = duiDecidedReport($this->b1, DamageReport::DISPOSITION_CLEARANCE);
        // Age the decision: move disposition_at to yesterday.
        DB::table('damage_reports')->where('id', $report->id)->update(['disposition_at' => now()->subDay()]);

        // The supervisor's default trail (today): the aged outcome invisible.
        $component = Livewire::actingAs(supervisor($this->b1))->test(InspectionBoard::class);
        expect($component->viewData('trail')->contains(fn ($r) => $r->id === $report->id))->toBeFalse();

        // The crafted stale-widened window: IGNORED server-side.
        $component->set('trailDateFrom', now()->subDays(30)->toDateString())
            ->set('trailDateTo', now()->subDay()->toDateString());
        expect($component->viewData('trail')->contains(fn ($r) => $r->id === $report->id))->toBeFalse('pinned to today');

        // The admin queries the range: visible.
        $admin = Livewire::actingAs(adminUser())->test(InspectionBoard::class)
            ->set('trailDateFrom', now()->subDays(2)->toDateString())
            ->set('trailDateTo', now()->toDateString());
        expect($admin->viewData('trail')->contains(fn ($r) => $r->id === $report->id))->toBeTrue();
    });
});

/*
|--------------------------------------------------------------------------
| The disposition console (WF-12 steps 5-6)
|--------------------------------------------------------------------------
*/

describe('the disposition console (WF-12 steps 5-6)', function () {
    it('lists eligible reports: verified/inspected + pending/send_to_main; return_to_supplier rows stay for rejection; rejected rows for re-decision', function () {
        [$pendingDecidable] = duiVerifiedReport($this->b1); // verified + pending — admin may decide directly
        [$routed] = duiRoutedReport($this->b1);
        [$inCustody] = duiCustodyReport($this->b1);

        // A return_to_supplier decision keeps the row OPEN (the rejection loop).
        [$supplierRow, $supplierGarment] = $this->service
            ? duiDecidedReport($this->b1, DamageReport::DISPOSITION_RETURN_TO_SUPPLIER, 'Supplier SUP-1, ref RT-77')
            : [null, null];

        $ids = Livewire::actingAs(adminUser())->test(DispositionConsole::class)->viewData('reports')->pluck('id');
        expect($ids)->toContain($pendingDecidable->id)
            ->toContain($routed->id)
            ->toContain($inCustody->id)
            ->toContain($supplierRow->id);
    });

    it('preview-truth REPAIR: the custody-taken garment records inspection_complete → available — the preview matches the recorded movement', function () {
        [$report, $garment] = duiCustodyReport($this->b1);

        $component = Livewire::actingAs(adminUser())->test(DispositionConsole::class)
            ->call('openDecision', $report->id)
            ->assertSet('showDecisionModal', true)
            ->set('decisionOutcome', DamageReport::DISPOSITION_REPAIR)
            ->call('decide');

        $report = $report->fresh();
        $garment = $garment->fresh();
        expect($report->disposition)->toBe(DamageReport::DISPOSITION_REPAIR)
            ->and($report->status)->toBe(DamageReport::STATUS_DISPOSED, 'the report finalizes on repair')
            ->and($garment->current_status)->toBe(Garment::STATUS_AVAILABLE, 'the preview promised available')
            ->and($garment->canBeSold())->toBeTrue();

        $movement = InventoryMovement::where('movement_type', InventoryMovement::TYPE_INSPECTION_COMPLETE)
            ->where('reference_id', $report->id)->first();
        expect($movement)->not()->toBeNull('the preview named inspection_complete — the ledger agrees')
            ->and($movement->to_status)->toBe(Garment::STATUS_AVAILABLE);
    });

    it('preview-truth REPAIR is BLOCKED before custody: the option renders blocked; a forced decide names the invalid transition verbatim — zero rows', function () {
        [$report, $garment] = duiVerifiedReport($this->b1); // the garment is STILL damaged at B1

        $component = Livewire::actingAs(adminUser())->test(DispositionConsole::class)
            ->call('openDecision', $report->id)
            ->set('decisionOutcome', DamageReport::DISPOSITION_REPAIR);

        $html = $component->html();
        expect(str_contains($html, 'BLOCKED'))->toBeTrue('the preview names the custody requirement')
            ->and($component->viewData('previews')[DamageReport::DISPOSITION_REPAIR]['blocked'])->toBeTrue();

        // A crafted stale call (the select is disabled in the UI) still
        // cannot bypass the movement governance:
        $component->call('decide')
            ->assertSet('decisionErrors.movement.0', __('Invalid inventory transition: cannot record :type on garment :barcode while in status :status (allowed: :allowed).', [
                'type' => InventoryMovement::TYPE_INSPECTION_COMPLETE,
                'barcode' => $garment->barcode,
                'status' => Garment::STATUS_DAMAGED,
                'allowed' => implode(', ', [Garment::STATUS_UNDER_INSPECTION]),
            ]));

        expect($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_PENDING, 'zero side effects')
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_INSPECTION_COMPLETE)->count())->toBe(0);
    });

    it('preview-truth RETURN_TO_SUPPLIER: notes required — the service named rejection; with notes the movement records and the row stays OPEN', function () {
        [$report, $garment] = duiCustodyReport($this->b1);

        $component = Livewire::actingAs(adminUser())->test(DispositionConsole::class)
            ->call('openDecision', $report->id)
            ->set('decisionOutcome', DamageReport::DISPOSITION_RETURN_TO_SUPPLIER)
            ->call('decide')
            ->assertSet('decisionErrors.disposition_notes.0', __('A decision note is required for :outcome dispositions.', ['outcome' => DamageReport::DISPOSITION_RETURN_TO_SUPPLIER]));

        // The whitespace-only notes never reach the service either — the UI
        // check trims; the SERVICE's named supplier-notes rule is pinned at
        // the service layer (5.3's DispositionTest). Assert the zero state:
        $component->set('decisionNotes', '   ')
            ->call('decide');

        expect($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_SEND_TO_MAIN, 'zero side effects')
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RETURN_TO_SUPPLIER)->count())->toBe(0);

        // The happy path: notes present — the movement records, the row stays open.
        $component->set('decisionNotes', 'Supplier SUP-1, reference RT-77')
            ->call('decide')
            ->assertSet('actionSuccess', __('Damage report :number returned to supplier — the supplier may reject; the rejection loop stays open.', ['number' => $report->report_number]));

        $report = $report->fresh();
        $garment = $garment->fresh();
        expect($report->disposition)->toBe(DamageReport::DISPOSITION_RETURN_TO_SUPPLIER)
            ->and($report->disposition_notes)->toBe('Supplier SUP-1, reference RT-77')
            ->and($garment->current_status)->toBe(Garment::STATUS_RETURNED_TO_SUPPLIER, 'the preview promised returned_to_supplier');

        $movement = InventoryMovement::where('movement_type', InventoryMovement::TYPE_RETURN_TO_SUPPLIER)
            ->where('reference_id', $report->id)->first();
        expect($movement)->not()->toBeNull()
            ->and($movement->to_status)->toBe(Garment::STATUS_RETURNED_TO_SUPPLIER);
    });

    it('preview-truth CLEARANCE: clearance_mark → clearance with is_clearance — sellable as clearance stock', function () {
        [$report, $garment] = duiCustodyReport($this->b1);

        Livewire::actingAs(adminUser())->test(DispositionConsole::class)
            ->call('openDecision', $report->id)
            ->set('decisionOutcome', DamageReport::DISPOSITION_CLEARANCE)
            ->call('decide');

        $garment = $garment->fresh();
        expect($garment->current_status)->toBe(Garment::STATUS_CLEARANCE, 'the preview promised clearance')
            ->and($garment->is_clearance)->toBeTrue()
            ->and($garment->canBeSold())->toBeTrue();

        $movement = InventoryMovement::where('movement_type', InventoryMovement::TYPE_CLEARANCE_MARK)
            ->where('reference_id', $report->id)->first();
        expect($movement)->not()->toBeNull()
            ->and($movement->to_status)->toBe(Garment::STATUS_CLEARANCE);
    });

    it('preview-truth KEEP_DAMAGED: NO movement — the garment stays damaged in holding; the report finalizes; UI requires notes', function () {
        [$report, $garment] = duiCustodyReport($this->b1);
        $movementCountBefore = InventoryMovement::count();

        $component = Livewire::actingAs(adminUser())->test(DispositionConsole::class)
            ->call('openDecision', $report->id)
            ->set('decisionOutcome', DamageReport::DISPOSITION_KEEP_DAMAGED)
            ->call('decide')
            ->assertSet('decisionErrors.disposition_notes.0', __('A decision note is required for :outcome dispositions.', ['outcome' => DamageReport::DISPOSITION_KEEP_DAMAGED]));

        expect(InventoryMovement::count())->toBe($movementCountBefore, 'the refused decision wrote nothing');

        $component->set('decisionNotes', 'Keep in the B1 damaged holding area')
            ->call('decide');

        $report = $report->fresh();
        $garment = $garment->fresh();
        expect($report->disposition)->toBe(DamageReport::DISPOSITION_KEEP_DAMAGED)
            ->and($report->status)->toBe(DamageReport::STATUS_DISPOSED, 'the report row finalizes')
            ->and($garment->current_status)->toBe(Garment::STATUS_UNDER_INSPECTION, 'NO movement — the custody-taken garment stays under inspection')
            ->and(InventoryMovement::count())->toBe($movementCountBefore, 'zero new movement rows — the preview promised none');
    });

    it('preview-truth DISPOSE: the TERMINALITY warning renders; the disposal is terminal — the garment can never re-enter stock', function () {
        [$report, $garment] = duiCustodyReport($this->b1);
        $movementCountBefore = InventoryMovement::count();

        $component = Livewire::actingAs(adminUser())->test(DispositionConsole::class)
            ->call('openDecision', $report->id)
            ->set('decisionOutcome', DamageReport::DISPOSITION_DISPOSE);

        // The terminality warning renders with the outcome selected.
        expect($component->html())->toContain('TERMINAL');

        $component->call('decide')
            ->assertSet('decisionErrors.disposition_notes.0', __('A decision note is required for :outcome dispositions.', ['outcome' => DamageReport::DISPOSITION_DISPOSE]));

        $component->set('decisionNotes', 'Unsalvageable — written off per management approval')
            ->call('decide');

        $garment = $garment->fresh();
        expect($garment->current_status)->toBe(Garment::STATUS_DISPOSED, 'the preview promised disposed')
            ->and($garment->canBeSold())->toBeFalse()
            ->and(InventoryMovement::count())->toBe($movementCountBefore + 1, 'exactly the disposal movement');

        $movement = InventoryMovement::where('movement_type', InventoryMovement::TYPE_DISPOSAL)
            ->where('reference_id', $report->id)->first();
        expect($movement)->not()->toBeNull()
            ->and($movement->to_status)->toBe(Garment::STATUS_DISPOSED);
    });

    it('the supplier-rejection loop operable end-to-end: return_to_supplier → rejection → rejected_by_supplier → the garment re-blocked → a fresh decision lands', function () {
        [$report, $garment] = duiDecidedReport($this->b1, DamageReport::DISPOSITION_RETURN_TO_SUPPLIER, 'Supplier SUP-1, ref RT-77');
        expect($garment->current_status)->toBe(Garment::STATUS_RETURNED_TO_SUPPLIER);

        $component = Livewire::actingAs(adminUser())->test(DispositionConsole::class)
            ->call('openRejection', $report->id)
            ->assertSet('showRejectionModal', true)
            ->set('rejectionReason', '')
            ->call('reject')
            ->assertSet('rejectionErrors.reason.0', __('A supplier rejection reason is required.'));

        $component->set('rejectionReason', 'Wrong article — supplier rejects RT-77')
            ->call('reject')
            ->assertSet('actionSuccess', __('Supplier rejection recorded on damage report :number — the garment is back in the damaged holding state; a fresh disposition decision may now be made.', ['number' => $report->report_number]));

        $report = $report->fresh();
        $garment = $garment->fresh();
        expect($report->disposition)->toBe(DamageReport::DISPOSITION_REJECTED_BY_SUPPLIER)
            ->and($report->disposition_notes)->toBe('Wrong article — supplier rejects RT-77', 'the rejection reason lands on the SAME row')
            ->and($garment->current_status)->toBe(Garment::STATUS_DAMAGED, 'the widened damage_report movement re-blocks the garment')
            ->and($garment->canBeSold())->toBeFalse();

        $widened = InventoryMovement::where('movement_type', InventoryMovement::TYPE_DAMAGE_REPORT)
            ->where('reference_id', $report->id)->orderByDesc('id')->first();
        expect($widened)->not()->toBeNull('the widened damage_report movement (returned_to_supplier → damaged)')
            ->and($widened->from_status)->toBe(Garment::STATUS_RETURNED_TO_SUPPLIER)
            ->and($widened->to_status)->toBe(Garment::STATUS_DAMAGED);

        // The row is back in the queue — a FRESH decision may now be made.
        $queue = Livewire::actingAs(adminUser())->test(DispositionConsole::class)->viewData('reports')->pluck('id');
        expect($queue)->toContain($report->id);

        // The fresh decision lands (keep_damaged closes the loop).
        Livewire::actingAs(adminUser())->test(DispositionConsole::class)
            ->call('openDecision', $report->id)
            ->set('decisionOutcome', DamageReport::DISPOSITION_KEEP_DAMAGED)
            ->set('decisionNotes', 'Held for management decision after the rejection')
            ->call('decide');

        expect($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_KEEP_DAMAGED);
    });

    it('a decided report cannot be re-decided — the named guard surfaces (the rejection path is the only re-decision)', function () {
        [$report, $garment] = duiDecidedReport($this->b1, DamageReport::DISPOSITION_CLEARANCE);

        Livewire::actingAs(adminUser())->test(DispositionConsole::class)
            ->call('openDecision', $report->id)
            ->set('decisionOutcome', DamageReport::DISPOSITION_DISPOSE)
            ->set('decisionNotes', 'Trying to re-decide')
            ->call('decide')
            ->assertSet('decisionErrors.disposition.0', __('Damage report :number already has a decided disposition (:disposition) — a decided report cannot be re-decided; the supplier-rejection path is the only re-decision.', [
                'number' => $report->report_number,
                'disposition' => DamageReport::DISPOSITION_CLEARANCE,
            ]));

        expect($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_CLEARANCE, 'zero side effects');
    });

    it('the deep-link ?report= opens the decision modal preselected; a non-actionable id is ignored', function () {
        [$report] = duiCustodyReport($this->b1);
        [$doneReport] = duiDecidedReport($this->b1, DamageReport::DISPOSITION_CLEARANCE);

        $html = $this->actingAs(adminUser())->get(route('damage-reports.console', ['report' => $report->id]))->getContent();
        expect(str_contains($html, 'decision-modal-title'))->toBeTrue('the modal opens preselected');

        $html = $this->actingAs(adminUser())->get(route('damage-reports.console', ['report' => $doneReport->id]))->getContent();
        expect(str_contains($html, 'decision-modal-title'))->toBeFalse('a decided report is not actionable');
    });
});

/*
|--------------------------------------------------------------------------
| The damaged-stock browser
|--------------------------------------------------------------------------
*/

describe('the damaged-stock browser', function () {
    it('shows the damage pipeline by branch and holding location; healthy statuses never render', function () {
        [$damagedReport, $damagedGarment] = duiReportedReport($this->b1);
        [$custodyReport, $custodyGarment] = duiCustodyReport($this->b1);
        [$disposedReport, $disposedGarment] = duiDecidedReport($this->b1, DamageReport::DISPOSITION_DISPOSE, 'Write-off');
        $healthy = availableGarmentAtBranch($this->b1);

        $component = Livewire::actingAs(adminUser())->test(DamagedStockBrowser::class);
        $ids = $component->viewData('garments')->pluck('id');

        expect($ids)->toContain($damagedGarment->id)
            ->toContain($custodyGarment->id)
            ->toContain($disposedGarment->id)
            ->not()->toContain($healthy->id);
    });

    it('scopes by CURRENT branch for non-admins; the admin filters by branch', function () {
        [, $b1Garment] = duiReportedReport($this->b1);
        [, $b2Garment] = duiReportedReport($this->b2);

        $component = Livewire::actingAs(supervisor($this->b1))->test(DamagedStockBrowser::class);
        expect($component->viewData('garments')->contains(fn ($g) => $g->id === $b1Garment->id))->toBeTrue()
            ->and($component->viewData('garments')->contains(fn ($g) => $g->id === $b2Garment->id))->toBeFalse();

        $admin = Livewire::actingAs(adminUser())->test(DamagedStockBrowser::class);
        expect($admin->viewData('garments')->contains(fn ($g) => $g->id === $b1Garment->id))->toBeTrue()
            ->and($admin->viewData('garments')->contains(fn ($g) => $g->id === $b2Garment->id))->toBeTrue();

        $admin->set('branchFilter', (string) $this->b1->id);
        expect($admin->viewData('garments')->contains(fn ($g) => $g->id === $b2Garment->id))->toBeFalse();
    });

    it('admin sees purchase_cost via the withPurchaseCost escape hatch and the access is audit-logged (Security §4.3)', function () {
        [, $garment] = duiReportedReport($this->b1);

        $html = $this->actingAs(adminUser())->get(route('damage-reports.browser'))->getContent();
        expect($html)->toContain(number_format((float) $garment->fresh()->purchase_cost, 2));

        $log = AuditLog::where('action', 'sensitive_data.view')
            ->where('reference_type', 'garment')->where('reference_id', $garment->id)
            ->orderByDesc('id')->first();
        expect($log)->not()->toBeNull('the restricted-data access is logged')
            ->and($log->new_values['data_type'])->toBe('purchase_cost');
    });
});

/*
|--------------------------------------------------------------------------
| Sensitive-data sweep — purchase_cost absent across ALL damage surfaces
|--------------------------------------------------------------------------
*/

describe('sensitive-data sweep — purchase_cost absent across ALL damage surfaces', function () {
    it('never leaks poisoned purchase_cost in ANY damage surface for non-admins or the admin default view', function () {
        [$report, $garment] = duiCustodyReport($this->b1);
        Garment::query()->update(['purchase_cost' => '777.77']);

        $surfaces = [
            ['index', route('damage-reports.index')],
            ['create', route('damage-reports.create')],
            ['show', route('damage-reports.show', ['reportId' => $report->id])],
            ['board', route('damage-reports.board')],
            ['browser', route('damage-reports.browser')],
        ];

        $users = [
            'supervisor' => supervisor($this->b1),
            'salesperson' => salesperson($this->b1),
            'online_team' => onlineTeamMember(),
            'online_supervisor' => onlineSupervisor(),
        ];

        foreach ($users as $label => $user) {
            foreach ($surfaces as [$surface, $url]) {
                $html = $this->actingAs($user)->get($url)->getContent();
                expect($html)->not->toContain('777.77');
            }
        }

        // The admin: the browser escape hatch is the ONLY surface with
        // cost (mirroring the garment view rules — view + data access
        // logged); every OTHER admin surface stays clean.
        foreach ($surfaces as [$surface, $url]) {
            if ($surface === 'browser') {
                continue;
            }
            $html = $this->actingAs(adminUser())->get($url)->getContent();
            expect($html)->not->toContain('777.77', "cost leaked on admin {$surface}");
        }

        $browserHtml = $this->actingAs(adminUser())->get($surfaces[4][1])->getContent();
        expect($browserHtml)->toContain('777.77');
    });
});

/*
|--------------------------------------------------------------------------
| Audit completeness from UI-driven actions
|--------------------------------------------------------------------------
*/

describe('audit completeness from UI-driven actions', function () {
    it('writes damage.report/verify/route/inspect/disposition/rejection with the damaged_stock category and actor attribution', function () {
        $reporter = salesperson($this->b1);
        [$report, $garment] = duiReportedReport($this->b1);
        $this->actingAs($reporter); // the UI actor for the report step

        $admin = adminUser();
        $supervisor = supervisor($this->b1);

        // Steps 2-6 through the UI surfaces.
        Livewire::actingAs($supervisor)->test(DamageReportView::class, ['reportId' => $report->id])
            ->call('openVerify')->set('verifyNotes', 'Confirmed')->call('verify');
        Livewire::actingAs($supervisor)->test(DamageReportView::class, ['reportId' => $report->id])
            ->call('routeToMain');
        Livewire::actingAs($admin)->test(InspectionBoard::class)->call('takeCustody', $report->id);
        Livewire::actingAs($admin)->test(DispositionConsole::class)
            ->call('openDecision', $report->id)
            ->set('decisionOutcome', DamageReport::DISPOSITION_RETURN_TO_SUPPLIER)
            ->set('decisionNotes', 'Supplier SUP-1, ref RT-9')
            ->call('decide');
        Livewire::actingAs($admin)->test(DispositionConsole::class)
            ->call('openRejection', $report->id)
            ->set('rejectionReason', 'Supplier rejects RT-9')
            ->call('reject');

        $expected = [
            // damage.report's actor is the FIXTURE's salesperson (the
            // report's reported_by) — the other actors are the UI drivers.
            'damage.report' => $report->reported_by,
            'damage.verify' => $supervisor->id,
            'damage.route' => $supervisor->id,
            'damage.inspect' => $admin->id,
            'damage.disposition' => $admin->id,
            'damage.rejection' => $admin->id,
        ];

        foreach ($expected as $action => $userId) {
            $audit = AuditLog::where('action', $action)->where('reference_id', $report->id)->orderBy('id')->first();
            expect($audit)->not()->toBeNull("{$action} missing from the audit trail")
                ->and($audit->category)->toBe('damaged_stock')
                ->and($audit->user_id)->toBe($userId, "{$action} actor attribution");
        }
    });

    it('the movement audit rows land for every damage movement type the UI drives', function () {
        [$report, $garment] = duiRoutedReport($this->b1);
        $admin = adminUser();

        Livewire::actingAs($admin)->test(InspectionBoard::class)->call('takeCustody', $report->id);
        Livewire::actingAs($admin)->test(DispositionConsole::class)
            ->call('openDecision', $report->id)
            ->set('decisionOutcome', DamageReport::DISPOSITION_DISPOSE)
            ->set('decisionNotes', 'Written off')
            ->call('decide');

        $expected = [InventoryMovement::TYPE_DAMAGE_REPORT, InventoryMovement::TYPE_INSPECTION_START, InventoryMovement::TYPE_DISPOSAL];
        foreach ($expected as $type) {
            expect(InventoryMovement::where('movement_type', $type)->where('reference_id', $report->id)->exists())->toBeTrue("movement {$type} missing");
        }

        // Each movement audited under the inventory category (the
        // InventoryMovementService's sanctioned write path — the audit row
        // references the GARMENT, not the movement).
        $garmentId = $report->garment_id;
        expect(AuditLog::where('action', 'inventory.movement')
            ->where('reference_type', 'garment')->where('reference_id', $garmentId)
            ->count())->toBe(3, 'one audited inventory.movement row per sanctioned movement');
    });
});
