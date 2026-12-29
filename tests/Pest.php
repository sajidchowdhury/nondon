<?php

use App\Modules\Cash\Models\CashAccount;
use App\Modules\Catalog\Models\Product;
use App\Modules\Courier\Services\CourierSettlementService;
use App\Modules\Expenses\Models\ExpenseCategory;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Online\Services\OnlinePaymentService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Returns\Services\OnlineReturnService;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Illuminate\Support\Collection;
use Tests\ConcurrencyTestCase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Suite Configuration
|--------------------------------------------------------------------------
|
| Pest PHP configuration for the Nondon ERP project.
| Tests use PostgreSQL with a dedicated nondon_test database.
| RefreshDatabase trait handles migration and cleanup.
|
*/

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure below tells Pest to use the Tests\TestCase class as the
| base test case for all tests in the Feature and Unit directories.
| This gives every test access to Laravel testing helpers:
|   - $this->seed()
|   - $this->actingAs()
|   - $this->get(), $this->post()
|   - $this->assertDatabaseHas()
|   - RefreshDatabase trait (via Tests\TestCase)
|
*/
uses(TestCase::class)->in('Feature', 'Unit');

/*
|--------------------------------------------------------------------------
| Concurrency Test Case
|--------------------------------------------------------------------------
|
| Real PostgreSQL concurrency tests (Session 3.12.2) use a dedicated base
| test case WITHOUT RefreshDatabase — its per-test outer transaction would
| hide committed fixture rows from the second database connection that
| genuine row-lock contention requires. See tests/ConcurrencyTestCase.php.
|
*/

uses(ConcurrencyTestCase::class)->in('Concurrency');

/*
|--------------------------------------------------------------------------
| Test Helpers
|--------------------------------------------------------------------------
|
| Helper functions available to all Pest tests for creating users
| with specific roles and branches.
|
*/

function adminUser(): User
{
    $user = User::factory()->create();
    $user->assignRole('main_branch_admin');

    return $user->fresh();
}

function supervisor(Branch $branch): User
{
    $user = User::factory()->forBranch($branch)->create();
    $user->assignRole('branch_supervisor');

    return $user->fresh();
}

function salesperson(Branch $branch): User
{
    $user = User::factory()->forBranch($branch)->create();
    $user->assignRole('salesperson');

    return $user->fresh();
}

function onlineTeamMember(): User
{
    $onlineBranch = Branch::where('is_online_channel', true)->first();
    $user = User::factory()->forBranch($onlineBranch)->onlineChannel()->create();
    $user->assignRole('online_team');

    return $user->fresh();
}

function onlineSupervisor(): User
{
    $onlineBranch = Branch::where('is_online_channel', true)->first();
    $user = User::factory()->forBranch($onlineBranch)->onlineChannel()->create();
    $user->assignRole('online_supervisor');

    return $user->fresh();
}

function mainBranch(): Branch
{
    return Branch::where('type', 'main')->first();
}

/*
|--------------------------------------------------------------------------
| Sales test helpers (Session 3.2)
|--------------------------------------------------------------------------
|
| Helpers for creating the minimum fixtures a POS sale needs: a product
| with an active price (standard + minimum) and a saleable garment at a
| branch with its current-stock projection row.
|
*/

/**
 * Create a Product with an active price (standard + minimum). The price is
 * size-level null (applies to all sizes of the product).
 *
 * @return array{0: Product, 1: ProductPrice}
 */
function productWithPrice(float $standardPrice = 1000, float $minimumPrice = 500): array
{
    $product = Product::factory()->create();
    $price = App\Modules\Catalog\Models\ProductPrice::factory()->create([
        'product_id' => $product->id,
        'product_size_id' => null,
        'standard_price' => $standardPrice,
        'minimum_price' => $minimumPrice,
        'effective_from' => now()->subDay(),
        'effective_to' => null,
    ]);

    return [$product, $price];
}

/**
 * Create a saleable (available) garment at the given branch, with its
 * garment_current_stock projection row.
 */
