<?php

namespace App\Modules\StockCount\Http\Livewire;

use App\Modules\Identity\Models\User;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Services\StockAdjustmentService;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * StockApprovalQueue — the Main Branch Admin's approval console (Session
 * 7.8 deliverables 4+5; zero business logic). Two queues:
 *
 *  - the SUBMITTED counts (WF-17 step 6 — each row links the count's review
 *    surface where every line is decided and the count is finalized);
 *  - the PENDING out-of-count reports (WF-20 recovery + WF-21 misplaced —
 *    decided here inline through the ONE shared decision path,
 *    StockAdjustmentService::decidePending(); the reject reason is
 *    mandatory, the service re-validates under the lock regardless).
 *
 * The decided rows stay visible (the pending/rejected states shown
 * honestly — a decided row is immutable, decision 5).
 */
class StockApprovalQueue extends Component
{
    use WithPagination;

    public string $statusFilter = '';

    /** @var array<int, string> the reject note per pending report id */
    public array $notes = [];

    public ?string $errorMessage = null;

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function render()
    {
        $this->authorize('approve', StockCount::class);

        $submittedCounts = StockCount::with(['branch', 'initiatedBy', 'verifiedBy'])
            ->where('status', StockCount::STATUS_SUBMITTED)
            ->orderBy('submitted_at')
            ->orderBy('id')
            ->get();

        $pendingReports = StockAdjustment::with(['garment.product', 'garment.productSize', 'fromBranch', 'toBranch', 'submittedBy', 'missingMovement'])
            ->whereNull('stock_count_id')
            ->where('status', StockAdjustment::STATUS_PENDING)
            ->orderBy('submitted_at')
            ->orderBy('id')
            ->get();

        $decidedReports = StockAdjustment::with(['garment.product', 'fromBranch', 'toBranch', 'approvedBy', 'rejectedBy'])
            ->whereNull('stock_count_id')
            ->whereIn('status', [StockAdjustment::STATUS_APPROVED, StockAdjustment::STATUS_REJECTED])
            ->when($this->statusFilter !== '', fn ($q) => $q->where('status', $this->statusFilter))
            ->orderByDesc('id')
            ->paginate(10);

        return view('livewire.stock-count.approvals', [
            'submittedCounts' => $submittedCounts,
            'pendingReports' => $pendingReports,
            'decidedReports' => $decidedReports,
        ])->layout('layouts.app');
    }

    /**
     * Approve/reject one pending out-of-count report (recovery or
     * misplaced) — the shared decidePending path; the refusal renders
     * verbatim (already decided, registry refusal under the lock).
     */
    public function decideReport(int $reportId, string $decision, StockAdjustmentService $service)
    {
        $this->authorize('approve', StockCount::class);
        $this->errorMessage = null;

        /** @var User $user */
        $user = auth()->user();
        $report = StockAdjustment::find($reportId);

        if ($report === null) {
            $this->errorMessage = __('That report no longer exists.');

            return;
        }

        $note = trim((string) ($this->notes[$reportId] ?? ''));

        try {
            $row = $service->decidePending($report, $user, $decision, $note !== '' ? $note : null);
        } catch (StockCountException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            $this->errorMessage = implode(' ', collect($e->errors())->flatten()->filter()->all());

            return;
        }

        session()->flash('success', $row->status === StockAdjustment::STATUS_APPROVED
            ? __('Report :id approved — the governed movement is booked.', ['id' => $row->id])
            : __('Report :id rejected — the garment keeps its recorded state.', ['id' => $row->id]));

        $this->notes[$reportId] = '';
    }
}
