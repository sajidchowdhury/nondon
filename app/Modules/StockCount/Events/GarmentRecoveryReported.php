<?php

namespace App\Modules\StockCount\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched AFTER the owning transaction commits (ADR-021 discipline —
 * audit inside the transaction, events after commit only).
 *
 * Session 7.5 (docs/25 §Session 7.5 deliverable 1 — the report half of
 * WF-20 step 3d): the supervisor's verified recovery report created the
 * PENDING `restore` adjustment. Session 7.1 declared nine events; the
 * report half needed its own — the plan named it, and the recovery's two
 * halves (reported → decided) each get their post-commit event, mirroring
 * GarmentReportedMissing / GarmentRecovered.
 *
 * Carries ids and primitives (never models) — the consumer may not
 * re-read state that a later transaction has already changed.
 */
class GarmentRecoveryReported
{
    use Dispatchable;

    public function __construct(
        public readonly int $garmentId,
        public readonly int $adjustmentId,
        public readonly int $reportedBy,
        public readonly int $foundBranchId,
    ) {}
}
