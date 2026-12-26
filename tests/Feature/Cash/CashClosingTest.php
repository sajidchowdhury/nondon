<?php

/*

|--------------------------------------------------------------------------
| Session 6.3 — CashClosingService: WF-14 as a service (expected cash FROM the ledger)
|--------------------------------------------------------------------------
|
| Every acceptance criterion of docs/23 §Session 6.3 (the closing half) gets
| a named test (the races live in tests/Concurrency/
| CashClosingConcurrencyTest.php — the 3.12/6.1 split: RefreshDatabase's
| outer transaction hides committed fixture rows from a second connection):
|
|  - EXPECTED CASH FROM THE LEDGER (decision 5, ADR-028): each formula term
|    individually against a hand-seeded ledger — handover_in credit,
|    refund_disbursement debit, expense debit — then combined; opening_cash
|    from the chronologically PREVIOUS closing's counted_cash (never from
|    the mirror); the salesperson residue surfaced but EXCLUDED; every row
|    on the account counts (no type can be silently excluded); the online
|    channel closes on its own account (courier_settlement + advance_receipt
|    credits − refund debits).
|  - THE DAY WINDOW IN APPLICATION TIME (decision 16 — the 5.9 lesson
|    applied to money): with the DB session running UTC, a Dhaka 23:50 row
|    is in the day and a Dhaka 00:10 next-day row (= UTC 18:10 the previous
|    UTC date) is out; the closed-open interval [00:00, 24:00).
|  - SUBMIT (WF-14 steps 1-8): the row written ONCE with the three money
|    facts + the GENERATED discrepancy + app-side stamps; double-submit
|    safety (the friendly same-day guard, named, nothing written); the
|    money-only guard (NO ledger row of any type); immutability post-submit
|    (no update path; later ledger movements never re-derive the facts);
|    the validation refusals (negative count, malformed/overflow/future
|    dates, missing/inactive closing account); the audit INSIDE the
|    transaction + CashClosingSubmitted AFTER the commit.
|  - THE PERMISSION MATRIX (rule 8): all five roles — 200 vs the named
|    refusal — plus the same-branch rule and the admin's any-branch reach.
|
| The ledger fixtures are back-dated by DIRECT inserts with explicit
| performed_at stamps (the real ledger service always stamps now()); the
| mirror is kept consistent so the fixture is honest. Helpers are
| ccl-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cash\Events\CashClosingSubmitted;
use App\Modules\Cash\Exceptions\CashClosingException;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashClosing;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashClosingService;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

const CCL_DAY = '2026-12-20';

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->service = app(CashClosingService::class);
    $this->ledger = app(CashLedgerService::class);

    $this->branch = Branch::where('code', 'B1')->first();
    $this->otherBranch = Branch::where('code', 'B2')->first();
    $this->online = Branch::where('is_online_channel', true)->first();

    $this->branchAccount = cclBranchAccount($this->branch);
    $this->supervisor = supervisor($this->branch);
});

/*
|--------------------------------------------------------------------------
| Helpers (file-local, ccl-prefixed)
|--------------------------------------------------------------------------
*/

function cclBranchAccount(Branch $branch): CashAccount
{
    return CashAccount::where('account_type', $branch->is_online_channel ? CashAccount::TYPE_ONLINE_CHANNEL : CashAccount::TYPE_BRANCH)
        ->where('branch_id', $branch->id)
        ->firstOrFail();
}

/**
 * A back-dated ledger row on an account — a direct insert with an EXPLICIT
 * app-time performed_at (the real service always stamps now()). The mirror
 * is kept consistent (balance_after computed, current_balance updated) so
 * the seeded ledger is honest, never a fiction.
 */
function cclSeedRow(CashAccount $account, string $type, float $amount, string $performedAt, ?string $referenceType = null, ?int $referenceId = null): int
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
        'notes' => 'ccl seeded '.strtoupper($type),
    ]);

    CashAccount::query()->whereKey($account->id)->update(['current_balance' => $balance]);

    return $id;
}

