<?php

namespace App\Modules\DamagedStock\Http\Livewire;

use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\DamagedStock\Services\DamageService;
use App\Modules\Inventory\Models\Garment;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * DispositionConsole — the admin's WF-12 steps 5-6 decision surface
 * (Session 5.8, docs/19 §Session 5.8 deliverable 1).
 *
 * THE FIVE OUTCOMES + THE SUPPLIER-REJECTION LOOP, each with its
 * confirmation modal:
 *  - repair               → records `inspection_complete` → available
 *                           (REQUIRES Main-Branch custody — a garment still
 *                           `damaged` renders the outcome BLOCKED with the
 *                           named reason; the service re-enforces under
 *                           the lock);
 *  - return_to_supplier   → records `return_to_supplier` →
 *                           returned_to_supplier; NOTES REQUIRED (the
 *                           supplier + reference — the report row IS the
 *                           supplier-return record, docs/20 §4.4 crux D);
 *  - clearance            → records `clearance_mark` → clearance
 *                           (is_clearance = true written inside the
 *                           movement service);
 *  - keep_damaged         → NO movement — the garment stays `damaged` in
 *                           the holding area; the report row becomes
 *                           final; notes required (UI);
 *  - dispose              → records `disposal` → disposed — TERMINAL; the
 *                           terminality warning renders in the modal; the
 *                           garment can NEVER re-enter stock; notes
 *                           required (UI).
 *  - supplier rejection   → on return_to_supplier rows: recordSupplierRejection
 *                           closes the loop on the SAME row
 *                           (rejected_by_supplier; the widened
 *                           damage_report movement re-blocks the garment),
 *                           and the five outcomes are offered AGAIN —
 *                           the re-decision entry.
 *
 * PREVIEW-TRUTH (the acceptance test): the movement preview in each
 * outcome's confirmation modal names the EXACT movement type and to-status
 * the service will record — computed from the garment's COMMITTED current
 * status; the service re-enforces every rule under the locks (the preview
 * is the truth, not a promise).
 *
 * ELIGIBLE ROWS: status ∈ [verified, inspected] with disposition ∈
 * [pending, send_to_main], PLUS disposition = rejected_by_supplier (the
 * only re-decision entry). Admin-only (damage.disposition) — all branches.
 *
 * purchase_cost and supplier data are structurally absent.
 */
class DispositionConsole extends Component
{
    /** ?report= — a deep-linked report preselected into the decision modal. */
    public ?int $preselect = null;

    public bool $showDecisionModal = false;

    public ?int $decisionReportId = null;

    public string $decisionOutcome = '';

    public string $decisionNotes = '';

    public array $decisionErrors = [];

    public bool $showRejectionModal = false;

    public ?int $rejectionReportId = null;

    public string $rejectionReason = '';

    public array $rejectionErrors = [];

    public string $actionError = '';

    public string $actionSuccess = '';

    public function mount(): void
    {
        abort_unless(auth()->user()?->can('damage.disposition'), 403);

        // The deep-link (?report=DMG id): preselect and open the modal.
        $preselect = (int) request()->query('report', '0');

        if ($preselect > 0) {
            $report = DamageReport::find($preselect);

            if ($report && $this->isActionable($report)) {
                $this->preselect = $report->id;
                $this->decisionReportId = $report->id;
                $this->showDecisionModal = true;
            }
        }
    }

    /** The rows the console can decide on (the eligibility rule, verbatim). */
    protected function isActionable(DamageReport $report): bool
    {
        if ($report->disposition === DamageReport::DISPOSITION_RETURN_TO_SUPPLIER) {
            return true; // the rejection loop's entry
        }

        if ($report->disposition === DamageReport::DISPOSITION_REJECTED_BY_SUPPLIER) {
            return true; // the rejection's re-decision entry (the only re-decision path)
        }

        return in_array($report->status, [DamageReport::STATUS_VERIFIED, DamageReport::STATUS_INSPECTED], true)
            && in_array($report->disposition, [DamageReport::DISPOSITION_PENDING, DamageReport::DISPOSITION_SEND_TO_MAIN], true);
    }

