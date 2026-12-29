<?php

/*

|--------------------------------------------------------------------------
| Session 6.8 — Expense UI (WF-22 screens): matrices, flows, hygiene
|--------------------------------------------------------------------------
|
| docs/23 §Session 6.8 deliverable 1 + the acceptance criteria:
|
|  - ROUTES: index/create for expense.submit holders (supervisor, online
|    supervisor, admin); view for the submitter / approver / same-branch
|    supervisor (ExpensePolicy::view) — salesperson + online team 403
|    everywhere; a 403 wall between branches on the document.
|  - FLOWS: create with a REAL Livewire upload (the temp file stored on the
|    private disk, the row pending, the redirect), the over-size refusal
|    surfaced from the component, the submit refusal (own-branch / inactive
|    account) rendered verbatim; the admin approve → ONE `expense` ledger
|    row + the money trail on the page; reject requires a reason.
|  - STRUCTURAL: kit resolution, balanced directives, no off-brand colors /
|    native onclick / wire:confirm, no supplier/cost strings on the
|    expense screens; every view compiled + linted (the 6.7 guard).
|
| Helpers are eui-prefixed (Pest file-scope functions are global).
*/

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Expenses\Http\Livewire\ExpenseCreate;
use App\Modules\Expenses\Http\Livewire\ExpenseList;
use App\Modules\Expenses\Http\Livewire\ExpenseView;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Models\ExpenseCategory;
use App\Modules\Expenses\Services\ExpenseCategoryService;
use App\Modules\Expenses\Services\ExpenseNumberService;
use App\Modules\Expenses\Services\ExpenseService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Services\FiscalYearService;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\Compilers\BladeCompiler;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);

    Storage::fake('local');

    $this->b1 = Branch::where('code', 'B1')->first();
    $this->b2 = Branch::where('code', 'B2')->first();
    $this->supervisor = supervisor($this->b1);
    $this->admin = adminUser();
});

function euiStatus(callable $actorFactory, string $route, array $params = []): int
{
    auth()->login($actorFactory());
    $status = test()->get(route($route, $params))->status();
    auth()->logout();

    return $status;
}

/**
 * A PENDING expense in the PRE-DECISION shape — the rows the legacy
 * approve/reject screens still exist for (since the owner's decision of
 * 2026-12-29 a booked expense is paid at once; nothing creates a pending
 * row any more).
 */
function euiPending(?Branch $branch = null, ?string $category = 'Shop rent', float $amount = 1200, ?User $submitter = null): Expense
{
    $branch ??= test()->b1;
    $submitter ??= supervisor($branch);

    $today = now()->toDateString();
    $number = DB::transaction(fn () => app(ExpenseNumberService::class)->generateNextExpenseNumber(app(FiscalYearService::class)->findContainingDate($today)));

    return Expense::create([
        'expense_number' => $number,
        'branch_id' => $branch->id,
        'category' => expenseHead($category),
        'amount' => $amount,
        'expense_date' => $today,
        'description' => 'eui fixture',
        'submitted_by' => $submitter->id,
        'submitted_at' => now(),
        'created_at' => now(),
        'status' => Expense::STATUS_PENDING,
    ]);
}

/** A PAID expense through the REAL submit (the only way an expense is born now). */
function euiPaid(?Branch $branch = null, ?string $category = 'Shop rent', float $amount = 1200, ?User $submitter = null, ?string $paidFrom = null): Expense
{
    $branch ??= test()->b1;
    $submitter ??= supervisor($branch);

    return app(ExpenseService::class)->submit($submitter, $branch, expenseHead($category), $amount, now()->toDateString(), 'eui fixture', null, $paidFrom);
}

/*
|--------------------------------------------------------------------------
| Routes + scoping
|--------------------------------------------------------------------------
*/

