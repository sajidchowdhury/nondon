<?php

namespace App\Modules\Online\Events;

/**
 * Dispatched by OnlineOrderService::cancelOrder() AFTER the cancellation
 * transaction commits (Phase 3 event discipline — listeners must never
 * observe uncommitted state). Exactly one event per cancelled order;
 * NEVER dispatched for a rejected cancellation (blocked states, missing
 * reason, authorization failure — those leave zero side effects).
 *
 * Carries the order id + item count (not the model) so listeners that only
 * need the fact of cancellation never trigger lazy loads. The per-item
 * release results live on the transfer requests themselves
 * (status `cancelled` + `reservation_release` movements, written through
 * TransferService — ADR-006/ADR-020), and the human-readable reason is
 * stored on the order (`cancellation_reason`) plus the audit log
 * (`online_order.cancel`, actor-attributed).
 *
 * Session 4.5's sync listeners and 4.6's post-receipt flows consume this
 * event; the reservation-release side effects are already durable when it
 * fires (post-commit).
 */
class OnlineOrderCancelled
{
    public function __construct(
        public readonly int $orderId,
        public readonly int $itemCount,
    ) {}
}
