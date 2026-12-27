<?php

namespace App\Modules\StockCount\Http\Livewire;

use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\StockLocation;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Services\StockCountService;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * StockCountSheet — the count workspace (Session 7.8 deliverable 2; the
 * 6.7/6.8 kit conventions — zero business logic). The scan box feeds
 * StockCountService::recordFinding() (barcode / id / serial resolution is
 * the service's), the lines table shows expected vs physical with the live
 * discrepancy badge, the progress counts found / expected, and the complete
 * action hands the sheet to the review+submit surface. The initiator's (or
 * the admin's) cancel renders the service's refusal verbatim.
 */
class StockCountSheet extends Component
{
    public StockCount $count;

    public string $scanInput = '';

    public int $scanLocationId = 0;

    public ?string $errorMessage = null;

    public ?string $cancelReason = '';

    public bool $showCancel = false;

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

        $count = $this->count->fresh(['branch', 'initiatedBy', 'countedBy', 'lines.garment.product', 'lines.garment.productSize', 'lines.expectedLocation', 'lines.physicalLocation']);

        $found = $count->lines->where('was_found', true)->count();
        $discrepant = $count->lines->filter(fn ($line) => $line->isDiscrepant())->count();
        $missingLines = $count->lines->filter(fn ($line) => $line->discrepancy_type === 'missing');

        $locations = $count->branch_id
            ? StockLocation::where('branch_id', $count->branch_id)->orderBy('name')->get()
            : collect();

        return view('livewire.stock-count.sheet', [
            'sheet' => $count,
            'locations' => $locations,
            'foundCount' => $found,
            'expectedCount' => (int) $count->expected_count,
            'discrepantCount' => $discrepant,
            'missingLines' => $missingLines,
            'canCount' => $user->can('stock_count.count') && $count->status === StockCount::STATUS_IN_PROGRESS,
            'canComplete' => $user->can('stock_count.count') && $count->status === StockCount::STATUS_IN_PROGRESS,
            'canCancel' => $count->status !== StockCount::STATUS_SUBMITTED
                && $count->status !== StockCount::STATUS_APPROVED
                && $count->status !== StockCount::STATUS_REJECTED
                && ((int) $count->initiated_by === (int) $user->id || $user->can('inventory.adjust.approve')),
            'canSubmit' => $user->can('stock_count.submit') && $count->status === StockCount::STATUS_COUNTED,
            'isReviewer' => $user->can('inventory.adjust.approve'),
        ])->layout('layouts.app');
    }

    /**
     * One scan → recordFinding; the last scan's outcome renders as the
     * immediate feedback (the < 200 ms budget is the 7.9 docs/06 probe on
     * the lookup itself — here the roundtrip clears the box for the next
     * garment and shows the line's live discrepancy badge).
     */
    public function scan(StockCountService $service): void
    {
        $this->authorize('count', $this->count);
        $this->errorMessage = null;

        $input = trim($this->scanInput);

        if ($input === '') {
            return;
        }

        try {
            $line = $service->recordFinding(
                $this->count,
                $input,
                auth()->user(),
                $this->scanLocationId > 0 ? $this->scanLocationId : null,
            );
        } catch (StockCountException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        $this->count = $this->count->fresh();
        $this->scanInput = '';
    }

    public function complete(StockCountService $service)
    {
        $this->authorize('count', $this->count);
        $this->errorMessage = null;

        try {
            $count = $service->complete($this->count, auth()->user());
        } catch (StockCountException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        session()->flash('success', __('Count :number completed — :discrepancies discrepant line(s) need a reason before submission.', [
            'number' => $count->count_number,
            'discrepancies' => (int) $count->discrepancy_count,
        ]));

        return $this->redirect(route('stock-counts.review', $count), navigate: true);
    }

    public function openCancel(): void
    {
        $this->showCancel = true;
    }

    public function confirmCancel(StockCountService $service)
    {
        $this->authorize('view', $this->count);
        $this->errorMessage = null;

        try {
            $count = $service->cancel($this->count, auth()->user(), trim((string) $this->cancelReason));
        } catch (StockCountException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            $this->errorMessage = implode(' ', collect($e->errors())->flatten()->filter()->all());

            return;
        }

        $this->showCancel = false;
        $this->cancelReason = '';

        session()->flash('success', __('Count :number cancelled — any freeze it held is released.', ['number' => $count->count_number]));

        return $this->redirect(route('stock-counts.index'), navigate: true);
    }
}
