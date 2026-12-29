<?php

/*
|--------------------------------------------------------------------------
| Session 7.1 — THE MOVEMENT REGISTRY: the full transition battery
|--------------------------------------------------------------------------
|
| docs/25 §Session 7.1 deliverable 6 + rule 11 + §3.7 decision 11. Four
| previously ungoverned types become governed, `missing_report` is widened,
| and the release's target becomes context-driven — with the FULL battery
| the Phase 5 DamageReportTest drift-guard pattern demands:
|
|  - every LEGAL from-status per type proven through the REAL
|    InventoryMovementService::record() path — the ledger row's exact
|    from/to statuses, the garment update, the projection sync, and the
|    reference fields the 7.2-7.6 flows will pass;
|  - every ILLEGAL from-status refused with the named message and ZERO
|    side effects (no ledger row, no garment change, no projection change,
|    no audit row — the ValidationTest shape);
|  - the release battery: available AND clearance targets from context,
|    the available default, and the non-sellable target refused by NAME
|    (releaseTarget(), decision 1 — a release may not smuggle a garment
|    into any other status);
|  - the drift guard: the ENTIRE ALLOWED_FROM_STATUSES map pinned by
|    constant comparison — 19 governed types, no more, no less;
|  - exactly ONE known-but-ungoverned type remains: sale_offline
|    (the Phase 8 offline-POS sync — the extension point, still passing);
|  - the GarmentWriterGuard allow-list stays at FOUR entries (no growth —
|    the registry lives inside the already-sanctioned service file).
|
| Vocabulary (decision 11):
|  stock_count_freeze => [available, clearance]      → frozen
|  stock_count_release => [frozen]                    → context (sellable)
|  stock_adjustment => [available, clearance,
|                       missing, damaged]             → context
|  recovery => [missing]                              → available
|  missing_report => [in_transit, available,
|                    clearance, frozen]               → missing (WIDENED)
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Organization\Models\Branch;
use App\Modules\StockCount\Exceptions\StockCountException;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->service = app(InventoryMovementService::class);
    $this->main = Branch::where('code', 'M')->first();
    $this->other = Branch::where('code', 'B1')->first();

    // The movement service stamps performed_by from the authenticated user.
    if (! auth()->check()) {
        auth()->login(User::factory()->create());
    }
});

/** A garment in ANY status, at a branch, with its projection row in step. */
function regGarment(string $status, Branch $branch): Garment
{
    $garment = Garment::factory()
        ->atBranch($branch)
        ->create([
            'current_status' => $status,
            'is_clearance' => $status === Garment::STATUS_CLEARANCE,
        ]);

    // The factory's configure() already mirrored the row; assert the
    // fixture's own coherence so a projection drift can never fake a pass.
    expect(GarmentCurrentStock::find($garment->id)->current_status)->toBe($status);

    return $garment->fresh();
}

/** The zero-side-effects proof after a refused record(). */
function regAssertNoWrites(Garment $garment, string $type, string $status, int $beforeMovements): void
{
    expect(InventoryMovement::where('garment_id', $garment->id)->count())->toBe($beforeMovements, 'no ledger row')
        ->and(InventoryMovement::where('garment_id', $garment->id)->where('movement_type', $type)->exists())->toBeFalse()
        ->and($garment->fresh()->current_status)->toBe($status, 'garment untouched')
        ->and($garment->fresh()->current_branch_id)->toBe($garment->current_branch_id, 'branch untouched')
        ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe($status, 'projection untouched')
        ->and(AuditLog::where('action', 'inventory.movement')
            ->where('reference_type', 'garment')
            ->where('reference_id', $garment->id)->exists())->toBeFalse('no audit row');
}

/** The legal-path proof: ledger + garment + projection three-way agreement. */
function regAssertWrites(Garment $garment, InventoryMovement $movement, string $from, string $to): void
{
    expect($movement->movement_type)->toBe($movement->movement_type)
        ->and($movement->from_status)->toBe($from)
        ->and($movement->to_status)->toBe($to)
        ->and($garment->fresh()->current_status)->toBe($to)
        ->and(GarmentCurrentStock::find($garment->id)->current_status)->toBe($to)
        ->and(GarmentCurrentStock::find($garment->id)->last_movement_id)->toBe($movement->id);
}

