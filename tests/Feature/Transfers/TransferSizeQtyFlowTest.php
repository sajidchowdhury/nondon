<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use App\Modules\Transfers\Http\Livewire\Transfers\TransferCreate;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);

    $this->service = app(TransferService::class);
    $this->main = Branch::where('code', 'M')->first();
    $this->b1 = Branch::where('code', 'B1')->first();
});

/**
 * One available garment of a product/size pair at the branch, with its
 * projection row in step (the factory mirrors the row, the update keeps the
 * branch honest — the same fixture discipline as availableGarmentAtBranch).
 */
function sizedGarmentAt(Branch $branch, Product $product, ProductSize $size): Garment
{
    $garment = Garment::factory()
        ->available()
        ->atBranch($branch)
        ->forProduct($product, $size)
        ->create();

    GarmentCurrentStock::where('garment_id', $garment->id)->update([
        'current_branch_id' => $branch->id,
        'current_status' => Garment::STATUS_AVAILABLE,
    ]);

    return $garment->fresh();
}

/**
 * A product named for the challan, with a size and `qty` available pieces
 * of that size at the branch.
 */
function sizedStock(Branch $branch, string $sizeLabel, int $qty, ?string $name = null): array
{
    [$product] = productWithPrice(1000, 500);
    if ($name !== null) {
        $product->update(['name' => $name]);
    }
    $size = ProductSize::factory()->create(['product_id' => $product->id, 'size_label' => $sizeLabel]);

    $garments = [];
    for ($i = 0; $i < $qty; $i++) {
        $garments[] = sizedGarmentAt($branch, $product, $size);
    }

    return [$product, $size, $garments];
}

/** The branch's available piece count for one product/size pair. */
function liveStock(Branch $branch, Product $product, ?ProductSize $size): int
{
    return Garment::query()
        ->available()
        ->forBranch($branch->id)
        ->forProduct($product->id)
        ->forSize($size?->id)
        ->count();
}

