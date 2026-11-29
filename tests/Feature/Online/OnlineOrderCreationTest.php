<?php

/*
|--------------------------------------------------------------------------
| Session 4.1 — Online Orders Data Model & Order Creation Core (WF-8 step 1)
|--------------------------------------------------------------------------
|
| Every acceptance criterion of docs/17 §4.1 gets a named test here:
|
|  - creation is a PURE DOCUMENT WRITE (zero stock/ledger/reservation/
|    transfer impact — the create-then-confirm race safety contract);
|  - full-advance-only rule (docs/01 rule 22); COD records no advance;
|  - customer phone mandatory; existing/new/merged-duplicate resolution;
|  - ORD-YY-NNNNN via advisory-lock offset 9000003 (sequential uniqueness
|    here; the two-connection contention proof lives in
|    tests/Concurrency/OnlineOrderNumberConcurrencyTest.php — the same
|    split Phase 3 uses for INV numbers, because RefreshDatabase's outer
|    transaction hides committed fixtures from a second connection);
|  - source-branch recommendation (first branch with stock, ascending
|    id; available-nowhere still records a recommendation);
|  - policy + permission matrix (online team/supervisor/admin vs branch
|    roles) for both routes;
|  - audit online_order.create (category online) inside the transaction;
|    OnlineOrderCreated exactly once, only after commit; a rolled-back
|    creation leaves no order, no audit row, no orphan customer.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Online\Events\OnlineOrderCreated;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Online\Services\OnlineOrderNumberService;
use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Transfers\Models\TransferRequest;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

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
 * Valid order payload for one product (optionally split into $unitCount
 * identical item rows — one item = one garment unit, decision 8).
 */
function orderPayload(Product $product, int $unitCount = 1, float $unitPrice = 1500.0, string $paymentMethod = 'cod'): array
{
    $items = [];

    for ($i = 0; $i < $unitCount; $i++) {
        $items[] = [
            'product_id' => $product->id,
            'final_price' => $unitPrice,
        ];
    }

    return [
        'phone' => '01712000001',
        'customer_name' => 'Test Customer',
        'customer_address' => 'Dhaka',
        'payment_method' => $paymentMethod,
        'items' => $items,
    ];
}

/*
|--------------------------------------------------------------------------
| Order creation — WF-8 step 1
|--------------------------------------------------------------------------
*/

describe('order creation — WF-8 step 1', function () {
    it('creates a pending_confirmation order with pending items, ORD-YY-NNNNN number, and stored recommendations', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $product = Product::factory()->create();
        $branchB1 = Branch::where('code', 'B1')->first();
        availableGarmentAtBranch($branchB1, $product);

        $order = app(OnlineOrderService::class)->createOrder(orderPayload($product, 2, 1500.0), $staff);

        expect($order->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION);
        expect($order->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_UNPAID);
        expect($order->order_number)->toMatch('/^ORD-\d{2}-\d{5}$/');
        expect((float) $order->total_amount)->toBe(3000.0);
        expect($order->online_staff_id)->toBe($staff->id);
        expect($order->isPendingConfirmation())->toBeTrue();

        expect($order->items()->count())->toBe(2, 'one item = one garment unit (no quantity column)');
        $order->items->each(function (OnlineOrderItem $item) use ($product, $branchB1) {
            expect($item->status)->toBe(OnlineOrderItem::STATUS_PENDING);
            expect($item->product_id)->toBe($product->id);
            expect((float) $item->final_price)->toBe(1500.0);
            expect($item->source_branch_id)->toBe($branchB1->id, 'system recommendation stored at creation');
            expect($item->garment_id)->toBeNull('garment links later, not at creation');
            expect($item->transfer_request_id)->toBeNull('no transfer request at creation');
        });
    });

    it('records the payment method on the order while payment_status stays unpaid (recording is 4.7)', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);
        $product = Product::factory()->create();

        $cod = app(OnlineOrderService::class)->createOrder(orderPayload($product, 1, 1500.0, 'cod'), $staff);
        expect($cod->payment_method)->toBe('cod');
        expect($cod->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_UNPAID);
        expect((float) $cod->advance_amount)->toBe(0.0, 'COD records no advance');
        expect($cod->advance_received_at)->toBeNull();

        $advance = app(OnlineOrderService::class)->createOrder(orderPayload($product, 1, 1500.0, 'advance'), $staff);
        expect($advance->payment_method)->toBe('advance');
        expect($advance->payment_status)->toBe(OnlineOrder::PAYMENT_STATUS_UNPAID, 'recording the advance is Session 4.7');
        expect((float) $advance->advance_amount)->toBe(1500.0, 'full advance = total, but not yet RECEIVED');
    });
});

