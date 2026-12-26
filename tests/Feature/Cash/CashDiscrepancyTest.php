<?php

/*

|--------------------------------------------------------------------------
| Session 6.4 — CashDiscrepancyService: WF-15 as a service (the honesty boundary)
|--------------------------------------------------------------------------
|
| Every acceptance criterion of docs/23 §Session 6.4 gets a named test (the
| races live in tests/Concurrency/CashDiscrepancyConcurrencyTest.php —
| RefreshDatabase's outer transaction would hide committed fixture rows
| from a second connection):
|
|  - RESOLVE CLOSING (WF-15 steps 3-4): pure documentation writes ONLY the
|    resolution fields (the admin as investigator, notes, resolved_at) and
|    ZERO ledger rows — most resolutions are documentation; the money facts
|    (opening / expected / counted / GENERATED discrepancy) are never
|    touched; `submitted` AND `investigating` resolve; zero-difference and
|    positive-discrepancy closings resolve the same way; the counting-error
|    EXPLICIT re-aligning adjustment (ONE `adjustment` row, referenced to
|    the closing, actor the admin, reasoned, balance_after + mirror exact,
|    the audit carrying the adjustment line, the event's adjustmentPosted);
|    the state guard (already resolved → named, nothing written); the
|    authority (admin ONLY — ADR-009); the validation refusals (unknown
|    decision lists the vocabulary; blank notes; an adjustment without a
|    reason / with a zero or non-numeric amount / without an account / of
|    the wrong shape) — every refusal writes nothing.
|  - RESOLVE MISMATCH: shortage_accepted with the EXPLICIT residue debit
|    (the salesperson account stops claiming money that does not exist);
|    counting_error with TWO explicit adjustments (+residue branch,
|    −residue salesperson); recovered as pure documentation; both entered
|    amounts + both confirmation timestamps never mutated; the state
|    guards (pending / matched / resolved refused by name); 6.2's receive
|    refuses the resolved handover (the terminal outcome meets its guard).
|  - READ SUPPORT: pendingResolutions (the queue's exact membership,
|    oldest-first, relations loaded); dayLedger (the SAME app-time window
|    the closing formula uses — the replay and the expected computation
|    agree; the Branch overload resolves the closing account); dayWindow's
|    named date refusal; the forward realignment (an adjustment posted by
|    a resolution is in the current day's replay and expected).
|  - THE GUARDS: the flow introduces ONLY `adjustment`; the Phase 9 email
|    anchor recorded in the CashClosingService docblock + docs/11 (the
|    structural adjustment allow-list + the no-salary policy live in
|    tests/Unit/Architecture/CashWriterGuardTest.php).
|
| Helpers are cds-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cash\Events\CashClosingDiscrepancyResolved;
use App\Modules\Cash\Events\CashHandoverMismatchResolved;
use App\Modules\Cash\Exceptions\CashClosingException;
use App\Modules\Cash\Exceptions\CashDiscrepancyException;
use App\Modules\Cash\Exceptions\CashHandoverException;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashClosing;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashClosingService;
use App\Modules\Cash\Services\CashDiscrepancyService;
use App\Modules\Cash\Services\CashHandoverService;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Cash\Services\CashQueryService;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

const CDS_DAY = '2026-12-20';

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->service = app(CashDiscrepancyService::class);
    $this->closings = app(CashClosingService::class);
    $this->handovers = app(CashHandoverService::class);
    $this->ledger = app(CashLedgerService::class);
    $this->queries = app(CashQueryService::class);

    $this->branch = Branch::where('code', 'B1')->first();
    $this->branchAccount = cdsBranchAccount($this->branch);
    $this->admin = adminUser();
});

/*
|--------------------------------------------------------------------------
| Helpers (file-local, cds-prefixed)
|--------------------------------------------------------------------------
*/

/** A second physical branch (another supervisor's drawer). */
function cdsOtherBranch(): Branch
{
    return Branch::where('code', 'B2')->first();
}

/** The online channel (no physical drawer by design). */
function cdsOnlineBranch(): Branch
{
    return Branch::where('is_online_channel', true)->first();
}

function cdsBranchAccount(Branch $branch): CashAccount
{
    return CashAccount::where('account_type', CashAccount::TYPE_BRANCH)
        ->where('branch_id', $branch->id)
        ->firstOrFail();
}

/** A back-dated ledger row — direct insert, explicit app-time performed_at, mirror kept honest. */
function cdsSeedRow(CashAccount $account, string $type, float $amount, string $performedAt, ?string $referenceType = null, ?int $referenceId = null): int
{
    $balance = round((float) $account->fresh()->current_balance + $amount, 2);

    $id = DB::table('cash_transactions')->insertGetId([
        'cash_account_id' => $account->id,
        'transaction_type' => $type,
        'amount' => $amount,
        'balance_after' => $balance,
        'reference_type' => $referenceType,
        'reference_id' => $referenceId,
        'performed_by' => (int) (DB::table('users')->min('id') ?? 1),
        'performed_at' => $performedAt,
        'notes' => 'cds seeded '.strtoupper($type),
    ]);

    CashAccount::query()->whereKey($account->id)->update(['current_balance' => $balance]);

    return $id;
}

