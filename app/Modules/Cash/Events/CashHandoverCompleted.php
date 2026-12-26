<?php

namespace App\Modules\Cash\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by CashHandoverService::receive() AFTER the completion
 * transaction commits (6.2 — ADR-021; declared in 6.1). Exactly one
 * event per COMPLETED receive — matched or mismatched — because BOTH
 * paths move money by the COUNTED amount (handover_out debit +
 * handover_in credit under the account locks; docs/23 §3.7 decision 6:
 * WF-13 step 4d moves the supervisor_entered_amount even on a
 * mismatch; the residual stays on the salesperson account for WF-15).
 *
 * Session 6.2 completion amendment to the 6.1 declaration's wording
 * ("per matched handover"): the event marks the completed RECEIVE
 * transaction, which exists on both statuses; the mismatch's
 * RESOLUTION (6.4) carries its own event, CashHandoverMismatchResolved.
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
