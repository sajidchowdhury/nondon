<?php

namespace App\Modules\Returns\Http\Livewire;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Courier\Models\CashTransaction;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Returns\Services\ReturnService;
use App\Modules\Sales\Models\PaymentMethod;
use App\Modules\Sales\Models\SaleInvoice;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * ReturnView — the full return detail with per-state, role-gated actions
 * (Session 5.5, docs/19 §Session 5.5 deliverable 1 — the 4.4 view pattern).
 *
 * THIN OVER THE SERVICES: approve / reject / complete / link-exchange all
 * delegate to ReturnService (5.4). The component owns ONLY the
 * presentation: which buttons render (policy × state), the reason modals
 * (the service re-enforces reason-required), the refund-method modal
 * (the reference field appears exactly when the selected rail's
 * requires_reference is true — the service re-enforces), and the display
 * of service errors verbatim (the NAMED above-limit escalation message
 * surfaces inside the approval flow — never a paraphrase, never a bare
 * 403).
 *
 * SURFACED LINKED FACTS:
 *  - the auto-created damage reports (defective items): located by the
 *    5.4 composition's deterministic description ("Auto-created from
 *    return RET-...") — the report row IS the record (docs/20 §4.4 crux
 *    D discipline — no separate link table);
 *  - the cash ledger fact: the refund_disbursement transaction referenced
 *    to the return (the minimal-cash footprint — no cash UI in Phase 5);
 *  - the linked exchange sale (docs/20 §4.1 crux A): shown when
 *    replacement_sale_invoice_id is set; the link action (completed,
 *    unlinked returns, linkExchange policy) takes the replacement POS
 *    invoice number — the second half of the exchange flow.
 *
 * purchase_cost and supplier data are structurally absent — the Returns
 * module never reads them.
 */
class ReturnView extends Component
{
    public SalesReturn $return;

    // -- Reject modal --
    public bool $showRejectModal = false;

    public string $rejectReason = '';

    // -- Refund (complete) modal --
    public bool $showRefundModal = false;

    public string $refundMethod = 'cash';

    public string $refundReference = '';

    public array $refundErrors = [];

    // -- Link exchange modal --
    public bool $showExchangeModal = false;

    public string $exchangeInvoiceNumber = '';

    public array $exchangeErrors = [];

    public string $actionError = '';

    public string $actionSuccess = '';

    public function mount(SalesReturn $return): void
    {
        $this->authorize('view', $return);
        $this->authorize('viewData', $return);
        $this->return = $return;
    }

    /** The active payment methods (the refund rails). */
    public function refundMethods()
    {
        return PaymentMethod::query()->active()->orderBy('id')->get(['id', 'name', 'display_name', 'requires_reference', 'is_cash_method']);
    }

    /** The selected rail requires a reference (drives the modal's field). */
    public function updatedRefundMethod(): void
    {
        $this->refundErrors = [];
    }

