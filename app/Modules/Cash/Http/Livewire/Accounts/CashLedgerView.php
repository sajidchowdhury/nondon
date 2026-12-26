<?php

namespace App\Modules\Cash\Http\Livewire\Accounts;

use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashTransaction;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * CashLedgerView — one account's ledger (Session 6.7, docs/23 §Session 6.7
 * deliverable 4). ZERO business logic: the account header and its
 * append-only rows in idx_cash_tx_account order (performed_at desc), with
 * the running balance (`balance_after`) shown as recorded — never
 * recomputed.
 *
 * ADR-018: the ledger is the TRANSACTIONAL SEARCH surface — any date range
 * for every viewer who may see the account (CashAccountPolicy::view: own
 * salesperson account, same-branch supervisor+, the admin). A `?date=`
 * query param (the closing screen's "that day's ledger" link) presets the
 * window to that single day. 50/page (docs/06 §6.3); eager-loaded performer.
 */
class CashLedgerView extends Component
{
    use WithPagination;

    public CashAccount $account;

    public string $dateFrom = '';

    public string $dateTo = '';

    public string $typeFilter = '';

    public function mount(CashAccount $account): void
    {
        $this->authorize('view', $account);

        $this->account = $account->load(['branch:id,name,code', 'user:id,username,full_name']);

        if (($date = request()->query('date')) !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date) === 1) {
            $this->dateFrom = $this->dateTo = (string) $date;
        }
    }

    public function updatingDateFrom(): void
    {
        $this->resetPage();
    }

    public function updatingDateTo(): void
    {
        $this->resetPage();
    }

    public function updatingTypeFilter(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->dateFrom = $this->dateTo = $this->typeFilter = '';
        $this->resetPage();
    }

    public function render()
    {
        $this->authorize('view', $this->account);

        $query = CashTransaction::query()
            ->where('cash_account_id', $this->account->id)
            ->with('performer:id,username,full_name')
            ->orderByDesc('performed_at')
            ->orderByDesc('id');

        if ($this->dateFrom !== '') {
            $query->where('performed_at', '>=', $this->dateFrom.' 00:00:00');
        }

        if ($this->dateTo !== '') {
            $query->where('performed_at', '<=', $this->dateTo.' 23:59:59');
        }

        if ($this->typeFilter !== '') {
            $query->where('transaction_type', $this->typeFilter);
        }

        return view('livewire.cash.accounts.ledger', [
            'rows' => $query->paginate(50),
            'types' => CashTransaction::query()->where('cash_account_id', $this->account->id)->distinct()->orderBy('transaction_type')->pluck('transaction_type')->all(),
        ])->layout('layouts.app');
    }
}