function availableGarmentAtBranch(Branch $branch, ?Product $product = null): Garment
{
    $product ??= Product::factory()->create();
    $garment = Garment::factory()
        ->available()
        ->atBranch($branch)
        ->forProduct($product)
        ->create();

    // Keep the projection row's branch in sync (the factory's afterCreating
    // sets current_branch_id from the default Main branch).
    GarmentCurrentStock::where('garment_id', $garment->id)->update([
        'current_branch_id' => $branch->id,
        'current_status' => Garment::STATUS_AVAILABLE,
    ]);

    return $garment->fresh();
}

/*
|--------------------------------------------------------------------------
| Online-return fixtures (Session 5.6 — the WF-11 battery)
|--------------------------------------------------------------------------
|
| Shared by OnlineReturnTest.php AND OnlineReturnConcurrencyTest.php
| (Pest only evaluates the test files a given run includes, so shared
| helpers live HERE — the tests/Pest.php convention). Every fixture is
| driven through the REAL services: the Phase 4 online lifecycle (create
| → confirm → transfer approve/dispatch → receive at online → courier
| dispatch → delivery / cancel) and the 5.6 return flows.
*/

/** The online-channel cash account (one exists from Phase 4). */
/**
 * Ensure an expense head exists and return its NAME, ready to pass to
 * ExpenseService::submit() — categories are managed heads since the owner's
 * request of 2026-12-29 (the service refuses any other category).
 */
function expenseHead(string $name, ?string $description = null): string
{
    return ExpenseCategory::query()
        ->firstOrCreate(['name' => $name], ['description' => $description, 'is_active' => true])
        ->name;
}

function orpOnlineAccount(): CashAccount
{
    return CashAccount::where('account_type', CashAccount::TYPE_ONLINE_CHANNEL)->firstOrFail();
}

/** A branch cash account (the 5.4 hand-off seeds one per physical branch). */
function orpBranchAccount(int $branchId): CashAccount
{
    return CashAccount::where('account_type', CashAccount::TYPE_BRANCH)->where('branch_id', $branchId)->firstOrFail();
}

/**
 * Give an account an opening balance the HONEST way — an opening_balance
 * ledger row + the mirror update (every unit of balance has a ledger row;
 * the mirror-== sum(ledger) invariant stays meaningful).
 */
function orpFundAccount(CashAccount $account, float $amount): void
{
    DB::table('cash_transactions')->insert([
        'cash_account_id' => $account->id,
        'transaction_type' => 'opening_balance',
        'amount' => $amount,
        'balance_after' => $amount,
        'reference_type' => null,
        'reference_id' => null,
        'performed_by' => DB::table('users')->min('id') ?? 1,
        'performed_at' => now(),
        'notes' => 'test opening balance',
    ]);

    $account->update(['current_balance' => $amount]);
}

/**
 * Drive an order to `delivered` through the REAL Phase 4 service path
 * (create → [advance: recordAdvance] → confirm → transfer
 * approve/dispatch → receive at online → courier dispatch → delivered).
 * One garment per item at the source branch (one item = one garment).
 *
 * @return array{0: OnlineOrder, 1: Collection<int, OnlineOrderItem>, 2: Collection<int, Garment>}
 */