    public function openReject(): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';
        $this->rejectReason = '';
        $this->showRejectModal = true;
    }

    /** WF-10 step 4 — approve (the limit check is the service's, under the row lock). */
    public function approve(ReturnService $service): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';

        try {
            $return = $service->approveReturn($this->return->fresh(), auth()->user());
        } catch (AuthorizationException $e) {
            $this->actionError = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            // The NAMED above-limit escalation ("requires Main Branch Admin
            // approval") surfaces verbatim — a workflow step, not a 403.
            foreach ($e->errors() as $messages) {
                foreach ((array) $messages as $message) {
                    $this->actionError = $message;
                }
            }

            return;
        }

        $this->return = $return->fresh(['items']);
        $this->actionSuccess = __('Return :number approved — it is ready for completion.', ['number' => $this->return->return_number]);
    }

    public function closeReject(): void
    {
        $this->showRejectModal = false;
    }

    /** WF-10 step 4 — reject (the durable side exit). */
    public function reject(ReturnService $service): void
    {
        $this->actionError = '';

        try {
            $return = $service->rejectReturn($this->return->fresh(), auth()->user(), $this->rejectReason);
        } catch (AuthorizationException $e) {
            $this->showRejectModal = false;
            $this->actionError = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            // Verbatim (the reason-required named message).
            foreach ($e->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->addError('rejectReason', $message);
                }
            }

            return;
        }

        $this->showRejectModal = false;
        $this->return = $return->fresh(['items']);
        $this->actionSuccess = __('Return :number rejected — the refusal is on the durable audit record.', ['number' => $this->return->return_number]);
    }

    public function openRefund(): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';
        $this->refundErrors = [];
        $this->refundMethod = 'cash';
        $this->refundReference = '';
        $this->showRefundModal = true;
    }

    public function closeRefund(): void
    {
        $this->showRefundModal = false;
        $this->refundErrors = [];
    }

    /** WF-10 step 5 — complete the refund (the atomic core is the service's). */
    public function complete(ReturnService $service): void
    {
        $this->actionError = '';
        $this->refundErrors = [];

        try {
            $return = $service->completePhysicalReturn(
                $this->return->fresh(),
                auth()->user(),
                $this->refundMethod,
                $this->refundReference !== '' ? $this->refundReference : null,
            );
        } catch (AuthorizationException $e) {
            $this->showRefundModal = false;
            $this->actionError = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            // Service errors flattened verbatim into the modal (the 4.4
            // pattern — named failures, e.g. the missing rail reference).
            $this->refundErrors = $e->errors();

            return;
        }

        $this->showRefundModal = false;
        $this->return = $return->fresh(['items']);
        $this->actionSuccess = __('Return :number completed — the refund is recorded and the receipt is printable.', ['number' => $this->return->return_number]);
    }

    public function openExchange(): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';
        $this->exchangeErrors = [];
        $this->exchangeInvoiceNumber = '';
        $this->showExchangeModal = true;
    }

    public function closeExchange(): void
    {
        $this->showExchangeModal = false;
        $this->exchangeErrors = [];
    }

    /** Link the exchange sale (docs/20 §4.1 crux A — the second half). */
    public function linkExchange(ReturnService $service): void
    {
        $this->actionError = '';
        $this->exchangeErrors = [];

        $branchId = (int) $this->return->branch_id;
        $number = trim($this->exchangeInvoiceNumber);

        if ($number === '') {
            $this->exchangeErrors = ['exchange' => __('Enter the replacement sale\'s invoice number.')];

            return;
        }

        $invoice = SaleInvoice::where('invoice_number', $number)->first();

        if (! $invoice) {
            $this->exchangeErrors = ['exchange' => __('No invoice found with number :number.', ['number' => $number])];

            return;
        }

        try {
            $return = $service->linkExchangeSale($this->return->fresh(), $invoice, auth()->user());
        } catch (AuthorizationException $e) {
            $this->showExchangeModal = false;
            $this->actionError = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            // Service errors flattened verbatim (named same-branch /
            // must-be-completed / must-be-after rules).
            $this->exchangeErrors = $e->errors();

            return;
        }

        $this->showExchangeModal = false;
        $this->return = $return->fresh(['items']);
        $this->actionSuccess = __('Exchange sale :invoice linked to return :number.', [
            'invoice' => $invoice->invoice_number,
            'number' => $this->return->return_number,
        ]);
    }

    public function render()
    {
        $this->authorize('view', $this->return);
        $this->authorize('viewData', $this->return);

        $return = $this->return->fresh([
            'items.garment:id,barcode,fiscal_year_serial,current_status',
            'items.saleInvoiceItem:id,sale_invoice_id,final_price',
            'items.saleInvoiceItem.product:id,code,name',
            'items.saleInvoiceItem.productSize:id,size_label',
            'branch:id,name,code',
            'customer:id,phone,name',
            'processor:id,username,full_name',
            'approver:id,username,full_name',
            'originalSaleInvoice:id,invoice_number,completed_at,total_amount',
            'replacementSaleInvoice:id,invoice_number,completed_at,total_amount',
        ]);

        // The approval-limit context (the approval stamp's limit story).
        $limit = SalesReturn::refundApprovalLimit();

        // The auto-created damage reports (the 5.4 composition's
        // deterministic description — see the class docblock).
        $damageReports = DamageReport::query()
            ->with('garment:id,barcode')
            ->where('damage_description', 'like', '%from return '.$return->return_number.':%')
            ->orderBy('id')
            ->get();

        // The cash ledger fact (the minimal-cash footprint, §3.7 decision 3).
        $cashTransaction = CashTransaction::query()
            ->where('reference_type', CashTransaction::REFERENCE_TYPE_RETURN)
            ->where('reference_id', $return->id)
            ->where('transaction_type', CashTransaction::TYPE_REFUND_DISBURSEMENT)
            ->first();

        // The rejection reason (the durable audit record — docs/03 §3.9
        // defines no rejection-reason column).
        $rejection = AuditLog::query()
            ->where('action', 'return.reject')
            ->where('reference_type', 'return')
            ->where('reference_id', $return->id)
            ->orderByDesc('performed_at')
            ->first();

        return view('livewire.returns.view', [
            'return' => $return,
            'approvalLimit' => $limit,
            'damageReports' => $damageReports,
            'cashTransaction' => $cashTransaction,
            'rejectionReason' => $rejection?->reason ?? ($rejection->new_values['reason'] ?? null),
        ])->layout('layouts.app');
    }
}