/*
|--------------------------------------------------------------------------
| createSizeTransfer — the challan flow engine
|--------------------------------------------------------------------------
*/
describe('createSizeTransfer', function () {
    it('picks the OLDEST pieces first (FIFO by garment id) and dispatches them', function () {
        [$product, $size, $garments] = sizedStock($this->main, '35', 3);
        // $garments are created in ascending id order.
        $oldest = collect($garments)->sortBy('id')->take(2)->pluck('id')->all();
        $newest = collect($garments)->sortByDesc('id')->first();

        $mainSup = supervisor($this->main);
        $request = $this->service->createSizeTransfer($mainSup, $this->main, $this->b1, [
            ['product_id' => $product->id, 'product_size_id' => $size->id, 'qty' => 2],
        ]);

        expect($request->status)->toBe(TransferRequest::STATUS_DISPATCHED)
            ->and($request->items()->count())->toBe(2)
            ->and($request->items()->pluck('garment_id')->sort()->values()->all())->toBe($oldest)
            ->and($newest->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE, 'the newest piece stays on the shelf')
            ->and(liveStock($this->main, $product, $size))->toBe(1);

        // The full ledger story per dispatched piece: reservation THEN dispatch.
        foreach ($oldest as $garmentId) {
            $types = InventoryMovement::where('garment_id', $garmentId)
                ->orderBy('id')->pluck('movement_type')->all();
            expect($types)->toBe([
                InventoryMovement::TYPE_RESERVATION,
                InventoryMovement::TYPE_TRANSFER_DISPATCH,
            ]);
        }
    });

    it('transfers size by size — one size does not touch another', function () {
        [$product] = productWithPrice(1000, 500);
        $size35 = ProductSize::factory()->create(['product_id' => $product->id, 'size_label' => '35']);
        $size38 = ProductSize::factory()->create(['product_id' => $product->id, 'size_label' => '38']);

        for ($i = 0; $i < 2; $i++) {
            sizedGarmentAt($this->main, $product, $size35);
        }
        for ($i = 0; $i < 5; $i++) {
            sizedGarmentAt($this->main, $product, $size38);
        }

        $mainSup = supervisor($this->main);
        $request = $this->service->createSizeTransfer($mainSup, $this->main, $this->b1, [
            ['product_id' => $product->id, 'product_size_id' => $size35->id, 'qty' => 2],
            ['product_id' => $product->id, 'product_size_id' => $size38->id, 'qty' => 1],
        ]);

        expect($request->items()->count())->toBe(3)
            ->and(liveStock($this->main, $product, $size35))->toBe(0)
            ->and(liveStock($this->main, $product, $size38))->toBe(4);
    });

    it('merges duplicate rows of the same product/size into one need', function () {
        [$product, $size] = sizedStock($this->main, '35', 4);

        $mainSup = supervisor($this->main);
        $request = $this->service->createSizeTransfer($mainSup, $this->main, $this->b1, [
            ['product_id' => $product->id, 'product_size_id' => $size->id, 'qty' => 2],
            ['product_id' => $product->id, 'product_size_id' => $size->id, 'qty' => 2],
        ]);

        expect($request->items()->count())->toBe(4);
    });

    it('handles a SIZELESS product as one line', function () {
        [$product] = productWithPrice(1000, 500);
        $g1 = availableGarmentAtBranch($this->main, $product);
        $g2 = availableGarmentAtBranch($this->main, $product);

        $mainSup = supervisor($this->main);
        $request = $this->service->createSizeTransfer($mainSup, $this->main, $this->b1, [
            ['product_id' => $product->id, 'product_size_id' => null, 'qty' => 2],
        ]);

        expect($request->items()->count())->toBe(2)
            ->and($g1->fresh()->current_status)->toBe(Garment::STATUS_IN_TRANSIT)
            ->and($g2->fresh()->current_status)->toBe(Garment::STATUS_IN_TRANSIT);
    });

    it('refuses qty above stock BEFORE any lock, with zero side effects', function () {
        [$product, $size] = sizedStock($this->main, '35', 2);
        $mainSup = supervisor($this->main);

        try {
            $this->service->createSizeTransfer($mainSup, $this->main, $this->b1, [
                ['product_id' => $product->id, 'product_size_id' => $size->id, 'qty' => 3],
            ]);
            $this->fail('over-stock transfer must be refused');
        } catch (ValidationException $e) {
            $message = $e->errors()['garments'][0];
            expect($message)->toContain('only 2')
                ->and($message)->toContain('35');
        }

        expect(liveStock($this->main, $product, $size))->toBe(2)
            ->and(TransferRequest::count())->toBe(0);
    });

    it('refuses when the size is not an active size of the product', function () {
        [$product, $size] = sizedStock($this->main, '35', 1);
        $size->update(['is_active' => false]);

        $mainSup = supervisor($this->main);

        $this->expectException(ValidationException::class);
        $this->service->createSizeTransfer($mainSup, $this->main, $this->b1, [
            ['product_id' => $product->id, 'product_size_id' => $size->id, 'qty' => 1],
        ]);
    });

    it('refuses a requester sourcing from a branch they do not belong to', function () {
        [$product, $size] = sizedStock($this->main, '35', 1);
        $b1Sup = supervisor($this->b1);

        $this->expectException(AuthorizationException::class);
        $this->service->createSizeTransfer($b1Sup, $this->main, $this->b1, [
            ['product_id' => $product->id, 'product_size_id' => $size->id, 'qty' => 1],
        ]);
    });
});

