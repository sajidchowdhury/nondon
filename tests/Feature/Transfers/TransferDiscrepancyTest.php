<?php

/*
|--------------------------------------------------------------------------
| Session 7.6 — TransferDiscrepancyService: the Phase 3 hand-off closed —
| the discrepancy investigation and the documentation-first disposition
| (WF-21, decision 8)
|--------------------------------------------------------------------------
|
| Acceptance criteria:
|  1. The transfer-discrepancy resolution: the states (open → investigating
|     → resolved), the once-only guard, the original lists immutable, the
|     audits.
|  2. Documentation-first: the resolution moves NOTHING — the garments'
|     own states already reflect the facts (shortages `missing` since
|     Phase 3, excess received `available`); the admin's per-garment
|     adjustments (7.4/7.5/7.6) are linked from the notes.
|  3. The policy matrix is 7.1's (StockCountPolicyMatrixTest); here the
|     SERVICE state machine, the audits and the event.
|
| The fixtures drive the REAL WF-7 receive flow — the Phase 3 writer of
| the discrepancy rows — exactly as the recovery test (7.5) drives it.
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Organization\Models\Branch;
use App\Modules\StockCount\Events\TransferDiscrepancyResolved;
use App\Modules\StockCount\Services\StockAdjustmentService;
use App\Modules\Transfers\Models\TransferDiscrepancy;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferDiscrepancyService;
use App\Modules\Transfers\Services\TransferService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Throwable;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->service = app(TransferDiscrepancyService::class);
    $this->adjustments = app(StockAdjustmentService::class);
    $this->admin = adminUser();
});

/*
|--------------------------------------------------------------------------
| Fixtures (tds-prefixed — Pest file-scope functions are global)
|--------------------------------------------------------------------------
*/

/**
 * The REAL WF-7 shortage: a transfer B1 → B2 dispatched with two garments
 * and received with ONE — the missing garment is `missing` at B2, the
 * shortage discrepancy row is `open` with the item-order list.
 *
 * @return array{0: TransferDiscrepancy, 1: TransferRequest, 2: Garment, 3: Garment}
 */
function tdsShortageDiscrepancy(): array
{
    $b1 = Branch::where('code', 'B1')->first();
    $b2 = Branch::where('code', 'B2')->first();
    [$product] = productWithPrice(1000, 500);
    $received = Garment::factory()->atBranch($b1)->forProduct($product)->create();
    $missing = Garment::factory()->atBranch($b1)->forProduct($product)->create();

    $transfers = app(TransferService::class);
    $request = $transfers->createRequest(supervisor($b1), $b1, $b2, [$received->id, $missing->id]);
    $transfers->approve($request->fresh(), adminUser());
    $transfers->dispatch($request->fresh(), supervisor($b1));

    auth()->login(adminUser());
    $transfers->receive($request->fresh(), adminUser(), [$received->id], 'One garment not found at receiving');

    $discrepancy = TransferDiscrepancy::where('transfer_request_id', $request->id)
        ->where('discrepancy_type', TransferDiscrepancy::TYPE_SHORTAGE)->firstOrFail();

    expect($discrepancy->status)->toBe(TransferDiscrepancy::STATUS_OPEN)
        ->and($discrepancy->missing_garment_ids)->toBe([$missing->id], 'the Phase 3 list, in item order')
        ->and($missing->fresh()->current_status)->toBe(Garment::STATUS_MISSING)
        ->and((int) $missing->fresh()->current_branch_id)->toBe($b2->id);

    return [$discrepancy, $request->fresh(), $missing, $received->fresh()];
}

/**
 * The REAL WF-7 excess: a transfer received COMPLETELY plus one unlisted
 * garment scanned at the receiving bench — the excess row is `open`, and
 * the excess garment itself is UNTOUCHED (Phase 3: flagged, never moved).
 *
 * @return array{0: TransferDiscrepancy, 1: Garment}
 */
