<?php

namespace App\Modules\Transfers\Http\Livewire\Transfers;

use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Transfers\Models\TransferRequest;
use App\Modules\Transfers\Services\TransferService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * TransferCreate — the cross-branch transfer screen (owner's challan flow,
 * 2026-12-28): size-wise QUANTITIES, not barcode picking.
 *
 * The owner's words: "after searching a product ex: product A it will show
 * size wise stock.. there user will give in the input box size wise qty to
 * transfer ex: Product A -> 35 -> stock 23 -> transfer 10. can not transfer
 * more then stock qty."
 *
 * Flow: pick from + to branch → search a product (the fast JSON feed feeds
 * an Alpine picker, so a 1000-product catalog stays instant) → the product
 * block shows its sizes with live stock → the user types the transfer qty
 * per size (capped at stock in the UI, re-validated hard in the service) →
 * "Create Transfer" → the goods are dispatched the moment it commits, the
 * printable challan opens in a NEW tab (owner request, 2026-12-29 — the
 * screen used to navigate away to it) and this screen resets for the next
 * transfer. The request stays pending receipt until the destination branch
 * confirms.
 *
 * Every qty is re-validated against live stock inside the service's locked
 * transaction — a stale screen or a concurrent sale can never push a
 * transfer past what is physically there (no negative stock, ever).
 */
class TransferCreate extends Component
{
    public int $fromBranchId = 0;

    public int $toBranchId = 0;

    public string $notes = '';

    /** The challan of the transfer just created — kept for the "open again" link. */
    public ?string $challanUrl = null;

    public function mount(): void
    {
        $this->authorize('create', TransferRequest::class);
    }

    /**
     * A different source branch changes what stock the size board shows —
     * anything the user picked for the old branch is stale, so the picker
     * state clears (the Alpine side listens for this event).
     */
    public function updatedFromBranchId(): void
    {
        $this->dispatch('transfer-context-changed');
    }

    /**
     * Submit the size-wise lines → the service picks, reserves and
     * dispatches the pieces; the printable challan opens in a new tab and
     * the screen stays here for the next transfer.
     *
     * @param  array<int, array{product_id: int|string, product_size_id: int|string|null, qty: int|string}>  $lines
     */
    public function submitLines(array $lines, TransferService $transferService)
    {
        $this->authorize('create', TransferRequest::class);

        if ($this->fromBranchId === 0 || $this->toBranchId === 0) {
            throw ValidationException::withMessages([
                'branches' => __('Select both a source and a destination branch.'),
            ]);
        }

        if ($this->fromBranchId === $this->toBranchId) {
            throw ValidationException::withMessages([
                'branches' => __('Source and destination branches must be different.'),
            ]);
        }

        /** @var User $requester */
        $requester = auth()->user();
        $fromBranch = Branch::find($this->fromBranchId);
        $toBranch = Branch::find($this->toBranchId);

        if (! $fromBranch || ! $toBranch) {
            throw ValidationException::withMessages([
                'branches' => __('Invalid branch selection.'),
            ]);
        }

        try {
            $request = $transferService->createSizeTransfer(
                $requester,
                $fromBranch,
                $toBranch,
                $lines,
                $this->notes ?: null,
            );
        } catch (AuthorizationException $e) {
            throw ValidationException::withMessages(['branches' => $e->getMessage()]);
        }

        session()->flash('success', __('Transfer :number created — the challan opened in a new tab. Print it and hand it to the delivery man.', [
            'number' => $request->request_number,
        ]));

        // The challan opens in a NEW tab (owner request, 2026-12-29) and this
        // screen stays put, reset for the next transfer: the picker clears
        // its lines on transfer-context-changed (the same event a source
        // branch change fires), and open-challan is handled by the browser.
        // Pop-up blockers may still refuse the window — the success box then
        // carries the link.
        $this->challanUrl = route('transfers.challan', $request);
        $this->notes = '';
        $this->dispatch('transfer-context-changed');
        $this->dispatch('open-challan', url: $this->challanUrl);
    }

    public function render()
    {
        $this->authorize('create', TransferRequest::class);

        $branches = Branch::active()->orderBy('code')->get();

        return view('livewire.transfers.create', [
            'branches' => $branches,
        ])->layout('layouts.app');
    }
}