/**
 * A REAL submitted closing with a discrepancy: the branch account carries
 * a back-dated handover_in of $expected on CDS_DAY, the supervisor counts
 * $counted — expected derives from the ledger, the discrepancy from the
 * GENERATED column.
 */
function cdsClosing(CashClosingService $closings, Branch $branch, CashAccount $branchAccount, float $expected, float $counted, ?User $supervisor = null): CashClosing
{
    if ($expected !== 0.0) {
        cdsSeedRow($branchAccount, CashTransaction::TYPE_HANDOVER_IN, $expected, CDS_DAY.' 10:00:00', 'cash_handover', 1);
    }

    $supervisor ??= supervisor($branch);

    return $closings->submit($branch, $supervisor, CDS_DAY, $counted, 'cds fixture');
}

/**
 * A REAL mismatched handover: the salesperson funded with $entered, the
 * handover initiated for $entered and received at $counted — the COUNTED
 * amount moved to the branch, the residue stays on the salesperson account
 * (decision 6).
 *
 * @return array{0: CashHandover, 1: CashAccount, 2: CashAccount, 3: User, 4: User}
 */
function cdsMismatchedHandover(CashHandoverService $handovers, CashLedgerService $ledger, Branch $branch, float $entered, float $counted): array
{
    $salesperson = salesperson($branch);
    $supervisor = supervisor($branch);

    $salespersonAccount = DB::transaction(fn () => $ledger->resolveSalespersonAccount($salesperson));

    DB::transaction(fn () => $ledger->post($salespersonAccount, CashTransaction::TYPE_OPENING_BALANCE, $entered, null, null, adminUser(), 'cds fixture opening'));

    $handover = $handovers->initiate($salesperson->fresh(), $supervisor->fresh(), $entered);
    $handovers->receive($handover->fresh(), $supervisor->fresh(), $counted, 'cds fixture count');

    return [$handover->fresh(), $salespersonAccount->fresh(), cdsBranchAccount($branch), $salesperson->fresh(), $supervisor->fresh()];
}

/** The global set of transaction types currently in the ledger. */
function cdsLedgerTypeSet(): array
{
    return CashTransaction::query()->distinct()->orderBy('transaction_type')->pluck('transaction_type')->all();
}

/** The adjustment rows a document carries. */
function cdsAdjustmentRows(string $referenceType, int $referenceId)
{
    return CashTransaction::query()
        ->where('transaction_type', CashTransaction::TYPE_ADJUSTMENT)
        ->where('reference_type', $referenceType)
        ->where('reference_id', $referenceId)
        ->orderBy('id')
        ->get();
}

/*
|--------------------------------------------------------------------------
| resolveClosing — WF-15 steps 3-4 for a daily closing
|--------------------------------------------------------------------------
*/

