<?php

namespace App\Modules\Online\Http\Controllers;

use App\Modules\Online\Models\OnlineOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Renders a printable courier dispatch slip for an online order (WF-9
 * step 5, Session 4.6 deliverable 4).
 *
 * GET /online/orders/{order}/dispatch-slip?format=80mm|a4
 *
 * Opens in a new tab/window (the order view's Print-slip buttons link
 * here); the rendered HTML uses CSS @page size directives so the browser
 * print dialog produces a correctly-sized slip (the Phase 3 print
 * transport — layouts/print.blade.php). Both formats render from the same
 * data and may be printed repeatedly (reprint allowed — the slip is a
 * courier hand-off document, not a state transition).
 *
 * Printable only AFTER dispatch — the slip carries the courier name/
 * tracking recorded at dispatch, so the gate is the dispatch timestamp
 * itself (`courier_dispatched_at` non-null), not a status list: every
 * post-dispatch state (courier_dispatched / delivered / refund_pending /
 * cancelled-after-dispatch) keeps its slip for reference — reprint
 * allowed — while pre-dispatch orders (and a pre-dispatch cancellation,
 * which never gained courier fields) redirect to the order view. The
 * OnlineOrderPolicy::view gate enforces the docs/17 §3.5 viewing matrix
 * (online_team / online_supervisor / main_branch_admin; branch roles
 * 403).
 *
 * ADR-010: NO tax/VAT line on the slip (same rule as the Phase 3
 * receipts — asserted by test). Purchase cost is structurally absent —
 * the slip renders order/customer/item display fields only, never any
 * cost column (docs/17 rule 8 sensitive-data discipline).
 */
class DispatchSlipController
{
    public function __invoke(Request $request, OnlineOrder $order)
    {
        Gate::authorize('view', $order);

        if ($order->courier_dispatched_at === null) {
            return redirect()->route('online.orders.show', $order)
                ->with('error', __('The dispatch slip is available after the order is dispatched to the courier.'));
        }

        $format = $request->validate([
            'format' => ['nullable', 'string', 'in:80mm,a4'],
        ])['format'] ?? 'a4';

        $order->load(['customer:id,phone,name,address', 'items.garment:id,barcode', 'items.product:id,code,name', 'items.productSize:id,size_label', 'staff:id,username,full_name']);

        return view('online.dispatch-slip.'.$format, ['order' => $order]);
    }
}
