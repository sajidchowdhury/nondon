<?php

namespace App\Modules\Cash\Http\Livewire\Discrepancies;

use App\Modules\Cash\Exceptions\CashDiscrepancyException;
use App\Modules\Cash\Exceptions\CashLedgerException;
use App\Modules\Cash\Models\CashClosing;
use App\Modules\Cash\Services\CashDiscrepancyService;
use App\Modules\Cash\Services\CashQueryService;
use Livewire\Component;

/**
 * CashClosingResolve — the admin's investigation + resolution screen for a
 * closing discrepancy (WF-15 steps 2-4, Session 6.7). ZERO business logic:
 * the day's ledger replay (CashQueryService::dayLedger — the TRANSACTIONAL
 * SEARCH, any date), the resolution form (decision from the service's closed
 * vocabulary, mandatory notes, OPTIONAL explicit adjustment rows — account,
 * signed amount, reason — each typed by the admin), and the submit through
 * CashDiscrepancyService::resolveClosing().
 *
 * THE RED LINE, RENDERED: there is no "deduct" button anywhere. The copy
 * says it: the system records facts; a ledger correction is an explicit,
 * reasoned action the admin types in — never derived from the decision.
 * Typed refusals render verbatim.
 */
class CashClosingResolve extends Component
{
    public CashClosing $closing;

    public string $decision = '';

    public string $notes = '';

    /** @var array<int, array{accountId: string, amount: string, reason: string}> */
    public array $adjustments = [];

    public ?string $errorMessage = null;

    public function mount(CashClosing $closing): void
    {
        $this->authorize('resolveDiscrepancy', $closing);

        $this->closing = $closing->load(['branch:id,name,code', 'submitter:id,username,full_name']);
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
        $this->authorize('resolveDiscrepancy', $this->closing);
        $this->errorMessage = null;

        // Only COMPLETELY filled rows become adjustments — a row the admin
        // left blank is "no adjustment", not an error.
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
            [$resolved, $rows] = app(CashDiscrepancyService::class)->resolveClosing(
                $this->closing->fresh(),
                auth()->user(),
                $this->decision,
                $this->notes,
                $specs === [] ? null : $specs,
            );
        } catch (CashDiscrepancyException|CashLedgerException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        session()->flash('success', __('Closing :date resolved (:decision). :count ledger correction(s) recorded.', [
            'date' => $resolved->closing_date->format('Y-m-d'),
            'decision' => str_replace('_', ' ', $resolved->status === 'resolved' ? $this->decision : $resolved->status),
            'count' => count($rows),
        ]));

        return redirect()->route('cash.closings.show', $resolved);
    }

    public function render()
    {
        $queries = app(CashQueryService::class);

        $accountOptions = [];
        $salespersonAccounts = [];

        if ($this->closing->status !== CashClosing::STATUS_RESOLVED) {
            $summary = $queries->branchAccountsSummary($this->closing->branch);
            $salespersonAccounts = $summary['salesperson_accounts'];

            if ($summary['branch_account'] !== null) {
                $accountOptions[] = ['id' => (int) $summary['branch_account']->id, 'label' => __('Branch drawer — :branch', ['branch' => $this->closing->branch?->name])];
            }

            foreach ($salespersonAccounts as $account) {
                $accountOptions[] = ['id' => (int) $account->id, 'label' => __('Salesperson — :name (balance :balance)', ['name' => $account->user?->full_name ?? $account->user?->username, 'balance' => number_format((float) $account->current_balance, 2)])];
            }
        }

        $replay = $queries->dayLedger($this->closing->branch, $this->closing->closing_date->toDateString());

        return view('livewire.cash.discrepancies.closing-resolve', [
            'decisions' => CashDiscrepancyService::CLOSING_DECISIONS,
            'accountOptions' => $accountOptions,
            'replay' => $replay,
            'difference' => (float) $this->closing->discrepancy,
        ])->layout('layouts.app');
    }
}