/*
|--------------------------------------------------------------------------
| stock_count_freeze — available|clearance → frozen (decision 1/2)
|--------------------------------------------------------------------------
*/

describe('stock_count_freeze (the WF-18 freeze — governed by Session 7.1)', function () {
    it('freezes an AVAILABLE garment → frozen, three-way', function () {
        $garment = regGarment(Garment::STATUS_AVAILABLE, $this->main);

        $movement = $this->service->record($garment, InventoryMovement::TYPE_STOCK_COUNT_FREEZE, [
            'reference_type' => 'stock_count',
            'reference_id' => 1,
            'notes' => 'full-branch freeze',
        ]);

        regAssertWrites($garment, $movement, Garment::STATUS_AVAILABLE, Garment::STATUS_FROZEN);
        expect($movement->reference_type)->toBe('stock_count')
            ->and($movement->to_branch_id)->toBe($this->main->id, 'the freeze never moves the garment');
    });

    it('freezes a CLEARANCE garment → frozen (POS sells clearance — both sellable statuses freeze)', function () {
        $garment = regGarment(Garment::STATUS_CLEARANCE, $this->main);

        $movement = $this->service->record($garment, InventoryMovement::TYPE_STOCK_COUNT_FREEZE);

        regAssertWrites($garment, $movement, Garment::STATUS_CLEARANCE, Garment::STATUS_FROZEN);
        expect($garment->fresh()->is_clearance)->toBeTrue('the clearance flag survives the freeze');
    });

    it('refuses EVERY non-sellable from-status with zero side effects', function () {
        $illegal = [
            Garment::STATUS_RESERVED, 'a reserved garment belongs to a transfer (decision 2)',
            Garment::STATUS_IN_TRANSIT, 'in-transit garments are at no branch',
            Garment::STATUS_SOLD, 'a sold garment belongs to a customer',
            Garment::STATUS_DAMAGED, 'the damage flow owns damaged',
            Garment::STATUS_UNDER_INSPECTION, 'custody belongs to the damage flow',
            Garment::STATUS_MISSING, 'missing is already flagged',
            Garment::STATUS_FROZEN, 'a frozen garment belongs to another open count',
            Garment::STATUS_DISPOSED, 'disposed is terminal',
            Garment::STATUS_RETURNED_TO_SUPPLIER, 'with the supplier',
        ];

        for ($i = 0; $i < count($illegal); $i += 2) {
            $status = $illegal[$i];
            $garment = regGarment($status, $this->main);
            $before = InventoryMovement::where('garment_id', $garment->id)->count();

            try {
                $this->service->record($garment, InventoryMovement::TYPE_STOCK_COUNT_FREEZE);
                $this->fail("freeze from {$status} must be refused ({$illegal[$i + 1]})");
            } catch (ValidationException $e) {
                expect($e->errors()['movement'][0])->toContain('stock_count_freeze');
            }

            regAssertNoWrites($garment, InventoryMovement::TYPE_STOCK_COUNT_FREEZE, $status, $before);
        }
    });
});

/*
|--------------------------------------------------------------------------
| stock_count_release — frozen → available|clearance (the CONTEXT-driven target)
|--------------------------------------------------------------------------
*/

