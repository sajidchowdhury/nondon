<?php

namespace App\Modules\StockCount\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched AFTER the owning transaction commits (ADR-021 discipline —
 * audit inside the transaction, events after commit only).
 *
 * Session 7.1 DECLARES the event (the payload contract, docs/25 §3.7
 * decision 14); the dispatching flow —
 * StockCountService::initiate() (WF-17 step 1, Session 7.2) AFTER the
 * snapshot+freeze transaction commits. Carries ids and the scope/freeze
 * vocabulary only — the lines stay in the table where callers can read
 * them branch-scoped.
 *
 * Carries ids and primitives (never models) — the consumer may not
 * re-read state that a later transaction has already changed.
 */
class StockCountInitiated
{
    use Dispatchable;

    public function __construct(
        public readonly int $countId,
        public readonly int $branchId,
        public readonly string $scopeType,
        public readonly string $freezeType,
        public readonly int $initiatedBy,
    ) {}
}
