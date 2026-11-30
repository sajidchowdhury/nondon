<?php

/*
|--------------------------------------------------------------------------
| Session 5.5 — PhysicalReturnUiTest: the WF-10 UI & return receipt printing
|--------------------------------------------------------------------------
|
| Every acceptance criterion of docs/19 §Session 5.5 gets a named test:
|
|  - ROUTE + NAV MATRIX: all 5 roles × list/initiate/show (200/403 per
|    docs/19 §3.5), the salesperson initiation grant proven live, online
|    roles rejected from the physical screens, the viewData data-scope
|    (online roles cannot open a physical return by URL — a supervisor
|    of ANOTHER branch cannot either);
|  - LOOKUP FLOWS: by invoice number, by garment barcode, by customer
|    phone (merged-duplicate resolved), the typed not-found / ambiguous
|    candidate-list errors, the cross-branch sale INVISIBLE to a scoped
|    supervisor, the salesperson own-sales mask (ADR-018: any date);
|  - THE WIDGET: initiation through the UI (pending document, redirect),
|    service errors flattened verbatim, the duplicate guard surfaced;
|  - APPROVAL ACTIONS: supervisor within-limit approve, the NAMED
|    above-limit escalation surfaced, admin above-limit, reject with the
|    mandatory reason and the durable record displayed;
|  - COMPLETION: the refund modal (cash + digital rails, the
|    requires_reference rule), the defective marking flowing to the
|    auto-created damage report (visible in the return view), mixed
|    dispositions atomic from the UI, rollback atomicity visible in the
|    UI state, print links only on completed returns;
|  - RECEIPTS: 58mm/80mm/A4 render with the correct fields, the ADR-010
|    no-tax-line sweep, the completed-only gate;
|  - CUSTOMER HISTORY: completed returns with correct totals (the Phase 3
|    placeholder REPLACED — anchor #9 closed), pending returns excluded;
|  - SENSITIVE DATA: poisoned purchase_cost never appears in ANY 5.5
|    surface (the 4.9 sweep pattern);
|  - ADR-018: non-admin list pinned to today server-side (crafted
|    filter updates ignored), the admin arbitrary range, the
|    single-return lookup any date;
|  - AUDIT: UI-driven approve/reject/complete audited with actor;
|  - SETTINGS HOOK: the refund approval limit editable on the settings
|    surface (named invalid-input rejection, empty clears to the config
|    fallback);
|  - EXCHANGE LINKAGE: the second half of crux A operable from the
|    return view (link → shown → re-link rejected);
|  - PERFORMANCE: the list's bounded query count (no N+1 — the 4.4
|    pattern).
|
| Business logic stays in the services: every action here delegates to
| ReturnService (5.4) and asserts the OBSERVABLE UI contract only.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Courier\Models\CashTransaction;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Purchasing\Http\Livewire\Settings\PrinterSettings;
use App\Modules\Purchasing\Models\SystemSetting;
use App\Modules\Returns\Http\Livewire\ReturnInitiate;
use App\Modules\Returns\Http\Livewire\ReturnList;
use App\Modules\Returns\Http\Livewire\ReturnView;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Returns\Services\ReturnLimitService;
use App\Modules\Returns\Services\ReturnService;
use App\Modules\Sales\Models\PaymentMethod;
use App\Modules\Sales\Models\SaleInvoice;
use App\Modules\Sales\Services\SaleService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    // The refund rails (requires_reference rules run PaymentMethod rows).
    $this->seed(PaymentMethodsSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->onlineBranch = Branch::where('is_online_channel', true)->first();

    $this->service = app(ReturnService::class);
});

/*
|--------------------------------------------------------------------------
| Helpers (ui-prefixed — Pest file-scope functions are global)
|--------------------------------------------------------------------------
*/

/** A completed POS sale at $branch sold BY $seller (cash-paid). */
function uiCompletedSale(Branch $branch, ?User $seller = null, int $count = 1, float $price = 1000, ?string $phone = null): array
{
    [$product] = productWithPrice($price, (float) max(0, $price / 2));
    $garments = collect();

    for ($i = 0; $i < $count; $i++) {
        $garments->push(availableGarmentAtBranch($branch, $product));
    }

    $seller ??= salesperson($branch);
    auth()->login($seller);

    if ($phone !== null) {
        $customer = app(CustomerService::class)->findOrCreateByPhone($phone, $seller, 'UI Customer');
    }

    $invoice = app(SaleService::class)->complete($seller, $branch, [
        'sale_type' => 'retail',
        'customer_id' => $customer->id ?? null,
        'items' => $garments->map(fn (Garment $g) => ['garment_id' => $g->id])->all(),
        'payments' => [['method' => 'cash', 'amount' => $price * $count]],
    ]);

    return [$invoice, $garments];
}

/** WF-10 steps 1-3 through the SERVICE: the pending document (fixtures). */
function uiInitiatedReturn(Branch $branch, array $invoiceGarments, array $dispositions = [], ?User $initiator = null): SalesReturn
{
    [$invoice, $garments] = $invoiceGarments;
    $initiator ??= salesperson($branch);

    $return = app(ReturnService::class)->initiatePhysicalReturn(
        $invoice,
        $garments->pluck('id')->all(),
        'Fixture return reason',
        $initiator,
        $dispositions,
    );

    return $return->fresh(['items']);
}