describe('stock_count_release (the context-driven release — decision 1)', function () {
    it('releases a frozen garment → available (the DEFAULT target — the line expected available)', function () {
        $garment = regGarment(Garment::STATUS_FROZEN, $this->main);

        $movement = $this->service->record($garment, InventoryMovement::TYPE_STOCK_COUNT_RELEASE, [
            'reference_type' => 'stock_count',
            'reference_id' => 1,
        ]);

        regAssertWrites($garment, $movement, Garment::STATUS_FROZEN, Garment::STATUS_AVAILABLE);
        expect($movement->reference_type)->toBe('stock_count');
    });

    it('releases a frozen garment → available FROM CONTEXT (to_status available)', function () {
        $garment = regGarment(Garment::STATUS_FROZEN, $this->main);

        $movement = $this->service->record($garment, InventoryMovement::TYPE_STOCK_COUNT_RELEASE, [
            'to_status' => Garment::STATUS_AVAILABLE,
        ]);

        regAssertWrites($garment, $movement, Garment::STATUS_FROZEN, Garment::STATUS_AVAILABLE);
    });

    it('releases a frozen garment → clearance FROM CONTEXT (the line expected clearance)', function () {
        $garment = regGarment(Garment::STATUS_FROZEN, $this->main);

        $movement = $this->service->record($garment, InventoryMovement::TYPE_STOCK_COUNT_RELEASE, [
            'to_status' => Garment::STATUS_CLEARANCE,
        ]);

        regAssertWrites($garment, $movement, Garment::STATUS_FROZEN, Garment::STATUS_CLEARANCE);
    });

    it('refuses a NON-SELLABLE target BY NAME — a release may not smuggle a garment into any other status', function () {
        foreach ([Garment::STATUS_MISSING, Garment::STATUS_DAMAGED, Garment::STATUS_SOLD, Garment::STATUS_RESERVED, Garment::STATUS_FROZEN, Garment::STATUS_DISPOSED] as $target) {
            $garment = regGarment(Garment::STATUS_FROZEN, $this->main);
            $before = InventoryMovement::where('garment_id', $garment->id)->count();

            try {
                $this->service->record($garment, InventoryMovement::TYPE_STOCK_COUNT_RELEASE, [
                    'to_status' => $target,
                ]);
                $this->fail("release to {$target} must be refused");
            } catch (ValidationException $e) {
                // The named refusal (releaseTarget) — decision 1.
                expect($e->errors()['movement'][0])
                    ->toContain('Invalid stock count release target')
                    ->toContain($target);
            }

            // Nothing was written — the target validation fires BEFORE the
            // transaction opens (the releaseTarget guard sits in
            // determineToStatus, after the from-status check passed).
            regAssertNoWrites($garment, InventoryMovement::TYPE_STOCK_COUNT_RELEASE, Garment::STATUS_FROZEN, $before);
        }

        // The typed mirror exists for the 7.4 flow to raise.
        expect(StockCountException::releaseTargetInvalid('damaged')->getMessage())
            ->toContain('damaged')->toContain('available or clearance');
    });

    it('refuses a release from EVERY non-frozen from-status (only a frozen garment is being released)', function () {
        $illegal = [
            Garment::STATUS_AVAILABLE, Garment::STATUS_CLEARANCE, Garment::STATUS_RESERVED,
            Garment::STATUS_IN_TRANSIT, Garment::STATUS_SOLD, Garment::STATUS_DAMAGED,
            Garment::STATUS_UNDER_INSPECTION, Garment::STATUS_MISSING,
            Garment::STATUS_DISPOSED, Garment::STATUS_RETURNED_TO_SUPPLIER,
        ];

        foreach ($illegal as $status) {
            $garment = regGarment($status, $this->main);
            $before = InventoryMovement::where('garment_id', $garment->id)->count();

            try {
                $this->service->record($garment, InventoryMovement::TYPE_STOCK_COUNT_RELEASE, [
                    'to_status' => Garment::STATUS_AVAILABLE,
                ]);
                $this->fail("release from {$status} must be refused");
            } catch (ValidationException $e) {
                expect($e->errors()['movement'][0])->toContain('stock_count_release');
            }

            regAssertNoWrites($garment, InventoryMovement::TYPE_STOCK_COUNT_RELEASE, $status, $before);
        }
    });
});

/*
|--------------------------------------------------------------------------
| stock_adjustment — available|clearance|missing|damaged → context (decision 4)
|--------------------------------------------------------------------------
*/

