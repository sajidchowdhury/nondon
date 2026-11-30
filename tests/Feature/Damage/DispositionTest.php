<?php

/*
|--------------------------------------------------------------------------
| Session 5.3 — DispositionTest: WF-12 steps 4-6 (inspection, dispositions,
| supplier returns & rejection)
|--------------------------------------------------------------------------
|
| The Main-Branch custody and the admin disposition machine:
|
|  - the FIVE Session 5.3 movement registrations + the damage_report
|    widening, each with full transition coverage: every allowed
|    from-status transitions with the ledger/garment/projection three-way
|    assert; EVERY other status rejected with zero rows; `disposal` on a
|    `disposed` garment double-rejected (terminality);
|  - startInspection() — Main Branch records custody (`damaged →
|    under_inspection` at Main, seated in the inspection area), report
|    `verified → inspected`; the inspector IS the custody taker
|    (damage.disposition admin-only + the Main-Branch-only context);
|  - decideDisposition() — the five outcomes (repair / return_to_supplier /
|    clearance / keep_damaged / dispose), each ONE transaction with its
|    governed movement; `is_clearance` written INSIDE
|    InventoryMovementService (the guard allow-list constraint — proven
|    UNCHANGED by a meta-test); the supplier-return FACT on the report;
|    keep_damaged's ZERO-movement audit-story designation; the
|    DamageDispositionDecided event only after commit; idempotency (a
|    decided report cannot be re-decided except through the rejection
|    loop);
|  - recordSupplierRejection() — the loop closes on the SAME report:
|    disposition = rejected_by_supplier, the widened damage_report movement
|    re-blocks the garment INTO the damaged holding location
|    (to_location_id assigned), the report re-dispositionable with the
|    first decision's audit retained (append-only);
|  - TERMINALITY of `disposed`: cannot be reported, inspected,
|    re-dispositioned, sold, or transferred — every path rejected with
|    named messages;
|  - the permission matrix (damage.disposition admin-only; supervisor/
|    online roles 403 at service AND HTTP level) and zero-side-effect
|    atomicity on every rejection and on a mid-transaction rollback.
|
*/

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\DamagedStock\Events\DamageDispositionDecided;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\DamagedStock\Services\DamageService;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\StockLocation;
use App\Modules\Sales\Exceptions\GarmentNotAvailableException;
use App\Modules\Sales\Services\SaleService;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\PaymentMethodsSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    // The POS round trips (repair → sellable again; clearance → sold as
    // clearance stock) run SaleService::complete to the payment step.
    $this->seed(PaymentMethodsSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->main = Branch::where('type', 'main')->first();
    $this->onlineBranch = Branch::where('is_online_channel', true)->first();

    $this->service = app(DamageService::class);
    $this->movements = app(InventoryMovementService::class);
});

/*
|--------------------------------------------------------------------------
| Helpers (file-local, dis-prefixed to avoid cross-file collisions)
|--------------------------------------------------------------------------
*/

/** Put a garment into an arbitrary status (the simulation convention —
 * factory + projection sync, the InventoryMovementValidationTest shape). */
function disGarmentInStatus(Branch $branch, string $status, ?Product $product = null): Garment
{
    $garment = availableGarmentAtBranch($branch, $product);

    if ($status !== Garment::STATUS_AVAILABLE) {
        $garment->update(['current_status' => $status]);
        GarmentCurrentStock::where('garment_id', $garment->id)->update(['current_status' => $status]);
    }

    return $garment->fresh();
}

/** The full 5.2 chain up to the routing fact: report → verify → route. */
function disRoutedReport(DamageService $service, Branch $branch, ?Garment $garment = null): array
{
    $garment ??= availableGarmentAtBranch($branch);
    $reporter = salesperson($branch);
    $report = $service->reportDamage($garment, $reporter, 'Damage fixture');

    $supervisor = supervisor($branch);
    $service->verifyDamage($report->fresh(), $supervisor, 'Physically confirmed');
    $service->routeToMain($report->fresh(), $supervisor);

    return [$report->fresh(), $garment->fresh()];
}

/** The 5.2 chain PLUS Main Branch custody (WF-12 step 4). */
function disInspectedReport(DamageService $service, Branch $branch, ?Garment $garment = null): array
{
    [$report, $garment] = disRoutedReport($service, $branch, $garment);
    $service->startInspection($report, adminUser());

    return [$report->fresh(), $garment->fresh()];
}

/** The branch's damaged-stock holding location (seeded by BranchSeeder). */
function disDamagedLocation(Branch $branch): StockLocation
{
    return StockLocation::where('branch_id', $branch->id)->where('code', 'DAMAGED')->firstOrFail();
}

/** The Main Branch inspection area (seeded by BranchSeeder). */
function disInspectionLocation(Branch $main): StockLocation
{
    return StockLocation::where('branch_id', $main->id)->where('code', 'INSPECTION')->firstOrFail();
}

/** A DISPOSED garment through the real flow (routed report + dispose) —
 * the terminality fixtures. Optionally rides a caller-provided garment
 * (e.g. one whose product carries an active price for POS paths). */
function disDisposedGarment(DamageService $service, Branch $branch, ?Garment $garment = null): array
{
    [$report, $garment] = disRoutedReport($service, $branch, $garment);
    $service->decideDisposition($report, adminUser(), DamageReport::DISPOSITION_DISPOSE, 'terminal fixture');

    return [$report->fresh(), $garment->fresh()];
}

/** Exactly one DMG serial was ever consumed for the damage-report flow in
 * this test (the rejection loop must never burn a second one). */
function disSerialBurnedOnce(): bool
{
    return DB::table('document_sequences')->where('doc_type', 'damage_report')->count() === 1;
}

/** The three-way assert on a damage-referenced movement trail: the ledger
 * row, the garment and the projection all agree, with the reference chain. */
function disExpectThreeWay(Garment $garment, string $type, string $fromStatus, string $toStatus, int $reportId, ?int $toBranchId = null, ?int $toLocationId = null): InventoryMovement
{
    $movement = InventoryMovement::where('garment_id', $garment->id)
        ->where('movement_type', $type)
        ->where('reference_type', 'damage_report')
        ->where('reference_id', $reportId)
        ->latest('id')->first();

    expect($movement)->not()->toBeNull("the {$type} movement is in the ledger")
        ->and($movement->from_status)->toBe($fromStatus)
        ->and($movement->to_status)->toBe($toStatus)
        ->and($movement->to_branch_id)->toBe($toBranchId ?? $garment->current_branch_id)
        ->and($garment->fresh()->current_status)->toBe($toStatus)
        ->and($garment->fresh()->current_branch_id)->toBe($toBranchId ?? $garment->current_branch_id)
        ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe($toStatus)
        ->and(GarmentCurrentStock::find($garment->id)->current_branch_id)->toBe($toBranchId ?? $garment->current_branch_id);

    if ($toLocationId !== null) {
        expect($movement->to_location_id)->toBe($toLocationId)
            ->and($garment->fresh()->current_location_id)->toBe($toLocationId)
            ->and(GarmentCurrentStock::find($garment->id)->current_location_id)->toBe($toLocationId);
    }

    return $movement;
}

