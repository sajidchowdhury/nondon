<?php

namespace App\Modules\Courier\Services;

use App\Modules\Organization\Models\FiscalYear;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Concurrency-safe courier settlement number generation (Session 4.8).
 *
 * Format: CS-{YY}-{NNNNN}  (e.g. CS-25-00001).
 *
 * Uses pg_advisory_xact_lock (transaction-scoped) with a lock-key offset
 * distinct from FiscalYearService's garment-serial lock (9000000),
 * SaleNumberService (9000001), TransferNumberService (9000002) and
 * OnlineOrderNumberService (9000003): this service uses 9000004 +
 * fiscal_year_id — the offset reserved for courier settlements since the
 * Phase 4 plan (docs/17 §3.4 naming conventions). The lock serializes
 * number generation across concurrent settlement confirmations.
 *
 * MUST be called inside a DB transaction (the lock is transaction-scoped
 * and released on commit/rollback) — CourierSettlementService::
 * confirmSettlement() is the only caller.
 */
class CourierSettlementNumberService
{
    /**
     * Lock-key offset to avoid colliding with other advisory-lock users:
     * FiscalYearService 9000000, SaleNumberService 9000001,
     * TransferNumberService 9000002, OnlineOrderNumberService 9000003.
     */
    public const LOCK_OFFSET = 9000004;

    public const DOC_TYPE = 'courier_settlement';

    public const PREFIX = 'CS';

    /**
     * Generate the next courier-settlement number for the given fiscal year.
     *
     * Acquires a transaction-scoped advisory lock, increments the
     * document_sequences counter, and returns the formatted number.
     *
     * @throws ValidationException if the fiscal year is closed
     */
    public function generateNextSettlementNumber(FiscalYear $fiscalYear): string
    {
        if ($fiscalYear->is_closed) {
            throw ValidationException::withMessages([
                'fiscal_year' => __('Cannot generate courier settlement numbers for a closed fiscal year.'),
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
