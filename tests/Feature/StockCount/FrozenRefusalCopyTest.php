<?php

/*
|--------------------------------------------------------------------------
| Session 7.2 — the frozen refusal copy on EVERY path (docs/25 §3.7
| decision 16 — WF-18 step 4 "blocked with message")
|--------------------------------------------------------------------------
|
| The POS has carried "frozen for stock count" since Phase 3. Session 7.2
| adds the named copy to every other path that refuses a garment on its
| status: the transfer request, the transfer dispatch, the online order
| confirmation, the online courier dispatch, the physical return
| completion and the online return initiation — through ONE helper
| (Inventory\Support\FrozenGarmentRefusal) the services consult first.
|
| Two fixture styles, both honest about what they prove:
|
|  - THE REAL FREEZE where the path can reach a frozen garment in
|    production (the POS sale, the transfer request, the online
|    confirmation, the courier dispatch of channel stock, ...): the garment
|    is frozen through StockCountService::initiate() — a governed
|    stock_count_freeze movement, never a status write.
|
|  - A CONSTRUCTED FROZEN STATE where the freeze can never reach the
|    garment in practice (a `sold` garment under a return can never be
|    frozen — the freeze acts on available|clearance only): the garment's
|    status is set directly as a fixture, exactly like SaleServiceTest's
|    Phase 3 frozen case. The test pins the COPY at the site; the
|    impossibility of the state is the point, documented inline.
|
| Every refusal is also a zero-side-effects assertion: no movement, no
| document, nothing sold/reserved/restored — the freeze is a STATUS block
| that every path honors before any write.
*/

use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Support\FrozenGarmentRefusal;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Returns\Services\OnlineReturnService;
use App\Modules\Returns\Services\ReturnService;
use App\Modules\Sales\Exceptions\GarmentNotAvailableException;
use App\Modules\Sales\Models\SaleInvoice;
use App\Modules\Sales\Services\SaleService;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Services\StockCountService;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->channel = Branch::where('is_online_channel', true)->first();
});

/*
|--------------------------------------------------------------------------
| Helpers (frc-prefixed — Pest file-scope functions are global)
|--------------------------------------------------------------------------
*/

/** Freeze a branch's sellable stock through the REAL initiate — a governed freeze, never a status write. */
function frcFreeze(Branch $branch): StockCount
{
    $actor = $branch->isOnlineChannel() ? onlineSupervisor() : supervisor($branch);

    return app(StockCountService::class)->initiate($actor, $branch, StockCount::SCOPE_FULL, null, StockCount::FREEZE_FULL_BRANCH, 'WF-18 freeze fixture');
}

/** The constructed frozen state (see the header) — garment + projection, no movement. */
function frcConstructFrozen(Garment $garment): void
{
    $garment->update(['current_status' => Garment::STATUS_FROZEN]);
    GarmentCurrentStock::where('garment_id', $garment->id)->update(['current_status' => Garment::STATUS_FROZEN]);
}

function frcExpectFrozenCopy(callable $attempt, string $needle = 'frozen for stock count'): void
{
    try {
        $attempt();
        test()->fail("Expected a refusal naming \"{$needle}\"");
    } catch (ValidationException $e) {
        $message = collect($e->errors())->flatten()->first();
        expect($message)->toContain($needle);
    }
}

/** Drive an online order to `transfers_received` (stock available AT the channel) — the 4.x dispatch fixture, inline. */
function frcDispatchReadyOrder(Branch $sourceBranch, Product $product, int $unitCount = 1): array
{
    for ($i = 0; $i < $unitCount; $i++) {
        availableGarmentAtBranch($sourceBranch, $product);
    }

    $staff = onlineTeamMember();
    $items = [];
    for ($i = 0; $i < $unitCount; $i++) {
        $items[] = ['product_id' => $product->id, 'final_price' => 1500.0];
    }

    $order = app(OnlineOrderService::class)->createOrder([
        'phone' => '01712000077',
        'customer_name' => 'Frozen Copy Customer',
        'customer_address' => 'House 12, Road 3, Dhanmondi, Dhaka',
        'payment_method' => 'cod',
        'items' => $items,
    ], $staff);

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

    $fresh = $order->fresh();
    $freshItems = $fresh->items()->orderBy('id')->get();

    return [
        'order' => $fresh,
        'items' => $freshItems,
        'garments' => $freshItems->map(fn ($item) => Garment::findOrFail($item->garment_id)),
    ];
}