/** Zero-side-effects assert on a rejected disposition/rejection: the report
 * row unchanged (the in-memory instance holds the pre-action state — the
 * transaction mutated only its own locked copy), no audit row of the given
 * action. */
function disExpectZeroSideEffects(DamageReport $report, string $auditAction): void
{
    $fresh = $report->fresh();

    expect($fresh->status)->toBe($report->status)
        ->and($fresh->disposition)->toBe($report->disposition)
        ->and($fresh->disposition_by)->toBe($report->disposition_by)
        ->and($fresh->disposition_notes)->toBe($report->disposition_notes)
        ->and(AuditLog::where('action', $auditAction)
            ->where('reference_type', 'damage_report')
            ->where('reference_id', $report->id)
            ->exists())->toBeFalse();
}

/*
|--------------------------------------------------------------------------
| Movement governance — the five Session 5.3 registrations (rule 11)
|--------------------------------------------------------------------------
*/

describe('movement governance — the Session 5.3 registrations with full transition coverage', function () {
    // [type => [allowed from-statuses => expected to-status]]
    $governance = [
        InventoryMovement::TYPE_INSPECTION_START => [
            Garment::STATUS_DAMAGED => Garment::STATUS_UNDER_INSPECTION,
        ],
        InventoryMovement::TYPE_INSPECTION_COMPLETE => [
            Garment::STATUS_UNDER_INSPECTION => Garment::STATUS_AVAILABLE,
        ],
        InventoryMovement::TYPE_RETURN_TO_SUPPLIER => [
            Garment::STATUS_DAMAGED => Garment::STATUS_RETURNED_TO_SUPPLIER,
            Garment::STATUS_UNDER_INSPECTION => Garment::STATUS_RETURNED_TO_SUPPLIER,
        ],
        InventoryMovement::TYPE_CLEARANCE_MARK => [
            Garment::STATUS_UNDER_INSPECTION => Garment::STATUS_CLEARANCE,
            Garment::STATUS_DAMAGED => Garment::STATUS_CLEARANCE,
        ],
        InventoryMovement::TYPE_DISPOSAL => [
            Garment::STATUS_DAMAGED => Garment::STATUS_DISPOSED,
            Garment::STATUS_UNDER_INSPECTION => Garment::STATUS_DISPOSED,
        ],
    ];

    foreach ($governance as $type => $allowed) {
        foreach ($allowed as $from => $to) {
            it("records {$type} from a {$from} garment — ledger + garment + projection three-way, reference chain intact", function () use ($type, $from, $to) {
                $this->actingAs(User::factory()->create());
                $garment = disGarmentInStatus($this->b1, $from);

                $movement = $this->movements->record($garment, $type, [
                    'reference_type' => 'damage_report',
                    'reference_id' => 4242,
                ]);

                expect($movement->from_status)->toBe($from)
                    ->and($movement->to_status)->toBe($to)
                    ->and($movement->reference_type)->toBe('damage_report')
                    ->and($movement->reference_id)->toBe(4242)
                    ->and($garment->fresh()->current_status)->toBe($to)
                    ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe($to);
            });
        }

        // Every OTHER status rejected with zero rows (the 3.12 shape).
        $rejected = array_values(array_diff(Garment::STATUSES, array_keys($allowed)));

        foreach ($rejected as $status) {
            it("rejects {$type} on a {$status} garment — the status named, zero rows written", function () use ($type, $status) {
                $this->actingAs(User::factory()->create());
                $garment = disGarmentInStatus($this->b1, $status);

                try {
                    $this->movements->record($garment, $type, [
                        'reference_type' => 'damage_report',
                        'reference_id' => 4242,
                    ]);
                    $this->fail("Expected ValidationException for {$type} on a {$status} garment");
                } catch (ValidationException $e) {
                    $message = collect($e->errors())->flatten()->first();
                    expect($message)->toContain($status);
                }

                expect(InventoryMovement::where('garment_id', $garment->id)
                    ->where('movement_type', $type)->exists())->toBeFalse()
                    ->and($garment->fresh()->current_status)->toBe($status)
                    ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe($status)
                    ->and(AuditLog::where('action', 'inventory.movement')
                        ->where('reference_type', 'garment')
                        ->where('reference_id', $garment->id)->exists())->toBeFalse();
            });
        }
    }

    it('records disposal on a DISPOSED garment — DOUBLE-REJECTED (the terminality test), zero rows', function () {
        $this->actingAs(User::factory()->create());
        $garment = disGarmentInStatus($this->b1, Garment::STATUS_DAMAGED);

        // First disposal: legal, terminal.
        $this->movements->record($garment, InventoryMovement::TYPE_DISPOSAL, ['reference_type' => 'damage_report', 'reference_id' => 1]);
        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_DISPOSED);

        $count = InventoryMovement::where('garment_id', $garment->id)->count();

        // The second disposal: rejected — `disposed` appears in NO from-status list.
        try {
            $this->movements->record($garment->fresh(), InventoryMovement::TYPE_DISPOSAL, ['reference_type' => 'damage_report', 'reference_id' => 1]);
            $this->fail('Expected ValidationException — disposal is terminal');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain(Garment::STATUS_DISPOSED);
        }

        expect(InventoryMovement::where('garment_id', $garment->id)->count())->toBe($count, 'zero rows from the rejected disposal')
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DISPOSED);
    });

    it('records the WIDENED damage_report from a returned_to_supplier garment — into the damaged holding location (to_location_id assigned)', function () {
        $this->actingAs(User::factory()->create());
        $garment = disGarmentInStatus($this->b1, Garment::STATUS_RETURNED_TO_SUPPLIER);
        $holding = disDamagedLocation($this->b1);

        $movement = $this->movements->record($garment, InventoryMovement::TYPE_DAMAGE_REPORT, [
            'reference_type' => 'damage_report',
            'reference_id' => 77,
            'to_location_id' => $holding->id,
        ]);

        expect($movement->from_status)->toBe(Garment::STATUS_RETURNED_TO_SUPPLIER)
            ->and($movement->to_status)->toBe(Garment::STATUS_DAMAGED)
            ->and($movement->to_location_id)->toBe($holding->id)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and($garment->fresh()->current_location_id)->toBe($holding->id)
            ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe(Garment::STATUS_DAMAGED);
    });
});

/*
|--------------------------------------------------------------------------
| startInspection — Main Branch custody (WF-12 step 4)
|--------------------------------------------------------------------------
*/