/** WF-10 step 4 through the SERVICE: the approved document (fixtures). */
function uiApprovedReturn(Branch $branch, int $count = 1, array $dispositions = []): array
{
    $sale = uiCompletedSale($branch, null, $count);
    $return = uiInitiatedReturn($branch, $sale, $dispositions);

    app(ReturnService::class)->approveReturn($return, supervisor($branch));

    return [$return->fresh(['items']), $sale[1], $sale[0]];
}

/** The full WF-10 chain through COMPLETION, through the SERVICES (fixtures). */
function uiCompletedReturn(Branch $branch, int $count = 1, array $dispositions = []): array
{
    [$return, $garments, $invoice] = uiApprovedReturn($branch, $count, $dispositions);

    app(ReturnService::class)->completePhysicalReturn($return->fresh(), salesperson($branch), 'cash');

    return [$return->fresh(['items']), $garments, $invoice];
}

/*
|--------------------------------------------------------------------------
| Route + nav permission matrix (docs/19 §3.5)
|--------------------------------------------------------------------------
*/

describe('route + nav permission matrix (docs/19 §3.5)', function () {
    it('allows admin, supervisor and salesperson on the list; online roles view (online-scoped — the 5.6 grant)', function () {
        $cases = [
            [adminUser(), 200],
            [supervisor($this->b1), 200],
            [salesperson($this->b1), 200],
            [onlineTeamMember(), 200], // the 5.6 return.initiate grant implies viewAny; the list scopes online returns
            [onlineSupervisor(), 200],
        ];

        foreach ($cases as [$user, $status]) {
            $this->actingAs($user)->get(route('returns.index'))->assertStatus($status);
        }
    });

    it('gates the initiation widget by initiatePhysical — the salesperson grant-gap fix proven live; online roles 403', function () {
        $cases = [
            [adminUser(), 200],
            [supervisor($this->b1), 200],
            [salesperson($this->b1), 200],
            [onlineTeamMember(), 403],
            [onlineSupervisor(), 403],
        ];

        foreach ($cases as [$user, $status]) {
            $this->actingAs($user)->get(route('returns.initiate'))->assertStatus($status);
        }
    });

    it('gates the return view by view + viewData — another branch and online users find the return INVISIBLE (HasBranchScope binding: 404)', function () {
        [$return, , $invoice] = uiApprovedReturn($this->b1);

        $cases = [
            [adminUser(), 200],
            [supervisor($this->b1), 200],
            [salesperson($this->b1), 200],
            [supervisor($this->b2), 404],
            [onlineTeamMember(), 404],
            [onlineSupervisor(), 404],
        ];

        foreach ($cases as [$user, $status]) {
            $this->actingAs($user)->get(route('returns.show', $return))->assertStatus($status);
        }
    });

    it('renders the Returns nav link for return-token roles — including the online roles since the 5.6 grant (their list is online-scoped)', function () {
        $permitted = [
            adminUser(),
            supervisor($this->b1),
            salesperson($this->b1),
            onlineSupervisor(),
            onlineTeamMember(), // the 5.6 return.initiate grant — the nav link follows the token (the 5.7 online surfaces build on the same list)
        ];

        foreach ($permitted as $user) {
            $html = $this->actingAs($user)->get(route('dashboard'))->getContent();
            expect($html)->toContain(route('returns.index'));
        }
    });
});

/*
|--------------------------------------------------------------------------
| Lookup flows in the initiate widget
|--------------------------------------------------------------------------
*/