function orpDeliveredOrder(Branch $sourceBranch, int $unitCount = 1, string $paymentMethod = 'advance', float $unitPrice = 1500.0, string $phone = '01712555000'): array
{
    [$product] = productWithPrice($unitPrice, (float) max(0, $unitPrice / 2));

    foreach (range(1, $unitCount) as $i) {
        availableGarmentAtBranch($sourceBranch, $product);
    }

    $staff = onlineTeamMember();

    $items = [];

    for ($i = 0; $i < $unitCount; $i++) {
        $items[] = ['product_id' => $product->id, 'final_price' => $unitPrice];
    }

    $order = app(OnlineOrderService::class)->createOrder([
        'phone' => $phone,
        'customer_name' => 'Online Return Customer',
        'customer_address' => 'House 12, Road 3, Dhanmondi, Dhaka',
        'payment_method' => $paymentMethod,
        'items' => $items,
    ], $staff);

    if ($paymentMethod === 'advance') {
        // The dispatch precondition: advance orders dispatch only from
        // advance_received (4.6) — record the money through the REAL 4.7
        // authority.
        app(OnlinePaymentService::class)->recordAdvance($order, onlineSupervisor(), 'bkash', 'TRX-ORP-'.uniqid());
    }

    $order = app(OnlineOrderService::class)->confirmOrder($order, $staff);

    $sourceSupervisor = supervisor($sourceBranch);

    foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
        $transfer = TransferRequest::findOrFail($item->transfer_request_id);
        app(TransferService::class)->approve($transfer, $sourceSupervisor);
        app(TransferService::class)->dispatch($transfer->fresh(), $sourceSupervisor);
    }

    $receiver = adminUser();
    auth()->login($receiver);

    foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
        $transfer = TransferRequest::findOrFail($item->transfer_request_id);
        app(TransferService::class)->receive($transfer->fresh(), $receiver, [$item->garment_id]);
    }

    auth()->logout();

    $order = app(OnlineOrderService::class)->dispatchToCourier($order->fresh(), onlineSupervisor(), 'Pathao', 'PTH-ORP-'.uniqid());
    $order = app(OnlineOrderService::class)->markDelivered($order->fresh(), onlineSupervisor());

    $fresh = $order->fresh();
    expect($fresh->status)->toBe(OnlineOrder::STATUS_DELIVERED, 'fixture precondition — the 4.6 gate fired');

    $freshItems = $fresh->items()->orderBy('id')->get();
    $garments = $freshItems->map(fn ($item) => Garment::findOrFail($item->garment_id));

    return [$fresh, $freshItems, $garments];
}

/**
 * Drive an order to the cancel-after-dispatch output (4.6): courier-
 * dispatched, then cancelDispatchedOrder — advance ⇒ refund_pending,
 * cod ⇒ cancelled. Garments stay sold at the online channel.
 */
function orpCancelledAfterDispatch(Branch $sourceBranch, int $unitCount = 1, string $paymentMethod = 'advance', float $unitPrice = 1500.0): array
{
    [$order, $items, $garments] = orpDispatchedOrder($sourceBranch, $unitCount, $paymentMethod, $unitPrice);

    $order = app(OnlineOrderService::class)->cancelDispatchedOrder($order->fresh(), onlineSupervisor(), 'Customer refused the delivery');

    $fresh = $order->fresh();
    expect($fresh->status)->toBe(
        $paymentMethod === 'advance' ? OnlineOrder::STATUS_REFUND_PENDING : OnlineOrder::STATUS_CANCELLED,
        'fixture precondition — the 4.6 cancel mapping fired'
    );

    $freshItems = $fresh->items()->orderBy('id')->get();
    $freshGarments = $freshItems->map(fn ($item) => Garment::findOrFail($item->garment_id));

    return [$fresh, $freshItems, $freshGarments];
}

/**
 * The courier-dispatched stage of orpDeliveredOrder without delivery —
 * used by the cancel-after-dispatch fixture (the cancellation happens at
 * courier_dispatched).
 *
 * @return array{0: OnlineOrder, 1: Collection<int, OnlineOrderItem>, 2: Collection<int, Garment>}
 */
