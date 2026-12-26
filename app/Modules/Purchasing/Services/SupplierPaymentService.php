<?php

namespace App\Modules\Purchasing\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Cash\Exceptions\CashClosingException;
use App\Modules\Cash\Models\CashAccount;
use App\Modules\Cash\Models\CashTransaction;
use App\Modules\Cash\Services\CashLedgerService;
use App\Modules\Cash\Services\CashQueryService;
use App\Modules\DamagedStock\Models\DamageReport;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Services\FiscalYearService;
use App\Modules\Purchasing\Events\SupplierPaymentConfirmed;
use App\Modules\Purchasing\Events\SupplierPaymentReversed;
use App\Modules\Purchasing\Exceptions\SupplierPaymentException;
use App\Modules\Purchasing\Models\Purchase;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Sales\Models\PaymentMethod;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * SupplierPaymentService — WF-23 as a service (docs/23 §Session 6.6, §3.7
 * decisions 10-11, ADR-030). Lives in Purchasing: the token's own module
 * (decision 2 — no third module skeleton). NO UI — 6.8 builds it.
 *
 * THE SUPPLIER-MONEY LOOP (decision 10 — the phase's biggest cross-cutting
 * change): the supplier's outstanding balance finally has two writers.
 * Receiving ACCRUES it (ReceivingService: Σ received × unit_cost under the
 * supplier row lock — goods in ≠ cash out, NO cash row); a confirmed payment
 * SETTLES it (`outstanding_balance -= |amount|` under the supplier row lock,
 * plus ONE `supplier_payment` DEBIT on the MAIN branch cash account — the
 * physical money leaves Main Branch, where the admin pays). A reversal is
 * the append-only counter-row: the opposite `supplier_payment` ledger row
 * referencing the original, the outstanding restored, the original's status
 * flipped to `reversed` with its reason — never edited or deleted (WF-23
 * step 9). No floor check on the balance: a NEGATIVE balance means the
 * supplier owes US — which a credit note produces deliberately (decision
 * 10b) and which the duplicate-detection flag + admin review catch when a
 * payment causes it by mistake.
 *
 * CREDIT NOTES (decision 11): a NEGATIVE-amount payment settles a supplier
 * return (the damaged goods the supplier took back — linked to a
 * damage_report, the Phase 5 hand-off) with NO speculative credit_notes
 * table and NO cash row (no money physically moves). Confirm subtracts
 * |amount| from what we owe — the SAME direction as a payment: a supplier
 * return settles what we owe too, and when the credit exceeds the balance
 * the balance goes negative (the supplier owes us). The plan's Session 6.6
 * deliverable wording ("outstanding -= amount → increases") was a sign slip
 * against decisions 10b/11 — corrected in docs/23's execution notes and
 * ADR-030, asserted direction-exact by the tests.
 *
 * DUPLICATE DETECTION (WF-23 step 8) FLAGS, never blocks: at record time a
 * CONFIRMED payment with the same (supplier, amount, payment_date) sets the
 * new row's `needs_review` flag and is returned alongside — two legitimate
 * same-day installments must still work (decision 10). The PARTIAL index
 * idx_supplier_payments_dup_check backs the lookup.
 *
 * THE LOCK DISCIPLINE (the global ordering): the PAYMENT document row locks
 * first with its state re-verified under the lock (exactly one confirm /
 * one reversal per payment), then the SUPPLIER row (the money row shared
 * with the receiving accrual — the two writers serialize on it, proven by
 * the two-connection race), then the ledger writer locks the cash account.
 *
 * EVENT + AUDIT DISCIPLINE (ADR-021): `supplier.payment.record` /
 * `supplier.payment.confirm` / `supplier.payment.reverse` land INSIDE their
 * transactions; SupplierPaymentConfirmed / SupplierPaymentReversed dispatch
 * AFTER the commit only.
 */
class SupplierPaymentService
{
    public function __construct(
        protected SupplierPaymentNumberService $numbers,
        protected FiscalYearService $fiscalYears,
        protected CashLedgerService $ledger,
        protected CashQueryService $queries,
    ) {}

