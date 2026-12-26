<?php

namespace App\Modules\Purchasing\Http\Livewire\Payments;

use App\Modules\Cash\Models\CashAccount;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\Organization\Models\Branch;
use App\Modules\Purchasing\Exceptions\SupplierPaymentException;
use App\Modules\Purchasing\Models\Purchase;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Services\SupplierPaymentService;
use App\Modules\Sales\Models\PaymentMethod;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * SupplierPaymentCreate — "New Supplier Payment" / "New Credit Note" (WF-23
 * steps 1-6, Session 6.8). ZERO business logic: the supplier's outstanding,
 * the received-purchase picker (the accrual's numbers — ordered vs accrued
 * cost), the amount / rail / reference / date / notes, and — for a credit
 * note — the supplier-return report it settles; the record goes through
 * SupplierPaymentService::record(), whose DUPLICATE DETECTION FLAG comes
 * back as the warning banner (never a block). The draft is then confirmed
 * on its own page (the money event is a deliberate second step).
 *
 * Admin-only by SupplierPaymentPolicy::record (supplier.payment.record).
 */
class SupplierPaymentCreate extends Component
{
    public Supplier $supplier;

    public bool $creditNote = false;

    public string $purchaseId = '';

    public string $amount = '';

    public string $paymentMethod = 'bank_transfer';

    public string $referenceNumber = '';

    public string $paymentDate = '';

    public string $notes = '';

    public ?int $damageReportId = null;

    public ?string $errorMessage = null;

    /** @var array<int, array{id: int, number: string, accrued: string, ordered: string}> */
    public array $purchases = [];

    /** @var array<int, array{id: int, number: string, branch: string}> */
    public array $damageReports = [];

    public float $outstanding = 0.0;

    public function mount(Supplier $supplier): void
    {
        $this->authorize('record', SupplierPayment::class);
        $this->authorize('view', $supplier);

        $supplier->withSensitiveInfo();
        $this->supplier = $supplier;
        $this->outstanding = (float) $supplier->outstanding_balance;
        $this->creditNote = (bool) (int) request()->query('credit', 0);
        $this->paymentDate = now()->toDateString();

        // A credit note moves no cash, so no rail is involved: the reference-
        // less cash method is the instrument's default (a bank rail would
        // demand a slip number that does not exist for a goods return).
        if ($this->creditNote) {
            $this->paymentMethod = 'cash';
        }

        $this->purchases = Purchase::query()
            ->where('supplier_id', $supplier->id)
            ->whereIn('status', [Purchase::STATUS_RECEIVED, Purchase::STATUS_PARTIALLY_RECEIVED])
            ->orderByDesc('id')
            ->limit(25)
            ->get()
            ->map(fn (Purchase $p) => ['id' => (int) $p->id, 'number' => $p->purchase_number, 'accrued' => number_format($p->accruedCost(), 2), 'ordered' => number_format((float) $p->total_cost, 2)])
            ->values()
            ->all();

        $this->damageReports = DamageReport::query()
            ->where('disposition', DamageReport::DISPOSITION_RETURN_TO_SUPPLIER)
            ->orderByDesc('id')
            ->limit(25)
            ->get()
            ->map(fn (DamageReport $r) => ['id' => (int) $r->id, 'number' => $r->report_number, 'branch' => (string) ($r->branch?->name ?? '')])
            ->values()
            ->all();
    }

    public function recordPayment()
    {
        $this->authorize('record', SupplierPayment::class);

        $amount = (float) $this->amount;

        // A credit note is a NEGATIVE payment: the admin types the magnitude;
        // the sign is the instrument's (decision 11).
        if ($this->creditNote && $amount > 0) {
            $amount = -$amount;
        }

        try {
            $result = app(SupplierPaymentService::class)->record(
                auth()->user(),
                $this->supplier,
                $this->purchaseId !== '' ? Purchase::find((int) $this->purchaseId) : null,
                $amount,
                $this->paymentMethod,
                $this->paymentDate,
                trim($this->referenceNumber) !== '' ? trim($this->referenceNumber) : null,
                trim($this->notes) !== '' ? trim($this->notes) : null,
                $this->creditNote ? $this->damageReportId : null,
            );
        } catch (SupplierPaymentException|ValidationException $e) {
            $this->errorMessage = $e instanceof ValidationException
                ? implode(' ', collect($e->errors())->flatten()->all())
                : $e->getMessage();

            return;
        }

        $payment = $result['payment'];

        session()->flash('success', $result['possible_duplicate'] !== null
            ? __('Draft :number recorded — FLAGGED: a confirmed payment for the same amount on the same day exists. Review before confirming.', ['number' => $payment->payment_number])
            : __('Draft :number recorded. Confirm it to move the money.', ['number' => $payment->payment_number]));

        return redirect()->route('supplier-payments.show', $payment);
    }

    public function render()
    {
        return view('livewire.purchasing.payments.create', [
            'methods' => PaymentMethod::query()->where('is_active', true)->orderBy('sort_order')->get(),
            'mainAccountBalance' => (float) CashAccount::query()
                ->where('account_type', 'branch')
                ->where('branch_id', Branch::query()->where('type', 'main')->value('id'))
                ->value('current_balance'),
        ])->layout('layouts.app');
    }
}
