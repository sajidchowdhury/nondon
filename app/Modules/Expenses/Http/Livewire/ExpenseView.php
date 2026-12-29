<?php

namespace App\Modules\Expenses\Http\Livewire;

use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Expenses\Exceptions\ExpenseException;
use App\Modules\Expenses\Models\Expense;
use App\Modules\Expenses\Services\ExpenseService;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * ExpenseView — the expense document (WF-22 steps 6-8, Session 6.8). ZERO
 * business logic: the facts, the evidence download link (the authorized
 * route from 6.5), the MONEY TRAIL once approved (the `expense` ledger row —
 * amount, account, balance after — the 5.5 philosophy: documents tell the
 * whole story), and the admin's approve / reject actions — reject demands a
 * reason in the modal. Typed refusals render verbatim; approved and rejected
 * rows are immutable, so the actions exist only while the row is pending.
 */
class ExpenseView extends Component
{
    public Expense $expense;

    public string $rejectReason = '';

    public ?string $errorMessage = null;

    public function mount(Expense $expense): void
    {
        $this->authorize('view', $expense);

        $this->expense = $expense->load(['branch:id,name,code', 'submitter:id,username,full_name', 'approver:id,username,full_name']);
    }

    public function approveExpense()
    {
        $this->authorize('approve', Expense::class);
        $this->errorMessage = null;

        try {
            $this->expense = app(ExpenseService::class)->approve($this->expense->fresh(), auth()->user())[0];
        } catch (ExpenseException|ValidationException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        session()->flash('success', __('Expense :number settled — :amount left the branch drawer.', [
            'number' => $this->expense->expense_number,
            'amount' => number_format((float) $this->expense->amount, 2),
        ]));
    }

    public function rejectExpense()
    {
        $this->authorize('approve', Expense::class);
        $this->errorMessage = null;

        if (trim($this->rejectReason) === '') {
            $this->addError('rejectReason', __('A reason is required — the submitter must be able to see why.'));

            return;
        }

        try {
            $this->expense = app(ExpenseService::class)->reject($this->expense->fresh(), auth()->user(), $this->rejectReason);
        } catch (ExpenseException|ValidationException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        $this->rejectReason = '';
    }

    public function render()
    {
        $user = auth()->user();

        $cashRow = null;

        if ($this->expense->status === Expense::STATUS_APPROVED) {
            $cashRow = CashTransaction::query()
                ->where('transaction_type', CashTransaction::TYPE_EXPENSE)
                ->where('reference_type', 'expense')
                ->where('reference_id', $this->expense->id)
                ->with('performer:id,username,full_name')
                ->first();
        }

        return view('livewire.expenses.view', [
            'cashRow' => $cashRow,
            'canApprove' => $user->can('approve', Expense::class),
            'isPending' => $this->expense->status === Expense::STATUS_PENDING,
            // On screen the paid state reads "Paid" (the owner's decision of
            // 2026-12-29 — an expense is paid when it is recorded).
            'statusLabel' => match ($this->expense->status) {
                Expense::STATUS_APPROVED => __('Paid'),
                Expense::STATUS_REJECTED => __('Rejected'),
                Expense::STATUS_PENDING => __('Waiting'),
                default => ucfirst((string) $this->expense->status),
            },
            'paidFromLabel' => $this->expense->paidFrom() === Expense::PAID_FROM_TILL ? __('Cash in hand') : __('Branch drawer'),
            'payerLabel' => $this->expense->paidFrom() === Expense::PAID_FROM_TILL ? __('their cash in hand') : __('the branch drawer'),
        ])->layout('layouts.app');
    }
}