/** Fund an account the honest way — an opening_balance row + mirror via the REAL ledger service. */
function cclFund(CashLedgerService $ledger, CashAccount $account, float $amount): void
{
    DB::transaction(fn () => $ledger->post($account, CashTransaction::TYPE_OPENING_BALANCE, $amount, null, null, adminUser(), 'test opening balance'));

    $account->refresh();
}

/** A hand-seeded PREVIOUS closing — the counted truth carried forward. */
function cclSeedClosing(Branch $branch, string $date, float $counted, float $expected = 0.0): CashClosing
{
    return CashClosing::create([
        'branch_id' => $branch->id,
        'closing_date' => $date,
        'opening_cash' => 0,
        'expected_closing_cash' => $expected,
        'counted_cash' => $counted,
        'status' => CashClosing::STATUS_SUBMITTED,
        'submitted_by' => User::factory()->create()->id,
        'submitted_at' => now(),
    ]);
}

/** The global set of transaction types currently in the ledger. */
function cclLedgerTypeSet(): array
{
    return CashTransaction::query()->distinct()->orderBy('transaction_type')->pluck('transaction_type')->all();
}

/*
|--------------------------------------------------------------------------
| computeExpected — expected cash FROM the ledger (decision 5)
|--------------------------------------------------------------------------
*/

