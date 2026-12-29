<?php

/*

|--------------------------------------------------------------------------
| Session 6.5 — ExpenseService: WF-22 as a service (submit → approve/reject)
|--------------------------------------------------------------------------
|
| Every acceptance criterion of docs/23 §Session 6.5 gets a named test (the
| races live in tests/Concurrency/ExpenseApprovalConcurrencyTest.php):
|
|  - EXP NUMBERING: sequential within the FY (EXP-YY-NNNNN, offset 9000007),
|    restarting per FY; the CLOSED-FY refusal with the named message.
|  - SUBMIT (WF-22 steps 1-5): the pending row (fields + app-side stamps),
|    CREATE-INERT (zero ledger rows), audit inside, event after commit;
|    own-branch + token authority; the validation refusals (category,
|    amount, malformed/overflow/future date, no fiscal year, closed FY);
|    evidence on the PRIVATE disk (stored, path on the row, never public);
|    the config-bounded evidence refusals (too large / wrong type); the
|    orphan guard (a failed booking deletes the stored file).
|  - APPROVE (WF-22 step 7 — the money event): ONE `expense` debit on the
|    branch's CLOSING account (status + debit in one transaction, balance
|    under the lock, NOT balance-gated — the mirror may go below zero), the
|    online channel's account for an online expense, audit inside, event
|    after commit; the state guards (double approve / approve a rejected);
|    admin ONLY; the missing-account refusal (nothing written).
|  - REJECT: the reason recorded, NO cash, audit + event, reason required,
|    state guards, admin ONLY.
|  - IMMUTABILITY (WF-22 step 8): the service exposes exactly submit /
|    approve / reject; the policy has no update/delete; no edit/delete route.
|  - THE EVIDENCE ROUTE: the five-role matrix (200 vs 403), the streamed
|    file, 404 for no-evidence/missing-file, and the PRIVACY proof (the
|    private root, not the public disk, not reachable under /storage).
|  - The rule-11 type-set guard (exactly `expense`).
|
| Helpers are exp-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashClosingService;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Cash\Services\CashQueryService;
use App\Modules\Expenses\Events\ExpenseApproved;
use App\Modules\Expenses\Events\ExpenseRejected;
use App\Modules\Expenses\Events\ExpenseSubmitted;
use App\Modules\Expenses\Exceptions\ExpenseException;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Policies\ExpensePolicy;
use App\Modules\Expenses\Services\ExpenseNumberService;
use App\Modules\Expenses\Services\ExpenseService;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Organization\Services\FiscalYearService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    Storage::fake('local');

    $this->service = app(ExpenseService::class);
    $this->numbers = app(ExpenseNumberService::class);

    $this->branch = Branch::where('code', 'B1')->first();
    $this->supervisor = supervisor($this->branch);
    $this->admin = adminUser();
    $this->today = now()->toDateString();
});

/*
|--------------------------------------------------------------------------
| Helpers (file-local, exp-prefixed)
|--------------------------------------------------------------------------
*/

function expBranchAccount(Branch $branch): CashAccount
{
    return CashAccount::where('account_type', $branch->is_online_channel ? CashAccount::TYPE_ONLINE_CHANNEL : CashAccount::TYPE_BRANCH)
        ->where('branch_id', $branch->id)
        ->firstOrFail();
}

/** The global set of transaction types currently in the ledger. */
function expLedgerTypeSet(): array
{
    return CashTransaction::query()->distinct()->orderBy('transaction_type')->pluck('transaction_type')->all();
}

/**
 * A PENDING expense in the PRE-DECISION shape (no evidence).
 *
 * Nothing creates a pending row any more — since the owner's decision of
 * 2026-12-29 submit() records AND pays — so the legacy approve()/reject()
 * paths are exercised on a row written exactly as the old submit() wrote
 * it: pending, no approver, no ledger row.
 */
function expPending(ExpenseService $service, ?User $submitter = null, ?Branch $branch = null, float $amount = 1200, string $category = 'Shop rent'): Expense
{
    $branch ??= Branch::where('code', 'B1')->first();
    $submitter ??= supervisor($branch);

    $today = now()->toDateString();
    $number = DB::transaction(fn () => app(ExpenseNumberService::class)->generateNextExpenseNumber(app(FiscalYearService::class)->findContainingDate($today)));

    return Expense::create([
        'expense_number' => $number,
        'branch_id' => $branch->id,
        'category' => expenseHead($category),
        'amount' => $amount,
        'expense_date' => $today,
        'description' => 'monthly rent',
        'evidence_path' => null,
        'submitted_by' => $submitter->id,
        'submitted_at' => now(),
        'created_at' => now(),
        'status' => Expense::STATUS_PENDING,
    ]);
}

/** The booker's own cash box with the given cash in hand (a sale collection through the ONE ledger writer). */
function expTillWith(User $holder, float $cash): CashAccount
{
    $till = app(CashLedgerService::class)->resolveSalespersonAccount($holder);

    if ($cash !== 0.0) {
        app(CashLedgerService::class)->post($till, CashTransaction::TYPE_SALE_COLLECTION, $cash, 'sale', 9000001, $holder, 'exp fixture — cash in hand');
    }

    return $till;
}

/*
|--------------------------------------------------------------------------
| EXP numbering
|--------------------------------------------------------------------------
*/

