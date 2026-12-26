<?php

/*
|--------------------------------------------------------------------------
| Session 6.2 — CashHandoverService: WF-13 end-to-end as a service
|--------------------------------------------------------------------------
|
| Every acceptance criterion of docs/23 §Session 6.2 gets a named test
| (the races live in tests/Concurrency/CashHandoverConcurrencyTest.php —
| the 3.12/6.1 split: RefreshDatabase's outer transaction would hide
| committed fixture rows from a second connection):
|
|  - INITIATE (WF-13 step 1): the pending row with the entered amount +
|    the addressed receiver + app-side stamps; lazy provisioning
|    (decision 8); the custody rule refusal (amount > balance — BOTH
|    amounts named, decision 6); positive-amount refusal; self-address
|    refusal; cross-branch receiver refusal; branch-less actor refusal;
|    inactive-account refusal; missing-branch-account refusal; the
|    handover.initiate audit INSIDE the transaction; the
|    CashHandoverInitiated event AFTER the commit (partial Event::fake —
|    AuditableEvent stays real so the audit rows still write).
|  - RECEIVE MATCHED (WF-13 step 3): the two-leg ledger EXACTNESS
|    (types + amounts + references + balance_after, one shared
|    cash_handover reference), mirror == sum(ledger) on BOTH accounts,
|    the receive facts written once, resolution fields untouched, the
|    handover.complete audit with the two-leg payload, the
|    CashHandoverCompleted event, and the rule-11 TYPE-SET guard (the
|    flow writes ONLY handover_out + handover_in — the
|    CourierSettlementTest :709 pattern).
|  - RECEIVE MISMATCHED (WF-13 step 4): the COUNTED amount moves (the
|    literal step 4d), the residual STAYS on the salesperson account
|    (decision 6 — asserted), the discrepancy is the GENERATED column's
|    fact, the supervisor note lands in the audit reason + the ledger
|    notes, handover.mismatch audit, the completed event fires on this
|    path too.
|  - STATE MACHINE: double-receive refused (named state),
|    receive-after-resolve refused, self-confirmation refused,
|    non-designated receiver refused, zero/negative counted refused,
|    moved-assignment receiver refused.
|  - THE CUSTODY RE-VALIDATION (decision 6, feature-level): a balance
|    moved BELOW the counted amount since initiate refuses under the
|    lock with both amounts named and writes NOTHING; a balance moved
|    ABOVE completes.
|  - CashQueryService (deliverable 4): salespersonBalance (0.0 before
|    first touch, provisioning NOTHING on a read), branchAccountsSummary
|    (drawer + the branch's users' salesperson rows + not-yet-handed-
|    over), the §3.5 read-scoping (no cross-branch leakage — tested),
|    the documented NULL drawer on the online channel.
|
| Helpers are chv-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cash\Events\CashHandoverCompleted;
use App\Modules\Cash\Events\CashHandoverInitiated;
use App\Modules\Cash\Exceptions\CashHandoverException;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Cash\Models\CashTransaction;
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

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->service = app(CashHandoverService::class);
    $this->ledger = app(CashLedgerService::class);
    $this->queries = app(CashQueryService::class);

    $this->branch = Branch::where('is_online_channel', false)->orderBy('id')->first();
    $this->otherBranch = Branch::where('is_online_channel', false)->where('id', '!=', $this->branch->id)->orderBy('id')->first();
    $this->online = Branch::where('is_online_channel', true)->first();

    $this->branchAccount = CashAccount::where('account_type', CashAccount::TYPE_BRANCH)
        ->where('branch_id', $this->branch->id)
        ->firstOrFail();
});

/*
|--------------------------------------------------------------------------
| Helpers (file-local, chv-prefixed)
|--------------------------------------------------------------------------
*/

/**
 * Fund an account the honest way — an opening_balance row + mirror via
 * the REAL ledger service (every unit of balance has a ledger row).
 */
function chvFund(CashLedgerService $ledger, CashAccount $account, float $amount): void
{
    DB::transaction(fn () => $ledger->post(
        $account,
        CashTransaction::TYPE_OPENING_BALANCE,
        $amount,
        null,
        null,
        adminUser(),
        'test opening balance'
    ));

    $account->refresh();
}

/**
 * The complete handover fixture: a funded salesperson, a same-branch
 * supervisor, and a REAL initiated handover through the real service.
 *
 * @return array{0: CashHandover, 1: User, 2: User, 3: CashAccount}
 */
