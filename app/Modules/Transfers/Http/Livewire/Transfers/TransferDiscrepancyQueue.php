<?php

namespace App\Modules\Transfers\Http\Livewire\Transfers;

use App\Modules\Identity\Models\User;
use App\Modules\Transfers\Models\TransferDiscrepancy;
use App\Modules\Transfers\Services\TransferDiscrepancyService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * TransferDiscrepancyQueue — the WF-21 disposition queue (Session 7.8
 * deliverable 6; the Transfers module's own conventions — ValidationException
 * with named keys renders INLINE under the row's action, the policy refusal
 * is the AuthorizationException). The open/investigating rows carry the
 * investigate (receiving-branch supervisor+) and resolve (the admin) actions;
 * the original missing/excess garment ids render as garment links — the
 * garments' own states say what happened to them (decision 8 — this queue
 * moves nothing).
 */
class TransferDiscrepancyQueue extends Component
{
    use WithPagination;

    public string $statusFilter = '';

    /** @var array<int, string> the investigation notes per row */
    public array $investigateNotes = [];

    /** @var array<int, string> the resolution decision per row */
    public array $resolveDecisions = [];

    /** @var array<int, string> the resolution notes per row */
    public array $resolveNotes = [];

    /** @var array<int, string> the inline error per row (the named keys rendered under the row) */
    public array $rowErrors = [];

    public function updatingStatusFilter(): void
    {
        $this->resetPage();
    }

    public function render()
    {
        $this->authorize('viewAny', TransferDiscrepancy::class);

        /** @var User $user */
        $user = auth()->user();
        $isAdmin = $user->can('inventory.adjust.approve');

        $discrepancies = TransferDiscrepancy::with(['transferRequest.fromBranch', 'transferRequest.toBranch', 'investigatedBy', 'resolvedBy'])
            // Branch-scoped by the RECEIVING branch (the policy's rule — the
            // receiving branch recorded the discrepancy and investigates it
            // there; the admin sees everything).
            ->when(! $isAdmin, function ($query) use ($user) {
                return $query->whereHas('transferRequest', function ($q) use ($user) {
                    $q->where('to_branch_id', $user->assigned_branch_id);
                });
            })
            ->when($this->statusFilter !== '', fn ($q) => $q->where('status', $this->statusFilter))
            ->orderByRaw("CASE status WHEN 'open' THEN 0 WHEN 'investigating' THEN 1 ELSE 2 END")
            ->orderBy('id')
            ->paginate(25);

        return view('livewire.transfers.discrepancies', [
            'discrepancies' => $discrepancies,
            'isAdmin' => $isAdmin,
            'canInvestigate' => $user->can('stock_count.initiate'),
            'canResolve' => $isAdmin,
            'decisions' => TransferDiscrepancy::DECISIONS,
        ])->layout('layouts.app');
    }

    /**
     * WF-21 step 3b — open the investigation (the receiving branch's
     * supervisor+; the notes are the documentation).
     */
    public function investigate(int $discrepancyId, TransferDiscrepancyService $service)
    {
        /** @var User $user */
        $user = auth()->user();
        $discrepancy = TransferDiscrepancy::find($discrepancyId);

        if ($discrepancy === null) {
            return;
        }

        try {
            // The service's OWN AuthorizationException (the named refusal —
            // not the receiving branch's supervisor+) is the inline copy; the
            // component-level viewAny gate in render() held the route.
            $row = $service->investigate($discrepancy, $user, trim((string) ($this->investigateNotes[$discrepancyId] ?? '')));
        } catch (AuthorizationException $e) {
            $this->rowErrors[$discrepancyId] = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            $this->rowErrors[$discrepancyId] = implode(' ', collect($e->errors())->flatten()->filter()->all());

            return;
        }

        unset($this->rowErrors[$discrepancyId]);
        $this->investigateNotes[$discrepancyId] = '';

        session()->flash('success', __('Discrepancy #:id is under investigation — the documentation stays on the row.', ['id' => $row->id]));
    }

    /**
     * WF-21 step 3c — the admin's disposition (once-only; the named
     * decision + the per-garment pointers in the notes).
     */
    public function resolve(int $discrepancyId, TransferDiscrepancyService $service)
    {
        /** @var User $user */
        $user = auth()->user();
        $discrepancy = TransferDiscrepancy::find($discrepancyId);

        if ($discrepancy === null) {
            return;
        }

        try {
            // Same — the service names the disposition authority verbatim.
            $row = $service->resolve(
                $discrepancy,
                $user,
                (string) ($this->resolveDecisions[$discrepancyId] ?? ''),
                trim((string) ($this->resolveNotes[$discrepancyId] ?? '')),
            );
        } catch (AuthorizationException $e) {
            $this->rowErrors[$discrepancyId] = $e->getMessage();

            return;
        } catch (ValidationException $e) {
            $this->rowErrors[$discrepancyId] = implode(' ', collect($e->errors())->flatten()->filter()->all());

            return;
        }

        unset($this->rowErrors[$discrepancyId]);
        $this->resolveDecisions[$discrepancyId] = '';
        $this->resolveNotes[$discrepancyId] = '';

        session()->flash('success', __('Discrepancy #:id resolved as ":decision" — closed history, nothing moved silently.', [
            'id' => $row->id,
            'decision' => $row->resolution_decision,
        ]));
    }
}
