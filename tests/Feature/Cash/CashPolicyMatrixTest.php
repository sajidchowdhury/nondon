<?php

/*
|--------------------------------------------------------------------------
| Session 6.1 — the Phase 6 policy surface: the §3.5 permission matrix
|--------------------------------------------------------------------------
|
| Acceptance criterion (docs/23 §Session 6.1): "Policies return correct
| 200/403 per the §3.5 matrix (5 roles, every method)". Session 6.1 adds
| NO routes (no screens), so the matrix is asserted at the POLICY level —
| the direct method-call form; the route-level 200/403 matrices arrive
| with the flow/UI sessions that build each route (rule 8).
|
| The matrix (docs/23 §3.5, all tokens pre-declared since Phase 1 —
| docs/23 §3.6, zero new tokens):
|
|  Action \ Role                    admin  supervisor  salesperson  online_team  online_supervisor
|  CashHandover initiate            Yes    Yes         Yes          No           No
|  CashHandover receive            Yes    Yes         No           No           Yes
|  CashClosing  submit             Yes    Yes         No           No           Yes
|  Resolve discrepancy (either)    Yes    No          No           No           No
|  Expense      submit             Yes    Yes         No           No           Yes
|  Expense      approve            Yes    No          No           No           No
|  Supplier     record/confirm     Yes    No          No           No           No
|  CashAccount viewAny (browser)   Yes    Yes         No           No           Yes  (§3.6 read-scoping)
|  CashAccount view — scope        admin all; supervisor own branch; online supervisor
|                                  the online-channel account; salesperson OWN account only
|  Expense      view — scope       submitter own / approver all / same-branch supervisor
|  Supplier     view               admin only (docs/05 §4.1: supplier data hidden for non-admin)
*/

use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Policies\CashAccountPolicy;
use App\Modules\Cash\Policies\CashClosingPolicy;
use App\Modules\Cash\Policies\CashHandoverPolicy;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Policies\ExpensePolicy;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Policies\SupplierPaymentPolicy;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    $this->physical = Branch::where('is_online_channel', false)->orderBy('id')->first();
    $this->otherPhysical = Branch::where('is_online_channel', false)->where('id', '!=', $this->physical->id)->orderBy('id')->first();
    $this->online = Branch::where('is_online_channel', true)->first();

    $this->admin = adminUser();
    $this->supervisor = supervisor($this->physical);
    $this->salesperson = salesperson($this->physical);
    $this->onlineTeam = onlineTeamMember();
    $this->onlineSupervisor = onlineSupervisor();
});

/*
|--------------------------------------------------------------------------
| Helpers (file-local, cpm-prefixed)
|--------------------------------------------------------------------------
*/

/** The five roles with their users: [label => user]. */
function cpmRoles(): array
{
    return [
        'main_branch_admin' => test()->admin,
        'branch_supervisor' => test()->supervisor,
        'salesperson' => test()->salesperson,
        'online_team' => test()->onlineTeam,
        'online_supervisor' => test()->onlineSupervisor,
    ];
}

/** Assert the boolean matrix: [role => expected]. */
function cpmAssert(callable $probe, array $expected): void
{
    foreach (cpmRoles() as $role => $user) {
        expect($probe($user))->toBe($expected[$role], "role {$role} failed the §3.5 matrix");
    }
}

/*
|--------------------------------------------------------------------------
| CashHandoverPolicy
|--------------------------------------------------------------------------
*/

describe('CashHandoverPolicy — the WF-13 matrix', function () {
    it('gates initiate per §3.5 (admin/supervisor/salesperson yes; online roles no)', function () {
        $policy = app(CashHandoverPolicy::class);

        cpmAssert(fn (User $u) => $policy->initiate($u), [
            'main_branch_admin' => true,
            'branch_supervisor' => true,
            'salesperson' => true,
            'online_team' => false,
            'online_supervisor' => false,
        ]);
    });

    it('gates receive: the token holders per §3.5, and — owner decision 2026-12-29 — every other active branch user too (the cash is counted in front of ANY colleague)', function () {
        $policy = app(CashHandoverPolicy::class);

        cpmAssert(fn (User $u) => $policy->receive($u), [
            'main_branch_admin' => true,
            'branch_supervisor' => true,
            'salesperson' => true,     // was false: a colleague with no designation may count
            'online_team' => true,     // was false: same rule
            'online_supervisor' => true,
        ]);

        // An INACTIVE user, or one without a branch, may not — the rule is
        // "an active colleague of a branch", not "anyone".
        $inactive = salesperson(Branch::where('code', 'B1')->first());
        $inactive->update(['is_active' => false]);
        expect($policy->receive($inactive))->toBeFalse();

        $branchless = User::factory()->create(['assigned_branch_id' => null]);
        $branchless->assignRole('salesperson');
        expect($policy->receive($branchless))->toBeFalse();
    });

    it('gates mismatch resolution as ADMIN-ONLY (cash.discrepancy.resolve)', function () {
        $policy = app(CashHandoverPolicy::class);

        cpmAssert(fn (User $u) => $policy->resolveMismatch($u)->allowed(), [
            'main_branch_admin' => true,
            'branch_supervisor' => false,
            'salesperson' => false,
            'online_team' => false,
            'online_supervisor' => false,
        ]);
    });
});

