<?php

namespace App\Modules\Returns\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Models\User;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Returns\Services\ReturnService;
use App\Modules\Sales\Models\SaleInvoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response as Http;

/**
 * Returns endpoints (Session 5.1 minimal surface; the initiation stub was
 * replaced by the REAL WF-10 flow in Session 5.4).
 *
 *  - POST /returns  → ReturnPolicy::initiatePhysical (return.initiate) →
 *    ReturnService::initiatePhysicalReturn — the pending return document
 *    (eligibility enforced: original branch, snapshot window, duplicate
 *    prevention, garment-on-invoice). The full WF-10 UI (lookup widget,
 *    item selection, approval modals, receipts) is Session 5.5; this JSON
 *    surface is the backend contract the UI drives and the tests prove.
 *
 *  - GET /returns   → ReturnPolicy::viewAny — the list placeholder.
 *    Session 5.5 replaces it with the Livewire management UI.
 *
 * purchase_cost and supplier data are structurally absent from every
 * payload (the Returns module never reads them).
 */
class ReturnController extends Controller
{
    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', SalesReturn::class);

        return response()->json([
            'message' => __('Returns list placeholder — the management UI arrives in Session 5.5 (docs/19 §Session 5.5).'),
            'implemented_in' => 'Session 5.5',
        ]);
    }

    public function store(Request $request, ReturnService $returnService): JsonResponse
    {
        Gate::authorize('initiatePhysical', SalesReturn::class);

        $validated = $request->validate([
            'original_sale_invoice_id' => ['required', 'integer', Rule::exists('sale_invoices', 'id')],
            'garment_ids' => ['required', 'array', 'min:1'],
            'garment_ids.*' => ['required', 'integer', Rule::exists('garments', 'id')],
            'reason' => ['required', 'string', 'max:255'],
            'item_dispositions' => ['sometimes', 'array'],
            'item_dispositions.*' => ['required', Rule::in(['restock', 'damaged'])],
        ]);

        /** @var User $user */
        $user = $request->user();

        $invoice = SaleInvoice::findOrFail($validated['original_sale_invoice_id']);

        $return = $returnService->initiatePhysicalReturn(
            $invoice,
            $validated['garment_ids'],
            $validated['reason'],
            $user,
            $validated['item_dispositions'] ?? [],
        );

        return response()->json([
            'message' => __('Return :number initiated (pending approval).', ['number' => $return->return_number]),
            'return' => $return->only([
                'id', 'return_number', 'return_type', 'original_sale_invoice_id', 'branch_id',
                'processed_by', 'customer_id', 'total_refund_amount', 'refund_status',
                'return_reason', 'is_defective',
            ]),
            'items' => $return->items->map(fn ($item) => $item->only([
                'id', 'garment_id', 'sale_invoice_item_id', 'refund_amount', 'disposition',
            ]))->all(),
        ], Http::HTTP_CREATED);
    }
}
