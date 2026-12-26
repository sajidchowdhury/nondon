<?php

/*
|--------------------------------------------------------------------------
| Session 7.1 — the audit-category mapping extension + the event surface
|--------------------------------------------------------------------------
|
| Acceptance criterion (docs/25 §Session 7.1): "Audit categories proven;
| events declared" (rule 9 / §3.7 decision 14).
|
| Session 7.1's execution note (the AuditService prefix map): `stock_count`
| is the PHASE 1 PRESET audit category — the count verbs land there; the
| adjustment verbs (stock.adjustment.*) share it (the adjustment IS the
| count's decision document — decision 5); the disposition verbs
| (transfer.discrepancy.*) ride the EXISTING transfers category and MUST
| sit before the generic 'transfer.' prefix in the map (the
| 'supplier.payment.' insertion-order precedent, proven here the same way
| 6.1 proved it). The garment.* prefixes were pre-carried since Phase 1 —
| asserted so the fact is pinned, not assumed.
|
| The mapping is exercised through the REAL AuditService->log() path (the
| CashAuditMappingTest pattern). The nine events (decision 14) are
| DECLARED in 7.1 — their classes, payload contracts (primitive readonly
| properties) and the Dispatchable surface are proven by reflection; the
| flows (7.2-7.6) dispatch them.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Identity\Models\User;
use App\Modules\StockCount\Events\GarmentRecovered;
use App\Modules\StockCount\Events\GarmentReportedMisplaced;
use App\Modules\StockCount\Events\GarmentReportedMissing;
use App\Modules\StockCount\Events\StockAdjustmentDecided;
use App\Modules\StockCount\Events\StockCountCompleted;
use App\Modules\StockCount\Events\StockCountDecided;
use App\Modules\StockCount\Events\StockCountInitiated;
use App\Modules\StockCount\Events\StockCountSubmitted;
use App\Modules\StockCount\Events\TransferDiscrepancyResolved;
use Database\Seeders\BranchSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Events\Dispatchable;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);

    $this->actor = User::factory()->create();
    $this->service = app(AuditService::class);
});

describe('the Session 7.1 audit-category map (docs/25 rule 9)', function () {
    it('maps the count verbs to the PHASE 1 PRESET stock_count category', function () {
        foreach (['stock_count.initiate', 'stock_count.count', 'stock_count.complete', 'stock_count.submit', 'stock_count.approve', 'stock_count.reject'] as $action) {
            $log = $this->actingAs($this->actor)->service->log($action);

            expect($log->category)->toBe('stock_count', "{$action} → stock_count");
        }
    });

    it('maps the adjustment verbs to the stock_count category (the adjustment IS the count\'s decision document — decision 5)', function () {
        foreach (['stock.adjustment.approve', 'stock.adjustment.reject'] as $action) {
            $log = $this->actingAs($this->actor)->service->log($action);

            expect($log->category)->toBe('stock_count', "{$action} → stock_count");
        }
    });

    it('maps the disposition verbs to the transfers category — BEFORE the generic transfer. prefix', function () {
        foreach (['transfer.discrepancy.investigate', 'transfer.discrepancy.resolve'] as $action) {
            $log = $this->actingAs($this->actor)->service->log($action);

            expect($log->category)->toBe('transfers', "{$action} → transfers");
        }
    });

    it('keeps the generic transfer. prefix working (the Phase 3 verbs unchanged)', function () {
        $log = $this->actingAs($this->actor)->service->log('transfer.request.create');

        expect($log->category)->toBe('transfers');
    });

    it('keeps the garment verbs in the inventory category (pre-carried since Phase 1 — pinned, not assumed)', function () {
        foreach (['garment.missing', 'garment.recover', 'garment.misplaced'] as $action) {
            $log = $this->actingAs($this->actor)->service->log($action);

            expect($log->category)->toBe('inventory', "{$action} → inventory");
        }
    });
});

describe('the nine events DECLARED (docs/25 §3.7 decision 14 — primitive payloads, dispatch-after-commit)', function () {
    it('declares all nine event classes with the ADR-021 primitive payload contract', function () {
        $events = [
            StockCountInitiated::class => ['countId', 'branchId', 'scopeType', 'freezeType', 'initiatedBy'],
            StockCountCompleted::class => ['countId', 'branchId', 'expectedCount', 'physicalCount', 'discrepancyCount'],
            StockCountSubmitted::class => ['countId', 'branchId', 'submittedBy', 'discrepancyCount'],
            StockCountDecided::class => ['countId', 'approved', 'decidedBy'],
            StockAdjustmentDecided::class => ['adjustmentId', 'garmentId', 'adjustmentType', 'approved', 'decidedBy'],
            GarmentReportedMissing::class => ['garmentId', 'branchId', 'reportedBy', 'stockCountId'],
            GarmentRecovered::class => ['garmentId', 'adjustmentId', 'recoveredToBranchId', 'recoveredBy'],
            GarmentReportedMisplaced::class => ['garmentId', 'recordedBranchId', 'foundBranchId', 'reportedBy'],
            TransferDiscrepancyResolved::class => ['discrepancyId', 'transferRequestId', 'resolvedBy', 'decision'],
        ];

        foreach ($events as $event => $props) {
            $ref = new ReflectionClass($event);

            expect(in_array(Dispatchable::class, class_uses($event), true))
                ->toBeTrue("{$event} is Dispatchable");

            $names = array_map(fn ($p) => $p->getName(), $ref->getConstructor()->getParameters());
            expect($names)->toBe($props, "{$event} payload contract");

            foreach ($ref->getConstructor()->getParameters() as $param) {
                expect($param->isPromoted())->toBeTrue("{$event}::\${$param->getName()} is a promoted (readonly payload) property");
            }
        }
    });

    it('carries ids and primitives only — no model parameters on any event payload', function () {
        $events = [
            StockCountInitiated::class, StockCountCompleted::class, StockCountSubmitted::class,
            StockCountDecided::class, StockAdjustmentDecided::class, GarmentReportedMissing::class,
            GarmentRecovered::class, GarmentReportedMisplaced::class, TransferDiscrepancyResolved::class,
        ];

        foreach ($events as $event) {
            foreach ((new ReflectionClass($event))->getConstructor()->getParameters() as $param) {
                $type = (string) $param->getType();
                expect($type)->not->toContain('Model', "{$event}::\${$param->getName()} must be a primitive");
            }
        }
    });

    it('leaves no audit rows merely by the declarations existing (nothing dispatches in 7.1 — no flow yet)', function () {
        expect(AuditLog::where('action', 'like', 'stock_count.%')->count())->toBe(0)
            ->and(AuditLog::where('action', 'like', 'stock.adjustment%')->count())->toBe(0)
            ->and(AuditLog::where('action', 'like', 'transfer.discrepancy%')->count())->toBe(0);
    });
});