/*
|--------------------------------------------------------------------------
| CashClosingPolicy
|--------------------------------------------------------------------------
*/

describe('CashClosingPolicy — the WF-14 matrix', function () {
    it('gates submit per §3.5 (admin/supervisor/online_supervisor yes; others no)', function () {
        $policy = app(CashClosingPolicy::class);

        cpmAssert(fn (User $u) => $policy->submit($u), [
            'main_branch_admin' => true,
            'branch_supervisor' => true,
            'salesperson' => false,
            'online_team' => false,
            'online_supervisor' => true,
        ]);
    });

    it('gates the history read at supervisor+ authority (§3.6 read-scoping)', function () {
        $policy = app(CashClosingPolicy::class);

        cpmAssert(fn (User $u) => $policy->viewAny($u), [
            'main_branch_admin' => true,
            'branch_supervisor' => true,
            'salesperson' => false,
            'online_team' => false,
            'online_supervisor' => true,
        ]);
    });

    it('gates discrepancy resolution as ADMIN-ONLY', function () {
        $policy = app(CashClosingPolicy::class);

        cpmAssert(fn (User $u) => $policy->resolveDiscrepancy($u)->allowed(), [
            'main_branch_admin' => true,
            'branch_supervisor' => false,
            'salesperson' => false,
            'online_team' => false,
            'online_supervisor' => false,
        ]);
    });
});

/*
|--------------------------------------------------------------------------
| CashAccountPolicy — the browser + the scope rules
|--------------------------------------------------------------------------
*/

describe('CashAccountPolicy — the accounts/ledger browser (§3.6 read-scoping)', function () {
    it('gates viewAny at closing.submit OR handover.receive (supervisor+ surfaces)', function () {
        $policy = app(CashAccountPolicy::class);

        cpmAssert(fn (User $u) => $policy->viewAny($u), [
            'main_branch_admin' => true,
            'branch_supervisor' => true,
            'salesperson' => false,
            'online_team' => false,
            'online_supervisor' => true,
        ]);
    });

    it('scopes view: admin all; supervisor own branch; online supervisor the online-channel account', function () {
        $policy = app(CashAccountPolicy::class);

        $ownBranchAccount = CashAccount::where('account_type', 'branch')->where('branch_id', $this->physical->id)->first();
        $otherBranchAccount = CashAccount::where('account_type', 'branch')->where('branch_id', $this->otherPhysical->id)->first();
        $onlineAccount = CashAccount::where('account_type', 'online_channel')->first();

        // Admin sees everything.
        expect($policy->view($this->admin, $ownBranchAccount)->allowed())->toBeTrue()
            ->and($policy->view($this->admin, $onlineAccount)->allowed())->toBeTrue();

        // Supervisor: own branch yes, other branch no.
        expect($policy->view($this->supervisor, $ownBranchAccount)->allowed())->toBeTrue()
            ->and($policy->view($this->supervisor, $otherBranchAccount)->allowed())->toBeFalse();

        // Online supervisor: the online-channel account yes, a physical branch's no.
        expect($policy->view($this->onlineSupervisor, $onlineAccount)->allowed())->toBeTrue()
            ->and($policy->view($this->onlineSupervisor, $otherBranchAccount)->allowed())->toBeFalse();
    });

    it('lets a salesperson see ONLY their OWN salesperson account — ownership is the authority', function () {
        $policy = app(CashAccountPolicy::class);

        $own = CashAccount::create([
            'account_type' => 'salesperson', 'user_id' => $this->salesperson->id,
            'branch_id' => null, 'current_balance' => 0, 'is_active' => true,
        ]);

        $otherSalesperson = salesperson($this->physical);
        $foreign = CashAccount::create([
            'account_type' => 'salesperson', 'user_id' => $otherSalesperson->id,
            'branch_id' => null, 'current_balance' => 0, 'is_active' => true,
        ]);

        expect($policy->view($this->salesperson, $own)->allowed())->toBeTrue('the handover-initiate balance surface')
            ->and($policy->view($this->salesperson, $foreign)->allowed())->toBeFalse('never anyone else\'s account')
            ->and($policy->view($this->salesperson, CashAccount::where('account_type', 'branch')->first())->allowed())->toBeFalse('no branch-account browsing');
    });
});