describe('resolveClosing — the daily closing', function () {
    it('resolves a submitted closing as PURE DOCUMENTATION: resolution fields set by the admin, money facts untouched, ZERO ledger rows, audit inside, event after commit', function () {
        $closing = cdsClosing($this->closings, $this->branch, $this->branchAccount, 500, 450);
        $before = $closing->fresh();

        Event::fake([CashClosingDiscrepancyResolved::class]);

        $rowsBefore = CashTransaction::count();

        [$resolved, $adjustments] = $this->service->resolveClosing(
            $closing->fresh(),
            $this->admin,
            'shortage_accepted',
            'Bundle of 50 missing — drawer recounted twice; the shortage is accepted.'
        );

        $row = CashClosing::query()->findOrFail($resolved->id);

        expect($adjustments)->toBe([], 'a shortage acceptance moves no money — the recorded count stands')
            ->and(CashTransaction::count())->toBe($rowsBefore, 'ZERO ledger rows')
            ->and($row->status)->toBe(CashClosing::STATUS_RESOLVED)
            ->and((int) $row->investigated_by)->toBe((int) $this->admin->id, 'docs/03 §3.10: the investigator IS the resolver (no resolved_by column on closings)')
            ->and($row->resolution_notes)->toBe('Bundle of 50 missing — drawer recounted twice; the shortage is accepted.')
            ->and($row->resolved_at)->not->toBeNull()
            // THE IMMUTABILITY: not one money fact moved.
            ->and((float) $row->opening_cash)->toBe((float) $before->opening_cash)
            ->and((float) $row->expected_closing_cash)->toBe(500.0)
            ->and((float) $row->counted_cash)->toBe(450.0)
            ->and((float) $row->discrepancy)->toBe(-50.0, 'the GENERATED fact is untouched by the resolution');

        // Audit INSIDE the transaction — a SEPARATE entry over the facts.
        $audit = AuditLog::where('action', 'cash.discrepancy.resolve')->firstOrFail();

        expect($audit->category)->toBe('cash')
            ->and($audit->reference_type)->toBe(CashTransaction::REFERENCE_TYPE_CASH_CLOSING)
            ->and((int) $audit->reference_id)->toBe((int) $row->id)
            ->and((int) $audit->user_id)->toBe((int) $this->admin->id)
            ->and((int) $audit->branch_id)->toBe((int) $this->branch->id)
            ->and($audit->reason)->toBe($row->resolution_notes)
            ->and($audit->new_values['document'])->toBe('cash_closing')
            ->and($audit->new_values['decision'])->toBe('shortage_accepted')
            ->and((float) $audit->new_values['discrepancy'])->toBe(-50.0)
            ->and($audit->new_values['adjustment_count'])->toBe(0)
            ->and($audit->new_values['adjustments'])->toBe([]);

        expect(AuditLog::where('reference_type', CashTransaction::REFERENCE_TYPE_CASH_CLOSING)->where('reference_id', $row->id)->count())->toBe(2, 'submit + resolve — the resolution is a SEPARATE audit entry');

        Event::assertDispatchedTimes(CashClosingDiscrepancyResolved::class, 1);
        Event::assertDispatched(CashClosingDiscrepancyResolved::class, fn (CashClosingDiscrepancyResolved $e) => $e->closingId === (int) $row->id
            && $e->resolvedBy === (int) $this->admin->id
            && $e->discrepancy === -50.0
            && $e->adjustmentPosted === false);
    });

    it('resolves from `investigating` as well — both WF-15 from-states', function () {
        $closing = cdsClosing($this->closings, $this->branch, $this->branchAccount, 500, 450);

        CashClosing::query()->whereKey($closing->id)->update(['status' => CashClosing::STATUS_INVESTIGATING, 'investigated_by' => $this->admin->id]);

        [$resolved] = $this->service->resolveClosing($closing->fresh(), $this->admin, 'further_action_required', 'CCTV review requested; HR informed.');

        expect($resolved->status)->toBe(CashClosing::STATUS_RESOLVED)
            ->and($resolved->resolution_notes)->toBe('CCTV review requested; HR informed.');
    });

    it('counting_error with the EXPLICIT re-aligning adjustment: ONE adjustment row — referenced, reasoned, the admin as actor, balance_after + mirror exact, the audit carrying the line, the event flagging it', function () {
        $closing = cdsClosing($this->closings, $this->branch, $this->branchAccount, 500, 450);

        expect((float) $this->branchAccount->fresh()->current_balance)->toBe(500.0);

        Event::fake([CashClosingDiscrepancyResolved::class]);

        [$resolved, $adjustments] = $this->service->resolveClosing(
            $closing->fresh(),
            $this->admin,
            'counting_error',
            'Supervisor recounted with a second person: 500.00 was in the drawer — the 50.00 was a counting error.',
            [
                ['account' => $this->branchAccount->id, 'amount' => 50, 'reason' => 'Re-align the drawer: the 50.00 counted short was present'],
            ]
        );

        $rows = cdsAdjustmentRows(CashTransaction::REFERENCE_TYPE_CASH_CLOSING, $resolved->id);

        expect($adjustments)->toHaveCount(1)
            ->and($rows)->toHaveCount(1)
            ->and($rows->first()->transaction_type)->toBe(CashTransaction::TYPE_ADJUSTMENT)
            ->and((float) $rows->first()->amount)->toBe(50.0)
            ->and((float) $rows->first()->balance_after)->toBe(550.0, 'computed UNDER the account lock')
            ->and($rows->first()->reference_type)->toBe(CashTransaction::REFERENCE_TYPE_CASH_CLOSING)
            ->and((int) $rows->first()->reference_id)->toBe((int) $resolved->id)
            ->and((int) $rows->first()->performed_by)->toBe((int) $this->admin->id)
            ->and($rows->first()->notes)->toContain('counting_error')
            ->and($rows->first()->notes)->toContain('Re-align the drawer')
            ->and((float) $this->branchAccount->fresh()->current_balance)->toBe(550.0)
            ->and((float) $this->branchAccount->fresh()->current_balance)->toBe((float) CashTransaction::where('cash_account_id', $this->branchAccount->id)->sum('amount'), 'the mirror never drifts');

        $audit = AuditLog::where('action', 'cash.discrepancy.resolve')->firstOrFail();

        expect($audit->new_values['adjustment_count'])->toBe(1)
            ->and($audit->new_values['adjustments'][0]['account_id'])->toBe((int) $this->branchAccount->id)
            ->and($audit->new_values['adjustments'][0]['account_type'])->toBe(CashAccount::TYPE_BRANCH)
            ->and((float) $audit->new_values['adjustments'][0]['amount'])->toBe(50.0)
            ->and($audit->new_values['adjustments'][0]['reason'])->toBe('Re-align the drawer: the 50.00 counted short was present')
            ->and((int) $audit->new_values['adjustments'][0]['transaction_id'])->toBe((int) $rows->first()->id)
            ->and((float) $audit->new_values['adjustments'][0]['balance_after'])->toBe(550.0);

        Event::assertDispatched(CashClosingDiscrepancyResolved::class, fn (CashClosingDiscrepancyResolved $e) => $e->adjustmentPosted === true && $e->discrepancy === -50.0);

        // The resolution never touched the facts.
        expect((float) $resolved->fresh()->counted_cash)->toBe(450.0)
            ->and((float) $resolved->fresh()->discrepancy)->toBe(-50.0);
    });

    it('a ZERO-difference closing resolves with NO ledger row — and a POSITIVE discrepancy resolves the same documentation way', function () {
        $even = cdsClosing($this->closings, $this->branch, $this->branchAccount, 500, 500);
        $excess = $this->closings->submit(cdsOtherBranch(), supervisor(cdsOtherBranch()), CDS_DAY, 30);

        $rowsBefore = CashTransaction::count();

        [$evenResolved, $evenAdjustments] = $this->service->resolveClosing($even->fresh(), $this->admin, 'further_action_required', 'Reviewed at the counter; no discrepancy to speak of.');
        [$excessResolved, $excessAdjustments] = $this->service->resolveClosing($excess->fresh(), $this->admin, 'excess_identified', 'An unrecorded 30.00 sale — the salesperson collected it; documented.');

        expect($evenAdjustments)->toBe([])
            ->and($excessAdjustments)->toBe([])
            ->and(CashTransaction::count())->toBe($rowsBefore, 'zero ledger rows from either resolution')
            ->and((float) $evenResolved->fresh()->discrepancy)->toBe(0.0)
            ->and($evenResolved->status)->toBe(CashClosing::STATUS_RESOLVED)
            ->and((float) $excessResolved->fresh()->discrepancy)->toBe(30.0)
            ->and($excessResolved->status)->toBe(CashClosing::STATUS_RESOLVED);
    });

    it('refuses an ALREADY-RESOLVED closing by name — nothing written, no second audit, no event', function () {
        $closing = cdsClosing($this->closings, $this->branch, $this->branchAccount, 500, 450);

        $this->service->resolveClosing($closing->fresh(), $this->admin, 'shortage_accepted', 'first resolution');

        Event::fake([CashClosingDiscrepancyResolved::class]);

        $rowsBefore = CashTransaction::count();

        try {
            $this->service->resolveClosing($closing->fresh(), $this->admin, 'counting_error', 'second attempt', [['account' => $this->branchAccount->id, 'amount' => 50, 'reason' => 'late']]);
            $this->fail('a second resolution must be refused');
        } catch (CashDiscrepancyException $e) {
            expect($e->getMessage())->toContain('already resolved')
                ->toContain('#'.$closing->id);
        }

        expect(CashTransaction::count())->toBe($rowsBefore, 'the refused second resolution wrote nothing — not even its adjustment')
            ->and(AuditLog::where('action', 'cash.discrepancy.resolve')->count())->toBe(1)
            ->and($closing->fresh()->resolution_notes)->toBe('first resolution');

        Event::assertNotDispatched(CashClosingDiscrepancyResolved::class);
    });

    it('refuses every NON-admin by name (ADR-009 — supervisors record, the admin resolves): branch supervisor, salesperson, online supervisor, online team — nothing written', function () {
        $closing = cdsClosing($this->closings, $this->branch, $this->branchAccount, 500, 450);

        $actors = [
            'branch supervisor' => supervisor($this->branch),
            'salesperson' => salesperson($this->branch),
            'online supervisor' => onlineSupervisor(),
            'online team' => onlineTeamMember(),
        ];

        $rowsBefore = CashTransaction::count();

        foreach ($actors as $label => $actor) {
            try {
                $this->service->resolveClosing($closing->fresh(), $actor, 'shortage_accepted', 'attempt', [['account' => $this->branchAccount->id, 'amount' => 50, 'reason' => 'x']]);
                $this->fail("{$label} must be refused");
            } catch (CashDiscrepancyException $e) {
                expect($e->getMessage())->toContain('cash.discrepancy.resolve permission');
            }
        }

        expect($closing->fresh()->status)->toBe(CashClosing::STATUS_SUBMITTED)
            ->and(CashTransaction::count())->toBe($rowsBefore)
            ->and(AuditLog::where('action', 'cash.discrepancy.resolve')->count())->toBe(0);
    });

    it('refuses the malformed inputs by name — unknown decision (vocabulary listed), blank notes, and every bad adjustment shape — writing nothing', function () {
        $closing = cdsClosing($this->closings, $this->branch, $this->branchAccount, 500, 450);
        $rowsBefore = CashTransaction::count();

        try {
            $this->service->resolveClosing($closing->fresh(), $this->admin, 'write_off', 'notes');
            $this->fail('an unknown decision must be refused');
        } catch (CashDiscrepancyException $e) {
            expect($e->getMessage())->toContain('not a closing decision')
                ->toContain('counting_error, shortage_accepted, excess_identified, further_action_required');
        }

        foreach (['', '   '] as $blank) {
            try {
                $this->service->resolveClosing($closing->fresh(), $this->admin, 'shortage_accepted', $blank);
                $this->fail('blank notes must be refused');
            } catch (CashDiscrepancyException $e) {
                expect($e->getMessage())->toContain('notes are REQUIRED');
            }
        }

        $badAdjustments = [
            'no reason' => [['account' => $this->branchAccount->id, 'amount' => 50]],
            'blank reason' => [['account' => $this->branchAccount->id, 'amount' => 50, 'reason' => '  ']],
            'zero amount' => [['account' => $this->branchAccount->id, 'amount' => 0, 'reason' => 'r']],
            'non-numeric amount' => [['account' => $this->branchAccount->id, 'amount' => 'fifty', 'reason' => 'r']],
            'missing account' => [['amount' => 50, 'reason' => 'r']],
            'unknown account' => [['account' => 999999, 'amount' => 50, 'reason' => 'r']],
            'wrong shape' => ['not-a-spec'],
        ];

        foreach ($badAdjustments as $label => $specs) {
            try {
                $this->service->resolveClosing($closing->fresh(), $this->admin, 'counting_error', 'notes', $specs);
                $this->fail("adjustments [{$label}] must be refused");
            } catch (CashDiscrepancyException $e) {
                expect($e->getMessage())->toBeString();
            }
        }

        expect($closing->fresh()->status)->toBe(CashClosing::STATUS_SUBMITTED)
            ->and(CashTransaction::count())->toBe($rowsBefore)
            ->and(AuditLog::where('action', 'cash.discrepancy.resolve')->count())->toBe(0);
    });

    it('introduces ONLY the adjustment type (the rule-11 type-set guard)', function () {
        $closing = cdsClosing($this->closings, $this->branch, $this->branchAccount, 500, 450);

        $typesBefore = cdsLedgerTypeSet();

        $this->service->resolveClosing($closing->fresh(), $this->admin, 'counting_error', 'notes', [['account' => $this->branchAccount->id, 'amount' => 50, 'reason' => 're-align']]);

        expect(array_values(array_diff(cdsLedgerTypeSet(), $typesBefore)))->toBe([CashTransaction::TYPE_ADJUSTMENT]);
    });
});

