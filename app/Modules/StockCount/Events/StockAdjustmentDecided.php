<?php

namespace App\Modules\StockCount\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched AFTER the owning transaction commits (ADR-021 discipline —
 * audit inside the transaction, events after commit only).
 *
 * Session 7.1 DECLARES the event (the payload contract, docs/25 §3.7
 * decision 14); the dispatching flow —
 * StockAdjustmentService::approve()/reject() (WF-19, Session 7.4-7.6)
 * AFTER the decision transaction commits — approval writes the governed
 * movement per decision 4's mapping in the SAME transaction.
 *
 * Carries ids and primitives (never models) — the consumer may not
 * re-read state that a later transaction has already changed.
 */
class StockAdjustmentDecided
{
    use Dispatchable;

    public function __construct(
        public readonly int $adjustmentId,
        public readonly int $garmentId,
        public readonly string $adjustmentType,
        public readonly bool $approved,
        public readonly int $decidedBy,
    ) {}
}