/*
|--------------------------------------------------------------------------
| Full-advance-only rule (docs/01 rule 22)
|--------------------------------------------------------------------------
*/

describe('full-advance-only rule', function () {
    it('rejects a partial advance with a specific message', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);
        $product = Product::factory()->create();

        $payload = orderPayload($product, 2, 1500.0, 'advance');
        $payload['advance_amount'] = 1000.0; // < 3000 total

        expect(fn () => app(OnlineOrderService::class)->createOrder($payload, $staff))
            ->toThrow(ValidationException::class);

        try {
            app(OnlineOrderService::class)->createOrder($payload, $staff);
            $this->fail('partial advance must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['advance_amount'][0])->toContain('full advance only');
        }

        expect(OnlineOrder::count())->toBe(0);
    });

    it('rejects an unknown payment method', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);
        $product = Product::factory()->create();

        $payload = orderPayload($product);
        $payload['payment_method'] = 'cheque';

        expect(fn () => app(OnlineOrderService::class)->createOrder($payload, $staff))
            ->toThrow(ValidationException::class);
        expect(OnlineOrder::count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Customer resolution (WF-8 1d)
|--------------------------------------------------------------------------
*/

describe('customer resolution (WF-8 1d)', function () {
    it('rejects creation without a phone', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);
        $product = Product::factory()->create();

        $payload = orderPayload($product);
        unset($payload['phone']);

        try {
            app(OnlineOrderService::class)->createOrder($payload, $staff);
            $this->fail('missing phone must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['phone'][0])->toContain('phone is mandatory');
        }

        expect(OnlineOrder::count())->toBe(0);
        expect(Customer::count())->toBe(0);
    });

    it('links an existing customer by normalized phone', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);
        $product = Product::factory()->create();

        $existing = app(CustomerService::class)->create([
            'phone' => '01712345678',
            'name' => 'Existing',
        ], $staff);

        $order = app(OnlineOrderService::class)->createOrder(
            ['phone' => '+8801712345678', 'payment_method' => 'cod', 'items' => [['product_id' => $product->id, 'final_price' => 500]]],
            $staff,
        );

        expect($order->customer_id)->toBe($existing->id, 'country-code variant normalizes to the same customer');
        expect(Customer::count())->toBe(1);
    });

    it('creates a new customer when the phone is unknown, recording name and address (WF-8 1d)', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);
        $product = Product::factory()->create();

        $order = app(OnlineOrderService::class)->createOrder(orderPayload($product), $staff);

        $customer = Customer::find($order->customer_id);
        expect($customer->phone)->toBe('01712000001');
        expect($customer->name)->toBe('Test Customer');
        expect($customer->address)->toBe('Dhaka');
        expect($customer->is_online_customer)->toBeTrue('online staff create online-channel customers');
    });

    it('fills the address only when the existing customer has none', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);
        $product = Product::factory()->create();

        $service = app(CustomerService::class);
        $withAddress = $service->create(['phone' => '01711111111', 'name' => 'A', 'address' => 'Old Address'], $staff);

        app(OnlineOrderService::class)->createOrder(
            ['phone' => '01711111111', 'customer_address' => 'New Address', 'payment_method' => 'cod', 'items' => [['product_id' => $product->id, 'final_price' => 500]]],
            $staff,
        );
        expect($withAddress->fresh()->address)->toBe('Old Address', 'an existing address is never overwritten');

        $withoutAddress = $service->create(['phone' => '01722222222', 'name' => 'B'], $staff);
        app(OnlineOrderService::class)->createOrder(
            ['phone' => '01722222222', 'customer_address' => 'New Address', 'payment_method' => 'cod', 'items' => [['product_id' => $product->id, 'final_price' => 500]]],
            $staff,
        );
        expect($withoutAddress->fresh()->address)->toBe('New Address');
    });

    it('resolves a merged-duplicate phone to the primary customer (Session 3.10 guarantee)', function () {
        $admin = adminUser();
        $staff = onlineTeamMember();
        $this->actingAs($staff);
        $product = Product::factory()->create();

        $service = app(CustomerService::class);
        $primary = $service->create(['phone' => '01733333333', 'name' => 'Primary'], $admin);
        $duplicate = $service->create(['phone' => '01734444444', 'name' => 'Duplicate'], $admin);
        $service->merge($primary, $duplicate, $admin);

        $order = app(OnlineOrderService::class)->createOrder(
            ['phone' => '01734444444', 'payment_method' => 'cod', 'items' => [['product_id' => $product->id, 'final_price' => 500]]],
            $staff,
        );

        expect($order->customer_id)->toBe($primary->id, 'merged duplicate resolves to the primary');
    });
});