describe('startInspection — Main Branch records custody (the inspector IS the custody taker)', function () {
    it('takes custody of a routed report: damaged → under_inspection AT Main (seated in the inspection area), report verified → inspected, audit damage.inspect', function () {
        [$report, $garment] = disRoutedReport($this->service, $this->b1);
        $inspectionArea = disInspectionLocation($this->main);

        $movementsBefore = InventoryMovement::where('garment_id', $garment->id)->count();

        $inspected = $this->service->startInspection($report, adminUser());

        // The report lifecycle: verified → inspected.
        expect($inspected->status)->toBe(DamageReport::STATUS_INSPECTED)
            ->and($inspected->disposition)->toBe(DamageReport::DISPOSITION_SEND_TO_MAIN, 'the routing fact is untouched by custody');

        // The custody movement: damaged → under_inspection, to_branch = Main,
        // to_location = Main's inspection area, referenced to the report.
        disExpectThreeWay($garment, InventoryMovement::TYPE_INSPECTION_START, Garment::STATUS_DAMAGED, Garment::STATUS_UNDER_INSPECTION, $report->id, $this->main->id, $inspectionArea->id);
        expect(InventoryMovement::where('garment_id', $garment->id)->count())->toBe($movementsBefore + 1);

        // Audit inside the transaction.
        $log = AuditLog::where('action', 'damage.inspect')->latest('id')->first();
        expect($log)->not()->toBeNull()
            ->and($log->category)->toBe('damaged_stock')
            ->and($log->reference_type)->toBe('damage_report')
            ->and($log->reference_id)->toBe($report->id)
            ->and($log->previous_values['status'])->toBe(DamageReport::STATUS_VERIFIED)
            ->and($log->previous_values['garment_status'])->toBe(Garment::STATUS_DAMAGED)
            ->and($log->new_values['status'])->toBe(DamageReport::STATUS_INSPECTED)
            ->and($log->new_values['garment_status'])->toBe(Garment::STATUS_UNDER_INSPECTION)
            ->and($log->new_values['to_branch_id'])->toBe($this->main->id);
    });

    it('refuses custody of a PENDING (unverified) report — the signed hand-off chain is incomplete, zero rows', function () {
        $garment = availableGarmentAtBranch($this->b1);
        $reporter = salesperson($this->b1);
        $report = $this->service->reportDamage($garment, $reporter, 'Unverified fixture');

        try {
            $this->service->startInspection($report->fresh(), adminUser());
            $this->fail('Expected ValidationException for an unverified report');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain(DamageReport::STATUS_PENDING);
        }

        expect($report->fresh()->status)->toBe(DamageReport::STATUS_PENDING)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and($garment->fresh()->current_branch_id)->toBe($this->b1->id)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_INSPECTION_START)->exists())->toBeFalse()
            ->and(AuditLog::where('action', 'damage.inspect')->exists())->toBeFalse();
    });

    it('refuses custody of a verified-but-UNROUTED report — routing is the submission that precedes custody, zero rows', function () {
        $garment = availableGarmentAtBranch($this->b1);
        $reporter = salesperson($this->b1);
        $report = $this->service->reportDamage($garment, $reporter, 'Unrouted fixture');
        $this->service->verifyDamage($report->fresh(), supervisor($this->b1), 'Confirmed');

        try {
            $this->service->startInspection($report->fresh(), adminUser());
            $this->fail('Expected ValidationException for an unrouted report');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain(DamageReport::DISPOSITION_PENDING);
        }

        expect($report->fresh()->status)->toBe(DamageReport::STATUS_VERIFIED)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_INSPECTION_START)->exists())->toBeFalse();
    });

    it('refuses a DOUBLE custody (already inspected) — the state guard names the status, zero rows', function () {
        [$report, $garment] = disInspectedReport($this->service, $this->b1);

        $movementsBefore = InventoryMovement::where('garment_id', $garment->id)->count();

        try {
            $this->service->startInspection($report, adminUser());
            $this->fail('Expected ValidationException on double custody');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain(DamageReport::STATUS_INSPECTED);
        }

        expect(InventoryMovement::where('garment_id', $garment->id)->count())->toBe($movementsBefore)
            ->and(AuditLog::where('action', 'damage.inspect')->count())->toBe(1, 'no second audit row from the rejected custody');
    });

    it('refuses custody when the garment DRIFTED out of damaged — the movement governance rolls the whole transaction back, zero rows', function () {
        [$report, $garment] = disRoutedReport($this->service, $this->b1);

        // Simulation: the garment is no longer damaged (data drift).
        $garment->update(['current_status' => Garment::STATUS_FROZEN]);
        GarmentCurrentStock::where('garment_id', $garment->id)->update(['current_status' => Garment::STATUS_FROZEN]);

        try {
            $this->service->startInspection($report, adminUser());
            $this->fail('Expected ValidationException for a drifted garment');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain(Garment::STATUS_FROZEN);
        }

        expect($report->fresh()->status)->toBe(DamageReport::STATUS_VERIFIED, 'the report was NOT flipped')
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_INSPECTION_START)->exists())->toBeFalse()
            ->and(AuditLog::where('action', 'damage.inspect')->exists())->toBeFalse();
    });

    it('is admin-ONLY: supervisor / online roles refused (no damage.disposition token), zero side effects', function () {
        [$report, $garment] = disRoutedReport($this->service, $this->b1);

        foreach ([
            'supervisor' => fn () => supervisor($this->b1),
            'online_team' => fn () => onlineTeamMember(),
            'online_supervisor' => fn () => onlineSupervisor(),
            'salesperson' => fn () => salesperson($this->b1),
        ] as $label => $factory) {
            expect(fn () => $this->service->startInspection($report, $factory()))
                ->toThrow(AuthorizationException::class);

            expect($report->fresh()->status)->toBe(DamageReport::STATUS_VERIFIED, $label.' — zero side effects')
                ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_INSPECTION_START)->exists())->toBeFalse($label);
        }
    });

    it('enforces the Main-Branch-ONLY context: a non-admin token holder assigned elsewhere is refused; a Main-assigned one is allowed', function () {
        [$report, $garment] = disRoutedReport($this->service, $this->b1);

        // The token WITHOUT the Main-Branch context: the context guard bites
        // (roles are data — the custody rule is structural, not accidental).
        $b1Holder = User::factory()->forBranch($this->b1)->create();
        $b1Holder->givePermissionTo('damage.disposition');

        expect(fn () => $this->service->startInspection($report, $b1Holder->fresh()))
            ->toThrow(AuthorizationException::class);

        expect($report->fresh()->status)->toBe(DamageReport::STATUS_VERIFIED)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_INSPECTION_START)->exists())->toBeFalse();

        // A Main-assigned token holder passes the context guard (and the
        // whole custody flow works — defense in depth behaves exactly as
        // documented).
        $mainHolder = User::factory()->forBranch($this->main)->create();
        $mainHolder->givePermissionTo('damage.disposition');

        $inspected = $this->service->startInspection($report, $mainHolder->fresh());
        expect($inspected->status)->toBe(DamageReport::STATUS_INSPECTED);
    });
});

/*
|--------------------------------------------------------------------------
| decideDisposition — the admin disposition machine (WF-12 step 5)
|--------------------------------------------------------------------------
*/

