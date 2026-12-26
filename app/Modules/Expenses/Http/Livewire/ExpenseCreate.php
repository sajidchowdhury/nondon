<?php

namespace App\Modules\Expenses\Http\Livewire;

use App\Modules\Expenses\Exceptions\ExpenseException;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Services\ExpenseService;
use App\Modules\Organization\Models\Branch;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * ExpenseCreate — "New Expense" (WF-22 step 1-3, Session 6.8). ZERO business
 * logic: the supervisor's own-branch submission — category, amount, date,
 * description and the OPTIONAL evidence upload (Livewire's temporary upload;
 * the file is handed to ExpenseService::submit() which validates it against
 * the config bounds — size + content-guessed type — and stores it on the
 * PRIVATE disk). The upload shows its size against the ceiling and the
 * Livewire progress bar; the service's named refusals render verbatim.
 */
class ExpenseCreate extends Component
{
    use WithFileUploads;

    public string $category = '';

    public string $amount = '';

    public string $expenseDate = '';

    public string $description = '';

    public $evidence = null;

    public ?string $errorMessage = null;

    public int $evidenceMaxKb;

    public function mount(): void
    {
        $this->authorize('submit', Expense::class);

        $this->expenseDate = now()->toDateString();
        $this->evidenceMaxKb = (int) config('nondon.expenses.evidence_max_kb');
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

        try {
            $expense = app(ExpenseService::class)->submit(
                $user,
                $branch,
                $this->category,
                (float) $this->amount,
                $this->expenseDate,
                trim($this->description) !== '' ? trim($this->description) : null,
                $this->evidence,
            );
        } catch (ExpenseException|ValidationException $e) {
            $this->errorMessage = $e instanceof ValidationException
                ? implode(' ', collect($e->errors())->flatten()->all())
                : $e->getMessage();

            return;
        }

        session()->flash('success', __('Expense :number submitted for approval.', ['number' => $expense->expense_number]));

        return redirect()->route('expenses.show', $expense);
    }

    public function render()
    {
        return view('livewire.expenses.create', [
            'allowedExtensions' => (array) config('nondon.expenses.evidence_allowed_extensions', []),
        ])->layout('layouts.app');
    }
}