describe('the five-role route matrix (docs/23 §3.5 — expense.submit / expense.approve)', function () {
    it('INDEX + CREATE for submit holders (supervisor, online supervisor, admin); salesperson + online team refused', function () {
        foreach (['expenses.index', 'expenses.create'] as $route) {
            foreach (['supervisor' => fn () => supervisor(test()->b1), 'online supervisor' => fn () => onlineSupervisor(), 'admin' => fn () => adminUser()] as $role => $factory) {
                expect(euiStatus($factory, $route))->toBe(200, "{$route} as {$role}");
            }

            foreach (['salesperson' => fn () => salesperson(test()->b1), 'online team' => fn () => onlineTeamMember()] as $role => $factory) {
                expect(euiStatus($factory, $route))->toBe(403, "{$route} as {$role}");
            }
        }
    });

    it('VIEW: the submitter, a same-branch supervisor and the admin see it — another branch\'s supervisor and the salesperson do not', function () {
        $expense = euiPending();
        $params = ['expense' => $expense->id];

        expect(euiStatus(fn () => test()->supervisor->fresh(), 'expenses.show', $params))->toBe(200)
            ->and(euiStatus(fn () => supervisor(test()->b1), 'expenses.show', $params))->toBe(200, 'a same-branch supervisor')
            ->and(euiStatus(fn () => adminUser(), 'expenses.show', $params))->toBe(200)
            ->and(euiStatus(fn () => supervisor(test()->b2), 'expenses.show', $params))->toBe(403, 'another branch\'s supervisor')
            ->and(euiStatus(fn () => salesperson(test()->b1), 'expenses.show', $params))->toBe(403);
    });

    it('LIST scopes by branch and pins non-admins to today; the admin filters by branch', function () {
        euiPaid(test()->b1);
        euiPaid(test()->b2, 'Rent', 500);

        auth()->login($this->supervisor->fresh());

        Livewire::test(ExpenseList::class)
            ->assertViewHas('dateFilterLocked', true)
            ->assertViewHas('expenses', fn ($page) => $page->total() === 1);

        auth()->login(adminUser());

        Livewire::test(ExpenseList::class)
            ->assertViewHas('dateFilterLocked', false)
            ->assertViewHas('expenses', fn ($page) => $page->total() === 2)
            ->set('branchFilter', (string) $this->b2->id)
            ->assertViewHas('expenses', fn ($page) => $page->total() === 1);
    });
});

/*
|--------------------------------------------------------------------------
| Flows
|--------------------------------------------------------------------------
*/

