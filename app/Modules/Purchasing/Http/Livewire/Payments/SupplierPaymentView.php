<?php

namespace App\Modules\Purchasing\Http\Livewire\Payments;

use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Organization\Models\Branch;
use App\Modules\Purchasing\Exceptions\SupplierPaymentException;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Services\SupplierPaymentService;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * SupplierPaymentView — the payment document + the two money actions (WF-23
 * steps 7-9, Session 6.8). ZERO business logic: the document facts, the
 * duplicate flag, the MONEY TRAIL (the ledger rows referencing the payment),
 * the confirm action (draft only — with the debit PREVIEW: what leaves the
 * Main Branch drawer and the outstanding before/after) and the reversal
 * (confirmed only — reason mandatory, the COUNTER-ROW preview). The credit-
 * note copy is direction-exact ("reduces what we owe" for a payment,
 * "reverses the owed balance" for a credit note). Typed refusals render
 * verbatim. Admin-only by SupplierPaymentPolicy (view / confirm).
 */
class SupplierPaymentView extends Component
{
    public SupplierPayment $payment;

    public string $reversalReason = '';

    public ?string $errorMessage = null;

    public function mount(SupplierPayment $payment): void
    {
        $this->authorize('view', $payment);

        $this->payment = $payment->load(['supplier', 'purchase:id,purchase_number', 'recorder:id,username,full_name', 'confirmer:id,username,full_name', 'damageReport:id,report_number']);
    }

    public function confirmPayment()
    {
        $this->authorize('confirm', $this->payment);
        $this->errorMessage = null;

        try {
            $result = app(SupplierPaymentService::class)->confirm($this->payment->fresh(), auth()->user());
        } catch (SupplierPaymentException|ValidationException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        $this->payment = $result['payment']->load(['supplier', 'purchase:id,purchase_number', 'recorder:id,username,full_name', 'confirmer:id,username,full_name', 'damageReport:id,report_number']);

        session()->flash('success', $this->payment->isCreditNote()
            ? __('Credit note :number confirmed — the outstanding went DOWN by :amount (no cash moved).', ['number' => $this->payment->payment_number, 'amount' => number_format(abs((float) $this->payment->amount), 2)])
            : __('Payment :number confirmed — :amount left the Main Branch drawer; the outstanding is now :balance.', ['number' => $this->payment->payment_number, 'amount' => number_format(abs((float) $this->payment->amount), 2), 'balance' => number_format($result['outstanding_after'], 2)]));
    }

    public function reversePayment()
    {
        $this->authorize('confirm', $this->payment);
        $this->errorMessage = null;

        if (trim($this->reversalReason) === '') {
            $this->addError('reversalReason', __('A reason is required — the correction is documented in the audit and on the payment.'));

            return;
        }

        try {
            $result = app(SupplierPaymentService::class)->reverse($this->payment->fresh(), auth()->user(), $this->reversalReason);
        } catch (SupplierPaymentException|ValidationException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        $this->payment = $result['payment']->load(['supplier', 'purchase:id,purchase_number', 'recorder:id,username,full_name', 'confirmer:id,username,full_name', 'damageReport:id,report_number']);
        $this->reversalReason = '';

        session()->flash('success', __('Payment :number reversed — the outstanding is back to :balance.', ['number' => $this->payment->payment_number, 'balance' => number_format($result['outstanding_after'], 2)]));
    }

    public function render()
    {
        $user = auth()->user();

        $supplier = $this->payment->supplier;
        $supplier?->withSensitiveInfo();

        $outstanding = (float) ($supplier?->outstanding_balance ?? 0);
        $magnitude = abs((float) $this->payment->amount);

        // The action PREVIEW (what WILL happen) — the same arithmetic the
        // service applies under its locks: confirm subtracts |amount| from
        // what we owe for BOTH kinds (a credit note reduces it the same
        // way); a reversal adds it back. Only a positive payment moves cash.
        $preview = [
            'outstanding_before' => $outstanding,
            'outstanding_after_confirm' => round($outstanding - $magnitude, 2),
            'outstanding_after_reversal' => round($outstanding + $magnitude, 2),
            'moves_cash' => ! $this->payment->isCreditNote(),
            'main_balance' => (float) (CashAccount::query()->where('account_type', 'branch')->where('branch_id', Branch::query()->where('type', 'main')->value('id'))->value('current_balance') ?? 0),
        ];

        $ledgerRows = CashTransaction::query()
            ->where('reference_type', 'supplier_payment')
            ->where('reference_id', $this->payment->id)
            ->with('performer:id,username,full_name')
            ->orderBy('id')
            ->get();

        return view('livewire.purchasing.payments.view', [
            'ledgerRows' => $ledgerRows,
            'preview' => $preview,
            'outstanding' => $outstanding,
            'canConfirm' => $user->can('confirm', $this->payment),
            'isDraft' => $this->payment->status === SupplierPayment::STATUS_DRAFT,
            'isConfirmed' => $this->payment->status === SupplierPayment::STATUS_CONFIRMED,
        ])->layout('layouts.app');
    }
}