/*
|--------------------------------------------------------------------------
| cancelInTransit — the challan flow's mistake-escape
|--------------------------------------------------------------------------
*/
describe('cancelInTransit', function () {
    it('returns ALL in-transit goods to the source branch stock and cancels the request', function () {
        [$product, $size, $garments] = sizedStock($this->main, '35', 3);
        $mainSup = supervisor($this->main);
        $request = $this->service->createSizeTransfer($mainSup, $this->main, $this->b1, [
            ['product_id' => $product->id, 'product_size_id' => $size->id, 'qty' => 3],
        ]);

        expect(liveStock($this->main, $product, $size))->toBe(0);

        $request = $this->service->cancelInTransit($request, $mainSup, 'wrong branch chosen');

        expect($request->status)->toBe(TransferRequest::STATUS_CANCELLED)
            ->and($request->rejection_reason)->toBe('wrong branch chosen')
            ->and(liveStock($this->main, $product, $size))->toBe(3, 'every piece is back on the shelf');

        foreach ($garments as $garment) {
            expect($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
                ->and((int) $garment->fresh()->current_branch_id)->toBe($this->main->id);

            // The ledger keeps the full story: reserve → dispatch → undo.
            $types = InventoryMovement::where('garment_id', $garment->id)
                ->orderBy('id')->pluck('movement_type')->all();
            expect($types)->toBe([
                InventoryMovement::TYPE_RESERVATION,
                InventoryMovement::TYPE_TRANSFER_DISPATCH,
                InventoryMovement::TYPE_TRANSFER_CANCEL,
            ]);
        }
    });

    it('closes the window once anything has been received', function () {
        [$product, $size, $garments] = sizedStock($this->main, '35', 2);
        $mainSup = supervisor($this->main);
        $b1Sup = supervisor($this->b1);
        $request = $this->service->createSizeTransfer($mainSup, $this->main, $this->b1, [
            ['product_id' => $product->id, 'product_size_id' => $size->id, 'qty' => 2],
        ]);

        // The destination receives ONE of two — a shortage with a reason.
        $this->service->receive($request->fresh(), $b1Sup, [$garments[0]->id], 'one piece missing');

        $this->expectException(ValidationException::class);
        $this->service->cancelInTransit($request->fresh(), $mainSup, 'too late');
    });

    it('refuses a non-requester, non-admin actor', function () {
        [$product, $size] = sizedStock($this->main, '35', 1);
        $mainSup = supervisor($this->main);
        $request = $this->service->createSizeTransfer($mainSup, $this->main, $this->b1, [
            ['product_id' => $product->id, 'product_size_id' => $size->id, 'qty' => 1],
        ]);

        $otherSup = supervisor($this->b1);

        $this->expectException(AuthorizationException::class);
        $this->service->cancelInTransit($request, $otherSup, 'not mine');
    });
});

/*
|--------------------------------------------------------------------------
| The challan — the printable delivery document
|--------------------------------------------------------------------------
*/
describe('the challan route', function () {
    it('renders product, size, qty, from and to for an involved supervisor', function () {
        [$product, $size] = sizedStock($this->main, '35', 2, 'Floral Gown');
        $mainSup = supervisor($this->main);
        $request = $this->service->createSizeTransfer($mainSup, $this->main, $this->b1, [
            ['product_id' => $product->id, 'product_size_id' => $size->id, 'qty' => 2],
        ]);

        $response = $this->actingAs($mainSup)->get(route('transfers.challan', $request));

        $response->assertStatus(200);
        $response->assertSee('Floral Gown');
        $response->assertSee('35');
        $response->assertSee($this->main->name);
        $response->assertSee($this->b1->name);
        $response->assertSee($request->request_number);
        $response->assertSee(__('Received by (To Branch)'));
    });

    it('is 403 for a supervisor of an unrelated branch', function () {
        [$product, $size] = sizedStock($this->main, '35', 1);
        $mainSup = supervisor($this->main);
        $request = $this->service->createSizeTransfer($mainSup, $this->main, $this->b1, [
            ['product_id' => $product->id, 'product_size_id' => $size->id, 'qty' => 1],
        ]);

        // B2 exists in the seeder and is involved in nothing here.
        $b2 = Branch::where('code', 'B2')->first();
        $b2Sup = supervisor($b2);

        $this->actingAs($b2Sup)->get(route('transfers.challan', $request))->assertForbidden();
    });

    it('"Create Transfer" opens the challan in a NEW tab and the screen stays put for the next one (owner request 2026-12-29)', function () {
        [$product, $size] = sizedStock($this->main, '35', 2, 'Floral Gown');
        $mainSup = supervisor($this->main);

        $component = Livewire::actingAs($mainSup)
            ->test(TransferCreate::class)
            ->set('fromBranchId', $this->main->id)
            ->set('toBranchId', $this->b1->id)
            ->set('notes', 'two gowns')
            ->call('submitLines', [['product_id' => $product->id, 'product_size_id' => $size->id, 'qty' => 2]])
            ->assertHasNoErrors();

        $request = TransferRequest::firstOrFail();
        $challan = route('transfers.challan', $request);

        // Not a redirect to the challan any more: the browser is told to open it
        // beside this screen, which resets (notes cleared, the picker emptied).
        $component->assertDispatched('open-challan', url: $challan)
            ->assertDispatched('transfer-context-changed')
            ->assertSet('challanUrl', $challan)
            ->assertSet('notes', '')
            ->assertSee('Open the challan again', false)
            ->assertSee('target="_blank"', false);
    });
});
