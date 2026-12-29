<?php

namespace App\Modules\Expenses\Http\Livewire;

use App\Modules\Cash\Services\CashQueryService;
use App\Modules\Expenses\Exceptions\ExpenseException;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Services\ExpenseCategoryService;
use App\Modules\Expenses\Services\ExpenseService;
use App\Modules\Organization\Models\Branch;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * ExpenseCreate — "New Expense" (WF-22 step 1-3, Session 6.8). ZERO business
 * logic: the supervisor's own-branch submission — category, amount, date,
 * description and the OPTIONAL evidence upload (Livewire's temporary upload;
 *
 * The category is a MANAGED head (owner request, 2026-12-29): a searchable
 * select over the active heads (ExpenseCategoryService::options) plus a "+"
 * slide-over that creates a head through ExpenseCategoryService::create and
 * selects it. The free-text input is gone; the expense stores the head's
 * name and the service refuses anything that is not an active head.
 *
 * the file is handed to ExpenseService::submit() which validates it against
 * the config bounds — size + content-guessed type — and stores it on the
 * PRIVATE disk). The upload shows its size against the ceiling and the
 * Livewire progress bar; the service's named refusals render verbatim.
 */
class ExpenseCreate extends Component
{
    use WithFileUploads;

    /** @var array<int, array{id: int, name: string}> the active heads the picker offers */
    public array $categories = [];

    /** The chosen head (its id) — the expense stores its NAME. */
    public ?string $categoryId = null;

    public bool $categoryModalOpen = false;

    public string $newCategoryName = '';

    public string $newCategoryDescription = '';

    public ?string $categoryError = null;

    public string $amount = '';

    public string $expenseDate = '';

    public string $description = '';

    /**
     * WHOSE cash pays — '' (automatic: the booker's own cash in hand when it
     * holds enough, the branch drawer otherwise), Expense::PAID_FROM_TILL or
     * Expense::PAID_FROM_DRAWER. The owner's decision of 2026-12-29: an
     * expense is paid the moment it is booked, and the booker's "cash in
     * hand" must drop at once.
     */
    public string $paidFrom = '';

    /** The booker's cash in hand — shown beside the choice. */
    public float $myCash = 0.0;

    public $evidence = null;

    public ?string $errorMessage = null;

    public int $evidenceMaxKb;

    public function mount(): void
    {
        $this->authorize('submit', Expense::class);

        $this->expenseDate = now()->toDateString();
        $this->evidenceMaxKb = (int) config('nondon.expenses.evidence_max_kb');
        $this->categories = app(ExpenseCategoryService::class)->options()->all();
        $this->myCash = app(CashQueryService::class)->salespersonBalance(auth()->user());
    }

    /** "+" — create a head from the slide-over and select it. */
    public function createCategory()
    {
        $this->authorize('submit', Expense::class);
        $this->categoryError = null;

        try {
            $category = app(ExpenseCategoryService::class)->create(
                auth()->user(),
                $this->newCategoryName,
                $this->newCategoryDescription !== '' ? $this->newCategoryDescription : null,
            );
        } catch (AuthorizationException|ExpenseException $e) {
            $this->categoryError = $e->getMessage();

            return;
        }

        $this->categories = app(ExpenseCategoryService::class)->options()->all();
        $this->categoryId = (string) $category->id;
        $this->categoryModalOpen = false;
        $this->newCategoryName = '';
        $this->newCategoryDescription = '';
        $this->resetErrorBag('categoryId');
    }

    public function updatedEvidence(): void
    {
        $this->errorMessage = null;
        $this->resetErrorBag('evidence');

        if ($this->evidence === null) {
            return;
        }

        // The size feedback is immediate (the service re-validates on submit).
        $kb = (int) ceil($this->evidence->getSize() / 1024);

        if ($kb > $this->evidenceMaxKb) {
            $this->addError('evidence', __('The evidence file is :kb KB — the ceiling is :max KB.', ['kb' => $kb, 'max' => $this->evidenceMaxKb]));
        }
    }

    public function removeEvidence(): void
    {
        // Livewire removes the temporary upload when the property is cleared
        // (->delete() drops it immediately when available).
        if (is_object($this->evidence) && method_exists($this->evidence, 'delete')) {
            $this->evidence->delete();
        }

        $this->evidence = null;
        $this->resetErrorBag('evidence');
    }

    public function submitExpense()
    {
        $this->authorize('submit', Expense::class);
        $this->errorMessage = null;

        $user = auth()->user();
        $branch = Branch::find((int) $user->assigned_branch_id);

        if ($branch === null) {
            $this->addError('branch', __('Your account has no assigned branch — an expense is booked against your own branch.'));

            return;
        }

        $head = collect($this->categories)->firstWhere('id', (int) $this->categoryId);

        if ($head === null) {
            $this->addError('categoryId', __('Choose an expense head — or add one with the + button.'));

            return;
        }

        try {
            $expense = app(ExpenseService::class)->submit(
                $user,
                $branch,
                (string) $head['name'],
                (float) $this->amount,
                $this->expenseDate,
                trim($this->description) !== '' ? trim($this->description) : null,
                $this->evidence,
                $this->paidFrom !== '' ? $this->paidFrom : null,
            );
        } catch (ExpenseException|ValidationException $e) {
            $this->errorMessage = $e instanceof ValidationException
                ? implode(' ', collect($e->errors())->flatten()->all())
                : $e->getMessage();

            return;
        }

        $paidFromTill = $expense->paidFrom() === Expense::PAID_FROM_TILL;

        session()->flash('success', $paidFromTill
            ? __('Expense :number recorded — :amount paid from your cash in hand, which is now :cash.', [
                'number' => $expense->expense_number,
                'amount' => number_format((float) $expense->amount, 2),
                'cash' => number_format(app(CashQueryService::class)->salespersonBalance($user), 2),
            ])
            : __('Expense :number recorded — :amount paid from the branch drawer.', [
                'number' => $expense->expense_number,
                'amount' => number_format((float) $expense->amount, 2),
            ]));

        return redirect()->route('expenses.show', $expense);
    }

    public function render()
    {
        return view('livewire.expenses.create', [
            'allowedExtensions' => (array) config('nondon.expenses.evidence_allowed_extensions', []),
        ])->layout('layouts.app');
    }
}