describe('decideDisposition — repair (the full block-to-repair round trip)', function () {
    it('repairs an INSPECTED garment back to sellable stock at Main — POS accepts it again; report lifecycle complete', function () {
        Event::fake([DamageDispositionDecided::class]);
        [$product] = productWithPrice(1000, 500);
        [$report, $garment] = disInspectedReport($this->service, $this->b1, availableGarmentAtBranch($this->b1, $product));

        $admin = adminUser();
        $decided = $this->service->decideDisposition($report, $admin, DamageReport::DISPOSITION_REPAIR, 'Repaired at the tailor; sellable again');

        // The movement: under_inspection → available AT Main (custody moved it there).
        disExpectThreeWay($garment, InventoryMovement::TYPE_INSPECTION_COMPLETE, Garment::STATUS_UNDER_INSPECTION, Garment::STATUS_AVAILABLE, $report->id, $this->main->id);

        // The report: disposition repair, lifecycle complete (status disposed).
        expect($decided->disposition)->toBe(DamageReport::DISPOSITION_REPAIR)
            ->and($decided->status)->toBe(DamageReport::STATUS_DISPOSED)
            ->and($decided->disposition_by)->toBe($admin->id)
            ->and($decided->disposition_at)->not()->toBeNull()
            ->and($decided->disposition_notes)->toBe('Repaired at the tailor; sellable again');

        // Audit with the full decision payload.
        $log = AuditLog::where('action', 'damage.disposition')->latest('id')->first();
        expect($log)->not()->toBeNull()
            ->and($log->category)->toBe('damaged_stock')
            ->and($log->reference_id)->toBe($report->id)
            ->and($log->user_id)->toBe($admin->id)
            ->and($log->new_values['disposition'])->toBe(DamageReport::DISPOSITION_REPAIR)
            ->and($log->new_values['garment_status'])->toBe(Garment::STATUS_AVAILABLE)
            ->and($log->previous_values['disposition'])->toBe(DamageReport::DISPOSITION_SEND_TO_MAIN);

        // The event fired exactly once, after commit, with the decision payload.
        Event::assertDispatchedTimes(DamageDispositionDecided::class, 1);
        Event::assertDispatched(DamageDispositionDecided::class, fn (DamageDispositionDecided $e) => $e->reportId === $report->id
            && $e->disposition === DamageReport::DISPOSITION_REPAIR
            && $e->decidedBy === $admin->id);

        // THE ROUND TRIP: POS accepts the repaired garment at Main.
        $seller = salesperson($this->main);
        $this->actingAs($seller);
        $invoice = app(SaleService::class)->complete($seller, $this->main, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);

        expect($invoice->status)->toBe('completed')
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_SOLD)
            ->and(InventoryMovement::where('garment_id', $garment->id)
                ->where('movement_type', InventoryMovement::TYPE_SALE)
                ->where('from_status', Garment::STATUS_AVAILABLE)->exists())->toBeTrue('the repaired garment was sold from AVAILABLE stock');
    });

    it('refuses repair WITHOUT custody (garment still damaged) — the movement governance rolls the whole decision back, zero rows', function () {
        [$report, $garment] = disRoutedReport($this->service, $this->b1);

        $movementsBefore = InventoryMovement::where('garment_id', $garment->id)->count();

        try {
            $this->service->decideDisposition($report, adminUser(), DamageReport::DISPOSITION_REPAIR, 'no custody yet');
            $this->fail('Expected ValidationException — repair requires custody (under_inspection)');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain(Garment::STATUS_DAMAGED);
        }

        expect(InventoryMovement::where('garment_id', $garment->id)->count())->toBe($movementsBefore)
            ->and($report->fresh()->status)->toBe(DamageReport::STATUS_VERIFIED)
            ->and($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_SEND_TO_MAIN)
            ->and($report->fresh()->disposition_by)->toBeNull()
            ->and(AuditLog::where('action', 'damage.disposition')->exists())->toBeFalse();
    });
});

describe('decideDisposition — return_to_supplier (the report row IS the supplier-return record)', function () {
    it('returns a CUSTODY-TAKEN (under_inspection) garment to the supplier — movement + the FACT on the report, status stays open', function () {
        Event::fake([DamageDispositionDecided::class]);
        [$report, $garment] = disInspectedReport($this->service, $this->b1);

        $admin = adminUser();
        $notes = 'Supplier: ABC Textiles, ref PO-2231';
        $decided = $this->service->decideDisposition($report, $admin, DamageReport::DISPOSITION_RETURN_TO_SUPPLIER, $notes);

        disExpectThreeWay($garment, InventoryMovement::TYPE_RETURN_TO_SUPPLIER, Garment::STATUS_UNDER_INSPECTION, Garment::STATUS_RETURNED_TO_SUPPLIER, $report->id, $this->main->id);

        // The report: the FACT recorded, lifecycle OPEN (the rejection loop).
        expect($decided->disposition)->toBe(DamageReport::DISPOSITION_RETURN_TO_SUPPLIER)
            ->and($decided->status)->toBe(DamageReport::STATUS_INSPECTED, 'return_to_supplier keeps the report open — the rejection loop (step 6)')
            ->and($decided->disposition_notes)->toBe($notes)
            ->and($decided->disposition_by)->toBe($admin->id)
            ->and($decided->disposition_at)->not()->toBeNull();

        Event::assertDispatchedTimes(DamageDispositionDecided::class, 1);
        Event::assertDispatched(DamageDispositionDecided::class, fn (DamageDispositionDecided $e) => $e->disposition === DamageReport::DISPOSITION_RETURN_TO_SUPPLIER);
    });

    it('returns a still-DAMAGED garment WITHOUT custody — the dual-custody governance (damaged is a legal from-status)', function () {
        [$report, $garment] = disRoutedReport($this->service, $this->b1);

        $decided = $this->service->decideDisposition($report, adminUser(), DamageReport::DISPOSITION_RETURN_TO_SUPPLIER, 'Supplier: XYZ, ref PO-88');

        disExpectThreeWay($garment, InventoryMovement::TYPE_RETURN_TO_SUPPLIER, Garment::STATUS_DAMAGED, Garment::STATUS_RETURNED_TO_SUPPLIER, $report->id, $this->b1->id);
        expect($decided->status)->toBe(DamageReport::STATUS_VERIFIED, 'status unchanged — open for the rejection loop');
    });

    it('REQUIRES the supplier + reference notes — a return_to_supplier decision without the FACT is refused (§3.7 decision 9)', function () {
        [$report, $garment] = disRoutedReport($this->service, $this->b1);

        foreach ([null, '', '   '] as $notes) {
            expect(fn () => $this->service->decideDisposition($report->fresh(), adminUser(), DamageReport::DISPOSITION_RETURN_TO_SUPPLIER, $notes))
                ->toThrow(ValidationException::class);
        }

        expect($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_SEND_TO_MAIN)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_RETURN_TO_SUPPLIER)->exists())->toBeFalse()
            ->and(AuditLog::where('action', 'damage.disposition')->exists())->toBeFalse();
    });
});

