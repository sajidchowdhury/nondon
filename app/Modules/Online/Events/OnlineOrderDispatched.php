<?php

namespace App\Modules\Online\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched by OnlineOrderService::dispatchToCourier() AFTER the dispatch
 * transaction commits (Phase 3 event discipline — listeners must never
 * observe uncommitted state). Exactly one event per dispatched order.
 *
 * This is the WF-9 moment (docs/17 §4.6 deliverable 1): the order's
 * garments left the stock world — each marked sold through the ONE
 * sanctioned path (InventoryMovementService::record('sale',
 * reference_type: 'online_order') — ADR-020) inside the committed
 * transaction, the order sits at courier_dispatched, and the courier
 * free-text fields (ADR-011) are on the order row.
 *
 * Carries the order id + item count (one item = one garment — §3.6
 * decision 8 — so the count IS the sold count) + the courier name, NOT
 * the model, so listeners that only need the fact of dispatch never
 * trigger lazy loads. Phase 4 ships no listener for this event (the sync
 * listeners subscribe to transfer events only — ADR-006); the event is
 * the documented integration point for Phase 5's online return path
 * (WF-10) and any future courier notification integration.
 */
class OnlineOrderDispatched
{
    use Dispatchable;

    public function __construct(
        public readonly int $orderId,
        public readonly int $itemCount,
        public readonly string $courierName,
    ) {}
}
