<?php

namespace App\Modules\StockCount\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched AFTER the owning transaction commits (ADR-021 discipline —
 * audit inside the transaction, events after commit only).
 *
 * Session 7.1 DECLARES the event (the payload contract, docs/25 §3.7
 * decision 14); the dispatching flow —
 * the count submission (decision 3, Session 7.4), the recovery flow's
 * re-report or the misplaced report's recorded-branch half (WF-21,
 * Session 7.6), AFTER the reporting transaction commits. stockCountId is
 * null for out-of-count reports.
 *
 * Carries ids and primitives (never models) — the consumer may not
 * re-read state that a later transaction has already changed.
 */
class GarmentReportedMissing
{
    use Dispatchable;

    public function __construct(
        public readonly int $garmentId,
        public readonly int $branchId,
        public readonly int $reportedBy,
        public readonly ?int $stockCountId,
    ) {}
}
