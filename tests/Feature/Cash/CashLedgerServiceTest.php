<?php

/*
|--------------------------------------------------------------------------
| Session 6.1 — CashLedgerService: the ONE sanctioned ledger writer
|--------------------------------------------------------------------------
|
| Every service acceptance criterion of docs/23 §Session 6.1 deliverable
| 3 gets a named test (the concurrency races live in tests/Concurrency/
| CashLedgerConcurrencyTest.php — the 3.12/4.x split, because
| RefreshDatabase's outer transaction would hide committed fixture rows
| from a second connection):
|
|  - TYPE-SET ENFORCEMENT: exactly the seven declared types are accepted;
|    an unknown type is refused with the exception NAMING it (the R2-guard
|    philosophy); the Phase 4/5 writer types are refused HERE (they belong
|    to their own proven writers); `bank_deposit` is refused (re-deferred,
|    docs/24 §4.6 — no session may "fix" it);
|  - ZERO REFUSAL: the amount <> 0 CHECK's app-side mirror;
|  - INACTIVE REFUSAL: is_active = false refuses NEW postings (decision 8);
|  - NO BALANCE GATE (ADR-025): a debit may take the mirror below zero —
|    the ONE exception (the handover custody gate) is 6.2's, not here;
|  - ATOMICITY: the ledger row + mirror update share the transaction —
|    balance_after is exact and the mirror equals sum(ledger);
|  - APP-SIDE performed_at (decision 16 — the 5.9 lesson): the row's
|    timestamp is the app clock, never the DB session clock;
|  - postPair(): two legs, shared reference, both mirrors, ascending-id
|    locking by construction (both argument orders behave identically),
|    distinct-account refusal;
|  - LAZY SALESPERSON PROVISIONING (decision 8): first-touch creates,
|    second touch reuses, branch_id NULL, no bulk seeding (the real
|    two-connection first-touch race is in the concurrency suite);
|  - GUARD-VISIBLE TYPE SET: the DECLARED_TYPES constant is the contract
|    the writer guard + the flow sessions' rule-11 tests pin.
*/

use App\Modules\Cash\Exceptions\CashLedgerException;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->service = app(CashLedgerService::class);
    $this->actor = User::factory()->create();
    $this->branchAccount = CashAccount::where('account_type', CashAccount::TYPE_BRANCH)
        ->where('branch_id', Branch::where('is_online_channel', false)->orderBy('id')->first()->id)
        ->firstOrFail();
});

/*
|--------------------------------------------------------------------------
| Helpers (file-local, clg-prefixed)
|--------------------------------------------------------------------------
*/

/** Fund an account the honest way — an opening_balance row + mirror, via the REAL service. */
function clgFund(CashLedgerService $service, CashAccount $account, float $amount, ?User $actor = null): CashTransaction
{
    return DB::transaction(fn () => $service->post(
        $account,
        CashTransaction::TYPE_OPENING_BALANCE,
        $amount,
        null,
        null,
        $actor,
        'test opening balance'
    ));
}

/*
|--------------------------------------------------------------------------
| The declared type set
|--------------------------------------------------------------------------
*/

