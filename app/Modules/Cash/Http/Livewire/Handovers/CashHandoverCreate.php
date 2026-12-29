<?php

namespace App\Modules\Cash\Http\Livewire\Handovers;

use App\Modules\Cash\Exceptions\CashHandoverException;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Cash\Services\CashHandoverService;
use App\Modules\Cash\Services\CashQueryService;
use App\Modules\Identity\Models\User;
use Livewire\Component;

/**
 * CashHandoverCreate — "New Cash Handover" (WF-13 step 1, Session 6.7).
 * ZERO business logic: the component shows the salesperson's current balance
 * (CashQueryService), collects the amount / the addressed receiver / a note,
 * and hands them to CashHandoverService::initiate(). The custody rule, the
 * lazy provisioning and the audit live in the service; every typed refusal
 * (CashHandoverException) renders VERBATIM — the user reads the named rule,
 * never a generic error.
 *
 * The receiver list: every OTHER active user of the cashier's branch — the
 * owner's decision (2026-12-29): the cash is counted in front of any
 * colleague, no designation needed (the list used to hold only the users
 * with the receive token, which at a branch without a supervisor account
 * came out EMPTY). The service re-validates the same-branch and
 * not-the-initiator rules under the lock regardless.
 *
 * The submit rides the kit confirm (x-ui.confirm, the scope-E pattern): one
 * modal instance per page, the affirmative listener invokes the same action.
 */
class CashHandoverCreate extends Component
{
    public string $amount = '';

    public string $receivingSupervisorId = '';

    public string $notes = '';

    public ?string $errorMessage = null;

    /** @var array<int, array{id: int, name: string}> */
    public array $receivers = [];

    public float $balance = 0.0;

    public function mount(): void
    {
        $this->authorize('initiate', CashHandover::class);

        $user = auth()->user();
        $this->balance = app(CashQueryService::class)->salespersonBalance($user);

        // THE AMOUNT IS FILLED IN (the owner's report, 2026-12-29 — hand-over
        // and closing "seem confusing"): hand everything over is the rule,
        // so the full cash in hand is the default; a seller who keeps change
        // money types the smaller amount and the rest stays on their name —
        // visible on the "Close the day" screen as cash still with them.
        $this->amount = $this->balance > 0 ? number_format($this->balance, 2, '.', '') : '';

        $branchId = (int) $user->assigned_branch_id;

        $this->receivers = User::query()
            ->where('assigned_branch_id', $branchId)
            ->whereKeyNot($user->id)
            ->where('is_active', true)
            ->orderBy('full_name')
            ->get()
            ->map(fn (User $candidate) => ['id' => (int) $candidate->id, 'name' => $candidate->full_name ?? $candidate->username])
            ->values()
            ->all();
    }

    public function initiateHandover()
    {
        $this->authorize('initiate', CashHandover::class);
        $this->errorMessage = null;

        $user = auth()->user();
        $receiver = User::find((int) $this->receivingSupervisorId);

        if ($receiver === null) {
            $this->addError('receivingSupervisorId', __('Choose who will count the cash.'));

            return;
        }

        try {
            $handover = app(CashHandoverService::class)->initiate(
                $user,
                $receiver,
                (float) $this->amount,
                trim($this->notes) !== '' ? trim($this->notes) : null,
            );
        } catch (CashHandoverException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        // WHAT HAPPENS NEXT is said in the sentence (no second step to
        // guess): the counter finds it under "Waiting for you to count".
        session()->flash('success', __('Recorded — :amount goes to :receiver. Next: :receiver opens Cash → Hand over, finds it under "Waiting for you to count" and counts it in front of you. It reaches the branch drawer the moment they confirm.', [
            'amount' => number_format((float) $handover->salesperson_entered_amount, 2),
            'receiver' => $handover->toUser?->full_name ?? $handover->toUser?->username,
        ]));

        return redirect()->route('cash.handovers.show', $handover);
    }

    public function render()
    {
        return view('livewire.cash.handovers.create')->layout('layouts.app');
    }
}
