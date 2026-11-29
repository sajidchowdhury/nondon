<?php

namespace App\Modules\Online\Listeners;

use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Transfers\Events\TransferDispatched;
use Throwable;

/**
 * SyncOrderItemsOnTransferDispatched — Session 4.5 (docs/17 §4.5
 * deliverable 1): mirrors a dispatched online-bound transfer into its
 * order's item statuses and the composite order status.
 *
 * THIN BY DESIGN: every state rule lives in OnlineOrderService
 * (syncFromTransferDispatch) — no status write happens here or anywhere
 * else outside the services. The event fires AFTER the transfer's own
 * transaction has committed (TransferService::dispatch convention), so
 * this listener observes durable state only.
 *
 * FAILURE CONVENTION (the audit-listener pattern): a sync failure is
 * caught and logged — it must never turn a completed dispatch into a
 * user-visible error (the garments are already in transit). The drifted
 * mirror self-heals through OnlineOrderService::resyncOrderStatus()
 * (idempotent, tested); nothing is silently lost because the transfer's
 * committed state remains the derivation source.
 */
class SyncOrderItemsOnTransferDispatched
{
    public function __construct(protected OnlineOrderService $orderService) {}

    public function handle(TransferDispatched $event): void
    {
        try {
            $this->orderService->syncFromTransferDispatch($event->request);
        } catch (Throwable $e) {
            // Log-and-continue (audit-listener convention): resyncOrderStatus()
            // re-derives the mirror from the committed transfer state.
            \Log::error('Online order transfer-dispatch sync failed', [
                'transfer_request_id' => $event->request->id,
                'online_order_id' => $event->request->online_order_id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
