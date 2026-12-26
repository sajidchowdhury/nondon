<?php

namespace App\Modules\StockCount\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched AFTER the owning transaction commits (ADR-021 discipline —
 * audit inside the transaction, events after commit only).
 *
 * Session 7.1 DECLARES the event (the payload contract, docs/25 §3.7
 * decision 14); the dispatching flow —
 * StockCountService::complete() (WF-17 step 4, Session 7.3) AFTER the
 * completion transaction commits. The three counters are the derived
 * facts the completion wrote from the lines (NOT a GENERATED column —
 * the docs/25 §Session 7.1 deliverable 1 record).
 *
 * Carries ids and primitives (never models) — the consumer may not
 * re-read state that a later transaction has already changed.
 */
class StockCountCompleted
{
    use Dispatchable;

    public function __construct(
        public readonly int $countId,
        public readonly int $branchId,
        public readonly int $expectedCount,
        public readonly int $physicalCount,
        public readonly int $discrepancyCount,
    ) {}
}
