<?php

namespace App\Modules\StockCount\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched AFTER the owning transaction commits (ADR-021 discipline —
 * audit inside the transaction, events after commit only).
 *
 * Session 7.1 DECLARES the event (the payload contract, docs/25 §3.7
 * decision 14); the dispatching flow —
 * StockCountService::decide() (WF-17 step 6, Session 7.4) AFTER the
 * decision transaction commits. `approved` false = the whole-count
 * rejection with the mandatory reason (the extension columns of the
 * decision-5 amendment).
 *
 * Carries ids and primitives (never models) — the consumer may not
 * re-read state that a later transaction has already changed.
 */
class StockCountDecided
{
    use Dispatchable;

    public function __construct(
        public readonly int $countId,
        public readonly bool $approved,
        public readonly int $decidedBy,
    ) {}
}
