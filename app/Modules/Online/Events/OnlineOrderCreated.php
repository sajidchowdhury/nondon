<?php

namespace App\Modules\Online\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by OnlineOrderService::createOrder() AFTER the order creation
 * transaction commits (Phase 3 event discipline — listeners must never
 * observe uncommitted state).
 *
 * Carries the order id + item count (not the model) so listeners that only
 * need the fact of creation never trigger lazy loads; Session 4.2+ will
 * add confirmation-side events as their listeners need them.
 */
class OnlineOrderCreated
{
    use Dispatchable;

    public function __construct(
        public readonly int $orderId,
        public readonly int $itemCount,
    ) {}
}