/*
|--------------------------------------------------------------------------
| ExpensePolicy
|--------------------------------------------------------------------------
*/

describe('ExpensePolicy — the WF-22 matrix + the evidence read-scope', function () {
    it('gates submit per §3.5 (admin/supervisor/online_supervisor yes; others no)', function () {
        $policy = app(ExpensePolicy::class);

        cpmAssert(fn (User $u) => $policy->submit($u), [
            'main_branch_admin' => true,
            'branch_supervisor' => true,
            'salesperson' => false,
            'online_team' => false,
            'online_supervisor' => true,
        ]);
    });

    it('gates approve as ADMIN-ONLY (expense.approve — the money event)', function () {
        $policy = app(ExpensePolicy::class);

        cpmAssert(fn (User $u) => $policy->approve($u), [
            'main_branch_admin' => true,
            'branch_supervisor' => false,
            'salesperson' => false,
            'online_team' => false,
            'online_supervisor' => false,
        ]);
    });

    it('scopes view: submitter own / approver all / same-branch supervisor — per §3.5 verbatim', function () {
        $policy = app(ExpensePolicy::class);

        $submitter = supervisor($this->physical);

        $own = Expense::create([
            'expense_number' => 'EXP-MTX-00001', 'branch_id' => $this->physical->id,
            'category' => 'Utilities', 'amount' => 300, 'expense_date' => now()->toDateString(),
            'status' => 'pending', 'submitted_by' => $submitter->id,
            'submitted_at' => now(), 'created_at' => now(),
        ]);

        $otherBranch = Expense::create([
            'expense_number' => 'EXP-MTX-00002', 'branch_id' => $this->otherPhysical->id,
            'category' => 'Utilities', 'amount' => 300, 'expense_date' => now()->toDateString(),
            'status' => 'pending', 'submitted_by' => supervisor($this->otherPhysical)->id,
            'submitted_at' => now(), 'created_at' => now(),
        ]);

        // The submitter sees their own.
        expect($policy->view($submitter, $own)->allowed())->toBeTrue();

        // The admin (approver) sees everything.
        expect($policy->view($this->admin, $own)->allowed())->toBeTrue()
            ->and($policy->view($this->admin, $otherBranch)->allowed())->toBeTrue();

        // The same-branch supervisor sees their branch's rows...
        expect($policy->view($this->supervisor, $own)->allowed())->toBeTrue();

        // ...but NOT another branch's.
        expect($policy->view($this->supervisor, $otherBranch)->allowed())->toBeFalse();

        // The online supervisor is not the same branch as physical expenses.
        expect($policy->view($this->onlineSupervisor, $otherBranch)->allowed())->toBeFalse();

        // A salesperson holds neither submit nor approve: nothing (not even own-branch rows).
        expect($policy->view($this->salesperson, $own)->allowed())->toBeFalse();
    });
});

/*
|--------------------------------------------------------------------------
| SupplierPaymentPolicy — admin-only (docs/05 §4.1)
|--------------------------------------------------------------------------
*/

describe('SupplierPaymentPolicy — the WF-23 matrix (admin only)', function () {
    it('gates record/confirm/viewAny/view as ADMIN-ONLY — supplier data never reaches non-admin', function () {
        $policy = app(SupplierPaymentPolicy::class);

        $payment = SupplierPayment::create([
            'payment_number' => 'SPAY-MTX-00001',
            'supplier_id' => Supplier::factory()->create()->id,
            'purchase_id' => null,
            'amount' => 500,
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
            'recorded_by' => $this->admin->id,
            'status' => 'draft',
            'created_at' => now(),
        ]);

        foreach (['record', 'confirm', 'viewAny'] as $method) {
            cpmAssert(fn (User $u) => $policy->{$method}($u), [
                'main_branch_admin' => true,
                'branch_supervisor' => false,
                'salesperson' => false,
                'online_team' => false,
                'online_supervisor' => false,
            ]);
        }

        cpmAssert(fn (User $u) => $policy->view($u, $payment)->allowed(), [
            'main_branch_admin' => true,
            'branch_supervisor' => false,
            'salesperson' => false,
            'online_team' => false,
            'online_supervisor' => false,
        ]);
    });
});
