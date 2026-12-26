<?php

namespace App\Modules\Cash\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Cash\Events\CashHandoverCompleted;
use App\Modules\Cash\Events\CashHandoverInitiated;
use App\Modules\Cash\Exceptions\CashHandoverException;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * CashHandoverService — the WF-13 flow as a service (docs/23 §Session
 * 6.2): salesperson initiates (balance shown, amount validated), the
 * addressed supervisor receives and counts, match or mismatch handling
 * with the literal money rule, dual confirmation, full audit. NO UI —
 * 6.7 builds it; NO routes — the service IS the enforcement point until
 * the screens arrive (the policy surface from 6.1 owns the tokens).
 *
 * THE MONEY RULE (docs/23 §3.7 decision 6, docs/24 §4.3 crux C):
 *
 *  - The INITIATE is the system's ONE balance-gated debit site (a
 *    custody action, not a settlement): the entered amount may not
 *    exceed the salesperson's current balance — you cannot hand over
 *    cash you do not hold. (CashLedgerService itself never gates debits
 *    for balance — the ADR-025 rule — precisely because THIS flow owns
 *    the one exception.)
 *
 *  - The RECEIVE moves the COUNTED amount — always: matched
 *    (counted == entered) or mismatched (WF-13 step 4d "System still
 *    moves the supervisor_entered_amount to branch cash"). Two legs,
 *    one shared reference: `handover_out` DEBIT on the salesperson
 *    account, `handover_in` CREDIT on the branch account, both by the
 *    counted amount, reference_type 'cash_handover' + the handover id.
 *    The mismatch residual (entered − counted) STAYS on the salesperson
 *    account as the honest ledger residue of the un-reconciled claim —
 *    WF-15's resolution (6.4) disposes of it; nothing here "fixes" it.
 *
 *  - The RECEIVE re-validates the custody rule UNDER THE ACCOUNT LOCK
 *    (the contention-safe truth): a concurrent handover or collection
 *    may have moved the balance since initiate; a counted amount that
 *    no longer exists is refused with a named message, inside the
 *    transaction, before any leg is written.
 *
 * THE HONEST-RECORD RULE: both entered amounts, both confirmation
 * timestamps and both actors are written ONCE (initiate writes the
 * salesperson side + the addressed receiver; receive writes the
 * supervisor side). Nothing is ever overwritten; the resolution fields
 * (resolution_notes / resolved_by / resolved_at) stay untouched until
 * 6.4's resolveMismatch. discrepancy_amount is a GENERATED column —
 * derived fact, never writable (migration 000095).
 *
 * THE LOCK DISCIPLINE (the CourierSettlementService global ordering):
 * the handover DOCUMENT row locks FIRST (lockForUpdate, the postPair
 * caller contract "lock your document rows before calling"), then the
 * TWO account rows in ASCENDING id order (held here so the
 * re-validation reads the serialized truth, then re-acquired inside
 * CashLedgerService::postPair — same order, same transaction,
 * deadlock-free by construction).
 *
 * THE EVENT + AUDIT DISCIPLINE (ADR-021, the CourierSettlementService
 * pattern): the audit row (`handover.initiate` / `handover.complete` /
 * `handover.mismatch`) is written INSIDE the transaction via
 * AuditableEvent — a rolled-back action leaves no audit row; the domain
 * events (CashHandoverInitiated / CashHandoverCompleted) dispatch AFTER
 * the commit only. CashHandoverCompleted fires on BOTH receive paths —
 * matched and mismatched — because both move money by the counted
 * amount (its docblock carries the Session 6.2 completion amendment).
 */
class CashHandoverService
{
    public function __construct(protected CashLedgerService $ledger) {}

    /**
     * WF-13 step 1 — the salesperson initiates a handover.
     *
     * Validates the custody rule (amount > 0, amount <= the salesperson
     * account's current balance — the account is lazily provisioned at
     * this first touch, decision 8), refuses a self-addressed or
     * cross-branch receiver, creates the `pending` row
     * (salesperson_entered_amount set, supervisor_entered_amount = 0 —
     * the documented pending placeholder, migration 000095's docblock),
     * audits `handover.initiate` INSIDE the transaction, dispatches
     * CashHandoverInitiated AFTER the commit.
     *
     * The receiving supervisor is part of the initiation: to_user_id is
     * NOT NULL and never overwritten (the honest-record rule), so the
     * row must name its receiver from birth (docs/23 §Session 6.2
     * deliverable 1, as corrected in the same commit per §2 rule 2 —
     * the plan's supervisor-less signature could not satisfy the schema
     * honestly). receive() verifies the actor IS the addressed receiver.
     */
    public function initiate(User $salesperson, User $receivingSupervisor, float $amount, ?string $notes = null): CashHandover
    {
        $entered = round($amount, 2);

        if ($entered <= 0) {
            throw CashHandoverException::invalidAmount($entered, 'initiate');
        }

        if ((int) $receivingSupervisor->id === (int) $salesperson->id) {
            throw CashHandoverException::selfAddressed();
        }

        $handover = DB::transaction(function () use ($salesperson, $receivingSupervisor, $entered, $notes) {
            if ($salesperson->assigned_branch_id === null) {
                throw CashHandoverException::branchAssignmentRequired($salesperson);
            }

            $branchId = (int) $salesperson->assigned_branch_id;

            if ((int) $receivingSupervisor->assigned_branch_id !== $branchId) {
                throw CashHandoverException::crossBranchReceiver($receivingSupervisor, $branchId);
            }

            // The branch drawer must exist BEFORE a pending claim against
            // it — a pending row with no credit target could never complete.
            $this->resolveBranchAccount($branchId);

            // Lazily provisioned at first touch (decision 8, race-safe).
            $account = $this->ledger->resolveSalespersonAccount($salesperson);

            if (! $account->is_active) {
                throw CashHandoverException::inactiveSalespersonAccount($account);
            }

            // THE custody gate (decision 6) — the one balance-gated debit
            // site in the system. The receive re-validates under the lock.
            $available = (float) $account->current_balance;

            if ($entered > $available) {
                throw CashHandoverException::insufficientBalance($entered, $available);
            }

            $handover = CashHandover::create([
                'from_user_id' => $salesperson->id,
                'to_user_id' => $receivingSupervisor->id,
                'branch_id' => $branchId,
                'salesperson_entered_amount' => $entered,
                'supervisor_entered_amount' => 0, // the documented pending placeholder (000095)
                'status' => CashHandover::STATUS_PENDING,
                'salesperson_confirmed_at' => now(), // app-side stamp (decision 16)
                'created_at' => now(), // app-side stamp (decision 16 — no useCurrent)
            ]);

            // Audit INSIDE the transaction (the CourierSettlementService
            // pattern — a rolled-back initiate leaves no audit row).
            event(new AuditableEvent('handover.initiate', [
                'category' => 'cash',
                'reference_type' => CashTransaction::REFERENCE_TYPE_CASH_HANDOVER,
                'reference_id' => $handover->id,
                'new_values' => [
                    'from_user_id' => $salesperson->id,
                    'to_user_id' => $receivingSupervisor->id,
                    'branch_id' => $branchId,
                    'salesperson_entered_amount' => $entered,
                    'status' => CashHandover::STATUS_PENDING,
                    'salesperson_balance_at_initiate' => $available,
                    'cash_account_id' => $account->id,
                ],
                'reason' => $notes,
                'user_id' => $salesperson->id,
                'branch_id' => $branchId,
            ]));

            return $handover;
        });

        // Domain event AFTER the commit only (ADR-021).
        event(new CashHandoverInitiated(
            handoverId: $handover->id,
            fromUserId: (int) $handover->from_user_id,
            toUserId: (int) $handover->to_user_id,
            branchId: (int) $handover->branch_id,
            enteredAmount: (float) $handover->salesperson_entered_amount,
        ));

        return $handover;
    }

    /**
     * WF-13 steps 2-4 — the addressed supervisor receives and counts.
     *
     * State guards (pending only; the actor IS the addressed receiver;
     * the receiver is not the initiating salesperson; the receiver still
     * belongs to the handover's branch), then the compare: counted ==
     * entered → `matched`, else → `mismatched` (+ the supervisor's note
     * carried in the audit reason and the ledger rows' notes). The money
     * moves in the SAME transaction by the COUNTED amount (the literal
     * WF-13 step 4d — matched or mismatched alike), through
     * CashLedgerService::postPair() under the document-then-accounts
     * lock order, with the custody re-validation UNDER the lock before
     * any leg is written. Audit inside; CashHandoverCompleted after the
     * commit (both paths — both move money).
     *
     * The resolution fields stay untouched (6.4's resolveMismatch owns
     * them); the mismatch residual stays on the salesperson account
     * (decision 6) — asserted by the suite, never "corrected" here.
     *
     * @return array{0: CashHandover, 1: CashTransaction, 2: CashTransaction}
     *                                                                        the updated handover, the handover_out leg, the
     *                                                                        handover_in leg
     */
    public function receive(CashHandover $handover, User $supervisor, float $countedAmount, ?string $note = null): array
    {
        $counted = round($countedAmount, 2);

        if ($counted <= 0) {
            throw CashHandoverException::invalidAmount($counted, 'receive');
        }

        [$updated, $outLeg, $inLeg] = DB::transaction(function () use ($handover, $supervisor, $counted, $note) {
            // (1) The DOCUMENT row locks FIRST (the postPair caller
            // contract: documents before accounts).
            $locked = CashHandover::query()
                ->whereKey($handover->id)
                ->lockForUpdate()
                ->firstOrFail();

            // (2) The state machine's named refusals.
            if ($locked->status !== CashHandover::STATUS_PENDING) {
                throw CashHandoverException::notPending($locked);
            }

            // (3) The dual-confirmation rule (checked before the
            // designated-receiver check so the named rule fires first).
            if ((int) $supervisor->id === (int) $locked->from_user_id) {
                throw CashHandoverException::selfConfirmation();
            }

            // (4) The actor must BE the addressed receiver (to_user_id was
            // written once at initiate; nothing is ever overwritten).
            if ((int) $supervisor->id !== (int) $locked->to_user_id) {
                throw CashHandoverException::notDesignatedReceiver($supervisor, $locked);
            }

            // (5) The receiver still belongs to the handover's branch (the
            // §3.5 same-branch rule — assignments can change mid-flight).
            if ((int) $supervisor->assigned_branch_id !== (int) $locked->branch_id) {
                throw CashHandoverException::crossBranchReceiver($supervisor, (int) $locked->branch_id);
            }

            // (6) Resolve the two legs' accounts. The salesperson account
            // exists (initiate provisioned it); resolve again, never create.
            $salesperson = User::findOrFail($locked->from_user_id);
            $salespersonAccount = $this->ledger->resolveSalespersonAccount($salesperson);
            $branchAccount = $this->resolveBranchAccount((int) $locked->branch_id);

            // (7) Lock BOTH accounts in ASCENDING id order (postPair's
            // order, held here) — the re-validation below reads the
            // serialized truth (decision 6: "the contention-safe truth").
            $freshById = [];

            foreach (collect([$salespersonAccount->id, $branchAccount->id])->sort()->values() as $id) {
                $freshById[$id] = CashAccount::query()
                    ->whereKey($id)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $freshSalesperson = $freshById[$salespersonAccount->id];

            // (8) THE custody re-validation UNDER THE LOCK — the counted
            // amount must still exist on the salesperson account (a
            // concurrent handover or collection may have moved it).
            $available = (float) $freshSalesperson->current_balance;

            if ($counted > $available) {
                throw CashHandoverException::countedExceedsBalance($counted, $available);
            }

            // (9) The compare + the receive facts, written ONCE.
            $entered = round((float) $locked->salesperson_entered_amount, 2);
            $matched = abs($counted - $entered) < 0.005;

            $locked->update([
                'supervisor_entered_amount' => $counted,
                'status' => $matched ? CashHandover::STATUS_MATCHED : CashHandover::STATUS_MISMATCHED,
                'supervisor_confirmed_at' => now(), // app-side stamp (decision 16)
            ]);

            // (10) THE money movement — two legs by the COUNTED amount,
            // one shared reference, ascending-id locks inside postPair
            // (already held here — same order, same transaction).
            $ledgerNotes = trim(($matched ? 'Cash handover matched' : 'Cash handover mismatch — the residual stays on the salesperson account (WF-15 resolves it)')
                .' (#'.$locked->id.')'.($note !== null && trim($note) !== '' ? ' — '.$note : ''));

            [$outLeg, $inLeg] = $this->ledger->postPair(
                $salespersonAccount,
                CashTransaction::TYPE_HANDOVER_OUT,
                -$counted,
                $branchAccount,
                CashTransaction::TYPE_HANDOVER_IN,
                $counted,
                CashTransaction::REFERENCE_TYPE_CASH_HANDOVER,
                $locked->id,
                $supervisor,
                $ledgerNotes
            );

            // (11) Audit INSIDE the transaction — `handover.complete` or
            // `handover.mismatch` per WF-13 steps 3f/4e, with the full
            // two-leg payload (rule 9, the courier pattern).
            event(new AuditableEvent($matched ? 'handover.complete' : 'handover.mismatch', [
                'category' => 'cash',
                'reference_type' => CashTransaction::REFERENCE_TYPE_CASH_HANDOVER,
                'reference_id' => $locked->id,
                'new_values' => [
                    'salesperson_entered_amount' => $entered,
                    'supervisor_entered_amount' => $counted,
                    'discrepancy_amount' => round($entered - $counted, 2),
                    'status' => $locked->status,
                    'salesperson_account_id' => $salespersonAccount->id,
                    'branch_account_id' => $branchAccount->id,
                    'handover_out' => ['id' => $outLeg->id, 'amount' => (float) $outLeg->amount, 'balance_after' => (float) $outLeg->balance_after],
                    'handover_in' => ['id' => $inLeg->id, 'amount' => (float) $inLeg->amount, 'balance_after' => (float) $inLeg->balance_after],
                ],
                'reason' => $note,
                'user_id' => $supervisor->id,
                'branch_id' => (int) $locked->branch_id,
            ]));

            return [$locked, $outLeg, $inLeg];
        });

        // Domain event AFTER the commit only (ADR-021) — BOTH receive
        // paths (matched and mismatched) move money by the counted
        // amount, so both complete the handover transaction.
        event(new CashHandoverCompleted(
            handoverId: $updated->id,
            fromUserId: (int) $updated->from_user_id,
            toUserId: (int) $updated->to_user_id,
            branchId: (int) $updated->branch_id,
            countedAmount: $counted,
        ));

        return [$updated->fresh(), $outLeg, $inLeg];
    }

    /**
     * The handover's branch drawer — resolve, never create (branch
     * accounts are seeded per ACTIVE PHYSICAL branch by the 5.4
     * hand-off + BranchSeeder; the online channel has none by design).
     * Account creation outside CashLedgerService is structurally
     * forbidden (CashWriterGuardTest's allow-list).
     */
    protected function resolveBranchAccount(int $branchId): CashAccount
    {
        $account = CashAccount::query()
            ->where('account_type', CashAccount::TYPE_BRANCH)
            ->where('branch_id', $branchId)
            ->first();

        if ($account === null) {
            throw CashHandoverException::branchAccountMissing($branchId);
        }

        return $account;
    }
}
