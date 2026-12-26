<?php

namespace App\Modules\Cash\Services;

use App\Modules\Cash\Models\CashAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use Illuminate\Database\Eloquent\Collection;

/**
 * CashQueryService — the READ surface for the cash flows and screens
 * (docs/23 §Session 6.2 deliverable 4): 6.3's closing consumes the
 * "cash not yet handed over" informational line, 6.7's screens consume
 * the balances. READ-ONLY by design — a read NEVER provisions (the
 * salesperson account is created by the WRITE flows at first touch,
 * decision 8; a balance display must not conjure accounts), never
 * writes, never mutates (the writer guard's rules are about writes;
 * this service performs none).
 *
 * SCOPING (docs/23 §3.5 read-scoping — no new tokens; visibility is
 * derived from action authority at the policy/route layer, 6.7):
 *
 *  - salespersonBalance() answers ONE user's account — the
 *    handover-initiate surface the salesperson already owns.
 *
 *  - branchAccountsSummary() scopes the salesperson accounts BY THE
 *    USER'S ASSIGNED BRANCH (the accounts themselves carry branch_id
 *    NULL — decision 8 — so the branch attribution lives on the user,
 *    exactly the "Σ salesperson-account balances for the branch's
 *    users" wording of decision 5). Another branch's users' accounts
 *    never appear; no cross-branch leakage (tested). A supervisor sees
 *    their branch's summary; the admin sees everything — the DATA
 *    scoping is the query's; the WHO is the policy's.
 *
 * The online channel: a physical 'branch'-type account does not exist
 * for it BY DESIGN (the 5.4 hand-off seeds accounts per ACTIVE
 * PHYSICAL branch), so branchAccountsSummary() carries a NULL branch
 * account there — the online channel's ledger surface is the
 * online_channel account, a different screen concern.
 */
class CashQueryService
{
    /**
     * The user's salesperson account — or NULL when the user has never
     * touched cash (no lazy provisioning on a read, decision 8).
     */
    public function salespersonAccount(User $user): ?CashAccount
    {
        return CashAccount::query()
            ->where('account_type', CashAccount::TYPE_SALESPERSON)
            ->where('user_id', $user->id)
            ->first();
    }

    /**
     * The user's current cash balance (WF-13 step 1c — "System shows
     * salesperson's current cash balance"): 0.0 when no account exists
     * yet — no account, no drawer cash, no fiction.
     */
    public function salespersonBalance(User $user): float
    {
        $account = $this->salespersonAccount($user);

        return $account === null ? 0.0 : (float) $account->current_balance;
    }

    /**
     * The branch's cash picture (6.3's closing informational line + 6.7's
     * accounts screen): the branch's own drawer account, the salesperson
     * accounts of the branch's CURRENTLY ASSIGNED users, and the total
     * "cash not yet handed over" (decision 5's informational line —
     * visible, never part of expected_closing_cash).
     *
     * @return array{
     *     branch: Branch,
     *     branch_account: CashAccount|null,
     *     salesperson_accounts: Collection<int, CashAccount>,
     *     not_yet_handed_over: float,
     * }
     */
    public function branchAccountsSummary(Branch $branch): array
    {
        $salespersonAccounts = CashAccount::query()
            ->where('account_type', CashAccount::TYPE_SALESPERSON)
            ->whereIn('user_id', User::query()
                ->where('assigned_branch_id', $branch->id)
                ->select('id'))
            ->with('user')
            ->orderBy('id')
            ->get();

        return [
            'branch' => $branch,
            'branch_account' => $this->branchAccount($branch),
            'salesperson_accounts' => $salespersonAccounts,
            'not_yet_handed_over' => round((float) $salespersonAccounts->sum('current_balance'), 2),
        ];
    }

    /**
     * The branch's own drawer — NULL for the online channel (no
     * 'branch'-type account exists there by design; documented, not an
     * error — reads refuse nothing).
     */
    protected function branchAccount(Branch $branch): ?CashAccount
    {
        return CashAccount::query()
            ->where('account_type', CashAccount::TYPE_BRANCH)
            ->where('branch_id', $branch->id)
            ->first();
    }
}