function chvHandoverFixture(CashHandoverService $service, CashLedgerService $ledger, Branch $branch, float $openingBalance, float $enteredAmount, ?string $notes = null): array
{
    $salesperson = salesperson($branch);
    $supervisor = supervisor($branch);

    $account = DB::transaction(fn () => $ledger->resolveSalespersonAccount($salesperson));

    if ($openingBalance > 0) {
        chvFund($ledger, $account, $openingBalance);
    }

    $handover = $service->initiate($salesperson, $supervisor, $enteredAmount, $notes);

    return [$handover->fresh(), $salesperson->fresh(), $supervisor->fresh(), $account->fresh()];
}

/** The salesperson account for a user (the lazily provisioned row). */
function chvSalespersonAccount(User $user): CashAccount
{
    return CashAccount::where('account_type', CashAccount::TYPE_SALESPERSON)
        ->where('user_id', $user->id)
        ->firstOrFail();
}

/** The branch-type account for a branch. */
function chvBranchAccount(Branch $branch): CashAccount
{
    return CashAccount::where('account_type', CashAccount::TYPE_BRANCH)
        ->where('branch_id', $branch->id)
        ->firstOrFail();
}

/** The global set of transaction types currently in the ledger. */
function chvLedgerTypeSet(): array
{
    return CashTransaction::query()->distinct()->orderBy('transaction_type')->pluck('transaction_type')->all();
}

/*
|--------------------------------------------------------------------------
| initiate — WF-13 step 1
|--------------------------------------------------------------------------
*/

