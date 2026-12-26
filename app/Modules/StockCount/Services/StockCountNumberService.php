<?php

namespace App\Modules\StockCount\Services;

use App\Modules\Organization\Models\FiscalYear;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Concurrency-safe stock-count number generation (Session 7.1 — docs/25
 * §Session 7.1 deliverable 2; the ReturnNumberService pattern verbatim).
 *
 * Format: CNT-{YY}-{NNNNN}  (e.g. CNT-27-00001).
 *
 * The count is a "NOW" document (decision 9): the FY is resolved by the
 * 7.2 caller as the ACTIVE fiscal year at initiation — a count is never
 * back-dated into a closed year; a closed FY refuses BY NAME (the
 * ExpenseNumberService precedent).
 *
 * Uses pg_advisory_xact_lock (transaction-scoped) with a lock-key offset
 * distinct from every other advisory-lock user. THE FULL OFFSET REGISTRY
 * (one row per number-generation concern — claim a new offset here when
 * adding a service, and record it in the session's commit message):
 *
 *   9000000  FiscalYearService          — garment serial allocation
 *   9000001  SaleNumberService          — INV-YY-NNNNN
 *   9000002  TransferNumberService      — TR-YY-NNNNN
 *   9000003  OnlineOrderNumberService   — ORD-YY-NNNNN
 *   9000004  CourierSettlementNumberService — CS-YY-NNNNN
 *   9000005  ReturnNumberService        — RET-YY-NNNNN
 *   9000006  DamageReportNumberService  — DMG-YY-NNNNN
 *   9000007  ExpenseNumberService       — EXP-YY-NNNNN
 *   9000008  SupplierPaymentNumberService — SPAY-YY-NNNNN
 *   9000009  StockCountNumberService    — CNT-YY-NNNNN  (THIS SERVICE)
 *
 * This service uses 9000009 + fiscal_year_id — the offset reserved for
 * stock counts since the Phase 7 plan (docs/25 §3.4 naming conventions,
 * where the full post-phase registry is recorded). The lock serializes
 * count-number generation across concurrent initiations.
 *
 * MUST be called inside a DB transaction (the lock is transaction-scoped
 * and released on commit/rollback). Session 7.1 wires the service and
 * tests it; the first business caller is StockCountService (Session 7.2).
 *
 * Adjustments and recoveries carry NO number (docs/03 gives them no number
 * column — decision 9): they reference the count, the line or the missing
 * movement.
 */
class StockCountNumberService
{
    /**
     * Lock-key offset to avoid colliding with other advisory-lock users —
     * see the registry in the class docblock (9000000-9000008 taken;
     * 9000009 is this service — the next free offset, never reused).
     */
    public const LOCK_OFFSET = 9000009;

    public const DOC_TYPE = 'stock_count';

    public const PREFIX = 'CNT';

    /**
     * The closed-FY refusal, named (decision 9 — the
     * ExpenseNumberService precedent). PUBLIC so the 7.2 initiate can fire
     * it BEFORE its transaction (the ExpenseService pattern — the refusal
     * lands before any row is written or any lock is taken).
     */
    public function assertOpen(FiscalYear $fiscalYear): void
    {
        if ($fiscalYear->is_closed) {
            throw ValidationException::withMessages([
                'fiscal_year' => __('Cannot generate stock count numbers for a closed fiscal year (:name). A count is a "now" document — it is initiated in the ACTIVE fiscal year, never back-dated (docs/25 §3.7 decision 9).', [
                    'name' => $fiscalYear->name,
                ]),
            ]);
        }
    }

    /**
     * Generate the next stock-count number for the given fiscal year.
     *
     * Acquires a transaction-scoped advisory lock, increments the
     * document_sequences counter, and returns the formatted number.
     *
     * @throws ValidationException if the fiscal year is closed
     */
    public function generateNextCountNumber(FiscalYear $fiscalYear): string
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

        // Increment and read back: the counter advances strictly across
        // committed transactions.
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