function orpDispatchedOrder(Branch $sourceBranch, int $unitCount = 1, string $paymentMethod = 'advance', float $unitPrice = 1500.0): array
{
    [$product] = productWithPrice($unitPrice, (float) max(0, $unitPrice / 2));

    foreach (range(1, $unitCount) as $i) {
        availableGarmentAtBranch($sourceBranch, $product);
    }

    $staff = onlineTeamMember();

    $items = [];

    for ($i = 0; $i < $unitCount; $i++) {
        $items[] = ['product_id' => $product->id, 'final_price' => $unitPrice];
    }

    $order = app(OnlineOrderService::class)->createOrder([
        'phone' => '01712559999',
        'customer_name' => 'Cancelled Order Customer',
        'customer_address' => 'House 12, Road 3, Dhanmondi, Dhaka',
        'payment_method' => $paymentMethod,
        'items' => $items,
    ], $staff);

    if ($paymentMethod === 'advance') {
        app(OnlinePaymentService::class)->recordAdvance($order, onlineSupervisor(), 'nagad', 'TRX-ORPC-'.uniqid());
    }

    $order = app(OnlineOrderService::class)->confirmOrder($order, $staff);

    $sourceSupervisor = supervisor($sourceBranch);

    foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
        $transfer = TransferRequest::findOrFail($item->transfer_request_id);
        app(TransferService::class)->approve($transfer, $sourceSupervisor);
        app(TransferService::class)->dispatch($transfer->fresh(), $sourceSupervisor);
    }

    $receiver = adminUser();
    auth()->login($receiver);

    foreach ($order->fresh()->items()->orderBy('id')->get() as $item) {
        $transfer = TransferRequest::findOrFail($item->transfer_request_id);
        app(TransferService::class)->receive($transfer->fresh(), $receiver, [$item->garment_id]);
    }

    auth()->logout();

    $order = app(OnlineOrderService::class)->dispatchToCourier($order->fresh(), onlineSupervisor(), 'RedX', 'RX-ORP-'.uniqid());

    $fresh = $order->fresh();
    $freshItems = $fresh->items()->orderBy('id')->get();
    $garments = $freshItems->map(fn ($item) => Garment::findOrFail($item->garment_id));

    return [$fresh, $freshItems, $garments];
}

/** receive + approve (committed) — the completion-ready fixture. */
function orpApprovedReturn(array $orderBundle, ?User $initiator = null, array $dispositions = []): SalesReturn
{
    [$order, $items] = $orderBundle;
    $service = app(OnlineReturnService::class);

    $initiator ??= onlineTeamMember();

    $return = $service->receiveOnlineReturn(
        $order->fresh(),
        $items->pluck('id')->all(),
        'Does not fit',
        $initiator,
        $dispositions,
    );

    $approver = onlineSupervisor();
    $service->approveOnlineReturn($return, $approver);

    return $return->fresh(['items']);
}

/** Drive the ROUTE-BACK transfers through the STANDARD engine to receive. */
function orpRouteAndReceive(SalesReturn $return, User $processor, Branch $sourceBranch): void
{
    $transfers = TransferRequest::where('from_branch_id', $return->branch_id)
        ->where('to_branch_id', $sourceBranch->id)
        ->where('notes', 'like', '%'.$return->return_number.'%')
        ->orderBy('id')
        ->get();

    expect($transfers)->not()->toBeEmpty('the route-back created the transfer requests');

    // Session 5.7: the transfer-actor grant landed — the ONLINE SUPERVISOR
    // approves + dispatches the route-back at the online channel (the
    // docs/05 matrix rows); the source branch receives (its own supervisor).
    $onlineApprover = onlineSupervisor();

    foreach ($transfers as $transfer) {
        app(TransferService::class)->approve($transfer->fresh(), $onlineApprover);
        app(TransferService::class)->dispatch($transfer->fresh(), $onlineApprover);
        app(TransferService::class)->receive($transfer->fresh(), supervisor($sourceBranch), $transfer->items()->pluck('garment_id')->all());
    }
}

/** The REAL WF-16 settlement (money lands on the online account). */
function orpSettleCodOrder(OnlineOrder $order): void
{
    $settlementService = app(CourierSettlementService::class);

    $classified = $settlementService->createSettlement([
        'settlement_date' => now()->toDateString(),
        'net_amount_received' => (float) $order->total_amount,
        'notes' => 'WF-11 COD-refund fixture',
    ], [[
        'courier_tracking_ref' => $order->courier_tracking_number,
        'cod_collected' => (float) $order->total_amount,
        'courier_charge' => 0,
        'cod_fee' => 0,
        'net_amount' => (float) $order->total_amount,
    ]], onlineSupervisor());

    $settlementService->confirmSettlement($classified, onlineSupervisor());
}