/*
|--------------------------------------------------------------------------
| Zero stock impact — the create-then-confirm race safety contract
|--------------------------------------------------------------------------
*/

describe('zero stock impact (create-then-confirm race safety)', function () {
    it('leaves garment statuses, ledger, projection and transfers untouched', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $product = Product::factory()->create();
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();
        $g1 = availableGarmentAtBranch($b1, $product);
        $g2 = availableGarmentAtBranch($b2, $product);

        $movementsBefore = InventoryMovement::count();
        $reservationsBefore = GarmentCurrentStock::whereNotNull('reservation_reference_id')->count();

        $order = app(OnlineOrderService::class)->createOrder(orderPayload($product, 2), $staff);

        expect($order->items()->count())->toBe(2);
        expect(Garment::find($g1->id)->current_status)->toBe(Garment::STATUS_AVAILABLE, 'creation reserves nothing');
        expect(Garment::find($g2->id)->current_status)->toBe(Garment::STATUS_AVAILABLE);
        expect(InventoryMovement::count())->toBe($movementsBefore, 'no ledger rows for a document write');
        expect(GarmentCurrentStock::whereNotNull('reservation_reference_id')->count())
            ->toBe($reservationsBefore, 'no projection reservation changes');
        expect(TransferRequest::count())->toBe(0, 'transfer requests come from confirmation (4.2)');
        expect(OnlineOrderItem::whereNotNull('garment_id')->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Source-branch recommendation
|--------------------------------------------------------------------------
*/

describe('source-branch recommendation (docs/17 §3.6 decision 7)', function () {
    it('recommends the only branch with available stock', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $product = Product::factory()->create();
        $b2 = Branch::where('code', 'B2')->first();
        availableGarmentAtBranch($b2, $product);

        $order = app(OnlineOrderService::class)->createOrder(orderPayload($product), $staff);

        expect($order->items()->first()->source_branch_id)->toBe($b2->id);
    });

    it('recommends the lowest branch id when several branches have stock (deterministic order)', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $product = Product::factory()->create();
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();
        expect($b1->id)->toBeLessThan($b2->id, 'seeder ordering keeps B1 first');
        availableGarmentAtBranch($b2, $product);
        availableGarmentAtBranch($b1, $product);

        $order = app(OnlineOrderService::class)->createOrder(orderPayload($product), $staff);

        expect($order->items()->first()->source_branch_id)->toBe($b1->id);
    });

    it('still creates the order when the item is available nowhere (confirmation enforces reality later)', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $product = Product::factory()->create(); // no stock anywhere

        $order = app(OnlineOrderService::class)->createOrder(orderPayload($product), $staff);

        $item = $order->items()->first();
        expect($item->source_branch_id)->not()->toBeNull('a deterministic placeholder recommendation is recorded');
        expect($item->status)->toBe(OnlineOrderItem::STATUS_PENDING);
        expect(Branch::find($item->source_branch_id)->id)->toBe(Branch::orderBy('id')->value('id'));
    });
});

/*
|--------------------------------------------------------------------------
| Authorization — docs/17 §3.5 matrix (create + view)
|--------------------------------------------------------------------------
*/

describe('authorization — docs/17 §3.5 matrix', function () {
    it('allows online team, online supervisor and admin to create (201) and view the list (200)', function () {
        $product = Product::factory()->create();
        $payload = orderPayload($product);

        foreach ([
            'online_team' => onlineTeamMember(),
            'online_supervisor' => onlineSupervisor(),
            'main_branch_admin' => adminUser(),
        ] as $role => $user) {
            $response = $this->actingAs($user)->postJson(route('online.orders.store'), $payload);
            $response->assertStatus(201);
            $response->assertJsonPath('status', OnlineOrder::STATUS_PENDING_CONFIRMATION);
            $response->assertJsonPath('payment_method', 'cod');

            $list = $this->actingAs($user)->get(route('online.orders.index'));
            $list->assertStatus(200);
        }

        expect(OnlineOrder::count())->toBe(3);
    });

    it('forbids branch supervisors and salespersons on both routes (403)', function () {
        $product = Product::factory()->create();
        $payload = orderPayload($product);
        $b1 = Branch::where('code', 'B1')->first();

        foreach ([supervisor($b1), salesperson($b1)] as $user) {
            $this->actingAs($user)
                ->postJson(route('online.orders.store'), $payload)
                ->assertStatus(403);

            $this->actingAs($user)
                ->get(route('online.orders.index'))
                ->assertStatus(403);
        }

        expect(OnlineOrder::count())->toBe(0, 'no order is created by an unauthorized role');
    });
});

/*
|--------------------------------------------------------------------------
| Audit + event discipline
|--------------------------------------------------------------------------
*/

describe('audit + event discipline (Phase 3 convention)', function () {
    it('writes the online_order.create audit with the online category, naming the actor', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);
        $product = Product::factory()->create();

        $order = app(OnlineOrderService::class)->createOrder(orderPayload($product), $staff);

        $audit = AuditLog::where('action', 'online_order.create')
            ->where('reference_type', 'online_order')
            ->where('reference_id', $order->id)
            ->first();

        expect($audit)->not()->toBeNull('the Auditable trait writes online_order.create');
        expect($audit->category)->toBe('online', 'explicit model auditCategory — inferCategory(\'online.*\') is the safety net');
        expect($audit->user_id)->toBe($staff->id);
        expect($audit->new_values['order_number'])->toBe($order->order_number);
    });

    it('dispatches OnlineOrderCreated exactly once, carrying the order id and item count', function () {
        Event::fake([OnlineOrderCreated::class]);
        $staff = onlineTeamMember();
        $this->actingAs($staff);
        $product = Product::factory()->create();

        $order = app(OnlineOrderService::class)->createOrder(orderPayload($product, 2), $staff);

        Event::assertDispatchedTimes(OnlineOrderCreated::class, 1);
        Event::assertDispatched(OnlineOrderCreated::class, fn (OnlineOrderCreated $e) => $e->orderId === $order->id
            && $e->itemCount === 2);
    });

    it('does not dispatch OnlineOrderCreated when creation fails validation', function () {
        Event::fake([OnlineOrderCreated::class]);
        $staff = onlineTeamMember();
        $this->actingAs($staff);
        $product = Product::factory()->create();

        $payload = orderPayload($product, 2, 1500.0, 'advance');
        $payload['advance_amount'] = 1.0; // partial advance → rejected

        expect(fn () => app(OnlineOrderService::class)->createOrder($payload, $staff))
            ->toThrow(ValidationException::class);

        Event::assertNotDispatched(OnlineOrderCreated::class);
        expect(OnlineOrder::count())->toBe(0);
    });

    it('rolls back atomically: no order, no audit row, no orphan customer when the transaction fails mid-flight', function () {
        Event::fake([OnlineOrderCreated::class]);
        $staff = onlineTeamMember();
        $this->actingAs($staff);
        $product = Product::factory()->create();

        $customersBefore = Customer::count();
        $auditsBefore = AuditLog::where('action', 'online_order.create')->count();

        // Force a failure INSIDE the transaction (after customer resolution
        // and before item persistence): the number service blows up. The
        // container binding replaces the real service for this test only.
        $this->mock(OnlineOrderNumberService::class, function ($mock) {
            $mock->shouldReceive('generateNextOrderNumber')
                ->andThrow(new RuntimeException('simulated mid-transaction failure'));
        });

        expect(fn () => app(OnlineOrderService::class)->createOrder(orderPayload($product), $staff))
            ->toThrow(RuntimeException::class);

        expect(OnlineOrder::count())->toBe(0);
        expect(OnlineOrderItem::count())->toBe(0);
        expect(Customer::count())->toBe($customersBefore, 'customer resolution is INSIDE the transaction — no orphan');
        expect(AuditLog::where('action', 'online_order.create')->count())
            ->toBe($auditsBefore, 'audit is atomic with the business write — rolled back together');
        Event::assertNotDispatched(OnlineOrderCreated::class);
    });
});

