<?php

use App\Modules\Inventory\Models\Garment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Transfers\Http\Livewire\Transfers\TransferCreate;
use App\Modules\Transfers\Http\Livewire\Transfers\TransferList;
use App\Modules\Transfers\Http\Livewire\Transfers\TransferView;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);
});

/*
|--------------------------------------------------------------------------
| Transfer list — authorization + scoping
|--------------------------------------------------------------------------
*/
describe('transfer list', function () {
    it('loads for a supervisor', function () {
        $branch = Branch::where('code', 'M')->first();
        $supervisor = supervisor($branch);

        $response = $this->actingAs($supervisor)->get(route('transfers.index'));
        $response->assertStatus(200);
        $response->assertSee('Transfers');
    });

    it('loads for admin', function () {
        $admin = adminUser();
        $response = $this->actingAs($admin)->get(route('transfers.index'));
        $response->assertStatus(200);
    });

    it('is 403 for a salesperson (no transfer permissions)', function () {
        $branch = Branch::where('code', 'B1')->first();
        $salesperson = salesperson($branch);

        $response = $this->actingAs($salesperson)->get(route('transfers.index'));
        $response->assertForbidden();
    });

    it('shows transfers involving the user\'s branch', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $mainSup = supervisor($main);
        $b1Sup = supervisor($b1);

        // Create a transfer M → B1 as M's supervisor.
        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);
        $request = app(TransferService::class)->createRequest($mainSup, $main, $b1, [$g->id]);

        // M's supervisor sees it in the list.
        $response = $this->actingAs($mainSup)->get(route('transfers.index'));
        $response->assertStatus(200);
        $response->assertSee($request->request_number);

        // B1's supervisor also sees it (incoming).
        $response = $this->actingAs($b1Sup)->get(route('transfers.index'));
        $response->assertStatus(200);
        $response->assertSee($request->request_number);
    });

    it('admin can filter transfer history by an arbitrary date range (3.12.8)', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $mainSup = supervisor($main);

        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);
        $request = app(TransferService::class)->createRequest($mainSup, $main, $b1, [$g->id]);

        // Backdate the request so it is NOT in today's activity window.
        TransferRequest::whereKey($request->id)->update(['requested_at' => now()->subDays(5)]);

        $admin = adminUser();

        // A range covering the backdated transfer finds it.
        $response = $this->actingAs($admin)->get(route('transfers.index'), [
            'dateFrom' => now()->subDays(6)->toDateString(),
            'dateTo' => now()->subDays(4)->toDateString(),
        ]);
        // (HTTP query params are not the Livewire path — the component binds
        // via wire:model; assert through the component below instead.)

        $component = Livewire::actingAs($admin)
            ->withQueryParams([])
            ->test(TransferList::class)
            ->set('dateFrom', now()->subDays(6)->toDateString())
            ->set('dateTo', now()->subDays(4)->toDateString());

        expect($component->viewData('transfers')->getCollection()->pluck('id'))->toContain($request->id);

        // A range that excludes the backdated transfer hides it.
        $component->set('dateFrom', now()->subDay()->toDateString())
            ->set('dateTo', now()->toDateString());

        expect($component->viewData('transfers')->getCollection()->pluck('id'))->not->toContain($request->id);

        // Clearing the filters restores the full history for the admin.
        $component->call('clearFilters');
        expect($component->get('dateFrom'))->toBe('')
            ->and($component->viewData('transfers')->getCollection()->pluck('id'))->toContain($request->id);
    });

    it('non-admin transfer history is pinned to today — server ignores crafted date values (ADR-018, 3.12.8)', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $mainSup = supervisor($main);

        [$product] = productWithPrice(1000, 500);

        // Today's transfer — visible to the branch supervisor.
        $gToday = availableGarmentAtBranch($main, $product);
        $todayRequest = app(TransferService::class)->createRequest($mainSup, $main, $b1, [$gToday->id]);

        // A 5-day-old transfer — NOT part of today's activity.
        $gOld = availableGarmentAtBranch($main, $product);
        $oldRequest = app(TransferService::class)->createRequest($mainSup, $main, $b1, [$gOld->id]);
        TransferRequest::whereKey($oldRequest->id)->update(['requested_at' => now()->subDays(5)]);

        $component = Livewire::actingAs($mainSup)
            ->test(TransferList::class);

        // Mount pins the window to today.
        expect($component->get('dateFrom'))->toBe(now()->toDateString())
            ->and($component->get('dateTo'))->toBe(now()->toDateString());

        // Even a crafted (stale-widened) update is ignored by the server.
        $component->set('dateFrom', now()->subDays(30)->toDateString())
            ->set('dateTo', now()->subDays(2)->toDateString());

        $visibleIds = $component->viewData('transfers')->getCollection()->pluck('id');
        expect($visibleIds)->toContain($todayRequest->id)
            ->and($visibleIds)->not->toContain($oldRequest->id);
    });

    it('non-admin date inputs are rendered disabled with the today-only hint (3.12.8)', function () {
        $main = Branch::where('code', 'M')->first();
        $supervisor = supervisor($main);

        $response = $this->actingAs($supervisor)->get(route('transfers.index'));

        $response->assertStatus(200);
        $html = $response->getContent();
        expect($html)->toContain('disabled')
            ->and($html)->toContain('Date-range history is admin-only');

        // The admin does NOT get disabled inputs.
        $adminHtml = $this->actingAs(adminUser())->get(route('transfers.index'))->getContent();
        expect($adminHtml)->not->toContain('Date-range history is admin-only');
    });

    it('redirects a guest to login', function () {
        $response = $this->get(route('transfers.index'));
        $response->assertRedirect(route('login'));
    });
});