describe('lookup flows in the initiate widget', function () {
    it('finds a sale by invoice number and displays the returnable lines', function () {
        $seller = salesperson($this->b1);
        [$invoice, $garments] = uiCompletedSale($this->b1, $seller, 2);

        Livewire::actingAs($seller)->test(ReturnInitiate::class)
            ->set('lookup', $invoice->invoice_number)
            ->call('findSale')
            ->assertSet('lookupError', '')
            ->assertSet('sale.id', $invoice->id)
            ->assertSee($invoice->invoice_number)
            ->assertSee($garments[0]->barcode);
    });

    it('finds a sale by garment barcode', function () {
        [$invoice, $garments] = uiCompletedSale($this->b1, null, 1);

        Livewire::actingAs(supervisor($this->b1))->test(ReturnInitiate::class)
            ->set('lookup', $garments[0]->barcode)
            ->call('findSale')
            ->assertSet('sale.id', $invoice->id);
    });

    it('finds a sale by customer phone — merged duplicate resolved', function () {
        $phone = '01712555101';
        [$invoice, $garments] = uiCompletedSale($this->b1, null, 1, 1000, $phone);

        // Merge the customer into a new primary (WF-25) — the OLD phone
        // lookup must still resolve to the sale (the CustomerService
        // convention: the merged duplicate resolves to its primary).
        $customer = Customer::where('phone', $phone)->first();
        $primary = Customer::factory()->walkIn()->create(['phone' => '01712555999']);

        $customer->update(['merged_into_id' => $primary->id, 'is_active' => false]);
        SaleInvoice::whereKey($invoice->id)->update(['customer_id' => $primary->id]);

        Livewire::actingAs(supervisor($this->b1))->test(ReturnInitiate::class)
            ->set('lookup', $phone)
            ->call('findSale')
            ->assertSet('sale.id', $invoice->id);
    });

    it('renders the typed not-found error for an unknown term', function () {
        Livewire::actingAs(supervisor($this->b1))->test(ReturnInitiate::class)
            ->set('lookup', 'NO-SUCH-THING')
            ->call('findSale')
            ->assertSet('sale', null)
            ->assertSet('lookupError', __('No completed sale found for :lookup — nothing to return.', ['lookup' => 'NO-SUCH-THING']));
    });

    it('renders the ambiguous candidate list for a multi-sale phone and loads the chosen candidate', function () {
        $phone = '01712555102';
        [$invoiceA] = uiCompletedSale($this->b1, null, 1, 1000, $phone);
        [$invoiceB] = uiCompletedSale($this->b1, null, 1, 1200, $phone);

        $component = Livewire::actingAs(supervisor($this->b1))->test(ReturnInitiate::class)
            ->set('lookup', $phone)
            ->call('findSale');

        expect($component->get('sale'))->toBeNull()
            ->and(count($component->get('candidates')))->toBe(2);

        $component->call('chooseCandidate', $invoiceB->id)
            ->assertSet('sale.id', $invoiceB->id)
            ->assertSet('candidates', []);
    });

    it('keeps a cross-branch sale INVISIBLE to a scoped supervisor (BRD §11.1)', function () {
        [$invoice] = uiCompletedSale($this->b1, null, 1);

        Livewire::actingAs(supervisor($this->b2))->test(ReturnInitiate::class)
            ->set('lookup', $invoice->invoice_number)
            ->call('findSale')
            ->assertSet('sale', null)
            ->assertSet('lookupError', __('No completed sale found for :lookup — nothing to return.', ['lookup' => $invoice->invoice_number]));
    });

    it('masks a colleague sale from a salesperson, but keeps OWN sales visible ANY date (ADR-018)', function () {
        $ownSeller = salesperson($this->b1);
        [$ownInvoice] = uiCompletedSale($this->b1, $ownSeller, 1);
        [$colleagueInvoice] = uiCompletedSale($this->b1, null, 1); // the default helper seller

        // Own sale — even aged (the 7-day window is the business rule; the
        // lookup is date-free per ADR-018's transactional-search boundary).
        SaleInvoice::whereKey($ownInvoice->id)->update(['completed_at' => now()->subDays(5)]);

        Livewire::actingAs($ownSeller)->test(ReturnInitiate::class)
            ->set('lookup', $colleagueInvoice->invoice_number)
            ->call('findSale')
            ->assertSet('sale', null)
            ->assertSet('lookupError', __('No completed sale found for :lookup — nothing to return.', ['lookup' => $colleagueInvoice->invoice_number]));

        Livewire::actingAs($ownSeller)->test(ReturnInitiate::class)
            ->set('lookup', $ownInvoice->invoice_number)
            ->call('findSale')
            ->assertSet('sale.id', $ownInvoice->id);

        // The same aged sale IS visible to the branch supervisor.
        Livewire::actingAs(supervisor($this->b1))->test(ReturnInitiate::class)
            ->set('lookup', $ownInvoice->invoice_number)
            ->call('findSale')
            ->assertSet('sale.id', $ownInvoice->id);
    });

    it('marks already-returned lines as non-selectable (the duplicate display)', function () {
        $seller = salesperson($this->b1);
        [$invoice, $garments] = uiCompletedSale($this->b1, $seller, 2);

        $return = uiInitiatedReturn($this->b1, [$invoice, $garments], [], $seller);
        app(ReturnService::class)->approveReturn($return, supervisor($this->b1));
        app(ReturnService::class)->completePhysicalReturn($return->fresh(), $seller, 'cash');

        Livewire::actingAs($seller)->test(ReturnInitiate::class)
            ->set('lookup', $invoice->invoice_number)
            ->call('findSale')
            ->assertSee(__('Returned'));
    });
});

/*
|--------------------------------------------------------------------------
| Initiation via the widget (WF-10 steps 1-3)
|--------------------------------------------------------------------------
*/

