<?php

namespace App\Modules\Online\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by OnlineOrderService::confirmOrder() AFTER the confirmation
 * transaction commits (Phase 3 event discipline — listeners must never
 * observe uncommitted state). Exactly one event per confirmed order.
 *
 * Carries the order id + item count (not the model) so listeners that only
 * need the fact of confirmation never trigger lazy loads. The per-item
 * order↔transfer linkage is on online_order_items.transfer_request_id and
 * transfer_requests.online_order_id (ADR-006 — reservations are
 * transfer-backed).
 *
 * Note on orchestration: the per-item TransferRequested events fired by
 * TransferService::createRequest() are deliberately SUPPRESSED inside the
 * confirmation transaction (savepoint nesting would dispatch them against
 * uncommitted state) and re-fired by the service after the outer commit,
 * immediately before this event — see ADR-021.
 */
class OnlineOrderConfirmed
{
    use Dispatchable;

    public function __construct(
        public readonly int $orderId,
        public readonly int $itemCount,
    ) {}
}
