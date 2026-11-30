<?php

namespace App\Modules\DamagedStock\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\DamagedStock\Models\DamageReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response as Http;

/**
 * Damage-report endpoints (Session 5.1 — minimal, for tests only; docs/19
 * §Session 5.1 deliverable 7).
 *
 * Session 5.1 ships NO business flows — the data model, numbering and
 * policy surface only. These routes exist so the policy/permission wiring
 * is proven END-TO-END now (403 matrix per role) and so Session 5.2 drops
 * the real WF-12 reporting into an already-gated surface:
 *
 *  - POST /damage-reports → DamageReportPolicy::report (damage.report —
 *    all five roles). The handler is an explicit 5.2 STUB: it authorizes,
 *    then answers 503 with the session pointer — it creates NOTHING and
 *    touches no garment state (the create-is-inert contract is asserted
 *    by DamageDataModelTest). Session 5.2 replaces the stub body with
 *    DamageService::reportDamage() (the immediate sale block).
 *
 *  - GET /damage-reports  → DamageReportPolicy::viewAny — the list
 *    placeholder. Session 5.8 replaces it with the inspection board /
 *    disposition console UI.
 *
 * purchase_cost and supplier data are structurally absent from every
 * payload (the DamagedStock module never reads them).
 */
class DamageReportController extends Controller
{
    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', DamageReport::class);

        return response()->json([
            'message' => __('Damage report list placeholder — the inspection board and disposition console arrive in Session 5.8 (docs/19 §Session 5.8).'),
            'implemented_in' => 'Session 5.8',
        ]);
    }

    public function store(): JsonResponse
    {
        Gate::authorize('report', DamageReport::class);

        // Session 5.1 stub — authorized callers get the explicit contract;
        // no document is created, no garment state is touched, no number
        // burned.
        return response()->json([
            'message' => __('The damage-report workflow is implemented in Session 5.2 (docs/19 §Session 5.2).'),
            'implemented_in' => 'Session 5.2',
        ], Http::HTTP_SERVICE_UNAVAILABLE);
    }
}
