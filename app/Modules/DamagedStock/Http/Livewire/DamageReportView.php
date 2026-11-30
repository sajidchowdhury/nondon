<?php

namespace App\Modules\DamagedStock\Http\Livewire;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\DamagedStock\Services\DamageService;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Returns\Models\SalesReturn;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * DamageReportView — the WF-12 document detail with the per-state,
 * role-gated verification/routing actions (Session 5.8, docs/19 §Session
 * 5.8 deliverable 1; the 4.4/5.5 view pattern).
 *
 * THIN OVER THE SERVICES: verify / route-to-Main delegate to DamageService
 * (5.2). The component owns ONLY the presentation: which buttons render
 * (policy × state × own-branch), the verification-notes modal, the routing
 * confirmation, and the display of service errors verbatim (the named
 * double-verify / status messages surface inside the flow — never a bare
 * 403).
 *
 * SURFACED LINKED FACTS:
 *  - the status pipeline (pending → verified → inspected → disposed) with
 *    the actor stamps (reporter / verifier / disposition-by);
 *  - the MOVEMENT CHAIN: every inventory movement referenced to THIS
 *    report (damage_report, inspection_start, inspection_complete,
 *    return_to_supplier, clearance_mark, disposal) — the garment's path
 *    under this document;
 *  - the originating return (WF-10 defective hand-off): the 5.4
 *    composition's deterministic description ("Auto-created from return
 *    RET-...") parsed into a deep-link — the paperwork behind the damage;
 *  - the decision trail (disposition + notes + decider) when decided.
 *
 * DATA SCOPE (no HasBranchScope on the model by design — routing crosses
 * branches; the DOCUMENT is scoped): the view binds WITHOUT a branch
 * scope and re-checks branch membership for non-admins with a 404 —
 * the no-existence-leak convention (another branch's supervisor finds
 * the report INVISIBLE).
 *
 * purchase_cost and supplier data are structurally absent.
 */
class DamageReportView extends Component
{
    public int $reportId;

    public DamageReport $report;

    // -- Verification modal (WF-12 step 2) --
    public bool $showVerifyModal = false;

    public string $verifyNotes = '';

    public array $verifyErrors = [];

    public string $actionError = '';

    public string $actionSuccess = '';

    public function mount(int $reportId): void
    {
        $found = DamageReport::find($reportId);

        if (! $found) {
            abort(404);
        }

        $this->authorize('view', $found);

        // Data scope: the document belongs to its REPORTING branch. A
        // non-admin outside that branch finds the report INVISIBLE (404 —
        // no existence leak). Admin is exempt (all-branch authority).
        $user = auth()->user();

        if (! $user?->hasRole('main_branch_admin')
            && (int) $found->branch_id !== (int) $user?->assigned_branch_id) {
            abort(404);
        }

        $this->reportId = $found->id;
        $this->report = $found;
    }

