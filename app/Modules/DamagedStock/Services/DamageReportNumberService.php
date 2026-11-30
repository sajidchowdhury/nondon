<?php

namespace App\Modules\DamagedStock\Services;

use App\Modules\Organization\Models\FiscalYear;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Concurrency-safe damage report number generation (Session 5.1).
 *
 * Format: DMG-{YY}-{NNNNN}  (e.g. DMG-25-00001).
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
 *   9000006  DamageReportNumberService  — DMG-YY-NNNNN  (THIS SERVICE)
 *
 * This service uses 9000006 + fiscal_year_id — the offset reserved for
 * damage reports since the Phase 5 plan (docs/19 §3.4 naming conventions).
 * The lock serializes report-number generation across concurrent WF-12
 * floor reports (report damaged garment is an ALL-ROLES action — every
 * branch can report, so contention is cross-branch by design).
 *
 * MUST be called inside a DB transaction (the lock is transaction-scoped
 * and released on commit/rollback). Session 5.1 wires the service and
 * tests it; the first business caller is DamageService::reportDamage
 * (Session 5.2).
 */
class DamageReportNumberService
{
    /**
     * Lock-key offset to avoid colliding with other advisory-lock users —
     * see the registry in the class docblock (9000000-9000004 taken;
     * 9000005 is ReturnNumberService; 9000006 is this service).
     */
    public const LOCK_OFFSET = 9000006;

    public const DOC_TYPE = 'damage_report';

    public const PREFIX = 'DMG';

    /**
     * Generate the next damage report number for the given fiscal year.
     *
     * Acquires a transaction-scoped advisory lock, increments the
     * document_sequences counter, and returns the formatted number.
     *
     * @throws ValidationException if the fiscal year is closed
     */
    public function generateNextDamageReportNumber(FiscalYear $fiscalYear): string
    {
        if ($fiscalYear->is_closed) {
            throw ValidationException::withMessages([
                'fiscal_year' => __('Cannot generate damage report numbers for a closed fiscal year.'),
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