describe('the expense screens walk the real service path', function () {
    it('CREATE: a real upload is validated, stored privately and booked; the over-size refusal surfaces before submit', function () {
        auth()->login($this->supervisor->fresh());

        $tooBig = UploadedFile::fake()->create('big.pdf', (int) config('nondon.expenses.evidence_max_kb') + 1, 'application/pdf');

        Livewire::test(ExpenseCreate::class)
            ->assertSet('expenseDate', now()->toDateString())
            ->set('evidence', $tooBig)
            ->assertHasErrors(['evidence']);

        $photo = UploadedFile::fake()->image('receipt.jpg');

        $rent = ExpenseCategory::query()->where('name', expenseHead('Shop rent'))->value('id');

        Livewire::test(ExpenseCreate::class)
            ->set('categoryId', (string) $rent)
            ->set('amount', '1200')
            ->set('description', 'July rent')
            ->set('evidence', $photo)
            ->call('submitExpense')
            ->assertRedirect(route('expenses.show', Expense::first()));

        $expense = Expense::first();

        expect($expense->status)->toBe(Expense::STATUS_APPROVED, 'recorded AND paid at once — the owner\'s decision of 2026-12-29')
            ->and($expense->paid_from)->toBe(Expense::PAID_FROM_DRAWER, 'no cash box yet → the drawer paid')
            ->and(CashTransaction::where('transaction_type', 'expense')->where('reference_id', $expense->id)->count())->toBe(1)
            ->and($expense->evidence_path)->not->toBeNull()
            ->and(Storage::disk('local')->exists($expense->evidence_path))->toBeTrue('stored on the PRIVATE disk')
            ->and(Storage::disk('public')->exists($expense->evidence_path))->toBeFalse()
            ->and($expense->expense_number)->toMatch('/^EXP-\d{2}-\d{5}$/');
    });

    it('CREATE: "Paid from" defaults to automatic; a booker holding 120 records a 10 taka expense and sees 110 — the service refusal renders verbatim when the box is too small', function () {
        auth()->login($this->supervisor->fresh());
        $till = app(CashLedgerService::class)->resolveSalespersonAccount($this->supervisor);
        app(CashLedgerService::class)->post($till, CashTransaction::TYPE_SALE_COLLECTION, 120, 'sale', 9000001, $this->supervisor, 'eui fixture — cash in hand');
        $rent = ExpenseCategory::query()->where('name', expenseHead('Shop rent'))->value('id');

        // The screen knows the booker's cash in hand and defaults to automatic.
        Livewire::test(ExpenseCreate::class)
            ->assertSet('paidFrom', '')
            ->assertSet('myCash', 120.0);

        Livewire::test(ExpenseCreate::class)
            ->set('categoryId', (string) $rent)
            ->set('amount', '10')
            ->call('submitExpense')
            ->assertRedirect(route('expenses.show', Expense::first()));

        expect((float) $till->fresh()->current_balance)->toBe(110.0, '"after sale i can see 120 … even after i make an expense of 10 taka" — 110 now')
            ->and(Expense::first()->paid_from)->toBe(Expense::PAID_FROM_TILL);

        // An explicit "my cash in hand" for more than the box holds: the
        // service's named refusal surfaces on the form, nothing is written.
        $expensesBefore = Expense::count();

        Livewire::test(ExpenseCreate::class)
            ->set('categoryId', (string) $rent)
            ->set('amount', '500')
            ->set('paidFrom', Expense::PAID_FROM_TILL)
            ->call('submitExpense')
            ->assertSet('errorMessage', fn ($m) => str_contains($m, 'not enough to pay 500.00'));

        expect(Expense::count())->toBe($expensesBefore)
            ->and((float) $till->fresh()->current_balance)->toBe(110.0);
    });

    it('CREATE: no head chosen — the form refuses before the service is asked', function () {
        auth()->login($this->supervisor->fresh());

        Livewire::test(ExpenseCreate::class)
            ->set('amount', '100')
            ->call('submitExpense')
            ->assertHasErrors(['categoryId']);

        // A retired head is not on the picker, so its id is refused the same way.
        $retired = ExpenseCategory::query()->create(['name' => 'Retired head', 'is_active' => false]);
        Livewire::test(ExpenseCreate::class)
            ->set('categoryId', (string) $retired->id)
            ->set('amount', '100')
            ->call('submitExpense')
            ->assertHasErrors(['categoryId']);

        expect(Expense::count())->toBe(0);
    });

    it('CREATE: the service refusals render verbatim — an amount that is not positive', function () {
        auth()->login($this->supervisor->fresh());

        $rent = ExpenseCategory::query()->where('name', expenseHead('Rent'))->value('id');

        Livewire::test(ExpenseCreate::class)
            ->set('categoryId', (string) $rent)
            ->set('amount', '0')
            ->call('submitExpense')
            ->assertSet('errorMessage', fn ($m) => str_contains($m, 'not POSITIVE'));

        expect(Expense::count())->toBe(0);
    });

    it('CREATE: "+" creates a head through the service, selects it and lists it — a duplicate name is refused by name, a salesperson may not define heads', function () {
        auth()->login($this->supervisor->fresh());
        $shopRent = expenseHead('Shop rent');   // a head that already exists — it must be offered

        Livewire::test(ExpenseCreate::class)
            ->assertViewHas('categories', fn ($c) => collect($c)->contains('name', $shopRent))
            ->set('newCategoryName', '  Courier top-up  ')
            ->set('newCategoryDescription', 'Courier charges')
            ->call('createCategory')
            ->assertSet('categoryModalOpen', false)
            ->assertSet('categoryError', null)
            ->assertSet('newCategoryName', '');

        $head = ExpenseCategory::query()->where('name', 'Courier top-up')->first();
        expect($head)->not->toBeNull()
            ->and($head->description)->toBe('Courier charges')
            ->and((int) $head->created_by)->toBe((int) $this->supervisor->id);

        // The same head again, other spelling: refused BY NAME, the slide-over stays open, nothing new.
        Livewire::test(ExpenseCreate::class)
            ->set('categoryModalOpen', true)
            ->set('newCategoryName', 'COURIER TOP-UP')
            ->call('createCategory')
            ->assertSet('categoryModalOpen', true)
            ->assertSet('categoryError', fn ($m) => str_contains($m, 'already exists') && str_contains($m, 'Courier top-up'));

        expect(ExpenseCategory::query()->where('name', 'Courier top-up')->count())->toBe(1);

        expect(AuditLog::where('action', 'expense_category.created')->count())->toBe(1);

        // A salesperson neither books expenses nor defines heads — the screen and the service agree.
        $salesperson = salesperson($this->b1);
        $this->actingAs($salesperson)->get(route('expenses.create'))->assertForbidden();
        Livewire::actingAs($salesperson)->test(ExpenseCreate::class)->assertForbidden();
        expect(fn () => app(ExpenseCategoryService::class)->create($salesperson, 'Salespersons head'))
            ->toThrow(AuthorizationException::class);
        expect(ExpenseCategory::query()->where('name', 'Salespersons head')->exists())->toBeFalse();
    });

    it('VIEW: the admin approves → ONE expense ledger row, the money trail on the page, the drawer debited; reject needs a reason', function () {
        $expense = euiPending($this->b1, 'Shop rent', 1200);

        auth()->login($this->admin);

        Livewire::test(ExpenseView::class, ['expense' => $expense])
            ->assertViewHas('isPending', true)
            ->assertViewHas('canApprove', true)
            ->assertSee('Approve this expense?')
            ->call('rejectExpense')
            ->assertHasErrors(['rejectReason'])
            ->call('approveExpense');

        $expense->refresh();

        expect($expense->status)->toBe(Expense::STATUS_APPROVED)
            ->and(CashTransaction::where('transaction_type', 'expense')->where('reference_id', $expense->id)->count())->toBe(1);

        $row = CashTransaction::where('transaction_type', 'expense')->where('reference_id', $expense->id)->first();

        Livewire::test(ExpenseView::class, ['expense' => $expense->fresh()])
            ->assertViewHas('cashRow', fn ($cashRow) => $cashRow !== null && (int) $cashRow->id === (int) $row->id)
            ->assertSee('The money movement')
            ->assertSee(number_format((float) $row->balance_after, 2))
            ->assertDontSee('Approve this expense?')
            ->assertDontSee('Decide');

        // A rejected expense: the reason is mandatory and shown.
        $other = euiPending($this->b1, 'Misc', 50);

        Livewire::test(ExpenseView::class, ['expense' => $other])
            ->set('rejectReason', 'Personal purchase')
            ->call('rejectExpense');

        expect($other->fresh()->status)->toBe(Expense::STATUS_REJECTED)
            ->and($other->fresh()->rejection_reason)->toBe('Personal purchase')
            ->and(AuditLog::where('action', 'expense.reject')->count())->toBe(1);
    });

    it('VIEW: a supervisor cannot approve or reject (the admin-only money event)', function () {
        $expense = euiPending();

        auth()->login($this->supervisor->fresh());

        Livewire::test(ExpenseView::class, ['expense' => $expense])
            ->assertViewHas('canApprove', false)
            ->assertSee('Booked before expenses began to be paid at once — the Main Branch Admin settles these.')
            ->call('approveExpense')
            ->assertForbidden();

        expect($expense->fresh()->status)->toBe(Expense::STATUS_PENDING)
            ->and(CashTransaction::where('transaction_type', 'expense')->count())->toBe(0);
    });
});

