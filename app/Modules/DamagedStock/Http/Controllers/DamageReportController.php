<?php

namespace App\Modules\DamagedStock\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\DamagedStock\Services\DamageService;
use App\Modules\Inventory\Models\Garment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response as Http;

/**
 * Damage-report endpoints (Session 5.2 — the WF-12 steps 1-3 core surface;
 * docs/19 §Session 5.2 deliverables 2-3).
 *
 * Session 5.1 shipped the gated stub surface so the policy wiring was
 * provable end-to-end before any flow existed; Session 5.2 replaces the
 * stub bodies with the real DamageService flows:
 *
 *  - POST /damage-reports          → DamageReportPolicy::report (damage.report
 *                                    — all five roles) + DamageService::reportDamage:
 *                                    the IMMEDIATE SALE BLOCK (available/clearance
 *                                    → damaged) inside one audited transaction.
 *  - POST /damage-reports/{report}/verify → DamageReportPolicy::verify
 *                                    (damage.verify — supervisor + admin,
 *                                    own-branch scope) + verifyDamage: the
 *                                    supervisor's signed hand-off (fact record,
 *                                    no stock event).
 *  - POST /damage-reports/{report}/route  → DamageReportPolicy::verify (the
 *                                    same hand-off authority) + routeToMain:
 *                                    disposition = send_to_main, NO garment
 *                                    movement (docs/20 §4.2 crux B — custody
 *                                    confirmation lands in 5.3's startInspection).
 *  - POST /damage-reports/{report}/inspect → DamageReportPolicy::inspect
 *                                    (damage.disposition — admin ONLY) +
 *                                    startInspection: Main Branch custody
 *                                    (damaged → under_inspection at Main —
 *                                    the inspection area), report verified →
 *                                    inspected (Session 5.3, WF-12 step 4).
 *  - POST /damage-reports/{report}/disposition → DamageReportPolicy::dispose
 *                                    (damage.disposition — admin ONLY) +
 *                                    decideDisposition: the five outcomes
 *                                    (repair / return_to_supplier /
 *                                    clearance / keep_damaged / dispose),
 *                                    each with its governed movement
 *                                    (Session 5.3, WF-12 step 5).
 *  - POST /damage-reports/{report}/supplier-rejection →
 *                                    DamageReportPolicy::dispose +
 *                                    recordSupplierRejection: the loop
 *                                    closes on the SAME report
 *                                    (rejected_by_supplier; the widened
 *                                    damage_report movement re-blocks the
 *                                    garment — Session 5.3, WF-12 step 6).
 *  - GET /damage-reports           → DamageReportPolicy::viewAny — the list
 *                                    placeholder. Session 5.8 replaces it with
 *                                    the inspection board / disposition console UI.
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

    /**
     * WF-12 step 1: report a garment damaged (the immediate sale block).
     */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('report', DamageReport::class);

        $data = $request->validate([
            'garment_id' => ['required', 'integer', 'exists:garments,id'],
            'damage_description' => ['required', 'string', 'max:2000'],
            'evidence_path' => ['nullable', 'string', 'max:2000'],
        ]);

        $garment = Garment::findOrFail($data['garment_id']);

        $report = app(DamageService::class)->reportDamage(
            $garment,
            $request->user(),
            $data['damage_description'],
            $data['evidence_path'] ?? null,
        );

        return response()->json([
            'message' => __('Damage report :number recorded — the garment is blocked from sale immediately.', [
                'number' => $report->report_number,
            ]),
            'report' => [
                'id' => $report->id,
                'report_number' => $report->report_number,
                'garment_id' => $report->garment_id,
                'branch_id' => $report->branch_id,
                'status' => $report->status,
                'disposition' => $report->disposition,
                'garment_current_status' => $report->garment->current_status,
            ],
        ], Http::HTTP_CREATED);
    }

    /**
     * WF-12 step 2: the supervisor verifies the damage (fact record — the
     * signed hand-off; findings notes land in the audit trail).
     */
    public function verify(Request $request, DamageReport $report): JsonResponse
    {
        $data = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $verified = app(DamageService::class)->verifyDamage(
            $report,
            $request->user(),
            $data['notes'] ?? null,
        );

        return response()->json([
            'message' => __('Damage report :number verified.', ['number' => $verified->report_number]),
            'report' => [
                'id' => $verified->id,
                'report_number' => $verified->report_number,
                'status' => $verified->status,
                'verified_by' => $verified->verified_by,
                'verified_at' => $verified->verified_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * WF-12 step 3: route the verified report to Main Branch (the submission
     * fact — the garment stays damaged at the reporting branch; Main Branch
     * confirms custody in Session 5.3).
     */
    public function routeToMain(Request $request, DamageReport $report): JsonResponse
    {
        $routed = app(DamageService::class)->routeToMain($report, $request->user());

        return response()->json([
            'message' => __('Damage report :number routed to Main Branch — the garment travels under branch responsibility; Main Branch records custody on receipt.', [
                'number' => $routed->report_number,
            ]),
            'report' => [
                'id' => $routed->id,
                'report_number' => $routed->report_number,
                'status' => $routed->status,
                'disposition' => $routed->disposition,
            ],
        ]);
    }

    /**
     * WF-12 step 4: Main Branch takes custody of the routed garment
     * (inspection_start movement — damaged → under_inspection at Main; the
     * report flips verified → inspected).
     */
    public function inspect(Request $request, DamageReport $report): JsonResponse
    {
        Gate::authorize('inspect', $report);

        $inspected = app(DamageService::class)->startInspection($report, $request->user());

        return response()->json([
            'message' => __('Damage report :number taken into Main Branch custody — the garment is under inspection.', [
                'number' => $inspected->report_number,
            ]),
            'report' => [
                'id' => $inspected->id,
                'report_number' => $inspected->report_number,
                'status' => $inspected->status,
                'disposition' => $inspected->disposition,
                'garment_current_status' => $inspected->garment->current_status,
            ],
        ]);
    }

    /**
     * WF-12 step 5: the admin decides the disposition (repair /
     * return_to_supplier / clearance / keep_damaged / dispose — each with
     * its governed movement).
     */
    public function dispose(Request $request, DamageReport $report): JsonResponse
    {
        Gate::authorize('dispose', $report);

        $data = $request->validate([
            'disposition' => ['required', 'string', 'in:repair,return_to_supplier,clearance,keep_damaged,dispose'],
            'notes' => ['nullable', 'string', 'max:2000', 'required_if:disposition,return_to_supplier'],
        ]);

        $decided = app(DamageService::class)->decideDisposition(
            $report,
            $request->user(),
            $data['disposition'],
            $data['notes'] ?? null,
        );

        return response()->json([
            'message' => __('Damage report :number disposition decided: :disposition.', [
                'number' => $decided->report_number,
                'disposition' => $decided->disposition,
            ]),
            'report' => [
                'id' => $decided->id,
                'report_number' => $decided->report_number,
                'status' => $decided->status,
                'disposition' => $decided->disposition,
                'disposition_notes' => $decided->disposition_notes,
                'garment_current_status' => $decided->garment->current_status,
            ],
        ]);
    }

    /**
     * WF-12 step 6: the supplier rejected the returned garment — the loop
     * closes on the SAME report (rejected_by_supplier; the garment re-enters
     * the damaged holding state via the widened damage_report movement).
     */
    public function supplierRejection(Request $request, DamageReport $report): JsonResponse
    {
        Gate::authorize('dispose', $report);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        $rejected = app(DamageService::class)->recordSupplierRejection(
            $report,
            $request->user(),
            $data['reason'],
        );

        return response()->json([
            'message' => __('Supplier rejection recorded on damage report :number — the garment is back in the damaged holding state; a fresh disposition decision may now be made.', [
                'number' => $rejected->report_number,
            ]),
            'report' => [
                'id' => $rejected->id,
                'report_number' => $rejected->report_number,
                'status' => $rejected->status,
                'disposition' => $rejected->disposition,
                'disposition_notes' => $rejected->disposition_notes,
                'garment_current_status' => $rejected->garment->current_status,
            ],
        ]);
    }
}
