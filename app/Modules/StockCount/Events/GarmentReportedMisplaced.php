<?php

namespace App\Modules\StockCount\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched AFTER the owning transaction commits (ADR-021 discipline —
 * audit inside the transaction, events after commit only).
 *
 * Session 7.1 DECLARES the event (the payload contract, docs/25 §3.7
 * decision 14); the dispatching flow —
 * MisplacedGarmentService::reportMisplaced() (WF-21 step 3a, Session
 * 7.6) AFTER the report transaction commits. A valid barcode proves
 * identity, not authority — the finding branch never claims the garment
 * without the admin's approval.
 *
 * Carries ids and primitives (never models) — the consumer may not
 * re-read state that a later transaction has already changed.
 */
class GarmentReportedMisplaced
{
    use Dispatchable;

    public function __construct(
        public readonly int $garmentId,
        public readonly int $recordedBranchId,
        public readonly int $foundBranchId,
        public readonly int $reportedBy,
    ) {}
}
