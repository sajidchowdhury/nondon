<?php

namespace App\Modules\StockCount\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched AFTER the owning transaction commits (ADR-021 discipline —
 * audit inside the transaction, events after commit only).
 *
 * Session 7.1 DECLARES the event (the payload contract, docs/25 §3.7
 * decision 14); the dispatching flow —
 * the admin's approval of a `restore` adjustment (WF-20 step 4, Session
 * 7.5) AFTER the recovery movement commits. The original missing report
 * (missing_movement_id) stays on the ledger forever (decision 6).
 *
 * Carries ids and primitives (never models) — the consumer may not
 * re-read state that a later transaction has already changed.
 */
class GarmentRecovered
{
    use Dispatchable;

    public function __construct(
        public readonly int $garmentId,
        public readonly int $adjustmentId,
        public readonly int $recoveredToBranchId,
        public readonly int $recoveredBy,
    ) {}
}