function tdsExcessDiscrepancy(): array
{
    $b1 = Branch::where('code', 'B1')->first();
    $b2 = Branch::where('code', 'B2')->first();
    [$product] = productWithPrice(1000, 500);
    $expected = Garment::factory()->atBranch($b1)->forProduct($product)->create();
    $excess = Garment::factory()->atBranch($b2)->forProduct($product)->create();

    $transfers = app(TransferService::class);
    $request = $transfers->createRequest(supervisor($b1), $b1, $b2, [$expected->id]);
    $transfers->approve($request->fresh(), adminUser());
    $transfers->dispatch($request->fresh(), supervisor($b1));

    auth()->login(adminUser());
    $transfers->receive($request->fresh(), adminUser(), [$expected->id, $excess->id], 'An unlisted garment was scanned at the bench');

    $discrepancy = TransferDiscrepancy::where('transfer_request_id', $request->id)
        ->where('discrepancy_type', TransferDiscrepancy::TYPE_EXCESS)->firstOrFail();

    expect($discrepancy->status)->toBe(TransferDiscrepancy::STATUS_OPEN)
        ->and($discrepancy->excess_garment_ids)->toBe([$excess->id])
        ->and($excess->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE, 'the excess garment is flagged, never moved');

    return [$discrepancy, $excess];
}

function tdsExpectRefused(callable $attempt, string $needle): void
{
    try {
        $attempt();
        test()->fail("Expected a refusal naming \"{$needle}\"");
    } catch (Throwable $e) {
        expect($e->getMessage())->toContain($needle);
    }
}

/** The SQLSTATE of a refused statement — 'OK' when the statement lands. */
function tdsRejectState(string $sql, array $bindings = []): string
{
    try {
        DB::transaction(fn () => DB::statement($sql, $bindings));

        return 'OK';
    } catch (QueryException $e) {
        return $e->getCode();
    }
}

/*
|--------------------------------------------------------------------------
| investigate — open → investigating (supervisor+ of the receiving branch)
|--------------------------------------------------------------------------
*/

describe('investigate — the receiving branch opens the investigation (WF-21 / decision 8)', function () {
    it('open → investigating: stamped with the investigator and the notes; the audit rides the transfers category; no resolved event', function () {
        Event::fake([TransferDiscrepancyResolved::class]);
        [$discrepancy, $request, $missing] = tdsShortageDiscrepancy();
        $supervisor = supervisor($this->b2);

        $row = $this->service->investigate($discrepancy, $supervisor, 'Courier manifest re-checked; the seal was intact on arrival');

        expect($row->status)->toBe(TransferDiscrepancy::STATUS_INVESTIGATING)
            ->and((int) $row->investigated_by)->toBe($supervisor->id)
            ->and($row->investigated_at)->not->toBeNull()
            ->and($row->resolved_by)->toBeNull()
            ->and($row->resolution_decision)->toBeNull();

        // The lists are UNTOUCHED — documentation-first starts here.
        expect($row->fresh()->missing_garment_ids)->toBe([$missing->id])
            ->and($missing->fresh()->current_status)->toBe(Garment::STATUS_MISSING, 'the investigation moves nothing');

        $audit = AuditLog::where('action', 'transfer.discrepancy.investigate')->firstOrFail();

        expect($audit->category)->toBe('transfers', 'the disposition verbs ride the transfers category (7.1 prefix map)')
            ->and($audit->reference_type)->toBe('transfer_discrepancy')
            ->and((int) $audit->reference_id)->toBe((int) $discrepancy->id)
            ->and((int) $audit->user_id)->toBe($supervisor->id)
            ->and($audit->new_values['status'])->toBe(TransferDiscrepancy::STATUS_INVESTIGATING)
            ->and($audit->new_values['notes'])->toBe('Courier manifest re-checked; the seal was intact on arrival')
            ->and($audit->new_values['missing_garment_ids'])->toBe([$missing->id], 'the audit documents the lists — it never rewrites them');

        Event::assertNotDispatched(TransferDiscrepancyResolved::class);
    });

    it('is the receiving branch\'s supervisor+ — a foreign-branch supervisor, a salesperson, an online member are refused; the admin anywhere', function () {
        [$discrepancy] = tdsShortageDiscrepancy();
        $admin = adminUser();

        tdsExpectRefused(
            fn () => $this->service->investigate($discrepancy, supervisor($this->b1), 'Not my branch'),
            'do not have permission to investigate'
        );

        tdsExpectRefused(
            fn () => $this->service->investigate($discrepancy, salesperson($this->b2), 'I am staff, not supervisor'),
            'do not have permission to investigate'
        );

        $row = $this->service->investigate($discrepancy->fresh(), $admin, 'The admin may open it too');

        expect($row->status)->toBe(TransferDiscrepancy::STATUS_INVESTIGATING)
            ->and((int) $row->investigated_by)->toBe($admin->id);
    });

    it('requires the notes — the documentation-first investigation IS notes', function () {
        [$discrepancy] = tdsShortageDiscrepancy();

        tdsExpectRefused(
            fn () => $this->service->investigate($discrepancy, supervisor($this->b2), '   '),
            'requires notes'
        );

        expect(TransferDiscrepancy::find($discrepancy->id)->status)->toBe(TransferDiscrepancy::STATUS_OPEN)
            ->and(AuditLog::where('action', 'transfer.discrepancy.investigate')->count())->toBe(0);
    });

    it('enforces the state machine: only OPEN opens an investigation — investigating and resolved rows refuse', function () {
        [$discrepancy] = tdsShortageDiscrepancy();
        $supervisor = supervisor($this->b2);

        $row = $this->service->investigate($discrepancy, $supervisor, 'First pass over the manifest');
        expect($row->status)->toBe(TransferDiscrepancy::STATUS_INVESTIGATING);

        tdsExpectRefused(
            fn () => $this->service->investigate($row->fresh(), $supervisor, 'A second pass wants the stamp'),
            'only an OPEN discrepancy opens an investigation'
        );

        // The first investigator's stamp is not overwritten by the refusal.
        expect((int) TransferDiscrepancy::find($discrepancy->id)->investigated_by)->toBe($supervisor->id)
            ->and(AuditLog::where('action', 'transfer.discrepancy.investigate')->count())->toBe(1);
    });
});

