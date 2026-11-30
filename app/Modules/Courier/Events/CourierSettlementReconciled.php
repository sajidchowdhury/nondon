<?php

namespace App\Modules\Courier\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by CourierSettlementService::confirmSettlement() AFTER the
 * confirm transaction commits (Phase 3 event discipline — listeners must
 * never observe uncommitted state). Exactly one event per confirmed
 * settlement.
 *
 * This is the WF-16 moment (docs/17 §4.8): the settlement header + lines
 * are persisted, every claimed order sits at cod_settled (payment status
 * ONLY — order status untouched, the lifecycle independence), and the
 * online-channel cash account has been credited its net amount with the
 * courier_settlement ledger row written atomically.
 *
 * Carries ids/numbers/counts — NOT models — so listeners that only need
 * the fact of reconciliation never trigger lazy loads.
 *
 * Phase 4 ships NO listener for this event: nothing subscribes (the
 * audit row inside the transaction is the durable fact). The event is
 * the documented integration point for Phase 6's cash reporting (the
 * settlement credit is a cash-module fact) and the Phase 9 end-of-day
 * review (the discrepancy summary consumers).
 */
class CourierSettlementReconciled
{
    use Dispatchable;

    /**
     * @param  array<string, int>  $lineStatusCounts  match_status → count
     * @param  array<int, int>  $settledOrderIds  the orders flipped
     *                                            cod_settled by THIS
     *                                            settlement
     */
    public function __construct(
        public readonly int $settlementId,
        public readonly string $settlementNumber,
        public readonly float $netAmountReceived,
        public readonly array $lineStatusCounts,
        public readonly array $settledOrderIds,
    ) {}
}