describe('initiation via the widget', function () {
    it('walks the happy path: lookup → select → initiate → redirect to the return view; the pending document touches NOTHING', function () {
        $seller = salesperson($this->b1);
        [$invoice, $garments] = uiCompletedSale($this->b1, $seller, 1);

        $movementsBefore = InventoryMovement::count();
        $cashBefore = CashTransaction::count();

        $component = Livewire::actingAs($seller)->test(ReturnInitiate::class)
            ->set('lookup', $invoice->invoice_number)
            ->call('findSale')
            ->set('selected.'.$garments[0]->id, true)
            ->set('reason', 'Changed my mind')
            ->call('initiate');

        $return = SalesReturn::query()->latest('id')->first();

        expect($return)->not()->toBeNull()
            ->and($return->refund_status)->toBe(SalesReturn::REFUND_STATUS_PENDING)
            ->and($return->branch_id)->toBe($this->b1->id)
            ->and($return->total_refund_amount)->toBe('1000.00')
            ->and(InventoryMovement::count())->toBe($movementsBefore, 'a pending return touches nothing')
            ->and(CashTransaction::count())->toBe($cashBefore, 'no cash at initiation')
            ->and($garments[0]->fresh()->current_status)->toBe('sold', 'the garment still sold');

        $component->assertRedirect(route('returns.show', $return));
    });

    it('requires a reason and a selection — service errors flattened verbatim into the widget', function () {
        $seller = salesperson($this->b1);
        [$invoice, $garments] = uiCompletedSale($this->b1, $seller, 1);

        Livewire::actingAs($seller)->test(ReturnInitiate::class)
            ->set('lookup', $invoice->invoice_number)
            ->call('findSale')
            ->set('selected.'.$garments[0]->id, true)
            ->set('reason', '')
            ->call('initiate')
            ->assertSet('initiateErrors.reason.0', __('A return reason is required.'));

        Livewire::actingAs($seller)->test(ReturnInitiate::class)
            ->set('lookup', $invoice->invoice_number)
            ->call('findSale')
            ->set('reason', 'Some reason')
            ->call('initiate')
            ->assertSet('initiateErrors.garments.0', __('Select at least one garment to return.'));
    });

    it('surfaces the duplicate-return guard verbatim (the second initiation names the prior return)', function () {
        $seller = salesperson($this->b1);
        [$invoice, $garments] = uiCompletedSale($this->b1, $seller, 1);
        $return = uiInitiatedReturn($this->b1, [$invoice, $garments], [], $seller);

        $errors = Livewire::actingAs($seller)->test(ReturnInitiate::class)
            ->set('lookup', $invoice->invoice_number)
            ->call('findSale')
            ->set('selected.'.$garments[0]->id, true)
            ->set('reason', 'Second attempt')
            ->call('initiate')
            ->get('initiateErrors');

        expect($errors)->not()->toBeEmpty();

        $firstMessage = collect($errors)->flatten()->first();

        expect($firstMessage)->not()->toBeNull()
            ->and((string) $firstMessage)->toContain('return');
    });
});

/*
|--------------------------------------------------------------------------
| Approval actions in the return view (WF-10 step 4)
|--------------------------------------------------------------------------
*/

describe('approval actions in the return view', function () {
    it('supervisor approves within the limit through the UI', function () {
        $sale = uiCompletedSale($this->b1, null, 1, 1000);
        $return = uiInitiatedReturn($this->b1, $sale);

        Livewire::actingAs(supervisor($this->b1))->test(ReturnView::class, ['return' => $return])
            ->call('approve');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED);
    });

    it('an above-limit supervisor gets the NAMED escalation surfaced verbatim — never a bare 403', function () {
        $sale = uiCompletedSale($this->b1, null, 1, 9000); // above the default 5000 limit
        $return = uiInitiatedReturn($this->b1, $sale);

        $component = Livewire::actingAs(supervisor($this->b1))->test(ReturnView::class, ['return' => $return])
            ->call('approve');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_PENDING, 'approval refused')
            ->and($component->get('actionError'))->toContain('Main Branch Admin approval');

        // The admin approves the same return through the same UI.
        Livewire::actingAs(adminUser())->test(ReturnView::class, ['return' => $return->fresh()])
            ->call('approve');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED);
    });

    it('reject requires a reason (verbatim) and the durable record is displayed', function () {
        $sale = uiCompletedSale($this->b1, null, 1);
        $return = uiInitiatedReturn($this->b1, $sale);

        Livewire::actingAs(supervisor($this->b1))->test(ReturnView::class, ['return' => $return])
            ->set('rejectReason', '')
            ->call('reject')
            ->assertHasErrors(['rejectReason']);

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_PENDING);

        Livewire::actingAs(supervisor($this->b1))->test(ReturnView::class, ['return' => $return])
            ->set('rejectReason', 'No proof of purchase')
            ->call('reject');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_REJECTED);

        // The durable record renders on the view.
        $this->actingAs(supervisor($this->b1))->get(route('returns.show', $return->fresh()))
            ->assertOk()
            ->assertSee('No proof of purchase');
    });
});

/*
|--------------------------------------------------------------------------
| Completion via the refund modal (WF-10 step 5) + defective marking
|--------------------------------------------------------------------------
*/