describe('initiate — WF-13 step 1 (the salesperson hands over)', function () {
    it('creates the pending row: entered amount, addressed receiver, app-side stamps, untouched resolution fields', function () {
        $salesperson = salesperson($this->branch);
        $supervisor = supervisor($this->branch);
        chvFund($this->ledger, DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salesperson)), 400);

        $handover = $this->service->initiate($salesperson, $supervisor, 400, 'end of morning');

        $row = $handover->fresh();
        expect($row->status)->toBe(CashHandover::STATUS_PENDING)
            ->and((float) $row->salesperson_entered_amount)->toBe(400.0)
            ->and((float) $row->supervisor_entered_amount)->toBe(0.0, 'the documented pending placeholder (000095)')
            ->and((int) $row->from_user_id)->toBe($salesperson->id)
            ->and((int) $row->to_user_id)->toBe($supervisor->id, 'the ADDRESSED receiver — written once at initiate')
            ->and((int) $row->branch_id)->toBe($this->branch->id)
            ->and($row->salesperson_confirmed_at)->not->toBeNull('the salesperson confirmed the amount at initiation')
            ->and($row->created_at)->not->toBeNull('stamped APP-SIDE (decision 16)')
            ->and($row->resolution_notes)->toBeNull('the resolution fields belong to 6.4')
            ->and($row->resolved_by)->toBeNull()
            ->and($row->resolved_at)->toBeNull()
            ->and((float) $row->discrepancy_amount)->toBe(400.0, 'GENERATED: entered(400) - supervisor placeholder(0) — never read on a pending row');
    });

    it('provisions the salesperson account on initiate — and a REFUSED initiate rolls the provisioning back with its transaction', function () {
        $salesperson = salesperson($this->branch);

        expect(CashAccount::where('account_type', CashAccount::TYPE_SALESPERSON)->where('user_id', $salesperson->id)->exists())->toBeFalse();

        // First touch, nothing to hand over: the custody rule refuses AND
        // the whole initiate transaction rolls back — the lazily
        // provisioned account leaves NO trace with it (no partial state,
        // ever).
        try {
            $this->service->initiate($salesperson, supervisor($this->branch), 100);
            $this->fail('an unfunded first initiate must refuse');
        } catch (CashHandoverException $e) {
            expect($e->getMessage())->toContain('100.00');
        }

        expect(CashAccount::where('account_type', CashAccount::TYPE_SALESPERSON)->where('user_id', $salesperson->id)->exists())
            ->toBeFalse('the lazy provisioning rolled back with the refused transaction');

        // The funded successful initiate resolves the same lazy account —
        // which carries the exact decision-8 shape.
        $account = DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salesperson));
        chvFund($this->ledger, $account, 400);

        $this->service->initiate($salesperson->fresh(), supervisor($this->branch), 400);

        $account = chvSalespersonAccount($salesperson);

        expect($account->account_type)->toBe(CashAccount::TYPE_SALESPERSON)
            ->and((int) $account->user_id)->toBe($salesperson->id)
            ->and($account->branch_id)->toBeNull('the salesperson account carries NO branch — the attribution lives on the user (decision 8)')
            ->and($account->is_active)->toBeTrue()
            ->and((float) $account->current_balance)->toBe(400.0, 'a PENDING handover moves no money — the balance waits for the receive');
    });

    it('refuses a zero or negative amount with the named message, writing nothing', function () {
        $salesperson = salesperson($this->branch);
        $supervisor = supervisor($this->branch);

        foreach ([0.0, -50.0] as $bad) {
            try {
                $this->service->initiate($salesperson, $supervisor, $bad);
                $this->fail("amount {$bad} must be refused");
            } catch (CashHandoverException $e) {
                expect($e->getMessage())->toContain('POSITIVE');
            }
        }

        expect(CashHandover::count())->toBe(0)
            ->and(AuditLog::where('action', 'handover.initiate')->count())->toBe(0, 'a refused initiate leaves no audit row');
    });

    it('refuses an amount exceeding the balance — the custody rule (decision 6), naming BOTH amounts', function () {
        $salesperson = salesperson($this->branch);
        $supervisor = supervisor($this->branch);
        chvFund($this->ledger, DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salesperson)), 300);

        try {
            $this->service->initiate($salesperson, $supervisor, 400);
            $this->fail('the custody rule must refuse 400.00 against 300.00');
        } catch (CashHandoverException $e) {
            expect($e->getMessage())->toContain('400.00')
                ->and($e->getMessage())->toContain('300.00')
                ->and($e->getMessage())->toContain('you do not hold');
        }

        expect(CashHandover::count())->toBe(0)
            ->and((float) chvSalespersonAccount($salesperson)->current_balance)->toBe(300.0, 'the balance is untouched by a refusal');
    });

    it('refuses the first initiate against a ZERO balance (nothing to hand over — no sales yet)', function () {
        $salesperson = salesperson($this->branch);

        try {
            $this->service->initiate($salesperson, supervisor($this->branch), 100);
            $this->fail('an unfunded account must refuse');
        } catch (CashHandoverException $e) {
            expect($e->getMessage())->toContain('0.00')
                ->toContain('100.00');
        }
    });

    it('refuses a self-addressed handover (the dual-confirmation pair starts at initiation)', function () {
        $salesperson = salesperson($this->branch);
        chvFund($this->ledger, DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salesperson)), 200);

        try {
            $this->service->initiate($salesperson, $salesperson, 200);
            $this->fail('a self-addressed handover must be refused');
        } catch (CashHandoverException $e) {
            expect($e->getMessage())->toContain('dual-confirmation');
        }

        expect(CashHandover::count())->toBe(0);
    });

    it('refuses a cross-branch designated receiver (the §3.5 same-branch rule)', function () {
        $salesperson = salesperson($this->branch);
        $otherSupervisor = supervisor($this->otherBranch);
        chvFund($this->ledger, DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salesperson)), 200);

        try {
            $this->service->initiate($salesperson, $otherSupervisor, 200);
            $this->fail('a cross-branch receiver must be refused');
        } catch (CashHandoverException $e) {
            expect($e->getMessage())->toContain('not assigned to branch')
                ->and($e->getMessage())->toContain((string) $this->branch->id);
        }

        expect(CashHandover::count())->toBe(0);
    });

    it('refuses an actor without an assigned branch (a physical handover runs at a branch)', function () {
        $branchless = User::factory()->create();
        $branchless->forceFill(['assigned_branch_id' => null])->save();

        try {
            $this->service->initiate($branchless, supervisor($this->branch), 100);
            $this->fail('a branch-less salesperson must be refused');
        } catch (CashHandoverException $e) {
            expect($e->getMessage())->toContain('NO assigned branch');
        }

        expect(CashHandover::count())->toBe(0);
    });

    it('refuses an INACTIVE salesperson account (decision 8 — inactive refuses NEW postings)', function () {
        $salesperson = salesperson($this->branch);
        $account = DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salesperson));
        chvFund($this->ledger, $account, 500);
        $account->update(['is_active' => false]);

        try {
            $this->service->initiate($salesperson, supervisor($this->branch), 500);
            $this->fail('an inactive account must refuse new postings');
        } catch (CashHandoverException $e) {
            expect($e->getMessage())->toContain('INACTIVE');
        }

        expect(CashHandover::count())->toBe(0);
    });

    it('refuses a branch with NO branch account (the credit target must exist before a claim against it)', function () {
        // The online channel has no 'branch'-type account by design (the
        // 5.4 hand-off seeds accounts per ACTIVE PHYSICAL branch).
        $onlineSalesperson = User::factory()->forBranch($this->online)->create();
        $onlineSalesperson->assignRole('salesperson');
        $onlineSalesperson->fresh();

        $account = DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($onlineSalesperson));
        chvFund($this->ledger, $account, 300);

        try {
            $this->service->initiate($onlineSalesperson, onlineSupervisor(), 300);
            $this->fail('a branch with no cash account must refuse');
        } catch (CashHandoverException $e) {
            expect($e->getMessage())->toContain('no branch cash account')
                ->and($e->getMessage())->toContain((string) $this->online->id);
        }

        expect(CashHandover::count())->toBe(0);
    });

    it('audits handover.initiate INSIDE the transaction (category cash, full payload)', function () {
        $salesperson = salesperson($this->branch);
        $supervisor = supervisor($this->branch);
        chvFund($this->ledger, DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salesperson)), 400);

        $handover = $this->service->initiate($salesperson, $supervisor, 400, 'end of morning');

        $log = AuditLog::where('action', 'handover.initiate')->firstOrFail();

        expect($log->category)->toBe('cash', 'the 6.1 prefix map routes handover.* to cash')
            ->and($log->reference_type)->toBe(CashTransaction::REFERENCE_TYPE_CASH_HANDOVER)
            ->and((int) $log->reference_id)->toBe($handover->id)
            ->and((int) $log->user_id)->toBe($salesperson->id)
            ->and((int) $log->branch_id)->toBe($this->branch->id)
            ->and($log->reason)->toBe('end of morning')
            ->and((float) $log->new_values['salesperson_entered_amount'])->toBe(400.0, 'jsonb canonicalizes the number — cast back for the comparison')
            ->and($log->new_values['status'])->toBe('pending')
            ->and((float) $log->new_values['salesperson_balance_at_initiate'])->toBe(400.0);
    });

    it('dispatches CashHandoverInitiated AFTER the commit with the exact payload — and nothing on a refusal', function () {
        Event::fake([CashHandoverInitiated::class]);

        $salesperson = salesperson($this->branch);
        $supervisor = supervisor($this->branch);
        chvFund($this->ledger, DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salesperson)), 400);

        $handover = $this->service->initiate($salesperson, $supervisor, 400);

        Event::assertDispatchedTimes(CashHandoverInitiated::class, 1);
        Event::assertDispatched(CashHandoverInitiated::class, fn (CashHandoverInitiated $e) => $e->handoverId === $handover->id
            && $e->fromUserId === $salesperson->id
            && $e->toUserId === $supervisor->id
            && $e->branchId === $this->branch->id
            && $e->enteredAmount === 400.0);

        // A refused initiate dispatches NOTHING (the event is post-commit):
        // a pending handover debits nothing, so the balance is still 400 —
        // an amount ABOVE it refuses.
        try {
            $this->service->initiate($salesperson, $supervisor, 500);
            $this->fail('the over-balance initiate must be refused by the custody rule');
        } catch (CashHandoverException) {
        }

        Event::assertDispatchedTimes(CashHandoverInitiated::class, 1);
    });
});