describe('stock_adjustment (the admin correction — governed by Session 7.1)', function () {
    it('adjusts from each LEGAL from-status with the CONTEXT to_status', function () {
        $cases = [
            Garment::STATUS_AVAILABLE => Garment::STATUS_CLEARANCE, // a status_change proposal
            Garment::STATUS_CLEARANCE => Garment::STATUS_AVAILABLE, // back to sellable
            Garment::STATUS_MISSING => Garment::STATUS_DAMAGED,     // found damaged in the back room
            Garment::STATUS_DAMAGED => Garment::STATUS_AVAILABLE,   // a wrong_status correction
        ];

        foreach ($cases as $from => $to) {
            $garment = regGarment($from, $this->main);

            $movement = $this->service->record($garment, InventoryMovement::TYPE_STOCK_ADJUSTMENT, [
                'to_status' => $to,
                'reference_type' => 'stock_adjustment',
                'reference_id' => 7,
                'notes' => 'approved per WF-19',
            ]);

            regAssertWrites($garment, $movement, $from, $to);
            expect($movement->reference_type)->toBe('stock_adjustment')
                ->and($movement->reference_id)->toBe(7)
                ->and($movement->notes)->toBe('approved per WF-19');
        }
    });

    it('defaults the target to the CURRENT status when context omits to_status (a pure location_change shape)', function () {
        $garment = regGarment(Garment::STATUS_AVAILABLE, $this->main);

        $movement = $this->service->record($garment, InventoryMovement::TYPE_STOCK_ADJUSTMENT, [
            'to_branch_id' => $this->other->id,
        ]);

        regAssertWrites($garment, $movement, Garment::STATUS_AVAILABLE, Garment::STATUS_AVAILABLE);
        expect($movement->to_branch_id)->toBe($this->other->id)
            ->and($garment->fresh()->current_branch_id)->toBe($this->other->id, 'the location half moved');
    });

    it('refuses every status a count cannot correct — zero side effects', function () {
        $illegal = [
            Garment::STATUS_RESERVED, 'belongs to a transfer',
            Garment::STATUS_IN_TRANSIT, 'belongs to WF-7',
            Garment::STATUS_SOLD, 'belongs to a customer',
            Garment::STATUS_UNDER_INSPECTION, 'the damage flow\'s custody',
            Garment::STATUS_FROZEN, 'belongs to an open count',
            Garment::STATUS_DISPOSED, 'terminal',
            Garment::STATUS_RETURNED_TO_SUPPLIER, 'the Phase 5 loop',
        ];

        foreach ($illegal as $status) {
            $garment = regGarment($status, $this->main);
            $before = InventoryMovement::where('garment_id', $garment->id)->count();

            try {
                $this->service->record($garment, InventoryMovement::TYPE_STOCK_ADJUSTMENT, [
                    'to_status' => Garment::STATUS_AVAILABLE,
                ]);
                $this->fail("stock_adjustment from {$status} must be refused");
            } catch (ValidationException $e) {
                expect($e->errors()['movement'][0])->toContain('stock_adjustment');
            }

            regAssertNoWrites($garment, InventoryMovement::TYPE_STOCK_ADJUSTMENT, $status, $before);
        }
    });
});

/*
|--------------------------------------------------------------------------
| recovery — missing → available (decision 6)
|--------------------------------------------------------------------------
*/