/*
|--------------------------------------------------------------------------
| resolveMismatch — WF-15 for a handover mismatch
|--------------------------------------------------------------------------
*/

describe('resolveMismatch — the handover residue', function () {
    it('shortage_accepted with the EXPLICIT residue debit: the salesperson account stops claiming money that does not exist — facts untouched, resolved_by/at set, audit + event', function () {
        [$handover, $salespersonAccount, $branchAccount] = cdsMismatchedHandover($this->handovers, $this->ledger, $this->branch, 500, 450);

        expect((float) $salespersonAccount->current_balance)->toBe(50.0, 'the residue stays on the salesperson account (decision 6)')
            ->and((float) $branchAccount->current_balance)->toBe(450.0);

        Event::fake([CashHandoverMismatchResolved::class]);

        [$resolved, $adjustments] = $this->service->resolveMismatch(
            $handover->fresh(),
            $this->admin,
            'shortage_accepted',
            'Salesperson confirms the 50.00 was lost from the till; the shortage is accepted.',
            [['account' => $salespersonAccount->id, 'amount' => -50, 'reason' => 'Shortage accepted — the residue is not real money']]
        );

        $rows = cdsAdjustmentRows(CashTransaction::REFERENCE_TYPE_CASH_HANDOVER, $resolved->id);

        expect($adjustments)->toHaveCount(1)
            ->and($rows)->toHaveCount(1)
            ->and((float) $rows->first()->amount)->toBe(-50.0)
            ->and((float) $rows->first()->balance_after)->toBe(0.0, 'the residue consumed — computed under the lock')
            ->and($rows->first()->reference_type)->toBe(CashTransaction::REFERENCE_TYPE_CASH_HANDOVER)
            ->and((int) $rows->first()->performed_by)->toBe((int) $this->admin->id)
            ->and($rows->first()->notes)->toContain('shortage_accepted')
            ->and((float) $salespersonAccount->fresh()->current_balance)->toBe(0.0)
            ->and((float) $salespersonAccount->fresh()->current_balance)->toBe((float) CashTransaction::where('cash_account_id', $salespersonAccount->id)->sum('amount'), 'mirror == ledger')
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(450.0, 'the branch drawer is untouched by a salesperson-side shortage');

        $row = $handover->fresh();

        expect($row->status)->toBe(CashHandover::STATUS_RESOLVED)
            ->and((int) $row->resolved_by)->toBe((int) $this->admin->id)
            ->and($row->resolved_at)->not->toBeNull()
            ->and($row->resolution_notes)->toBe('Salesperson confirms the 50.00 was lost from the till; the shortage is accepted.')
            // THE IMMUTABILITY — both entered amounts and both confirmations.
            ->and((float) $row->salesperson_entered_amount)->toBe(500.0)
            ->and((float) $row->supervisor_entered_amount)->toBe(450.0)
            ->and((float) $row->discrepancy_amount)->toBe(50.0)
            ->and($row->salesperson_confirmed_at->toDateTimeString())->toBe($handover->salesperson_confirmed_at->toDateTimeString())
            ->and($row->supervisor_confirmed_at->toDateTimeString())->toBe($handover->supervisor_confirmed_at->toDateTimeString());

        $audit = AuditLog::where('action', 'cash.discrepancy.resolve')->firstOrFail();

        expect($audit->reference_type)->toBe(CashTransaction::REFERENCE_TYPE_CASH_HANDOVER)
            ->and((int) $audit->reference_id)->toBe((int) $row->id)
            ->and((int) $audit->branch_id)->toBe((int) $this->branch->id)
            ->and($audit->new_values['decision'])->toBe('shortage_accepted')
            ->and((float) $audit->new_values['discrepancy_amount'])->toBe(50.0)
            ->and($audit->new_values['adjustments'][0]['account_type'])->toBe(CashAccount::TYPE_SALESPERSON)
            ->and((float) $audit->new_values['adjustments'][0]['amount'])->toBe(-50.0);

        Event::assertDispatchedTimes(CashHandoverMismatchResolved::class, 1);
        Event::assertDispatched(CashHandoverMismatchResolved::class, fn (CashHandoverMismatchResolved $e) => $e->handoverId === (int) $row->id
            && $e->resolvedBy === (int) $this->admin->id
            && $e->discrepancyAmount === 50.0
            && $e->adjustmentPosted === true);
    });

    it('counting_error with TWO explicit adjustments: +residue on the branch drawer (the money IS there) and −residue on the salesperson account — both referenced to the handover, mirrors exact', function () {
        [$handover, $salespersonAccount, $branchAccount] = cdsMismatchedHandover($this->handovers, $this->ledger, $this->branch, 500, 450);

        [$resolved, $adjustments] = $this->service->resolveMismatch(
            $handover->fresh(),
            $this->admin,
            'counting_error',
            'Supervisor miscounted: 500.00 was handed over; the drawer holds it.',
            [
                ['account' => $branchAccount->id, 'amount' => 50, 'reason' => 'The 50.00 is physically in the drawer'],
                ['account' => $salespersonAccount->id, 'amount' => -50, 'reason' => 'The un-reconciled claim is consumed'],
            ]
        );

        $rows = cdsAdjustmentRows(CashTransaction::REFERENCE_TYPE_CASH_HANDOVER, $resolved->id);

        expect($adjustments)->toHaveCount(2)
            ->and($rows->pluck('amount')->map(fn ($a) => (float) $a)->all())->toBe([50.0, -50.0], 'argument order preserved — the admin\'s two explicit specs')
            ->and((float) $branchAccount->fresh()->current_balance)->toBe(500.0)
            ->and((float) $salespersonAccount->fresh()->current_balance)->toBe(0.0)
            ->and($resolved->fresh()->status)->toBe(CashHandover::STATUS_RESOLVED);

        expect(AuditLog::where('action', 'cash.discrepancy.resolve')->firstOrFail()->new_values['adjustment_count'])->toBe(2);
    });

    it('recovered: PURE DOCUMENTATION — zero ledger rows; the residue stays wherever the later handover moved it', function () {
        [$handover, $salespersonAccount] = cdsMismatchedHandover($this->handovers, $this->ledger, $this->branch, 500, 450);

        $rowsBefore = CashTransaction::count();

        [$resolved, $adjustments] = $this->service->resolveMismatch($handover->fresh(), $this->admin, 'recovered', 'The 50.00 was handed over the next morning through a new handover.');

        expect($adjustments)->toBe([])
            ->and(CashTransaction::count())->toBe($rowsBefore)
            ->and((float) $salespersonAccount->fresh()->current_balance)->toBe(50.0, 'nothing "fixed" — the later handover\'s own legs carry the money')
            ->and($resolved->fresh()->status)->toBe(CashHandover::STATUS_RESOLVED);
    });

    it('refuses a PENDING, a MATCHED and an ALREADY-RESOLVED handover by name — nothing written', function () {
        // A pending handover (initiated only).
        $salesperson = salesperson($this->branch);
        $account = DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salesperson));
        DB::transaction(fn () => $this->ledger->post($account, CashTransaction::TYPE_OPENING_BALANCE, 300, null, null, $this->admin, 'cds fixture'));
        $pending = $this->handovers->initiate($salesperson->fresh(), supervisor($this->branch), 300);

        // A matched handover.
        [$matched] = cdsMismatchedHandover($this->handovers, $this->ledger, $this->branch, 300, 300);

        // A mismatched → resolved.
        [$mismatched] = cdsMismatchedHandover($this->handovers, $this->ledger, $this->branch, 500, 450);
        $this->service->resolveMismatch($mismatched->fresh(), $this->admin, 'recovered', 'handled later');

        $rowsBefore = CashTransaction::count();

        foreach (['pending' => $pending, 'matched' => $matched, 'resolved' => $mismatched] as $label => $document) {
            try {
                $this->service->resolveMismatch($document->fresh(), $this->admin, 'shortage_accepted', 'attempt', [['account' => $account->id, 'amount' => -1, 'reason' => 'x']]);
                $this->fail("a {$label} handover must be refused");
            } catch (CashDiscrepancyException $e) {
                expect($e->getMessage())->toContain('only a MISMATCHED handover carries a residue');
            }
        }

        expect(CashTransaction::count())->toBe($rowsBefore)
            ->and($pending->fresh()->status)->toBe(CashHandover::STATUS_PENDING)
            ->and($matched->fresh()->status)->toBe(CashHandover::STATUS_MATCHED);
    });

    it('meets 6.2: after a REAL resolution, CashHandoverService::receive refuses the handover — the terminal outcome closes the receive path', function () {
        [$handover, , , , $supervisor] = cdsMismatchedHandover($this->handovers, $this->ledger, $this->branch, 500, 450);

        $this->service->resolveMismatch($handover->fresh(), $this->admin, 'recovered', 'handled later');

        try {
            $this->handovers->receive($handover->fresh(), $supervisor, 450);
            $this->fail('a resolved handover must refuse receive');
        } catch (CashHandoverException $e) {
            expect($e->getMessage())->toContain('already resolved');
        }
    });

    it('refuses a non-admin, an unknown mismatch decision (vocabulary listed) and blank notes — writing nothing', function () {
        [$handover, $salespersonAccount] = cdsMismatchedHandover($this->handovers, $this->ledger, $this->branch, 500, 450);

        try {
            $this->service->resolveMismatch($handover->fresh(), supervisor($this->branch), 'recovered', 'notes');
            $this->fail('a supervisor must be refused');
        } catch (CashDiscrepancyException $e) {
            expect($e->getMessage())->toContain('cash.discrepancy.resolve permission');
        }

        try {
            $this->service->resolveMismatch($handover->fresh(), $this->admin, 'excess_identified', 'notes');
            $this->fail('a closing decision on a handover must be refused');
        } catch (CashDiscrepancyException $e) {
            expect($e->getMessage())->toContain('not a handover mismatch decision')
                ->toContain('counting_error, shortage_accepted, recovered, further_action_required');
        }

        try {
            $this->service->resolveMismatch($handover->fresh(), $this->admin, 'recovered', '');
            $this->fail('blank notes must be refused');
        } catch (CashDiscrepancyException $e) {
            expect($e->getMessage())->toContain('notes are REQUIRED');
        }

        expect($handover->fresh()->status)->toBe(CashHandover::STATUS_MISMATCHED)
            ->and((float) $salespersonAccount->fresh()->current_balance)->toBe(50.0);
    });
});

