<?php

namespace App\Modules\Cash\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by CashHandoverService::initiate() AFTER the initiate
 * transaction commits (6.2 — the ADR-021 discipline; declared in 6.1 per
 * docs/23 §Session 6.1 deliverable 4). Exactly one event per initiated
 * handover.
 *
 * Carries ids/amounts — NOT models — so listeners never trigger lazy
 * loads (the CourierSettlementReconciled convention). No listeners are
 * registered in 6.1: the event exists so the flows and future phases can
 * subscribe without inventing vocabulary mid-session.
 */
class CashHandoverInitiated
{
    use Dispatchable;

    public function __construct(
        public readonly int $handoverId,
        public readonly int $fromUserId,
        public readonly int $toUserId,
        public readonly int $branchId,
        public readonly float $enteredAmount,
    ) {}
}
