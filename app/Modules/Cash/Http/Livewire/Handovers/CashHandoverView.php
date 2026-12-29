<?php

namespace App\Modules\Cash\Http\Livewire\Handovers;

use App\Modules\Cash\Exceptions\CashHandoverException;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Cash\Services\CashHandoverService;
use Livewire\Component;

/**
 * CashHandoverView — the handover document + the supervisor's receive/count
 * form (WF-13 steps 2-4, Session 6.7). ZERO business logic: the component
 * shows the honest record (both amounts, both confirmations, the GENERATED
 * discrepancy, the resolution panel once 6.4 resolved it) and hands the
 * counted amount + note to CashHandoverService::receive().
 *
 * The outcome copy is the service's rule in plain words: a MATCH confirms
 * the drawer; a MISMATCH moved the COUNTED amount and "the difference stays
 * on the salesperson's account until the Main Branch Admin resolves it"
 * (decision 6 — visible copy, no jargon). Typed refusals render verbatim.
 *
 * Who sees the receive form: the ADDRESSED receiver, while the handover is
 * pending (the service re-validates under the lock regardless). The kit
 * confirm gates the submit (one instance per page, the scope-E pattern).
 */
class CashHandoverView extends Component
{
    public CashHandover $handover;

    public string $countedAmount = '';

    public string $note = '';

    public ?string $errorMessage = null;

    /** @var array<string, mixed>|null the receive outcome (matched/mismatched + residue copy) */
    public ?array $outcome = null;

    public function mount(CashHandover $handover): void
    {
        $this->authorize('view', $handover);

        $this->handover = $handover->load(['fromUser:id,username,full_name', 'toUser:id,username,full_name', 'branch:id,name,code', 'resolver:id,username,full_name']);
    }

    public function receiveHandover()
    {
        $this->authorize('view', $this->handover);
        $this->errorMessage = null;

        try {
            [$updated, $outLeg, $inLeg] = app(CashHandoverService::class)->receive(
                $this->handover->fresh(),
                auth()->user(),
                (float) $this->countedAmount,
                trim($this->note) !== '' ? trim($this->note) : null,
            );
        } catch (CashHandoverException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        $this->handover = $updated->fresh()->load(['fromUser:id,username,full_name', 'toUser:id,username,full_name', 'branch:id,name,code', 'resolver:id,username,full_name']);

        $matched = $updated->status === CashHandover::STATUS_MATCHED;

        $this->outcome = [
            'matched' => $matched,
            'counted' => number_format((float) $updated->supervisor_entered_amount, 2),
            'residue' => number_format(abs((float) $updated->discrepancy_amount), 2),
            'salesperson_balance_after' => number_format((float) $outLeg->balance_after, 2),
            'branch_balance_after' => number_format((float) $inLeg->balance_after, 2),
        ];
    }

    public function render()
    {
        $user = auth()->user();

        return view('livewire.cash.handovers.view', [
            // The count form for the addressed receiver who may count
            // (the policy: the receive token, or any active branch user).
            'canReceive' => $this->handover->status === CashHandover::STATUS_PENDING
                && (int) $this->handover->to_user_id === (int) $user->id
                && $user->can('receive', $this->handover),
        ])->layout('layouts.app');
    }
}
