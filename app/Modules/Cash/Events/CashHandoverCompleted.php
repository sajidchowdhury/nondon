<?php

namespace App\Modules\Cash\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by CashHandoverService::receive() AFTER the completion
 * transaction commits (6.2 — ADR-021; declared in 6.1). Exactly one
 * event per matched handover — the money moved (handover_out debit +
 * handover_in credit by the COUNTED amount under the account locks).
 */
class CashHandoverCompleted
{
    use Dispatchable;

    public function __construct(
        public readonly int $handoverId,
        public readonly int $fromUserId,
        public readonly int $toUserId,
        public readonly int $branchId,
        public readonly float $countedAmount,
    ) {}
}