describe('recovery (the WF-20 admin-approved recovery — governed by Session 7.1)', function () {
    it('recovers a MISSING garment → available AT the branch where it was found', function () {
        $garment = regGarment(Garment::STATUS_MISSING, $this->main);

        $movement = $this->service->record($garment, InventoryMovement::TYPE_RECOVERY, [
            'to_branch_id' => $this->other->id,
            'reference_type' => 'stock_adjustment',
            'reference_id' => 9,
            'notes' => 'recovered at B1 per the restore adjustment',
        ]);

        regAssertWrites($garment, $movement, Garment::STATUS_MISSING, Garment::STATUS_AVAILABLE);
        expect($movement->to_branch_id)->toBe($this->other->id)
            ->and($garment->fresh()->current_branch_id)->toBe($this->other->id)
            ->and($movement->reference_type)->toBe('stock_adjustment')
            ->and($movement->reference_id)->toBe(9);
    });

    it('refuses recovery from EVERY status that is not missing (a recovery starts from a missing report)', function () {
        $illegal = [
            Garment::STATUS_AVAILABLE, Garment::STATUS_CLEARANCE, Garment::STATUS_RESERVED,
            Garment::STATUS_IN_TRANSIT, Garment::STATUS_SOLD, Garment::STATUS_DAMAGED,
            Garment::STATUS_UNDER_INSPECTION, Garment::STATUS_FROZEN,
            Garment::STATUS_DISPOSED, Garment::STATUS_RETURNED_TO_SUPPLIER,
        ];

        foreach ($illegal as $status) {
            $garment = regGarment($status, $this->main);
            $before = InventoryMovement::where('garment_id', $garment->id)->count();

            try {
                $this->service->record($garment, InventoryMovement::TYPE_RECOVERY);
                $this->fail("recovery from {$status} must be refused");
            } catch (ValidationException $e) {
                expect($e->errors()['movement'][0])->toContain('recovery');
            }

            regAssertNoWrites($garment, InventoryMovement::TYPE_RECOVERY, $status, $before);
        }
    });
});

/*
|--------------------------------------------------------------------------
| missing_report — WIDENED: in_transit|available|clearance|frozen → missing
|--------------------------------------------------------------------------
*/

describe('missing_report (the Session 7.1 widening — decision 11)', function () {
    it('reports missing from each of the FOUR legal from-statuses — the transfer path keeps in_transit, the count submission and the misplaced report add the rest', function () {
        $cases = [
            Garment::STATUS_IN_TRANSIT, 'the WF-7 transfer shortage (the Phase 3 path — kept)',
            Garment::STATUS_AVAILABLE, 'the count submission / misplaced report',
            Garment::STATUS_CLEARANCE, 'the Session 7.1 widening',
            Garment::STATUS_FROZEN, 'a frozen garment the count cannot find',
        ];

        for ($i = 0; $i < count($cases); $i += 2) {
            $status = $cases[$i];
            $garment = regGarment($status, $this->main);

            $movement = $this->service->record($garment, InventoryMovement::TYPE_MISSING_REPORT, [
                'notes' => $cases[$i + 1],
            ]);

            regAssertWrites($garment, $movement, $status, Garment::STATUS_MISSING);
            expect($movement->notes)->toBe($cases[$i + 1]);
        }
    });

    it('refuses the statuses NO missing report may start from — zero side effects', function () {
        $illegal = [
            Garment::STATUS_RESERVED, 'belongs to a transfer — the transfer shortage path owns in-flight losses',
            Garment::STATUS_SOLD, 'a sold garment belongs to a customer (returns own it)',
            Garment::STATUS_DAMAGED, 'the damage flow owns it',
            Garment::STATUS_UNDER_INSPECTION, 'Main-Branch custody owns it',
            Garment::STATUS_MISSING, 'already missing — the double report',
            Garment::STATUS_DISPOSED, 'terminal',
            Garment::STATUS_RETURNED_TO_SUPPLIER, 'with the supplier',
        ];

        for ($i = 0; $i < count($illegal); $i += 2) {
            $status = $illegal[$i];
            $garment = regGarment($status, $this->main);
            $before = InventoryMovement::where('garment_id', $garment->id)->count();

            try {
                $this->service->record($garment, InventoryMovement::TYPE_MISSING_REPORT);
                $this->fail("missing_report from {$status} must be refused ({$illegal[$i + 1]})");
            } catch (ValidationException $e) {
                expect($e->errors()['movement'][0])->toContain('missing_report');
            }

            regAssertNoWrites($garment, InventoryMovement::TYPE_MISSING_REPORT, $status, $before);
        }
    });
});

/*
|--------------------------------------------------------------------------
| transfer_cancel — the challan flow's undo: in_transit → available (2026-12-28)
|--------------------------------------------------------------------------
*/