describe('computeExpected — the ledger-derived formula (decision 5, ADR-028)', function () {
    it('returns ZERO expected for a branch with no previous closing and an empty day', function () {
        $expected = $this->service->computeExpected($this->branch, CCL_DAY);

        expect($expected['opening_cash'])->toBe(0.0)
            ->and($expected['expected_closing_cash'])->toBe(0.0)
            ->and($expected['credits'])->toBe([])
            ->and($expected['debits'])->toBe([])
            ->and($expected['previous_closing'])->toBeNull()
            ->and($expected['account']->id)->toBe($this->branchAccount->id)
            ->and($expected['window']['start']->toDateTimeString())->toBe(CCL_DAY.' 00:00:00')
            ->and($expected['window']['end']->toDateTimeString())->toBe('2026-12-21 00:00:00', 'the closed-open day window [00:00, 24:00)');
    });

    it('counts the handover_in term: the branch drawer is funded through handovers', function () {
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_HANDOVER_IN, 500, CCL_DAY.' 10:00:00');

        $expected = $this->service->computeExpected($this->branch, CCL_DAY);

        expect($expected['handover_in'])->toBe(500.0)
            ->and($expected['credits'])->toBe([CashTransaction::TYPE_HANDOVER_IN => 500.0])
            ->and($expected['expected_closing_cash'])->toBe(500.0);
    });

    it('counts the refund term: a refund_disbursement debit leaves the drawer', function () {
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_REFUND_DISBURSEMENT, -200, CCL_DAY.' 11:00:00', 'return', 7);

        $expected = $this->service->computeExpected($this->branch, CCL_DAY);

        expect($expected['refunds'])->toBe(200.0)
            ->and($expected['debits'])->toBe([CashTransaction::TYPE_REFUND_DISBURSEMENT => 200.0])
            ->and($expected['expected_closing_cash'])->toBe(-200.0, 'honest: the drawer paid out refunds with no opening — expected may sit below zero');
    });

    it('counts the expense term: an approved expense debit leaves the drawer (the 6.5 writer\'s rows are pre-counted)', function () {
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_EXPENSE, -100, CCL_DAY.' 12:00:00', 'expense', 3);

        $expected = $this->service->computeExpected($this->branch, CCL_DAY);

        expect($expected['expenses'])->toBe(100.0)
            ->and($expected['debits'])->toBe([CashTransaction::TYPE_EXPENSE => 100.0])
            ->and($expected['expected_closing_cash'])->toBe(-100.0);
    });

    it('combines the terms — opening + handover_in − refunds − expenses — and returns the per-type lines for the 6.7 breakdown', function () {
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_HANDOVER_IN, 500, CCL_DAY.' 09:00:00', 'cash_handover', 1);
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_HANDOVER_IN, 250, CCL_DAY.' 15:00:00', 'cash_handover', 2);
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_REFUND_DISBURSEMENT, -200, CCL_DAY.' 11:00:00', 'return', 7);
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_EXPENSE, -100, CCL_DAY.' 12:00:00', 'expense', 3);
        cclSeedClosing($this->branch, '2026-12-19', 1000);

        $expected = $this->service->computeExpected($this->branch, CCL_DAY);

        expect($expected['opening_cash'])->toBe(1000.0)
            ->and($expected['handover_in'])->toBe(750.0)
            ->and($expected['refunds'])->toBe(200.0)
            ->and($expected['expenses'])->toBe(100.0)
            ->and($expected['net_movements'])->toBe(450.0)
            ->and($expected['expected_closing_cash'])->toBe(1450.0)
            ->and($expected['credits'])->toBe([CashTransaction::TYPE_HANDOVER_IN => 750.0])
            ->and($expected['debits'])->toBe([CashTransaction::TYPE_EXPENSE => 100.0, CashTransaction::TYPE_REFUND_DISBURSEMENT => 200.0]);
    });

    it('takes opening_cash from the chronologically PREVIOUS closing\'s counted_cash — never from the mirror', function () {
        cclSeedClosing($this->branch, '2026-12-18', 111);
        cclSeedClosing($this->branch, '2026-12-19', 300);
        cclSeedClosing($this->otherBranch, '2026-12-19', 999); // another branch's closing — never this branch's opening
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_HANDOVER_IN, 50, CCL_DAY.' 10:00:00');

        // The MIRROR disagrees on purpose — the opening is the previous
        // COUNTED truth (decision 5), not the fast-read balance.
        $this->branchAccount->update(['current_balance' => 99999]);

        $expected = $this->service->computeExpected($this->branch, CCL_DAY);

        expect($expected['opening_cash'])->toBe(300.0, 'the chronologically previous closing for THIS branch (12-19), not the older one and not another branch\'s')
            ->and($expected['previous_closing']->id)->toBe(CashClosing::where('branch_id', $this->branch->id)->where('closing_date', '2026-12-19')->first()->id)
            ->and($expected['expected_closing_cash'])->toBe(350.0);
    });

    it('ignores rows OUTSIDE the day — yesterday\'s handover and tomorrow\'s refund never leak into the window', function () {
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_HANDOVER_IN, 500, '2026-12-19 23:59:59');
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_HANDOVER_IN, 300, CCL_DAY.' 10:00:00');
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_REFUND_DISBURSEMENT, -50, '2026-12-21 00:00:00');

        $expected = $this->service->computeExpected($this->branch, CCL_DAY);

        expect($expected['expected_closing_cash'])->toBe(300.0)
            ->and($expected['credits'])->toBe([CashTransaction::TYPE_HANDOVER_IN => 300.0])
            ->and($expected['debits'])->toBe([]);
    });

    it('reads EVERY row on the account in the window — a type outside the named terms counts; nothing can be silently excluded', function () {
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_HANDOVER_IN, 500, CCL_DAY.' 10:00:00');
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_SUPPLIER_PAYMENT, -80, CCL_DAY.' 13:00:00', 'supplier_payment', 4);
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_ADJUSTMENT, 25, CCL_DAY.' 14:00:00', 'cash_closing', 9);

        $expected = $this->service->computeExpected($this->branch, CCL_DAY);

        expect($expected['credits'])->toBe([
            CashTransaction::TYPE_ADJUSTMENT => 25.0,
            CashTransaction::TYPE_HANDOVER_IN => 500.0,
        ])
            ->and($expected['debits'])->toBe([CashTransaction::TYPE_SUPPLIER_PAYMENT => 80.0])
            ->and($expected['expected_closing_cash'])->toBe(445.0);
    });

    it('surfaces the salesperson residue as an INFORMATIONAL line — never mixed into expected (decision 5)', function () {
        $salesperson = salesperson($this->branch);
        $account = DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salesperson));
        cclFund($this->ledger, $account, 800);

        // Another branch's salesperson balance is invisible to this branch.
        $other = salesperson($this->otherBranch);
        cclFund($this->ledger, DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($other)), 777);

        cclSeedRow($this->branchAccount, CashTransaction::TYPE_HANDOVER_IN, 120, CCL_DAY.' 10:00:00');

        $expected = $this->service->computeExpected($this->branch, CCL_DAY);

        expect($expected['salesperson_residue'])->toBe(800.0, '"cash not yet handed over" = Σ this branch\'s users\' salesperson balances')
            ->and($expected['expected_closing_cash'])->toBe(120.0, 'the residue is NOT part of expected cash');
    });

    it('closes the online channel on its online_channel account — courier_settlement + advance_receipt credits minus refund debits', function () {
        $onlineAccount = cclBranchAccount($this->online);

        cclSeedRow($onlineAccount, CashTransaction::TYPE_COURIER_SETTLEMENT, 1200, CCL_DAY.' 09:00:00', 'courier_settlement', 2);
        cclSeedRow($onlineAccount, CashTransaction::TYPE_ADVANCE_RECEIPT, 300, CCL_DAY.' 10:00:00', 'return', 8);
        cclSeedRow($onlineAccount, CashTransaction::TYPE_REFUND_DISBURSEMENT, -400, CCL_DAY.' 11:00:00', 'return', 9);
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_HANDOVER_IN, 5000, CCL_DAY.' 12:00:00');

        $expected = $this->service->computeExpected($this->online, CCL_DAY);

        expect($expected['account']->id)->toBe($onlineAccount->id)
            ->and($expected['account']->account_type)->toBe(CashAccount::TYPE_ONLINE_CHANNEL)
            ->and($expected['courier_settlement'])->toBe(1200.0)
            ->and($expected['credits'])->toBe([
                CashTransaction::TYPE_ADVANCE_RECEIPT => 300.0,
                CashTransaction::TYPE_COURIER_SETTLEMENT => 1200.0,
            ], 'ADR-026\'s Path B reimbursement IS money into the channel\'s custody')
            ->and($expected['refunds'])->toBe(400.0)
            ->and($expected['handover_in'])->toBe(0.0, 'a physical branch\'s handover never appears on the online channel')
            ->and($expected['expected_closing_cash'])->toBe(1100.0)
            ->and($expected['salesperson_residue'])->toBe(0.0, 'no salesperson drawers on the online channel');
    });

    it('refuses a malformed or overflow closing date (2026-02-31 overflows and is refused)', function () {
        foreach (['2026-02-31', '20-12-2026', 'not-a-date', '2026-13-01'] as $bad) {
            try {
                $this->service->computeExpected($this->branch, $bad);
                $this->fail("date '{$bad}' must be refused");
            } catch (CashClosingException $e) {
                expect($e->getMessage())->toContain('not a real calendar day');
            }
        }
    });
});