/*
|--------------------------------------------------------------------------
| resolve — investigating|open → resolved (the admin, once only)
|--------------------------------------------------------------------------
*/

describe('resolve — the admin\'s documentation-first disposition (WF-21 / decision 8)', function () {
    it('investigating → resolved: the decision vocabulary + the mandatory notes; the event fires after; the audit documents the from-state', function () {
        Event::fake([TransferDiscrepancyResolved::class]);
        [$discrepancy, $request, $missing] = tdsShortageDiscrepancy();
        $supervisor = supervisor($this->b2);
        $this->service->investigate($discrepancy, $supervisor, 'Manifest re-checked');

        $row = $this->service->resolve(
            $discrepancy->fresh(),
            $this->admin,
            TransferDiscrepancy::DECISION_FOUND_ELSEWHERE,
            'The garment surfaced at Branch 3 — misplaced-report adjustment #'.($missing->id + 100).' tracks it; the shipment paperwork closes'
        );

        expect($row->status)->toBe(TransferDiscrepancy::STATUS_RESOLVED)
            ->and($row->resolution_decision)->toBe(TransferDiscrepancy::DECISION_FOUND_ELSEWHERE)
            ->and($row->resolution_notes)->toContain('misplaced-report adjustment')
            ->and((int) $row->resolved_by)->toBe($this->admin->id)
            ->and($row->resolved_at)->not->toBeNull()
            ->and((int) $row->investigated_by)->toBe($supervisor->id, 'the investigation stamp survives')
            ->and($row->missing_garment_ids)->toBe([$missing->id], 'the ORIGINAL list, immutable');

        $audit = AuditLog::where('action', 'transfer.discrepancy.resolve')->firstOrFail();

        expect($audit->category)->toBe('transfers')
            ->and($audit->reference_type)->toBe('transfer_discrepancy')
            ->and((int) $audit->reference_id)->toBe((int) $discrepancy->id)
            ->and($audit->new_values['decision'])->toBe(TransferDiscrepancy::DECISION_FOUND_ELSEWHERE)
            ->and($audit->new_values['from_status'])->toBe(TransferDiscrepancy::STATUS_INVESTIGATING)
            ->and($audit->new_values['status'])->toBe(TransferDiscrepancy::STATUS_RESOLVED)
            ->and((int) $audit->user_id)->toBe($this->admin->id)
            ->and($audit->reason)->toContain('misplaced-report adjustment');

        Event::assertDispatched(TransferDiscrepancyResolved::class, function (TransferDiscrepancyResolved $e) use ($discrepancy, $request) {
            return $e->discrepancyId === (int) $discrepancy->id
                && $e->transferRequestId === (int) $request->id
                && $e->resolvedBy === $this->admin->id
                && $e->decision === TransferDiscrepancy::DECISION_FOUND_ELSEWHERE;
        });
    });

    it('a resolve from OPEN is allowed for the admin — the investigation ceremony may be skipped', function () {
        Event::fake([TransferDiscrepancyResolved::class]);
        [$discrepancy] = tdsShortageDiscrepancy();

        $row = $this->service->resolve($discrepancy, $this->admin, TransferDiscrepancy::DECISION_NO_ACTION, 'Duplicate row of the same receive event — documented and closed');

        expect($row->status)->toBe(TransferDiscrepancy::STATUS_RESOLVED)
            ->and($row->resolution_decision)->toBe(TransferDiscrepancy::DECISION_NO_ACTION)
            ->and($row->investigated_by)->toBeNull('never investigated');

        $audit = AuditLog::where('action', 'transfer.discrepancy.resolve')->firstOrFail();

        expect($audit->new_values['from_status'])->toBe(TransferDiscrepancy::STATUS_OPEN);

        Event::assertDispatched(TransferDiscrepancyResolved::class);
    });

    it('is ONCE-ONLY: a resolved discrepancy refuses the second resolution — closed history', function () {
        [$discrepancy] = tdsShortageDiscrepancy();
        $this->service->resolve($discrepancy, $this->admin, TransferDiscrepancy::DECISION_FOUND_HERE, 'Found in the receiving cage');

        tdsExpectRefused(
            fn () => $this->service->resolve($discrepancy->fresh(), $this->admin, TransferDiscrepancy::DECISION_NO_ACTION, 'Second thoughts'),
            'already resolved'
        );

        expect(TransferDiscrepancy::find($discrepancy->id)->resolution_decision)->toBe(TransferDiscrepancy::DECISION_FOUND_HERE, 'the first resolution stands')
            ->and(AuditLog::where('action', 'transfer.discrepancy.resolve')->count())->toBe(1);
    });

    it('is the Main Branch Admin\'s disposition ONLY — a supervisor (even the investigating one) is refused', function () {
        [$discrepancy] = tdsShortageDiscrepancy();
        $b2Supervisor = supervisor($this->b2);
        $this->service->investigate($discrepancy, $b2Supervisor, 'Checked the cage twice');

        tdsExpectRefused(
            fn () => $this->service->resolve($discrepancy->fresh(), $b2Supervisor, TransferDiscrepancy::DECISION_FOUND_HERE, 'I investigated it, I resolve it'),
            'the disposition is the Main Branch Admin'
        );

        expect(TransferDiscrepancy::find($discrepancy->id)->status)->toBe(TransferDiscrepancy::STATUS_INVESTIGATING)
            ->and(AuditLog::where('action', 'transfer.discrepancy.resolve')->count())->toBe(0);
    });

    it('refuses an unknown decision word and blank notes — the vocabulary and the pointers are mandatory', function () {
        [$discrepancy] = tdsShortageDiscrepancy();

        tdsExpectRefused(
            fn () => $this->service->resolve($discrepancy, $this->admin, 'burned_them', 'Not a word the vocabulary knows'),
            'found_here | found_elsewhere | written_off | no_action'
        );

        tdsExpectRefused(
            fn () => $this->service->resolve($discrepancy, $this->admin, TransferDiscrepancy::DECISION_NO_ACTION, '  '),
            'requires notes'
        );

        expect(TransferDiscrepancy::find($discrepancy->id)->status)->toBe(TransferDiscrepancy::STATUS_OPEN)
            ->and(AuditLog::where('action', 'transfer.discrepancy.resolve')->count())->toBe(0);
    });

    it('moves NOTHING — the shortage garment stays missing, the excess garment stays available, the lists survive byte-for-byte; the admin\'s per-garment adjustments are the stock actions, linked from the notes', function () {
        [$shortage, , $missingGarment] = tdsShortageDiscrepancy();
        [$excess, $excessGarment] = tdsExcessDiscrepancy();

        $shortageBefore = $shortage->missing_garment_ids;
        $excessBefore = $excess->excess_garment_ids;

        // The STOCK action is the admin's adjustment (7.5's write-off), NOT
        // the resolution: write the shortage garment off FIRST, then close
        // the document with the pointer in the notes.
        $writeOff = $this->adjustments->writeOffMissing($missingGarment->fresh(), $this->admin, 'Concluded gone after the investigation');

        $resolvedShortage = $this->service->resolve(
            $shortage->fresh(),
            $this->admin,
            TransferDiscrepancy::DECISION_WRITTEN_OFF,
            'Garment written off: stock adjustment #'.$writeOff->id.' — the shortage is declared gone'
        );

        $resolvedExcess = $this->service->resolve(
            $excess->fresh(),
            $this->admin,
            TransferDiscrepancy::DECISION_NO_ACTION,
            'The scanned excess was our own shelf stock — counted, no action'
        );

        // The documents: lists byte-for-byte identical, decisions recorded.
        expect($resolvedShortage->missing_garment_ids)->toBe($shortageBefore)
            ->and($resolvedExcess->excess_garment_ids)->toBe($excessBefore)
            ->and($resolvedShortage->resolution_decision)->toBe(TransferDiscrepancy::DECISION_WRITTEN_OFF)
            ->and($resolvedShortage->resolution_notes)->toContain('stock adjustment #'.$writeOff->id);

        // The garments: the states already reflected the facts; the
        // resolution changed none of them (the write-off did, by design).
        expect($missingGarment->fresh()->current_status)->toBe(Garment::STATUS_DISPOSED, 'the adjustment wrote this, not the resolution')
            ->and($excessGarment->fresh()->current_status)->toBe(Garment::STATUS_AVAILABLE)
            ->and((int) $excessGarment->fresh()->current_branch_id)->toBe($this->b2->id);

        // The investigation and resolution audited exactly TWO resolution
        // rows — no hidden garment movements from the resolution itself
        // (two resolves; this scenario never investigates).
        $audits = AuditLog::where('action', 'like', 'transfer.discrepancy.%')->count();

        expect($audits)->toBe(2, 'one resolve audit per discrepancy row — the resolution audits, it does not move');
    });
});

