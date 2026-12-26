<?php

namespace App\Modules\Cash\Http\Livewire\Discrepancies;

use App\Modules\Cash\Exceptions\CashDiscrepancyException;
use App\Modules\Cash\Exceptions\CashLedgerException;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Cash\Services\CashDiscrepancyService;
use App\Modules\Cash\Services\CashQueryService;
use Livewire\Component;

/**
 * CashHandoverResolve — the admin's resolution screen for a handover
 * mismatch (WF-15, Session 6.7): the honest record (both amounts, the
 * residue), the decision from the service's closed vocabulary, mandatory
 * notes, and OPTIONAL explicit adjustment rows (the branch drawer and the
 * salesperson's account are the usual two). ZERO business logic — the
 * submit goes through CashDiscrepancyService::resolveMismatch(); typed
 * refusals render verbatim. No "deduct" button exists (the red line).
 */
class CashHandoverResolve extends Component
{
    public CashHandover $handover;

    public string $decision = '';

    public string $notes = '';

    /** @var array<int, array{accountId: string, amount: string, reason: string}> */
    public array $adjustments = [];

    public ?string $errorMessage = null;

    public function mount(CashHandover $handover): void
    {
        $this->authorize('resolveMismatch', $handover);

        $this->handover = $handover->load(['fromUser:id,username,full_name', 'toUser:id,username,full_name', 'branch:id,name,code', 'resolver:id,username,full_name']);
    }

    public function addAdjustment(): void
    {
        $this->adjustments[] = ['accountId' => '', 'amount' => '', 'reason' => ''];
    }

    public function removeAdjustment(int $index): void
    {
        unset($this->adjustments[$index]);
        $this->adjustments = array_values($this->adjustments);
    }

    public function resolve()
    {
        $this->authorize('resolveMismatch', $this->handover);
        $this->errorMessage = null;

        $specs = [];

        foreach ($this->adjustments as $row) {
            if (trim($row['accountId']) === '' && trim($row['amount']) === '' && trim($row['reason']) === '') {
                continue;
            }

            $specs[] = [
                'account' => (int) $row['accountId'] ?: null,
                'amount' => $row['amount'] !== '' ? (float) $row['amount'] : null,
                'reason' => $row['reason'],
            ];
        }

        try {
            [$resolved, $rows] = app(CashDiscrepancyService::class)->resolveMismatch(
                $this->handover->fresh(),
                auth()->user(),
                $this->decision,
                $this->notes,
                $specs === [] ? null : $specs,
            );
        } catch (CashDiscrepancyException|CashLedgerException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        session()->flash('success', __('Handover mismatch resolved (:decision). :count ledger correction(s) recorded.', [
            'decision' => str_replace('_', ' ', $this->decision),
            'count' => count($rows),
        ]));

        return redirect()->route('cash.handovers.show', $resolved);
    }

    public function render()
    {
        $queries = app(CashQueryService::class);

        $accountOptions = [];

        if ($this->handover->status === CashHandover::STATUS_MISMATCHED) {
            $summary = $queries->branchAccountsSummary($this->handover->branch);

            if ($summary['branch_account'] !== null) {
                $accountOptions[] = ['id' => (int) $summary['branch_account']->id, 'label' => __('Branch drawer — :branch', ['branch' => $this->handover->branch?->name])];
            }

            $salespersonAccount = $summary['salesperson_accounts']->firstWhere('user_id', (int) $this->handover->from_user_id);

            if ($salespersonAccount !== null) {
                $accountOptions[] = ['id' => (int) $salespersonAccount->id, 'label' => __('Salesperson — :name (balance :balance)', ['name' => $salespersonAccount->user?->full_name ?? $salespersonAccount->user?->username, 'balance' => number_format((float) $salespersonAccount->current_balance, 2)])];
            }
        }

        return view('livewire.cash.discrepancies.handover-resolve', [
            'decisions' => CashDiscrepancyService::MISMATCH_DECISIONS,
            'accountOptions' => $accountOptions,
            'residue' => abs((float) $this->handover->discrepancy_amount),
        ])->layout('layouts.app');
    }
}
