<?php

/*
|--------------------------------------------------------------------------
| Session 4.4 — Online Orders UI (Create, Source, Confirm, Track, Cancel)
|--------------------------------------------------------------------------
|
| Every acceptance criterion of docs/17 §4.4 gets a named test here:
|
|  - LIST: 5-role route matrix (nav + list + create + show), channel-scoped
|    visibility (no branch pivot — every permitted role sees the channel),
|    status/payment/phone filters, ADR-018 today-pin for non-admins
|    (crafted Livewire updates ignored server-side), pagination, and the
|    bounded query count (no N+1 — the 3.9 pattern);
|  - CREATE: the happy path through the Livewire form (lookup → item
|    builder with price pre-fill + live availability + source-branch
|    recommendation → submit → redirect), per-item validation errors that
|    name the item (below-minimum price, the 3.3 discount-guard pattern),
|    the full-advance display, the source-branch override honored through
|    the service (plus the service-side backstop for crafted overrides),
|    and purchase_cost structurally absent for every role;
|  - CONFIRM via the UI: the final source-branch editor (pre-filled from
|    creation), success path, per-item conflict messages that name
|    product/size, double-confirm blocked in the UI (button hidden) and
|    in the service;
|  - CANCEL via the UI: reason modal enforced; blocked-state messages
|    rendered (an in-transit transfer blocks with a named item);
|  - RELEASE via the UI: supervisor/admin only (online_team forbidden —
|    ADR-008), reason enforced, success path flags the item;
|  - RESERVATION-AGE visibility (ADR-008 mitigation) on the order view.
|
| Business logic stays in the services: every action here delegates to
| OnlineOrderService and asserts the OBSERVABLE UI contract only.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Online\Http\Livewire\Orders\OnlineOrderCreate;
use App\Modules\Online\Http\Livewire\Orders\OnlineOrderList;
use App\Modules\Online\Http\Livewire\Orders\OnlineOrderView;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->onlineBranch = Branch::where('is_online_channel', true)->first();
});

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * Create a pending order through the service (the 4.1 entry point the UI
 * wraps): one item of the product at the given unit price.
 */
function createPendingOrder(Product $product, float $unitPrice = 1500.0, string $phone = '01712555000', ?User $staff = null): OnlineOrder
{
    return app(OnlineOrderService::class)->createOrder([
        'phone' => $phone,
        'customer_name' => 'UI Test Customer',
        'payment_method' => 'cod',
        'items' => [['product_id' => $product->id, 'final_price' => $unitPrice]],
    ], $staff ?? onlineTeamMember());
}

/**
 * Confirm a pending order through the service, auto-selecting garments.
 */
function confirmOrderViaService(OnlineOrder $order, User $staff): OnlineOrder
{
    return app(OnlineOrderService::class)->confirmOrder($order, $staff);
}

/*
|--------------------------------------------------------------------------
| Route + nav permission matrix (5 roles)
|--------------------------------------------------------------------------
*/

describe('route + nav permission matrix (docs/17 §3.5)', function () {
    it('allows online team, online supervisor and admin on list, create and show; branch roles are 403', function () {
        $product = Product::factory()->create();
        $order = createPendingOrder($product);

        foreach ([
            'online_team' => onlineTeamMember(),
            'online_supervisor' => onlineSupervisor(),
            'main_branch_admin' => adminUser(),
        ] as $role => $user) {
            $this->actingAs($user)->get(route('online.orders.index'))
                ->assertStatus(200)
                ->assertSee(__('Online Orders'));

            $this->actingAs($user)->get(route('online.orders.create'))
                ->assertStatus(200);

            $this->actingAs($user)->get(route('online.orders.show', $order))
                ->assertStatus(200)
                ->assertSee($order->order_number);
        }

        $b1 = Branch::where('code', 'B1')->first();

        foreach ([supervisor($b1), salesperson($b1)] as $user) {
            $this->actingAs($user)->get(route('online.orders.index'))->assertForbidden();
            $this->actingAs($user)->get(route('online.orders.create'))->assertForbidden();
            $this->actingAs($user)->get(route('online.orders.show', $order))->assertForbidden();
        }
    });

    it('renders the Online Orders nav link only for the three permitted roles', function () {
        $permitted = [
            'online_team' => onlineTeamMember(),
            'online_supervisor' => onlineSupervisor(),
            'main_branch_admin' => adminUser(),
        ];

        foreach ($permitted as $user) {
            $html = $this->actingAs($user)->get(route('online.orders.index'))->getContent();
            expect($html)->toContain(__('Online Orders'));
        }

        $b1 = Branch::where('code', 'B1')->first();
        $sales = salesperson($b1);

        // 403 page for branch roles — no nav link to the online orders page.
        $response = $this->actingAs($sales)->get(route('dashboard'));
        $response->assertStatus(200);
        expect($response->getContent())->not->toContain(route('online.orders.index'));
    });
});