/*
|--------------------------------------------------------------------------
| receive — matched (WF-13 steps 2-3)
|--------------------------------------------------------------------------
*/

describe('receive — matched: the two-leg ledger exactness (WF-13 step 3)', function () {
    it('moves exactly TWO legs by the entered amount with ONE shared cash_handover reference', function () {
        [$handover, $salesperson, $supervisor, $account] = chvHandoverFixture($this->service, $this->ledger, $this->branch, 500, 500);

        [, $outLeg, $inLeg] = $this->service->receive($handover, $supervisor, 500);

        expect($outLeg->transaction_type)->toBe(CashTransaction::TYPE_HANDOVER_OUT)
            ->and((float) $outLeg->amount)->toBe(-500.0)
            ->and((float) $outLeg->balance_after)->toBe(0.0, '500 entered, 500 moved — the salesperson account is exactly empty')
            ->and((int) $outLeg->cash_account_id)->toBe($account->id)
            ->and($outLeg->reference_type)->toBe(CashTransaction::REFERENCE_TYPE_CASH_HANDOVER)
            ->and((int) $outLeg->reference_id)->toBe($handover->id)
            ->and((int) $outLeg->performed_by)->toBe($supervisor->id)
            ->and($inLeg->transaction_type)->toBe(CashTransaction::TYPE_HANDOVER_IN)
            ->and((float) $inLeg->amount)->toBe(500.0)
            ->and((float) $inLeg->balance_after)->toBe(500.0, 'the branch drawer started at zero (BranchSeeder) and received the whole handover')
            ->and((int) $inLeg->cash_account_id)->toBe($this->branchAccount->id)
            ->and($inLeg->reference_type)->toBe(CashTransaction::REFERENCE_TYPE_CASH_HANDOVER)
            ->and((int) $inLeg->reference_id)->toBe($handover->id);
    });

    it('writes the receive facts ONCE and never touches the resolution fields', function () {
        [$handover, , $supervisor] = chvHandoverFixture($this->service, $this->ledger, $this->branch, 500, 500);

        [$updated] = $this->service->receive($handover->fresh(), $supervisor, 500);

        $row = $updated->fresh();
        expect($row->status)->toBe(CashHandover::STATUS_MATCHED)
            ->and((float) $row->supervisor_entered_amount)->toBe(500.0)
            ->and($row->supervisor_confirmed_at)->not->toBeNull('stamped APP-SIDE at receive')
            ->and((float) $row->salesperson_entered_amount)->toBe(500.0, 'the salesperson side is untouched by receive')
            ->and($row->salesperson_confirmed_at)->toEqual($handover->salesperson_confirmed_at)
            ->and($row->resolution_notes)->toBeNull()
            ->and($row->resolved_by)->toBeNull()
            ->and($row->resolved_at)->toBeNull();
    });

    it('keeps the mirror == sum(ledger) on BOTH accounts (no drift, ever)', function () {
        [$handover, $salesperson, $supervisor] = chvHandoverFixture($this->service, $this->ledger, $this->branch, 500, 500);

        $this->service->receive($handover->fresh(), $supervisor, 500);

        $spAccount = chvSalespersonAccount($salesperson);
        $brAccount = chvBranchAccount($this->branch);

        $spSum = (float) CashTransaction::where('cash_account_id', $spAccount->id)->sum('amount');
        $brSum = (float) CashTransaction::where('cash_account_id', $brAccount->id)->sum('amount');

        expect((float) $spAccount->fresh()->current_balance)->toBe($spSum)
            ->and((float) $brAccount->fresh()->current_balance)->toBe($brSum)
            ->and($spSum)->toBe(0.0)
            ->and($brSum)->toBe(500.0);
    });

    it('audits handover.complete INSIDE the transaction with the full two-leg payload', function () {
        [$handover, , $supervisor] = chvHandoverFixture($this->service, $this->ledger, $this->branch, 500, 500);

        [, $outLeg, $inLeg] = $this->service->receive($handover->fresh(), $supervisor, 500);

        $log = AuditLog::where('action', 'handover.complete')->firstOrFail();

        expect($log->category)->toBe('cash')
            ->and($log->reference_type)->toBe(CashTransaction::REFERENCE_TYPE_CASH_HANDOVER)
            ->and((int) $log->reference_id)->toBe($handover->id)
            ->and((int) $log->user_id)->toBe($supervisor->id)
            ->and($log->new_values['status'])->toBe('matched')
            ->and((float) $log->new_values['salesperson_entered_amount'])->toBe(500.0)
            ->and((float) $log->new_values['supervisor_entered_amount'])->toBe(500.0)
            ->and((float) $log->new_values['discrepancy_amount'])->toBe(0.0)
            ->and((int) $log->new_values['handover_out']['id'])->toBe($outLeg->id)
            ->and((int) $log->new_values['handover_in']['id'])->toBe($inLeg->id);
    });

    it('dispatches CashHandoverCompleted AFTER the commit with the exact payload', function () {
        Event::fake([CashHandoverCompleted::class]);

        [$handover, $salesperson, $supervisor] = chvHandoverFixture($this->service, $this->ledger, $this->branch, 500, 500);

        $this->service->receive($handover->fresh(), $supervisor, 500);

        Event::assertDispatchedTimes(CashHandoverCompleted::class, 1);
        Event::assertDispatched(CashHandoverCompleted::class, fn (CashHandoverCompleted $e) => $e->handoverId === $handover->id
            && $e->fromUserId === $salesperson->id
            && $e->toUserId === $supervisor->id
            && $e->branchId === $this->branch->id
            && $e->countedAmount === 500.0);
    });

    it('writes ONLY handover_out + handover_in rows — the rule-11 type-set guard (the CourierSettlementTest :709 pattern)', function () {
        [$handover, , $supervisor] = chvHandoverFixture($this->service, $this->ledger, $this->branch, 500, 500);

        $typesBefore = chvLedgerTypeSet();

        $this->service->receive($handover->fresh(), $supervisor, 500);

        // The handover reference carries EXACTLY its two types.
        $referenceTypes = CashTransaction::where('reference_type', CashTransaction::REFERENCE_TYPE_CASH_HANDOVER)
            ->where('reference_id', $handover->id)
            ->distinct()
            ->orderBy('transaction_type')
            ->pluck('transaction_type')
            ->all();

        expect($referenceTypes)->toBe([CashTransaction::TYPE_HANDOVER_IN, CashTransaction::TYPE_HANDOVER_OUT]);

        // And the FLOW introduced no other types anywhere in the ledger —
        // exactly its two types, nothing else (rule 11).
        $typesAfter = chvLedgerTypeSet();
        $introduced = array_values(array_diff($typesAfter, $typesBefore));
        sort($introduced);

        expect($introduced)->toBe([CashTransaction::TYPE_HANDOVER_IN, CashTransaction::TYPE_HANDOVER_OUT]);
    });
});

