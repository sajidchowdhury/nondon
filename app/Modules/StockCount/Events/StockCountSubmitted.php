<?php

namespace App\Modules\StockCount\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched AFTER the owning transaction commits (ADR-021 discipline —
 * audit inside the transaction, events after commit only).
 *
 * Session 7.1 DECLARES the event (the payload contract, docs/25 §3.7
 * decision 14); the dispatching flow —
 * StockCountService::submit() (WF-17 step 5, Session 7.4) AFTER the
 * submission transaction commits — including the missing_report
 * movements applied to the reasoned missing lines (decision 3).
 *
 * Carries ids and primitives (never models) — the consumer may not
 * re-read state that a later transaction has already changed.
 */
class StockCountSubmitted
{
    use Dispatchable;

    public function __construct(
        public readonly int $countId,
        public readonly int $branchId,
        public readonly int $submittedBy,
        public readonly int $discrepancyCount,
    ) {}
}