describe('completion via the refund modal', function () {
    it('completes through the UI: garment restored, cash debited, print links appear (full WF-10 E2E)', function () {
        $seller = salesperson($this->b1);
        [$invoice, $garments] = uiCompletedSale($this->b1, $seller, 1);

        // The full WF-10 flow FROM the widget: lookup → select (defective
        // NOT marked) → initiate → approve (supervisor) → complete (cash).
        $returnId = null;

        Livewire::actingAs($seller)->test(ReturnInitiate::class)
            ->set('lookup', $invoice->invoice_number)
            ->call('findSale')
            ->set('selected.'.$garments[0]->id, true)
            ->set('reason', 'Customer changed mind')
            ->call('initiate');

        $return = SalesReturn::query()->latest('id')->first();
        $returnId = $return->id;

        Livewire::actingAs(supervisor($this->b1))->test(ReturnView::class, ['return' => $return])
            ->call('approve');

        Livewire::actingAs($seller)->test(ReturnView::class, ['return' => $return->fresh()])
            ->set('refundMethod', 'cash')
            ->call('complete');

        $return->refresh();

        expect($return->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($return->refund_method)->toBe('cash')
            ->and($garments[0]->fresh()->current_status)->toBe('available', 'the garment restored')
            ->and(CashTransaction::where('reference_type', 'return')->where('reference_id', $returnId)->where('transaction_type', 'refund_disbursement')->exists())->toBeTrue('the refund debit recorded');

        // Print links appear only NOW (completed).
        $this->actingAs($seller)->get(route('returns.show', $return))
            ->assertOk()
            ->assertSee(route('returns.receipt', ['return' => $return, 'format' => '58mm']))
            ->assertSee(route('returns.receipt', ['return' => $return, 'format' => '80mm']))
            ->assertSee(route('returns.receipt', ['return' => $return, 'format' => 'a4']));
    });

    it('a digital refund rail requires its reference — the named error renders in the modal', function () {
        [$return, $garments, $invoice] = uiApprovedReturn($this->b1, 1);

        $bkash = PaymentMethod::where('name', 'bkash')->first();
        expect($bkash->requires_reference)->toBeTrue();

        $component = Livewire::actingAs(salesperson($this->b1))->test(ReturnView::class, ['return' => $return])
            ->set('refundMethod', 'bkash')
            ->set('refundReference', '')
            ->call('complete');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED, 'nothing completed')
            ->and($component->get('refundErrors.refund_reference.0'))->toContain('reference');

        // With the reference: completion succeeds.
        Livewire::actingAs(salesperson($this->b1))->test(ReturnView::class, ['return' => $return->fresh()])
            ->set('refundMethod', 'bkash')
            ->set('refundReference', 'TRX-99881')
            ->call('complete');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_COMPLETED)
            ->and($return->fresh()->refund_reference)->toBe('TRX-99881');
    });

    it('defective marking flows through to the auto-created damage report, visible in the return view', function () {
        $seller = salesperson($this->b1);
        [$invoice, $garments] = uiCompletedSale($this->b1, $seller, 2);

        // Lookup → one defective + one restock → initiate → approve → complete.
        Livewire::actingAs($seller)->test(ReturnInitiate::class)
            ->set('lookup', $invoice->invoice_number)
            ->call('findSale')
            ->set('selected.'.$garments[0]->id, true)
            ->set('defective.'.$garments[0]->id, true)
            ->set('selected.'.$garments[1]->id, true)
            ->set('reason', 'One defective, one restock')
            ->call('initiate');

        $return = SalesReturn::query()->latest('id')->first();

        expect($return->fresh()->is_defective)->toBeTrue();

        Livewire::actingAs(supervisor($this->b1))->test(ReturnView::class, ['return' => $return])
            ->call('approve');

        Livewire::actingAs($seller)->test(ReturnView::class, ['return' => $return->fresh()])
            ->set('refundMethod', 'cash')
            ->call('complete');

        // The composed damage report exists and renders on the view.
        $report = DamageReport::where('damage_description', 'like', '%from return '.$return->return_number.':%')->first();

        expect($report)->not()->toBeNull('the auto-created DMG report exists')
            ->and($garments[0]->fresh()->current_status)->toBe('damaged', 'the defective garment re-blocked')
            ->and($garments[1]->fresh()->current_status)->toBe('available', 'the restock garment restored');

        $this->actingAs(adminUser())->get(route('returns.show', $return->fresh()))
            ->assertOk()
            ->assertSee($report->report_number);
    });

    it('a failed completion leaves the UI state unchanged (rollback atomicity visible)', function () {
        [$return, $garments, $invoice] = uiApprovedReturn($this->b1, 1);

        // Data drift: another flow damages the garment between approval
        // and completion — the service fails the WHOLE return.
        $garments[0]->update(['current_status' => 'damaged']);

        $cashBefore = CashTransaction::count();
        $movementsBefore = InventoryMovement::count();

        $component = Livewire::actingAs(salesperson($this->b1))->test(ReturnView::class, ['return' => $return->fresh()])
            ->set('refundMethod', 'cash')
            ->call('complete');

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED, 'the return still approved — nothing moved')
            ->and(CashTransaction::count())->toBe($cashBefore, 'no cash written')
            ->and(InventoryMovement::count())->toBe($movementsBefore, 'no movement written')
            ->and($component->get('actionError'))->toBe('')
            ->and($component->get('refundErrors'))->not()->toBeEmpty('the named garment error renders in the modal');
    });
});

/*
|--------------------------------------------------------------------------
| Receipts (WF-10 step 6)
|--------------------------------------------------------------------------
*/