/*
|--------------------------------------------------------------------------
| receive — mismatched (WF-13 step 4): the literal money rule
|--------------------------------------------------------------------------
*/

describe('receive — mismatched: the COUNTED amount moves, the residual stays (decision 6)', function () {
    it('moves the COUNTED amount to the branch and leaves the residual on the salesperson account', function () {
        [$handover, $salesperson, $supervisor] = chvHandoverFixture($this->service, $this->ledger, $this->branch, 500, 500);

        [$updated, $outLeg, $inLeg] = $this->service->receive($handover->fresh(), $supervisor, 450, 'a bundle of 50 is missing from the bag');

        expect($updated->status)->toBe(CashHandover::STATUS_MISMATCHED)
            ->and((float) $updated->supervisor_entered_amount)->toBe(450.0)
            ->and((float) $updated->discrepancy_amount)->toBe(50.0, 'the GENERATED column derives it — never written')
            ->and((float) $outLeg->amount)->toBe(-450.0, 'WF-13 step 4d: the SUPERVISOR amount moves — matched or not')
            ->and((float) $inLeg->amount)->toBe(450.0)
            ->and((float) chvSalespersonAccount($salesperson)->fresh()->current_balance)->toBe(50.0, 'the residual STAYS — the honest ledger residue of the un-reconciled claim')
            ->and((float) chvBranchAccount($this->branch)->fresh()->current_balance)->toBe(450.0);
    });

    it('records the supervisor note in the audit reason AND the ledger rows\' notes', function () {
        [$handover, , $supervisor] = chvHandoverFixture($this->service, $this->ledger, $this->branch, 500, 500);

        $this->service->receive($handover->fresh(), $supervisor, 450, 'a bundle of 50 is missing from the bag');

        $log = AuditLog::where('action', 'handover.mismatch')->firstOrFail();

        expect($log->reason)->toBe('a bundle of 50 is missing from the bag')
            ->and($log->new_values['status'])->toBe('mismatched')
            ->and((float) $log->new_values['discrepancy_amount'])->toBe(50.0);

        $notes = CashTransaction::where('reference_type', CashTransaction::REFERENCE_TYPE_CASH_HANDOVER)
            ->where('reference_id', $handover->id)
            ->pluck('notes');

        foreach ($notes as $ledgerNote) {
            expect($ledgerNote)->toContain('a bundle of 50 is missing from the bag')
                ->toContain('mismatch');
        }
    });

    it('dispatches CashHandoverCompleted on the mismatch path too — both paths move money', function () {
        Event::fake([CashHandoverCompleted::class]);

        [$handover, , $supervisor] = chvHandoverFixture($this->service, $this->ledger, $this->branch, 500, 500);

        $this->service->receive($handover->fresh(), $supervisor, 450);

        Event::assertDispatchedTimes(CashHandoverCompleted::class, 1);
        Event::assertDispatched(CashHandoverCompleted::class, fn (CashHandoverCompleted $e) => $e->handoverId === $handover->id
            && $e->countedAmount === 450.0);
    });
});

