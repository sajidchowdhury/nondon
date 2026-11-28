<?php

namespace App\Modules\Inventory\Http\Livewire\Stock;

use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Services\StockQueryService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Transfers\Models\TransferRequest;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * ReservationBoard — per-branch view of reserved garments (enhanced in Session 3.9).
 *
 * Now shows the reservation source per garment:
 *   - reservation_reference_type = transfer_request → the transfer request number
 *     plus the requesting branch (from_branch) and destination (to_branch).
 *   - reservation_reference_type = online_order → the order number (forward-compatible;
 *     online orders arrive in Phase 4).
 * Also adds a reservation-source filter.
 *
 * Reservations are released manually — no automatic expiry (ADR-008).
 */
#[Title('Reservation Board')]
class ReservationBoard extends Component
{
    /** Reservation source filter: all|transfer_request|online_order. */
    public string $referenceFilter = 'all';

    public function updatedReferenceFilter(): void
    {
        // Re-render happens automatically; hook kept for future paging.
    }

    public function render(StockQueryService $stockQueryService)
    {
        $this->authorize('viewAny', Garment::class);

        $reservations = $stockQueryService->getReservationCounts();

        // Get the actual reserved garments per branch, with the current-stock
        // projection row that carries the reservation reference.
        $reservedGarments = Garment::with(['product', 'productSize', 'currentBranch', 'currentStock'])
            ->reserved()
            ->when($this->referenceFilter !== 'all', function ($query) {
                $query->whereHas('currentStock', function ($cs) {
                    $cs->where('reservation_reference_type', $this->referenceFilter);
                });
            })
            ->orderBy('current_branch_id')
            ->orderBy('fiscal_year_serial')
            ->get()
            ->groupBy('current_branch_id');

        // Bulk-resolve transfer-request references (no N+1): one query for
        // all referenced requests, with their from/to branches.
        $transferIds = $reservedGarments
            ->flatten()
            ->filter(fn ($g) => $g->currentStock?->reservation_reference_type === 'transfer_request')
            ->pluck('currentStock.reservation_reference_id')
            ->unique()
            ->values();

        $transferRequests = $transferIds->isNotEmpty()
            ? TransferRequest::with(['fromBranch:id,code,name', 'toBranch:id,code,name'])
                ->whereIn('id', $transferIds)
                ->get()
                ->keyBy('id')
            : collect();

        return view('livewire.inventory.stock.reservation-board', [
            'reservations' => $reservations,
            'reservedGarments' => $reservedGarments,
            'transferRequests' => $transferRequests,
            // Session 3.12.10: resolve the branch headers in ONE query (the
            // garment rows are already eager-loaded with currentBranch, but
            // the grouped view needs them by group key — batched here, not
            // with a per-branch Branch::find inside the Blade loop).
            'branches' => Branch::query()
                ->whereIn('id', $reservedGarments->keys())
                ->get(['id', 'code', 'name'])
                ->keyBy('id'),
        ])->layout('layouts.app');
    }
}
