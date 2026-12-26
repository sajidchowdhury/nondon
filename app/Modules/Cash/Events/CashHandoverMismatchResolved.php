<?php

namespace App\Modules\Cash\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by CashHandoverService::resolveMismatch() AFTER the
 * resolution transaction commits (6.4 — WF-15, ADR-021; declared in
 * 6.1). The resolution is documentation-first; any ledger correction is
 * an explicit `adjustment` admin action inside the same transaction
 * (docs/23 §3.7 decision 7 — the policy red line).
 */
class CashHandoverMismatchResolved
{
    use Dispatchable;

    public function __construct(
        public readonly int $handoverId,
        public readonly int $resolvedBy,
        public readonly float $discrepancyAmount,
        public readonly bool $adjustmentPosted,
    ) {}
}