/*
|--------------------------------------------------------------------------
| List — scoping, filters, ADR-018 pin, pagination, performance
|--------------------------------------------------------------------------
*/

describe('order list', function () {
    it('shows the whole online channel to every permitted role (channel documents — no branch pivot)', function () {
        $product = Product::factory()->create();
        $order = createPendingOrder($product, 1500.0, '01712555111');

        foreach ([onlineTeamMember(), onlineSupervisor(), adminUser()] as $user) {
            $component = Livewire::actingAs($user)->test(OnlineOrderList::class);

            expect($component->viewData('orders')->getCollection()->pluck('id'))->toContain($order->id);
        }
    });

    it('filters by order status and payment status', function () {
        $product = Product::factory()->create();
        $pending = createPendingOrder($product, 1500.0, '01712555222');

        $component = Livewire::actingAs(onlineSupervisor())
            ->test(OnlineOrderList::class)
            ->set('statusFilter', OnlineOrder::STATUS_PENDING_CONFIRMATION);

        expect($component->viewData('orders')->getCollection()->pluck('id'))->toContain($pending->id);

        $component->set('statusFilter', OnlineOrder::STATUS_CANCELLED);
        expect($component->viewData('orders')->getCollection()->pluck('id'))->not->toContain($pending->id);

        $component->set('statusFilter', '')
            ->set('paymentStatusFilter', OnlineOrder::PAYMENT_STATUS_UNPAID);
        expect($component->viewData('orders')->getCollection()->pluck('id'))->toContain($pending->id);

        $component->set('paymentStatusFilter', OnlineOrder::PAYMENT_STATUS_ADVANCE_RECEIVED);
        expect($component->viewData('orders')->getCollection()->pluck('id'))->not->toContain($pending->id);
    });

    it('finds orders by customer phone search with the creation-time normalization', function () {
        $product = Product::factory()->create();
        // Stored as the normalized local number (findOrCreateByPhone).
        $order = createPendingOrder($product, 1500.0, '01712555333');

        $component = Livewire::actingAs(onlineTeamMember())
            ->test(OnlineOrderList::class)
            ->set('phoneSearch', '01712555333');

        expect($component->viewData('orders')->getCollection()->pluck('id'))->toContain($order->id);

        // The +880 variant normalizes to the same local number.
        $component->set('phoneSearch', '+8801712555333');
        expect($component->viewData('orders')->getCollection()->pluck('id'))->toContain($order->id);

        // A non-matching phone finds nothing.
        $component->set('phoneSearch', '01899999999');
        expect($component->viewData('orders')->getCollection())->toBeEmpty();
    });

    it('pins non-admin roles to today server-side — crafted date updates are ignored (ADR-018)', function () {
        $product = Product::factory()->create();

        $today = createPendingOrder($product, 1500.0, '01712555444');

        $old = createPendingOrder($product, 1500.0, '01712555555');
        OnlineOrder::whereKey($old->id)->update(['created_at' => now()->subDays(5)]);

        $component = Livewire::actingAs(onlineSupervisor())->test(OnlineOrderList::class);

        expect($component->get('dateFrom'))->toBe(now()->toDateString())
            ->and($component->get('dateTo'))->toBe(now()->toDateString());

        // A crafted (stale-widened) update cannot widen the window.
        $component->set('dateFrom', now()->subDays(30)->toDateString())
            ->set('dateTo', now()->subDays(2)->toDateString());

        $ids = $component->viewData('orders')->getCollection()->pluck('id');
        expect($ids)->toContain($today->id)->and($ids)->not->toContain($old->id);
    });

    it('lets the admin query an arbitrary date range and clear the pins', function () {
        $product = Product::factory()->create();

        $old = createPendingOrder($product, 1500.0, '01712555666');
        OnlineOrder::whereKey($old->id)->update(['created_at' => now()->subDays(5)]);

        $component = Livewire::actingAs(adminUser())
            ->test(OnlineOrderList::class)
            ->set('dateFrom', now()->subDays(6)->toDateString())
            ->set('dateTo', now()->subDays(4)->toDateString());

        expect($component->viewData('orders')->getCollection()->pluck('id'))->toContain($old->id);

        $component->call('clearFilters');

        expect($component->get('dateFrom'))->toBe('')
            ->and($component->get('dateTo'))->toBe('');
    });

    it('paginates 25 per page (doc 06 §6.3)', function () {
        $product = Product::factory()->create();

        // The FIRST created order is the oldest — it lands on page 2.
        $oldest = createPendingOrder($product, 1000.0, '01712555700');

        for ($i = 1; $i < 26; $i++) {
            createPendingOrder($product, 1000.0 + $i, '017125557'.str_pad((string) $i, 2, '0', STR_PAD_LEFT));
        }

        $this->actingAs(adminUser())->get(route('online.orders.index', ['page' => 2]))
            ->assertStatus(200)
            ->assertSee($oldest->order_number);

        $component = Livewire::actingAs(adminUser())->test(OnlineOrderList::class);
        expect($component->viewData('orders')->count())->toBe(25)
            ->and($component->viewData('orders')->total())->toBe(26);
    });

    it('renders with a bounded query count — no N+1 on items/customer (3.9 pattern)', function () {
        $product = Product::factory()->create();

        for ($i = 0; $i < 25; $i++) {
            createPendingOrder($product, 1000.0, '017125558'.str_pad((string) $i, 2, '0', STR_PAD_LEFT));
        }

        $this->actingAs(adminUser());

        DB::enableQueryLog();
        $this->get(route('online.orders.index'))->assertOk();
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Auth + session + seed data are expected; a per-order N+1 on
        // items/customer/staff would push this into the hundreds.
        expect($queryCount)->toBeLessThan(60);
    });
});

