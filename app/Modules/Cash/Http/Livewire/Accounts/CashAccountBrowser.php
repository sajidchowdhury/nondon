<?php

namespace App\Modules\Cash\Http\Livewire\Accounts;

use App\Modules\Cash\Exceptions\CashClosingException;
use App\Modules\Cash\Exceptions\CashLedgerException;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Services\CashAccountService;
use App\Modules\Cash\Services\CashQueryService;
use App\Modules\Organization\Models\Branch;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * CashAccountBrowser — the accounts summary + the admin's opening-balance
 * action (Session 6.7, docs/23 §Session 6.7 deliverable 4). ZERO business
 * logic: the branch summary through CashQueryService (the drawer account,
 * the branch's salesperson accounts with their balances, the "not yet
 * handed over" total), links to the per-account ledger, and — for the Main
 * Branch Admin only — the opening-balance form handed to
 * CashAccountService::postOpeningBalance() (the ledger row is the record;
 * the reason is mandatory).
 *
 * Scope (the policy owns the tokens; this is the data boundary): a
 * supervisor sees their branch; the admin sees every branch (a branch
 * filter). Salesperson accounts appear for their branch — the residue
 * line's composition.
 */
class CashAccountBrowser extends Component
{
    public string $branchFilter = '';

    // The opening-balance form (admin only).
    public bool $openingFormOpen = false;

    public string $openingAccountId = '';

    public string $openingAmount = '';

    public string $openingReason = '';

    public ?string $errorMessage = null;

    public function mount(): void
    {
        $this->authorize('viewAny', CashAccount::class);

        $user = auth()->user();

        if (! $user->hasRole('main_branch_admin')) {
            $this->branchFilter = (string) $user->assigned_branch_id;
        }
    }

    public function openOpeningForm(): void
    {
        $this->authorize('openingBalance', CashAccount::class);
        $this->openingFormOpen = true;
        $this->errorMessage = null;
    }

    public function postOpeningBalance()
    {
        $this->authorize('openingBalance', CashAccount::class);
        $this->errorMessage = null;

        $account = CashAccount::find((int) $this->openingAccountId);

        if ($account === null) {
            $this->addError('openingAccountId', __('Choose the account.'));

            return;
        }

        try {
            $row = app(CashAccountService::class)->postOpeningBalance(
                auth()->user(),
                $account,
                (float) $this->openingAmount,
                $this->openingReason,
            );
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field === 'reason' ? 'openingReason' : ($field === 'amount' ? 'openingAmount' : $field), $messages[0]);
            }

            return;
        } catch (CashLedgerException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        $this->openingFormOpen = false;
        $this->openingAccountId = $this->openingAmount = $this->openingReason = '';

        session()->flash('success', __('Opening balance recorded — account #:id now :balance.', ['id' => $account->id, 'balance' => number_format((float) $row->balance_after, 2)]));
    }

    public function render()
    {
        $this->authorize('viewAny', CashAccount::class);

        $user = auth()->user();
        $isAdmin = $user->hasRole('main_branch_admin');

        $branches = $isAdmin
            ? Branch::query()->orderBy('name')->get(['id', 'name', 'code'])
            : Branch::query()->whereKey($user->assigned_branch_id)->get(['id', 'name', 'code']);

        $selectedBranch = $this->branchFilter !== '' ? Branch::find((int) $this->branchFilter) : $branches->first();

        $summary = $selectedBranch !== null && $selectedBranch->is_online_channel === false
            ? app(CashQueryService::class)->branchAccountsSummary($selectedBranch)
            : null;

        $channelAccount = null;

        if ($selectedBranch !== null && $summary === null) {
            try {
                $channelAccount = app(CashQueryService::class)->closingAccountFor($selectedBranch);
            } catch (CashClosingException) {
                $channelAccount = null;
            }
        }

        return view('livewire.cash.accounts.browser', [
            'branches' => $branches,
            'selectedBranch' => $selectedBranch,
            'summary' => $summary,
            'channelAccount' => $channelAccount,
            'isAdmin' => $isAdmin,
            'openingAccounts' => $isAdmin ? CashAccount::query()->whereIn('account_type', [CashAccount::TYPE_BRANCH, CashAccount::TYPE_ONLINE_CHANNEL])->with('branch:id,name,code')->orderBy('branch_id')->get() : collect(),
        ])->layout('layouts.app');
    }
}