/*
|--------------------------------------------------------------------------
| The day window — application time (decision 16, the 5.9 lesson)
|--------------------------------------------------------------------------
*/

describe('the day window is computed in APPLICATION time — never by the DB session clock', function () {
    it('bins rows by the Dhaka day even with the DB session running UTC: a 23:50 row is in, a 00:10 next-day row (= 18:10 UTC today) is out', function () {
        // The 5.9 posture: the database session clock runs UTC while "today"
        // is Asia/Dhaka (UTC+6). A DATE(performed_at) computation in UTC
        // would bin the Dhaka 00:10 row into the PREVIOUS day's window —
        // the vanish-window class of bug, applied to money.
        DB::statement("set timezone to 'UTC'");

        try {
            cclSeedRow($this->branchAccount, CashTransaction::TYPE_HANDOVER_IN, 100, CCL_DAY.' 23:50:00');   // UTC 17:50 — in
            cclSeedRow($this->branchAccount, CashTransaction::TYPE_HANDOVER_IN, 7, '2026-12-21 00:10:00');    // UTC 20th 18:10 — OUT of the day
            cclSeedRow($this->branchAccount, CashTransaction::TYPE_HANDOVER_IN, 10, CCL_DAY.' 00:00:00');    // UTC 19th 18:00 — the exact midnight boundary, IN
            cclSeedRow($this->branchAccount, CashTransaction::TYPE_HANDOVER_IN, 5, '2026-12-19 23:59:59');  // the previous day's last second — OUT

            $expected = $this->service->computeExpected($this->branch, CCL_DAY);

            expect($expected['expected_closing_cash'])->toBe(110.0, '100 (23:50 Dhaka) + 10 (00:00 boundary) — the 00:10 next-day row and the previous day\'s last second are out')
                ->and($expected['window']['start']->toDateTimeString())->toBe(CCL_DAY.' 00:00:00')
                ->and($expected['window']['end']->toDateTimeString())->toBe('2026-12-21 00:00:00');

            // The straddling row belongs to the NEXT day's closing.
            $next = $this->service->computeExpected($this->branch, '2026-12-21');

            expect($next['expected_closing_cash'])->toBe(7.0, 'no previous closing → opening 0; the 00:10 row is THIS day\'s');
        } finally {
            DB::statement("set timezone to 'Asia/Dhaka'");
        }
    });

    it('stamps submitted_at with the APP clock (decision 16)', function () {
        $before = now();

        $closing = $this->service->submit($this->branch, $this->supervisor, CCL_DAY, 0);

        expect($closing->submitted_at->toDateTimeString())->toBeGreaterThanOrEqual($before->copy()->subSecond()->toDateTimeString())
            ->and($closing->submitted_at->timezone->getName())->toBe(config('app.timezone'));
    });
});

