<?php

namespace App\Modules\Returns\Http\Controllers;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Returns\Models\SalesReturn;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Renders a printable RETURN receipt (WF-10 step 6, Session 5.5
 * deliverable 2).
 *
 * GET /returns/{return}/receipt?format=58mm|80mm|a4
 *
 * Opens in a new tab/window (the return view's Print links point here);
 * the rendered HTML uses CSS @page size directives so the browser print
 * dialog produces a correctly-sized receipt (the Phase 3 print transport —
 * layouts/print.blade.php, the sales-receipt pattern). All three formats
 * render from the same data and may be printed repeatedly (reprint
 * allowed — the receipt is a customer document, not a state transition).
 *
 * Printable ONLY for COMPLETED returns (the receipt carries the refund
 * method/reference recorded at completion) — non-completed returns
 * redirect to the return view (the print links render only on completed
 * returns; this controller gate is the defense in depth).
 *
 * ReturnPolicy::view (token) + ::viewData (the docs/19 §3.5 data scope —
 * admin all / online online-only / branch roles own-branch) gate the read.
 *
 * ADR-010: NO tax/VAT line on the receipt (same rule as the Phase 3
 * receipts — asserted by test). Purchase cost is structurally absent —
 * the receipt renders return/customer/item display fields only, never any
 * cost column.
 */
class ReturnReceiptController
{
    public function __invoke(Request $request, SalesReturn $return)
    {
        Gate::authorize('view', $return);
        Gate::authorize('viewData', $return);

        if (! $return->isCompleted()) {
            return redirect()->route('returns.show', $return)
                ->with('error', __('The return receipt is available after the return is completed.'));
        }

        $format = $request->validate([
            'format' => ['nullable', 'string', 'in:58mm,80mm,a4'],
        ])['format'] ?? 'a4';

        $return->load([
            'items.garment:id,barcode,fiscal_year_serial',
            'items.saleInvoiceItem.product:id,code,name',
            'items.saleInvoiceItem.productSize:id,size_label',
            'branch:id,name,code,address,phone',
            'customer:id,phone,name',
            'processor:id,username,full_name',
            'approver:id,username,full_name',
            'originalSaleInvoice:id,invoice_number,completed_at,return_policy_snapshot',
        ]);

        $snapshot = $return->originalSaleInvoice?->return_policy_snapshot ?? [];
        $returnPeriodDays = (int) ($snapshot['return_period_days'] ?? 7);

        // The approval stamp's limit context (the approver + the limit the
        // approval decision ran against — the audit row's record).
        $approval = AuditLog::query()
            ->where('action', 'return.approve')
            ->where('reference_type', 'return')
            ->where('reference_id', $return->id)
            ->orderByDesc('performed_at')
            ->first();

        $data = [
            'return_number' => $return->return_number,
            'completed_at' => $return->completed_at?->format('Y-m-d H:i') ?? '',
            'branch' => [
                'name' => $return->branch?->name ?? config('app.name', 'Nondon'),
                'address' => $return->branch?->address,
                'phone' => $return->branch?->phone,
            ],
            'original_invoice_number' => $return->originalSaleInvoice?->invoice_number ?? '',
            'processed_by' => $return->processor?->full_name ?? $return->processor?->username ?? '',
            'customer' => $return->customer ? [
                'phone' => $return->customer->phone,
                'name' => $return->customer->name,
            ] : null,
            'items' => $return->items->map(fn ($item) => [
                'product_name' => $item->saleInvoiceItem?->product?->name ?? '(unknown product)',
                'size_label' => $item->saleInvoiceItem?->productSize?->size_label,
                'barcode' => $item->garment?->barcode ?? '(no barcode)',
                'disposition' => $item->disposition,
                'refund_amount' => (string) $item->refund_amount,
            ])->all(),
            'total_refund_amount' => (string) $return->total_refund_amount,
            'refund_method' => $return->refund_method ?? '',
            'refund_reference' => $return->refund_reference,
            'reason' => $return->return_reason,
            'approved_by' => $return->approver?->full_name ?? $return->approver?->username ?? '',
            'approval_limit' => $approval !== null
                ? ($approval->new_values['approval_limit'] ?? null)
                : null,
            'return_period_days' => $returnPeriodDays,
        ];

        return view('returns.receipts.'.$format, ['r' => $data]);
    }
}