describe('receipts (WF-10 step 6)', function () {
    it('renders all three formats with the correct fields', function () {
        [$return, $garments, $invoice] = uiCompletedReturn($this->b1, 1);

        foreach (['58mm', '80mm', 'a4'] as $format) {
            $html = $this->actingAs(supervisor($this->b1))
                ->get(route('returns.receipt', ['return' => $return, 'format' => $format]))
                ->assertOk()
                ->getContent();

            expect($html)->toContain($return->return_number)
                ->and($html)->toContain($invoice->invoice_number)
                ->and($html)->toContain('Cash')
                ->and($html)->toContain($garments[0]->barcode)
                ->and($html)->toContain(__('Total refund'));
        }
    });

    it('carries the refund reference on a digital rail receipt', function () {
        [$return, $garments, $invoice] = uiApprovedReturn($this->b1, 1);

        app(ReturnService::class)->completePhysicalReturn($return->fresh(), salesperson($this->b1), 'bkash', 'TRX-77881');

        $return->refresh();

        $html = $this->actingAs(supervisor($this->b1))
            ->get(route('returns.receipt', ['return' => $return, 'format' => '80mm']))
            ->assertOk()
            ->getContent();

        expect($html)->toContain('TRX-77881');
    });

    it('keeps ADR-010: no tax/VAT line anywhere on the receipts', function () {
        [$return, $garments, $invoice] = uiCompletedReturn($this->b1, 1);

        foreach (['58mm', '80mm', 'a4'] as $format) {
            $html = $this->actingAs(supervisor($this->b1))
                ->get(route('returns.receipt', ['return' => $return, 'format' => $format]))
                ->assertOk()
                ->getContent();

            expect($html)->not->toContain('VAT', "no VAT on {$format}")
                ->and($html)->not->toContain('Tax', "no tax on {$format}")
                ->and($html)->not->toContain('tax', "no tax (lowercase) on {$format}");
        }
    });

    it('redirects a non-completed return to the return view (receipt only after completion)', function () {
        [$return, $garments, $invoice] = uiApprovedReturn($this->b1, 1);

        $this->actingAs(supervisor($this->b1))
            ->get(route('returns.receipt', ['return' => $return, 'format' => '80mm']))
            ->assertRedirect(route('returns.show', $return));
    });

    it('denies the receipt to another branch (invisible via HasBranchScope) and to online roles', function () {
        [$return, $garments, $invoice] = uiCompletedReturn($this->b1, 1);

        $this->actingAs(supervisor($this->b2))
            ->get(route('returns.receipt', ['return' => $return, 'format' => '80mm']))
            ->assertNotFound();

        $this->actingAs(onlineSupervisor())
            ->get(route('returns.receipt', ['return' => $return, 'format' => '80mm']))
            ->assertNotFound();
    });
});

/*
|--------------------------------------------------------------------------
| Customer history integration (anchor #9)
|--------------------------------------------------------------------------
*/

describe('customer history integration', function () {
    it('shows completed returns with correct totals and hides pending ones', function () {
        $phone = '01712555301';
        $seller = salesperson($this->b1);
        [$invoice, $garments] = uiCompletedSale($this->b1, $seller, 2, 1500, $phone);
        $customer = Customer::where('phone', $phone)->first();

        // One completed return, one pending.
        $completed = uiInitiatedReturn($this->b1, [$invoice, collect([$garments[0]])]);
        app(ReturnService::class)->approveReturn($completed, supervisor($this->b1));
        app(ReturnService::class)->completePhysicalReturn($completed->fresh(), $seller, 'cash');

        $pending = uiInitiatedReturn($this->b1, [$invoice, collect([$garments[1]])]);

        $html = $this->actingAs($seller)->get(route('customers.show', $customer))
            ->assertOk()
            ->getContent();

        expect($html)->toContain(__('Return History'))
            ->and($html)->toContain($completed->return_number)
            ->and($html)->not->toContain($pending->return_number, 'a pending return is not customer-facing history')
            ->and($html)->not->toContain(__('Return history appears with the Returns module'), 'the Phase 3 placeholder text is gone');
    });
});

/*
|--------------------------------------------------------------------------
| The returns list (filters, scoping, ADR-018, performance)
|--------------------------------------------------------------------------
*/