    /**
     * WF-23 steps 1-6 — record a payment draft (a credit note when the
     * amount is negative).
     *
     * @param  int|null  $damageReportId  the credit-note linkage (negative amounts only; optional)
     * @return array{payment: SupplierPayment, possible_duplicate: SupplierPayment|null}
     *
     * @throws SupplierPaymentException every refusal above, each named
     * @throws ValidationException the closed-FY refusal (the numberer's named message)
     */
    public function record(User $admin, Supplier $supplier, ?Purchase $purchase, float $amount, string $paymentMethod, string $paymentDate, ?string $referenceNumber = null, ?string $notes = null, ?int $damageReportId = null): array
    {
        if (! $admin->can('supplier.payment.record')) {
            throw SupplierPaymentException::unauthorized($admin);
        }

        $amount = round($amount, 2);

        if ($amount === 0.0) {
            throw SupplierPaymentException::invalidAmount($amount);
        }

        $method = PaymentMethod::findByName($paymentMethod);

        if ($method === null) {
            throw SupplierPaymentException::unknownMethod($paymentMethod);
        }

        if (! $method->is_active) {
            throw SupplierPaymentException::methodInactive($paymentMethod);
        }

        $referenceNumber = trim((string) $referenceNumber);
        $referenceNumber = $referenceNumber === '' ? null : $referenceNumber;

        if ($method->requires_reference && $referenceNumber === null) {
            throw SupplierPaymentException::referenceRequired($paymentMethod);
        }

        $date = $this->parsePaymentDate($paymentDate);

        $fiscalYear = $this->fiscalYears->findContainingDate($date);

        if ($fiscalYear === null) {
            throw SupplierPaymentException::noFiscalYear($paymentDate);
        }

        $this->numbers->assertOpen($fiscalYear);

        if ($purchase !== null && (int) $purchase->supplier_id !== (int) $supplier->id) {
            throw SupplierPaymentException::purchaseSupplierMismatch((int) $purchase->id, (int) $supplier->id);
        }

        // The damage-report linkage is the CREDIT NOTE'S (decision 11).
        if ($damageReportId !== null) {
            if ($amount > 0 || DamageReport::query()->whereKey($damageReportId)->doesntExist()) {
                throw SupplierPaymentException::damageReportMismatch($damageReportId, $amount > 0);
            }
        }

        $notes = trim((string) $notes);
        $notes = $notes === '' ? null : $notes;

        [$payment, $duplicate] = DB::transaction(function () use ($admin, $supplier, $purchase, $amount, $paymentMethod, $referenceNumber, $date, $notes, $damageReportId, $fiscalYear) {
            $number = $this->numbers->generateNextPaymentNumber($fiscalYear);

            // WF-23 step 8 — duplicate detection FLAGS, never blocks: the
            // most recent CONFIRMED payment with the same (supplier, amount,
            // payment_date) marks this row for admin review.
            $duplicate = SupplierPayment::query()
                ->where('supplier_id', $supplier->id)
                ->where('amount', $amount)
                ->whereDate('payment_date', $date->toDateString())
                ->where('status', SupplierPayment::STATUS_CONFIRMED)
                ->orderByDesc('id')
                ->first();

            $payment = SupplierPayment::create([
                'payment_number' => $number,
                'supplier_id' => $supplier->id,
                'purchase_id' => $purchase?->id,
                'amount' => $amount,
                'payment_method' => $paymentMethod,
                'reference_number' => $referenceNumber,
                'payment_date' => $date->toDateString(),
                'recorded_by' => $admin->id,
                'status' => SupplierPayment::STATUS_DRAFT,
                'notes' => $notes,
                'created_at' => now(), // app-side stamp (decision 16)
                'needs_review' => $duplicate !== null,
                'damage_report_id' => $damageReportId,
            ]);

            event(new AuditableEvent('supplier.payment.record', [
                'category' => 'purchasing',
                'reference_type' => CashTransaction::REFERENCE_TYPE_SUPPLIER_PAYMENT,
                'reference_id' => $payment->id,
                'new_values' => [
                    'payment_number' => $number,
                    'supplier_id' => $supplier->id,
                    'purchase_id' => $purchase?->id,
                    'amount' => $amount,
                    'kind' => $amount < 0 ? 'credit_note' : 'payment',
                    'damage_report_id' => $damageReportId,
                    'payment_method' => $paymentMethod,
                    'payment_date' => $date->toDateString(),
                    'fiscal_year_id' => $fiscalYear->id,
                    'status' => SupplierPayment::STATUS_DRAFT,
                    'needs_review' => $duplicate !== null,
                    'possible_duplicate_of' => $duplicate?->id,
                ],
                'reason' => $notes,
                'user_id' => $admin->id,
            ]));

            return [$payment, $duplicate];
        });

        return ['payment' => $payment->fresh(), 'possible_duplicate' => $duplicate];
    }