describe('decideDisposition — clearance (the guard allow-list constraint)', function () {
    it('clearances an inspected garment: is_clearance=true written INSIDE InventoryMovementService, POS sells it as clearance stock, allow-list UNTOUCHED', function () {
        Event::fake([DamageDispositionDecided::class]);
        [$product] = productWithPrice(1000, 500);
        [$report, $garment] = disInspectedReport($this->service, $this->b1, availableGarmentAtBranch($this->b1, $product));

        $admin = adminUser();
        $decided = $this->service->decideDisposition($report, $admin, DamageReport::DISPOSITION_CLEARANCE, 'Sellable as clearance');

        disExpectThreeWay($garment, InventoryMovement::TYPE_CLEARANCE_MARK, Garment::STATUS_UNDER_INSPECTION, Garment::STATUS_CLEARANCE, $report->id, $this->main->id);

        expect($garment->fresh()->is_clearance)->toBeTrue('is_clearance was written by the sanctioned service')
            ->and($garment->fresh()->canBeSold())->toBeTrue('the garment re-enters the sellable pool as clearance stock')
            ->and($decided->disposition)->toBe(DamageReport::DISPOSITION_CLEARANCE)
            ->and($decided->status)->toBe(DamageReport::STATUS_INSPECTED, 'status unchanged');

        // POS sells it as CLEARANCE stock (the sale movement starts from clearance).
        $seller = salesperson($this->main);
        $this->actingAs($seller);
        $invoice = app(SaleService::class)->complete($seller, $this->main, [
            'sale_type' => 'retail',
            'items' => [['garment_id' => $garment->id]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ]);

        expect($invoice->status)->toBe('completed')
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_SOLD)
            ->and(InventoryMovement::where('garment_id', $garment->id)
                ->where('movement_type', InventoryMovement::TYPE_SALE)
                ->where('from_status', Garment::STATUS_CLEARANCE)->exists())->toBeTrue('POS sold the garment from CLEARANCE stock');

        Event::assertDispatchedTimes(DamageDispositionDecided::class, 1);
    });

    it('the GarmentWriterGuardTest allow-list is UNCHANGED — the clearance write lives inside the sanctioned service, not a new allow-list entry', function () {
        $source = file_get_contents(base_path('tests/Unit/Architecture/GarmentWriterGuardTest.php'));

        preg_match('/function garmentWriterAllowList\(\): array\s*\{.*?return \[(.*?)\];/s', $source, $block);
        expect($block)->not()->toBeEmpty('the allow-list block was found');

        preg_match_all('/\'(app\/[^\']+ )\'/x', '', $unused); // placeholder no-op to keep structure

        preg_match_all('/\'(app\/[^\']+)\'/x', $block[1], $entries);

        expect($entries[1])->toBe([
            'app/Modules/Inventory/Services/InventoryMovementService.php',
            'app/Modules/Inventory/Services/GarmentIdentityService.php',
            'app/Modules/Inventory/Services/StockProjectionService.php',
            'app/Modules/Inventory/Models/Garment.php',
        ], 'NO allow-list change — DamagedStock module must NOT appear; the write lives inside the sanctioned service');

        // And the write IS inside the sanctioned service (the context-driven
        // field of the clearance_mark movement).
        $ims = file_get_contents(app_path('Modules/Inventory/Services/InventoryMovementService.php'));
        expect($ims)->toContain('TYPE_CLEARANCE_MARK')
            ->and($ims)->toContain("\$garmentUpdate['is_clearance'] = true");

        // The service itself never writes the garment outside a movement.
        $damage = file_get_contents(app_path('Modules/DamagedStock/Services/DamageService.php'));
        expect($damage)->not()->toContain('Garment::create')
            ->and($damage)->not()->toContain('GarmentCurrentStock::updateOrCreate');
    });
});

describe('decideDisposition — keep_damaged (no movement; the audit-story designation)', function () {
    it('keeps the garment damaged with ZERO movement rows — the holding designation lives in the audit payload; report lifecycle complete', function () {
        [$report, $garment] = disRoutedReport($this->service, $this->b1);
        $holding = disDamagedLocation($this->b1);

        $movementsBefore = InventoryMovement::where('garment_id', $garment->id)->count();

        $admin = adminUser();
        $decided = $this->service->decideDisposition($report, $admin, DamageReport::DISPOSITION_KEEP_DAMAGED, 'Not repairable, keep in holding');

        // NO movement — the garment stays damaged exactly as the report left it.
        expect(InventoryMovement::where('garment_id', $garment->id)->count())->toBe($movementsBefore, 'keep_damaged records ZERO movement rows')
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and($garment->fresh()->current_branch_id)->toBe($this->b1->id)
            ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and($garment->fresh()->canBeSold())->toBeFalse();

        // The report: lifecycle complete.
        expect($decided->disposition)->toBe(DamageReport::DISPOSITION_KEEP_DAMAGED)
            ->and($decided->status)->toBe(DamageReport::STATUS_DISPOSED)
            ->and($decided->disposition_by)->toBe($admin->id);

        // The designation is part of the same AUDIT story.
        $log = AuditLog::where('action', 'damage.disposition')->latest('id')->first();
        expect($log)->not()->toBeNull()
            ->and($log->new_values['holding_location_id'])->toBe($holding->id, 'the damaged-stock holding location is designated in the audit payload')
            ->and($log->new_values['garment_status'])->toBe(Garment::STATUS_DAMAGED)
            ->and($log->new_values['movement_id'])->toBeNull('no movement row exists for keep_damaged');
    });
});

describe('decideDisposition — dispose (terminal)', function () {
    it('disposes the garment — disposed is terminal; the report lifecycle completes', function () {
        Event::fake([DamageDispositionDecided::class]);
        [$report, $garment] = disRoutedReport($this->service, $this->b1);

        $admin = adminUser();
        $decided = $this->service->decideDisposition($report, $admin, DamageReport::DISPOSITION_DISPOSE, 'Beyond repair — destroy');

        disExpectThreeWay($garment, InventoryMovement::TYPE_DISPOSAL, Garment::STATUS_DAMAGED, Garment::STATUS_DISPOSED, $report->id, $this->b1->id);

        expect($decided->disposition)->toBe(DamageReport::DISPOSITION_DISPOSE)
            ->and($decided->status)->toBe(DamageReport::STATUS_DISPOSED)
            ->and($decided->disposition_notes)->toBe('Beyond repair — destroy')
            ->and($garment->fresh()->isNonSaleable())->toBeTrue();

        Event::assertDispatchedTimes(DamageDispositionDecided::class, 1);
    });
});

describe('decideDisposition — state guards + idempotency', function () {
    it('rejects a decision on a PENDING (unverified) report — the signed hand-off is the prerequisite, zero side effects', function () {
        $garment = availableGarmentAtBranch($this->b1);
        $reporter = salesperson($this->b1);
        $report = $this->service->reportDamage($garment, $reporter, 'Pending fixture');

        try {
            $this->service->decideDisposition($report->fresh(), adminUser(), DamageReport::DISPOSITION_DISPOSE, 'too early');
            $this->fail('Expected ValidationException for a pending report');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain(DamageReport::STATUS_PENDING);
        }

        disExpectZeroSideEffects($report, 'damage.disposition');
        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_DISPOSAL)->exists())->toBeFalse();
    });

    it('rejects a DOUBLE decision — the decided disposition is final (named), no second audit row, no second event', function () {
        Event::fake([DamageDispositionDecided::class]);
        [$report, $garment] = disRoutedReport($this->service, $this->b1);
        $this->service->decideDisposition($report, adminUser(), DamageReport::DISPOSITION_CLEARANCE, 'first decision');

        try {
            $this->service->decideDisposition($report, adminUser(), DamageReport::DISPOSITION_DISPOSE, 'second decision');
            $this->fail('Expected ValidationException on double decision');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain(DamageReport::DISPOSITION_CLEARANCE);
        }

        expect($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_CLEARANCE, 'the first decision stands')
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_CLEARANCE)
            ->and(AuditLog::where('action', 'damage.disposition')->count())->toBe(1, 'no second audit row');

        Event::assertDispatchedTimes(DamageDispositionDecided::class, 1);
    });

    it('rejects a decision on a lifecycle-COMPLETE (disposed) report — the terminal status is named', function () {
        [$report, $garment] = disRoutedReport($this->service, $this->b1);
        $this->service->decideDisposition($report, adminUser(), DamageReport::DISPOSITION_DISPOSE, 'final');

        try {
            $this->service->decideDisposition($report, adminUser(), DamageReport::DISPOSITION_KEEP_DAMAGED, 'again');
            $this->fail('Expected ValidationException on a disposed report');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain(DamageReport::STATUS_DISPOSED);
        }

        expect($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_DISPOSE)
            ->and(AuditLog::where('action', 'damage.disposition')->count())->toBe(1);
    });

    it('rejects an UNKNOWN disposition string — the vocabulary is named', function () {
        [$report, $garment] = disRoutedReport($this->service, $this->b1);

        expect(fn () => $this->service->decideDisposition($report, adminUser(), 'incinerate_immediately', 'nonsense'))
            ->toThrow(ValidationException::class);

        expect(fn () => $this->service->decideDisposition($report, adminUser(), DamageReport::DISPOSITION_SEND_TO_MAIN, 'routing is not a decision'))
            ->toThrow(ValidationException::class);

        expect($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_SEND_TO_MAIN)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and(AuditLog::where('action', 'damage.disposition')->exists())->toBeFalse();
    });
});

