<?php

namespace App\Modules\Online\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Services\OnlineOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Online order endpoints (Session 4.1 — the minimal backend surface).
 *
 * GET /online/orders  — list placeholder (the full management UI — filters,
 *                       item builder, confirm/cancel actions — is Session
 *                       4.4's Livewire work; this route only proves the
 *                       view-authorization surface and renders the list).
 * POST /online/orders — JSON creation endpoint for tests and any non-Livewire
 *                       client; WF-8 step 1 via OnlineOrderService. The UI
 *                       flow will call the same service from Session 4.4.
 *
 * Authorization: OnlineOrderPolicy (viewAny / create) — online_team,
 * online_supervisor, main_branch_admin. purchase_cost and supplier data
 * are structurally absent from every payload (the Online module never
 * reads them).
 */
class OnlineOrderController extends Controller
{
    public function index(): View
    {
        Gate::authorize('viewAny', OnlineOrder::class);

        $orders = OnlineOrder::query()
            ->with(['customer:id,phone,name', 'staff:id,username'])
            ->orderByDesc('id')
            ->paginate(25); // doc 06 §6.3 list convention

        return view('online.orders.index', ['orders' => $orders]);
    }

    public function store(Request $request, OnlineOrderService $service): JsonResponse
    {
        Gate::authorize('create', OnlineOrder::class);

        $data = $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'customer_name' => ['nullable', 'string', 'max:200'],
            'customer_address' => ['nullable', 'string', 'max:500'],
            'payment_method' => ['required', 'string', 'in:advance,cod'],
            'advance_amount' => ['nullable', 'numeric', 'min:0'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'min:1'],
            'items.*.product_size_id' => ['nullable', 'integer', 'min:1'],
            'items.*.final_price' => ['required', 'numeric', 'gt:0'],
        ]);

        $order = $service->createOrder($data, $request->user());

        return response()->json([
            'id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'payment_method' => $order->payment_method,
            'total_amount' => (float) $order->total_amount,
            'item_count' => $order->items()->count(),
        ], 201);
    }
}