describe('transfer_cancel (the instant-dispatch undo — owner request 2026-12-28)', function () {
    it('returns an IN-TRANSIT garment to available at the SOURCE branch, three-way', function () {
        $garment = regGarment(Garment::STATUS_IN_TRANSIT, $this->other);

        $movement = $this->service->record($garment, InventoryMovement::TYPE_TRANSFER_CANCEL, [
            'reference_type' => 'transfer_request',
            'reference_id' => 7,
            'to_branch_id' => $this->main->id,
            'notes' => 'Cancelled in transit: wrong transfer',
        ]);

        regAssertWrites($garment, $movement, Garment::STATUS_IN_TRANSIT, Garment::STATUS_AVAILABLE);
        expect($movement->reference_type)->toBe('transfer_request')
            ->and($movement->to_branch_id)->toBe($this->main->id, 'the undo lands the garment back at the source branch')
            ->and($movement->notes)->toBe('Cancelled in transit: wrong transfer');
    });

    it('refuses EVERY non-in-transit from-status with zero side effects', function () {
        $illegal = [
            Garment::STATUS_AVAILABLE, 'available stock is not on any delivery',
            Garment::STATUS_RESERVED, 'a reserved garment belongs to a pending transfer — cancel() owns it',
            Garment::STATUS_SOLD, 'a sold garment belongs to a customer',
            Garment::STATUS_DAMAGED, 'the damage flow owns it',
            Garment::STATUS_UNDER_INSPECTION, 'Main-Branch custody owns it',
            Garment::STATUS_MISSING, 'missing is already flagged — the recovery flow owns it',
            Garment::STATUS_FROZEN, 'a frozen garment belongs to an open count',
            Garment::STATUS_DISPOSED, 'disposed is terminal',
            Garment::STATUS_RETURNED_TO_SUPPLIER, 'with the supplier',
        ];

        for ($i = 0; $i < count($illegal); $i += 2) {
            $status = $illegal[$i];
            $garment = regGarment($status, $this->main);
            $before = InventoryMovement::where('garment_id', $garment->id)->count();

            try {
                $this->service->record($garment, InventoryMovement::TYPE_TRANSFER_CANCEL);
                $this->fail("transfer_cancel from {$status} must be refused ({$illegal[$i + 1]})");
            } catch (ValidationException $e) {
                expect($e->errors()['movement'][0])->toContain('transfer_cancel');
            }

            regAssertNoWrites($garment, InventoryMovement::TYPE_TRANSFER_CANCEL, $status, $before);
        }
    });
});

/*
|--------------------------------------------------------------------------
| THE DRIFT GUARD — the whole map pinned; the extension point honest
|--------------------------------------------------------------------------
*/