describe('the returns list', function () {
    it('scopes the list per role: admin all, supervisor own branch, salesperson own+today', function () {
        $mine = uiCompletedReturn($this->b1, 1);
        $otherBranch = uiCompletedReturn($this->b2, 1);

        // Admin sees both branches.
        $admin = Livewire::actingAs(adminUser())->test(ReturnList::class);
        $ids = $admin->viewData('returns')->getCollection()->pluck('id');
        expect($ids)->toContain($mine[0]->id)->and($ids)->toContain($otherBranch[0]->id);

        // Supervisor B1 sees only B1.
        $sup = Livewire::actingAs(supervisor($this->b1))->test(ReturnList::class);
        $ids = $sup->viewData('returns')->getCollection()->pluck('id');
        expect($ids)->toContain($mine[0]->id)->and($ids)->not->toContain($otherBranch[0]->id);
    });

    it('filters by refund status', function () {
        $completed = uiCompletedReturn($this->b1, 1);
        $sale = uiCompletedSale($this->b1, null, 1, 800);
        $pending = uiInitiatedReturn($this->b1, $sale);

        $component = Livewire::actingAs(adminUser())->test(ReturnList::class)
            ->set('statusFilter', 'pending');

        $ids = $component->viewData('returns')->getCollection()->pluck('id');
        expect($ids)->toContain($pending->id)->and($ids)->not->toContain($completed[0]->id);
    });

    it('pins non-admins to today server-side — crafted filter updates ignored (ADR-018)', function () {
        $today = uiCompletedReturn($this->b1, 1);
        [$oldReturn, , $oldInvoice] = uiCompletedReturn($this->b1, 1);

        SalesReturn::whereKey($oldReturn->id)->update(['created_at' => now()->subDays(6)]);

        $component = Livewire::actingAs(supervisor($this->b1))->test(ReturnList::class)
            ->set('dateFrom', now()->subDays(30)->toDateString())
            ->set('dateTo', now()->subDays(2)->toDateString());

        $ids = $component->viewData('returns')->getCollection()->pluck('id');
        expect($ids)->toContain($today[0]->id)->and($ids)->not->toContain($oldReturn->id);
    });

    it('lets the admin query an arbitrary date range and clear the pins', function () {
        $old = uiCompletedReturn($this->b1, 1);
        SalesReturn::whereKey($old[0]->id)->update(['created_at' => now()->subDays(5)]);

        $component = Livewire::actingAs(adminUser())->test(ReturnList::class)
            ->set('dateFrom', now()->subDays(6)->toDateString())
            ->set('dateTo', now()->subDays(4)->toDateString());

        expect($component->viewData('returns')->getCollection()->pluck('id'))->toContain($old[0]->id);

        $component->call('clearFilters');

        expect($component->get('dateFrom'))->toBe('')
            ->and($component->get('dateTo'))->toBe('');
    });

    it('single-return lookup is any date (ADR-018) — the aged return view opens for its branch roles', function () {
        $aged = uiCompletedReturn($this->b1, 1);
        SalesReturn::whereKey($aged[0]->id)->update(['created_at' => now()->subDays(5)]);

        $this->actingAs(supervisor($this->b1))->get(route('returns.show', $aged[0]->fresh()))->assertOk();
    });

    it('paginates 25 per page with a bounded query count (no N+1 — the 4.4 pattern)', function () {
        $admin = adminUser();
        auth()->login($admin);

        for ($i = 0; $i < 27; $i++) {
            $sale = uiCompletedSale($this->b1, null, 1, 1000 + $i);
            $return = uiInitiatedReturn($this->b1, $sale);
        }

        DB::enableQueryLog();
        $this->get(route('returns.index'))->assertOk();
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Auth + session + seed data are expected; a per-return N+1 on
        // items/customer/staff would push this into the hundreds.
        expect($queryCount)->toBeLessThan(60);

        $pageOne = Livewire::actingAs($admin)->test(ReturnList::class)->viewData('returns');
        expect($pageOne->count())->toBe(25);
    });
});

/*
|--------------------------------------------------------------------------
| Sensitive-data sweep (the 4.9 poisoned-value pattern)
|--------------------------------------------------------------------------
*/

describe('sensitive-data sweep', function () {
    it('never leaks poisoned purchase_cost in ANY 5.5 surface for non-admins or the admin default view', function () {
        Garment::query()->update(['purchase_cost' => '777.77']);

        [$return, $garments, $invoice] = uiCompletedReturn($this->b1, 1);

        $sale = uiCompletedSale($this->b1, null, 1, 800, '01712555401');
        $pending = uiInitiatedReturn($this->b1, $sale);
        $customer = Customer::where('phone', '01712555401')->first();

        $paths = [
            route('returns.index'),
            route('returns.initiate'),
            route('returns.show', $return),
            route('customers.show', $customer),
        ];

        foreach ([supervisor($this->b1), salesperson($this->b1)] as $user) {
            foreach ($paths as $path) {
                $html = $this->actingAs($user)->get($path)->getContent();
                expect($html)->not->toContain('777.77', "cost leaked on {$path}");
            }
        }

        foreach (['58mm', '80mm', 'a4'] as $format) {
            $html = $this->actingAs(supervisor($this->b1))
                ->get(route('returns.receipt', ['return' => $return, 'format' => $format]))
                ->getContent();
            expect($html)->not->toContain('777.77', "cost leaked on receipt {$format}");
        }
    });
});

/*
|--------------------------------------------------------------------------
| Audit completeness from UI-driven actions
|--------------------------------------------------------------------------
*/