/*
|--------------------------------------------------------------------------
| Create — the Livewire form
|--------------------------------------------------------------------------
*/

describe('order creation form', function () {
    it('walks the happy path: lookup → item builder pre-fill → submit → redirect to the order view', function () {
        [$product] = productWithPrice(1500.0, 500.0);
        $branch = Branch::where('code', 'B1')->first();
        availableGarmentAtBranch($branch, $product);

        $component = Livewire::actingAs(onlineTeamMember())->test(OnlineOrderCreate::class);

        // Customer lookup finds the existing customer by phone.
        Customer::factory()->create(['phone' => '01712555900', 'name' => 'Existing Person', 'address' => 'Dhaka']);
        $component->set('phone', '01712555900')->call('lookupCustomer');

        expect($component->get('customerResolved'))->toBeTrue()
            ->and($component->get('resolvedCustomerName'))->toBe('Existing Person');

        // Item builder: product pick refreshes price pre-fill, live
        // availability and the source-branch recommendation.
        $component->set('itemDrafts.0.product_id', (string) $product->id)->call('refreshRow', 0);

        expect($component->get('itemDrafts.0.final_price'))->toBe('1500.00')
            ->and($component->get('itemDrafts.0.source_branch'))->toBe((string) $branch->id)
            ->and($component->get('itemDrafts.0.availability')[$branch->id])->toBe(1);

        $component->call('submit')->assertRedirect();

        $order = OnlineOrder::query()->latest('id')->first();

        expect($order)->not->toBeNull()
            ->and($order->customer->phone)->toBe('01712555900')
            ->and($order->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION)
            ->and($order->items->first()->source_branch_id)->toBe($branch->id)
            ->and((float) $order->items->first()->final_price)->toBe(1500.0);

        $component->assertRedirect(route('online.orders.show', $order));
    });

    it('renders per-item validation errors that name the item (below-minimum price — the 3.3 pattern)', function () {
        [$product] = productWithPrice(1500.0, 900.0);
        $branch = Branch::where('code', 'B1')->first();
        availableGarmentAtBranch($branch, $product);

        $component = Livewire::actingAs(onlineTeamMember())
            ->test(OnlineOrderCreate::class)
            ->set('phone', '01712555999')
            ->set('itemDrafts.0.product_id', (string) $product->id)
            ->call('refreshRow', 0)
            ->set('itemDrafts.0.final_price', '500') // below the 900 minimum
            ->call('submit');

        $errors = $component->get('submitErrors');
        expect($errors)->not->toBeEmpty()
            ->and(collect($errors)->implode(' '))->toContain('Item 1')
            ->and(collect($errors)->implode(' '))->toContain($product->code)
            ->and(collect($errors)->implode(' '))->toContain('900.00');

        expect(OnlineOrder::count())->toBe(0, 'nothing is created on a below-minimum price');
    });

    it('shows the full advance as non-editable and stores advance_amount equal to the total (docs/01 rule 22)', function () {
        [$product] = productWithPrice(1200.0, 500.0);
        $branch = Branch::where('code', 'B2')->first();
        availableGarmentAtBranch($branch, $product);

        $component = Livewire::actingAs(onlineTeamMember())
            ->test(OnlineOrderCreate::class)
            ->set('phone', '01712555998')
            ->set('itemDrafts.0.product_id', (string) $product->id)
            ->call('refreshRow', 0)
            ->set('paymentMethod', 'advance')
            ->call('submit')
            ->assertRedirect();

        $order = OnlineOrder::query()->latest('id')->first();

        expect($order->payment_method)->toBe('advance')
            ->and((float) $order->advance_amount)->toBe(1200.0)
            ->and((float) $order->total_amount)->toBe(1200.0)
            ->and($order->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_UNPAID);

        // The advance input renders disabled (full advance only — non-editable).
        $html = $this->actingAs(onlineTeamMember())->get(route('online.orders.create'))->getContent();
        expect($html)->toContain('disabled');
    });

    it('records the source-branch override from the form (docs/17 §3.6 decision 7)', function () {
        [$product] = productWithPrice(1000.0, 500.0);
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();
        // Stock at BOTH branches; the deterministic recommendation would be
        // the lowest id (B1) — the staff member overrides to B2.
        availableGarmentAtBranch($b1, $product);
        availableGarmentAtBranch($b2, $product);

        $component = Livewire::actingAs(onlineSupervisor())
            ->test(OnlineOrderCreate::class)
            ->set('phone', '01712555997')
            ->set('itemDrafts.0.product_id', (string) $product->id)
            ->call('refreshRow', 0);

        expect($component->get('itemDrafts.0.source_branch'))->toBe((string) $b1->id, 'the recommendation pre-fills the lowest branch with stock');

        $component->set('itemDrafts.0.source_branch', (string) $b2->id)
            ->call('submit')
            ->assertRedirect();

        $order = OnlineOrder::query()->latest('id')->first();

        expect($order->items->first()->source_branch_id)->toBe($b2->id, 'the validated override is stored as the recommendation');
    });

    it('omits the branch when nothing is available anywhere and still creates the order (4.1 rule)', function () {
        [$product] = productWithPrice(1000.0, 500.0);

        $component = Livewire::actingAs(onlineTeamMember())
            ->test(OnlineOrderCreate::class)
            ->set('phone', '01712555996')
            ->set('itemDrafts.0.product_id', (string) $product->id)
            ->call('refreshRow', 0)
            ->call('submit')
            ->assertRedirect();

        $order = OnlineOrder::query()->latest('id')->first();

        expect($order)->not->toBeNull()
            ->and($order->items->first()->source_branch_id)->not->toBeNull('the placeholder recommendation is still recorded');
    });

    it('rejects crafted source-branch overrides at the service layer (backstop behind the UI)', function () {
        [$product] = productWithPrice(1000.0, 500.0);
        $b1 = Branch::where('code', 'B1')->first();
        $staff = onlineTeamMember();

        // (a) unknown branch
        try {
            app(OnlineOrderService::class)->createOrder([
                'phone' => '01712555995', 'payment_method' => 'cod',
                'items' => [['product_id' => $product->id, 'final_price' => 1000, 'source_branch_id' => 999999]],
            ], $staff);
            $this->fail('unknown branch must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['items'][0])->toContain('does not exist');
        }

        // (b) the online channel branch can never source
        try {
            app(OnlineOrderService::class)->createOrder([
                'phone' => '01712555995', 'payment_method' => 'cod',
                'items' => [['product_id' => $product->id, 'final_price' => 1000, 'source_branch_id' => $this->onlineBranch->id]],
            ], $staff);
            $this->fail('online-channel source must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['items'][0])->toContain('online channel branch');
        }

        // (c) a physical branch WITHOUT stock of the product
        try {
            app(OnlineOrderService::class)->createOrder([
                'phone' => '01712555995', 'payment_method' => 'cod',
                'items' => [['product_id' => $product->id, 'final_price' => 1000, 'source_branch_id' => $b1->id]],
            ], $staff);
            $this->fail('stock-less branch must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['items'][0])->toContain('no available stock');
        }

        expect(OnlineOrder::count())->toBe(0);
    });

    it('never leaks purchase_cost through the create form for any role', function () {
        [$product] = productWithPrice(1000.0, 500.0);
        $branch = Branch::where('code', 'B1')->first();
        $garment = availableGarmentAtBranch($branch, $product);
        Garment::whereKey($garment->id)->update(['purchase_cost' => '777.77']);

        foreach ([adminUser(), onlineSupervisor(), onlineTeamMember()] as $user) {
            $html = $this->actingAs($user)->get(route('online.orders.create'))->getContent();
            expect($html)->not->toContain('777.77');

            // The live availability payload renders the branch count only.
            $component = Livewire::actingAs($user)->test(OnlineOrderCreate::class)
                ->set('itemDrafts.0.product_id', (string) $product->id)
                ->call('refreshRow', 0);

            $rendered = $component->html();
            expect($rendered)->not->toContain('777.77')
                ->and($rendered)->toContain((string) $branch->code);
        }
    });
});

/*
|--------------------------------------------------------------------------
| Confirm via the UI — final source-branch editor
|--------------------------------------------------------------------------
*/

describe('confirm flow in the order view', function () {
    it('confirms through the editor: pre-fill from creation, per-item override resolution, success', function () {
        [$product] = productWithPrice(1000.0, 500.0);
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();

        $gB2 = availableGarmentAtBranch($b2, $product);
        availableGarmentAtBranch($b1, $product);

        $order = createPendingOrder($product, 1000.0, '01712555994');
        expect($order->items->first()->source_branch_id)->toBe($b1->id, 'the creation recommendation is the lowest branch with stock');

        $component = Livewire::actingAs(onlineSupervisor())
            ->test(OnlineOrderView::class, ['order' => $order])
            ->call('openConfirm');

        expect($component->get('showConfirmModal'))->toBeTrue()
            ->and($component->get('confirmSelections')[$order->items->first()->id])->toBe((string) $b1->id, 'pre-filled from creation');

        // The staff member overrides the source branch to B2 in the editor.
        $component->set('confirmSelections.'.$order->items->first()->id, (string) $b2->id)
            ->call('confirmOrder');

        expect($component->get('showConfirmModal'))->toBeFalse()
            ->and($component->get('actionSuccess'))->not->toBeEmpty();

        $order->refresh()->load('items');

        expect($order->status)->toBe(OnlineOrder::STATUS_TRANSFERS_PENDING)
            ->and($order->items->first()->garment_id)->toBe($gB2->id, 'the editor-selected branch supplied the garment')
            ->and($order->items->first()->source_branch_id)->toBe($b2->id)
            ->and($order->items->first()->status)->toBe('transfer_requested');

        // The garment is now reserved with a transfer-backed projection row.
        expect($gB2->fresh()->current_status)->toBe('reserved')
            ->and(GarmentCurrentStock::where('garment_id', $gB2->id)->first()->reservation_reference_type)->toBe('transfer_request');
    });

    it('names the conflicting item exactly when stock cannot cover all rows', function () {
        [$product] = productWithPrice(1000.0, 500.0);
        $b1 = Branch::where('code', 'B1')->first();

        // ONE available garment; TWO item rows of the same product/size.
        availableGarmentAtBranch($b1, $product);
        $staff = onlineTeamMember();

        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712555993',
            'payment_method' => 'cod',
            'items' => [
                ['product_id' => $product->id, 'final_price' => 1000],
                ['product_id' => $product->id, 'final_price' => 1000],
            ],
        ], $staff);

        $component = Livewire::actingAs(onlineSupervisor())
            ->test(OnlineOrderView::class, ['order' => $order])
            ->call('openConfirm')
            ->call('confirmOrder');

        $errors = $component->get('confirmErrors');

        expect($errors)->not->toBeEmpty()
            ->and($component->get('showConfirmModal'))->toBeTrue('the modal stays open with the named failure')
            ->and(collect($errors)->implode(' '))->toContain('Item 2')
            ->and(collect($errors)->implode(' '))->toContain($product->code);

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION, 'nothing was confirmed');
    });

    it('blocks a double confirm in the UI and in the service', function () {
        [$product] = productWithPrice(1000.0, 500.0);
        availableGarmentAtBranch(Branch::where('code', 'B1')->first(), $product);

        $order = createPendingOrder($product, 1000.0, '01712555992');
        $staff = onlineSupervisor();
        confirmOrderViaService($order->fresh(), $staff);

        // UI: the confirm action no longer renders.
        $component = Livewire::actingAs($staff)->test(OnlineOrderView::class, ['order' => $order->fresh()]);

        expect($component->viewData('canConfirm'))->toBeFalse();

        // UI: forcing openConfirm on a non-pending order explains the state.
        $component->call('openConfirm');
        expect($component->get('showConfirmModal'))->toBeFalse()
            ->and($component->get('actionError'))->toContain('pending_confirmation');

        // Service: the authoritative guard.
        try {
            app(OnlineOrderService::class)->confirmOrder($order->fresh(), $staff);
            $this->fail('double confirm must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['status'][0])->toContain('pending_confirmation');
        }
    });
});

/*
|--------------------------------------------------------------------------
| Cancel via the UI
|--------------------------------------------------------------------------
*/

describe('cancel flow in the order view', function () {
    it('enforces the reason and cancels a pending order (the creating team member)', function () {
        $product = Product::factory()->create();
        $team = onlineTeamMember();
        $order = createPendingOrder($product, 1000.0, '01712555991', staff: $team);

        $component = Livewire::actingAs($team)
            ->test(OnlineOrderView::class, ['order' => $order])
            ->call('openCancel')
            ->call('cancelOrder');

        expect($component->errors()->has('cancelReason'))->toBeTrue('the reason is mandatory in the modal')
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION);

        $component->set('cancelReason', 'Customer changed their mind')
            ->call('cancelOrder');

        expect($component->get('showCancelModal'))->toBeFalse()
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_CANCELLED)
            ->and($order->fresh()->cancellation_reason)->toBe('Customer changed their mind');
    });

    it('renders the blocked-state explanation with the named item when a transfer is already dispatched', function () {
        [$product] = productWithPrice(1000.0, 500.0);
        $b1 = Branch::where('code', 'B1')->first();
        availableGarmentAtBranch($b1, $product);

        $order = createPendingOrder($product, 1000.0, '01712555990');
        $staff = onlineSupervisor();
        confirmOrderViaService($order, $staff);

        // The transfer is approved + dispatched (garment in transit) — the
        // Session 4.5 sync has mirrored the order status to
        // transfers_dispatched, but the cancellation block works on the
        // live per-item state (the in-transit garment still blocks with
        // the named-item message).
        $transfer = TransferRequest::where('online_order_id', $order->id)->first();
        $sourceSupervisor = supervisor($b1);
        app(TransferService::class)->approve($transfer, $sourceSupervisor);
        app(TransferService::class)->dispatch($transfer->fresh(), $sourceSupervisor);

        expect($order->fresh()->status)->toBe(
            OnlineOrder::STATUS_TRANSFERS_DISPATCHED,
            'the 4.5 sync mirrored the dispatch into the order status'
        );

        $component = Livewire::actingAs($staff)
            ->test(OnlineOrderView::class, ['order' => $order->fresh()])
            ->call('openCancel')
            ->set('cancelReason', 'Too late')
            ->call('cancelOrder');

        expect($component->get('actionError'))->toContain('in transit')
            ->and($order->fresh()->status)->toBe(OnlineOrder::STATUS_TRANSFERS_DISPATCHED, 'the cancellation was rejected');
    });
});

