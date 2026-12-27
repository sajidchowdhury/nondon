<?php

namespace App\Modules\StockCount\Http\Livewire;

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Support\FrozenGarmentRefusal;
use App\Modules\Organization\Models\Branch;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Services\GarmentRecoveryService;
use App\Modules\StockCount\Services\MisplacedGarmentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * GarmentStockActions — the garment lookup/view hooks (Session 7.8
 * deliverable 5; a CHILD component embedded by the garment view + lookup
 * surfaces; zero business logic).
 *
 * A `missing` garment shows the supervisor's recovery-report form (the
 * explanation is mandatory, the evidence optional, the found branch named —
 * the verifier stands where the garment was found). A sellable garment
 * recorded at ANOTHER branch shows the misplaced-report form for any staff
 * member, under the motto copy: a valid barcode proves identity, not
 * authority — the finding branch never claims the garment. The pending and
 * rejected report states render on the garment; the admin decides them on
 * the approval queue, never here.
 */
class GarmentStockActions extends Component
{
    use WithFileUploads;

    public Garment $garment;

    public string $explanation = '';

    public $recoveryEvidence = null;

    public int $foundBranchId = 0;

    public string $misplacedNote = '';

    public $misplacedEvidence = null;

    public ?string $errorMessage = null;

    public function mount(Garment $garment): void
    {
        $this->garment = $garment;
        $this->foundBranchId = (int) (auth()->user()?->assigned_branch_id ?? 0);
    }

    public function render()
    {
        /** @var User $user */
        $user = auth()->user();

        $this->garment->loadMissing(['currentBranch', 'product', 'productSize']);

        $pendingReport = StockAdjustment::with(['fromBranch', 'toBranch', 'submittedBy'])
            ->where('garment_id', $this->garment->id)
            ->whereNull('stock_count_id')
            ->where('status', StockAdjustment::STATUS_PENDING)
            ->first();

        $rejectedReports = StockAdjustment::with(['fromBranch', 'toBranch', 'rejectedBy'])
            ->where('garment_id', $this->garment->id)
            ->whereNull('stock_count_id')
            ->where('status', StockAdjustment::STATUS_REJECTED)
            ->orderByDesc('id')
            ->limit(3)
            ->get();

        $recordedBranchId = (int) $this->garment->current_branch_id;
        $myBranchId = (int) ($user->assigned_branch_id ?? 0);
        $isAdmin = $user->hasRole('main_branch_admin');

        // The misplaced report fires for a sellable garment found at a branch
        // other than its recorded one — the viewer STANDS somewhere else. The
        // admin is branchless: they name the found branch on the form.
        $isMisplaceable = in_array($this->garment->current_status, [Garment::STATUS_AVAILABLE, Garment::STATUS_CLEARANCE], true)
            && $pendingReport === null
            && ($isAdmin || ($myBranchId > 0 && $recordedBranchId !== $myBranchId))
            && $user->can('garment.missing.report');

        // The recovery report applies to a missing garment; the supervisor+
        // holds the token (a salesperson sees the banner and the queue
        // pointer, not the form).
        $canRecover = $this->garment->current_status === Garment::STATUS_MISSING
            && $pendingReport === null
            && $user->can('garment.recovery.submit');

        $branches = $isAdmin ? Branch::active()->orderBy('code')->get() : collect();

        return view('livewire.stock-count.garment-actions', [
            'viewer' => $user,
            'pendingReport' => $pendingReport,
            'rejectedReports' => $rejectedReports,
            'canRecover' => $canRecover,
            'isMisplaceable' => $isMisplaceable,
            'isAdmin' => $isAdmin,
            'branches' => $branches,
            'recordedBranchId' => $recordedBranchId,
            'frozenCopy' => FrozenGarmentRefusal::copy($this->garment, 'stock control actions'),
        ]);
    }

    /**
     * WF-20 step 3a-d — the supervisor's verified recovery report.
     */
    public function reportRecovery(GarmentRecoveryService $service)
    {
        $this->authorize('garment.recovery.submit');
        $this->errorMessage = null;

        /** @var User $user */
        $user = auth()->user();
        $explanation = trim($this->explanation);

        if ($explanation === '') {
            throw ValidationException::withMessages([
                'explanation' => __('The verification explanation is mandatory — the supervisor\'s verification IS the report (WF-20 step 3d).'),
            ]);
        }

        try {
            $report = $service->report(
                $this->garment,
                $user,
                $explanation,
                $this->recoveryEvidence instanceof UploadedFile ? $this->recoveryEvidence : null,
                $this->foundBranchId > 0 ? $this->foundBranchId : null,
            );
        } catch (StockCountException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        $this->explanation = '';
        $this->recoveryEvidence = null;

        // The child rerenders: the filed report's PENDING state is the
        // feedback (the flash rides the next full page load).
        session()->flash('success', __('Recovery report filed for :barcode — pending the Main Branch Admin\'s approval.', ['barcode' => $this->garment->barcode]));
    }

    /**
     * WF-21 step 3a — the misplaced report (any staff; the finding branch
     * never claims the garment).
     */
    public function reportMisplaced(MisplacedGarmentService $service)
    {
        $this->authorize('garment.missing.report');
        $this->errorMessage = null;

        /** @var User $user */
        $user = auth()->user();

        try {
            $report = $service->report(
                $this->garment,
                $user,
                trim($this->misplacedNote) !== '' ? trim($this->misplacedNote) : null,
                $this->misplacedEvidence instanceof UploadedFile ? $this->misplacedEvidence : null,
                $this->foundBranchId > 0 ? $this->foundBranchId : null,
            );
        } catch (StockCountException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        $this->misplacedNote = '';
        $this->misplacedEvidence = null;

        // The child rerenders: the filed report's PENDING state (the garment
        // is now missing at its recorded branch) is the feedback.
        session()->flash('success', __('Misplaced report filed — the garment is reported missing at its recorded branch; the admin relocates it only by approval.'));
    }
}