/*
|--------------------------------------------------------------------------
| Transfer create — authorization + cross-branch picker
|--------------------------------------------------------------------------
*/
describe('transfer create — authorization', function () {
    it('loads for a supervisor with transfer.request.create', function () {
        $branch = Branch::where('code', 'M')->first();
        $supervisor = supervisor($branch);

        $response = $this->actingAs($supervisor)->get(route('transfers.create'));
        $response->assertStatus(200);
        $response->assertSee('New Transfer');
    });

    it('is 403 for a salesperson', function () {
        $branch = Branch::where('code', 'B1')->first();
        $salesperson = salesperson($branch);

        $response = $this->actingAs($salesperson)->get(route('transfers.create'));
        $response->assertForbidden();
    });
});

describe('transfer create — size-quantity flow (owner request 2026-12-28)', function () {
    it('the product-search feed returns only products with stock at the source branch, with size-wise counts', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        [$product] = productWithPrice(1000, 500);
        availableGarmentAtBranch($main, $product);
        availableGarmentAtBranch($main, $product);
        availableGarmentAtBranch($b1, $product);

        $response = $this->actingAs($supervisor)
            ->getJson(route('transfers.product-search', ['from_branch_id' => $main->id, 'q' => $product->name]));

        $response->assertOk();
        $results = $response->json('results');
        expect(count($results))->toBe(1)
            ->and($results[0]['id'])->toBe($product->id)
            ->and($results[0]['total_stock'])->toBe(2)
            ->and($results[0]['sizes'])->toHaveCount(1)
            ->and($results[0]['sizes'][0]['stock'])->toBe(2);
    });

    it('the feed counts only AVAILABLE pieces — sold ones never show', function () {
        $main = Branch::where('code', 'M')->first();
        $supervisor = supervisor($main);
        [$product] = productWithPrice(1000, 500);
        availableGarmentAtBranch($main, $product);
        $sold = availableGarmentAtBranch($main, $product);
        $sold->update(['current_status' => Garment::STATUS_SOLD]);

        $response = $this->actingAs($supervisor)
            ->getJson(route('transfers.product-search', ['from_branch_id' => $main->id, 'q' => $product->name]));

        expect($response->json('results.0.total_stock'))->toBe(1);
    });

    it('the feed is 403 for a salesperson (no transfer permissions)', function () {
        $main = Branch::where('code', 'M')->first();
        $salesperson = salesperson($main);

        $this->actingAs($salesperson)
            ->getJson(route('transfers.product-search', ['from_branch_id' => $main->id, 'q' => 'x']))
            ->assertForbidden();
    });

    it('creates a DISPATCHED size-quantity transfer via the UI', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);

        Livewire::actingAs($supervisor)
            ->test(TransferCreate::class)
            ->set('fromBranchId', $main->id)
            ->set('toBranchId', $b1->id)
            ->call('submitLines', [
                ['product_id' => $product->id, 'product_size_id' => null, 'qty' => 1],
            ])
            ->assertHasNoErrors();

        $request = TransferRequest::sole();
        expect($request->status)->toBe(TransferRequest::STATUS_DISPATCHED)
            ->and($request->dispatched_by)->toBe($supervisor->id)
            ->and($request->dispatched_at)->not->toBeNull()
            ->and($request->items()->count())->toBe(1);

        // The goods left the building the moment it committed.
        expect($g->fresh()->current_status)->toBe(Garment::STATUS_IN_TRANSIT);
    });

    it('rejects when source and destination are the same', function () {
        $main = Branch::where('code', 'M')->first();
        $supervisor = supervisor($main);
        [$product] = productWithPrice(1000, 500);

        Livewire::actingAs($supervisor)
            ->test(TransferCreate::class)
            ->set('fromBranchId', $main->id)
            ->set('toBranchId', $main->id)
            ->call('submitLines', [
                ['product_id' => $product->id, 'product_size_id' => null, 'qty' => 1],
            ])
            ->assertHasErrors(['branches']);

        expect(TransferRequest::count())->toBe(0);
    });

    it('rejects when no line carries a quantity', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);

        Livewire::actingAs($supervisor)
            ->test(TransferCreate::class)
            ->set('fromBranchId', $main->id)
            ->set('toBranchId', $b1->id)
            ->call('submitLines', [])
            ->assertHasErrors(['garments']);
    });

    it('refuses a transfer LARGER than stock — the negative-stock guard names the live numbers', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);

        $component = Livewire::actingAs($supervisor)
            ->test(TransferCreate::class)
            ->set('fromBranchId', $main->id)
            ->set('toBranchId', $b1->id)
            ->call('submitLines', [
                ['product_id' => $product->id, 'product_size_id' => null, 'qty' => 2],
            ])
            ->assertHasErrors(['garments']);

        expect($component->errors()->first('garments'))->toContain('only 1');

        // Nothing happened: the piece is untouched and no request exists.
        expect($g->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and(TransferRequest::count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Transfer view — approve / reject / dispatch
|--------------------------------------------------------------------------
*/
describe('transfer view — approve / reject / dispatch', function () {
    it('source supervisor can approve a pending request via the UI', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);
        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$g->id]);

        Livewire::actingAs($supervisor)
            ->test(TransferView::class, ['transfer' => $request])
            ->call('approve')
            ->assertSee('Transfer approved');

        expect($request->fresh()->status)->toBe(TransferRequest::STATUS_APPROVED)
            ->and($g->fresh()->current_status)->toBe(Garment::STATUS_RESERVED);
    });

    it('source supervisor can reject with a reason (releases reservations)', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);
        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$g->id]);

        Livewire::actingAs($supervisor)
            ->test(TransferView::class, ['transfer' => $request])
            ->set('rejectReason', 'Wrong branch')
            ->call('reject')
            ->assertSee('Transfer rejected');

        expect($request->fresh()->status)->toBe(TransferRequest::STATUS_REJECTED)
            ->and($g->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE);
    });

    it('reject requires a reason', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);
        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$g->id]);

        Livewire::actingAs($supervisor)
            ->test(TransferView::class, ['transfer' => $request])
            ->set('rejectReason', '')
            ->call('reject')
            ->assertHasErrors(['rejectReason']);

        expect($request->fresh()->status)->toBe(TransferRequest::STATUS_PENDING);
    });

    it('source supervisor can dispatch an approved request via the UI', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);
        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$g->id]);
        $request = app(TransferService::class)->approve($request, $supervisor);

        Livewire::actingAs($supervisor)
            ->test(TransferView::class, ['transfer' => $request])
            ->call('dispatchTransfer')
            ->assertSee('Transfer dispatched');

        expect($request->fresh()->status)->toBe(TransferRequest::STATUS_DISPATCHED)
            ->and($g->fresh()->current_status)->toBe(Garment::STATUS_IN_TRANSIT);
    });

    it('destination supervisor cannot approve (wrong branch)', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $mainSup = supervisor($main);
        $b1Sup = supervisor($b1);
        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);
        $request = app(TransferService::class)->createRequest($mainSup, $main, $b1, [$g->id]);

        Livewire::actingAs($b1Sup)
            ->test(TransferView::class, ['transfer' => $request])
            ->call('approve')
            ->assertSee('do not have permission');

        expect($request->fresh()->status)->toBe(TransferRequest::STATUS_PENDING);
    });

    it('a salesperson can view an involved transfer but cannot approve (action denied)', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $mainSup = supervisor($main);
        $salesperson = salesperson($b1); // salesperson at B1 (the destination)
        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);
        $request = app(TransferService::class)->createRequest($mainSup, $main, $b1, [$g->id]);

        // The salesperson can view the transfer (B1 is involved).
        $response = $this->actingAs($salesperson)->get(route('transfers.show', $request));
        $response->assertStatus(200);

        // But cannot approve via the Livewire action (no transfer.approve permission).
        Livewire::actingAs($salesperson)
            ->test(TransferView::class, ['transfer' => $request])
            ->call('approve')
            ->assertSee('do not have permission');

        expect($request->fresh()->status)->toBe(TransferRequest::STATUS_PENDING);
    });

    it('cancels a pending request via the UI (requester)', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);
        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$g->id]);

        Livewire::actingAs($supervisor)
            ->test(TransferView::class, ['transfer' => $request])
            ->set('cancelReason', 'Not needed')
            ->call('cancel')
            ->assertSee('Transfer cancelled');

        expect($request->fresh()->status)->toBe(TransferRequest::STATUS_CANCELLED)
            ->and($g->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE);
    });
});

