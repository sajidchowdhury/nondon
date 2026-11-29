<?php

namespace App\Modules\Online;

use App\Modules\Online\Listeners\SyncOrderItemsOnTransferDispatched;
use App\Modules\Online\Listeners\SyncOrderItemsOnTransferReceived;
use App\Modules\Transfers\Events\TransferDispatched;
use App\Modules\Transfers\Events\TransferReceived;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class OnlineServiceProvider extends ServiceProvider
{
    /**
     * Register any module services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any module services.
     */
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');

        // Session 4.4: the order-management Livewire components
        // (OnlineOrderList / OnlineOrderCreate / OnlineOrderView) are used
        // as full-page components directly in routes/web.php by class name
        // — the project-wide convention (no alias registration needed; no
        // module ships an <livewire:...> tag usage).

        // Session 4.5 (docs/17 §4.5 deliverable 1): the transfer ↔ order
        // status sync. Closure-based registration like the Audit module —
        // synchronous, immediate execution. The events fire AFTER the
        // transfer transaction commits, so the listeners observe durable
        // state; the listeners themselves catch-and-log (audit-listener
        // convention) and delegate every state rule to OnlineOrderService.
        // Non-online transfers (online_order_id null) are no-ops inside the
        // service — registering globally is safe.
        Event::listen(TransferDispatched::class, function (TransferDispatched $event) {
            app(SyncOrderItemsOnTransferDispatched::class)->handle($event);
        });

        Event::listen(TransferReceived::class, function (TransferReceived $event) {
            app(SyncOrderItemsOnTransferReceived::class)->handle($event);
        });
    }
}
