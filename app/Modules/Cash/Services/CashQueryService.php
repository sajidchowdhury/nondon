<?php

namespace App\Modules\Cash\Services;

use App\Modules\Cash\Exceptions\CashClosingException;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashClosing;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use Carbon\Carbon;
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
     * WHO at the branch holds cash right now — one line per person whose
     * cash box is not empty, heaviest first (the owner's report,
     * 2026-12-29: "cash handover and daily closing seem confusing — which
     * one first?"). The "Close the day" screen's STEP 1 and the hand-over
     * screen's explanation both read it: the day's cash is closed in two
     * plain moves — everyone hands over, THEN the drawer is counted — and
     * this is the list that makes the first move visible.
     *
     * The branch's CURRENTLY ASSIGNED users' salesperson accounts (the same
     * scoping as branchAccountsSummary); an empty box is not listed, so a
     * finished day reads "everyone has handed over".
     *
     * @return array<int, array{id: int, name: string, balance: float}>
     */
    public function cashHolders(Branch $branch): array
    {
        return $this->branchAccountsSummary($branch)['salesperson_accounts']
            ->filter(fn (CashAccount $account) => round((float) $account->current_balance, 2) !== 0.0)
            ->sortByDesc(fn (CashAccount $account) => (float) $account->current_balance)
            ->values()
            ->map(fn (CashAccount $account) => [
                'id' => (int) $account->user_id,
                'name' => $account->user?->full_name ?? $account->user?->username ?? '—',
                'balance' => round((float) $account->current_balance, 2),
            ])
            ->all();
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

    /*
    |--------------------------------------------------------------------------
    | Session 6.4 — the resolution queue's read support (docs/23 §Session 6.4
    | deliverable 2) + the ONE day-window definition
    |--------------------------------------------------------------------------
    */

    /**
     * THE day window — the single definition every cash day computation
     * uses (6.3's closing formula AND 6.4's dayLedger replay): the
     * closed-open interval [day 00:00, day 24:00) in APPLICATION time
     * (config app.timezone — the 5.9 lesson: boundaries computed app-side,
     * never by the DB session clock). A real calendar day is required; an
     * overflow date (2026-02-31) is refused like a malformed one.
     *
     * @return array{start: Carbon, end: Carbon}
     */
    public function dayWindow(string $date): array
    {
        try {
            $start = Carbon::createFromFormat('Y-m-d', $date, config('app.timezone'));
        } catch (\Exception) {
            throw CashClosingException::invalidClosingDate($date);
        }

        if ($start === false || $start->format('Y-m-d') !== $date) {
            throw CashClosingException::invalidClosingDate($date);
        }

        return [
            'start' => $start->copy()->startOfDay(),
            'end' => $start->copy()->addDay()->startOfDay(),
        ];
    }

    /**
     * The account a branch's closing is computed on: the 'branch' drawer
     * for a physical branch, the 'online_channel' account for the online
     * channel (decision 5). Resolve, never create — branch/online accounts
     * are seeded (the 5.4/Phase 4 hand-offs). The ONE definition both the
     * closing service and the dayLedger replay use.
     */
    public function closingAccountFor(Branch $branch): CashAccount
    {
        $account = $branch->is_online_channel
            ? CashAccount::query()->where('account_type', CashAccount::TYPE_ONLINE_CHANNEL)->where('branch_id', $branch->id)->first()
            : $this->branchAccount($branch);

        if ($account === null) {
            throw CashClosingException::closingAccountMissing($branch);
        }

        return $account;
    }

    /**
     * The per-day ledger replay the admin investigation view uses (WF-15
     * step 2: "reviews cash transactions for the day"): every ledger row on
     * the account (or on a branch's closing account) inside the SAME
     * application-time window the closing formula used — the replay and the
     * expected-cash computation can never disagree about a boundary.
     * Ordered chronologically; the performer is eager-loaded (no N+1 on the
     * screen). Bounded by the day itself (docs/06 discipline: one indexed
     * range scan per account-day — idx_cash_tx_account).
     *
     * @return Collection<int, CashTransaction>
     */
    public function dayLedger(CashAccount|Branch $accountOrBranch, string $date): Collection
    {
        $account = $accountOrBranch instanceof Branch
            ? $this->closingAccountFor($accountOrBranch)
            : $accountOrBranch;

        $window = $this->dayWindow($date);

        return CashTransaction::query()
            ->where('cash_account_id', $account->id)
            ->where('performed_at', '>=', $window['start'])
            ->where('performed_at', '<', $window['end'])
            ->with('performer')
            ->orderBy('performed_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * The admin's resolution queue (WF-15 step 1: "admin sees discrepancy
     * in review queue"): closings with a NON-ZERO discrepancy still in
     * `submitted`/`investigating`, and handovers still `mismatched` —
     * oldest first, relations eager-loaded. Zero-discrepancy closings and
     * resolved documents never appear.
     *
     * SCOPING: admin-only BY THE POLICY (CashClosingPolicy::
     * resolveDiscrepancy / CashHandoverPolicy::resolveMismatch hold the
     * `cash.discrepancy.resolve` token — main_branch_admin only, ADR-009);
     * this query is the DATA and refuses nothing (the 6.2 stance). Bounded
     * by $limit (docs/06 discipline); the 6.7 screen paginates.
     *
     * @return array{closings: Collection<int, CashClosing>, handovers: Collection<int, CashHandover>}
     */
    public function pendingResolutions(int $limit = 200): array
    {
        $limit = max(1, (int) $limit);

        $closings = CashClosing::query()
            ->where('discrepancy', '<>', 0)
            ->whereIn('status', [CashClosing::STATUS_SUBMITTED, CashClosing::STATUS_INVESTIGATING])
            ->with(['branch', 'submitter'])
            ->orderBy('closing_date')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $handovers = CashHandover::query()
            ->where('status', CashHandover::STATUS_MISMATCHED)
            ->with(['branch', 'fromUser', 'toUser'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        return ['closings' => $closings, 'handovers' => $handovers];
    }
}