describe('the declared type set — the writer contract', function () {
    it('declares EXACTLY the seven Phase 6 types (docs/23 §3.7 decision 3)', function () {
        expect(CashLedgerService::DECLARED_TYPES)->toBe([
            CashTransaction::TYPE_SALE_COLLECTION,
            CashTransaction::TYPE_HANDOVER_OUT,
            CashTransaction::TYPE_HANDOVER_IN,
            CashTransaction::TYPE_EXPENSE,
            CashTransaction::TYPE_ADJUSTMENT,
            CashTransaction::TYPE_OPENING_BALANCE,
            CashTransaction::TYPE_SUPPLIER_PAYMENT,
        ]);
    });

    it('accepts every declared type and records the row', function () {
        foreach (CashLedgerService::DECLARED_TYPES as $index => $type) {
            DB::transaction(fn () => $this->service->post(
                $this->branchAccount,
                $type,
                10.0 + $index, // non-zero, distinct
                'test_reference',
                $index + 1,
                $this->actor
            ));
        }

        expect(CashTransaction::whereIn('transaction_type', CashLedgerService::DECLARED_TYPES)->count())
            ->toBe(count(CashLedgerService::DECLARED_TYPES));
    });

    it('refuses an unknown type with the exception NAMING it (the R2-guard philosophy)', function () {
        try {
            DB::transaction(fn () => $this->service->post(
                $this->branchAccount,
                'mystery_money',
                100,
                null,
                null,
                $this->actor
            ));
            $this->fail('the unknown type must be refused');
        } catch (CashLedgerException $e) {
            expect($e->getMessage())->toContain('mystery_money')
                ->and($e->getMessage())->toContain('CashLedgerService');
        }

        expect(CashTransaction::count())->toBe(0, 'no ledger row is written');
    });

    it('refuses the Phase 4/5 writer types HERE (they belong to their own proven writers)', function () {
        foreach ([CashTransaction::TYPE_COURIER_SETTLEMENT, CashTransaction::TYPE_REFUND_DISBURSEMENT, CashTransaction::TYPE_ADVANCE_RECEIPT] as $foreignType) {
            try {
                DB::transaction(fn () => $this->service->post($this->branchAccount, $foreignType, 100, null, null, $this->actor));
                $this->fail("{$foreignType} must not be writable through CashLedgerService");
            } catch (CashLedgerException $e) {
                expect($e->getMessage())->toContain($foreignType);
            }
        }
    });

    it('refuses bank_deposit (re-deferred with recorded semantics — docs/24 §4.6, no session may "fix" it)', function () {
        try {
            DB::transaction(fn () => $this->service->post($this->branchAccount, 'bank_deposit', 100, null, null, $this->actor));
            $this->fail('bank_deposit has NO Phase 6 writer');
        } catch (CashLedgerException $e) {
            expect($e->getMessage())->toContain('bank_deposit');
        }
    });

    it('refuses zero amounts — the ledger records money that MOVED (the CHECK mirror)', function () {
        try {
            DB::transaction(fn () => $this->service->post(
                $this->branchAccount,
                CashTransaction::TYPE_OPENING_BALANCE,
                0.0,
                null,
                null,
                $this->actor
            ));
            $this->fail('the zero amount must be refused');
        } catch (CashLedgerException $e) {
            expect($e->getMessage())->toContain('non-zero');
        }

        expect(CashTransaction::count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| post() — the single-account row
|--------------------------------------------------------------------------
*/

describe('post() — one ledger row + one mirror update, one transaction', function () {
    it('computes balance_after under the lock and keeps mirror == sum(ledger)', function () {
        clgFund($this->service, $this->branchAccount, 1000, $this->actor);
        clgFund($this->service, $this->branchAccount, 250, $this->actor);

        $this->branchAccount->refresh();

        expect((float) $this->branchAccount->current_balance)->toBe(1250.0);

        $ledgerSum = (float) CashTransaction::where('cash_account_id', $this->branchAccount->id)->sum('amount');

        expect($ledgerSum)->toBe(1250.0, 'the mirror equals the ledger — the writer invariant');
    });

    it('writes the reference, actor, notes, and an APP-SIDE performed_at (decision 16)', function () {
        $before = now();

        $row = DB::transaction(fn () => $this->service->post(
            $this->branchAccount,
            CashTransaction::TYPE_ADJUSTMENT,
            -50,
            'cash_closing',
            42,
            $this->actor,
            'admin-accepted shortage'
        ));

        $after = now();

        expect($row->reference_type)->toBe('cash_closing')
            ->and($row->reference_id)->toBe(42)
            ->and($row->performed_by)->toBe($this->actor->id)
            ->and($row->notes)->toBe('admin-accepted shortage')
            ->and($row->performed_at->between($before->subSeconds(1), $after->addSeconds(1)))->toBeTrue('app clock, not the DB session clock (the 5.9 lesson)');
    });

    it('NEVER refuses a debit for balance (ADR-025) — the mirror may go below zero', function () {
        $row = DB::transaction(fn () => $this->service->post(
            $this->branchAccount,
            CashTransaction::TYPE_EXPENSE,
            -300,
            'expense',
            1,
            $this->actor
        ));

        $this->branchAccount->refresh();

        expect((float) $row->balance_after)->toBe(-300.0)
            ->and((float) $this->branchAccount->current_balance)->toBe(-300.0, 'honest ledger reality, not an error');
    });

    it('refuses INACTIVE accounts for NEW postings (decision 8 — the admin off-switch)', function () {
        $this->branchAccount->update(['is_active' => false]);

        try {
            DB::transaction(fn () => $this->service->post(
                $this->branchAccount,
                CashTransaction::TYPE_OPENING_BALANCE,
                100,
                null,
                null,
                $this->actor
            ));
            $this->fail('the inactive account must refuse new postings');
        } catch (CashLedgerException $e) {
            expect($e->getMessage())->toContain('INACTIVE');
        }

        expect(CashTransaction::count())->toBe(0)
            ->and($this->branchAccount->fresh()->current_balance)->toBe('0.00', 'existing rows are never mutated');
    });

    it('rolls back atomically with the caller — a failing caller leaves NO ledger row and NO mirror change', function () {
        $before = (float) $this->branchAccount->current_balance;

        try {
            DB::transaction(function () {
                // The posting succeeds inside the caller's transaction…
                app(CashLedgerService::class)->post(
                    $this->branchAccount,
                    CashTransaction::TYPE_OPENING_BALANCE,
                    777,
                    null,
                    null,
                    $this->actor
                );

                // …then the caller fails for its own reasons.
                throw new RuntimeException('caller decided to roll back');
            });
        } catch (RuntimeException) {
            // expected
        }

        expect(CashTransaction::count())->toBe(0, 'the ledger row rolled back WITH the caller')
            ->and((float) $this->branchAccount->fresh()->current_balance)->toBe($before);
    });

    it('posts the reference-less opening_balance row (the ONE reference-less kind)', function () {
        $row = clgFund($this->service, $this->branchAccount, 500);

        expect($row->reference_type)->toBeNull()
            ->and($row->reference_id)->toBeNull()
            ->and((float) $row->balance_after)->toBe(500.0);
    });
});

/*
|--------------------------------------------------------------------------
| postPair() — the two-account move
|--------------------------------------------------------------------------
*/

describe('postPair() — the handover-style two-account move', function () {
    it('writes two legs sharing ONE reference and updates BOTH mirrors', function () {
        $salesperson = User::factory()->create();
        $salespersonAccount = DB::transaction(fn () => $this->service->resolveSalespersonAccount($salesperson));
        clgFund($this->service, $salespersonAccount, 800, $this->actor);
        clgFund($this->service, $this->branchAccount, 100, $this->actor);

        // The WF-13 shape (argument order deliberately "wrong" — salesperson
        // id may be higher or lower than the branch account's; the lock
        // order is enforced BY CONSTRUCTION, not by the caller).
        [$out, $in] = DB::transaction(fn () => $this->service->postPair(
            $salespersonAccount,
            CashTransaction::TYPE_HANDOVER_OUT,
            -500,
            $this->branchAccount,
            CashTransaction::TYPE_HANDOVER_IN,
            500,
            'cash_handover',
            1,
            $this->actor
        ));

        expect($out->transaction_type)->toBe('handover_out')
            ->and((float) $out->balance_after)->toBe(300.0)
            ->and($in->transaction_type)->toBe('handover_in')
            ->and((float) $in->balance_after)->toBe(600.0)
            ->and($out->reference_type)->toBe('cash_handover')
            ->and($in->reference_type)->toBe('cash_handover')
            ->and($out->reference_id)->toBe($in->reference_id);

        expect((float) $salespersonAccount->fresh()->current_balance)->toBe(300.0)
            ->and((float) $this->branchAccount->fresh()->current_balance)->toBe(600.0);
    });

    it('behaves identically with the accounts in EITHER argument order (ascending-id locking by construction)', function () {
        $salesperson = User::factory()->create();
        $salespersonAccount = DB::transaction(fn () => $this->service->resolveSalespersonAccount($salesperson));
        clgFund($this->service, $salespersonAccount, 1000, $this->actor);

        // Branch first, salesperson second (the reverse argument order).
        [$in, $out] = DB::transaction(fn () => $this->service->postPair(
            $this->branchAccount,
            CashTransaction::TYPE_HANDOVER_IN,
            400,
            $salespersonAccount,
            CashTransaction::TYPE_HANDOVER_OUT,
            -400,
            'cash_handover',
            2,
            $this->actor
        ));

        expect($in->transaction_type)->toBe('handover_in')
            ->and($out->transaction_type)->toBe('handover_out')
            ->and((float) $salespersonAccount->fresh()->current_balance)->toBe(600.0)
            ->and((float) $this->branchAccount->fresh()->current_balance)->toBe(400.0);
    });

    it('refuses a degenerate pair (the SAME account twice)', function () {
        try {
            DB::transaction(fn () => $this->service->postPair(
                $this->branchAccount,
                CashTransaction::TYPE_HANDOVER_OUT,
                -100,
                $this->branchAccount,
                CashTransaction::TYPE_HANDOVER_IN,
                100,
                null,
                null,
                $this->actor
            ));
            $this->fail('the degenerate pair must be refused');
        } catch (CashLedgerException $e) {
            expect($e->getMessage())->toContain('SAME cash account');
        }
    });

    it('refuses unknown types on EITHER leg before locking anything', function () {
        $salesperson = User::factory()->create();
        $salespersonAccount = DB::transaction(fn () => $this->service->resolveSalespersonAccount($salesperson));

        try {
            DB::transaction(fn () => $this->service->postPair(
                $salespersonAccount,
                'bogus_leg',
                -100,
                $this->branchAccount,
                CashTransaction::TYPE_HANDOVER_IN,
                100,
                null,
                null,
                $this->actor
            ));
            $this->fail('the unknown leg type must be refused');
        } catch (CashLedgerException $e) {
            expect($e->getMessage())->toContain('bogus_leg');
        }

        expect(CashTransaction::count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| resolveSalespersonAccount() — lazy provisioning (decision 8)
|--------------------------------------------------------------------------
*/

describe('resolveSalespersonAccount — lazy, race-safe provisioning', function () {
    it('creates the account at FIRST touch only — one per user, branch_id NULL, active, zero balance', function () {
        $salesperson = User::factory()->create();

        $account = DB::transaction(fn () => $this->service->resolveSalespersonAccount($salesperson));

        expect($account->exists)->toBeTrue()
            ->and($account->account_type)->toBe('salesperson')
            ->and($account->user_id)->toBe($salesperson->id)
            ->and($account->branch_id)->toBeNull()
            ->and((float) $account->current_balance)->toBe(0.0)
            ->and($account->is_active)->toBeTrue()
            ->and(CashAccount::where('account_type', 'salesperson')->count())->toBe(1);
    });

    it('reuses the SAME account on the second touch (never duplicates)', function () {
        $salesperson = User::factory()->create();

        $first = DB::transaction(fn () => $this->service->resolveSalespersonAccount($salesperson));
        $second = DB::transaction(fn () => $this->service->resolveSalespersonAccount($salesperson));

        expect($second->id)->toBe($first->id)
            ->and(CashAccount::where('account_type', 'salesperson')->count())->toBe(1);
    });

    it('provisions per-user accounts for supervisors/admins too (every selling user is provisionable)', function () {
        $supervisor = User::factory()->create();

        $account = DB::transaction(fn () => $this->service->resolveSalespersonAccount($supervisor));

        expect($account->user_id)->toBe($supervisor->id)
            ->and(CashAccount::where('account_type', 'salesperson')->where('user_id', $supervisor->id)->count())->toBe(1);
    });

    it('keeps provisioning lazy — NO bulk rows exist for users who never touch cash', function () {
        User::factory()->count(5)->create();

        expect(CashAccount::where('account_type', 'salesperson')->count())->toBe(0, 'no provisioning migration, no seeder — first touch only');
    });
});
