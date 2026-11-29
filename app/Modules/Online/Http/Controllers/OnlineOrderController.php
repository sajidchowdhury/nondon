<?php

namespace App\Modules\Online\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Services\OnlineOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Online order endpoints (Session 4.1 backend surface; Session 4.4 supersedes
 * the list placeholder with the full Livewire management UI).
 *
 * POST /online/orders — JSON creation endpoint for tests and any non-Livewire
 *                       client; WF-8 step 1 via OnlineOrderService. The
 *                       Livewire creation form calls the same service.
 *
 * GET /online/orders is now the Session 4.4 Livewire list
 * (OnlineOrderList); the controller's former index() placeholder and its
 * self-contained view were removed in 4.4.
 *
 * Authorization: OnlineOrderPolicy (create) — online_team,
 * online_supervisor, main_branch_admin. purchase_cost and supplier data
 * are structurally absent from every payload (the Online module never
 * reads them).
 */
class OnlineOrderController extends Controller
{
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
