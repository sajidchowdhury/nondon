<?php

/*
|--------------------------------------------------------------------------
| InventoryMovement state-machine validation — Session 3.12.9
|--------------------------------------------------------------------------
|
| InventoryMovementService::record() is the single write path for all stock
| changes. Before 3.12.9 it accepted ANY movement on ANY garment state —
| e.g. a sale could be recorded on a reserved garment, or a receive on an
| available one, silently corrupting the ledger/projection consistency.
|
| These tests pin the ALLOWED_FROM_STATUSES map for every movement type
| governed by an implemented workflow (goods receipt, sale, reservation,
| release, dispatch, receive, missing report — the latter widened to
| [available, clearance] in Phase 5 Session 5.2, to returned_to_supplier
| in Session 5.3 (the supplier-rejection loop's re-entry), and to
| [in_transit, available, clearance, frozen] in Session 7.1 — the
| stock-control widening, docs/25 §3.7 decision 11; damage report,
| inspection_start/inspection_complete/return_to_supplier/clearance_mark/
| disposal joined the map in Session 5.3 — their transition coverage lives
| in tests/Feature/Damage/DispositionTest.php; the four stock-control
| types joined in Session 7.1 — their FULL transition battery lives in
| tests/Feature/StockCount/MovementRegistryTest.php) and verify:
|   1. Illegal transitions are rejected BEFORE anything is written —
|      no movement row, no garment change, no projection change, no audit.
|   2. The legal real-workflow paths still pass (positive controls).
|   3. Types not yet governed by a workflow (after 7.1 exactly ONE:
|      sale_offline — Phase 8) remain unrestricted, so this validation
|      never blocks future phases.
|   4. Session R2 (docs/16): types that are not even KNOWN (outside
|      InventoryMovement::TYPES) are rejected outright — an unknown type
|      never silently writes a meaningless ledger row + no-op projection
|      update.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Organization\Models\Branch;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
});

function movementGarment(string $status = Garment::STATUS_AVAILABLE): Garment
{
    // The movement service stamps performed_by from the authenticated user
    // (NOT NULL column) — authenticate a plain operator for direct calls.
    if (! auth()->check()) {
        auth()->login(User::factory()->create());
    }

    $garment = Garment::factory()->available()->create();

    if ($status !== Garment::STATUS_AVAILABLE) {
        $garment->update(['current_status' => $status]);
        GarmentCurrentStock::where('garment_id', $garment->id)->update(['current_status' => $status]);
    }

    return $garment->fresh();
}

describe('illegal transitions are rejected before any write', function () {
    $cases = [
        'sale on a reserved garment' => [InventoryMovement::TYPE_SALE, Garment::STATUS_RESERVED],
        'sale on an in_transit garment' => [InventoryMovement::TYPE_SALE, Garment::STATUS_IN_TRANSIT],
        'sale on a sold garment' => [InventoryMovement::TYPE_SALE, Garment::STATUS_SOLD],
        'reservation on an already reserved garment (double reservation)' => [InventoryMovement::TYPE_RESERVATION, Garment::STATUS_RESERVED],
        'reservation on a sold garment' => [InventoryMovement::TYPE_RESERVATION, Garment::STATUS_SOLD],
        'reservation release on an available garment' => [InventoryMovement::TYPE_RESERVATION_RELEASE, Garment::STATUS_AVAILABLE],
        'dispatch of an available garment (never reserved)' => [InventoryMovement::TYPE_TRANSFER_DISPATCH, Garment::STATUS_AVAILABLE],
        'dispatch of an in_transit garment (double dispatch)' => [InventoryMovement::TYPE_TRANSFER_DISPATCH, Garment::STATUS_IN_TRANSIT],
        'receive of an available garment (never dispatched)' => [InventoryMovement::TYPE_TRANSFER_RECEIVE, Garment::STATUS_AVAILABLE],
        'receive of a sold garment' => [InventoryMovement::TYPE_TRANSFER_RECEIVE, Garment::STATUS_SOLD],
        // NOTE (Session 7.1): 'missing report on an available garment' was
        // REMOVED from this illegal list — the governance was WIDENED to
        // include available (and clearance, frozen) for the stock-control
        // paths: the count's submission applies its reasoned missing lines
        // and the misplaced report files a garment from any sellable or
        // frozen state (docs/25 §3.7 decision 11; the transfer path keeps
        // its in_transit membership). The full widened battery — every
        // legal from-status proven, every illegal one refused with zero
        // side effects — lives in tests/Feature/StockCount/
        // MovementRegistryTest.php (the Phase 5 DamageReportTest
        // drift-guard precedent for superseded cases).
        'damage report on a sold garment' => [InventoryMovement::TYPE_DAMAGE_REPORT, Garment::STATUS_SOLD],
        'damage report on a reserved garment (it belongs to a transfer)' => [InventoryMovement::TYPE_DAMAGE_REPORT, Garment::STATUS_RESERVED],
        'damage report on an in_transit garment' => [InventoryMovement::TYPE_DAMAGE_REPORT, Garment::STATUS_IN_TRANSIT],
        'damage report on an under_inspection garment (already reported)' => [InventoryMovement::TYPE_DAMAGE_REPORT, Garment::STATUS_UNDER_INSPECTION],
        'damage report on a missing garment' => [InventoryMovement::TYPE_DAMAGE_REPORT, Garment::STATUS_MISSING],
        'damage report on a frozen garment (stock count holds it)' => [InventoryMovement::TYPE_DAMAGE_REPORT, Garment::STATUS_FROZEN],
        'damage report on a disposed garment' => [InventoryMovement::TYPE_DAMAGE_REPORT, Garment::STATUS_DISPOSED],
        // NOTE (Session 5.3): 'damage report on a returned_to_supplier
        // garment' was REMOVED from this illegal list — the governance was
        // widened to include returned_to_supplier for the supplier-rejection
        // loop (docs/19 §Session 5.3 deliverable 2); the transition's ONLY
        // sanctioned writer is DamageService::recordSupplierRejection, and
        // its transition tests live in DispositionTest.php. reportDamage
        // itself still rejects a returned_to_supplier garment (its
        // REPORTABLE_STATUSES are unchanged) — that rejection is pinned in
        // DamageReportTest.php.
        'damage report on an already damaged garment (the double report)' => [InventoryMovement::TYPE_DAMAGE_REPORT, Garment::STATUS_DAMAGED],
    ];

    foreach ($cases as $label => [$type, $status]) {
        it("rejects {$label}", function () use ($type, $status) {
            $garment = movementGarment($status);
            $service = app(InventoryMovementService::class);

            expect(fn () => $service->record($garment, $type))->toThrow(ValidationException::class);

            // Nothing was written: no movement row, garment unchanged,
            // projection unchanged, no inventory.movement audit row.
            expect(InventoryMovement::where('garment_id', $garment->id)
                ->where('movement_type', $type)->exists())->toBeFalse()
                ->and($garment->fresh()->current_status)->toBe($status)
                ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe($status)
                ->and(AuditLog::where('action', 'inventory.movement')
                    ->where('reference_type', 'garment')
                    ->where('reference_id', $garment->id)->exists())->toBeFalse();
        });
    }
});

describe('legal workflow paths still pass (positive controls)', function () {
    it('records goods_receipt on a newly created (available) garment', function () {
        $garment = movementGarment(Garment::STATUS_AVAILABLE);
        $branch = Branch::where('code', 'M')->first();

        $movement = app(InventoryMovementService::class)->record($garment, InventoryMovement::TYPE_GOODS_RECEIPT, [
            'to_branch_id' => $branch->id,
            'reference_type' => 'purchase',
            'reference_id' => 1,
        ]);

        expect($movement->to_status)->toBe(Garment::STATUS_AVAILABLE);
    });

    it('records a sale on a clearance garment (canBeSold includes clearance)', function () {
        $garment = movementGarment(Garment::STATUS_CLEARANCE);

        $movement = app(InventoryMovementService::class)->record($garment, InventoryMovement::TYPE_SALE);

        expect($movement->from_status)->toBe(Garment::STATUS_CLEARANCE)
            ->and($movement->to_status)->toBe(Garment::STATUS_SOLD);
    });

    it('records a damage report on a CLEARANCE garment — the Session 5.2 widening (available|clearance → damaged)', function () {
        $garment = movementGarment(Garment::STATUS_CLEARANCE);

        $movement = app(InventoryMovementService::class)->record($garment, InventoryMovement::TYPE_DAMAGE_REPORT, [
            'reference_type' => 'damage_report',
            'reference_id' => 1,
        ]);

        expect($movement->from_status)->toBe(Garment::STATUS_CLEARANCE)
            ->and($movement->to_status)->toBe(Garment::STATUS_DAMAGED)
            ->and($movement->reference_type)->toBe('damage_report')
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED);
    });

    it('records a damage report on an available garment (the original rule)', function () {
        $garment = movementGarment(Garment::STATUS_AVAILABLE);

        $movement = app(InventoryMovementService::class)->record($garment, InventoryMovement::TYPE_DAMAGE_REPORT);

        expect($movement->from_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($movement->to_status)->toBe(Garment::STATUS_DAMAGED);
    });

    it('walks the full legal transfer lifecycle: reserve → release → reserve → dispatch → receive', function () {
        $service = app(InventoryMovementService::class);
        $garment = movementGarment(Garment::STATUS_AVAILABLE);
        $b1 = Branch::where('code', 'B1')->first();

        $service->record($garment, InventoryMovement::TYPE_RESERVATION, ['reference_type' => 'transfer_request', 'reference_id' => 1]);
        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_RESERVED);

        $service->record($garment, InventoryMovement::TYPE_RESERVATION_RELEASE);
        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE);

        $service->record($garment, InventoryMovement::TYPE_RESERVATION, ['reference_type' => 'transfer_request', 'reference_id' => 2]);
        $service->record($garment, InventoryMovement::TYPE_TRANSFER_DISPATCH, ['to_branch_id' => $b1->id]);
        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_IN_TRANSIT);

        $service->record($garment, InventoryMovement::TYPE_TRANSFER_RECEIVE, ['to_branch_id' => $b1->id]);
        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($garment->fresh()->current_branch_id)->toBe($b1->id);
    });
});

describe('the stock-control types are now GOVERNED (Session 7.1 — docs/25 §3.7 decision 11)', function () {
    // REPLACEMENT TEST (docs/25 rule 7): the pre-7.1 test "allows
    // stock_adjustment from any status (Phase 7 will govern it)" recorded a
    // stock_adjustment on a SOLD garment — sold is NOT a legal from-status
    // anymore ([available, clearance, missing, damaged]), so that test's
    // behavior is superseded. Its replacement is the FULL transition
    // battery in tests/Feature/StockCount/MovementRegistryTest.php (every
    // legal from-status proven, every illegal one refused with zero side
    // effects); this file keeps the positive control at the phase boundary.
    it('records stock_adjustment on an AVAILABLE garment (the legal admin-correction surface — the battery lives in MovementRegistryTest)', function () {
        $garment = movementGarment(Garment::STATUS_AVAILABLE);

        $movement = app(InventoryMovementService::class)->record($garment, InventoryMovement::TYPE_STOCK_ADJUSTMENT, [
            'to_status' => Garment::STATUS_CLEARANCE,
        ]);

        expect($movement->from_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and($movement->to_status)->toBe(Garment::STATUS_CLEARANCE);
    });

    it('still allows recovery of a missing garment (the WF-20 path — legal since the map gained recovery => [missing])', function () {
        $garment = movementGarment(Garment::STATUS_MISSING);

        $movement = app(InventoryMovementService::class)->record($garment, InventoryMovement::TYPE_RECOVERY);

        expect($movement->to_status)->toBe(Garment::STATUS_AVAILABLE);
    });

    it('refuses the pre-7.1 ungoverned shape — a stock_adjustment on a SOLD garment is now illegal (the superseded test\'s negative)', function () {
        $garment = movementGarment(Garment::STATUS_SOLD);
        $service = app(InventoryMovementService::class);

        expect(fn () => $service->record($garment, InventoryMovement::TYPE_STOCK_ADJUSTMENT, [
            'to_status' => Garment::STATUS_AVAILABLE,
        ]))->toThrow(ValidationException::class);

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_SOLD);
    });
});

describe('unknown movement types are rejected outright (Session R2 — docs/16)', function () {
    it('rejects a movement type outside InventoryMovement::TYPES with zero writes', function () {
        $garment = movementGarment(Garment::STATUS_AVAILABLE);
        $service = app(InventoryMovementService::class);

        // An unknown type is a programmer error (typo / arbitrary string),
        // not a business-rule violation — hence InvalidArgumentException,
        // thrown BEFORE any write is attempted.
        expect(fn () => $service->record($garment, 'totally_unknown_type'))
            ->toThrow(InvalidArgumentException::class);

        // Nothing was written: no ledger row, garment unchanged,
        // projection unchanged, no audit entry.
        expect(InventoryMovement::where('garment_id', $garment->id)
            ->where('movement_type', 'totally_unknown_type')->exists())->toBeFalse()
            ->and(InventoryMovement::where('garment_id', $garment->id)->exists())->toBeFalse()
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and(AuditLog::where('action', 'inventory.movement')
                ->where('reference_type', 'garment')
                ->where('reference_id', $garment->id)->exists())->toBeFalse();
    });

    it('names the offending type and the valid types in the message', function () {
        $garment = movementGarment(Garment::STATUS_AVAILABLE);

        try {
            app(InventoryMovementService::class)->record($garment, 'sael');
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            expect($e->getMessage())->toContain('sael')
                ->and($e->getMessage())->toContain(InventoryMovement::TYPE_SALE);
        }
    });

    it('rejects an unknown type even when the state machine would have allowed the operation', function () {
        // A typo of a legal type must not be rescued by the state machine —
        // the known-type guard runs FIRST and is authoritative.
        $garment = movementGarment(Garment::STATUS_RESERVED);

        expect(fn () => app(InventoryMovementService::class)
            ->record($garment, 'reservation_typo'))
            ->toThrow(InvalidArgumentException::class);

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_RESERVED);
    });
});

describe('known-but-ungoverned types still pass the known-type guard (extension point preserved)', function () {
    // Derived from the REAL state-machine map via reflection, so this test
    // self-maintains: when a phase registers a type in ALLOWED_FROM_STATUSES
    // it automatically leaves this list, and the state machine's own test
    // coverage takes over. After Session 7.1 the list is exactly
    // [sale_offline] — Phase 8's extension point.
    $ungoverned = (function () {
        $map = (new ReflectionClass(InventoryMovementService::class))
            ->getConstant('ALLOWED_FROM_STATUSES');

        return array_values(array_diff(InventoryMovement::TYPES, array_keys($map)));
    })();

    it('has ungoverned types to protect (the extension point is real — after 7.1 exactly sale_offline remains)', function () use ($ungoverned) {
        expect(count($ungoverned))->toBeGreaterThan(0)
            ->and($ungoverned)->toContain(InventoryMovement::TYPE_SALE_OFFLINE);
    });

    foreach ($ungoverned as $type) {
        it("executes {$type} without a known-type rejection", function () use ($type) {
            $garment = movementGarment(Garment::STATUS_AVAILABLE);

            // No exception: the type is KNOWN, just not yet governed by a
            // workflow. The movement row is recorded (determineToStatus maps
            // each type's effect; ungoverned-but-known types are forward
            // declarations for Phases 5–8).
            $movement = app(InventoryMovementService::class)->record($garment, $type);

            expect(InventoryMovement::where('garment_id', $garment->id)
                ->where('movement_type', $type)->exists())->toBeTrue()
                ->and($movement->movement_type)->toBe($type);
        });
    }
});

describe('rejection message is actionable', function () {
    it('names the garment, the attempted type and the allowed statuses', function () {
        $garment = movementGarment(Garment::STATUS_RESERVED);
        $service = app(InventoryMovementService::class);

        try {
            $service->record($garment, InventoryMovement::TYPE_SALE);
            $this->fail('Expected ValidationException');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain($garment->barcode)
                ->and($message)->toContain('sale')
                ->and($message)->toContain('reserved');
        }
    });
});
