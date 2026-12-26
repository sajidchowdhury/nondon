<?php

namespace App\Modules\Cash\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Cash\Events\CashClosingDiscrepancyResolved;
use App\Modules\Cash\Events\CashHandoverMismatchResolved;
use App\Modules\Cash\Exceptions\CashDiscrepancyException;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashClosing;
use App\Modules\Cash\Models\CashHandover;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * CashDiscrepancyService — WF-15 as a service (docs/23 §Session 6.4, docs/23
 * §3.7 decision 7, ADR-009, ADR-029): the system's honesty boundary. The
 * Main Branch Admin investigates a closing discrepancy or a handover
 * mismatch, records the findings and the decision, and — ONLY when the
 * decision requires a ledger correction — posts explicit, reasoned,
 * per-account `adjustment` rows through the ONE ledger writer. NO UI —
 * 6.7 builds the queue; NO routes — the service IS the enforcement point
 * until the screens arrive.
 *
 * DOCUMENTATION-FIRST (decision 7, WF-15 post-conditions): the resolution
 * writes ONLY the resolution fields — status → `resolved`, the admin
 * (closings: `investigated_by` — docs/03 §3.10 defines no `resolved_by`
 * on cash_closings; handovers: `resolved_by`), `resolution_notes`,
 * `resolved_at`. The original records are NEVER overwritten: counted /
 * expected / opening / discrepancy (closings) and both entered amounts +
 * both confirmation timestamps (handovers) are never touched here — the
 * resolution is a SEPARATE audit entry over immutable facts.
 *
 * THE RED LINE (WF-15 step 5, decision 7): NO automatic deduction path of
 * any kind — the system records facts, it never acts on them financially
 * without a human, audited decision. The `adjustment` ledger type exists
 * ONLY as an explicit admin action inside these two resolution methods:
 * every adjustment names its account, its signed amount and a REASON; the
 * service infers nothing (a "counting error" does not auto-credit, a
 * "shortage accepted" does not auto-debit — the admin SPECIFIES the
 * correction). Structural enforcement: CashWriterGuardTest's adjustment
 * allow-list proves no other writer of the type exists; no salary
 * deduction/effect exists anywhere in the codebase (ADR-009).
 *
 * THE DECISION VOCABULARY (closed — an unknown decision is refused with
 * the allowed list named; WF-15 step 3's examples):
 *
 *  - counting_error        — the recorded count/claim was wrong; the money
 *                            is where the ledger says. The TYPICAL explicit
 *                            correction: a closing gets a re-aligning
 *                            adjustment on its branch account by
 *                            −discrepancy (the next day's opening = this
 *                            closing's counted_cash, decision 5 — the
 *                            adjustment lands in the current day's window
 *                            and realigns expected with the drawer); a
 *                            handover gets +residue on the branch account
 *                            (the money IS in the drawer) and −residue on
 *                            the salesperson account (the un-reconciled
 *                            claim is consumed).
 *  - shortage_accepted     — the money is genuinely missing; the recorded
 *                            count/claim stands. A closing needs NO branch
 *                            adjustment (the opening it carries forward is
 *                            the real drawer); a handover's typical
 *                            correction DEBITS the salesperson account's
 *                            residue so it stops claiming money that does
 *                            not exist.
 *  - excess_identified     — (closings) the drawer holds more than
 *                            expected and the source is known — documentation.
 *  - recovered             — (handovers) the missing amount was later handed
 *                            over through a NEW handover whose own legs moved
 *                            it — documentation only.
 *  - further_action_required — resolved administratively; any further action
 *                            (HR, police) happens offline — documentation.
 *
 * THE LOCK DISCIPLINE (the CourierSettlementService global ordering): the
 * DOCUMENT row locks FIRST (lockForUpdate) and the state is re-verified
 * UNDER the lock — two concurrent resolutions of one document: exactly one
 * wins, the loser is refused by the named state guard; then the ledger
 * writer locks the accounts (ascending when several). A concurrent posting
 * on the same account serializes with the adjustment; the adjustment's
 * balance_after chains off the committed balance (the two-connection
 * proof lives in tests/Concurrency/CashDiscrepancyConcurrencyTest.php).
 *
 * EVENT + AUDIT DISCIPLINE (ADR-021): the `cash.discrepancy.resolve`
 * audit row is written INSIDE the transaction (payload: the decision, the
 * notes, the immutable facts, every adjustment with its row); the domain
 * events (CashClosingDiscrepancyResolved / CashHandoverMismatchResolved)
 * dispatch AFTER the commit only, carrying whether an adjustment posted.
 */
class CashDiscrepancyService
{
    /** WF-15 step 3 — the closing decision vocabulary (closed). */
    public const CLOSING_DECISIONS = [
        'counting_error',
        'shortage_accepted',
        'excess_identified',
        'further_action_required',
    ];

    /** WF-15 step 3 — the handover-mismatch decision vocabulary (closed). */
    public const MISMATCH_DECISIONS = [
        'counting_error',
        'shortage_accepted',
        'recovered',
        'further_action_required',
    ];

    public function __construct(protected CashLedgerService $ledger) {}

    /**
     * WF-15 for a daily closing — investigate, record, resolve.
     *
     * State guard (`submitted` / `investigating` only), authority
     * (`cash.discrepancy.resolve`), decision + notes validated, then ONE
     * transaction: the closing row locks, the resolution fields are written
     * (the money facts NEVER), every explicit adjustment posts through
     * CashLedgerService (reference `cash_closing`), the audit lands inside;
     * CashClosingDiscrepancyResolved fires after the commit.
     *
     * @param  array<int, array{account: CashAccount|int, amount: float|int|string, reason: string}>|null  $adjustments  explicit, per-account, reasoned — NEVER inferred
     * @return array{0: CashClosing, 1: array<int, CashTransaction>} the resolved closing + the adjustment rows (empty when the resolution is documentation only)
     *
     * @throws CashDiscrepancyException every refusal above, each named
     */
    public function resolveClosing(CashClosing $closing, User $admin, string $decision, string $notes, ?array $adjustments = null): array
    {
        $this->assertResolverAuthorized($admin);
        $this->assertDecision($decision, self::CLOSING_DECISIONS, 'closing');
        $notes = $this->assertNotes($notes, 'closing');
        $specs = $this->normalizeAdjustments($adjustments);

        [$resolved, $rows] = DB::transaction(function () use ($closing, $admin, $decision, $notes, $specs) {
            // (1) The DOCUMENT row locks FIRST; the state is re-verified
            // UNDER the lock (a concurrent resolution wins exactly once).
            $locked = CashClosing::query()->whereKey($closing->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [CashClosing::STATUS_SUBMITTED, CashClosing::STATUS_INVESTIGATING], true)) {
                throw CashDiscrepancyException::closingNotResolvable($locked);
            }

            // (2) The resolution fields ONLY — docs/03 §3.10 defines no
            // resolved_by on cash_closings; the investigator IS the resolver.
            $locked->update([
                'status' => CashClosing::STATUS_RESOLVED,
                'investigated_by' => $admin->id,
                'resolution_notes' => $notes,
                'resolved_at' => now(), // app-side stamp (decision 16)
            ]);

            // (3) The EXPLICIT adjustments, if any — the only place an
            // `adjustment` row for a closing can be born.
            $rows = $this->postAdjustments(
                $specs,
                CashTransaction::REFERENCE_TYPE_CASH_CLOSING,
                (int) $locked->id,
                $admin,
                sprintf('closing #%d (%s, discrepancy %s), decision: %s', $locked->id, $locked->closing_date instanceof \DateTimeInterface ? $locked->closing_date->format('Y-m-d') : (string) $locked->closing_date, number_format((float) $locked->discrepancy, 2), $decision)
            );

            // (4) Audit INSIDE the transaction — a separate entry over the
            // immutable facts (WF-15 post-condition), rolled back with any
            // failed resolution.
            event(new AuditableEvent('cash.discrepancy.resolve', [
                'category' => 'cash',
                'reference_type' => CashTransaction::REFERENCE_TYPE_CASH_CLOSING,
                'reference_id' => $locked->id,
                'new_values' => [
                    'document' => 'cash_closing',
                    'decision' => $decision,
                    'status' => CashClosing::STATUS_RESOLVED,
                    'investigated_by' => $admin->id,
                    'opening_cash' => (float) $locked->opening_cash,
                    'expected_closing_cash' => (float) $locked->expected_closing_cash,
                    'counted_cash' => (float) $locked->counted_cash,
                    'discrepancy' => (float) $locked->discrepancy,
                    'adjustment_count' => count($rows),
                    'adjustments' => $this->adjustmentAudit($specs, $rows),
                ],
                'reason' => $notes,
                'user_id' => $admin->id,
                'branch_id' => (int) $locked->branch_id,
            ]));

            return [$locked, $rows];
        });

        // Domain event AFTER the commit only (ADR-021).
        event(new CashClosingDiscrepancyResolved(
            closingId: (int) $resolved->id,
            resolvedBy: (int) $admin->id,
            discrepancy: (float) $resolved->discrepancy,
            adjustmentPosted: $rows !== [],
        ));

        return [$resolved->fresh(), $rows];
    }

    /**
     * WF-15 for a handover mismatch — the residue's disposition.
     *
     * State guard (`mismatched` only — a pending/matched handover carries
     * no residue; a resolved one is terminal), authority, decision +
     * notes validated, then ONE transaction: the handover row locks, the
     * resolution fields are written (`resolved_by` / `resolved_at` /
     * `resolution_notes` — the entered amounts and confirmation timestamps
     * NEVER), every explicit adjustment posts (reference `cash_handover`),
     * the audit lands inside; CashHandoverMismatchResolved fires after the
     * commit.
     *
     * @param  array<int, array{account: CashAccount|int, amount: float|int|string, reason: string}>|null  $adjustments  explicit, per-account, reasoned — NEVER inferred
     * @return array{0: CashHandover, 1: array<int, CashTransaction>} the resolved handover + the adjustment rows
     *
     * @throws CashDiscrepancyException every refusal above, each named
     */
    public function resolveMismatch(CashHandover $handover, User $admin, string $decision, string $notes, ?array $adjustments = null): array
    {
        $this->assertResolverAuthorized($admin);
        $this->assertDecision($decision, self::MISMATCH_DECISIONS, 'handover mismatch');
        $notes = $this->assertNotes($notes, 'handover mismatch');
        $specs = $this->normalizeAdjustments($adjustments);

        [$resolved, $rows] = DB::transaction(function () use ($handover, $admin, $decision, $notes, $specs) {
            // (1) The DOCUMENT row locks FIRST; the state is re-verified
            // UNDER the lock.
            $locked = CashHandover::query()->whereKey($handover->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CashHandover::STATUS_MISMATCHED) {
                throw CashDiscrepancyException::mismatchNotResolvable($locked);
            }

            // (2) The resolution fields ONLY.
            $locked->update([
                'status' => CashHandover::STATUS_RESOLVED,
                'resolved_by' => $admin->id,
                'resolution_notes' => $notes,
                'resolved_at' => now(), // app-side stamp (decision 16)
            ]);

            // (3) The EXPLICIT adjustments — the only place an `adjustment`
            // row for a handover can be born.
            $rows = $this->postAdjustments(
                $specs,
                CashTransaction::REFERENCE_TYPE_CASH_HANDOVER,
                (int) $locked->id,
                $admin,
                sprintf('handover #%d (entered %s / counted %s, residue %s), decision: %s', $locked->id, number_format((float) $locked->salesperson_entered_amount, 2), number_format((float) $locked->supervisor_entered_amount, 2), number_format((float) $locked->discrepancy_amount, 2), $decision)
            );

            // (4) Audit INSIDE the transaction.
            event(new AuditableEvent('cash.discrepancy.resolve', [
                'category' => 'cash',
                'reference_type' => CashTransaction::REFERENCE_TYPE_CASH_HANDOVER,
                'reference_id' => $locked->id,
                'new_values' => [
                    'document' => 'cash_handover',
                    'decision' => $decision,
                    'status' => CashHandover::STATUS_RESOLVED,
                    'resolved_by' => $admin->id,
                    'salesperson_entered_amount' => (float) $locked->salesperson_entered_amount,
                    'supervisor_entered_amount' => (float) $locked->supervisor_entered_amount,
                    'discrepancy_amount' => (float) $locked->discrepancy_amount,
                    'adjustment_count' => count($rows),
                    'adjustments' => $this->adjustmentAudit($specs, $rows),
                ],
                'reason' => $notes,
                'user_id' => $admin->id,
                'branch_id' => (int) $locked->branch_id,
            ]));

            return [$locked, $rows];
        });

        // Domain event AFTER the commit only (ADR-021).
        event(new CashHandoverMismatchResolved(
            handoverId: (int) $resolved->id,
            resolvedBy: (int) $admin->id,
            discrepancyAmount: (float) $resolved->discrepancy_amount,
            adjustmentPosted: $rows !== [],
        ));

        return [$resolved->fresh(), $rows];
    }

    /*
    |--------------------------------------------------------------------------
    | Adjustments — the ONLY birthplace of the type
    |--------------------------------------------------------------------------
    */

    /**
     * Validate and normalize the explicit adjustment specs BEFORE the
     * transaction: every spec must name an existing account, a signed
     * non-zero amount and a reason. Nothing is inferred, nothing defaulted.
     *
     * @param  array<int, mixed>|null  $adjustments
     * @return array<int, array{account: CashAccount, amount: float, reason: string}>
     */
    protected function normalizeAdjustments(?array $adjustments): array
    {
        if ($adjustments === null || $adjustments === []) {
            return [];
        }

        $specs = [];

        foreach ($adjustments as $index => $spec) {
            if (! is_array($spec)) {
                throw CashDiscrepancyException::adjustmentShape();
            }

            $account = $spec['account'] ?? null;

            if ($account instanceof CashAccount) {
                $resolved = CashAccount::query()->find($account->id);
            } elseif (is_numeric($account)) {
                $resolved = CashAccount::query()->find((int) $account);
            } else {
                $resolved = null;
            }

            if ($resolved === null) {
                throw CashDiscrepancyException::adjustmentAccountMissing((int) $index);
            }

            $amount = $spec['amount'] ?? null;

            if (! is_numeric($amount)) {
                throw CashDiscrepancyException::adjustmentAmountInvalid($amount, (int) $index);
            }

            $amount = round((float) $amount, 2);

            if ($amount === 0.0) {
                throw CashDiscrepancyException::adjustmentAmountInvalid($amount, (int) $index);
            }

            $reason = trim((string) ($spec['reason'] ?? ''));

            if ($reason === '') {
                throw CashDiscrepancyException::adjustmentReasonRequired((int) $index);
            }

            $specs[] = ['account' => $resolved, 'amount' => $amount, 'reason' => $reason];
        }

        return $specs;
    }

    /**
     * Post the validated specs through the ONE ledger writer — inside the
     * caller's transaction, after the document lock, with the admin as the
     * actor and the resolution as the reference.
     *
     * @param  array<int, array{account: CashAccount, amount: float, reason: string}>  $specs
     * @return array<int, CashTransaction>
     */
    protected function postAdjustments(array $specs, string $referenceType, int $referenceId, User $admin, string $context): array
    {
        $rows = [];

        foreach ($specs as $spec) {
            $rows[] = $this->ledger->post(
                $spec['account'],
                CashTransaction::TYPE_ADJUSTMENT,
                $spec['amount'],
                $referenceType,
                $referenceId,
                $admin,
                sprintf('Discrepancy resolution — %s — %s', $context, $spec['reason'])
            );
        }

        return $rows;
    }

    /**
     * The audit's adjustment lines — account, signed amount, the admin's
     * reason and the ledger row each spec produced.
     *
     * @param  array<int, array{account: CashAccount, amount: float, reason: string}>  $specs
     * @param  array<int, CashTransaction>  $rows
     * @return array<int, array<string, mixed>>
     */
    protected function adjustmentAudit(array $specs, array $rows): array
    {
        $lines = [];

        foreach ($specs as $index => $spec) {
            $row = $rows[$index] ?? null;

            $lines[] = [
                'account_id' => (int) $spec['account']->id,
                'account_type' => (string) $spec['account']->account_type,
                'amount' => $spec['amount'],
                'reason' => $spec['reason'],
                'transaction_id' => $row?->id,
                'balance_after' => $row !== null ? (float) $row->balance_after : null,
            ];
        }

        return $lines;
    }

    /*
    |--------------------------------------------------------------------------
    | Guards
    |--------------------------------------------------------------------------
    */

    /** WF-15's participant is the Main Branch Admin ONLY (ADR-009). */
    protected function assertResolverAuthorized(User $admin): void
    {
        if (! $admin->can('cash.discrepancy.resolve')) {
            throw CashDiscrepancyException::unauthorized($admin);
        }
    }

    /**
     * @param  array<int, string>  $allowed
     */
    protected function assertDecision(string $decision, array $allowed, string $kind): void
    {
        if (! in_array($decision, $allowed, true)) {
            throw CashDiscrepancyException::unknownDecision($decision, $kind, $allowed);
        }
    }

    protected function assertNotes(string $notes, string $kind): string
    {
        $notes = trim($notes);

        if ($notes === '') {
            throw CashDiscrepancyException::notesRequired($kind);
        }

        return $notes;
    }
}