/*
|--------------------------------------------------------------------------
| Dispatch note
|--------------------------------------------------------------------------
*/
describe('dispatch note', function () {
    it('renders the dispatch note for a dispatched transfer', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);
        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$g->id]);
        $request = app(TransferService::class)->approve($request, $supervisor);
        $request = app(TransferService::class)->dispatch($request, $supervisor);

        $response = $this->actingAs($supervisor)->get(route('transfers.dispatch-note', $request));
        $response->assertStatus(200);
        $response->assertSee('Dispatch Note');
        $response->assertSee($request->request_number);
        $response->assertSee($g->barcode);
    });

    it('is 403 for a user not involved in the transfer', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $b2 = Branch::where('code', 'B2')->first();
        $mainSup = supervisor($main);
        $b2Sup = supervisor($b2);
        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);
        $request = app(TransferService::class)->createRequest($mainSup, $main, $b1, [$g->id]);
        $request = app(TransferService::class)->approve($request, $mainSup);
        $request = app(TransferService::class)->dispatch($request, $mainSup);

        // B2 supervisor is not involved (M→B1, not B2).
        $response = $this->actingAs($b2Sup)->get(route('transfers.dispatch-note', $request));
        $response->assertForbidden();
    });
});

/*
|--------------------------------------------------------------------------
| Online supervisor
|--------------------------------------------------------------------------
*/
describe('online supervisor', function () {
    it('can create a request FROM the online channel (own branch scope)', function () {
        $main = Branch::where('code', 'M')->first();
        $online = Branch::where('code', 'ONLINE')->first();
        $onlineSup = onlineSupervisor();
        // The online supervisor needs transfer.request.create to move stock
        // out of the online channel. Grant it for this test (the
        // RolePermissionSeeder will be updated when the online orders module
        // lands in Phase 4).
        $onlineSup->givePermissionTo('transfer.request.create');

        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($online, $product);

        Livewire::actingAs($onlineSup)
            ->test(TransferCreate::class)
            ->set('fromBranchId', $online->id)
            ->set('toBranchId', $main->id)
            ->call('submitLines', [
                ['product_id' => $product->id, 'product_size_id' => null, 'qty' => 1],
            ])
            ->assertHasNoErrors();

        expect(TransferRequest::count())->toBe(1);
        expect($g->fresh()->current_status)->toBe(Garment::STATUS_IN_TRANSIT);
    });

    it('cannot request a transfer sourcing stock from another branch (branch scope, Session 3.11)', function () {
        $main = Branch::where('code', 'M')->first();
        $online = Branch::where('code', 'ONLINE')->first();
        $onlineSup = onlineSupervisor();
        $onlineSup->givePermissionTo('transfer.request.create');

        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);

        Livewire::actingAs($onlineSup)
            ->test(TransferCreate::class)
            ->set('fromBranchId', $main->id)
            ->set('toBranchId', $online->id)
            ->call('submitLines', [
                ['product_id' => $product->id, 'product_size_id' => null, 'qty' => 1],
            ])
            ->assertHasErrors(['branches']);

        expect(TransferRequest::count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Navigation + sensitive data
|--------------------------------------------------------------------------
*/
describe('navigation + sensitive data', function () {
    it('shows the Transfers nav link to a supervisor', function () {
        $branch = Branch::where('code', 'M')->first();
        $supervisor = supervisor($branch);
        $response = $this->actingAs($supervisor)->get(route('dashboard'));
        $response->assertStatus(200);
        $response->assertSee('Transfers');
    });

    it('does not show the Transfers nav link to a salesperson', function () {
        $branch = Branch::where('code', 'B1')->first();
        $salesperson = salesperson($branch);
        $response = $this->actingAs($salesperson)->get(route('dashboard'));
        $response->assertStatus(200);
        $response->assertDontSee('>Transfers<');
    });

    it('does not expose purchase_cost in the transfer view', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $supervisor = supervisor($main);
        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);
        $g->update(['purchase_cost' => 250.00]);
        $request = app(TransferService::class)->createRequest($supervisor, $main, $b1, [$g->id]);

        $html = $this->actingAs($supervisor)->get(route('transfers.show', $request))->getContent();
        expect($html)->not->toContain('250.00')
            ->and($html)->not->toContain('purchase_cost');
    });
});
