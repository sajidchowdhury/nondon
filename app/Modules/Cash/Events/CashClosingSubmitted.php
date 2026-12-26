<?php

namespace App\Modules\Cash\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by CashClosingService::submit() AFTER the closing
 * transaction commits (6.3 — ADR-021; declared in 6.1). Exactly one
 * event per closing submission. The discrepancy is the GENERATED
 * counted - expected fact; the Phase 9 daily-report listener is the
 * documented consumer (docs/24 §5.4).
 */
class CashClosingSubmitted
{
    use Dispatchable;

    public function __construct(
        public readonly int $closingId,
        public readonly int $branchId,
        public readonly string $closingDate,
        public readonly float $expectedCash,
        public readonly float $countedCash,
        public readonly float $discrepancy,
    ) {}
}
