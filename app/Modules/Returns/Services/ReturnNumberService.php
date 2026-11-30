<?php

namespace App\Modules\Returns\Services;

use App\Modules\Organization\Models\FiscalYear;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Concurrency-safe return number generation (Session 5.1).
 *
 * Format: RET-{YY}-{NNNNN}  (e.g. RET-25-00001).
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
 *   9000005  ReturnNumberService        — RET-YY-NNNNN  (THIS SERVICE)
 *   9000006  DamageReportNumberService  — DMG-YY-NNNNN
 *
 * This service uses 9000005 + fiscal_year_id — the offset reserved for
 * returns since the Phase 5 plan (docs/19 §3.4 naming conventions, which
 * also records 9000006 for damage reports). The lock serializes return
 * number generation across concurrent WF-10/WF-11 initiations.
 *
 * MUST be called inside a DB transaction (the lock is transaction-scoped
 * and released on commit/rollback). Session 5.1 wires the service and
 * tests it; the first business caller is ReturnService (Session 5.4).
 */
class ReturnNumberService
{
    /**
     * Lock-key offset to avoid colliding with other advisory-lock users —
     * see the registry in the class docblock (9000000-9000004 taken;
     * 9000005 is this service; 9000006 is DamageReportNumberService).
     */
    public const LOCK_OFFSET = 9000005;

    public const DOC_TYPE = 'return';

    public const PREFIX = 'RET';

    /**
     * Generate the next return number for the given fiscal year.
     *
     * Acquires a transaction-scoped advisory lock, increments the
     * document_sequences counter, and returns the formatted number.
     *
     * @throws ValidationException if the fiscal year is closed
     */
    public function generateNextReturnNumber(FiscalYear $fiscalYear): string
    {
        if ($fiscalYear->is_closed) {
            throw ValidationException::withMessages([
                'fiscal_year' => __('Cannot generate return numbers for a closed fiscal year.'),
            ]);
        }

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
