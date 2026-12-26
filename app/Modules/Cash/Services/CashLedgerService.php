<?php

namespace App\Modules\Cash\Services;

use App\Modules\Cash\Exceptions\CashLedgerException;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * CashLedgerService — the ONE sanctioned ledger writer for the seven
 * Phase 6 cash types (docs/23 §3.7 decision 3, docs/24 §4.5 crux E,
 * the ADR-025 Session 6.1 completion amendment). The money twin of
 * InventoryMovementService::record().
 *
 * From Session 6.1 onward the ONLY code that mutates
 * cash_accounts.current_balance or inserts cash_transactions rows is
 * this service — PLUS the two proven Phase 4/5 writers, which keep their
 * implementations untouched (consolidating them is explicitly NOT this
 * phase's job; their guard tests pin their behavior):
 *
 *   - CourierSettlementService (Phase 4): 'courier_settlement' credits.
 *   - ReturnService / OnlineReturnService (Phase 5): 'refund_disbursement'
 *     debits + the Path B 'advance_receipt' credit (ADR-025/026).
 *
 * Structural enforcement: CashWriterGuardTest (the GarmentWriterGuard
 * pattern applied to money) scans app/ for writes outside the
 * allow-list and fails on any new mutator.
 *
 * THE RULES (each one tested):
 *
 *  1. DECLARED TYPES ONLY — sale_collection, handover_out, handover_in,
 *     expense, adjustment, opening_balance, supplier_payment. An unknown
 *     type is refused outright, the exception NAMING it (the R2-guard
 *     philosophy: the CHECK is the last line of defense, this service is
 *     the first). `bank_deposit` is deliberately NOT declared (re-deferred
 *     with recorded semantics — docs/24 §4.6 crux F) and
 *     `advance_receipt`/`courier_settlement`/`refund_disbursement` belong
 *     to the Phase 4/5 writers, not to this service.
 *
 *  2. RUNS INSIDE THE CALLER'S TRANSACTION — this service never opens or
 *     commits one. The ledger row and the balance mirror commit (or roll
 *     back) with the caller's document write — they can never drift.
 *
 *  3. LOCK DISCIPLINE — the account row is RE-FETCHED and locked
 *     (lockForUpdate) before any computation; balance_after is computed
 *     UNDER the lock. For two-account moves, postPair() locks BOTH rows
 *     in ASCENDING account-id order — the CourierSettlementService global
 *     ordering, enforced BY CONSTRUCTION here (the caller sorts nothing;
 *     a handover-style call is deadlock-free regardless of argument
 *     order). The "AFTER document rows" half of the ordering rule is the
 *     caller's duty: lock your document rows before calling.
 *
 *  4. INACTIVE ACCOUNTS REFUSE NEW POSTINGS — is_active = false is the
 *     admin off-switch (docs/23 §3.7 decision 8). Deletion is impossible
 *     (FK-restricted ledger rows); deactivation refuses only NEW rows.
 *
 *  5. ZERO AMOUNTS REFUSED — the ledger records money that MOVED (the
 *     amount <> 0 CHECK's app-side mirror; the CHECK would catch it, but
 *     the named exception is the contract).
 *
 *  6. APP-SIDE TIMESTAMPS — performed_at is stamped with the app clock
 *     (docs/23 §3.7 decision 16 — the 5.9 reported_at lesson; the DB
 *     session clock ran Etc/UTC while "today" is Asia/Dhaka).
 *
 *  7. DEBITS ARE NEVER REFUSED FOR BALANCE (the ADR-025 rule) — a debit
 *     may take the mirror below zero; that is honest ledger reality, not
 *     an error. The ONE exception (the handover initiate's custody gate)
 *     lives in 6.2's CashHandoverService, not here — this service has no
 *     balance gate by design.
 *
 *  8. LAZY SALESPERSON PROVISIONING (docs/23 §3.7 decision 8) —
 *     resolveSalespersonAccount() creates the user's account at first
 *     touch with the unique-violation-retry pattern: two concurrent
 *     first-touches race the UNIQUE(account_type, user_id); one inserts,
 *     the loser re-fetches (the CustomerService merged-duplicate
 *     precedent). No bulk seeding ever.
 */
class CashLedgerService
{
    /**
     * The ONLY types this service writes. Everything else is refused —
     * the Phase 4/5 types belong to their proven writers; `bank_deposit`
     * is re-deferred (docs/24 §4.6); there is no twelfth type and no
     * session may invent one (docs/03 §3.10's CHECK is the closed
     * vocabulary).
     */
    public const DECLARED_TYPES = [
        CashTransaction::TYPE_SALE_COLLECTION,
        CashTransaction::TYPE_HANDOVER_OUT,
        CashTransaction::TYPE_HANDOVER_IN,
        CashTransaction::TYPE_EXPENSE,
        CashTransaction::TYPE_ADJUSTMENT,
        CashTransaction::TYPE_OPENING_BALANCE,
        CashTransaction::TYPE_SUPPLIER_PAYMENT,
    ];

    /**
     * Post ONE ledger row and update the mirror — atomically with the
     * caller's transaction, under the account-row lock.
     *
     * The reference is nullable for the ONE reference-less row kind
     * (opening_balance — the admin's direct balance correction, 6.7);
     * every flow-scoped type passes its document (reference_type +
     * reference_id per docs/23 §3.4's ledger-reference vocabulary).
     *
     * @return CashTransaction the inserted row (balance_after computed
     *                         under the lock)
     */
    public function post(
        CashAccount $account,
        string $type,
        float $amount,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?User $actor = null,
        ?string $notes = null,
    ): CashTransaction {
        $this->assertDeclaredType($type);
        $this->assertNonZero($type, $amount);

        // Re-fetch + lock (the row may have moved since the caller loaded
        // it — the lock is the serialization point, the fresh read is the
        // truth it protects).
        $locked = CashAccount::query()
            ->whereKey($account->id)
            ->lockForUpdate()
            ->firstOrFail();

        return $this->writeRowUnderLock($locked, $type, $amount, $referenceType, $referenceId, $actor, $notes);
    }

    /**
     * Post a TWO-ACCOUNT move — the handover legs, Path-B-style pairs.
     * Both account rows are locked in ASCENDING account-id order
     * (enforced by construction — argument order is irrelevant), then
     * both legs are written: two ledger rows sharing ONE reference, two
     * mirror updates, one transaction (the caller's).
     *
     * The legs may carry different types (handover_out debit +
     * handover_in credit) and opposite-signed amounts; both must be
     * declared types and non-zero. The two accounts must be DISTINCT.
     *
     * CALLER CONTRACT: document rows (handover, return, …) must already
     * be locked by the caller — accounts lock LAST (the
     * CourierSettlementService global ordering).
     *
     * @return array{0: CashTransaction, 1: CashTransaction} the first
     *                                                       leg's row, the second leg's row (argument order, not
     *                                                       id order)
     */
    public function postPair(
        CashAccount $firstAccount,
        string $firstType,
        float $firstAmount,
        CashAccount $secondAccount,
        string $secondType,
        float $secondAmount,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?User $actor = null,
        ?string $notes = null,
    ): array {
        $this->assertDeclaredType($firstType);
        $this->assertDeclaredType($secondType);
        $this->assertNonZero($firstType, $firstAmount);
        $this->assertNonZero($secondType, $secondAmount);

        if ($firstAccount->id === $secondAccount->id) {
            throw CashLedgerException::distinctAccountsRequired();
        }

        // Ascending-id lock order — deadlock-free by construction (the
        // CourierSettlementService global ordering, applied to money).
        $orderedIds = collect([$firstAccount->id, $secondAccount->id])->sort()->values();

        $lockedById = [];

        foreach ($orderedIds as $id) {
            $lockedById[$id] = CashAccount::query()
                ->whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();
        }

        $firstLeg = $this->writeRowUnderLock(
            $lockedById[$firstAccount->id],
            $firstType,
            $firstAmount,
            $referenceType,
            $referenceId,
            $actor,
            $notes
        );

        $secondLeg = $this->writeRowUnderLock(
            $lockedById[$secondAccount->id],
            $secondType,
            $secondAmount,
            $referenceType,
            $referenceId,
            $actor,
            $notes
        );

        return [$firstLeg, $secondLeg];
    }

    /**
     * Resolve the user's salesperson account — lazily provisioned,
     * race-safe (docs/23 §3.7 decision 8). First touch creates the row
     * (account_type 'salesperson', user_id the user, branch_id NULL,
     * balance 0, active); a concurrent first-touch that won the insert is
     * detected via the UNIQUE(account_type, user_id) 23505 and the loser
     * re-fetches. Never bulk-seeded; never deletes.
     */
    public function resolveSalespersonAccount(User $user): CashAccount
    {
        $existing = CashAccount::query()
            ->where('account_type', CashAccount::TYPE_SALESPERSON)
            ->where('user_id', $user->id)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            return CashAccount::create([
                'account_type' => CashAccount::TYPE_SALESPERSON,
                'user_id' => $user->id,
                'branch_id' => null,
                'current_balance' => 0,
                'is_active' => true,
            ]);
        } catch (QueryException $e) {
            // 23505 = unique_violation: a concurrent first-touch inserted
            // the account between our SELECT and our INSERT — re-fetch the
            // winner. CLASSIFIED BY SQLSTATE ONLY: a message-substring
            // heuristic would misread any error whose text mentions the
            // unique index name — e.g. the 55P03 lock_timeout fired while
            // "inserting index tuple in relation …_unique" (a real
            // serialization failure must PROPAGATE, never be retried
            // inside its own aborted transaction). Any OTHER SQLSTATE is a
            // real error, rethrown.
            $sqlState = $e->errorInfo[0] ?? (is_string($e->getCode()) ? $e->getCode() : '');

            if ($sqlState !== '23505') {
                throw $e;
            }

            return CashAccount::query()
                ->where('account_type', CashAccount::TYPE_SALESPERSON)
                ->where('user_id', $user->id)
                ->firstOrFail();
        }
    }

    /**
     * THE single row-writing path — every ledger row in the system goes
     * through here (this method + the two Phase 4/5 writers' inlined
     * equivalents, which the guard allow-lists).
     */
    protected function writeRowUnderLock(
        CashAccount $locked,
        string $type,
        float $amount,
        ?string $referenceType,
        ?int $referenceId,
        ?User $actor,
        ?string $notes,
    ): CashTransaction {
        if (! $locked->is_active) {
            throw CashLedgerException::inactiveAccount($locked);
        }

        // balance_after computed UNDER the lock — the serialized truth.
        $balanceAfter = round((float) $locked->current_balance + $amount, 2);

        $row = CashTransaction::create([
            'cash_account_id' => $locked->id,
            'transaction_type' => $type,
            'amount' => $amount,
            'balance_after' => $balanceAfter,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'performed_by' => $actor?->id ?? $this->systemActorId(),
            'performed_at' => now(), // APP-SIDE stamp (decision 16)
            'notes' => $notes,
        ]);

        // The mirror update — same transaction, can never drift.
        $locked->update(['current_balance' => $balanceAfter]);

        return $row;
    }

    protected function assertDeclaredType(string $type): void
    {
        if (! in_array($type, self::DECLARED_TYPES, true)) {
            throw CashLedgerException::unknownType($type, self::DECLARED_TYPES);
        }
    }

    protected function assertNonZero(string $type, float $amount): void
    {
        if (round($amount, 2) === 0.0) {
            throw CashLedgerException::zeroAmount($type);
        }
    }

    /**
     * The reference-less opening_balance row still needs an actor for the
     * FK — the first user (the seeder/bootstrap actor); a real admin
     * actor arrives with 6.7's UI action.
     */
    protected function systemActorId(): int
    {
        return (int) (DB::table('users')->min('id') ?? 1);
    }
}