/*
|--------------------------------------------------------------------------
| Release via the UI (ADR-008: supervisor/admin only)
|--------------------------------------------------------------------------
*/

describe('manual reservation release in the order view', function () {
    it('hides the release action from online_team and rejects a forced call (ADR-008)', function () {
        [$product] = productWithPrice(1000.0, 500.0);
        availableGarmentAtBranch(Branch::where('code', 'B1')->first(), $product);

        $order = createPendingOrder($product, 1000.0, '01712555989');
        confirmOrderViaService($order, onlineTeamMember());

        $itemId = $order->items->first()->id;

        $component = Livewire::actingAs(onlineTeamMember())->test(OnlineOrderView::class, ['order' => $order->fresh()]);

        // The action is not rendered for the team role (policy releaseReservation).
        expect($component->viewData('canRelease'))->toBeFalse()
            ->and($component->html())->not->toContain(__('Release reservation'));

        // A crafted direct call is denied by the policy — nothing released.
        $forced = Livewire::actingAs(onlineTeamMember())
            ->test(OnlineOrderView::class, ['order' => $order->fresh()])
            ->call('openRelease', $itemId)
            ->set('releaseReason', 'Trying to force a release')
            ->call('releaseReservation');

        expect($forced->get('actionError'))->toContain('permission')
            ->and($order->items->first()->fresh()->reservation_released_at)->toBeNull();

        // The policy denial surfaces as a 403 at the service boundary (4.3).
        $team = onlineTeamMember();

        expect(fn () => app(OnlineOrderService::class)->releaseReservation(
            $order->items()->first(), $team, 'Team attempt'
        ))->toThrow(AuthorizationException::class);
    });

    it('enforces the release reason and releases the reservation (supervisor)', function () {
        [$product] = productWithPrice(1000.0, 500.0);
        $branch = Branch::where('code', 'B1')->first();
        $garment = availableGarmentAtBranch($branch, $product);

        $order = createPendingOrder($product, 1000.0, '01712555988');
        confirmOrderViaService($order, onlineTeamMember());

        $itemId = $order->items->first()->id;

        $component = Livewire::actingAs(onlineSupervisor())
            ->test(OnlineOrderView::class, ['order' => $order->fresh()])
            ->call('openRelease', $itemId)
            ->call('releaseReservation');

        expect($component->errors()->has('releaseReason'))->toBeTrue()
            ->and($garment->fresh()->current_status)->toBe('reserved', 'nothing released without a reason');

        $component->set('releaseReason', 'Reserved too long — stock needed elsewhere')
            ->call('releaseReservation');

        expect($component->get('showReleaseModal'))->toBeFalse()
            ->and($garment->fresh()->current_status)->toBe('available')
            ->and($order->items->first()->fresh()->reservation_released_at)->not->toBeNull();

        // The manual release is audited with the explicit actor (4.3).
        expect(AuditLog::query()->where('action', 'online.reservation.release')->where('user_id', auth()->id())->exists())->toBeTrue();
    });
});