/*
|--------------------------------------------------------------------------
| recordSupplierRejection — the WF-12 step 6 loop (the SAME report row)
|--------------------------------------------------------------------------
*/

describe('recordSupplierRejection — the loop closes on the SAME report', function () {
    it('records a rejection: the WIDENED damage_report movement re-blocks the garment INTO the damaged holding location; disposition = rejected_by_supplier; audit damage.rejection', function () {
        Event::fake([DamageDispositionDecided::class]);
        [$report, $garment] = disRoutedReport($this->service, $this->b1);
        $this->service->decideDisposition($report, adminUser(), DamageReport::DISPOSITION_RETURN_TO_SUPPLIER, 'Supplier: ABC Textiles, ref PO-2231');

        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_RETURNED_TO_SUPPLIER);

        $holding = disDamagedLocation($this->b1);

        $admin = adminUser();
        $rejected = $this->service->recordSupplierRejection($report, $admin, 'Supplier refused: wrong defect category');

        // The widened movement: returned_to_supplier → damaged, INTO the
        // holding location, referenced to the SAME report.
        $movement = disExpectThreeWay($garment, InventoryMovement::TYPE_DAMAGE_REPORT, Garment::STATUS_RETURNED_TO_SUPPLIER, Garment::STATUS_DAMAGED, $report->id, $this->b1->id, $holding->id);
        expect($movement->notes)->toContain('Supplier refused: wrong defect category');

        // The report: rejected_by_supplier with the reason, STILL OPEN.
        expect($rejected->disposition)->toBe(DamageReport::DISPOSITION_REJECTED_BY_SUPPLIER)
            ->and($rejected->status)->toBe(DamageReport::STATUS_VERIFIED, 'the loop keeps the report open for a fresh decision')
            ->and($rejected->disposition_notes)->toBe('Supplier refused: wrong defect category')
            ->and($rejected->disposition_by)->toBe($admin->id)
            ->and($garment->fresh()->canBeSold())->toBeFalse('the garment is blocked again');

        // The rejection audit.
        $log = AuditLog::where('action', 'damage.rejection')->latest('id')->first();
        expect($log)->not()->toBeNull()
            ->and($log->category)->toBe('damaged_stock')
            ->and($log->reference_id)->toBe($report->id)
            ->and($log->user_id)->toBe($admin->id)
            ->and($log->new_values['rejection_reason'])->toBe('Supplier refused: wrong defect category')
            ->and($log->new_values['garment_status'])->toBe(Garment::STATUS_DAMAGED)
            ->and($log->previous_values['disposition'])->toBe(DamageReport::DISPOSITION_RETURN_TO_SUPPLIER);

        Event::assertDispatchedTimes(DamageDispositionDecided::class, 2, 'the return decision AND the rejection both decide the row');
        Event::assertDispatched(DamageDispositionDecided::class, fn (DamageDispositionDecided $e) => $e->reportId === $report->id
            && $e->disposition === DamageReport::DISPOSITION_REJECTED_BY_SUPPLIER
            && $e->decidedBy === $admin->id);
    });

    it('RE-DISPOSITIONS the SAME report after rejection — no new report row, no new DMG serial, the first decision\'s audit retained (append-only)', function () {
        [$report, $garment] = disRoutedReport($this->service, $this->b1);

        $admin = adminUser();
        // First decision: supplier return.
        $this->service->decideDisposition($report, $admin, DamageReport::DISPOSITION_RETURN_TO_SUPPLIER, 'Supplier: ABC, ref PO-2231');
        // The supplier rejects.
        $this->service->recordSupplierRejection($report, $admin, 'Rejected — wrong defect category');
        // The FRESH decision on the SAME row: dispose.
        $final = $this->service->decideDisposition($report, $admin, DamageReport::DISPOSITION_DISPOSE, 'Destroyed after rejection');

        // SAME row — no new report, no new serial.
        expect(DamageReport::where('garment_id', $garment->id)->count())->toBe(1, 'the loop closes on the SAME report row')
            ->and($final->id)->toBe($report->id)
            ->and($final->disposition)->toBe(DamageReport::DISPOSITION_DISPOSE)
            ->and($final->status)->toBe(DamageReport::STATUS_DISPOSED)
            ->and(disSerialBurnedOnce())->toBeTrue('exactly one DMG serial was ever consumed for this report');

        // The garment: returned → rejected → damaged → disposed (terminal).
        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_DISPOSED);

        // APPEND-ONLY history: the first decision's audit is retained
        // alongside the rejection and the fresh decision.
        $dispositions = AuditLog::where('action', 'damage.disposition')->orderBy('id')->get();
        expect($dispositions)->toHaveCount(2, 'the return_to_supplier decision AND the fresh dispose decision')
            ->and($dispositions[0]->new_values['disposition'])->toBe(DamageReport::DISPOSITION_RETURN_TO_SUPPLIER, 'the FIRST decision\'s audit retained verbatim')
            ->and($dispositions[0]->reason)->toBe('Supplier: ABC, ref PO-2231')
            ->and($dispositions[1]->new_values['disposition'])->toBe(DamageReport::DISPOSITION_DISPOSE)
            ->and(AuditLog::where('action', 'damage.rejection')->count())->toBe(1)
            ->and(AuditLog::where('action', 'damage.report')->count())->toBe(1);
    });

    it('refuses a rejection on a NON-return_to_supplier disposition — the precondition is named, zero side effects', function () {
        // On a routed-but-undecided report.
        [$report, $garment] = disRoutedReport($this->service, $this->b1);

        try {
            $this->service->recordSupplierRejection($report, adminUser(), 'nothing was returned yet');
            $this->fail('Expected ValidationException — disposition is send_to_main');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain(DamageReport::DISPOSITION_RETURN_TO_SUPPLIER);
        }

        disExpectZeroSideEffects($report, 'damage.rejection');
        expect($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED);

        // On a decided clearance report.
        [$report2, $garment2] = disInspectedReport($this->service, $this->b1);
        $this->service->decideDisposition($report2, adminUser(), DamageReport::DISPOSITION_CLEARANCE, 'cleared');

        expect(fn () => $this->service->recordSupplierRejection($report2, adminUser(), 'no supplier involved'))
            ->toThrow(ValidationException::class);

        expect($report2->fresh()->disposition)->toBe(DamageReport::DISPOSITION_CLEARANCE)
            ->and($garment2->fresh()->current_status)->toBe(Garment::STATUS_CLEARANCE);
    });

    it('REQUIRES a reason', function () {
        [$report, $garment] = disRoutedReport($this->service, $this->b1);
        $this->service->decideDisposition($report, adminUser(), DamageReport::DISPOSITION_RETURN_TO_SUPPLIER, 'Supplier: ABC, ref PO-1');

        foreach (['', '   '] as $reason) {
            expect(fn () => $this->service->recordSupplierRejection($report->fresh(), adminUser(), $reason))
                ->toThrow(ValidationException::class);
        }

        expect($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_RETURN_TO_SUPPLIER)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_RETURNED_TO_SUPPLIER)
            ->and(AuditLog::where('action', 'damage.rejection')->exists())->toBeFalse();
    });

    it('is admin-ONLY — supervisor / online roles refused with zero side effects', function () {
        [$report, $garment] = disRoutedReport($this->service, $this->b1);
        $this->service->decideDisposition($report, adminUser(), DamageReport::DISPOSITION_RETURN_TO_SUPPLIER, 'Supplier: ABC, ref PO-2');

        foreach ([
            'supervisor' => fn () => supervisor($this->b1),
            'online_team' => fn () => onlineTeamMember(),
            'online_supervisor' => fn () => onlineSupervisor(),
        ] as $label => $factory) {
            expect(fn () => $this->service->recordSupplierRejection($report, $factory(), 'denied'))
                ->toThrow(AuthorizationException::class);

            expect($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_RETURN_TO_SUPPLIER, $label.' — zero side effects')
                ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_RETURNED_TO_SUPPLIER, $label)
                ->and(AuditLog::where('action', 'damage.rejection')->exists())->toBeFalse($label);
        }
    });
});

