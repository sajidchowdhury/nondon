<?php

namespace App\Modules\Online\Listeners;

use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Transfers\Events\TransferReceived;
use Throwable;

/**
 * SyncOrderItemsOnTransferReceived — Session 4.5 (docs/17 §4.5
 * deliverable 1): mirrors a received online-bound transfer into its
 * order's item statuses and the composite order status — including the
 * SHORTAGE case: arrival is decided per item from the transfer item's
 * `received` flag, so a WF-7 discrepancy receive leaves the missing
 * garment's item at `transfer_dispatched` and the order below the
 * ready-for-dispatch gate (the service documents the full rule).
 *
 * THIN BY DESIGN: every state rule lives in OnlineOrderService
 * (syncFromTransferReceived). The event fires AFTER the receive
 * transaction has committed, so this listener observes durable state
 * only — including a receive that failed atomically (its event never
 * fires, per the guards-inside-the-transaction discipline).
 *
 * FAILURE CONVENTION (the audit-listener pattern): a sync failure is
 * caught and logged — it must never turn a completed receive into a
 * user-visible error. The drifted mirror self-heals through
 * OnlineOrderService::resyncOrderStatus() (idempotent, tested).
 */
class SyncOrderItemsOnTransferReceived
{
    public function __construct(protected OnlineOrderService $orderService) {}

    public function handle(TransferReceived $event): void
    {
        try {
            $this->orderService->syncFromTransferReceived($event->request);
        } catch (Throwable $e) {
            // Log-and-continue (audit-listener convention): resyncOrderStatus()
            // re-derives the mirror from the committed transfer state.
            \Log::error('Online order transfer-receive sync failed', [
                'transfer_request_id' => $event->request->id,
                'online_order_id' => $event->request->online_order_id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
