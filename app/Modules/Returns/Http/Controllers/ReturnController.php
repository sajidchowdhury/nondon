<?php

namespace App\Modules\Returns\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Returns\Models\SalesReturn;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response as Http;

/**
 * Returns endpoints (Session 5.1 — minimal, for tests only; docs/19
 * §Session 5.1 deliverable 7).
 *
 * Session 5.1 ships NO business flows — the data model, numbering and
 * policy surface only. These routes exist so the policy/permission wiring
 * is proven END-TO-END now (403 matrix per role) and so Session 5.4 drops
 * the real WF-10 initiation into an already-gated surface:
 *
 *  - POST /returns  → ReturnPolicy::initiatePhysical (return.initiate).
 *    The handler is an explicit 5.4 STUB: it authorizes, then answers
 *    503 with the session pointer — it creates NOTHING (the
 *    create-is-inert contract is asserted by ReturnDataModelTest).
 *    Session 5.4 replaces the stub body with ReturnService::initiate().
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

    public function store(): JsonResponse
    {
        Gate::authorize('initiatePhysical', SalesReturn::class);

        // Session 5.1 stub — authorized callers get the explicit contract;
        // no document is created, no stock is touched, no number burned.
        return response()->json([
            'message' => __('The physical return workflow is implemented in Session 5.4 (docs/19 §Session 5.4).'),
            'implemented_in' => 'Session 5.4',
        ], Http::HTTP_SERVICE_UNAVAILABLE);
    }
}