/*
|--------------------------------------------------------------------------
| Terminality — a disposed garment can never re-enter any workflow
|--------------------------------------------------------------------------
*/

describe('terminality — every path rejects a disposed garment with a named message', function () {
    it('cannot be REPORTED again (reportDamage names disposed, zero rows)', function () {
        [, $garment] = disDisposedGarment($this->service, $this->b1);

        try {
            $this->service->reportDamage($garment, salesperson($this->b1), 'report the disposed garment');
            $this->fail('Expected ValidationException — a disposed garment is not reportable');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain(Garment::STATUS_DISPOSED);
        }

        expect(DamageReport::where('garment_id', $garment->id)->count())->toBe(1, 'no second report row')
            ->and(InventoryMovement::where('garment_id', $garment->id)->count())->toBe(2, 'damage_report + disposal only');
    });

    it('cannot be taken into CUSTODY (startInspection rejected)', function () {
        [$report] = disDisposedGarment($this->service, $this->b1);

        expect(fn () => $this->service->startInspection($report, adminUser()))
            ->toThrow(ValidationException::class);

        expect($report->fresh()->status)->toBe(DamageReport::STATUS_DISPOSED)
            ->and(InventoryMovement::where('movement_type', InventoryMovement::TYPE_INSPECTION_START)->exists())->toBeFalse();
    });

    it('cannot be RE-DISPOSITIONED (decideDisposition rejected — the lifecycle is complete)', function () {
        [$report] = disDisposedGarment($this->service, $this->b1);

        expect(fn () => $this->service->decideDisposition($report, adminUser(), DamageReport::DISPOSITION_CLEARANCE, 'second life'))
            ->toThrow(ValidationException::class);

        expect($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_DISPOSE);
    });

    it('cannot be SOLD (POS names disposed — GarmentNotAvailableException)', function () {
        [$product] = productWithPrice(1000, 500);
        [, $garment] = disDisposedGarment($this->service, $this->b1, availableGarmentAtBranch($this->b1, $product));

        $seller = salesperson($this->b1);
        $this->actingAs($seller);

        try {
            app(SaleService::class)->complete($seller, $this->b1, [
                'sale_type' => 'retail',
                'items' => [['garment_id' => $garment->id]],
                'payments' => [['method' => 'cash', 'amount' => 1000]],
            ]);
            $this->fail('POS must not sell a disposed garment');
        } catch (GarmentNotAvailableException $e) {
            expect($e->garmentId)->toBe($garment->id)
                ->and($e->currentStatus)->toBe(Garment::STATUS_DISPOSED);
        }

        expect(InventoryMovement::where('movement_type', InventoryMovement::TYPE_SALE)->exists())->toBeFalse();
    });

    it('cannot be TRANSFERRED (TransferService names disposed)', function () {
        [, $garment] = disDisposedGarment($this->service, $this->b1);

        $requester = supervisor($this->b1);
        $this->actingAs($requester);

        try {
            app(TransferService::class)->createRequest($requester, $this->b1, $this->b2, [$garment->id], 'try to transfer a disposed garment');
            $this->fail('Expected ValidationException — a disposed garment cannot be transferred');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            expect($message)->toContain(Garment::STATUS_DISPOSED);
        }
    });

    it('cannot re-enter the movement ledger under ANY GOVERNED type — the direct battery', function () {
        $this->actingAs(User::factory()->create());
        [, $garment] = disDisposedGarment($this->service, $this->b1);

        // Every type with an ALLOWED_FROM_STATUSES entry — `disposed` is in
        // NONE of them (the ungoverned forward declarations are Phases 7-8
        // and are not exercised here).
        $governedTypes = array_keys((new ReflectionClass(InventoryMovementService::class))
            ->getConstant('ALLOWED_FROM_STATUSES'));

        $count = InventoryMovement::where('garment_id', $garment->id)->count();

        foreach ($governedTypes as $type) {
            try {
                $this->movements->record($garment->fresh(), $type, ['reference_type' => 'damage_report', 'reference_id' => $garment->id]);
                $this->fail("Expected ValidationException for {$type} on a disposed garment");
            } catch (ValidationException $e) {
                continue;
            }
        }

        expect(InventoryMovement::where('garment_id', $garment->id)->count())->toBe($count, 'the battery wrote ZERO rows');
    });
});

/*
|--------------------------------------------------------------------------
| Atomicity — a rolled-back disposition leaves NOTHING
|--------------------------------------------------------------------------
*/

