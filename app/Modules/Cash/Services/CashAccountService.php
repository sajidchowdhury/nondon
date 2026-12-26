<?php

namespace App\Modules\Cash\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Cash\Exceptions\CashLedgerException;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CashAccountService — the admin's direct account actions (Session 6.7 —
 * the accounts & ledger browser, docs/23 §Session 6.7 deliverable 4).
 *
 * THE OPENING-BALANCE ACTION is the FIRST and ONLY writer of the
 * `opening_balance` ledger type outside tests: the Main Branch Admin sets or
 * adjusts an account's starting cash through CashLedgerService (the ONE
 * writer — this service never touches `current_balance` or
 * `cash_transactions` itself). The speculative alternative — seeding an
 * opening row for every account at migration time — was rejected in 6.1
 * (an account with no money history has no opening to record); the ledger
 * row written here IS the record: signed (a positive credits, a negative
 * debits), referenced to nothing (the ONE reference-less row kind,
 * CashLedgerService's nullable reference), stamped app-side, audited
 * `cash.account.opening_balance` INSIDE the transaction with the admin's
 * mandatory reason. Inactive accounts refuse (the ledger's own rule); the
 * account row locks inside the writer.
 */
class CashAccountService
{
    public function __construct(protected CashLedgerService $ledger) {}

    /**
     * Post an opening-balance adjustment on an account.
     *
     * @return CashTransaction the ledger row (balance_after under the lock)
     *
     * @throws ValidationException a blank reason / a zero amount / a non-admin
     * @throws CashLedgerException an inactive account (the writer's named refusal)
     */
    public function postOpeningBalance(User $admin, CashAccount $account, float $amount, string $reason): CashTransaction
    {
        if ($admin->can('openingBalance', CashAccount::class) === false) {
            throw ValidationException::withMessages([
                'opening_balance' => __('Only the Main Branch Admin can post an opening balance.'),
            ]);
        }

        $amount = round($amount, 2);
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => __('A reason is required — the opening balance is a ledger record with an audit trail.'),
            ]);
        }

        if ($amount === 0.0) {
            throw ValidationException::withMessages([
                'amount' => __('The opening balance amount must be non-zero (the ledger records money that MOVED).'),
            ]);
        }

        return DB::transaction(function () use ($admin, $account, $amount, $reason) {
            $row = $this->ledger->post(
                $account,
                CashTransaction::TYPE_OPENING_BALANCE,
                $amount,
                null,
                null,
                $admin,
                'Opening balance — '.$reason
            );

            event(new AuditableEvent('cash.account.opening_balance', [
                'category' => 'cash',
                'reference_type' => 'cash_account',
                'reference_id' => $account->id,
                'new_values' => [
                    'account_type' => $account->account_type,
                    'branch_id' => $account->branch_id,
                    'user_id' => $account->user_id,
                    'amount' => $amount,
                    'balance_after' => (float) $row->balance_after,
                    'transaction_id' => $row->id,
                ],
                'reason' => $reason,
                'user_id' => $admin->id,
                'branch_id' => $account->branch_id,
            ]));

            return $row;
        });
    }
}
