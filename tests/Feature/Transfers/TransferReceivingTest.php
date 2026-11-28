<?php

use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\MovementHistoryService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Transfers\Http\Livewire\Transfers\TransferReceive;
use App\Modules\Transfers\Models\TransferDiscrepancy;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->seed(PaymentMethodsSeeder::class);
});

/**
 * Helper: create a fully-dispatched transfer (M → B1) with N garments.
 */
function dispatchedTransfer(int $garmentCount): array
{
    $main = Branch::where('code', 'M')->first();
    $b1 = Branch::where('code', 'B1')->first();
    $mainSup = supervisor($main);
    $b1Sup = supervisor($b1);

    [$product] = productWithPrice(1000, 500);
    $garments = [];
    for ($i = 0; $i < $garmentCount; $i++) {
        $garments[] = availableGarmentAtBranch($main, $product);
    }

    $service = app(TransferService::class);
    $request = $service->createRequest($mainSup, $main, $b1, collect($garments)->pluck('id')->all());
    $request = $service->approve($request, $mainSup);
    $request = $service->dispatch($request, $mainSup);

    return [$request, $garments, $mainSup, $b1Sup, $main, $b1];
}

/*
|--------------------------------------------------------------------------
| Receiving form — authorization + access
|--------------------------------------------------------------------------
*/
describe('receiving form — access', function () {
    it('loads for the destination supervisor on a dispatched transfer', function () {
        [$request, , , $b1Sup] = dispatchedTransfer(1);

        $response = $this->actingAs($b1Sup)->get(route('transfers.receive', $request));
        $response->assertStatus(200);
        $response->assertSee('Receive Transfer');
    });

    it('is 403 for the source supervisor (wrong branch)', function () {
        [$request, , $mainSup] = dispatchedTransfer(1);

        $response = $this->actingAs($mainSup)->get(route('transfers.receive', $request));
        $response->assertForbidden();
    });

    it('is 403 for a salesperson', function () {
        [$request, , , , , $b1] = dispatchedTransfer(1);
        $salesperson = salesperson($b1);

        $response = $this->actingAs($salesperson)->get(route('transfers.receive', $request));
        $response->assertForbidden();
    });

    it('refuses a non-dispatched transfer — mount error surfaces, service re-validates, nothing mutated', function () {
        $main = Branch::where('code', 'M')->first();
        $b1 = Branch::where('code', 'B1')->first();
        $mainSup = supervisor($main);
        $b1Sup = supervisor($b1);
        [$product] = productWithPrice(1000, 500);
        $g = availableGarmentAtBranch($main, $product);
        $request = app(TransferService::class)->createRequest($mainSup, $main, $b1, [$g->id]);

        // Transfer is PENDING, not dispatched. TransferReceive::mount()
        // throws a ValidationException (WF-7: only dispatched transfers may
        // be received) — Livewire catches it during mount and lands it in
        // the error bag. (This replaced the Session 3.8 try/catch(Exception)
        // shape, which swallowed PHPUnit's own fail() and passed even with
        // the guard removed.)
        $component = Livewire::actingAs($b1Sup)
            ->test(TransferReceive::class, ['transfer' => $request]);

        $component->assertHasErrors();

        // Even force-feeding received garment ids, confirmReceipt cannot
        // receive a pending transfer: TransferService::receive() re-locks
        // the request row and re-validates the status inside the
        // transaction, then the component surfaces the same refusal.
        $component
            ->set('receivedGarmentIds', [$g->id])
            ->set('discrepancyReason', 'no discrepancy expected')
            ->call('confirmReceipt');

        expect($component->get('scanError'))->toContain('Only dispatched');

        // The refused attempts must not mutate anything.
        expect($request->fresh()->status)->toBe(TransferRequest::STATUS_PENDING);
        expect($g->fresh()->current_status)->toBe(Garment::STATUS_RESERVED);
        expect(InventoryMovement::where('garment_id', $g->id)
            ->where('movement_type', InventoryMovement::TYPE_TRANSFER_RECEIVE)
            ->exists())->toBeFalse();
    });
});

