<?php

namespace App\Modules\Expenses\Services;

use App\Modules\Organization\Models\FiscalYear;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Concurrency-safe EXPENSE number generation (Session 6.5 — WF-22 step 4,
 * docs/23 §Session 6.5 deliverable 2; the ReturnNumberService pattern
 * verbatim).
 *
 * Format: EXP-{YY}-{NNNNN}  (e.g. EXP-25-00001) — FY-scoped, restarting
 * each July (the fiscal year Jul 1 – Jun 30; serials `YY-NNNNN`). The fiscal
 * year is resolved by the expense's BUSINESS date (`expense_date`), never
 * by "today": numbering against a closed FY is structurally impossible —
 * the number service refuses a closed FY with the named message (the sales
 * precedent, docs/23 §3.7 decision 15).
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
 *   9000007  ExpenseNumberService            — EXP-YY-NNNNN  (THIS SERVICE, 6.5)
 *   9000008  SupplierPaymentNumberService    — SPAY-YY-NNNNN (reserved for 6.6 —
 *                                              docs/23 §3.4; never reuse an offset)
 *
 * This service uses 9000007 + fiscal_year_id. The lock serializes EXP number
 * generation across concurrent submissions (the counter lives in
 * document_sequences, doc_type 'expense').
 *
 * MUST be called inside a DB transaction (the lock is transaction-scoped
 * and released on commit/rollback).
 */
class ExpenseNumberService
{
    public const LOCK_OFFSET = 9000007;

    public const DOC_TYPE = 'expense';

    public const PREFIX = 'EXP';

    /**
     * The closed-FY gate, shared by the submit (which fires it BEFORE any
     * file is stored or row written) and the generator itself.
     *
     * @throws ValidationException if the fiscal year is closed (the named
     *                             refusal — the same rule the sale/return/
     *                             settlement numberers apply)
     */
    public function assertOpen(FiscalYear $fiscalYear): void
    {
        if ($fiscalYear->is_closed) {
            throw ValidationException::withMessages([
                'fiscal_year' => __('Cannot generate expense numbers for a closed fiscal year (:name). Book the expense in an open fiscal year, or document it outside the ledger.', ['name' => $fiscalYear->name]),
            ]);
        }
    }

    /**
     * Generate the next expense number for the given fiscal year.
     *
     * Acquires a transaction-scoped advisory lock, increments the
     * document_sequences counter, and returns the formatted number.
     *
     * @throws ValidationException if the fiscal year is closed (assertOpen)
     */
    public function generateNextExpenseNumber(FiscalYear $fiscalYear): string
    {
        $this->assertOpen($fiscalYear);

        $lockKey = self::LOCK_OFFSET + $fiscalYear->id;

        DB::statement('SELECT pg_advisory_xact_lock(?)', [$lockKey]);

        // Upsert the per-fiscal-year counter row and increment it inside this
        // transaction. The advisory lock guarantees no concurrent increment.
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
