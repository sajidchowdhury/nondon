<?php

namespace App\Modules\DamagedStock\Http\Livewire;

use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\DamagedStock\Services\DamageService;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Services\GarmentIdentityService;
use App\Modules\Returns\Models\SalesReturn;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * DamageReportCreate — WF-12 step 1 from the floor (Session 5.8, docs/19
 * §Session 5.8 deliverable 1).
 *
 * The 1.9/3.3 scan pattern: one input that detects the fiscal-year serial
 * format (YY-NNNNN) and otherwise treats the input as a barcode
 * (GarmentIdentityService — the single identity resolution path).
 *
 * THE LIVE STATE GUARD: after the lookup the component shows the garment's
 * COMMITTED state, and a garment that is not damage-reportable (already
 * damaged, sold, reserved, in transit, under inspection, missing, frozen,
 * disposed, returned to supplier) is rejected with the NAMED message BEFORE
 * any submit is possible — the service re-enforces the same rule under the
 * row lock (DamageService::REPORTABLE_STATUSES / ADR-020's TOCTOU split:
 * the pre-lock check is a UX optimization, the authoritative check happens
 * after the lock).
 *
 * THE RETURN HAND-OFF (docs/19 §Session 5.8 deliverable 1): a garment whose
 * damage came through WF-10's defective composition carries a damage report
 * whose description is the deterministic "Auto-created from return
 * RET-...: reason" — the widget surfaces the originating return as a
 * DEEP-LINK so the floor sees the paperwork behind the damage.
 *
 * purchase_cost and supplier data are structurally absent (the
 * DamagedStock module never reads them).
 */
class DamageReportCreate extends Component
{
    public string $scanInput = '';

    public ?array $garment = null;

    public string $scanError = '';

    public string $description = '';

    public string $evidencePath = '';

    public array $reportErrors = [];

    /** The originating return of an auto-created report (deep-link target). */
    public ?array $originatingReturn = null;

    public function mount(): void
    {
        $this->authorize('report', DamageReport::class);
    }

    /**
     * Scan a barcode or fiscal-year serial and resolve the garment state
     * BEFORE any submit (the live state guard).
     */
    public function findGarment(GarmentIdentityService $identityService): void
    {
        $code = trim($this->scanInput);
        $this->scanError = '';
        $this->garment = null;
        $this->originatingReturn = null;
        $this->reportErrors = [];

        if ($code === '') {
            $this->scanError = __('Scan or type a barcode / serial.');

            return;
        }

        // Serial format: YY-NNNNN (two digits, dash, five digits) — the
        // POS scan convention (Session 1.9/3.3).
        $isSerial = (bool) preg_match('/^\d{2}-\d{5}$/', $code);
        $found = $isSerial
            ? $identityService->lookupBySerial($code)
            : $identityService->lookupByBarcode($code);

        if (! $found) {
            $this->scanError = $isSerial
                ? __('No garment found with serial :code.', ['code' => $code])
                : __('No garment found with barcode :code.', ['code' => $code]);
            $this->scanInput = '';

            return;
        }

        $found->load(['product:id,code,name', 'productSize:id,size_label', 'currentBranch:id,name,code']);

        // THE LIVE STATE GUARD — the named pre-submit rejection. The
        // service re-enforces under the row lock; this is the UX layer of
        // the TOCTOU split (ADR-020): the floor sees the state reality
        // before the submit is offered at all.
        if (! in_array($found->current_status, DamageService::REPORTABLE_STATUSES, true)) {
            $this->scanError = __('Garment :barcode cannot be reported damaged while in status :status (damage reports start from available or clearance stock).', [
                'barcode' => $found->barcode,
                'status' => $found->current_status,
            ]);
            $this->scanInput = '';

            return;
        }

        $this->garment = [
            'id' => $found->id,
            'barcode' => $found->barcode,
            'serial' => $found->fiscal_year_serial,
            'product' => $found->product?->name,
            'size' => $found->productSize?->size_label,
            'status' => $found->current_status,
            'branch' => $found->currentBranch?->name,
            'is_clearance' => (bool) $found->is_clearance,
        ];

        // The return hand-off: an auto-created report on THIS garment
        // (the 5.4 composition's deterministic description) links the
        // originating return. The number is parsed from the description —
        // the report row IS the record (docs/20 §4.4 crux D).
        $autoReport = DamageReport::query()
            ->where('garment_id', $found->id)
            ->where('damage_description', 'like', '%from return %:%')
            ->orderByDesc('id')
            ->first();

        if ($autoReport && preg_match('/from return ([A-Z0-9\-]+):/', $autoReport->damage_description, $m)) {
            $return = SalesReturn::where('return_number', $m[1])->first();
            $this->originatingReturn = $return
                ? ['number' => $return->return_number, 'id' => $return->id]
                : ['number' => $m[1], 'id' => null];
        }

        $this->scanInput = '';
        $this->description = '';
        $this->evidencePath = '';
    }

    /** WF-12 step 1 — the report (the immediate sale block is the service's). */
    public function submit(DamageService $service): void
    {
        $this->reportErrors = [];

        if (! $this->garment) {
            $this->scanError = __('Scan or type a barcode / serial.');

            return;
        }

        $garment = Garment::find($this->garment['id']);

        if (! $garment) {
            $barcode = $this->garment['barcode'];
            $this->garment = null;
            $this->scanError = __('No garment found with barcode :code.', ['code' => $barcode]);

            return;
        }

        try {
            $report = $service->reportDamage(
                $garment,
                auth()->user(),
                $this->description,
                trim($this->evidencePath) !== '' ? trim($this->evidencePath) : null,
            );
        } catch (AuthorizationException $e) {
            $this->reportErrors = ['authorization' => $e->getMessage()];

            return;
        } catch (ValidationException $e) {
            // The named rejections surface verbatim (status named, fiscal
            // year named, description named) — the 5.5/5.7 convention.
            $this->reportErrors = $e->errors();

            return;
        }

        session()->flash('success', __('Damage report :number recorded — the garment is blocked from sale immediately.', [
            'number' => $report->report_number,
        ]));

        $this->redirect(route('damage-reports.show', ['reportId' => $report->id]), navigate: true);
    }

    public function render()
    {
        $this->authorize('report', DamageReport::class);

        return view('livewire.damage.create')
            ->layout('layouts.app');
    }
}
