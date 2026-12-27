<?php

namespace App\Modules\StockCount\Http\Livewire;

use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\StockLocation;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Models\StockCountLine;
use App\Modules\StockCount\Services\StockAdjustmentService;
use App\Modules\StockCount\Services\StockCountService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * StockCountReview — the review + submit surface (Session 7.8 deliverable
 * 3) and the admin's per-line decision + finalize panel (deliverable 4);
 * zero business logic — every rule lives in the 7.3/7.4 services.
 *
 * Supervisor (status counted + stock_count.submit): a mandatory reason per
 * discrepant line, optional evidence per line (the 6.5 upload pattern — the
 * private disk via the service), and the missing-count warning ("these
 * garments will be marked missing when you submit"). The submit refusal
 * renders verbatim (undecided lines, unappliable missing lines).
 *
 * Admin (status submitted + inventory.adjust.approve): the per-line decision
 * rides StockAdjustmentService::decide() — the type picker constrained by
 * TYPES_FOR_DISCREPANCY, the targets per type — and the whole-count finalize
 * rides StockCountService::finalize() (approve/reject; the freeze release is
 * the service's; the release status renders honestly).
 */
class StockCountReview extends Component
{
    use WithFileUploads;

    public StockCount $count;

    /** @var array<int, string> reason per discrepant line id */
    public array $reasons = [];

    /** @var array<int, UploadedFile> optional evidence per discrepant line id */
    public array $evidence = [];

    /** @var array<int, string> admin decision per line: approve | reject */
    public array $decisions = [];

    /** @var array<int, string> chosen adjustment type per line */
    public array $types = [];

    /** @var array<int, int|string> to_status per line (status_change) */
    public array $toStatus = [];

    /** @var array<int, int|string> target branch per line (restore / location_change) */
    public array $toBranch = [];

    /** @var array<int, int|string> target location per line */
    public array $toLocation = [];

    /** @var array<int, string> the decision note per line (mandatory on reject) */
    public array $notes = [];

    public string $finalizeDecision = 'approve';

    public string $finalizeNote = '';

    public ?string $errorMessage = null;

    public function mount(StockCount $count): void
    {
        $this->authorize('view', $count);
        $this->count = $count;
    }

    public function render()
    {
        $this->authorize('view', $this->count);

        /** @var User $user */
        $user = auth()->user();
        $isAdmin = $user->can('inventory.adjust.approve');

        $count = $this->count->fresh(['branch', 'initiatedBy', 'approvedBy', 'rejectedBy', 'lines.garment.product', 'lines.garment.productSize', 'lines.expectedBranch', 'lines.expectedLocation', 'lines.physicalLocation']);

        $discrepantLines = $count->lines->filter(fn ($line) => $line->isDiscrepant())->values();
        $missingLines = $count->lines->filter(fn ($line) => $line->discrepancy_type === 'missing')->values();

        $lineAdjustments = $discrepantLines->isNotEmpty()
            ? StockAdjustment::with(['garment', 'toBranch', 'approvedBy'])
                ->whereIn('stock_count_line_id', $discrepantLines->pluck('id'))
                ->get()->keyBy('stock_count_line_id')
            : collect();

        $branches = Branch::active()->orderBy('code')->get();

        $targetBranchIds = collect($this->toBranch)->map(fn ($v) => (int) $v)->filter()->unique();
        $locations = StockLocation::whereIn('branch_id', $targetBranchIds->isEmpty() ? [0] : $targetBranchIds)
            ->orderBy('name')->get()->groupBy('branch_id');

        return view('livewire.stock-count.review', [
            'sheet' => $count,
            'discrepantLines' => $discrepantLines,
            'missingLines' => $missingLines,
            'lineAdjustments' => $lineAdjustments,
            'branches' => $branches,
            'locationsByBranch' => $locations,
            'isAdmin' => $isAdmin,
            'canSubmit' => $user->can('stock_count.submit') && $count->status === StockCount::STATUS_COUNTED,
            'canDecide' => $isAdmin && $count->status === StockCount::STATUS_SUBMITTED,
            'typesForDiscrepancy' => StockAdjustmentService::TYPES_FOR_DISCREPANCY,
            'statusChangeTargets' => StockAdjustmentService::STATUS_CHANGE_TARGETS,
            'verifiedBy' => $count->verified_by !== null ? DB::table('users')->find($count->verified_by) : null,
        ])->layout('layouts.app');
    }

    /**
     * The supervisor's submission: reasons (+ optional evidence) keyed by
     * line id — the service's refusal renders verbatim.
     */
    public function submit(StockCountService $service)
    {
        $this->authorize('submit', $this->count);
        $this->errorMessage = null;

        $reasons = [];
        foreach ($this->reasons as $lineId => $reason) {
            $trimmed = trim((string) $reason);
            if ($trimmed !== '') {
                $reasons[(int) $lineId] = $trimmed;
            }
        }

        $evidence = [];
        foreach ($this->evidence as $lineId => $file) {
            if ($file instanceof UploadedFile) {
                $evidence[(int) $lineId] = $file;
            }
        }

        try {
            $count = $service->submit($this->count, auth()->user(), $reasons, $evidence);
        } catch (StockCountException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        session()->flash('success', __('Count :number submitted — the Main Branch Admin reviews every line before anything moves.', ['number' => $count->count_number]));

        return $this->redirect(route('stock-counts.review', $count), navigate: true);
    }

    /**
     * The admin's per-line decision (WF-19) — one line, once.
     */
    public function decideLine(int $lineId, StockAdjustmentService $service)
    {
        $this->authorize('approve', StockCount::class);
        $this->errorMessage = null;

        /** @var User $user */
        $user = auth()->user();
        $line = StockCountLine::find($lineId);

        if ($line === null || (int) $line->stock_count_id !== (int) $this->count->id) {
            $this->errorMessage = __('That line does not belong to this count.');

            return;
        }

        $decision = $this->decisions[$lineId] ?? 'approve';
        $type = $this->types[$lineId] ?? null;
        $note = trim((string) ($this->notes[$lineId] ?? ''));

        $fields = [];
        if ($decision === 'approve') {
            $toLocation = (int) ($this->toLocation[$lineId] ?? 0);

            $fields = match ($type) {
                StockAdjustment::TYPE_WRITE_OFF => ['adjustment_type' => StockAdjustment::TYPE_WRITE_OFF],
                StockAdjustment::TYPE_RESTORE => array_filter([
                    'adjustment_type' => StockAdjustment::TYPE_RESTORE,
                    'to_branch_id' => (int) ($this->toBranch[$lineId] ?? 0) ?: null,
                    'to_location_id' => $toLocation > 0 ? $toLocation : null,
                ]),
                StockAdjustment::TYPE_STATUS_CHANGE => array_filter([
                    'to_status' => trim((string) ($this->toStatus[$lineId] ?? '')) ?: null,
                ]),
                StockAdjustment::TYPE_LOCATION_CHANGE => array_filter([
                    'adjustment_type' => StockAdjustment::TYPE_LOCATION_CHANGE,
                    'to_branch_id' => (int) ($this->toBranch[$lineId] ?? 0) ?: null,
                    'to_location_id' => $toLocation > 0 ? $toLocation : null,
                ]),
                default => [],
            };
        }

        try {
            $service->decide($line, $user, $decision, $fields, $note !== '' ? $note : null);
        } catch (StockCountException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            $this->errorMessage = implode(' ', collect($e->errors())->flatten()->filter()->all());

            return;
        }

        session()->flash('success', __('Line decided — the adjustment is :decision.', ['decision' => $decision]));

        $this->count = $this->count->fresh();
    }

    /**
     * The whole-count finalize (approve/reject) — the freeze release rides
     * the service on BOTH decisions.
     */
    public function finalize(StockCountService $service)
    {
        $this->authorize('approve', StockCount::class);
        $this->errorMessage = null;

        /** @var User $user */
        $user = auth()->user();
        $note = trim($this->finalizeNote);

        try {
            $count = $service->finalize($this->count, $user, $this->finalizeDecision, $note !== '' ? $note : null);
        } catch (StockCountException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        session()->flash('success', $count->status === StockCount::STATUS_APPROVED
            ? __('Count :number approved — the adjustments are booked and the freeze is released.', ['number' => $count->count_number])
            : __('Count :number rejected — the freeze is released and nothing was adjusted.', ['number' => $count->count_number]));

        return $this->redirect(route('stock-counts.review', $count), navigate: true);
    }
}