/*
|--------------------------------------------------------------------------
| The state machine — the named refusals
|--------------------------------------------------------------------------
*/

describe('the handover state machine', function () {
    it('refuses a DOUBLE receive with the named state', function () {
        [$handover, , $supervisor] = chvHandoverFixture($this->service, $this->ledger, $this->branch, 500, 500);

        $this->service->receive($handover->fresh(), $supervisor, 500);

        $legsBefore = CashTransaction::count();

        try {
            $this->service->receive($handover->fresh(), $supervisor, 500);
            $this->fail('a second receive must be refused');
        } catch (CashHandoverException $e) {
            expect($e->getMessage())->toContain('already matched')
                ->toContain('PENDING');
        }

        expect(CashTransaction::count())->toBe($legsBefore, 'a refused receive writes NOTHING')
            ->and(AuditLog::where('action', 'handover.complete')->count())->toBe(1);
    });

    it('refuses receive-after-resolve (the 6.4 outcome is terminal for receive)', function () {
        [$handover, , $supervisor] = chvHandoverFixture($this->service, $this->ledger, $this->branch, 500, 500);

        // Simulate the 6.4 resolution outcome (the resolution flow itself
        // is Session 6.4's; only the terminal state matters here).
        CashHandover::whereKey($handover->id)->update([
            'status' => CashHandover::STATUS_RESOLVED,
            'resolution_notes' => 'test fixture — resolved',
        ]);

        try {
            $this->service->receive($handover->fresh(), $supervisor, 500);
            $this->fail('a resolved handover must refuse receive');
        } catch (CashHandoverException $e) {
            expect($e->getMessage())->toContain('already resolved');
        }

        expect(CashTransaction::where('reference_type', CashTransaction::REFERENCE_TYPE_CASH_HANDOVER)->count())->toBe(0);
    });

    it('refuses SELF-CONFIRMATION (the initiating salesperson cannot receive their own handover)', function () {
        [$handover, $salesperson] = chvHandoverFixture($this->service, $this->ledger, $this->branch, 500, 500);

        try {
            $this->service->receive($handover->fresh(), $salesperson, 500);
            $this->fail('self-confirmation must be refused');
        } catch (CashHandoverException $e) {
            expect($e->getMessage())->toContain('self-confirmation');
        }

        expect($handover->fresh()->status)->toBe(CashHandover::STATUS_PENDING);
    });

    it('refuses a supervisor who is NOT the addressed receiver (to_user_id is written once)', function () {
        [$handover] = chvHandoverFixture($this->service, $this->ledger, $this->branch, 500, 500);

        $otherSupervisor = supervisor($this->branch); // same branch, different person

        try {
            $this->service->receive($handover->fresh(), $otherSupervisor, 500);
            $this->fail('a non-designated receiver must be refused');
        } catch (CashHandoverException $e) {
            expect($e->getMessage())->toContain('not the addressed receiver');
        }

        expect($handover->fresh()->status)->toBe(CashHandover::STATUS_PENDING);
    });

    it('refuses a receiver whose branch ASSIGNMENT moved after initiation (the same-branch re-check)', function () {
        [$handover, , $supervisor] = chvHandoverFixture($this->service, $this->ledger, $this->branch, 500, 500);

        $supervisor->forceFill(['assigned_branch_id' => $this->otherBranch->id])->save();

        try {
            $this->service->receive($handover->fresh(), $supervisor->fresh(), 500);
            $this->fail('a moved receiver must be refused');
        } catch (CashHandoverException $e) {
            expect($e->getMessage())->toContain('not assigned to branch');
        }

        expect($handover->fresh()->status)->toBe(CashHandover::STATUS_PENDING);
    });

    it('refuses a zero or negative counted amount', function () {
        [$handover, , $supervisor] = chvHandoverFixture($this->service, $this->ledger, $this->branch, 500, 500);

        foreach ([0.0, -10.0] as $bad) {
            try {
                $this->service->receive($handover->fresh(), $supervisor, $bad);
                $this->fail("counted {$bad} must be refused");
            } catch (CashHandoverException $e) {
                expect($e->getMessage())->toContain('POSITIVE');
            }
        }

        expect($handover->fresh()->status)->toBe(CashHandover::STATUS_PENDING);
    });
});