describe('the registry drift guard (the Phase 5 pattern)', function () {
    it('pins ALLOWED_FROM_STATUSES EXACTLY — 19 governed types, no more, no less', function () {
        $map = (new ReflectionClass(InventoryMovementService::class))
            ->getConstant('ALLOWED_FROM_STATUSES');

        expect($map)->toBe([
            InventoryMovement::TYPE_GOODS_RECEIPT => [Garment::STATUS_AVAILABLE],
            InventoryMovement::TYPE_SALE => [Garment::STATUS_AVAILABLE, Garment::STATUS_CLEARANCE],
            InventoryMovement::TYPE_RESERVATION => [Garment::STATUS_AVAILABLE],
            InventoryMovement::TYPE_RESERVATION_RELEASE => [Garment::STATUS_RESERVED],
            InventoryMovement::TYPE_TRANSFER_DISPATCH => [Garment::STATUS_RESERVED],
            // Declaration order in the constant: the instant-dispatch undo sits
            // right after dispatch (dispatch → cancel → receive).
            InventoryMovement::TYPE_TRANSFER_CANCEL => [Garment::STATUS_IN_TRANSIT],
            InventoryMovement::TYPE_TRANSFER_RECEIVE => [Garment::STATUS_IN_TRANSIT],
            InventoryMovement::TYPE_MISSING_REPORT => [
                Garment::STATUS_IN_TRANSIT,
                Garment::STATUS_AVAILABLE,
                Garment::STATUS_CLEARANCE,
                Garment::STATUS_FROZEN,
            ],
            InventoryMovement::TYPE_DAMAGE_REPORT => [
                Garment::STATUS_AVAILABLE,
                Garment::STATUS_CLEARANCE,
                Garment::STATUS_RETURNED_TO_SUPPLIER,
            ],
            InventoryMovement::TYPE_INSPECTION_START => [Garment::STATUS_DAMAGED],
            InventoryMovement::TYPE_INSPECTION_COMPLETE => [Garment::STATUS_UNDER_INSPECTION],
            InventoryMovement::TYPE_RETURN_FROM_CUSTOMER => [Garment::STATUS_SOLD],
            InventoryMovement::TYPE_RETURN_TO_SUPPLIER => [Garment::STATUS_DAMAGED, Garment::STATUS_UNDER_INSPECTION],
            InventoryMovement::TYPE_CLEARANCE_MARK => [Garment::STATUS_UNDER_INSPECTION, Garment::STATUS_DAMAGED],
            InventoryMovement::TYPE_DISPOSAL => [Garment::STATUS_DAMAGED, Garment::STATUS_UNDER_INSPECTION],
            InventoryMovement::TYPE_STOCK_COUNT_FREEZE => [Garment::STATUS_AVAILABLE, Garment::STATUS_CLEARANCE],
            InventoryMovement::TYPE_STOCK_COUNT_RELEASE => [Garment::STATUS_FROZEN],
            InventoryMovement::TYPE_STOCK_ADJUSTMENT => [
                Garment::STATUS_AVAILABLE,
                Garment::STATUS_CLEARANCE,
                Garment::STATUS_MISSING,
                Garment::STATUS_DAMAGED,
            ],
            InventoryMovement::TYPE_RECOVERY => [Garment::STATUS_MISSING],
        ], 'decision 11 — the map\'s union pinned entry by entry');
    });

    it('leaves exactly ONE known-but-ungoverned type: sale_offline (Phase 8)', function () {
        $map = (new ReflectionClass(InventoryMovementService::class))
            ->getConstant('ALLOWED_FROM_STATUSES');

        $ungoverned = array_values(array_diff(InventoryMovement::TYPES, array_keys($map)));

        expect($ungoverned)->toBe([InventoryMovement::TYPE_SALE_OFFLINE],
            'the offline-POS sync is the last extension point (Phase 8)');

        // And it still passes ungoverned — the known-type guard is NOT the
        // state machine (a known-but-unmapped type executes).
        $garment = regGarment(Garment::STATUS_AVAILABLE, $this->main);
        $movement = $this->service->record($garment, InventoryMovement::TYPE_SALE_OFFLINE, [
            'to_status' => Garment::STATUS_SOLD,
        ]);
        expect($movement->to_status)->toBe(Garment::STATUS_SOLD);
    });

    it('keeps InventoryMovement::TYPES the CLOSED 20-type vocabulary — no undeclared type added', function () {
        expect(count(InventoryMovement::TYPES))->toBe(20);
    });

    it('keeps the GarmentWriterGuard allow-list at FOUR entries — no growth', function () {
        // Re-read the guard's own allow-list helper — the same list the
        // architecture test enforces; the registry changes live INSIDE the
        // already-sanctioned service file, so the list must be identical.
        $guard = file_get_contents(base_path('tests/Unit/Architecture/GarmentWriterGuardTest.php'));

        preg_match('/function garmentWriterAllowList\(\): array\s*\{\s*return \[(.*?)\];/s', (string) $guard, $m);
        expect($m)->not->toBeEmpty('the allow-list helper is still there');

        $entries = array_values(array_filter(array_map('trim', explode("\n", $m[1])), fn ($l) => $l !== '' && str_contains($l, "'app/")));
        expect(count($entries))->toBe(4, 'the allow-list does NOT grow (docs/25 rule 11)');
        expect((string) $guard)->toContain('app/Modules/Inventory/Services/InventoryMovementService.php');
    });
});