    /**
     * WF-23 step 7 — confirm: the outstanding settles by |amount| (payment
     * AND credit note alike); a positive payment additionally debits the
     * MAIN branch cash account through the ONE ledger writer.
     *
     * @return array{payment: SupplierPayment, cash_row: CashTransaction|null, outstanding_after: float}
     *
     * @throws SupplierPaymentException every refusal above, each named
     */
    public function confirm(SupplierPayment $payment, User $admin): array
    {
        $this->assertAuthorized($admin);

        [$confirmed, $cashRow, $outstandingAfter] = DB::transaction(function () use ($payment, $admin) {
            // (1) The PAYMENT document row locks FIRST; the state is
            // re-verified UNDER the lock (exactly one confirm).
            $locked = SupplierPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== SupplierPayment::STATUS_DRAFT) {
                throw SupplierPaymentException::notDraft($locked);
            }

            $amount = round((float) $locked->amount, 2);
            $magnitude = abs($amount);

            // (2) The SUPPLIER row locks (the money row shared with the
            // receiving accrual) — the settlement reads the serialized truth.
            $supplier = Supplier::query()->whereKey($locked->supplier_id)->lockForUpdate()->firstOrFail();

            $outstandingBefore = round((float) $supplier->outstanding_balance, 2);

            $cashRow = null;

            if ($amount > 0) {
                // (3) THE MONEY — payments are made by the Main Branch Admin:
                // ONE `supplier_payment` DEBIT on the Main Branch cash account
                // (the account locks inside the writer, after the documents
                // and the supplier). Not balance-gated (ADR-025).
                $mainAccount = $this->mainBranchAccount();

                $cashRow = $this->ledger->post(
                    $mainAccount,
                    CashTransaction::TYPE_SUPPLIER_PAYMENT,
                    -$magnitude,
                    CashTransaction::REFERENCE_TYPE_SUPPLIER_PAYMENT,
                    $locked->id,
                    $admin,
                    sprintf('Supplier payment %s to %s via %s%s', $locked->payment_number, $supplier->name, $locked->payment_method, $locked->reference_number !== null ? ' ('.$locked->reference_number.')' : '')
                );
            }

            // (4) The settlement — |amount| leaves what we owe, for BOTH kinds
            // (a credit note settles a supplier return the same way; the
            // balance may go negative — the supplier owes us, decision 10b).
            $supplier->decrement('outstanding_balance', $magnitude);
            $supplier->refresh();

            $outstandingAfter = round((float) $supplier->outstanding_balance, 2);

            // (5) The confirmation facts, written ONCE.
            $locked->update([
                'status' => SupplierPayment::STATUS_CONFIRMED,
                'confirmed_by' => $admin->id,
                'confirmed_at' => now(), // app-side stamp (decision 16)
            ]);

            // (6) Audit INSIDE the transaction.
            event(new AuditableEvent('supplier.payment.confirm', [
                'category' => 'purchasing',
                'reference_type' => CashTransaction::REFERENCE_TYPE_SUPPLIER_PAYMENT,
                'reference_id' => $locked->id,
                'new_values' => [
                    'payment_number' => $locked->payment_number,
                    'kind' => $amount < 0 ? 'credit_note' : 'payment',
                    'amount' => $amount,
                    'status' => SupplierPayment::STATUS_CONFIRMED,
                    'confirmed_by' => $admin->id,
                    'supplier_id' => $supplier->id,
                    'outstanding_before' => $outstandingBefore,
                    'outstanding_after' => $outstandingAfter,
                    'cash_row_id' => $cashRow?->id,
                    'balance_after' => $cashRow !== null ? (float) $cashRow->balance_after : null,
                    'damage_report_id' => $locked->damage_report_id,
                ],
                'reason' => $locked->notes,
                'user_id' => $admin->id,
            ]));

            return [$locked, $cashRow, $outstandingAfter];
        });

        event(new SupplierPaymentConfirmed(
            paymentId: (int) $confirmed->id,
            paymentNumber: $confirmed->payment_number,
            supplierId: (int) $confirmed->supplier_id,
            amount: (float) $confirmed->amount,
            confirmedBy: (int) $admin->id,
            cashPosted: $cashRow !== null,
        ));