/*
|--------------------------------------------------------------------------
| The custody re-validation under the lock (decision 6, feature level)
|--------------------------------------------------------------------------
*/

describe('the receive-time custody re-validation under the lock', function () {
    it('refuses when the balance moved BELOW the counted amount since initiate — naming both amounts, writing nothing', function () {
        [$handover, $salesperson, $supervisor] = chvHandoverFixture($this->service, $this->ledger, $this->branch, 500, 500);

        // An honest balance move since initiate (another completed flow's
        // debit — the ledger truth, not a mirror edit).
        $account = chvSalespersonAccount($salesperson);
        DB::transaction(fn () => $this->ledger->post(
            $account,
            CashTransaction::TYPE_OPENING_BALANCE,
            -100,
            null,
            null,
            adminUser(),
            'another completed flow moved the drawer'
        ));

        $legsBefore = CashTransaction::count();

        try {
            $this->service->receive($handover->fresh(), $supervisor->fresh(), 500);
            $this->fail('the re-validation must refuse 500.00 against 400.00');
        } catch (CashHandoverException $e) {
            expect($e->getMessage())->toContain('500.00')
                ->toContain('400.00')
                ->toContain('under the account lock');
        }

        expect(CashTransaction::count())->toBe($legsBefore, 'the refused receive wrote NO legs')
            ->and($handover->fresh()->status)->toBe(CashHandover::STATUS_PENDING)
            ->and(AuditLog::whereIn('action', ['handover.complete', 'handover.mismatch'])->count())->toBe(0);
    });

    it('completes when the balance moved ABOVE the counted amount (the fresh truth is what counts)', function () {
        [$handover, $salesperson, $supervisor] = chvHandoverFixture($this->service, $this->ledger, $this->branch, 500, 500);

        $account = chvSalespersonAccount($salesperson);
        DB::transaction(fn () => $this->ledger->post(
            $account,
            CashTransaction::TYPE_SALE_COLLECTION,
            100,
            CashTransaction::REFERENCE_TYPE_SALE_INVOICE,
            1,
            adminUser(),
            'a concurrent sale collection'
        ));

        [, $outLeg] = $this->service->receive($handover->fresh(), $supervisor, 500);

        expect((float) $outLeg->balance_after)->toBe(100.0, '600 fresh balance - 500 moved')
            ->and((float) chvSalespersonAccount($salesperson)->fresh()->current_balance)->toBe(100.0)
            ->and($handover->fresh()->status)->toBe(CashHandover::STATUS_MATCHED);
    });
});

