<?php

namespace App\Modules\Cash\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Cash\Events\CashClosingSubmitted;
use App\Modules\Cash\Exceptions\CashClosingException;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashClosing;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * CashClosingService — WF-14 as a service (docs/23 §Session 6.3): the daily
 * cash closing with EXPECTED CASH COMPUTED FROM THE LEDGER (§3.7 decision
 * 5, ADR-028), submitted by the branch supervisor (or the online supervisor
 * for the online channel), the GENERATED discrepancy, and the
 * branch/day uniqueness backstop. NO UI — 6.7 builds it; NO routes — the
 * service IS the enforcement point until the screens arrive (the policy
 * surface from 6.1 owns the tokens).
 *
 * THE EXPECTED-CASH RULE (decision 5 — the WF-14 formula is narrative, the
 * ledger is truth): for the branch's closing account,
 *
 *   expected_closing_cash = opening_cash + Σ(ledger credits in the day window)
 *                                       − Σ(|ledger debits| in the day window)
 *
 * over the closing day's ledger window [day 00:00, day 24:00) in
 * APPLICATION time (Asia/Dhaka — the 5.9 reported_at lesson: day boundaries
 * are computed app-side, never by the DB session clock, which runs UTC while
 * "today" is Dhaka); opening_cash = the chronologically previous closing's
 * counted_cash for the same branch (none → 0). The narrative formula's named
 * terms are TODAY's rows on the account — `handover_in` credits (the
 * "Cash Sales Collections" term: collections enter the branch drawer THROUGH
 * handovers, decision 1), `refund_disbursement` debits, and the pre-declared
 * `expense` debits — and the computation reads EVERY row on the account in
 * the window, so no writer that lands later (adjustment, opening_balance,
 * supplier_payment) can ever be silently excluded: every ledger row on a
 * cash account is money that moved for that account. The online channel
 * closes on its 'online_channel' account identically: `courier_settlement`
 * and `advance_receipt` credits (ADR-026's Path B reimbursement IS money
 * into the channel's custody — the plan's "courier_settlement credits"
 * read is completed here, see the Session 6.3 amendment in docs/23) minus
 * its `refund_disbursement` debits (Path A).
 *
 * The salesperson-side truth is surfaced as an INFORMATIONAL line — Σ the
 * branch's users' salesperson-account balances = "cash not yet handed over"
 * — returned alongside, NEVER mixed into expected_closing_cash.
 *
 * THE WINDOW IS COMPUTED UNDER THE CLOSING ACCOUNT LOCK (decision 5: "a
 * concurrent handover/expense cannot skew the window mid-computation"):
 * submit() locks the account row FIRST, re-runs the friendly same-day
 * guard, computes the window and inserts — one transaction. The public
 * computeExpected() is the unlocked preview the 6.7 screen shows; the
 * submit's own computation under the lock is the stored truth.
 *
 * THE DOUBLE-SUBMIT RULE: one closing per branch per day, enforced TWICE —
 * the friendly state guard (a committed duplicate → the named refusal
 * before any computation) and the DB backstop UNIQUE(branch_id, closing_date)
 * (a concurrent double-submit that raced past the guard → 23505, converted
 * to the same named refusal; the insert runs in its own SAVEPOINT so a
 * 23505 never poisons the enclosing transaction).
 *
 * CLOSINGS ARE IMMUTABLE POST-SUBMIT (the WF-14 post-condition): the three
 * money facts and the discrepancy are written ONCE here; no update path
 * exists in this service (the only later writes are 6.4's resolution
 * fields, which never touch the money facts). A ledger movement AFTER the
 * closing does not re-derive anything — the closing is a snapshot.
 *
 * CLOSINGS WRITE NO LEDGER ROW — closings observe; they never move money
 * (REFERENCE_TYPE_CASH_CLOSING is reserved and never written; the only
 * exception in the whole phase is 6.4's explicit admin adjustment).
 *
 * EVENT + AUDIT DISCIPLINE (ADR-021): the `cash.closing.submit` audit row
 * is written INSIDE the transaction (a rolled-back submit leaves no audit
 * row); CashClosingSubmitted dispatches AFTER the commit only.
 *
 * @deferred(Phase 9): WF-14 step 9's "scheduled daily cash report email" —
 * the CashClosingSubmitted event is the documented consumer hook for the
 * Phase 9 notification scheduler (docs/11 Phase 9 "Daily cash report
 * email"); no scheduler or mail path exists in Phase 6 (docs/23 §Session
 * 6.4 deliverable 3, rule 10).
 */
class CashClosingService
{
    public function __construct(protected CashQueryService $queries) {}

    /**
     * The ledger-derived expected cash for one branch-day — the preview
     * (unlocked; the 6.7 screen's breakdown). Each term a line.
     *
     * @return array{
     *     branch: Branch,
     *     account: CashAccount,
     *     closing_date: string,
     *     window: array{start: Carbon, end: Carbon},
     *     previous_closing: CashClosing|null,
     *     opening_cash: float,
     *     credits: array<string, float>,
     *     debits: array<string, float>,
     *     handover_in: float,
     *     courier_settlement: float,
     *     refunds: float,
     *     expenses: float,
     *     net_movements: float,
     *     expected_closing_cash: float,
     *     salesperson_residue: float,
     * }
     */
    public function computeExpected(Branch $branch, string $closingDate): array
    {
        $date = $this->parseClosingDate($closingDate);

        return $this->computeFor($branch, $this->closingAccount($branch), $date);
    }

    /**
     * WF-14 steps 1-8 — submit the daily closing.
     *
     * Authority: the `cash.closing.submit` token + the same-branch rule (the
     * admin may close any branch). Then, in ONE transaction: lock the
     * closing account (the window's stability point), the friendly
     * same-day guard, compute expected UNDER the lock, insert the row
     * (submitted; the discrepancy is GENERATED), audit inside; dispatch
     * CashClosingSubmitted after the commit.
     *
     * @throws CashClosingException unauthorized / not_assigned_to_branch /
     *                              invalid_closing_date / future_closing_date /
     *                              negative_counted_cash / already_submitted /
     *                              closing_account_missing / closing_account_inactive
     */
    public function submit(Branch $branch, User $supervisor, string $closingDate, float $countedCash, ?string $notes = null): CashClosing
    {
        $this->assertSubmitterAuthorized($supervisor, $branch);

        $date = $this->parseClosingDate($closingDate);
        $this->assertNotFuture($date);

        $counted = round($countedCash, 2);

        if ($counted < 0) {
            throw CashClosingException::negativeCountedCash($countedCash);
        }

        $closing = DB::transaction(function () use ($branch, $supervisor, $date, $counted, $notes) {
            // (1) THE CLOSING ACCOUNT LOCKS FIRST — every ledger writer on
            // this account (handover receive, refund, expense, adjustment)
            // serializes on this row: the window below cannot move
            // mid-computation (decision 5). There is no document row to
            // lock before it — the closing IS the document being created.
            $account = $this->lockClosingAccount($branch);

            // (2) The friendly same-day guard — a committed duplicate is
            // refused BEFORE any computation, by name, with zero writes.
            $existing = CashClosing::query()
                ->where('branch_id', $branch->id)
                ->where('closing_date', $date->toDateString())
                ->first();

            if ($existing !== null) {
                throw CashClosingException::alreadySubmitted($existing, 'the same-day guard');
            }

            // (3) Expected cash computed UNDER the lock.
            $expected = $this->computeFor($branch, $account, $date);

            // (4) The insert — inside its own SAVEPOINT so the UNIQUE
            // backstop's 23505 (a concurrent double-submit the guard never
            // saw) can be converted to the named refusal WITHOUT poisoning
            // the enclosing transaction; the enclosing rollback then
            // releases the account lock with zero partial state.
            try {
                $closing = DB::transaction(fn () => CashClosing::create([
                    'branch_id' => $branch->id,
                    'closing_date' => $date->toDateString(),
                    'opening_cash' => $expected['opening_cash'],
                    'expected_closing_cash' => $expected['expected_closing_cash'],
                    'counted_cash' => $counted,
                    'status' => CashClosing::STATUS_SUBMITTED,
                    'submitted_by' => $supervisor->id,
                    'submitted_at' => now(), // app-side stamp (decision 16)
                ]));
            } catch (QueryException $e) {
                $sqlState = $e->errorInfo[0] ?? (is_string($e->getCode()) ? $e->getCode() : '');

                if ($sqlState !== '23505') {
                    throw $e;
                }

                // The savepoint rolled back; the enclosing transaction is
                // usable — name the winner.
                $winner = CashClosing::query()
                    ->where('branch_id', $branch->id)
                    ->where('closing_date', $date->toDateString())
                    ->first();

                throw CashClosingException::alreadySubmitted($winner, 'the UNIQUE(branch_id, closing_date) backstop');
            }

            // The GENERATED discrepancy (counted − expected) is read back
            // from the row — the DB's derived fact, never hand-computed.
            $closing->refresh();

            // (5) Audit INSIDE the transaction — a rolled-back submit
            // leaves no audit row (rule 9).
            event(new AuditableEvent('cash.closing.submit', [
                'category' => 'cash',
                'reference_type' => CashTransaction::REFERENCE_TYPE_CASH_CLOSING,
                'reference_id' => $closing->id,
                'new_values' => [
                    'closing_date' => $date->toDateString(),
                    'opening_cash' => (float) $closing->opening_cash,
                    'expected_closing_cash' => (float) $closing->expected_closing_cash,
                    'counted_cash' => (float) $closing->counted_cash,
                    'discrepancy' => (float) $closing->discrepancy,
                    'window' => [
                        'start' => $expected['window']['start']->toDateTimeString(),
                        'end' => $expected['window']['end']->toDateTimeString(),
                        'timezone' => config('app.timezone'),
                    ],
                    'ledger_credits' => $expected['credits'],
                    'ledger_debits' => $expected['debits'],
                    'previous_closing_id' => $expected['previous_closing']?->id,
                    'salesperson_residue' => $expected['salesperson_residue'],
                    'closing_account_id' => $account->id,
                ],
                'reason' => $notes,
                'user_id' => $supervisor->id,
                'branch_id' => $branch->id,
            ]));

            return $closing;
        });

        // Domain event AFTER the commit only (ADR-021).
        event(new CashClosingSubmitted(
            closingId: (int) $closing->id,
            branchId: (int) $closing->branch_id,
            closingDate: $date->toDateString(),
            expectedCash: (float) $closing->expected_closing_cash,
            countedCash: (float) $closing->counted_cash,
            discrepancy: (float) $closing->discrepancy,
        ));

        return $closing->fresh();
    }

    /*
    |--------------------------------------------------------------------------
    | The computation
    |--------------------------------------------------------------------------
    */

    /**
     * The ledger-derived expected cash for one account-day — the ONE
     * formula both the preview and the locked submit call.
     *
     * @return array<string, mixed> the computeExpected() shape
     */
    protected function computeFor(Branch $branch, CashAccount $account, Carbon $date): array
    {
        // The day window in APPLICATION time: [00:00, 24:00) Asia/Dhaka —
        // the ONE definition (CashQueryService::dayWindow, shared with the
        // 6.4 dayLedger replay so the closing and the investigation view can
        // never disagree about a boundary); the boundaries are Carbon
        // objects in the app timezone, bound as app-time strings, matching
        // the app-side `performed_at` stamps.
        $window = $this->queries->dayWindow($date->toDateString());
        $windowStart = $window['start'];
        $windowEnd = $window['end'];

        // Opening = the chronologically previous closing's physical count
        // for the same branch (none → 0). The counted truth of the last
        // closing carries forward; an un-closed gap is absorbed by the
        // window rows, not by a fabricated opening.
        $previous = CashClosing::query()
            ->where('branch_id', $branch->id)
            ->where('closing_date', '<', $date->toDateString())
            ->orderByDesc('closing_date')
            ->first();

        $opening = $previous === null ? 0.0 : round((float) $previous->counted_cash, 2);

        $terms = $this->windowTerms($account, $windowStart, $windowEnd);

        $expected = round($opening + $terms['net'], 2);

        // INFORMATIONAL only (decision 5): the salesperson-side "cash not
        // yet handed over" — Σ the branch's users' salesperson-account
        // balances. Never part of expected_closing_cash. The online
        // channel has no salesperson drawers by design.
        $residue = $branch->is_online_channel
            ? 0.0
            : round((float) $this->queries->branchAccountsSummary($branch)['not_yet_handed_over'], 2);

        return [
            'branch' => $branch,
            'account' => $account,
            'closing_date' => $date->toDateString(),
            'window' => ['start' => $windowStart, 'end' => $windowEnd],
            'previous_closing' => $previous,
            'opening_cash' => $opening,
            'credits' => $terms['credits'],
            'debits' => $terms['debits'],
            'handover_in' => $terms['credits'][CashTransaction::TYPE_HANDOVER_IN] ?? 0.0,
            'courier_settlement' => $terms['credits'][CashTransaction::TYPE_COURIER_SETTLEMENT] ?? 0.0,
            'refunds' => $terms['debits'][CashTransaction::TYPE_REFUND_DISBURSEMENT] ?? 0.0,
            'expenses' => $terms['debits'][CashTransaction::TYPE_EXPENSE] ?? 0.0,
            'net_movements' => $terms['net'],
            'expected_closing_cash' => $expected,
            'salesperson_residue' => $residue,
        ];
    }

    /**
     * Every ledger row on the account inside the window, grouped by type:
     * credits (positive amounts) and debits (absolute values). The net is
     * the day's money movement for this account.
     *
     * @return array{credits: array<string, float>, debits: array<string, float>, net: float}
     */
    protected function windowTerms(CashAccount $account, Carbon $windowStart, Carbon $windowEnd): array
    {
        $rows = CashTransaction::query()
            ->where('cash_account_id', $account->id)
            ->where('performed_at', '>=', $windowStart)
            ->where('performed_at', '<', $windowEnd)
            ->orderBy('id')
            ->get(['id', 'transaction_type', 'amount']);

        $credits = [];
        $debits = [];

        foreach ($rows as $row) {
            $type = (string) $row->transaction_type;
            $amount = round((float) $row->amount, 2);

            if ($amount >= 0) {
                $credits[$type] = round(($credits[$type] ?? 0.0) + $amount, 2);
            } else {
                $debits[$type] = round(($debits[$type] ?? 0.0) + abs($amount), 2);
            }
        }

        ksort($credits);
        ksort($debits);

        return [
            'credits' => $credits,
            'debits' => $debits,
            'net' => round(array_sum($credits) - array_sum($debits), 2),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Guards
    |--------------------------------------------------------------------------
    */

    /**
     * A real calendar day, in application time. The round-trip check
     * refuses overflow dates (2026-02-31 parses to March with a warning —
     * not a day anyone typed).
     */
    protected function parseClosingDate(string $closingDate): Carbon
    {
        // The ONE day definition (CashQueryService::dayWindow) — the same
        // named refusal, the same boundaries as the dayLedger replay.
        return $this->queries->dayWindow($closingDate)['start'];
    }

    /** A day is closed after it ends — never before it has happened. */
    protected function assertNotFuture(Carbon $date): void
    {
        if ($date->copy()->startOfDay()->gt(now()->startOfDay())) {
            throw CashClosingException::futureClosingDate($date->toDateString());
        }
    }

    /**
     * The §3.5 matrix row + the same-branch rule: the token is required of
     * everyone; a NON-admin must be assigned to the branch being closed
     * (the admin — "sees everything" — may close any branch's day).
     */
    protected function assertSubmitterAuthorized(User $supervisor, Branch $branch): void
    {
        if (! $supervisor->can('cash.closing.submit')) {
            throw CashClosingException::unauthorized($supervisor);
        }

        $isAdmin = $supervisor->hasRole('main_branch_admin');

        if (! $isAdmin && (int) $supervisor->assigned_branch_id !== (int) $branch->id) {
            throw CashClosingException::notAssignedToBranch($supervisor, $branch);
        }
    }

    /**
     * The account the closing is computed on: the 'branch' drawer for a
     * physical branch, the 'online_channel' account for the online channel
     * (decision 5 — "or Online Supervisor for online channel"). Resolve,
     * never create (branch/online accounts are seeded, the 5.4/Phase 4
     * hand-offs; account creation outside CashLedgerService is structurally
     * forbidden — CashWriterGuardTest).
     */
    protected function closingAccount(Branch $branch): CashAccount
    {
        // The ONE resolution of "the closing account" (CashQueryService::
        // closingAccountFor — shared with the 6.4 dayLedger replay).
        return $this->queries->closingAccountFor($branch);
    }

    /**
     * The same account, locked FOR UPDATE — the window's stability point
     * (decision 5). A deactivated drawer refuses (the admin off-switch).
     */
    protected function lockClosingAccount(Branch $branch): CashAccount
    {
        $account = CashAccount::query()
            ->whereKey($this->closingAccount($branch)->id)
            ->lockForUpdate()
            ->firstOrFail();

        if (! $account->is_active) {
            throw CashClosingException::closingAccountInactive($account);
        }

        return $account;
    }
}