/*
|--------------------------------------------------------------------------
| submit — WF-14 steps 1-8
|--------------------------------------------------------------------------
*/

describe('submit — the daily closing document', function () {
    it('writes the closing ONCE: submitted, the three money facts, the GENERATED discrepancy, app-side stamps, untouched resolution fields', function () {
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_HANDOVER_IN, 500, CCL_DAY.' 10:00:00', 'cash_handover', 1);
        cclSeedClosing($this->branch, '2026-12-19', 1000);

        $closing = $this->service->submit($this->branch, $this->supervisor, CCL_DAY, 1430.50, 'end of day');

        $row = CashClosing::query()->findOrFail($closing->id);

        expect($row->status)->toBe(CashClosing::STATUS_SUBMITTED)
            ->and($row->closing_date->toDateString())->toBe(CCL_DAY)
            ->and((float) $row->opening_cash)->toBe(1000.0, 'the previous closing\'s counted truth')
            ->and((float) $row->expected_closing_cash)->toBe(1500.0, '1000 opening + 500 handover_in')
            ->and((float) $row->counted_cash)->toBe(1430.5)
            ->and((float) $row->discrepancy)->toBe(-69.5, 'GENERATED ALWAYS AS (counted − expected) STORED — the DB\'s derived fact')
            ->and((int) $row->submitted_by)->toBe((int) $this->supervisor->id)
            ->and($row->submitted_at)->not->toBeNull()
            ->and($row->investigated_by)->toBeNull()
            ->and($row->resolution_notes)->toBeNull()
            ->and($row->resolved_at)->toBeNull('the resolution fields belong to 6.4');

        // The table has exactly one row for the branch/day (the seeded 12-19
        // closing is another day).
        expect(CashClosing::query()->where('branch_id', $this->branch->id)->where('closing_date', CCL_DAY)->count())->toBe(1);
    });

    it('is double-submit safe: the friendly same-day guard refuses with the NAMED message and writes nothing', function () {
        $first = $this->service->submit($this->branch, $this->supervisor, CCL_DAY, 500);

        try {
            $this->service->submit($this->branch, $this->supervisor, CCL_DAY, 500, 'double submit');
            $this->fail('the second same-day submit must be refused');
        } catch (CashClosingException $e) {
            expect($e->getMessage())->toContain('ALREADY submitted')
                ->toContain('closing #'.$first->id)
                ->toContain('same-day guard');
        }

        expect(CashClosing::query()->where('branch_id', $this->branch->id)->count())->toBe(1, 'no second row')
            ->and(AuditLog::where('action', 'cash.closing.submit')->count())->toBe(1, 'no second audit');
    });

    it('writes NO ledger row of any type — closings observe, they never move money (the money-only guard)', function () {
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_HANDOVER_IN, 500, CCL_DAY.' 10:00:00');

        $rowsBefore = CashTransaction::count();
        $typesBefore = cclLedgerTypeSet();
        $mirrorBefore = (float) $this->branchAccount->fresh()->current_balance;

        $this->service->submit($this->branch, $this->supervisor, CCL_DAY, 450);

        expect(CashTransaction::count())->toBe($rowsBefore, 'the closing wrote ZERO ledger rows')
            ->and(cclLedgerTypeSet())->toBe($typesBefore)
            ->and((float) $this->branchAccount->fresh()->current_balance)->toBe($mirrorBefore, 'the mirror is untouched — a discrepancy is a FACT recorded, never a money movement')
            ->and(CashTransaction::where('reference_type', CashTransaction::REFERENCE_TYPE_CASH_CLOSING)->count())->toBe(0, 'the cash_closing reference is reserved, never written');
    });

    it('is immutable post-submit: no update path exists, and later ledger movements never re-derive the stored facts', function () {
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_HANDOVER_IN, 500, CCL_DAY.' 10:00:00');

        $closing = $this->service->submit($this->branch, $this->supervisor, CCL_DAY, 480);

        // A handover lands AFTER the closing — the stored snapshot never moves.
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_HANDOVER_IN, 1000, CCL_DAY.' 23:00:00');

        $row = $closing->fresh();

        expect((float) $row->expected_closing_cash)->toBe(500.0, 'the closing is a snapshot — never recomputed')
            ->and((float) $row->counted_cash)->toBe(480.0)
            ->and((float) $row->discrepancy)->toBe(-20.0)
            ->and($row->status)->toBe(CashClosing::STATUS_SUBMITTED);

        // The service exposes exactly the two operations — no update path.
        $publicMethods = collect((new ReflectionClass(CashClosingService::class))->getMethods(ReflectionMethod::IS_PUBLIC))
            ->map(fn ($m) => $m->name)
            ->reject(fn ($m) => $m === '__construct')
            ->values()
            ->all();

        expect($publicMethods)->toBe(['computeExpected', 'submit']);

        // A direct write to the GENERATED column is refused by the DB.
        try {
            DB::table('cash_closings')->where('id', $row->id)->update(['discrepancy' => 0]);
            $this->fail('the GENERATED column must refuse writes');
        } catch (QueryException $e) {
            expect($e->errorInfo[0] ?? null)->toBe('428C9', 'SQLSTATE generated_always — the GENERATED ALWAYS AS column is derived, never writable');
        }
    });

    it('refuses a NEGATIVE counted amount; an EMPTY drawer (0.00) is a legitimate count', function () {
        try {
            $this->service->submit($this->branch, $this->supervisor, CCL_DAY, -1);
            $this->fail('a negative count must be refused');
        } catch (CashClosingException $e) {
            expect($e->getMessage())->toContain('negative');
        }

        expect(CashClosing::count())->toBe(0);

        $closing = $this->service->submit($this->branch, $this->supervisor, CCL_DAY, 0);

        expect((float) $closing->counted_cash)->toBe(0.0)
            ->and((float) $closing->discrepancy)->toBe(0.0);
    });

    it('refuses a malformed date, an overflow date and a FUTURE date — each with the named message', function () {
        foreach (['2026-02-31', 'nope'] as $bad) {
            try {
                $this->service->submit($this->branch, $this->supervisor, $bad, 0);
                $this->fail("date '{$bad}' must be refused");
            } catch (CashClosingException $e) {
                expect($e->getMessage())->toContain('not a real calendar day');
            }
        }

        try {
            $this->service->submit($this->branch, $this->supervisor, now()->addDay()->toDateString(), 0);
            $this->fail('a future closing date must be refused');
        } catch (CashClosingException $e) {
            expect($e->getMessage())->toContain('has not happened yet');
        }

        expect(CashClosing::count())->toBe(0)
            ->and(AuditLog::where('action', 'cash.closing.submit')->count())->toBe(0, 'a refused submit leaves no audit row');
    });

    it('refuses a branch with NO closing account, and an INACTIVE closing account', function () {
        $accountless = Branch::factory()->create(['is_online_channel' => false]);
        $admin = adminUser();

        try {
            $this->service->submit($accountless, $admin, CCL_DAY, 0);
            $this->fail('a branch with no closing account must be refused');
        } catch (CashClosingException $e) {
            expect($e->getMessage())->toContain('no branch cash account');
        }

        $this->branchAccount->update(['is_active' => false]);

        try {
            $this->service->submit($this->branch, $this->supervisor, CCL_DAY, 0);
            $this->fail('an inactive closing account must be refused');
        } catch (CashClosingException $e) {
            expect($e->getMessage())->toContain('INACTIVE');
        }

        expect(CashClosing::count())->toBe(0);
    });

    it('audits cash.closing.submit INSIDE the transaction (category cash, the full breakdown) and dispatches CashClosingSubmitted AFTER the commit', function () {
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_HANDOVER_IN, 500, CCL_DAY.' 10:00:00', 'cash_handover', 1);
        cclSeedRow($this->branchAccount, CashTransaction::TYPE_REFUND_DISBURSEMENT, -200, CCL_DAY.' 11:00:00', 'return', 7);
        $salesperson = salesperson($this->branch);
        cclFund($this->ledger, DB::transaction(fn () => $this->ledger->resolveSalespersonAccount($salesperson)), 80);

        Event::fake([CashClosingSubmitted::class]);

        $closing = $this->service->submit($this->branch, $this->supervisor, CCL_DAY, 250, 'the bundle was short');

        $audit = AuditLog::where('action', 'cash.closing.submit')->firstOrFail();

        expect($audit->category)->toBe('cash')
            ->and($audit->reference_type)->toBe(CashTransaction::REFERENCE_TYPE_CASH_CLOSING)
            ->and((int) $audit->reference_id)->toBe((int) $closing->id)
            ->and((int) $audit->user_id)->toBe((int) $this->supervisor->id)
            ->and((int) $audit->branch_id)->toBe((int) $this->branch->id)
            ->and($audit->reason)->toBe('the bundle was short')
            ->and($audit->new_values['closing_date'])->toBe(CCL_DAY)
            ->and((float) $audit->new_values['opening_cash'])->toBe(0.0)
            ->and((float) $audit->new_values['expected_closing_cash'])->toBe(300.0)
            ->and((float) $audit->new_values['counted_cash'])->toBe(250.0)
            ->and((float) $audit->new_values['discrepancy'])->toBe(-50.0)
            ->and($audit->new_values['ledger_credits'])->toEqual([CashTransaction::TYPE_HANDOVER_IN => 500.0], 'JSON carries whole-number floats as ints — the VALUES are exact')
            ->and($audit->new_values['ledger_debits'])->toEqual([CashTransaction::TYPE_REFUND_DISBURSEMENT => 200.0])
            ->and((float) $audit->new_values['salesperson_residue'])->toBe(80.0, 'informational — carried in the audit, never in expected')
            ->and($audit->new_values['window']['timezone'])->toBe(config('app.timezone'));

        Event::assertDispatchedTimes(CashClosingSubmitted::class, 1);
        Event::assertDispatched(CashClosingSubmitted::class, fn (CashClosingSubmitted $e) => $e->closingId === (int) $closing->id
            && $e->branchId === (int) $this->branch->id
            && $e->closingDate === CCL_DAY
            && $e->expectedCash === 300.0
            && $e->countedCash === 250.0
            && $e->discrepancy === -50.0);

        // A REFUSED duplicate dispatches nothing (the event is post-commit only).
        try {
            $this->service->submit($this->branch, $this->supervisor, CCL_DAY, 250);
        } catch (CashClosingException) {
            // the named refusal
        }

        Event::assertDispatchedTimes(CashClosingSubmitted::class, 1);
    });

    it('locks the closing account BEFORE computing — the structural precondition of the under-lock computation (decision 5)', function () {
        $source = file_get_contents(app_path('Modules/Cash/Services/CashClosingService.php'));

        $lock = strpos($source, '$account = $this->lockClosingAccount($branch);');
        $guard = strpos($source, "CashClosingException::alreadySubmitted(\$existing, 'the same-day guard')");
        $compute = strpos($source, '$expected = $this->computeFor($branch, $account, $date);');
        $insert = strpos($source, 'CashClosing::create([');

        expect($lock)->not->toBeFalse()
            ->and($guard)->toBeGreaterThan($lock, 'the friendly duplicate guard runs under the account lock')
            ->and($compute)->toBeGreaterThan($guard, 'expected is computed UNDER the lock')
            ->and($insert)->toBeGreaterThan($compute)
            ->and($source)->toContain('->lockForUpdate()');
    });
});