/*
|--------------------------------------------------------------------------
| Structural + hygiene (the 6.7 guard)
|--------------------------------------------------------------------------
*/

function euiViews(): array
{
    return glob(resource_path('views/livewire/expenses/*.blade.php'));
}

describe('structural checks — kit + hygiene', function () {
    it('every x-ui component resolves; directives balance; no off-brand / onclick / wire:confirm; every view compiles', function () {
        $kit = [];

        foreach (glob(resource_path('views/components/ui/*.blade.php')) as $file) {
            $kit[] = basename($file, '.blade.php');
        }

        foreach (glob(resource_path('views/components/ui/*/*.blade.php')) as $file) {
            $kit[] = basename(dirname($file)).'.'.basename($file, '.blade.php');
        }

        $compiler = new BladeCompiler(app('files'), storage_path('framework/views'));

        foreach (euiViews() as $view) {
            $source = file_get_contents($view);

            preg_match_all('/<x-ui\.([a-z.-]+)/', $source, $matches);

            foreach ($matches[1] as $used) {
                expect(in_array($used, $kit, true))->toBeTrue(basename($view).' uses x-ui.'.$used);
            }

            foreach (['@if' => '@endif', '@foreach' => '@endforeach', '@forelse' => '@endforelse', '@php' => '@endphp'] as $open => $close) {
                expect(substr_count($source, $open))->toBe(substr_count($source, $close), basename($view)." {$open}/{$close}");
            }

            expect(preg_match('/(indigo|blue|purple|teal|orange|slate|green|yellow)-[0-9]/', $source))->toBe(0, basename($view).' off-brand')
                ->and(preg_match('/\bonclick\s*=/', $source))->toBe(0)
                ->and(str_contains($source, 'wire:confirm'))->toBeFalse();

            $compiled = $compiler->compileString($source);
            $tmp = tempnam(sys_get_temp_dir(), 'eui').'.php';
            file_put_contents($tmp, $compiled);
            exec('php -l '.escapeshellarg($tmp).' 2>&1', $out, $code);
            @unlink($tmp);
            expect($code)->toBe(0, basename($view).' compiles: '.trim(implode(' ', $out)));
        }
    });

    it('no supplier or cost strings reach the expense screens (the sensitive-data sweep)', function () {
        foreach (euiViews() as $view) {
            expect(preg_match('/supplier|purchase_cost|unit_cost|total_cost/i', file_get_contents($view)))->toBe(0, basename($view));
        }
    });
});