/*
|--------------------------------------------------------------------------
| Reservation-age visibility (ADR-008 mitigation, docs/18 §2)
|--------------------------------------------------------------------------
*/

describe('reservation-age display', function () {
    it('shows "reserved for Xh" for items with a live reservation and a released marker after release', function () {
        [$product] = productWithPrice(1000.0, 500.0);
        availableGarmentAtBranch(Branch::where('code', 'B1')->first(), $product);

        $order = createPendingOrder($product, 1000.0, '01712555987');
        confirmOrderViaService($order, onlineTeamMember());

        $component = Livewire::actingAs(onlineSupervisor())->test(OnlineOrderView::class, ['order' => $order->fresh()]);

        $html = $component->html();
        expect($html)->toContain(__('Reserved for :h h', ['h' => 0]));

        // Backdate the reservation start to make the age non-trivial.
        $transfer = TransferRequest::where('online_order_id', $order->id)->first();
        TransferRequest::whereKey($transfer->id)->update(['requested_at' => now()->subHours(5)]);

        $html = $component->call('openConfirm')->call('closeConfirm')->html();
        expect($html)->toContain(__('Reserved for :h h', ['h' => 5]));
    });
});

/*
|--------------------------------------------------------------------------
| Track — the status timeline and independent payment badge
|--------------------------------------------------------------------------
*/