describe('EXP numbering — ExpenseNumberService (offset 9000007)', function () {
    it('is sequential within the fiscal year and RESTARTS per fiscal year — EXP-YY-NNNNN', function () {
        $fy = FiscalYear::active()->first();

        $first = DB::transaction(fn () => $this->numbers->generateNextExpenseNumber($fy));
        $second = DB::transaction(fn () => $this->numbers->generateNextExpenseNumber($fy));

        expect($first)->toBe('EXP-'.$fy->serial_prefix.'-00001')
            ->and($second)->toBe('EXP-'.$fy->serial_prefix.'-00002')
            ->and(DB::table('document_sequences')->where('fiscal_year_id', $fy->id)->where('doc_type', 'expense')->value('current_seq'))->toBe(2);

        // Another OPEN fiscal year starts its own sequence.
        $next = FiscalYear::create([
            'name' => 'FY 27_28',
            'start_date' => '2027-07-01',
            'end_date' => '2028-06-30',
            'serial_prefix' => '27',
            'current_serial_sequence' => 0,
            'is_active' => false,
            'is_closed' => false,
        ]);

        expect(DB::transaction(fn () => $this->numbers->generateNextExpenseNumber($next)))->toBe('EXP-27-00001', 'the FY-scoped counter restarts each July');
    });

    it('refuses a CLOSED fiscal year with the named message (decision 15 — numbering against a closed FY is structurally impossible)', function () {
        $closed = FiscalYear::create([
            'name' => 'FY 24_25',
            'start_date' => '2024-07-01',
            'end_date' => '2025-06-30',
            'serial_prefix' => '24',
            'current_serial_sequence' => 0,
            'is_active' => false,
            'is_closed' => true,
        ]);

        try {
            DB::transaction(fn () => $this->numbers->generateNextExpenseNumber($closed));
            $this->fail('a closed fiscal year must refuse EXP numbering');
        } catch (ValidationException $e) {
            expect($e->errors()['fiscal_year'][0])->toContain('closed fiscal year')
                ->toContain('FY 24_25');
        }

        expect(DB::table('document_sequences')->where('fiscal_year_id', $closed->id)->where('doc_type', 'expense')->exists())->toBeFalse('no counter row — nothing consumed');
    });
});

/*
|--------------------------------------------------------------------------
| submit — the expense is recorded AND paid (WF-22 steps 1-5 + the money
| event, merged by the owner's decision of 2026-12-29)
|--------------------------------------------------------------------------
*/