    public function openVerify(): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';
        $this->verifyNotes = '';
        $this->verifyErrors = [];
        $this->showVerifyModal = true;
    }

    public function closeVerify(): void
    {
        $this->showVerifyModal = false;
        $this->verifyErrors = [];
    }

    /** WF-12 step 2 — the supervisor's signed hand-off (the service owns the branch scope under the lock). */
    public function verify(DamageService $service): void
    {
        $this->actionError = '';
        $this->verifyErrors = [];

        try {
            $report = $service->verifyDamage($this->report->fresh(), auth()->user(), $this->verifyNotes !== '' ? $this->verifyNotes : null);
        } catch (AuthorizationException $e) {
            $this->showVerifyModal = false;
            $this->actionError = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            // Verbatim (the named double-verify / status messages).
            $this->verifyErrors = $e->errors();

            return;
        }

        $this->showVerifyModal = false;
        $this->report = $report->fresh();
        $this->actionSuccess = __('Damage report :number verified — it can now be routed to Main Branch.', ['number' => $this->report->report_number]);
    }

    /** WF-12 step 3 — route the verified report to Main Branch (the submission fact). */
    public function routeToMain(DamageService $service): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';

        try {
            $report = $service->routeToMain($this->report->fresh(), auth()->user());
        } catch (AuthorizationException $e) {
            $this->actionError = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                foreach ((array) $messages as $message) {
                    $this->actionError = $message;
                }
            }

            return;
        }

        $this->report = $report->fresh();
        $this->actionSuccess = __('Damage report :number routed to Main Branch — the garment travels under branch responsibility; Main Branch records custody on receipt.', ['number' => $this->report->report_number]);
    }

    public function render()
    {
        $report = $this->report->fresh([
            'garment:id,barcode,fiscal_year_serial,current_status,is_clearance,current_branch_id,current_location_id,product_id,product_size_id',
            'garment.product:id,code,name',
            'garment.productSize:id,size_label',
            'garment.currentBranch:id,name,code',
            'garment.currentLocation:id,name,code',
            'branch:id,name,code',
            'reporter:id,username,full_name',
            'verifier:id,username,full_name',
            'dispositionBy:id,username,full_name',
        ]);

        $user = auth()->user();
        $isAdmin = $user?->hasRole('main_branch_admin');

        // The movement chain: every inventory movement referenced to THIS
        // report (the garment's path under this document).
        $movements = InventoryMovement::query()
            ->where('reference_type', 'damage_report')
            ->where('reference_id', $report->id)
            ->with(['fromBranch:id,code,name', 'toBranch:id,code,name', 'toLocation:id,name,code', 'performedBy:id,username,full_name'])
            ->orderBy('id')
            ->get();

        // The originating return (the WF-10 defective hand-off).
        $originatingReturn = null;
        $originatingReturnId = null;

        if (preg_match('/from return ([A-Z0-9\-]+):/', $report->damage_description, $m)) {
            $originatingReturn = $m[1];
            $found = SalesReturn::where('return_number', $m[1])->first();
            $originatingReturnId = $found?->id;
        }

        // The verification notes (the signed hand-off's findings live in
        // the audit trail — docs/03 §3.13 defines no notes column).
        $verification = AuditLog::query()
            ->where('action', 'damage.verify')
            ->where('reference_type', 'damage_report')
            ->where('reference_id', $report->id)
            ->orderByDesc('performed_at')
            ->first();

        // Button flags (policy × state × own-branch) — the service
        // re-enforces everything under the row locks.
        $canVerify = $report->isPending()
            && $user?->can('verify', $report)
            && ($isAdmin || (int) $user?->assigned_branch_id === (int) $report->branch_id);

        $canRoute = $report->isVerified()
            && $report->disposition === DamageReport::DISPOSITION_PENDING
            && $user?->can('verify', $report)
            && ($isAdmin || (int) $user?->assigned_branch_id === (int) $report->branch_id);

        $actionableForConsole = $user?->can('damage.disposition')
            && (($report->disposition === DamageReport::DISPOSITION_RETURN_TO_SUPPLIER)
                || (in_array($report->status, [DamageReport::STATUS_VERIFIED, DamageReport::STATUS_INSPECTED], true)
                    && in_array($report->disposition, [DamageReport::DISPOSITION_PENDING, DamageReport::DISPOSITION_SEND_TO_MAIN], true)));

        return view('livewire.damage.view', [
            'report' => $report,
            'movements' => $movements,
            'originatingReturn' => $originatingReturn,
            'originatingReturnId' => $originatingReturnId,
            'verificationNotes' => $verification?->new_values['verification_notes'] ?? null,
            'statusLabels' => DamageReport::statusLabels(),
            'dispositionLabels' => DamageReport::dispositionLabels(),
            'canVerify' => $canVerify,
            'canRoute' => $canRoute,
            'actionableForConsole' => $actionableForConsole,
        ])->layout('layouts.app');
    }
}