    public function openDecision(int $reportId): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';
        $this->decisionErrors = [];
        $this->decisionOutcome = '';
        $this->decisionNotes = '';
        $this->decisionReportId = $reportId;
        $this->showDecisionModal = true;
    }

    public function closeDecision(): void
    {
        $this->showDecisionModal = false;
        $this->decisionErrors = [];
    }

    public function updatedDecisionOutcome(): void
    {
        $this->decisionErrors = [];
    }

    /** WF-12 step 5 — decide the disposition (the governed movements are the service's). */
    public function decide(DamageService $service): void
    {
        $this->actionError = '';
        $this->decisionErrors = [];

        $report = DamageReport::find($this->decisionReportId ?? 0);

        if (! $report) {
            $this->showDecisionModal = false;
            $this->actionError = __('Damage report :number no longer exists.', ['number' => '#'.($this->decisionReportId ?? 0)]);

            return;
        }

        // UI-level notes rule (docs/19 §Session 5.8: notes mandatory for
        // rejection/keep/dispose; the service mandates return_to_supplier).
        // The error shape mirrors ValidationException::errors() — the same
        // keyed-arrays contract the blade flattens.
        if (in_array($this->decisionOutcome, [
            DamageReport::DISPOSITION_RETURN_TO_SUPPLIER,
            DamageReport::DISPOSITION_KEEP_DAMAGED,
            DamageReport::DISPOSITION_DISPOSE,
        ], true) && trim($this->decisionNotes) === '') {
            $this->decisionErrors = ['disposition_notes' => [__('A decision note is required for :outcome dispositions.', ['outcome' => $this->decisionOutcome])]];

            return;
        }

        try {
            $decided = $service->decideDisposition(
                $report->fresh(),
                auth()->user(),
                $this->decisionOutcome,
                trim($this->decisionNotes) !== '' ? trim($this->decisionNotes) : null,
            );
        } catch (AuthorizationException $e) {
            $this->showDecisionModal = false;
            $this->actionError = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            // The named rejections surface verbatim (the invalid
            // transition for a custody-less repair, the missing supplier
            // notes, the re-decision guard).
            $this->decisionErrors = $e->errors();

            return;
        }

        $this->showDecisionModal = false;

        if ($decided->disposition === DamageReport::DISPOSITION_RETURN_TO_SUPPLIER) {
            // The row STAYS OPEN by design — the supplier may reject.
            $this->actionSuccess = __('Damage report :number returned to supplier — the supplier may reject; the rejection loop stays open.', ['number' => $decided->report_number]);
        } else {
            $this->actionSuccess = __('Damage report :number disposition decided: :disposition.', [
                'number' => $decided->report_number,
                'disposition' => $decided->disposition,
            ]);
        }
    }

    public function openRejection(int $reportId): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';
        $this->rejectionErrors = [];
        $this->rejectionReason = '';
        $this->rejectionReportId = $reportId;
        $this->showRejectionModal = true;
    }

    public function closeRejection(): void
    {
        $this->showRejectionModal = false;
        $this->rejectionErrors = [];
    }

    /** WF-12 step 6 — record the supplier rejection (the loop closes on the SAME row). */
    public function reject(DamageService $service): void
    {
        $this->actionError = '';
        $this->rejectionErrors = [];

        $report = DamageReport::find($this->rejectionReportId ?? 0);

        if (! $report) {
            $this->showRejectionModal = false;
            $this->actionError = __('Damage report :number no longer exists.', ['number' => '#'.($this->rejectionReportId ?? 0)]);

            return;
        }

        try {
            $rejected = $service->recordSupplierRejection($report->fresh(), auth()->user(), $this->rejectionReason);
        } catch (AuthorizationException $e) {
            $this->showRejectionModal = false;
            $this->actionError = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            $this->rejectionErrors = $e->errors();

            return;
        }

        $this->showRejectionModal = false;
        $this->actionSuccess = __('Supplier rejection recorded on damage report :number — the garment is back in the damaged holding state; a fresh disposition decision may now be made.', ['number' => $rejected->report_number]);
    }

    /** The preview-truth map for the current decision row (moved to the view data). */
    protected function previewFor(DamageReport $report): array
    {
        $garment = $report->garment;
        $status = $garment?->current_status;

        return [
            DamageReport::DISPOSITION_REPAIR => [
                'label' => __('Repair and return to stock'),
                'movement' => $status === Garment::STATUS_UNDER_INSPECTION
                    ? __('records :type → :to', ['type' => 'inspection_complete', 'to' => __('Available')])
                    : __('BLOCKED — requires Main Branch custody (the garment must be under inspection)'),
                'blocked' => $status !== Garment::STATUS_UNDER_INSPECTION,
                'terminal' => false,
            ],
            DamageReport::DISPOSITION_RETURN_TO_SUPPLIER => [
                'label' => __('Return to supplier'),
                'movement' => __('records :type → :to', ['type' => 'return_to_supplier', 'to' => __('Returned to Supplier')]),
                'blocked' => ! in_array($status, [Garment::STATUS_DAMAGED, Garment::STATUS_UNDER_INSPECTION], true),
                'terminal' => false,
            ],
            DamageReport::DISPOSITION_CLEARANCE => [
                'label' => __('Move to clearance'),
                'movement' => __('records :type → :to (+ clearance pricing)', ['type' => 'clearance_mark', 'to' => __('Clearance')]),
                'blocked' => ! in_array($status, [Garment::STATUS_DAMAGED, Garment::STATUS_UNDER_INSPECTION], true),
                'terminal' => false,
            ],
            DamageReport::DISPOSITION_KEEP_DAMAGED => [
                'label' => __('Keep in damaged stock'),
                'movement' => __('no movement — the garment stays damaged in the holding area; the report row becomes final'),
                'blocked' => false,
                'terminal' => false,
            ],
            DamageReport::DISPOSITION_DISPOSE => [
                'label' => __('Dispose / write-off'),
                'movement' => __('records :type → :to — TERMINAL: the garment can never re-enter stock or any workflow', ['type' => 'disposal', 'to' => __('Disposed')]),
                'blocked' => ! in_array($status, [Garment::STATUS_DAMAGED, Garment::STATUS_UNDER_INSPECTION], true),
                'terminal' => true,
            ],
        ];
    }

    public function render()
    {
        abort_unless(auth()->user()?->can('damage.disposition'), 403);

        $query = DamageReport::query()
            ->with([
                'garment:id,barcode,fiscal_year_serial,current_status,is_clearance,product_id,product_size_id',
                'garment.product:id,code,name',
                'garment.productSize:id,size_label',
                'garment.currentBranch:id,name,code',
                'branch:id,name,code',
                'verifier:id,username,full_name',
                'dispositionBy:id,username,full_name',
            ])
            ->where(function ($q) {
                $q->where(function ($eligible) {
                    $eligible->whereIn('status', [DamageReport::STATUS_VERIFIED, DamageReport::STATUS_INSPECTED])
                        ->whereIn('disposition', [DamageReport::DISPOSITION_PENDING, DamageReport::DISPOSITION_SEND_TO_MAIN]);
                })->orWhere('disposition', DamageReport::DISPOSITION_RETURN_TO_SUPPLIER)
                    ->orWhere('disposition', DamageReport::DISPOSITION_REJECTED_BY_SUPPLIER);
            })
            ->orderBy('id');

        // The eligible decision queue is small by construction (decisions
        // happen promptly; the queue drains) — bounded fetch, no pagination.
        $reports = $query->get()->filter(fn ($report) => $this->isActionable($report))->values();

        // The preview-truth map for whichever row's decision modal is open
        // (the preselected deep-link OR the clicked row).
        $modalReportId = $this->decisionReportId ?? $this->preselect;
        $modalReport = $modalReportId ? $reports->firstWhere('id', $modalReportId) : null;

        return view('livewire.damage.console', [
            'reports' => $reports,
            'modalReport' => $modalReport,
            'previews' => $modalReport ? $this->previewFor($modalReport) : [],
        ])->layout('layouts.app');
    }
}