/*
|--------------------------------------------------------------------------
| Item validation
|--------------------------------------------------------------------------
*/

describe('item validation', function () {
    it('rejects an order with no items', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);
        $product = Product::factory()->create();

        $payload = orderPayload($product);
        $payload['items'] = [];

        try {
            app(OnlineOrderService::class)->createOrder($payload, $staff);
            $this->fail('empty items must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['items'][0])->toContain('at least one item');
        }

        expect(OnlineOrder::count())->toBe(0);
    });

    it('rejects an item with zero or negative final_price', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);
        $product = Product::factory()->create();

        foreach ([0.0, -5.0] as $badPrice) {
            $payload = orderPayload($product);
            $payload['items'] = [['product_id' => $product->id, 'final_price' => $badPrice]];

            try {
                app(OnlineOrderService::class)->createOrder($payload, $staff);
                $this->fail("final_price {$badPrice} must be rejected");
            } catch (ValidationException $e) {
                expect($e->errors()['items'][0])->toContain('final_price');
            }
        }

        expect(OnlineOrder::count())->toBe(0);
    });

    it('rejects an item referencing an unknown product', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);

        $payload = orderPayload(new Product(['id' => 999999]));
        $payload['items'] = [['product_id' => 999999, 'final_price' => 500]];

        try {
            app(OnlineOrderService::class)->createOrder($payload, $staff);
            $this->fail('unknown product must be rejected');
        } catch (ValidationException $e) {
            expect($e->errors()['items'][0])->toContain('unknown product');
        }

        expect(OnlineOrder::count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Order numbers — sequential uniqueness (contention proof in tests/Concurrency)
|--------------------------------------------------------------------------
*/

describe('order numbers (ORD-YY-NNNNN)', function () {
    it('generates unique, correctly formatted numbers across sequential creations', function () {
        $staff = onlineTeamMember();
        $this->actingAs($staff);
        $product = Product::factory()->create();

        $numbers = [];
        for ($i = 0; $i < 5; $i++) {
            $order = app(OnlineOrderService::class)->createOrder(orderPayload($product), $staff);
            $numbers[] = $order->order_number;
        }

        expect(count(array_unique($numbers)))->toBe(5);
        foreach ($numbers as $number) {
            expect($number)->toMatch('/^ORD-\d{2}-\d{5}$/');
        }

        // The counter lives in document_sequences keyed by fiscal year +
        // doc_type (the Phase 3 pattern).
        expect((int) DB::table('document_sequences')->where('doc_type', 'online_order')->value('current_seq'))
            ->toBe(5);
    });
});