/*
|--------------------------------------------------------------------------
| The helper itself
|--------------------------------------------------------------------------
*/

describe('FrozenGarmentRefusal — the one copy, consulted first', function () {
    it('returns the named copy for a frozen garment and null for every other status or a missing garment', function () {
        $frozen = Garment::factory()->create(['current_status' => Garment::STATUS_FROZEN]);
        $available = Garment::factory()->create();
        $sold = Garment::factory()->create(['current_status' => Garment::STATUS_SOLD]);

        expect(FrozenGarmentRefusal::copy($frozen, 'a transfer request'))
            ->toBe('Garment '.$frozen->barcode.' is frozen for stock count — a transfer request is blocked until the count is released.')
            ->and(FrozenGarmentRefusal::copy($available, 'a transfer request'))->toBeNull()
            ->and(FrozenGarmentRefusal::copy($sold, 'a transfer request'))->toBeNull()
            ->and(FrozenGarmentRefusal::copy(null, 'a transfer request'))->toBeNull();
    });
});

/*
|--------------------------------------------------------------------------
| POS — the sale (service-level; the scan-time copy has existed since Phase 3)
|--------------------------------------------------------------------------
*/

describe('POS sale — a frozen garment is refused by status with the named copy', function () {
    it('SaleService::complete throws GarmentNotAvailableException carrying the frozen status AND the frozen message; no invoice, no movement', function () {
        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($this->b1, $product);

        frcFreeze($this->b1);

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_FROZEN);

        $salesperson = salesperson($this->b1);
        $this->actingAs($salesperson);

        try {
            app(SaleService::class)->complete($salesperson, $this->b1, [
                'sale_type' => 'retail',
                'items' => [['garment_id' => $garment->id]],
                'payments' => [['method' => 'cash', 'amount' => 1000]],
            ]);
            $this->fail('POS must not sell a garment frozen by a stock count');
        } catch (GarmentNotAvailableException $e) {
            expect($e->garmentId)->toBe($garment->id)
                ->and($e->currentStatus)->toBe(Garment::STATUS_FROZEN)
                ->and($e->getMessage())->toContain('frozen for stock count')
                ->and($e->toPayload()['current_status'])->toBe(Garment::STATUS_FROZEN);
        }

        expect(InventoryMovement::where('movement_type', InventoryMovement::TYPE_SALE)->count())->toBe(0)
            ->and(InventoryMovement::where('garment_id', $garment->id)->count())->toBe(1, 'only the freeze movement')
            ->and(SaleInvoice::count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Transfers — the request and the dispatch
|--------------------------------------------------------------------------
*/

describe('transfers — the request and the dispatch refuse a frozen garment by name', function () {
    it('createRequest refuses a garment frozen by a count at the source branch — the copy names the freeze; no request, no reservation', function () {
        $garment = availableGarmentAtBranch($this->b1);
        frcFreeze($this->b1);

        frcExpectFrozenCopy(fn () => app(TransferService::class)->createRequest(
            supervisor($this->b1),
            $this->b1,
            $this->b2,
            [$garment->id],
        ));

        expect(TransferRequest::count())->toBe(0)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RESERVATION)->count())->toBe(0);
    });

    it('dispatch refuses a request whose garment is frozen (a constructed state — the freeze cannot reach a reserved garment) — the copy names the freeze; the request stays approved', function () {
        $garment = availableGarmentAtBranch($this->b1);
        $request = app(TransferService::class)->createRequest(supervisor($this->b1), $this->b1, $this->b2, [$garment->id]);
        app(TransferService::class)->approve($request->fresh(), adminUser());

        // The constructed frozen state: a reserved garment is never frozen
        // in production (the freeze acts on available|clearance only) — the
        // dispatch site's copy is what this test pins.
        frcConstructFrozen($garment->fresh());

        frcExpectFrozenCopy(fn () => app(TransferService::class)->dispatch($request->fresh(), supervisor($this->b1)));

        expect($request->fresh()->status)->toBe(TransferRequest::STATUS_APPROVED)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_TRANSFER_DISPATCH)->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Online — the confirmation and the courier dispatch
|--------------------------------------------------------------------------
*/

describe('online orders — the confirmation and the courier dispatch refuse a frozen garment by name', function () {
    it('confirmOrder refuses a sourced garment frozen by a count at its source branch — nothing reserved', function () {
        [$product] = productWithPrice(1500, 750);
        $garment = availableGarmentAtBranch($this->b1, $product);
        $staff = onlineTeamMember();

        $order = app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000078',
            'customer_name' => 'Frozen Confirm Customer',
            'customer_address' => 'House 12, Road 3, Dhanmondi, Dhaka',
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'final_price' => 1500.0, 'source_branch_id' => $this->b1->id]],
        ], $staff);

        frcFreeze($this->b1);

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_FROZEN);

        frcExpectFrozenCopy(fn () => app(OnlineOrderService::class)->confirmOrder($order->fresh(), $staff));

        expect($order->fresh()->status)->toBe(OnlineOrder::STATUS_PENDING_CONFIRMATION)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RESERVATION)->count())->toBe(0);
    });

    it('createOrder names the freeze when the SELECTED source branch\'s stock is frozen — the generic "no available stock" copy is replaced', function () {
        [$product] = productWithPrice(1500, 750);
        $garment = availableGarmentAtBranch($this->b1, $product);

        frcFreeze($this->b1);

        frcExpectFrozenCopy(fn () => app(OnlineOrderService::class)->createOrder([
            'phone' => '01712000079',
            'customer_name' => 'Frozen Create Customer',
            'customer_address' => 'House 12, Road 3, Dhanmondi, Dhaka',
            'payment_method' => 'cod',
            'items' => [['product_id' => $product->id, 'final_price' => 1500.0, 'source_branch_id' => $this->b1->id]],
        ], onlineTeamMember()));

        expect(OnlineOrder::count())->toBe(0);
    });

    it('dispatchToCourier refuses channel stock frozen by the online supervisor\'s count — the copy names the freeze; nothing sold', function () {
        [$product] = productWithPrice(1500, 750);
        ['order' => $order, 'garments' => $garments] = frcDispatchReadyOrder($this->b1, $product);

        expect($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($garments[0]->fresh()->current_branch_id)->toBe($this->channel->id);

        frcFreeze($this->channel);

        expect($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_FROZEN);

        frcExpectFrozenCopy(fn () => app(OnlineOrderService::class)->dispatchToCourier($order->fresh(), onlineSupervisor(), 'Pathao', 'PTH-FRC-001'));

        expect(InventoryMovement::where('movement_type', InventoryMovement::TYPE_SALE)->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Returns — the physical completion and the online initiation
|--------------------------------------------------------------------------
*/

describe('returns — the physical completion and the online initiation refuse a frozen garment by name', function () {
    it('completePhysicalReturn refuses a frozen return garment (a constructed state — a sold garment is never frozen) — nothing restored', function () {
        [$product] = productWithPrice(1000, 500);
        $garment = availableGarmentAtBranch($this->b1, $product);
        $seller = salesperson($this->b1);
        $this->actingAs($seller);
        $invoice = app(SaleService::class)->complete($seller, $this->b1, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);

        $return = app(ReturnService::class)->initiatePhysicalReturn($invoice, [$garment->id], 'Fixture return', $seller);
        app(ReturnService::class)->approveReturn($return->fresh(), supervisor($this->b1));

        // The constructed frozen state (the freeze acts on available|clearance
        // only — a sold garment under a return can never be frozen in
        // production); the completion site's copy is what this test pins.
        frcConstructFrozen($garment->fresh());

        frcExpectFrozenCopy(fn () => app(ReturnService::class)->completePhysicalReturn($return->fresh(), $seller, 'cash'));

        expect($return->fresh()->refund_status)->toBe(SalesReturn::REFUND_STATUS_APPROVED)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RETURN_FROM_CUSTOMER)->count())->toBe(0);
    });

    it('receiveOnlineReturn refuses a frozen delivered-order garment (a constructed state) — no return document', function () {
        [$order, $items, $garments] = orpDeliveredOrder($this->b1, 1);

        frcConstructFrozen($garments[0]->fresh());

        frcExpectFrozenCopy(fn () => app(OnlineReturnService::class)->receiveOnlineReturn(
            $order->fresh(),
            [$items[0]->id],
            'Changed her mind',
            onlineTeamMember(),
        ));

        expect(SalesReturn::count())->toBe(0);
    });
});