/*
|--------------------------------------------------------------------------
| Read support — the queue + the day replay
|--------------------------------------------------------------------------
*/

describe('read support — pendingResolutions + dayLedger', function () {
    it('pendingResolutions lists exactly the open work: non-zero closings in submitted/investigating + mismatched handovers — oldest first, relations loaded', function () {
        $open = cdsClosing($this->closings, $this->branch, $this->branchAccount, 500, 450);
        $investigating = $this->closings->submit(cdsOtherBranch(), supervisor(cdsOtherBranch()), '2026-12-21', 10);
        CashClosing::query()->whereKey($investigating->id)->update(['status' => CashClosing::STATUS_INVESTIGATING]);

        // Excluded: a zero-discrepancy closing and a resolved one.
        $even = cdsClosing($this->closings, cdsOtherBranch(), $this->queries->closingAccountFor(cdsOtherBranch()), 0, 0);
        // (the 12-20 slot for the other branch is free: expected 0, counted 0)
        $resolved = $this->closings->submit(Branch::where('code', 'B3')->first(), supervisor(Branch::where('code', 'B3')->first()), '2026-12-19', 7);
        $this->service->resolveClosing($resolved->fresh(), $this->admin, 'excess_identified', 'documented');

        // Handovers: one mismatched (listed), one pending and one matched (excluded).
        [$mismatched] = cdsMismatchedHandover($this->handovers, $this->ledger, $this->branch, 500, 450);
        $salesperson = salesperson($this->branch);
        $account = DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salesperson));
        DB::transaction(fn () => $this->ledger->post($account, CashTransaction::TYPE_OPENING_BALANCE, 300, null, null, $this->admin, 'cds fixture'));
        $this->handovers->initiate($salesperson->fresh(), supervisor($this->branch), 300);
        cdsMismatchedHandover($this->handovers, $this->ledger, $this->branch, 300, 300);

        $queue = $this->queries->pendingResolutions();

        expect($queue['closings']->pluck('id')->all())->toBe([$open->id, $investigating->id], 'oldest first by closing_date; zero-discrepancy and resolved closings never appear')
            ->and($queue['closings'][0]->relationLoaded('branch'))->toBeTrue()
            ->and($queue['closings'][0]->relationLoaded('submitter'))->toBeTrue()
            ->and($queue['handovers']->pluck('id')->all())->toBe([$mismatched->id], 'only the mismatched handover')
            ->and($queue['handovers'][0]->relationLoaded('fromUser'))->toBeTrue()
            ->and($queue['handovers'][0]->relationLoaded('toUser'))->toBeTrue();
    });

    it('dayLedger replays EXACTLY the day in the same app-time window the closing formula used — 23:50 in, 00:10 next day out — and agrees with computeExpected', function () {
        $account = $this->branchAccount;

        cdsSeedRow($account, CashTransaction::TYPE_HANDOVER_IN, 100, CDS_DAY.' 23:50:00', 'cash_handover', 1);
        cdsSeedRow($account, CashTransaction::TYPE_HANDOVER_IN, 7, '2026-12-21 00:10:00', 'cash_handover', 2);
        cdsSeedRow($account, CashTransaction::TYPE_REFUND_DISBURSEMENT, -20, CDS_DAY.' 12:00:00', 'return', 3);
        cdsSeedRow($account, CashTransaction::TYPE_HANDOVER_IN, 5, '2026-12-19 23:59:59', 'cash_handover', 4);

        $ledger = $this->queries->dayLedger($account, CDS_DAY);

        expect($ledger->pluck('amount')->map(fn ($a) => (float) $a)->all())->toBe([-20.0, 100.0], 'chronological; the midnight-boundary rows excluded on both sides')
            ->and($ledger[0]->relationLoaded('performer'))->toBeTrue();

        // The replay and the formula share ONE window definition: the replay's
        // net IS the closing's net movement for the day.
        $expected = $this->closings->computeExpected($this->branch, CDS_DAY);

        expect($expected['net_movements'])->toBe(round((float) $ledger->sum('amount'), 2))
            ->and($expected['handover_in'])->toBe(100.0)
            ->and($expected['refunds'])->toBe(20.0);

        // The Branch overload resolves the closing account; the online
        // channel resolves its online_channel account.
        expect($this->queries->dayLedger($this->branch, CDS_DAY)->count())->toBe(2)
            ->and($this->queries->closingAccountFor(cdsOnlineBranch())->account_type)->toBe(CashAccount::TYPE_ONLINE_CHANNEL)
            ->and($this->queries->dayLedger(cdsOnlineBranch(), CDS_DAY)->count())->toBe(0);
    });

    it('carries a resolution\'s adjustment into the CURRENT day\'s replay and expected — the forward realignment of a counting error', function () {
        $closing = cdsClosing($this->closings, $this->branch, $this->branchAccount, 500, 450);
        $today = now()->toDateString();

        $this->service->resolveClosing($closing->fresh(), $this->admin, 'counting_error', 'the 50.00 was present', [['account' => $this->branchAccount->id, 'amount' => 50, 'reason' => 're-align']]);

        $replay = $this->queries->dayLedger($this->branch, $today);
        $expected = $this->closings->computeExpected($this->branch, $today);

        expect($replay->where('transaction_type', CashTransaction::TYPE_ADJUSTMENT)->count())->toBe(1, 'the correction is a REAL ledger row stamped at the correction time — in the current day\'s window')
            ->and($expected['credits'][CashTransaction::TYPE_ADJUSTMENT] ?? 0)->toBe(50.0)
            ->and($expected['opening_cash'])->toBe(450.0, 'the previous closing\'s counted truth carries forward')
            ->and($expected['expected_closing_cash'])->toBe(500.0, '450 opening + 50 adjustment — the drawer\'s real cash');
    });

    it('dayWindow refuses a malformed or overflow date with the named message; closingAccountFor names a branch without a closing account', function () {
        try {
            $this->queries->dayWindow('2026-02-31');
            $this->fail('an overflow date must be refused');
        } catch (CashClosingException $e) {
            expect($e->getMessage())->toContain('not a real calendar day');
        }

        $accountless = Branch::factory()->create(['is_online_channel' => false, 'code' => 'ZZ']);

        try {
            $this->queries->closingAccountFor($accountless);
            $this->fail('a branch without a closing account must be named');
        } catch (CashClosingException $e) {
            expect($e->getMessage())->toContain('no branch cash account');
        }
    });
});

/*
|--------------------------------------------------------------------------
| The Phase 9 anchor (rule 10)
|--------------------------------------------------------------------------
*/

describe('the @deferred(Phase 9) anchor — WF-14 step 9\'s scheduled cash report email', function () {
    it('is recorded in the CashClosingService docblock AND the roadmap (docs/11 Phase 9)', function () {
        $source = file_get_contents(app_path('Modules/Cash/Services/CashClosingService.php'));

        expect($source)->toContain('@deferred(Phase 9)')
            ->and($source)->toContain('scheduled daily cash report email');

        $roadmap = file_get_contents(base_path('docs/11-development-roadmap.md'));

        expect($roadmap)->toContain('@deferred(Phase 9)')
            ->and($roadmap)->toContain('CashClosingSubmitted');
    });
});
