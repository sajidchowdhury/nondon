<?php

namespace App\Modules\Purchasing\Services;

use App\Modules\Organization\Models\FiscalYear;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Concurrency-safe SUPPLIER PAYMENT number generation (Session 6.6 —
 * WF-23 step 6, docs/23 §Session 6.6 deliverable 1; the ReturnNumberService
 * pattern verbatim).
 *
 * Format: SPAY-{YY}-{NNNNN}  (e.g. SPAY-26-00001) — FY-scoped, restarting
 * each July. The fiscal year is resolved by the payment's BUSINESS date
 * (`payment_date`), never by "today": numbering against a closed FY is
 * structurally impossible — refused with the named message (docs/23 §3.7
 * decision 15). Credit notes (negative amounts) carry the SAME number series
 * — a credit note IS a payment document (decision 11).
 *
 * Uses pg_advisory_xact_lock (transaction-scoped) with a lock-key offset
 * distinct from every other advisory-lock user. THE FULL OFFSET REGISTRY
 * (one row per number-generation concern — claim a new offset here when
 * adding a service, and record it in the session's commit message):
 *
 *   9000000  FiscalYearService               — garment serial allocation
 *   9000001  SaleNumberService               — INV-YY-NNNNN
 *   9000002  TransferNumberService           — TR-YY-NNNNN
 *   9000003  OnlineOrderNumberService        — ORD-YY-NNNNN
 *   9000004  CourierSettlementNumberService  — CS-YY-NNNNN
 *   9000005  ReturnNumberService             — RET-YY-NNNNN
 *   9000006  DamageReportNumberService       — DMG-YY-NNNNN
 *   9000007  ExpenseNumberService            — EXP-YY-NNNNN  (6.5)
 *   9000008  SupplierPaymentNumberService    — SPAY-YY-NNNNN (THIS SERVICE, 6.6)
 *
 * This service uses 9000008 + fiscal_year_id. The lock serializes SPAY number
 * generation across concurrent recordings (the counter lives in
 * document_sequences, doc_type 'supplier_payment').
 *
 * MUST be called inside a DB transaction (the lock is transaction-scoped
 * and released on commit/rollback).
 */
class SupplierPaymentNumberService
{
    public const LOCK_OFFSET = 9000008;

    public const DOC_TYPE = 'supplier_payment';

    public const PREFIX = 'SPAY';

    /**
     * The closed-FY gate, shared by the record (which fires it BEFORE any
     * row is written) and the generator itself.
     *
     * @throws ValidationException if the fiscal year is closed (the named
     *                             refusal — the same rule the other numberers
     *                             apply)
     */
    public function assertOpen(FiscalYear $fiscalYear): void
    {
        if ($fiscalYear->is_closed) {
            throw ValidationException::withMessages([
                'fiscal_year' => __('Cannot generate supplier payment numbers for a closed fiscal year (:name). Book the payment in an open fiscal year.', ['name' => $fiscalYear->name]),
            ]);
        }
    }

    /**
     * Generate the next supplier payment number for the given fiscal year.
     *
     * Acquires a transaction-scoped advisory lock, increments the
     * document_sequences counter, and returns the formatted number.
     *
     * @throws ValidationException if the fiscal year is closed (assertOpen)
     */
    public function generateNextPaymentNumber(FiscalYear $fiscalYear): string
    {
        $this->assertOpen($fiscalYear);

        $lockKey = self::LOCK_OFFSET + $fiscalYear->id;

        DB::statement('SELECT pg_advisory_xact_lock(?)', [$lockKey]);

        DB::table('document_sequences')->updateOrInsert(
            [
                'fiscal_year_id' => $fiscalYear->id,
                'doc_type' => self::DOC_TYPE,
            ],
            [
                'updated_at' => now(),
            ]
        );

        DB::table('document_sequences')
            ->where('fiscal_year_id', $fiscalYear->id)
            ->where('doc_type', self::DOC_TYPE)
            ->increment('current_seq');

        $seq = (int) DB::table('document_sequences')
            ->where('fiscal_year_id', $fiscalYear->id)
            ->where('doc_type', self::DOC_TYPE)
            ->value('current_seq');

        return self::PREFIX.'-'.$fiscalYear->serial_prefix.'-'.str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
    }
}