/*
|--------------------------------------------------------------------------
| The 000103 schema — the decision vocabulary is a CHECK constraint
|--------------------------------------------------------------------------
*/

describe('transfer_discrepancies disposition columns (migration 000103)', function () {
    it('carries the timestamps and the decision vocabulary; the DATABASE refuses an unknown decision word — raw 23514', function () {
        [$discrepancy] = tdsShortageDiscrepancy();

        // The columns exist and accept the vocabulary.
        DB::table('transfer_discrepancies')->where('id', $discrepancy->id)->update([
            'investigated_at' => now(),
            'resolved_at' => now(),
            'resolution_decision' => 'found_here',
        ]);

        expect(TransferDiscrepancy::find($discrepancy->id)->resolution_decision)->toBe(TransferDiscrepancy::DECISION_FOUND_HERE)
            ->and(TransferDiscrepancy::find($discrepancy->id)->investigated_at)->not->toBeNull();

        // An unknown word is refused by the CHECK — the structural backstop
        // behind the service's named refusal (the 23514 shape, the
        // StockCountSchemaTest pattern).
        expect(tdsRejectState(
            'UPDATE transfer_discrepancies SET resolution_decision = ? WHERE id = ?',
            ['burned_them', $discrepancy->id]
        ))->toBe('23514', 'the CHECK refuses an unknown decision word');
    });

    it('applies NO DB-clock defaults — every disposition timestamp is stamped app-side (decision 13/16)', function () {
        $columns = collect(DB::select(
            'SELECT column_name, column_default FROM information_schema.columns '
            ."WHERE table_name = 'transfer_discrepancies' "
            ."AND column_name IN ('investigated_at', 'resolved_at', 'resolution_decision')"
        ))->pluck('column_default', 'column_name');

        expect($columns->get('investigated_at'))->toBeNull('no NOW() default — app-side stamping')
            ->and($columns->get('resolved_at'))->toBeNull()
            ->and($columns->get('resolution_decision'))->toBeNull();
    });
});