/*
|--------------------------------------------------------------------------
| CashQueryService — the read surface (deliverable 4)
|--------------------------------------------------------------------------
*/

describe('CashQueryService — the read surface for 6.3 and 6.7', function () {
    it('reports 0.0 for a never-touched user and provisions NOTHING on a read (decision 8)', function () {
        $salesperson = salesperson($this->branch);

        $accountsBefore = CashAccount::count();

        expect($this->queries->salespersonBalance($salesperson))->toBe(0.0)
            ->and(CashAccount::count())->toBe($accountsBefore, 'a read never creates an account');
    });

    it('reports the funded balance (WF-13 step 1c — the balance the initiate surface shows)', function () {
        $salesperson = salesperson($this->branch);
        $account = DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salesperson));
        chvFund($this->ledger, $account, 750);

        expect($this->queries->salespersonBalance($salesperson->fresh()))->toBe(750.0);
    });

    it('summarizes the branch picture: drawer + the branch\'s users\' salesperson rows + not-yet-handed-over', function () {
        $salespersonA = salesperson($this->branch);
        $salespersonB = salesperson($this->branch);

        chvFund($this->ledger, DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salespersonA)), 100);
        chvFund($this->ledger, DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salespersonB)), 200);

        $summary = $this->queries->branchAccountsSummary($this->branch);

        expect($summary['branch_account'])->not->toBeNull()
            ->and((int) $summary['branch_account']->branch_id)->toBe($this->branch->id)
            ->and($summary['salesperson_accounts'])->toHaveCount(2)
            ->and($summary['salesperson_accounts']->pluck('user_id')->map(fn ($id) => (int) $id)->all())
            ->toContain($salespersonA->id)->toContain($salespersonB->id)
            ->and($summary['not_yet_handed_over'])->toBe(300.0, 'decision 5\'s informational line');
    });

    it('leaks NOTHING across branches (the §3.5 read-scoping — tested)', function () {
        $salespersonA = salesperson($this->branch);
        $foreignSalesperson = salesperson($this->otherBranch);

        chvFund($this->ledger, DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salespersonA)), 100);
        chvFund($this->ledger, DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($foreignSalesperson)), 999);

        $summary = $this->queries->branchAccountsSummary($this->branch);

        $visibleUserIds = $summary['salesperson_accounts']->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        expect($visibleUserIds)->toContain($salespersonA->id)
            ->and($visibleUserIds)->not->toContain($foreignSalesperson->id, 'another branch\'s user never appears')
            ->and($summary['not_yet_handed_over'])->toBe(100.0);
    });

    it('carries a NULL drawer for the online channel — documented, not an error', function () {
        $summary = $this->queries->branchAccountsSummary($this->online);

        expect($summary['branch_account'])->toBeNull('no branch-type account exists there by design');
    });
});