describe('atomicity — savepoint semantics on the disposition transaction', function () {
    it('a mid-transaction failure AFTER the report stamp destroys the movement, the report change and the audit alike', function () {
        Event::fake([DamageDispositionDecided::class]);
        [$report, $garment] = disInspectedReport($this->service, $this->b1);

        $movementsBefore = InventoryMovement::where('garment_id', $garment->id)->count();

        // Failure injection on the AUDIT step (after the movement AND the
        // report stamp — the strongest rollback shape): the disposition
        // listener throws inside the transaction.
        Event::listen(AuditableEvent::class, function (AuditableEvent $event) {
            if ($event->action === 'damage.disposition') {
                throw new RuntimeException('simulated mid-disposition failure after the report was stamped');
            }
        });

        expect(fn () => $this->service->decideDisposition($report, adminUser(), DamageReport::DISPOSITION_REPAIR, 'doomed'))
            ->toThrow(RuntimeException::class);

        // NOTHING was written: no movement, the report unchanged, no audit,
        // no domain event.
        expect(InventoryMovement::where('garment_id', $garment->id)->count())->toBe($movementsBefore)
            ->and($report->fresh()->status)->toBe(DamageReport::STATUS_INSPECTED, 'the report stamp was rolled back')
            ->and($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_SEND_TO_MAIN)
            ->and($report->fresh()->disposition_by)->toBeNull()
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_UNDER_INSPECTION)
            ->and(AuditLog::where('action', 'damage.disposition')->exists())->toBeFalse();

        Event::assertNotDispatched(DamageDispositionDecided::class, 'the domain event never fires on a rolled-back decision');
    });
});

/*
|--------------------------------------------------------------------------
| Permission matrix + HTTP surface (docs/05 §4.1)
|--------------------------------------------------------------------------
*/

describe('routes — the WF-12 steps 4-6 surface, permission matrix per role', function () {
    it('gates POST /damage-reports/{report}/inspect — admin 200; supervisor/online/salesperson 403; zero side effects on every 403', function () {
        [$report, $garment] = disRoutedReport($this->service, $this->b1);

        $this->actingAs(adminUser());
        $response = $this->postJson("/damage-reports/{$report->id}/inspect");
        expect($response->status())->toBe(200)
            ->and($report->fresh()->status)->toBe(DamageReport::STATUS_INSPECTED)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_UNDER_INSPECTION)
            ->and($garment->fresh()->current_branch_id)->toBe($this->main->id);

        // Fresh routed report per 403 case.
        foreach ([
            ['supervisor', fn () => supervisor($this->b1)],
            ['online_team', fn () => onlineTeamMember()],
            ['online_supervisor', fn () => onlineSupervisor()],
            ['salesperson', fn () => salesperson($this->b1)],
        ] as [$label, $factory]) {
            [$r] = disRoutedReport($this->service, $this->b1);

            $this->actingAs($factory());
            $response = $this->postJson("/damage-reports/{$r->id}/inspect");
            expect($response->status())->toBe(403, $label)
                ->and($r->fresh()->status)->toBe(DamageReport::STATUS_VERIFIED, $label.' — zero side effects');
        }
    });

    it('gates POST /damage-reports/{report}/disposition — admin 200; supervisor/online 403; return_to_supplier without notes → 422; unknown disposition → 422', function () {
        [$report, $garment] = disInspectedReport($this->service, $this->b1);

        $this->actingAs(adminUser());

        // Unknown disposition → validation error (the policy passed).
        expect($this->postJson("/damage-reports/{$report->id}/disposition", ['disposition' => 'incinerate'])->status())->toBe(422);

        // return_to_supplier without the FACT → validation error.
        expect($this->postJson("/damage-reports/{$report->id}/disposition", ['disposition' => 'return_to_supplier'])->status())->toBe(422)
            ->and($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_SEND_TO_MAIN);

        // The real decision.
        $response = $this->postJson("/damage-reports/{$report->id}/disposition", [
            'disposition' => 'return_to_supplier',
            'notes' => 'Supplier: ABC Textiles, ref PO-HTTP-1',
        ]);
        expect($response->status())->toBe(200)
            ->and($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_RETURN_TO_SUPPLIER)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_RETURNED_TO_SUPPLIER);

        // The 403 matrix on fresh inspected reports (supervisor/online have
        // no damage.disposition token).
        foreach ([
            ['supervisor', fn () => supervisor($this->b1)],
            ['online_team', fn () => onlineTeamMember()],
            ['online_supervisor', fn () => onlineSupervisor()],
        ] as [$label, $factory]) {
            [$r] = disInspectedReport($this->service, $this->b1);

            $this->actingAs($factory());
            $response = $this->postJson("/damage-reports/{$r->id}/disposition", ['disposition' => 'dispose', 'notes' => 'denied']);
            expect($response->status())->toBe(403, $label)
                ->and($r->fresh()->disposition)->toBe(DamageReport::DISPOSITION_SEND_TO_MAIN, $label.' — zero side effects')
                ->and($r->fresh()->status)->toBe(DamageReport::STATUS_INSPECTED, $label);
        }
    });

    it('gates POST /damage-reports/{report}/supplier-rejection — admin 200 (the loop closes); supervisor/online 403; missing reason → 422', function () {
        [$report, $garment] = disRoutedReport($this->service, $this->b1);
        $this->service->decideDisposition($report, adminUser(), DamageReport::DISPOSITION_RETURN_TO_SUPPLIER, 'Supplier: ABC, ref PO-SR-1');
        $holding = disDamagedLocation($this->b1);

        $this->actingAs(adminUser());

        // Missing reason → validation error.
        expect($this->postJson("/damage-reports/{$report->id}/supplier-rejection", [])->status())->toBe(422)
            ->and($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_RETURN_TO_SUPPLIER);

        // The real rejection.
        $response = $this->postJson("/damage-reports/{$report->id}/supplier-rejection", ['reason' => 'Supplier refused: wrong defect category']);
        expect($response->status())->toBe(200)
            ->and($report->fresh()->disposition)->toBe(DamageReport::DISPOSITION_REJECTED_BY_SUPPLIER)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DAMAGED)
            ->and($garment->fresh()->current_location_id)->toBe($holding->id, 'the garment re-entered the damaged holding location')
            ->and($report->fresh()->disposition_notes)->toBe('Supplier refused: wrong defect category');

        // The loop's re-decision over HTTP: a fresh disposition on the SAME report.
        $response = $this->postJson("/damage-reports/{$report->id}/disposition", ['disposition' => 'dispose', 'notes' => 'Destroyed after rejection']);
        expect($response->status())->toBe(200)
            ->and($report->fresh()->status)->toBe(DamageReport::STATUS_DISPOSED)
            ->and($garment->fresh()->current_status)->toBe(Garment::STATUS_DISPOSED);

        // The 403 matrix on a fresh supplier-return report.
        [$r] = disRoutedReport($this->service, $this->b1);
        $this->service->decideDisposition($r, adminUser(), DamageReport::DISPOSITION_RETURN_TO_SUPPLIER, 'Supplier: XYZ, ref PO-SR-2');

        foreach ([
            ['supervisor', fn () => supervisor($this->b1)],
            ['online_supervisor', fn () => onlineSupervisor()],
        ] as [$label, $factory]) {
            $this->actingAs($factory());
            $response = $this->postJson("/damage-reports/{$r->id}/supplier-rejection", ['reason' => 'denied']);
            expect($response->status())->toBe(403, $label)
                ->and($r->fresh()->disposition)->toBe(DamageReport::DISPOSITION_RETURN_TO_SUPPLIER, $label.' — zero side effects');
        }
    });
});

/*
|--------------------------------------------------------------------------
| Support
|--------------------------------------------------------------------------
*/