describe('submit — recorded AND paid in one step (the owner\'s decision, 2026-12-29)', function () {
    it('writes the row PAID with the EXP number and app-side stamps, and ONE expense debit on the branch drawer — audit inside, events after commit', function () {
        Event::fake([ExpenseSubmitted::class, ExpenseApproved::class]);

        $account = expBranchAccount($this->branch);
        $rowsBefore = CashTransaction::count();

        // The supervisor has never touched cash: no cash box → the branch
        // drawer pays (the AUTOMATIC rule).
        $expense = $this->service->submit($this->supervisor, $this->branch, expenseHead('Shop rent'), 1200, $this->today, 'July rent, paid in cash');

        $fy = FiscalYear::active()->first();

        expect($expense->status)->toBe(Expense::STATUS_APPROVED, 'recorded AND paid — no pending stage')
            ->and($expense->isPaid())->toBeTrue()
            ->and($expense->expense_number)->toBe('EXP-'.$fy->serial_prefix.'-00001')
            ->and((int) $expense->branch_id)->toBe((int) $this->branch->id)
            ->and($expense->category)->toBe('Shop rent')
            ->and((float) $expense->amount)->toBe(1200.0)
            ->and($expense->expense_date->toDateString())->toBe($this->today)
            ->and($expense->description)->toBe('July rent, paid in cash')
            ->and($expense->evidence_path)->toBeNull()
            ->and((int) $expense->submitted_by)->toBe((int) $this->supervisor->id)
            ->and($expense->submitted_at)->not->toBeNull()
            ->and($expense->created_at)->not->toBeNull()
            ->and((int) $expense->approved_by)->toBe((int) $this->supervisor->id, 'the booker authorized the payment')
            ->and($expense->approved_at)->not->toBeNull()
            ->and($expense->rejected_by)->toBeNull()
            ->and($expense->paid_from)->toBe(Expense::PAID_FROM_DRAWER);

        $debits = CashTransaction::where('reference_type', 'expense')->where('reference_id', $expense->id)->get();

        expect($debits)->toHaveCount(1, 'exactly ONE debit')
            ->and(CashTransaction::count())->toBe($rowsBefore + 1)
            ->and($debits->first()->transaction_type)->toBe(CashTransaction::TYPE_EXPENSE)
            ->and((int) $debits->first()->cash_account_id)->toBe((int) $account->id, 'the branch drawer — the closing account')
            ->and((float) $debits->first()->amount)->toBe(-1200.0)
            ->and((float) $debits->first()->balance_after)->toBe((float) $account->fresh()->current_balance, 'balance_after under the account lock')
            ->and((int) $debits->first()->performed_by)->toBe((int) $this->supervisor->id)
            ->and($debits->first()->notes)->toContain('from the branch drawer');

        $audit = AuditLog::where('action', 'expense.submit')->firstOrFail();

        expect($audit->category)->toBe('expenses')
            ->and($audit->reference_type)->toBe('expense')
            ->and((int) $audit->reference_id)->toBe((int) $expense->id)
            ->and((int) $audit->user_id)->toBe((int) $this->supervisor->id)
            ->and((int) $audit->branch_id)->toBe((int) $this->branch->id)
            ->and($audit->reason)->toBe('July rent, paid in cash')
            ->and($audit->new_values['expense_number'])->toBe($expense->expense_number)
            ->and((float) $audit->new_values['amount'])->toBe(1200.0)
            ->and($audit->new_values['has_evidence'])->toBeFalse()
            ->and($audit->new_values['status'])->toBe(Expense::STATUS_APPROVED)
            ->and($audit->new_values['paid_from'])->toBe(Expense::PAID_FROM_DRAWER)
            ->and((int) $audit->new_values['cash_account_id'])->toBe((int) $account->id)
            ->and((int) $audit->new_values['cash_transaction_id'])->toBe((int) $debits->first()->id)
            ->and((float) $audit->new_values['balance_after'])->toBe((float) $debits->first()->balance_after);

        // The money facts travel with ONE audit entry — no second "approve" row.
        expect(AuditLog::where('action', 'expense.approve')->count())->toBe(0);

        Event::assertDispatchedTimes(ExpenseSubmitted::class, 1);
        Event::assertDispatched(ExpenseSubmitted::class, fn (ExpenseSubmitted $e) => $e->expenseId === (int) $expense->id
            && $e->expenseNumber === $expense->expense_number
            && $e->branchId === (int) $this->branch->id
            && $e->amount === 1200.0
            && $e->submittedBy === (int) $this->supervisor->id);
        Event::assertDispatchedTimes(ExpenseApproved::class, 1);
        Event::assertDispatched(ExpenseApproved::class, fn (ExpenseApproved $e) => $e->expenseId === (int) $expense->id
            && $e->amount === 1200.0
            && $e->approvedBy === (int) $this->supervisor->id);
    });

    it('enforces own-branch + token authority: another branch\'s supervisor, a salesperson and an online team member are refused by name', function () {
        $otherSupervisor = supervisor(Branch::where('code', 'B2')->first());

        try {
            $this->service->submit($otherSupervisor, $this->branch, expenseHead('Shop rent'), 100, $this->today);
            $this->fail('a supervisor may not book another branch\'s expense');
        } catch (ExpenseException $e) {
            expect($e->getMessage())->toContain('OWN branch');
        }

        foreach (['salesperson' => salesperson($this->branch), 'online team' => onlineTeamMember()] as $label => $actor) {
            try {
                $this->service->submit($actor, $this->branch, expenseHead('Shop rent'), 100, $this->today);
                $this->fail("{$label} must be refused");
            } catch (ExpenseException $e) {
                expect($e->getMessage())->toContain('expense.submit permission');
            }
        }

        // An admin ASSIGNED to Main books Main's own expenses (the own-branch
        // rule is strict for every role — the test admin above is branch-less).
        $main = Branch::where('type', 'main')->first();
        $mainAdmin = tap(User::factory()->forBranch($main)->create(), fn (User $u) => $u->assignRole('main_branch_admin'));
        $own = $this->service->submit($mainAdmin, $main, expenseHead('Office supplies'), 500, $this->today);

        expect($own->status)->toBe(Expense::STATUS_APPROVED)
            ->and(Expense::count())->toBe(1);
    });

    it('refuses the malformed inputs by name — blank/long category, non-positive amount, malformed/overflow/future date, a date no fiscal year covers, a CLOSED-FY date — writing nothing', function () {
        $rowsBefore = Expense::count();

        $cases = [
            'blank category' => fn () => $this->service->submit($this->supervisor, $this->branch, '   ', 100, $this->today),
            'long category' => fn () => $this->service->submit($this->supervisor, $this->branch, str_repeat('x', 101), 100, $this->today),
            'zero amount' => fn () => $this->service->submit($this->supervisor, $this->branch, expenseHead('Rent'), 0, $this->today),
            'negative amount' => fn () => $this->service->submit($this->supervisor, $this->branch, expenseHead('Rent'), -5, $this->today),
            'malformed date' => fn () => $this->service->submit($this->supervisor, $this->branch, expenseHead('Rent'), 100, 'not-a-date'),
            'overflow date' => fn () => $this->service->submit($this->supervisor, $this->branch, expenseHead('Rent'), 100, '2026-02-31'),
            'future date' => fn () => $this->service->submit($this->supervisor, $this->branch, expenseHead('Rent'), 100, now()->addDay()->toDateString()),
            'no fiscal year' => fn () => $this->service->submit($this->supervisor, $this->branch, expenseHead('Rent'), 100, '2000-01-01'),
        ];

        foreach ($cases as $label => $attempt) {
            try {
                $attempt();
                $this->fail("{$label} must be refused");
            } catch (ExpenseException $e) {
                expect($e->getMessage())->toBeString();
            }
        }

        // A CLOSED-FY date: the numberer's named refusal (the sales precedent).
        FiscalYear::create([
            'name' => 'FY 24_25', 'start_date' => '2024-07-01', 'end_date' => '2025-06-30', 'serial_prefix' => '24',
            'current_serial_sequence' => 0, 'is_active' => false, 'is_closed' => true,
        ]);

        try {
            $this->service->submit($this->supervisor, $this->branch, expenseHead('Rent'), 100, '2024-08-15');
            $this->fail('a closed-FY expense must be refused');
        } catch (ValidationException $e) {
            expect($e->errors()['fiscal_year'][0])->toContain('closed fiscal year');
        }

        expect(Expense::count())->toBe($rowsBefore)
            ->and(AuditLog::where('action', 'like', 'expense.%')->count())->toBe(0)
            ->and(Storage::disk('local')->allFiles())->toBe([], 'nothing stored either');
    });

    it('stores evidence on the PRIVATE disk under expenses/{FY}/{branch}/… — the relative path on the row, never the public disk', function () {
        $file = UploadedFile::fake()->image('receipt.jpg');

        $expense = $this->service->submit($this->supervisor, $this->branch, expenseHead('Repairs'), 800, $this->today, 'fan repair', $file);

        $fy = FiscalYear::active()->first();

        expect($expense->evidence_path)->not->toBeNull()
            ->and($expense->evidence_path)->toStartWith('expenses/'.$fy->serial_prefix.'/'.$this->branch->code.'/')
            ->and($expense->evidence_path)->not->toContain(storage_path(), 'a RELATIVE path on the row — no absolute leak')
            ->and(Storage::disk('local')->exists($expense->evidence_path))->toBeTrue()
            ->and(Storage::disk('public')->exists($expense->evidence_path))->toBeFalse('never the public disk');

        // The CONFIGURED root of the evidence disk is storage/app/private —
        // never storage/app/public (under Storage::fake the test root differs;
        // the configuration is the production fact being asserted).
        expect(config('filesystems.disks.local.root'))->toBe(storage_path('app/private'))
            ->not->toBe(config('filesystems.disks.public.root'))
            ->and(config('filesystems.disks.local.visibility', 'private'))->toBe('private');

        expect(AuditLog::where('action', 'expense.submit')->firstOrFail()->new_values['has_evidence'])->toBeTrue();
    });

    it('refuses evidence over the config ceiling and of a disallowed type — by name, storing nothing', function () {
        $maxKb = (int) config('nondon.expenses.evidence_max_kb');

        $tooBig = UploadedFile::fake()->create('big.pdf', $maxKb + 1, 'application/pdf');

        try {
            $this->service->submit($this->supervisor, $this->branch, expenseHead('Rent'), 100, $this->today, null, $tooBig);
            $this->fail('an oversized evidence file must be refused');
        } catch (ExpenseException $e) {
            expect($e->getMessage())->toContain(($maxKb + 1).' KB')
                ->toContain($maxKb.' KB');
        }

        $wrongType = UploadedFile::fake()->create('tool.exe', 10, 'application/x-msdownload');

        try {
            $this->service->submit($this->supervisor, $this->branch, expenseHead('Rent'), 100, $this->today, null, $wrongType);
            $this->fail('an executable must be refused');
        } catch (ExpenseException $e) {
            expect($e->getMessage())->toContain('not accepted')
                ->toContain('jpg, jpeg, png, webp, pdf');
        }

        // A PDF is accepted (the content-guessed type, not the name).
        $pdf = UploadedFile::fake()->create('invoice.pdf', 40, 'application/pdf');
        $withPdf = $this->service->submit($this->supervisor, $this->branch, expenseHead('Rent'), 100, $this->today, 'pdf evidence', $pdf);

        expect($withPdf->evidence_path)->toEndWith('.pdf')
            ->and(Expense::count())->toBe(1)
            ->and(count(Storage::disk('local')->allFiles()))->toBe(1, 'only the accepted file was stored');
    });

    it('deletes the stored evidence when the booking transaction fails — no orphan file, no row pointing at nothing', function () {
        $this->mock(ExpenseNumberService::class, function ($mock) {
            $mock->shouldReceive('assertOpen')->once()->andReturnNull();
            $mock->shouldReceive('generateNextExpenseNumber')->once()->andThrow(new RuntimeException('simulated booking failure'));
        });

        // Resolved AFTER the mock is bound (beforeEach's instance holds the
        // real numberer).
        $service = app(ExpenseService::class);

        $file = UploadedFile::fake()->image('receipt.jpg');

        try {
            $service->submit($this->supervisor, $this->branch, expenseHead('Rent'), 100, $this->today, 'note', $file);
            $this->fail('the simulated failure must propagate');
        } catch (RuntimeException $e) {
            expect($e->getMessage())->toBe('simulated booking failure');
        }

        expect(Expense::count())->toBe(0)
            ->and(Storage::disk('local')->allFiles())->toBe([], 'the stored file was deleted again')
            ->and(AuditLog::where('action', 'expense.submit')->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| WHO PAYS — the booker's cash in hand, or the branch drawer (migration 000106)
|--------------------------------------------------------------------------
*/

describe('who pays — "after sale i can see 120 on cash in balance even after i make an expense of 10 taka" (owner, 2026-12-29)', function () {
    it('pays from the booker\'s OWN cash in hand when the box holds enough — the balance drops at once (120 → 110)', function () {
        $till = expTillWith($this->supervisor, 120.0);
        $drawer = expBranchAccount($this->branch);
        $drawerRowsBefore = CashTransaction::where('cash_account_id', $drawer->id)->count();

        $expense = $this->service->submit($this->supervisor, $this->branch, expenseHead('Courier'), 10, $this->today, 'rickshaw');

        expect($expense->paid_from)->toBe(Expense::PAID_FROM_TILL)
            ->and((float) $till->fresh()->current_balance)->toBe(110.0, 'the cash in hand the booker sees drops the moment they book')
            ->and(app(CashQueryService::class)->salespersonBalance($this->supervisor))->toBe(110.0)
            ->and(CashTransaction::where('cash_account_id', $drawer->id)->count())->toBe($drawerRowsBefore, 'the branch drawer is untouched — that is not where the money was')
            ->and((float) $drawer->fresh()->current_balance)->toBe(0.0);

        $debit = CashTransaction::where('reference_type', 'expense')->where('reference_id', $expense->id)->firstOrFail();

        expect((int) $debit->cash_account_id)->toBe((int) $till->id)
            ->and((float) $debit->amount)->toBe(-10.0)
            ->and((float) $debit->balance_after)->toBe(110.0)
            ->and($debit->notes)->toContain('from the booker\'s cash in hand');
    });

    it('falls back to the branch drawer when the box holds LESS than the amount — the box is never overdrawn', function () {
        $till = expTillWith($this->supervisor, 5.0);
        $drawer = expBranchAccount($this->branch);

        $expense = $this->service->submit($this->supervisor, $this->branch, expenseHead('Repairs'), 10, $this->today, 'fan');

        expect($expense->paid_from)->toBe(Expense::PAID_FROM_DRAWER)
            ->and((float) $till->fresh()->current_balance)->toBe(5.0, 'not a taka leaves a box that cannot cover it')
            ->and((float) $drawer->fresh()->current_balance)->toBe(-10.0, 'the drawer pays — not balance-gated (ADR-025)');
    });

    it('an EXPLICIT drawer choice pays from the drawer even when the box holds enough', function () {
        $till = expTillWith($this->supervisor, 500.0);
        $drawer = expBranchAccount($this->branch);

        $expense = $this->service->submit($this->supervisor, $this->branch, expenseHead('Rent'), 100, $this->today, 'paid from the safe', null, Expense::PAID_FROM_DRAWER);

        expect($expense->paid_from)->toBe(Expense::PAID_FROM_DRAWER)
            ->and((float) $till->fresh()->current_balance)->toBe(500.0)
            ->and((float) $drawer->fresh()->current_balance)->toBe(-100.0);
    });

    it('an EXPLICIT till choice is refused BY NAME when the box is too small — or does not exist — writing nothing', function () {
        expTillWith($this->supervisor, 5.0);
        $rowsBefore = CashTransaction::count();

        try {
            $this->service->submit($this->supervisor, $this->branch, expenseHead('Rent'), 10, $this->today, 'too big for my box', null, Expense::PAID_FROM_TILL);
            $this->fail('a box holding 5.00 cannot pay 10.00');
        } catch (ExpenseException $e) {
            expect($e->getMessage())->toContain('your cash in hand holds 5.00')
                ->toContain('not enough to pay 10.00')
                ->toContain('branch drawer');
        }

        // No cash box at all (never touched cash) — held 0.00.
        $boxless = supervisor($this->branch);
        $beforeBoxless = CashTransaction::count();

        try {
            $this->service->submit($boxless, $this->branch, expenseHead('Rent'), 10, $this->today, 'no box', null, Expense::PAID_FROM_TILL);
            $this->fail('no box, no cash');
        } catch (ExpenseException $e) {
            expect($e->getMessage())->toContain('your cash in hand holds 0.00');
        }

        // The refusal provisioned no box either (a read never conjures an
        // account — decision 8).
        expect(app(CashQueryService::class)->salespersonAccount($boxless))->toBeNull()
            ->and(CashTransaction::count())->toBe($beforeBoxless);

        expect(Expense::count())->toBe(0)
            ->and(CashTransaction::count())->toBe($rowsBefore, 'the 5.00 fixture row only')
            ->and(AuditLog::where('action', 'like', 'expense.%')->count())->toBe(0);
    });

    it('refuses an unknown paid_from value by name — the vocabulary is closed (till / drawer)', function () {
        try {
            $this->service->submit($this->supervisor, $this->branch, expenseHead('Rent'), 10, $this->today, null, null, 'petty_cash');
            $this->fail('an unknown cash box must be refused');
        } catch (ExpenseException $e) {
            expect($e->getMessage())->toContain('"petty_cash" is not a cash box');
        }

        expect(Expense::count())->toBe(0);
    });

    it('pays an online expense from the channel\'s online_channel account (the closing account — the 6.4 one definition)', function () {
        $online = Branch::where('is_online_channel', true)->first();

        $expense = $this->service->submit(onlineSupervisor(), $online, expenseHead('Courier top-up'), 600, $this->today, 'online channel cost');

        $account = expBranchAccount($online);

        expect($expense->paid_from)->toBe(Expense::PAID_FROM_DRAWER)
            ->and($account->account_type)->toBe(CashAccount::TYPE_ONLINE_CHANNEL)
            ->and((float) $account->fresh()->current_balance)->toBe(-600.0)
            ->and(CashTransaction::where('reference_type', 'expense')->where('reference_id', $expense->id)->where('cash_account_id', $account->id)->count())->toBe(1);
    });

    it('the closing formula still sees a drawer-paid expense, and is NOT confused by a till-paid one', function () {
        $till = expTillWith($this->supervisor, 300.0);

        $this->service->submit($this->supervisor, $this->branch, expenseHead('Courier'), 100, $this->today, 'from my box');
        $this->service->submit($this->supervisor, $this->branch, expenseHead('Rent'), 40, $this->today, 'from the drawer', null, Expense::PAID_FROM_DRAWER);

        $expected = app(CashClosingService::class)->computeExpected($this->branch, $this->today);

        expect((float) $expected['expenses'])->toBe(40.0, 'only the drawer-paid expense is the drawer\'s money out')
            ->and((float) $expected['expected_closing_cash'])->toBe(-40.0)
            ->and((float) $expected['salesperson_residue'])->toBe(200.0, 'the till-paid expense left the box — the residue is what is still in it')
            ->and((float) $till->fresh()->current_balance)->toBe(200.0);
    });
});

/*
|--------------------------------------------------------------------------
| approve — settling a PRE-DECISION pending row (WF-22 step 7, kept for rows
| that were already pending when the owner's decision landed)
|--------------------------------------------------------------------------
*/

describe('approve — ONE expense debit on the branch\'s closing account', function () {
    it('moves status + ONE debit in the same transaction: exact row, balance under the lock, audit inside, event after commit', function () {
        $expense = expPending($this->service, $this->supervisor, $this->branch, 1200);
        $account = expBranchAccount($this->branch);

        DB::table('cash_transactions')->insert([
            'cash_account_id' => $account->id, 'transaction_type' => 'handover_in', 'amount' => 5000, 'balance_after' => 5000,
            'reference_type' => 'cash_handover', 'reference_id' => 1, 'performed_by' => $this->admin->id, 'performed_at' => now(), 'notes' => 'exp fixture',
        ]);
        CashAccount::query()->whereKey($account->id)->update(['current_balance' => 5000]);

        Event::fake([ExpenseApproved::class]);

        [$approved, $debit] = $this->service->approve($expense->fresh(), $this->admin, 'verified against the rent receipt');

        $row = $approved->fresh();

        expect($row->status)->toBe(Expense::STATUS_APPROVED)
            ->and((int) $row->approved_by)->toBe((int) $this->admin->id)
            ->and($row->approved_at)->not->toBeNull()
            ->and($row->rejected_by)->toBeNull()
            ->and($debit->transaction_type)->toBe(CashTransaction::TYPE_EXPENSE)
            ->and((float) $debit->amount)->toBe(-1200.0)
            ->and((float) $debit->balance_after)->toBe(3800.0, '5000 − 1200, computed under the account lock')
            ->and($debit->reference_type)->toBe('expense')
            ->and((int) $debit->reference_id)->toBe((int) $row->id)
            ->and((int) $debit->performed_by)->toBe((int) $this->admin->id)
            ->and($debit->notes)->toContain($row->expense_number)
            ->and($debit->notes)->toContain('Shop rent')
            ->and($debit->notes)->toContain('verified against the rent receipt')
            ->and(CashTransaction::where('reference_type', 'expense')->where('reference_id', $row->id)->count())->toBe(1, 'exactly ONE debit')
            ->and((float) $account->fresh()->current_balance)->toBe(3800.0)
            ->and((float) $account->fresh()->current_balance)->toBe((float) CashTransaction::where('cash_account_id', $account->id)->sum('amount'), 'mirror == ledger');

        $audit = AuditLog::where('action', 'expense.approve')->firstOrFail();

        expect($audit->category)->toBe('expenses')
            ->and((int) $audit->user_id)->toBe((int) $this->admin->id)
            ->and($audit->reason)->toBe('verified against the rent receipt')
            ->and($audit->new_values['status'])->toBe(Expense::STATUS_APPROVED)
            ->and((float) $audit->new_values['amount'])->toBe(1200.0)
            ->and((int) $audit->new_values['cash_transaction_id'])->toBe((int) $debit->id)
            ->and((float) $audit->new_values['balance_after'])->toBe(3800.0);

        Event::assertDispatchedTimes(ExpenseApproved::class, 1);
        Event::assertDispatched(ExpenseApproved::class, fn (ExpenseApproved $e) => $e->expenseId === (int) $row->id
            && $e->expenseNumber === $row->expense_number
            && $e->branchId === (int) $this->branch->id
            && $e->amount === 1200.0
            && $e->approvedBy === (int) $this->admin->id);
    });

    it('is NOT balance-gated (ADR-025): an approved expense may take the branch mirror below zero', function () {
        $expense = expPending($this->service, $this->supervisor, $this->branch, 300);
        $account = expBranchAccount($this->branch);

        expect((float) $account->current_balance)->toBe(0.0);

        [, $debit] = $this->service->approve($expense->fresh(), $this->admin);

        expect((float) $debit->balance_after)->toBe(-300.0, 'an approved expense is a settlement fact — never refused for balance')
            ->and((float) $account->fresh()->current_balance)->toBe(-300.0);
    });

    it('debits the online channel\'s online_channel account for an online expense (the closing account — the 6.4 one definition)', function () {
        $online = Branch::where('is_online_channel', true)->first();

        $expense = expPending($this->service, onlineSupervisor(), $online, 600, 'Courier top-up');

        [, $debit] = $this->service->approve($expense->fresh(), $this->admin);

        $account = expBranchAccount($online);

        expect($debit->cash_account_id)->toBe((int) $account->id)
            ->and($account->account_type)->toBe(CashAccount::TYPE_ONLINE_CHANNEL)
            ->and((float) $account->fresh()->current_balance)->toBe(-600.0);
    });

    it('refuses a DOUBLE approve and an approve-after-reject by name — exactly one debit ever', function () {
        $expense = expPending($this->service);
        $this->service->approve($expense->fresh(), $this->admin);

        try {
            $this->service->approve($expense->fresh(), $this->admin);
            $this->fail('a second approval must be refused');
        } catch (ExpenseException $e) {
            expect($e->getMessage())->toContain('already approved')
                ->toContain($expense->expense_number);
        }

        $rejected = expPending($this->service, $this->supervisor, $this->branch, 50, 'Misc');
        $this->service->reject($rejected->fresh(), $this->admin, 'not a business expense');

        try {
            $this->service->approve($rejected->fresh(), $this->admin);
            $this->fail('approving a rejected expense must be refused');
        } catch (ExpenseException $e) {
            expect($e->getMessage())->toContain('already rejected');
        }

        expect(CashTransaction::where('transaction_type', CashTransaction::TYPE_EXPENSE)->count())->toBe(1)
            ->and(AuditLog::where('action', 'expense.approve')->count())->toBe(1);
    });

    it('is the admin\'s alone: a branch supervisor, a salesperson and an online supervisor are refused by name', function () {
        $expense = expPending($this->service);

        foreach (['branch supervisor' => $this->supervisor, 'salesperson' => salesperson($this->branch), 'online supervisor' => onlineSupervisor()] as $label => $actor) {
            try {
                $this->service->approve($expense->fresh(), $actor);
                $this->fail("{$label} must be refused");
            } catch (ExpenseException $e) {
                expect($e->getMessage())->toContain('expense.approve permission');
            }
        }

        expect($expense->fresh()->status)->toBe(Expense::STATUS_PENDING)
            ->and(CashTransaction::where('transaction_type', CashTransaction::TYPE_EXPENSE)->count())->toBe(0);
    });

    it('refuses a branch with NO cash account to pay from — the legacy row stays pending, a NEW booking writes nothing', function () {
        $accountless = Branch::factory()->create(['code' => 'ZZ', 'type' => 'physical', 'is_online_channel' => false]);
        $itsSupervisor = supervisor($accountless);

        // A pre-decision pending row of that branch: the admin's settlement
        // is refused by name and the row stays exactly as it was.
        $expense = expPending($this->service, $itsSupervisor, $accountless, 100, 'Rent');

        try {
            $this->service->approve($expense->fresh(), $this->admin);
            $this->fail('a branch without a cash account must be refused');
        } catch (ExpenseException $e) {
            expect($e->getMessage())->toContain('no branch cash account to pay from');
        }

        expect($expense->fresh()->status)->toBe(Expense::STATUS_PENDING)
            ->and(CashTransaction::where('transaction_type', CashTransaction::TYPE_EXPENSE)->count())->toBe(0)
            ->and(AuditLog::where('action', 'expense.approve')->count())->toBe(0);

        // The booking path: the booker has no cash box either, so the drawer
        // would have to pay — there is none, so NOTHING is written (no
        // document without its money, no money without its document).
        $rowsBefore = Expense::count();

        try {
            $this->service->submit($itsSupervisor, $accountless, expenseHead('Rent'), 100, $this->today);
            $this->fail('a branch without a cash account cannot pay an expense');
        } catch (ExpenseException $e) {
            expect($e->getMessage())->toContain('no branch cash account to pay from');
        }

        expect(Expense::count())->toBe($rowsBefore)
            ->and(AuditLog::where('action', 'expense.submit')->count())->toBe(0)
            ->and(CashTransaction::where('transaction_type', CashTransaction::TYPE_EXPENSE)->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| reject — WF-22 step 7, the reason recorded, no cash
|--------------------------------------------------------------------------
*/

describe('reject — the reason recorded, NO cash', function () {
    it('records the reason + rejecter + timestamp, moves no money, audits inside, dispatches after commit', function () {
        $expense = expPending($this->service, $this->supervisor, $this->branch, 1200);

        Event::fake([ExpenseRejected::class]);

        $rowsBefore = CashTransaction::count();

        $rejected = $this->service->reject($expense->fresh(), $this->admin, 'Personal purchase — not a branch expense');

        expect($rejected->status)->toBe(Expense::STATUS_REJECTED)
            ->and((int) $rejected->rejected_by)->toBe((int) $this->admin->id)
            ->and($rejected->rejected_at)->not->toBeNull()
            ->and($rejected->rejection_reason)->toBe('Personal purchase — not a branch expense')
            ->and($rejected->approved_by)->toBeNull()
            ->and(CashTransaction::count())->toBe($rowsBefore, 'NO cash moves on a rejection');

        $audit = AuditLog::where('action', 'expense.reject')->firstOrFail();

        expect($audit->category)->toBe('expenses')
            ->and($audit->reason)->toBe('Personal purchase — not a branch expense')
            ->and($audit->new_values['status'])->toBe(Expense::STATUS_REJECTED)
            ->and((int) $audit->new_values['rejected_by'])->toBe((int) $this->admin->id);

        Event::assertDispatchedTimes(ExpenseRejected::class, 1);
        Event::assertDispatched(ExpenseRejected::class, fn (ExpenseRejected $e) => $e->expenseId === (int) $rejected->id
            && $e->rejectedBy === (int) $this->admin->id
            && $e->reason === 'Personal purchase — not a branch expense');
    });

    it('requires a reason, refuses non-admins, and refuses a non-pending expense — by name, writing nothing', function () {
        $expense = expPending($this->service);

        try {
            $this->service->reject($expense->fresh(), $this->admin, '   ');
            $this->fail('a blank reason must be refused');
        } catch (ExpenseException $e) {
            expect($e->getMessage())->toContain('REASON is required');
        }

        try {
            $this->service->reject($expense->fresh(), $this->supervisor, 'nope');
            $this->fail('a supervisor must be refused');
        } catch (ExpenseException $e) {
            expect($e->getMessage())->toContain('expense.approve permission');
        }

        $rejected = $this->service->reject($expense->fresh(), $this->admin, 'reasoned');

        try {
            $this->service->reject($rejected->fresh(), $this->admin, 'again');
            $this->fail('a second rejection must be refused');
        } catch (ExpenseException $e) {
            expect($e->getMessage())->toContain('already rejected');
        }

        expect(AuditLog::where('action', 'expense.reject')->count())->toBe(1);
    });
});

/*
|--------------------------------------------------------------------------
| Immutability — WF-22 step 8
|--------------------------------------------------------------------------
*/

describe('immutability — approved/rejected rows have no edit or delete path', function () {
    it('the service exposes exactly submit / approve / reject; the policy has no update/delete; no edit/delete route exists', function () {
        $publicMethods = collect((new ReflectionClass(ExpenseService::class))->getMethods(ReflectionMethod::IS_PUBLIC))
            ->map(fn ($m) => $m->name)
            ->reject(fn ($m) => $m === '__construct')
            ->values()
            ->all();

        expect($publicMethods)->toBe(['submit', 'approve', 'reject']);

        $policyMethods = collect((new ReflectionClass(ExpensePolicy::class))->getMethods(ReflectionMethod::IS_PUBLIC))
            ->map(fn ($m) => $m->name)
            ->all();

        expect($policyMethods)->not->toContain('update')->not->toContain('delete')->not->toContain('create');

        $expenseRoutes = collect(Route::getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'expenses'))->map(fn ($r) => $r->uri().' ['.implode('|', $r->methods()).']')->sort()->values()->all();

        // Session 6.8 added the screens: list / create / show + the evidence
        // download — ALL GET, and still no edit, no delete: approve/reject
        // are Livewire actions behind the policy on the show screen, never
        // a mutation route (the 6.5 expectation updated, not weakened).
        expect($expenseRoutes)->toBe([
            'expenses [GET|HEAD]',
            'expenses/new [GET|HEAD]',
            'expenses/{expense} [GET|HEAD]',
            'expenses/{expense}/evidence [GET|HEAD]',
        ], 'the expense route surface is read-only screens + the evidence download — no edit, no delete');

        foreach ($expenseRoutes as $route) {
            expect($route)->toContain('[GET|HEAD]');
        }
    });

    it('leaves an approved expense\'s facts untouched by later attempts (a fresh expense corrects a mistake)', function () {
        $expense = expPending($this->service, $this->supervisor, $this->branch, 1200);
        [$approved] = $this->service->approve($expense->fresh(), $this->admin);
        $before = $approved->fresh()->toArray();

        try {
            $this->service->approve($approved->fresh(), $this->admin);
        } catch (ExpenseException) {
            // the named refusal
        }

        try {
            $this->service->reject($approved->fresh(), $this->admin, 'too late');
        } catch (ExpenseException) {
            // the named refusal
        }

        expect($approved->fresh()->toArray())->toBe($before, 'not one field changed');
    });
});

/*
|--------------------------------------------------------------------------
| The evidence route — private storage, authorized download only (all five roles)
|--------------------------------------------------------------------------
*/

describe('the evidence route — GET /expenses/{expense}/evidence', function () {
    it('streams the stored file to the authorized viewer with the expense-numbered download name', function () {
        $file = UploadedFile::fake()->image('receipt.jpg');
        $expense = $this->service->submit($this->supervisor, $this->branch, expenseHead('Repairs'), 800, $this->today, 'note', $file);

        $response = $this->actingAs($this->supervisor)->get(route('expenses.evidence', $expense));

        $response->assertStatus(200);
        expect($response->headers->get('Content-Disposition'))->toContain($expense->expense_number.'-evidence.jpg')
            ->and($response->headers->get('Content-Type'))->toContain('image/');

        // The admin (approver) too.
        $this->actingAs($this->admin)->get(route('expenses.evidence', $expense))->assertStatus(200);
    });

    it('the five-role matrix: submitter own + same-branch supervisor + admin → 200; other-branch supervisor, salesperson, online team → 403; an online supervisor sees only their own channel\'s expenses', function () {
        $expense = $this->service->submit($this->supervisor, $this->branch, expenseHead('Repairs'), 800, $this->today, 'note', UploadedFile::fake()->image('receipt.jpg'));
        $online = Branch::where('is_online_channel', true)->first();
        $onlineExpense = $this->service->submit(onlineSupervisor(), $online, expenseHead('Courier top-up'), 600, $this->today, 'note', UploadedFile::fake()->image('topup.jpg'));

        $this->actingAs($this->supervisor)->get(route('expenses.evidence', $expense))->assertStatus(200);
        $this->actingAs(supervisor($this->branch))->get(route('expenses.evidence', $expense))->assertStatus(200, 'a same-branch supervisor sees their branch\'s expenses');
        $this->actingAs($this->admin)->get(route('expenses.evidence', $expense))->assertStatus(200);

        $this->actingAs(supervisor(Branch::where('code', 'B2')->first()))->get(route('expenses.evidence', $expense))->assertForbidden();
        $this->actingAs(salesperson($this->branch))->get(route('expenses.evidence', $expense))->assertForbidden();
        $this->actingAs(onlineTeamMember())->get(route('expenses.evidence', $expense))->assertForbidden();
        $this->actingAs(onlineSupervisor())->get(route('expenses.evidence', $expense))->assertForbidden('an online supervisor holds expense.submit but not for a physical branch\'s rows');

        $this->actingAs(onlineSupervisor())->get(route('expenses.evidence', $onlineExpense))->assertStatus(200, 'their OWN online-channel expense is theirs');
    });

    it('is 404 for an expense without evidence and for a missing file — never a leak', function () {
        $withoutEvidence = expPending($this->service);
        $this->actingAs($this->admin)->get(route('expenses.evidence', $withoutEvidence))->assertNotFound();

        $withEvidence = $this->service->submit($this->supervisor, $this->branch, expenseHead('Repairs'), 800, $this->today, 'note', UploadedFile::fake()->image('receipt.jpg'));
        Storage::disk('local')->delete($withEvidence->evidence_path);

        $this->actingAs($this->admin)->get(route('expenses.evidence', $withEvidence))->assertNotFound();
    });

    it('the private file is NOT web-reachable: no public-disk copy, nothing under /storage, the public symlink never targets the private root', function () {
        $expense = $this->service->submit($this->supervisor, $this->branch, expenseHead('Repairs'), 800, $this->today, 'note', UploadedFile::fake()->image('receipt.jpg'));

        expect(Storage::disk('public')->exists($expense->evidence_path))->toBeFalse();

        // Even if the owner runs storage:link, the link targets storage/app/public — never the private root.
        $link = public_path('storage');

        if (is_link($link)) {
            expect(readlink($link))->not->toBe(storage_path('app/private'));
        }

        // Laravel 11 registers /storage/{path} for the local disk (serve =>
        // true) but ONLY honours SIGNED relative URLs on a private disk — an
        // unsigned request is refused (403 outside production, 404 in it).
        // The app never issues a signed URL for evidence; the ONLY way in is
        // the authorized controller above.
        $direct = $this->actingAs($this->admin)->get('/storage/'.$expense->evidence_path);

        expect($direct->status())->toBeIn([403, 404], 'an unsigned direct request never reaches the private file')
            ->and($direct->getContent())->not->toContain('JFIF');
    });
});

/*
|--------------------------------------------------------------------------
| The rule-11 type-set guard
|--------------------------------------------------------------------------
*/

describe('the type-set guard', function () {
    it('introduces ONLY the expense type', function () {
        $expense = expPending($this->service);

        $typesBefore = expLedgerTypeSet();

        $this->service->approve($expense->fresh(), $this->admin);

        expect(array_values(array_diff(expLedgerTypeSet(), $typesBefore)))->toBe([CashTransaction::TYPE_EXPENSE]);
    });
});