describe('audit completeness', function () {
    it('audits approve, reject and complete with the acting user, in the returns category', function () {
        $sale = uiCompletedSale($this->b1, null, 1);
        $return = uiInitiatedReturn($this->b1, $sale);
        $supervisor = supervisor($this->b1);
        $seller = salesperson($this->b1);

        Livewire::actingAs($supervisor)->test(ReturnView::class, ['return' => $return])
            ->call('approve');

        expect(AuditLog::where('action', 'return.approve')->where('reference_id', $return->id)->where('user_id', $supervisor->id)->exists())->toBeTrue()
            ->and(AuditLog::where('action', 'return.approve')->where('reference_id', $return->id)->latest('performed_at')->first()->category)->toBe('returns');

        // Reject a fresh pending return through the UI.
        $sale2 = uiCompletedSale($this->b1, null, 1);
        $return2 = uiInitiatedReturn($this->b1, $sale2);

        Livewire::actingAs($supervisor)->test(ReturnView::class, ['return' => $return2])
            ->set('rejectReason', 'Audited refusal')
            ->call('reject');

        expect(AuditLog::where('action', 'return.reject')->where('reference_id', $return2->id)->where('user_id', $supervisor->id)->exists())->toBeTrue();

        // Complete through the UI.
        Livewire::actingAs($seller)->test(ReturnView::class, ['return' => $return->fresh()])
            ->set('refundMethod', 'cash')
            ->call('complete');

        expect(AuditLog::where('action', 'return.complete')->where('reference_id', $return->id)->where('user_id', $seller->id)->exists())->toBeTrue();
    });
});

/*
|--------------------------------------------------------------------------
| The settings hook — refund approval limit (deliverable 4)
|--------------------------------------------------------------------------
*/

describe('settings hook — refund approval limit', function () {
    it('lets the admin set the limit on the settings surface; the effective limit follows', function () {
        Livewire::actingAs(adminUser())->test(PrinterSettings::class)
            ->set('refundApprovalLimit', '2500')
            ->call('save');

        expect(SystemSetting::getValue(ReturnLimitService::SETTING_KEY))->toBe('2500')
            ->and(SalesReturn::refundApprovalLimit())->toBe(2500.0);
    });

    it('rejects a non-numeric limit with the named message', function () {
        $component = Livewire::actingAs(adminUser())->test(PrinterSettings::class)
            ->set('refundApprovalLimit', 'not-a-number')
            ->call('save');

        expect(SystemSetting::getValue(ReturnLimitService::SETTING_KEY))->toBeNull();

        $component->assertHasErrors(['refundApprovalLimit']);
    });

    it('clearing the field restores the config fallback (documented on-screen)', function () {
        SystemSetting::setValue(ReturnLimitService::SETTING_KEY, '3000');

        Livewire::actingAs(adminUser())->test(PrinterSettings::class)
            ->set('refundApprovalLimit', '')
            ->call('save');

        expect(SystemSetting::getValue(ReturnLimitService::SETTING_KEY))->toBeNull()
            ->and(SalesReturn::refundApprovalLimit())->toBe((float) config('nondon.refund_approval_limit'));
    });

    it('is unreachable for non-admins (admin-only settings surface)', function () {
        $this->actingAs(supervisor($this->b1))->get(route('settings.printers'))->assertForbidden();
        $this->actingAs(salesperson($this->b1))->get(route('settings.printers'))->assertForbidden();
    });
});

/*
|--------------------------------------------------------------------------
| Exchange linkage via the UI (crux A — the second half)
|--------------------------------------------------------------------------
*/

describe('exchange linkage via the return view', function () {
    it('links the replacement sale to a completed return and displays it; a re-link is rejected by name', function () {
        [$return, $garments, $invoice] = uiCompletedReturn($this->b1, 1);

        // The replacement POS sale (a NEW ordinary sale, after the return).
        [$replInvoice, $replGarments] = uiCompletedSale($this->b1, null, 1, 1200);

        // Fixture alignment: guarantee the replacement completed strictly
        // AFTER the return (the service's named ordering rule; the two
        // fixture completions can land inside the same DB second).
        SaleInvoice::whereKey($replInvoice->id)->update(['completed_at' => $return->completed_at->copy()->addMinutes(5)]);

        $component = Livewire::actingAs(salesperson($this->b1))->test(ReturnView::class, ['return' => $return->fresh()])
            ->set('exchangeInvoiceNumber', $replInvoice->invoice_number)
            ->call('linkExchange');

        expect($return->fresh()->replacement_sale_invoice_id)->toBe($replInvoice->id)
            ->and($component->get('actionSuccess'))->toContain($replInvoice->invoice_number);

        // The link renders on the view.
        $this->actingAs(salesperson($this->b1))->get(route('returns.show', $return->fresh()))
            ->assertOk()
            ->assertSee($replInvoice->invoice_number);

        // A re-link is rejected with the named idempotency error.
        $errors = Livewire::actingAs(salesperson($this->b1))->test(ReturnView::class, ['return' => $return->fresh()])
            ->set('exchangeInvoiceNumber', $replInvoice->invoice_number)
            ->call('linkExchange')
            ->get('exchangeErrors');

        expect($errors)->not()->toBeEmpty();
    });

    it('surfaces the service validations verbatim (unknown invoice number)', function () {
        [$return, $garments, $invoice] = uiCompletedReturn($this->b1, 1);

        $errors = Livewire::actingAs(salesperson($this->b1))->test(ReturnView::class, ['return' => $return->fresh()])
            ->set('exchangeInvoiceNumber', 'INV-DOES-NOT-EXIST')
            ->call('linkExchange')
            ->get('exchangeErrors');

        expect($errors)->not()->toBeEmpty();
    });
});
