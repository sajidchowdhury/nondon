<?php

namespace App\Modules\Cash\Http\Livewire\Closings;

use App\Modules\Cash\Exceptions\CashClosingException;
use App\Modules\Cash\Models\CashClosing;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Cash\Services\CashClosingService;
use App\Modules\Cash\Services\CashQueryService;
use App\Modules\Organization\Models\Branch;
use Livewire\Component;

/**
 * CashClosingCreate — the daily closing screen (WF-14, Session 6.7). ZERO
 * business logic: the component shows the ledger-derived expected-cash
 * BREAKDOWN from CashClosingService::computeExpected() (a pure read — each
 * term a line: opening + handover_in − refunds − expenses; the day window
 * named in application time; the salesperson residue as an INFORMATIONAL
 * line, never part of expected), collects the counted amount, and hands the
 * submit to CashClosingService::submit() — which re-computes the expected
 * UNDER the account lock (the preview is a preview; the stored number is the
 * service's). The double-submit guard and every validation render VERBATIM
 * from the typed exception. Closings are immutable after submit — the screen
 * says so.
 *
 * Branch: a supervisor closes their own branch; the admin may close any
 * branch (a select) — the service re-validates the same-branch rule.
 *
 * THE TWO STEPS ARE ON ONE SCREEN (the owner's report, 2026-12-29: "cash
 * handover and daily closing seem confusing, which one user need to do
 * first? after handover the money why will he put different amount during
 * closing … then data will be mismatch"). A day's cash closes in two
 * moves, each typed ONCE: (1) everyone hands over their cash, (2) the
 * drawer is counted. So the screen SHOWS step 1 — who still holds cash
 * (CashQueryService::cashHolders) and what is waiting for this user's
 * count — above the one number the drawer should hold, and says in plain
 * words that cash still in a staff box is not part of the count. The
 * expected figure itself is unchanged: the ledger-derived rule (decision
 * 5) stays the truth; only the way it is explained changed.
 */
class CashClosingCreate extends Component
{
    public string $branchId = '';

    public string $closingDate = '';

    public string $countedCash = '';

    public string $notes = '';

    public ?string $errorMessage = null;

    public bool $isAdmin = false;

    public function mount(): void
    {
        $this->authorize('submit', CashClosing::class);

        $user = auth()->user();
        $this->isAdmin = $user->hasRole('main_branch_admin');
        $this->branchId = (string) $user->assigned_branch_id;
        $this->closingDate = now()->toDateString();

        $this->refreshBreakdown();
    }

    public function updatedBranchId(): void
    {
        $this->refreshBreakdown();
    }

    public function updatedClosingDate(): void
    {
        $this->refreshBreakdown();
    }

    /**
     * Re-read the breakdown when the branch or day changes (a pure read).
     * The breakdown itself is computed in render() — it carries Carbon
     * objects and models that never belong in Livewire's public state; only
     * the named refusal is kept as public state.
     */
    public function refreshBreakdown(): void
    {
        $this->errorMessage = null;

        if ($this->closingDate !== '') {
            $this->breakdownFor(Branch::find((int) $this->branchId));
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function breakdownFor(?Branch $branch): ?array
    {
        if ($branch === null || $this->closingDate === '') {
            return null;
        }

        try {
            return app(CashClosingService::class)->computeExpected($branch, $this->closingDate);
        } catch (CashClosingException $e) {
            $this->errorMessage ??= $e->getMessage();

            return null;
        }
    }

    public function submitClosing()
    {
        $this->authorize('submit', CashClosing::class);
        $this->errorMessage = null;

        $branch = Branch::find((int) $this->branchId);

        if ($branch === null) {
            $this->addError('branchId', __('Choose the branch being closed.'));

            return;
        }

        try {
            $closing = app(CashClosingService::class)->submit(
                $branch,
                auth()->user(),
                $this->closingDate,
                (float) $this->countedCash,
                trim($this->notes) !== '' ? trim($this->notes) : null,
            );
        } catch (CashClosingException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        session()->flash('success', __('Day closed — the drawer should hold :expected; you counted :counted (difference :difference).', [
            'date' => $closing->closing_date->format('Y-m-d'),
            'expected' => number_format((float) $closing->expected_closing_cash, 2),
            'counted' => number_format((float) $closing->counted_cash, 2),
            'difference' => number_format((float) $closing->discrepancy, 2),
        ]));

        return redirect()->route('cash.closings.show', $closing);
    }

    public function render()
    {
        $branch = Branch::find((int) $this->branchId);
        $breakdown = $this->breakdownFor($branch);
        $user = auth()->user();
        $isToday = $this->closingDate === now()->toDateString();

        // STEP 1's facts — only meaningful for TODAY (a past day is closed
        // from the drawer's own money movements).
        $holders = [];
        $myCash = 0.0;
        $pendingForMe = 0;

        if ($branch !== null && $isToday && ! $branch->is_online_channel) {
            $queries = app(CashQueryService::class);

            $holders = $queries->cashHolders($branch);
            $myCash = $queries->salespersonBalance($user);

            $pendingForMe = (int) $user->assigned_branch_id === (int) $branch->id
                ? CashHandover::query()
                    ->where('status', CashHandover::STATUS_PENDING)
                    ->where('to_user_id', $user->id)
                    ->where('branch_id', $branch->id)
                    ->count()
                : 0;
        }

        return view('livewire.cash.closings.create', [
            'branches' => $this->isAdmin ? Branch::query()->orderBy('name')->get(['id', 'name', 'code']) : collect(),
            'breakdown' => $breakdown,
            'closingBranch' => $branch,
            'isToday' => $isToday,
            'holders' => $holders,
            'myCash' => $myCash,
            'pendingForMe' => $pendingForMe,
            'canInitiate' => $user->can('cash.handover.initiate'),
            'canReceive' => $user->can('receive', CashHandover::class),
        ])->layout('layouts.app');
    }
}
