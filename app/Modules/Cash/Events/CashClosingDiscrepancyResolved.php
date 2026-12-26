<?php

namespace App\Modules\Cash\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by CashClosingService::resolveDiscrepancy() AFTER the
 * resolution transaction commits (6.4 — WF-15, ADR-021; declared in
 * 6.1). Any ledger correction is an explicit `adjustment` admin action
 * (docs/23 §3.7 decision 7); the event carries whether one posted.
 */
class CashClosingDiscrepancyResolved
{
    use Dispatchable;

    public function __construct(
        public readonly int $closingId,
        public readonly int $resolvedBy,
        public readonly float $discrepancy,
        public readonly bool $adjustmentPosted,
    ) {}
}