/*
|--------------------------------------------------------------------------
| The permission matrix — all five roles (rule 8)
|--------------------------------------------------------------------------
*/

describe('the permission matrix — five roles, the same-branch rule, the admin reach', function () {
    it('allows: branch supervisor on their branch, online supervisor on the online channel, admin on ANY branch', function () {
        $onlineAccount = cclBranchAccount($this->online);

        $own = $this->service->submit($this->branch, $this->supervisor, CCL_DAY, 0);
        $onlineClosing = $this->service->submit($this->online, onlineSupervisor(), CCL_DAY, 0);
        $otherBranchClosing = $this->service->submit($this->otherBranch, adminUser(), CCL_DAY, 0);

        expect($own->status)->toBe(CashClosing::STATUS_SUBMITTED)
            ->and((int) $onlineClosing->branch_id)->toBe((int) $this->online->id)
            ->and((int) $otherBranchClosing->branch_id)->toBe((int) $this->otherBranch->id)
            ->and((float) $onlineAccount->fresh()->current_balance)->toBe(0.0);
    });

    it('refuses: a salesperson and an online team member (no token), a supervisor on ANOTHER branch, the online supervisor on a physical branch — each NAMED, zero rows', function () {
        $attempts = [
            'salesperson (no token)' => fn () => $this->service->submit($this->branch, salesperson($this->branch), CCL_DAY, 0),
            'online_team (no token)' => fn () => $this->service->submit($this->online, onlineTeamMember(), CCL_DAY, 0),
            'supervisor on ANOTHER branch (same-branch rule)' => fn () => $this->service->submit($this->otherBranch, $this->supervisor, CCL_DAY, 0),
            'online supervisor on a physical branch (same-branch rule)' => fn () => $this->service->submit($this->branch, onlineSupervisor(), CCL_DAY, 0),
        ];

        foreach ($attempts as $label => $attempt) {
            try {
                $attempt();
                $this->fail("{$label} must be refused");
            } catch (CashClosingException $e) {
                expect($e->getMessage())->toBeString();
            }
        }

        expect(CashClosing::count())->toBe(0, 'no refused submit leaves a row')
            ->and(AuditLog::where('action', 'cash.closing.submit')->count())->toBe(0, 'nor an audit row');

        // The named messages, specifically.
        try {
            $this->service->submit($this->branch, salesperson($this->branch), CCL_DAY, 0);
        } catch (CashClosingException $e) {
            expect($e->getMessage())->toContain('cash.closing.submit permission');
        }

        try {
            $this->service->submit($this->otherBranch, $this->supervisor, CCL_DAY, 0);
        } catch (CashClosingException $e) {
            expect($e->getMessage())->toContain('not assigned to branch #'.$this->otherBranch->id);
        }
    });
});