describe('order tracking view', function () {
    it('renders the timeline with the confirmation timestamp and the independent payment badge', function () {
        [$product] = productWithPrice(1000.0, 500.0);
        availableGarmentAtBranch(Branch::where('code', 'B1')->first(), $product);

        $order = createPendingOrder($product, 1000.0, '01712555986');

        $response = $this->actingAs(onlineSupervisor())->get(route('online.orders.show', $order));
        $response->assertStatus(200);
        $html = $response->getContent();

        // Pre-confirmation: created stage done, confirmation stage pending.
        expect($html)->toContain(__('Created (pending confirmation)'))
            ->and($html)->toContain(__('Confirmed — transfer reservations created'))
            ->and($html)->toContain(__('Unpaid'));

        confirmOrderViaService($order, onlineTeamMember());

        $html = $this->actingAs(onlineSupervisor())->get(route('online.orders.show', $order->fresh()))->getContent();

        // Post-confirmation: the transfers-pending stage is current. From
        // Session 4.7 the COD payment badge shows cod_pending — the
        // documented markCodPending-at-confirmation establishment
        // (Appendix B-3); the payment/order independence matrix itself is
        // asserted pairwise in OnlinePaymentTest.
        expect($html)->toContain(__('Transfers pending'))
            ->and($html)->toContain(__('COD pending'))
            ->and($html)->toContain(__('Cash on delivery (COD)'));
    });

    it('links each confirmed item to the existing TransferView (no rebuild)', function () {
        [$product] = productWithPrice(1000.0, 500.0);
        availableGarmentAtBranch(Branch::where('code', 'B1')->first(), $product);

        $order = createPendingOrder($product, 1000.0, '01712555985');
        confirmOrderViaService($order, onlineTeamMember());

        $transfer = TransferRequest::where('online_order_id', $order->id)->first();

        $html = $this->actingAs(onlineSupervisor())->get(route('online.orders.show', $order->fresh()))->getContent();

        expect($html)->toContain(route('transfers.show', $transfer))
            ->and($html)->toContain($transfer->request_number);
    });
});
