<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Expenses\Exceptions\ExpenseException;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Models\ExpenseCategory;
use App\Modules\Expenses\Services\ExpenseCategoryService;
use App\Modules\Expenses\Services\ExpenseService;
use App\Modules\Organization\Models\Branch;
use Database\Seeders\BranchSeeder;
use Database\Seeders\FiscalYearSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;

/*
|--------------------------------------------------------------------------
| Expense heads (owner request, 2026-12-29)
|--------------------------------------------------------------------------
|
| "Category should be created previously by the user … a searchable select
| box … an add button opens a modal where the user can set up a new expense
| category or head."
|
| The heads are a managed list (expense_categories). The submission screen
| offers the ACTIVE ones and creates new ones through
| ExpenseCategoryService::create(); the service refuses a category that is not
| an active head, so the rule holds whatever the client sends.
*/

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BranchSeeder::class);
    $this->seed(FiscalYearSeeder::class);
    $this->branch = Branch::where('code', 'B1')->first();
    $this->supervisor = supervisor($this->branch);
});

describe('ExpenseCategoryService', function () {
    it('lists the active heads by name — retired ones are not offered', function () {
        expenseHead('Rent');
        expenseHead('Electricity');
        $retired = ExpenseCategory::query()->create(['name' => 'Old supplies', 'is_active' => false]);

        $names = app(ExpenseCategoryService::class)->options()->pluck('name')->all();

        expect($names)->toBe(['Electricity', 'Rent']);
    });

    it('creates a head trimmed, with its description and creator, and writes the audit entry', function () {
        $head = app(ExpenseCategoryService::class)->create($this->supervisor, '  Courier top-up  ', '  Courier charges  ');

        expect($head->name)->toBe('Courier top-up')
            ->and($head->description)->toBe('Courier charges')
            ->and($head->is_active)->toBeTrue()
            ->and((int) $head->created_by)->toBe((int) $this->supervisor->id)
            ->and(AuditLog::where('action', 'expense_category.created')->count())->toBe(1);
    });

    it('refuses a name already in use — any spelling — and reactivates a retired head instead of duplicating it', function () {
        expenseHead('Courier top-up');

        expect(fn () => app(ExpenseCategoryService::class)->create($this->supervisor, 'COURIER TOP-UP'))
            ->toThrow(ExpenseException::class, 'already exists');

        ExpenseCategory::query()->where('name', 'Courier top-up')->update(['is_active' => false]);

        $revived = app(ExpenseCategoryService::class)->create($this->supervisor, 'courier top-up');

        expect($revived->is_active)->toBeTrue()
            ->and(ExpenseCategory::query()->where('name', 'Courier top-up')->count())->toBe(1)
            ->and(AuditLog::where('action', 'expense_category.reactivated')->count())->toBe(1);
    });

    it('refuses a blank or over-long name, and anyone who cannot book expenses', function () {
        expect(fn () => app(ExpenseCategoryService::class)->create($this->supervisor, '   '))->toThrow(ExpenseException::class, 'REQUIRED')
            ->and(fn () => app(ExpenseCategoryService::class)->create($this->supervisor, str_repeat('x', 101)))->toThrow(ExpenseException::class, 'REQUIRED');

        $salesperson = salesperson($this->branch);
        expect(fn () => app(ExpenseCategoryService::class)->create($salesperson, 'Anything'))->toThrow(AuthorizationException::class);

        // The admin approves expenses — may define heads too.
        expect(app(ExpenseCategoryService::class)->create(adminUser(), 'Audit fee')->name)->toBe('Audit fee');
    });
});

describe('the service rule', function () {
    it('submit refuses a category that is not an active head — and names it', function () {
        $supervisor = supervisor($this->branch);

        expect(fn () => app(ExpenseService::class)->submit($supervisor, $this->branch, 'Mystery', 100, now()->toDateString()))
            ->toThrow(ExpenseException::class, '"Mystery" is not an active expense head');

        ExpenseCategory::query()->create(['name' => 'Retired', 'is_active' => false]);

        expect(fn () => app(ExpenseService::class)->submit($supervisor, $this->branch, 'Retired', 100, now()->toDateString()))
            ->toThrow(ExpenseException::class, 'not an active expense head');

        expect(Expense::count())->toBe(0);
    });

    it('submit books under an active head and stores its NAME', function () {
        expenseHead('Shop rent');
        $supervisor = supervisor($this->branch);

        $expense = app(ExpenseService::class)->submit($supervisor, $this->branch, 'Shop rent', 1200, now()->toDateString(), 'July rent');

        expect($expense->category)->toBe('Shop rent');
    });
});