        return ['payment' => $confirmed->fresh(), 'cash_row' => $cashRow, 'outstanding_after' => $outstandingAfter];
    }

    /**
     * WF-23 step 9 — reverse a confirmed payment: the append-only ledger
     * counter-row (a payment's cash leg reverses with an opposite
     * `supplier_payment` row referencing the original; a credit note had no
     * cash leg), the outstanding restored the opposite way, the original's
     * status flipped to `reversed` with its reason — never edited or
     * deleted.
     *
     * @return array{payment: SupplierPayment, counter_row: CashTransaction|null, outstanding_after: float}
     *
     * @throws SupplierPaymentException every refusal above, each named
     */
    public function reverse(SupplierPayment $payment, User $admin, string $reason): array
    {
        $this->assertAuthorized($admin);

        $reason = trim($reason);

        if ($reason === '') {
            throw SupplierPaymentException::reversalReasonRequired();
        }

        [$reversed, $counterRow, $outstandingAfter] = DB::transaction(function () use ($payment, $admin, $reason) {
            // (1) The PAYMENT document row locks FIRST; the state is
            // re-verified UNDER the lock (exactly one reversal).
            $locked = SupplierPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== SupplierPayment::STATUS_CONFIRMED) {
                throw SupplierPaymentException::notConfirmed($locked);
            }

            $amount = round((float) $locked->amount, 2);
            $magnitude = abs($amount);

            // (2) The SUPPLIER row locks — the restore reads the serialized truth.
            $supplier = Supplier::query()->whereKey($locked->supplier_id)->lockForUpdate()->firstOrFail();

            $outstandingBefore = round((float) $supplier->outstanding_balance, 2);

            $counterRow = null;

            if ($amount > 0) {
                // (3) The cash leg reverses with the OPPOSITE ledger row — a
                // CREDIT of the same magnitude on the Main Branch account,
                // referencing the reversed payment. The ledger is append-only.
                $mainAccount = $this->mainBranchAccount();

                $counterRow = $this->ledger->post(
                    $mainAccount,
                    CashTransaction::TYPE_SUPPLIER_PAYMENT,
                    $magnitude,
                    CashTransaction::REFERENCE_TYPE_SUPPLIER_PAYMENT,
                    $locked->id,
                    $admin,
                    sprintf('Reversal of supplier payment %s (%s) — %s', $locked->payment_number, $supplier->name, $reason)
                );
            }

            // (4) The outstanding restores the OPPOSITE of what the confirm
            // did — and confirm subtracts |amount| for BOTH kinds (a payment
            // settles what we owe; a credit note settles a supplier return
            // the same way), so the reversal ADDS |amount| back for both:
            // a payment's settlement comes back (we owe it again), a credit
            // note's reduction is undone (we owe the returned goods' value
            // again until the return is re-booked).
            $supplier->increment('outstanding_balance', $magnitude);
            $supplier->refresh();

            $outstandingAfter = round((float) $supplier->outstanding_balance, 2);

            // (5) The original row: status + reason ONLY — amount, method,
            // date, reference and links are never touched.
            $locked->update([
                'status' => SupplierPayment::STATUS_REVERSED,
                'reversal_reason' => $reason,
            ]);

            event(new AuditableEvent('supplier.payment.reverse', [
                'category' => 'purchasing',
                'reference_type' => CashTransaction::REFERENCE_TYPE_SUPPLIER_PAYMENT,
                'reference_id' => $locked->id,
                'new_values' => [
                    'payment_number' => $locked->payment_number,
                    'kind' => $amount < 0 ? 'credit_note' : 'payment',
                    'original_amount' => $amount,
                    'status' => SupplierPayment::STATUS_REVERSED,
                    'reversed_by' => $admin->id,
                    'counter_row_id' => $counterRow?->id,
                    'counter_amount' => $counterRow !== null ? (float) $counterRow->amount : null,
                    'balance_after' => $counterRow !== null ? (float) $counterRow->balance_after : null,
                    'outstanding_before' => $outstandingBefore,
                    'outstanding_after' => $outstandingAfter,
                ],
                'reason' => $reason,
                'user_id' => $admin->id,
            ]));

            return [$locked, $counterRow, $outstandingAfter];
        });

        event(new SupplierPaymentReversed(
            paymentId: (int) $reversed->id,
            paymentNumber: $reversed->payment_number,
            counterRowId: $counterRow?->id,
            amount: (float) $reversed->amount,
            reversedBy: (int) $admin->id,
        ));

        return ['payment' => $reversed->fresh(), 'counter_row' => $counterRow, 'outstanding_after' => $outstandingAfter];
    }

    /*
    |--------------------------------------------------------------------------
    | Guards
    |--------------------------------------------------------------------------
    */

    protected function assertAuthorized(User $admin): void
    {
        if (! $admin->can('supplier.payment.record')) {
            throw SupplierPaymentException::unauthorized($admin);
        }
    }

    /** A real calendar day, in application time; a payment has not happened in the future. */
    protected function parsePaymentDate(string $paymentDate): Carbon
    {
        try {
            $date = Carbon::createFromFormat('Y-m-d', $paymentDate, config('app.timezone'));
        } catch (\Exception) {
            throw SupplierPaymentException::invalidPaymentDate($paymentDate);
        }

        if ($date === false || $date->format('Y-m-d') !== $paymentDate) {
            throw SupplierPaymentException::invalidPaymentDate($paymentDate);
        }

        if ($date->copy()->startOfDay()->gt(now()->startOfDay())) {
            throw SupplierPaymentException::futurePaymentDate($paymentDate);
        }

        return $date;
    }

    /**
     * The Main Branch's cash account — where supplier payments physically
     * leave from (the admin pays from Main; decision 10b). The 6.4 one
     * definition of "the closing account"; resolve, never create.
     */
    protected function mainBranchAccount(): CashAccount
    {
        $main = Branch::query()->where('type', 'main')->firstOrFail();

        try {
            return $this->queries->closingAccountFor($main);
        } catch (CashClosingException) {
            throw SupplierPaymentException::mainAccountMissing();
        }
    }
}