/*
|--------------------------------------------------------------------------
| Scan mode
|--------------------------------------------------------------------------
*/
describe('scan mode', function () {
    it('scanning a garment barcode marks it received', function () {
        [$request, $garments, , $b1Sup] = dispatchedTransfer(1);

        $component = Livewire::actingAs($b1Sup)
            ->test(TransferReceive::class, ['transfer' => $request])
            ->set('scanInput', $garments[0]->barcode)
            ->call('scanBarcode');

        expect($component->get('receivedGarmentIds'))->toContain($garments[0]->id);
    });

    it('scanning an unknown barcode shows an error and does not add', function () {
        [$request, , , $b1Sup] = dispatchedTransfer(1);

        $component = Livewire::actingAs($b1Sup)
            ->test(TransferReceive::class, ['transfer' => $request])
            ->set('scanInput', 'NND-99-99999')
            ->call('scanBarcode')
            ->assertSee('Garment not found');

        expect($component->get('receivedGarmentIds'))->toBeEmpty();
    });

    it('scanning a garment not in the transfer adds it as excess', function () {
        [$request, $garments, , $b1Sup] = dispatchedTransfer(1);
        [$product] = productWithPrice(1000, 500);
        $extra = availableGarmentAtBranch(Branch::where('code', 'M')->first(), $product);

        $component = Livewire::actingAs($b1Sup)
            ->test(TransferReceive::class, ['transfer' => $request])
            ->set('scanInput', $extra->barcode)
            ->call('scanBarcode')
            ->assertSee('excess');

        expect($component->get('receivedGarmentIds'))->toContain($extra->id);
    });

    it('confirming a full receipt (all received) completes the transfer', function () {
        [$request, $garments, , $b1Sup] = dispatchedTransfer(2);

        Livewire::actingAs($b1Sup)
            ->test(TransferReceive::class, ['transfer' => $request])
            ->set('scanInput', $garments[0]->barcode)
            ->call('scanBarcode')
            ->set('scanInput', $garments[1]->barcode)
            ->call('scanBarcode')
            ->call('confirmReceipt');

        $request = $request->fresh();
        expect($request->status)->toBe(TransferRequest::STATUS_RECEIVED)
            ->and($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($garments[0]->fresh()->current_branch_id)->toBe($request->to_branch_id)
            ->and($garments[1]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($garments[1]->fresh()->current_branch_id)->toBe($request->to_branch_id);
    });
});

/*
|--------------------------------------------------------------------------
| Quantity mode
|--------------------------------------------------------------------------
*/
describe('quantity mode', function () {
    it('entering N received marks N garments received and the rest missing', function () {
        [$request, $garments, , $b1Sup] = dispatchedTransfer(3);
        $product = $garments[0]->product;
        $size = $garments[0]->productSize?->size_label ?? 'no-size';
        $key = $product->name.' / '.$size;

        $component = Livewire::actingAs($b1Sup)
            ->test(TransferReceive::class, ['transfer' => $request])
            ->set('mode', 'quantity')
            ->set("quantityInputs.{$key}", 2)
            ->call('applyQuantities');

        $received = $component->get('receivedGarmentIds');
        expect(count($received))->toBe(2);

        // Confirm with a discrepancy reason (1 missing).
        $component->set('discrepancyReason', '1 garment missing')
            ->call('confirmReceipt');

        $request = $request->fresh();
        expect($request->status)->toBe(TransferRequest::STATUS_DISCREPANCY);

        // The 3rd garment is missing.
        $allReceived = collect($received)->all();
        $missingGarment = collect($garments)->firstWhere('id', '!=', $allReceived[0]);
        $missingGarment = collect($garments)->filter(fn ($g) => ! in_array($g->id, $allReceived))->first();
        expect($missingGarment->fresh()->current_status)->toBe(Garment::STATUS_MISSING);
    });
});

/*
|--------------------------------------------------------------------------
| Shortage handling — missing garments never silently received
|--------------------------------------------------------------------------
*/
describe('shortage handling', function () {
    it('marks missing garments as missing (not received); discrepancy recorded', function () {
        [$request, $garments, , $b1Sup] = dispatchedTransfer(4);

        // Receive only 3 of 4 (1 missing).
        Livewire::actingAs($b1Sup)
            ->test(TransferReceive::class, ['transfer' => $request])
            ->set('scanInput', $garments[0]->barcode)
            ->call('scanBarcode')
            ->set('scanInput', $garments[1]->barcode)
            ->call('scanBarcode')
            ->set('scanInput', $garments[2]->barcode)
            ->call('scanBarcode')
            ->set('discrepancyReason', '1 garment missing')
            ->call('confirmReceipt');

        $request = $request->fresh();
        expect($request->status)->toBe(TransferRequest::STATUS_DISCREPANCY);

        // The 4th garment (missing) is flagged missing, NOT received.
        expect($garments[3]->fresh()->current_status)->toBe(Garment::STATUS_MISSING);

        // No transfer_receive movement for the missing garment.
        $receiveMovement = InventoryMovement::where('garment_id', $garments[3]->id)
            ->where('movement_type', InventoryMovement::TYPE_TRANSFER_RECEIVE)->first();
        expect($receiveMovement)->toBeNull();

        // A missing_report movement for the missing garment.
        $missingMovement = InventoryMovement::where('garment_id', $garments[3]->id)
            ->where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)->first();
        expect($missingMovement)->not->toBeNull();

        // Discrepancy row with missing_garment_ids.
        $discrepancy = TransferDiscrepancy::where('transfer_request_id', $request->id)->first();
        expect($discrepancy)->not->toBeNull()
            ->and($discrepancy->discrepancy_type)->toBe(TransferDiscrepancy::TYPE_SHORTAGE)
            ->and($discrepancy->missing_garment_ids)->toBe([$garments[3]->id]);
    });

    it('requires a discrepancy reason when there are missing garments', function () {
        [$request, $garments, , $b1Sup] = dispatchedTransfer(2);

        // Receive only 1 (1 missing) but no reason.
        $component = Livewire::actingAs($b1Sup)
            ->test(TransferReceive::class, ['transfer' => $request])
            ->set('scanInput', $garments[0]->barcode)
            ->call('scanBarcode')
            ->set('discrepancyReason', '')
            ->call('confirmReceipt')
            ->assertSee('discrepancy reason is required');

        // Transfer not received yet.
        expect($request->fresh()->status)->toBe(TransferRequest::STATUS_DISPATCHED);
    });
});

/*
|--------------------------------------------------------------------------
| Excess handling
|--------------------------------------------------------------------------
*/
describe('excess handling', function () {
    it('flags excess garments as a discrepancy', function () {
        [$request, $garments, , $b1Sup] = dispatchedTransfer(1);
        [$product] = productWithPrice(1000, 500);
        $extra = availableGarmentAtBranch(Branch::where('code', 'M')->first(), $product);

        Livewire::actingAs($b1Sup)
            ->test(TransferReceive::class, ['transfer' => $request])
            ->set('scanInput', $garments[0]->barcode)
            ->call('scanBarcode')
            ->set('scanInput', $extra->barcode)
            ->call('scanBarcode')
            ->set('discrepancyReason', '1 excess garment')
            ->call('confirmReceipt');

        $request = $request->fresh();
        $discrepancy = TransferDiscrepancy::where('transfer_request_id', $request->id)->first();
        expect($discrepancy)->not->toBeNull()
            ->and($discrepancy->discrepancy_type)->toBe(TransferDiscrepancy::TYPE_EXCESS)
            ->and($discrepancy->excess_garment_ids)->toBe([$extra->id]);
    });
});

/*
|--------------------------------------------------------------------------
| Discrepancy rows are 'open'
|--------------------------------------------------------------------------
*/
describe('discrepancy status', function () {
    it('creates discrepancy rows with status open (resolution deferred to Phase 7)', function () {
        [$request, $garments, , $b1Sup] = dispatchedTransfer(2);

        Livewire::actingAs($b1Sup)
            ->test(TransferReceive::class, ['transfer' => $request])
            ->set('scanInput', $garments[0]->barcode)
            ->call('scanBarcode')
            ->set('discrepancyReason', '1 missing')
            ->call('confirmReceipt');

        $discrepancy = TransferDiscrepancy::first();
        expect($discrepancy->status)->toBe(TransferDiscrepancy::STATUS_OPEN);
    });
});

/*
|--------------------------------------------------------------------------
| Transfer history — movement descriptions
|--------------------------------------------------------------------------
*/
describe('transfer history', function () {
    it('movement history correctly describes transfer movements for a transferred garment', function () {
        [$request, $garments, , $b1Sup] = dispatchedTransfer(1);

        // Receive the garment so we have the full lifecycle.
        app(TransferService::class)->receive($request, $b1Sup, [$garments[0]->id]);

        $history = app(MovementHistoryService::class)->getGarmentHistory($garments[0]->fresh());
        $descriptions = $history->pluck('description')->all();

        // The history should include the reservation, dispatch, and receive
        // descriptions (MovementHistoryService already has these in Phase 1).
        $joined = implode(' | ', $descriptions);
        expect($joined)->toContain('Reserved')
            ->and($joined)->toContain('Dispatched')
            ->and($joined)->toContain('Received');
    });
});

/*
|--------------------------------------------------------------------------
| Session 3.12.4 — receiving status outcomes, exact serial-order
| selection, and the unambiguous mixed shortage+excess representation
|--------------------------------------------------------------------------
*/
describe('receiving status outcomes (3.12.4)', function () {
    it('excess-only receiving produces partially_received, one excess discrepancy row, and moves only the dispatched garments', function () {
        [$request, $garments, , $b1Sup] = dispatchedTransfer(2);
        [$product] = productWithPrice(1000, 500);
        $main = Branch::where('code', 'M')->first();
        $extra = availableGarmentAtBranch($main, $product);

        Livewire::actingAs($b1Sup)
            ->test(TransferReceive::class, ['transfer' => $request])
            ->set('scanInput', $garments[0]->barcode)->call('scanBarcode')
            ->set('scanInput', $garments[1]->barcode)->call('scanBarcode')
            ->set('scanInput', $extra->barcode)->call('scanBarcode')
            ->set('discrepancyReason', 'one extra garment scanned')
            ->call('confirmReceipt');

        $request = $request->fresh();

        // Excess-only (nothing missing) → partially_received, NOT discrepancy.
        expect($request->status)->toBe(TransferRequest::STATUS_PARTIALLY_RECEIVED)
            ->and(TransferDiscrepancy::where('transfer_request_id', $request->id)->count())->toBe(1)
            ->and(TransferDiscrepancy::where('transfer_request_id', $request->id)->first()->discrepancy_type)
            ->toBe(TransferDiscrepancy::TYPE_EXCESS)
            ->and(TransferDiscrepancy::where('transfer_request_id', $request->id)->first()->excess_garment_ids)
            ->toBe([$extra->id]);

        // Both dispatched garments ARE available at the destination branch.
        expect($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($garments[0]->fresh()->current_branch_id)->toBe($request->to_branch_id)
            ->and($garments[1]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($garments[1]->fresh()->current_branch_id)->toBe($request->to_branch_id);

        // The excess garment was never moved or re-flagged.
        expect($extra->fresh()->current_branch_id)->toBe($main->id)
            ->and($extra->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE);
    });
});

describe('quantity mode — exact serial-order selection (3.12.4)', function () {
    it('receives exactly the first N garments by fiscal serial and flags precisely the rest missing', function () {
        [$request, $garments, , $b1Sup] = dispatchedTransfer(4);

        // Pin controlled serials so id order ≠ serial order: the selection
        // must follow SERIALS, not creation order or item order.
        $serials = ['26-00004', '26-00002', '26-00001', '26-00003'];
        foreach ($garments as $i => $g) {
            $g->update(['fiscal_year_serial' => $serials[$i]]);
        }
        // Serial order: garments[2] (…00001) < garments[1] (…00002)
        //             < garments[3] (…00003) < garments[0] (…00004)

        $product = $garments[0]->product;
        $size = $garments[0]->productSize?->size_label ?? 'no-size';
        $key = $product->name.' / '.$size;

        $component = Livewire::actingAs($b1Sup)
            ->test(TransferReceive::class, ['transfer' => $request])
            ->set('mode', 'quantity')
            ->set("quantityInputs.{$key}", 2)
            ->call('applyQuantities');

        // Exactly the two lowest serials, in serial order.
        expect($component->get('receivedGarmentIds'))->toBe([$garments[2]->id, $garments[1]->id]);

        $component->set('discrepancyReason', 'two garments missing')
            ->call('confirmReceipt');

        $request = $request->fresh();

        // Received garments: available at the destination + transfer_receive.
        foreach ([$garments[2], $garments[1]] as $g) {
            expect($g->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
                ->and($g->fresh()->current_branch_id)->toBe($request->to_branch_id)
                ->and(InventoryMovement::where('garment_id', $g->id)
                    ->where('movement_type', InventoryMovement::TYPE_TRANSFER_RECEIVE)->exists())->toBeTrue();
        }

        // Missing garments: missing + missing_report, NEVER transfer_receive.
        // Branch note: dispatch already set current_branch_id to the
        // destination (in-transit tracking), and the missing report does not
        // relocate the garment — the last known position is the destination,
        // pending the Phase 7 investigation.
        foreach ([$garments[0], $garments[3]] as $g) {
            expect($g->fresh()->current_status)->toBe(Garment::STATUS_MISSING)
                ->and($g->fresh()->current_branch_id)->toBe($request->to_branch_id)
                ->and(InventoryMovement::where('garment_id', $g->id)
                    ->where('movement_type', InventoryMovement::TYPE_MISSING_REPORT)->exists())->toBeTrue()
                ->and(InventoryMovement::where('garment_id', $g->id)
                    ->where('movement_type', InventoryMovement::TYPE_TRANSFER_RECEIVE)->exists())->toBeFalse();
        }

        // The discrepancy row pins the exact missing ids in item order.
        $discrepancy = TransferDiscrepancy::where('transfer_request_id', $request->id)->first();
        expect($discrepancy->discrepancy_type)->toBe(TransferDiscrepancy::TYPE_SHORTAGE)
            ->and($discrepancy->missing_garment_ids)->toBe([$garments[0]->id, $garments[3]->id]);
    });
});

describe('mixed shortage + excess — unambiguous discrepancy representation (3.12.4)', function () {
    it('records two discrepancy rows — one shortage, one excess — with disjoint id arrays and the shared reason', function () {
        [$request, $garments, , $b1Sup] = dispatchedTransfer(3);
        [$product] = productWithPrice(1000, 500);
        $main = Branch::where('code', 'M')->first();
        $extra = availableGarmentAtBranch($main, $product);

        // Receive garments[0] only (1, 2 missing) + scan the extra (excess).
        Livewire::actingAs($b1Sup)
            ->test(TransferReceive::class, ['transfer' => $request])
            ->set('scanInput', $garments[0]->barcode)->call('scanBarcode')
            ->set('scanInput', $extra->barcode)->call('scanBarcode')
            ->set('discrepancyReason', 'shortage and excess in the same carton')
            ->call('confirmReceipt');

        $request = $request->fresh();

        // Shortage present → request status discrepancy (shortage outranks).
        expect($request->status)->toBe(TransferRequest::STATUS_DISCREPANCY);

        // TWO rows — one per type, each carrying only its own id array.
        $rows = TransferDiscrepancy::where('transfer_request_id', $request->id)->orderBy('id')->get();
        expect($rows->count())->toBe(2);

        $shortage = $rows->firstWhere('discrepancy_type', TransferDiscrepancy::TYPE_SHORTAGE);
        $excess = $rows->firstWhere('discrepancy_type', TransferDiscrepancy::TYPE_EXCESS);

        expect($shortage)->not->toBeNull()
            ->and($shortage->missing_garment_ids)->toBe([$garments[1]->id, $garments[2]->id])
            ->and($shortage->excess_garment_ids)->toBeNull()
            ->and($shortage->status)->toBe('open')
            ->and($shortage->reason)->toBe('shortage and excess in the same carton');

        expect($excess)->not->toBeNull()
            ->and($excess->excess_garment_ids)->toBe([$extra->id])
            ->and($excess->missing_garment_ids)->toBeNull()
            ->and($excess->status)->toBe('open')
            ->and($excess->reason)->toBe('shortage and excess in the same carton');

        // Stock quantities: exactly one garment received at destination,
        // two flagged missing, the excess garment untouched at the source.
        expect($garments[0]->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($garments[0]->fresh()->current_branch_id)->toBe($request->to_branch_id)
            ->and($garments[1]->fresh()->current_status)->toBe(Garment::STATUS_MISSING)
            ->and($garments[2]->fresh()->current_status)->toBe(Garment::STATUS_MISSING)
            ->and($extra->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($extra->fresh()->current_branch_id)->toBe($main->id);
    });
});
