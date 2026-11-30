<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Online Order') }} {{ $order->order_number }}</h1>
            <div class="mt-2 flex flex-wrap items-center gap-2">
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium
                    @switch($order->status)
                        @case('pending_confirmation') bg-yellow-100 text-yellow-800 dark:bg-yellow-900 dark:text-yellow-200 @break
                        @case('transfers_pending') bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200 @break
                        @case('transfers_dispatched') bg-purple-100 text-purple-800 dark:bg-purple-900 dark:text-purple-200 @break
                        @case('transfers_received') bg-teal-100 text-teal-800 dark:bg-teal-900 dark:text-teal-200 @break
                        @case('courier_dispatched') bg-orange-100 text-orange-800 dark:bg-orange-900 dark:text-orange-200 @break
                        @case('delivered') bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200 @break
                        @case('cancelled') bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200 @break
                        @default bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200
                    @endswitch">
                    {{ $order->statusLabel() }}
                </span>
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium
                    @switch($order->payment_status)
                        @case('unpaid') bg-yellow-100 text-yellow-800 dark:bg-yellow-900 dark:text-yellow-200 @break
                        @case('advance_received') bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200 @break
                        @case('cod_pending') bg-orange-100 text-orange-800 dark:bg-orange-900 dark:text-orange-200 @break
                        @case('cod_settled') bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200 @break
                        @case('refunded') bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200 @break
                        @default bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200
                    @endswitch">
                    {{ $order->paymentStatusLabel() }}
                </span>
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200">
                    {{ $order->payment_method === \App\Modules\Online\Models\OnlineOrder::PAYMENT_METHOD_ADVANCE ? __('Full advance') : __('Cash on delivery (COD)') }}
                </span>
            </div>
        </div>
        <a href="{{ route('online.orders.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 mt-4 sm:mt-0">{{ __('Back to list') }}</a>
    </div>

    @if($actionSuccess)
    <div class="mb-4 rounded-md bg-green-50 dark:bg-green-900 p-4">
        <p class="text-sm text-green-800 dark:text-green-200">{{ $actionSuccess }}</p>
    </div>
    @endif

    @if($actionError)
    <div class="mb-4 rounded-md bg-red-50 dark:bg-red-900 border-l-4 border-red-400 p-4">
        <p class="text-sm text-red-800 dark:text-red-200">{{ $actionError }}</p>
    </div>
    @endif

    {{-- Session 4.5: ready-for-courier-dispatch gate (WF-8 step 5) —
         rendered ONLY when the order reached transfers_received, i.e. every
         item is received_at_online (the sync service's exact-gate rule). --}}
    @if($order->status === \App\Modules\Online\Models\OnlineOrder::STATUS_TRANSFERS_RECEIVED)
    <div class="mb-4 rounded-md bg-teal-50 dark:bg-teal-900 border-l-4 border-teal-400 p-4" role="status">
        <p class="text-sm font-medium text-teal-800 dark:text-teal-200">
            {{ __('Ready for courier dispatch — every item has been received at the online channel.') }}
        </p>
    </div>
    @endif

    {{-- Session 4.5: shortage-at-online discrepancy banner — the derived
         missing_at_online items (never stored), with the two documented
         resolution paths (docs/17 §3.6 decision 9): cancel the order, or a
         supervisor requests a replacement transfer through the Transfers
         module. No automatic re-sourcing. --}}
    @if($missingItems->isNotEmpty())
    <div class="mb-4 rounded-md bg-amber-50 dark:bg-amber-900 border-l-4 border-amber-400 p-4" role="alert">
        <h3 class="text-sm font-semibold text-amber-800 dark:text-amber-200">{{ __('Shortage at online receiving') }}</h3>
        <p class="mt-1 text-sm text-amber-800 dark:text-amber-200">
            {{ __('The following garments did not arrive with their transfer — the order cannot move to the courier stage while an item is missing:') }}
        </p>
        <ul class="mt-2 list-disc list-inside text-sm text-amber-800 dark:text-amber-200">
            @foreach($missingItems as $missingItem)
            <li>
                {{ $this->itemLabel($missingItem) }}
                @if($missingItem->garment?->barcode) · {{ $missingItem->garment->barcode }}@endif
                @if($missingItem->transferRequest) · {{ $missingItem->transferRequest->request_number }}@endif
            </li>
            @endforeach
        </ul>
        <p class="mt-2 text-sm text-amber-800 dark:text-amber-200">
            {{ __('Resolution paths: cancel the order, or a supervisor creates a replacement transfer request through the Transfers module. Nothing is re-sourced automatically.') }}
        </p>
    </div>
    @endif

    {{-- Summary --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
        <dl class="grid grid-cols-1 md:grid-cols-3 gap-6">
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Customer') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">
                    {{ $order->customer?->phone }}
                    @if($order->customer?->name) · {{ $order->customer->name }}@endif
                    @if($order->customer?->address)
                    <span class="block text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ $order->customer->address }}</span>
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Entered by') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $order->staff?->full_name ?? $order->staff?->username }} · {{ $order->created_at?->format('Y-m-d H:i') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Total / advance') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">
                    {{ number_format((float) $order->total_amount, 2) }}
                    @if($order->payment_method === \App\Modules\Online\Models\OnlineOrder::PAYMENT_METHOD_ADVANCE)
                    <span class="text-gray-500 dark:text-gray-400">· {{ __('advance') }} {{ number_format((float) $order->advance_amount, 2) }}</span>
                    @endif
                </dd>
            </div>
            @if($order->isCancelled())
            <div class="md:col-span-3">
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Cancellation reason') }}</dt>
                <dd class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $order->cancellation_reason }}</dd>
            </div>
            @endif
            {{-- Session 4.6: the courier fields recorded at dispatch (ADR-011
                 free-text) — displayed from courier_dispatched onward. --}}
            @if($order->courier_dispatched_at)
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Courier') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $order->courier_name }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Tracking') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $order->courier_tracking_number }} · {{ $order->courier_dispatched_at->format('Y-m-d H:i') }}</dd>
            </div>
            @endif
        </dl>
    </div>

    {{-- Session 4.7 (deliverable 2): the payment card — evidence display
         for a recorded advance, the single-shot record action for an
         unpaid advance, and the COD settlement hint. The state rules are
         owned by OnlinePaymentService; this card is display + the modal. --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
        <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-4">{{ __('Payment') }}</h2>
        <dl class="grid grid-cols-1 md:grid-cols-3 gap-6">
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Payment status') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $order->paymentStatusLabel() }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Method') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">
                    {{ $order->payment_method === \App\Modules\Online\Models\OnlineOrder::PAYMENT_METHOD_ADVANCE ? __('Full advance') : __('Cash on delivery (COD)') }}
                    <span class="block text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ __('Total') }} {{ number_format((float) $order->total_amount, 2) }}</span>
                </dd>
            </div>
            @if($order->payment_method === \App\Modules\Online\Models\OnlineOrder::PAYMENT_METHOD_ADVANCE && $order->advance_received_at)
            {{-- The recorded evidence triple (single-shot — one per order). --}}
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Advance received') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">
                    {{ \App\Modules\Online\Services\OnlinePaymentService::advancePaymentMethodLabels()[$order->advance_payment_method] ?? $order->advance_payment_method }}
                    · {{ $order->advance_payment_reference }}
                    <span class="block text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ $order->advance_received_at->format('Y-m-d H:i') }}</span>
                </dd>
            </div>
            @endif
            @if($order->payment_method === \App\Modules\Online\Models\OnlineOrder::PAYMENT_METHOD_COD)
            <div class="md:col-span-3">
                @if($order->payment_status === \App\Modules\Online\Models\OnlineOrder::PAYMENT_STATUS_COD_SETTLED)
                {{-- Session 4.8 (WF-16): the hint becomes the actual settlement
                     record — the settlement(s) that claimed this order, linked. --}}
                <dd class="text-sm text-green-700 dark:text-green-300 bg-green-50 dark:bg-green-900 rounded-md p-3">
                    {{ __('Cash on delivery — settled via courier settlement:') }}
                    @foreach($settlements as $settlement)
                    <a href="{{ route('courier.settlements.show', $settlement) }}" wire:navigate class="font-medium underline">{{ $settlement->settlement_number }}</a>@if(!$loop->last), @endif
                    @endforeach
                </dd>
                @else
                <dd class="text-sm text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900 rounded-md p-3">
                    {{ __('Cash on delivery — the amount is collected at the door and settles via the courier settlement flow. Delivery does not change the payment status.') }}
                </dd>
                @endif
            </div>
            @endif
        </dl>
        @if($canRecordPayment)
        <div class="mt-4">
            <button type="button" wire:click="openRecordPayment" wire:loading.attr="disabled"
                class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                {{ __('Record advance payment') }}
            </button>
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                {{ __('Full advance only (the order total). The recording is single-shot — a second attempt is rejected; the reference identifies the money movement uniquely.') }}
            </p>
        </div>
        @endif
    </div>

    {{-- Timeline --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
        <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-4">{{ __('Order timeline') }}</h2>
        <ol class="space-y-3">
            @foreach($timeline as $stage)
            <li class="flex items-start gap-3">
                <span class="mt-1 inline-block w-2.5 h-2.5 rounded-full {{ $stage['done'] ? 'bg-emerald-500' : 'bg-gray-300 dark:bg-gray-600' }} {{ $stage['current'] ? 'ring-4 ring-emerald-100 dark:ring-emerald-900' : '' }}"></span>
                <div>
                    <p class="text-sm font-medium {{ $stage['done'] ? 'text-gray-900 dark:text-white' : 'text-gray-400 dark:text-gray-500' }}">{{ $stage['label'] }}</p>
                    @if($stage['at'])
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $stage['at']->format('Y-m-d H:i') }}</p>
                    @endif
                </div>
            </li>
            @endforeach
        </ol>
    </div>

    {{-- Items --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
        <h2 class="text-lg font-semibold text-gray-900 dark:text-white p-6 pb-2">{{ __('Items') }}</h2>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Product / size') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Garment') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Source branch') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Transfer') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Item status') }}</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Price') }}</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach($order->items as $item)
                    @php
                        $reservedHours = $this->reservationAgeHours($item);
                    @endphp
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700">
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">
                            {{ $item->product?->code ?? ('#'.$item->product_id) }}
                            @if($item->productSize?->size_label) / {{ $item->productSize->size_label }}@endif
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">
                            {{ $item->garment?->barcode ?? __('— (picked at confirm)') }}
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">{{ $item->sourceBranch?->code ?? '#' }}</td>
                        <td class="px-6 py-4 text-sm">
                            @if($item->transfer_request_id)
                            <a href="{{ route('transfers.show', $item->transfer_request_id) }}" class="text-emerald-600 hover:text-emerald-900">{{ $item->transferRequest?->request_number ?? ('#'.$item->transfer_request_id) }}</a>
                            @else
                            <span class="text-gray-400 dark:text-gray-500">{{ __('—') }}</span>
                            @endif
                        </td>
                        <td class="px-6 py-4 text-sm">
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200">{{ ucfirst(str_replace('_', ' ', $item->status)) }}</span>
                            {{-- Session 4.5: the DERIVED missing-at-online display
                                 state (docs/17 §4.5 — derived, never stored). The
                                 item sits dispatched but its garment was flagged
                                 missing on a discrepancy receive. --}}
                            @if($missingItems->contains(fn ($missingItem) => $missingItem->id === $item->id))
                            <span class="ml-1 inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200" title="{{ __('This garment did not arrive at the online channel — see the shortage notice above.') }}">
                                {{ __('Missing at online') }}
                            </span>
                            @endif
                            @if($reservedHours !== null)
                            <span class="ml-1 inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200" title="{{ __('ADR-008: reservations never expire automatically — release manually when stale.') }}">
                                {{ __('Reserved for :h h', ['h' => $reservedHours]) }}
                            </span>
                            @elseif($item->reservation_released_at !== null)
                            <span class="ml-1 inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-orange-100 text-orange-800 dark:bg-orange-900 dark:text-orange-200" title="{{ __('Reservation manually released by staff.') }}">
                                {{ __('Reservation released') }}
                            </span>
                            @endif
                        </td>
                        <td class="px-6 py-4 text-sm text-right text-gray-900 dark:text-white">{{ number_format((float) $item->final_price, 2) }}</td>
                        <td class="px-6 py-4 text-right text-sm">
                            @if($canRelease && $reservedHours !== null)
                            <button type="button" wire:click="openRelease({{ $item->id }})" class="text-orange-600 hover:text-orange-800">{{ __('Release reservation') }}</button>
                            @endif
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    {{-- Session 5.7 — the return story (WF-11): the linked returns with
         their refund states, paths and route-back transfers; the Phase 4
         "final until the Phase 5 return path" placeholders are replaced by
         this real flow (anchors #14). --}}
    @if($orderReturns->isNotEmpty())
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
        <h2 class="text-lg font-semibold text-gray-900 dark:text-white p-6 pb-2">{{ __('Returns (WF-11)') }}</h2>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Return') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Refund state') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Path') }}</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Refund') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Garment routing') }}</th>
                    </tr>
                </thead>
                <tbody class="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach($orderReturns as $entry)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700" wire:key="order-return-{{ $entry['return']->id }}">
                        <td class="px-6 py-4 text-sm font-medium text-gray-900 dark:text-white">
                            <a href="{{ route('returns.online.show', ['returnId' => $entry['return']->id]) }}" wire:navigate class="text-emerald-600 hover:text-emerald-900">{{ $entry['return']->return_number }}</a>
                        </td>
                        <td class="px-6 py-4 text-sm">
                            @if($entry['refund_held'])
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-orange-100 text-orange-800 dark:bg-orange-900 dark:text-orange-200"
                                title="{{ __('Waiting for courier settlement — the money is with the courier until WF-16 lands.') }}">
                                {{ __('Refund held (COD)') }}
                            </span>
                            @else
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium
                                @switch($entry['return']->refund_status)
                                    @case('pending') bg-yellow-100 text-yellow-800 dark:bg-yellow-900 dark:text-yellow-200 @break
                                    @case('approved') bg-teal-100 text-teal-800 dark:bg-teal-900 dark:text-teal-200 @break
                                    @case('rejected') bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200 @break
                                    @case('completed') bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200 @break
                                    @default bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200
                                @endswitch">
                                {{ ucfirst($entry['return']->refund_status) }}
                            </span>
                            @endif
                        </td>
                        <td class="px-6 py-4 text-sm">
                            @if($entry['path'])
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-purple-100 text-purple-800 dark:bg-purple-900 dark:text-purple-200">
                                {{ __('Path :path', ['path' => $entry['path']]) }}
                            </span>
                            @else
                            <span class="text-xs text-gray-400 dark:text-gray-500">—</span>
                            @endif
                        </td>
                        <td class="px-6 py-4 text-sm text-right text-gray-900 dark:text-white">{{ number_format((float) $entry['return']->total_refund_amount, 2) }}</td>
                        <td class="px-6 py-4 text-sm">
                            @if($entry['transfers']->isNotEmpty())
                            @foreach($entry['transfers'] as $routeTransfer)
                            <a href="{{ route('transfers.show', $routeTransfer) }}" wire:navigate class="text-emerald-600 hover:text-emerald-900">{{ $routeTransfer->request_number }}</a> ({{ $routeTransfer->toBranch?->code ?? '#' }} · {{ ucfirst(str_replace('_', ' ', $routeTransfer->status)) }})@if(!$loop->last), @endif
                            @endforeach
                            @else
                            <span class="text-xs text-gray-400 dark:text-gray-500">—</span>
                            @endif
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    @endif

    {{-- Actions --}}
    <div class="flex flex-wrap gap-3 mb-10">
        @if($canInitiateReturn)
        <a href="{{ route('returns.online.initiate', ['order' => $order->order_number]) }}" wire:navigate
            class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm">
            {{ __('Receive online return (WF-11)') }}
        </a>
        @endif

        @if($canConfirm)
        <button type="button" wire:click="openConfirm" wire:loading.attr="disabled"
            class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
            {{ __('Confirm order') }}
        </button>
        @endif

        @if($canCancel)
        <button type="button" wire:click="openCancel"
            class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white text-sm font-medium rounded-md shadow-sm">
            {{ __('Cancel order') }}
        </button>
        @endif

        {{-- Session 4.6 (deliverable 5): the WF-9 lifecycle actions —
             rendered per the state machine; the service re-enforces every
             rule under the lock (presentation guard only). --}}
        @if($canDispatch)
        <button type="button" wire:click="openDispatch" wire:loading.attr="disabled"
            class="px-4 py-2 bg-orange-600 hover:bg-orange-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
            {{ __('Dispatch to courier') }}
        </button>
        @endif

        @if($canDeliver)
        <button type="button" wire:click="markDelivered" wire:loading.attr="disabled"
            class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
            {{ __('Mark delivered') }}
        </button>
        @endif

        @if($canCancelDispatched)
        <button type="button" wire:click="openCancelDispatched"
            class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white text-sm font-medium rounded-md shadow-sm">
            {{ __('Cancel dispatched order') }}
        </button>
        @endif

        @if($canPrintSlip)
        <a href="{{ route('online.orders.slip', ['order' => $order, 'format' => 'a4']) }}" target="_blank" rel="noopener"
            class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
            {{ __('Print slip (A4)') }}
        </a>
        <a href="{{ route('online.orders.slip', ['order' => $order, 'format' => '80mm']) }}" target="_blank" rel="noopener"
            class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
            {{ __('Print slip (80mm)') }}
        </a>
        @endif
    </div>

    {{-- Confirm modal --}}
    @if($showConfirmModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-modal="true" role="dialog" aria-labelledby="confirm-modal-title">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="absolute inset-0 bg-gray-900/50" wire:click="closeConfirm"></div>
            <div class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-2xl w-full p-6">
                <h3 id="confirm-modal-title" class="text-lg font-semibold text-gray-900 dark:text-white mb-2">{{ __('Confirm order — final source branches') }}</h3>
                <p class="text-sm text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900 rounded-md p-3 mb-4">
                    {{ __('Availability is re-verified at confirm — conflicts will name the item. The listed counts are live; a concurrent sale can still win the garment.') }}
                </p>

                @if($confirmErrors)
                <div class="mb-4 rounded-md bg-red-50 dark:bg-red-900 border-l-4 border-red-400 p-3">
                    <ul class="list-disc list-inside text-sm text-red-700 dark:text-red-300 space-y-1">
                        @foreach($confirmErrors as $err)
                        <li>{{ $err }}</li>
                        @endforeach
                    </ul>
                </div>
                @endif

                <div class="space-y-4 mb-6">
                    @foreach($order->items->sortBy('id') as $item)
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 items-center">
                        <div class="text-sm text-gray-900 dark:text-white">
                            {{ $item->product?->code ?? ('#'.$item->product_id) }}@if($item->productSize?->size_label) / {{ $item->productSize->size_label }}@endif
                            <span class="text-gray-500 dark:text-gray-400">· {{ __('recommended') }} {{ $item->sourceBranch?->code ?? '—' }}</span>
                        </div>
                        <div>
                            <label class="sr-only" for="confirm-branch-{{ $item->id }}">{{ __('Source branch') }}</label>
                            <select id="confirm-branch-{{ $item->id }}" wire:model.live="confirmSelections.{{ $item->id }}"
                                class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white">
                                @isset($confirmOptions[$item->id])
                                @if(collect($confirmOptions[$item->id])->filter()->isEmpty())
                                <option value="{{ $item->source_branch_id }}">{{ __('No branch has stock — confirm will fail for this item') }}</option>
                                @else
                                @foreach($confirmOptions[$item->id] as $branchId => $count)
                                @if($count > 0)
                                <option value="{{ $branchId }}">{{ $branchCodes[$branchId] ?? $branchId }} ({{ $count }} {{ __('available') }})</option>
                                @endif
                                @endforeach
                                @endif
                                @endisset
                            </select>
                        </div>
                    </div>
                    @endforeach
                </div>

                <div class="flex justify-end gap-3">
                    <button type="button" wire:click="closeConfirm" class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                        {{ __('Back') }}
                    </button>
                    <button type="button" wire:click="confirmOrder" wire:loading.attr="disabled"
                        class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                        <span wire:loading.remove>{{ __('Confirm order') }}</span>
                        <span wire:loading>{{ __('Confirming...') }}</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
    @endif

    {{-- Cancel modal --}}
    @if($showCancelModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-modal="true" role="dialog" aria-labelledby="cancel-modal-title">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="absolute inset-0 bg-gray-900/50" wire:click="closeCancel"></div>
            <div class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-lg w-full p-6">
                <h3 id="cancel-modal-title" class="text-lg font-semibold text-gray-900 dark:text-white mb-2">{{ __('Cancel order') }}</h3>
                <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">{{ __('Any live reservations are released through the transfer lifecycle. The reason is mandatory and audited.') }}</p>

                @error('cancelReason') <p class="mb-2 text-sm text-red-600">{{ $message }}</p> @enderror

                <div class="mb-6">
                    <label class="sr-only" for="cancel-reason">{{ __('Cancellation reason') }}</label>
                    <textarea id="cancel-reason" wire:model="cancelReason" rows="3" placeholder="{{ __('Why is this order being cancelled?') }}"
                        class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white"></textarea>
                </div>

                <div class="flex justify-end gap-3">
                    <button type="button" wire:click="closeCancel" class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                        {{ __('Back') }}
                    </button>
                    <button type="button" wire:click="cancelOrder" wire:loading.attr="disabled"
                        class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                        <span wire:loading.remove>{{ __('Cancel order') }}</span>
                        <span wire:loading>{{ __('Cancelling...') }}</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
    @endif

    {{-- Release modal --}}
    @if($showReleaseModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-modal="true" role="dialog" aria-labelledby="release-modal-title">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="absolute inset-0 bg-gray-900/50" wire:click="closeRelease"></div>
            <div class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-lg w-full p-6">
                <h3 id="release-modal-title" class="text-lg font-semibold text-gray-900 dark:text-white mb-2">{{ __('Release reservation') }}</h3>
                <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
                    {{ __('Manually releases the garment back to available (ADR-008). Supervisor/admin only — the reason is mandatory and audited. The order itself keeps its status until you cancel it or create a replacement transfer.') }}
                </p>

                @error('releaseReason') <p class="mb-2 text-sm text-red-600">{{ $message }}</p> @enderror

                <div class="mb-6">
                    <label class="sr-only" for="release-reason">{{ __('Release reason') }}</label>
                    <textarea id="release-reason" wire:model="releaseReason" rows="3" placeholder="{{ __('Why is this reservation being released?') }}"
                        class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white"></textarea>
                </div>

                <div class="flex justify-end gap-3">
                    <button type="button" wire:click="closeRelease" class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                        {{ __('Back') }}
                    </button>
                    <button type="button" wire:click="releaseReservation" wire:loading.attr="disabled"
                        class="px-4 py-2 bg-orange-600 hover:bg-orange-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                        <span wire:loading.remove>{{ __('Release reservation') }}</span>
                        <span wire:loading>{{ __('Releasing...') }}</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
    @endif

    {{-- Dispatch modal (Session 4.6 — WF-9): courier name + tracking
         number (ADR-011 free-text), validated by the SERVICE; raced
         dispatch / payment-precondition failures render verbatim here
         (the named-item contract). --}}
    @if($showDispatchModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-modal="true" role="dialog" aria-labelledby="dispatch-modal-title">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="absolute inset-0 bg-gray-900/50" wire:click="closeDispatch"></div>
            <div class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-lg w-full p-6">
                <h3 id="dispatch-modal-title" class="text-lg font-semibold text-gray-900 dark:text-white mb-2">{{ __('Dispatch to courier') }}</h3>
                <p class="text-sm text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900 rounded-md p-3 mb-4">
                    {{ __('Dispatching marks every garment sold through the sanctioned sale path — delivery puts them in the customer\'s hands, and the online-return flow (Returns → Online) handles anything that comes back (WF-11). Availability is re-verified under the lock; conflicts will name the item.') }}
                </p>

                @if($dispatchErrors)
                <div class="mb-4 rounded-md bg-red-50 dark:bg-red-900 border-l-4 border-red-400 p-3">
                    <ul class="list-disc list-inside text-sm text-red-700 dark:text-red-300 space-y-1">
                        @foreach($dispatchErrors as $err)
                        <li>{{ $err }}</li>
                        @endforeach
                    </ul>
                </div>
                @endif

                <div class="space-y-4 mb-6">
                    <div>
                        <label for="courier-name" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Courier name') }}</label>
                        <input id="courier-name" type="text" wire:model="courierName" maxlength="100"
                            placeholder="{{ __('e.g. Pathao, RedX, Sundarban (free-text)') }}"
                            class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-orange-500 focus:border-orange-500 dark:bg-gray-700 dark:text-white" />
                    </div>
                    <div>
                        <label for="courier-tracking" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Tracking number') }}</label>
                        <input id="courier-tracking" type="text" wire:model="courierTrackingNumber" maxlength="100"
                            placeholder="{{ __('Free-text tracking reference') }}"
                            class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-orange-500 focus:border-orange-500 dark:bg-gray-700 dark:text-white" />
                    </div>
                </div>

                <div class="flex justify-end gap-3">
                    <button type="button" wire:click="closeDispatch" class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                        {{ __('Back') }}
                    </button>
                    <button type="button" wire:click="dispatchOrder" wire:loading.attr="disabled"
                        class="px-4 py-2 bg-orange-600 hover:bg-orange-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                        <span wire:loading.remove>{{ __('Dispatch to courier') }}</span>
                        <span wire:loading>{{ __('Dispatching...') }}</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
    @endif

    {{-- Cancel-after-dispatch modal (Session 4.6 — the Phase 5 boundary):
         reason mandatory; the service decides refund_pending (advance) vs
         cancelled (COD) — garments stay sold, payment status untouched. --}}
    @if($showCancelDispatchedModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-modal="true" role="dialog" aria-labelledby="cancel-dispatched-modal-title">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="absolute inset-0 bg-gray-900/50" wire:click="closeCancelDispatched"></div>
            <div class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-lg w-full p-6">
                <h3 id="cancel-dispatched-modal-title" class="text-lg font-semibold text-gray-900 dark:text-white mb-2">{{ __('Cancel dispatched order') }}</h3>
                <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
                    {{ __('The garments are already sold and stay sold — the online-return flow (Returns → Online) receives them back and completes the refund. An advance order moves to refund_pending; a COD order to cancelled. Payment status is not changed here. The reason is mandatory and audited.') }}
                </p>

                @error('cancelDispatchedReason') <p class="mb-2 text-sm text-red-600">{{ $message }}</p> @enderror

                <div class="mb-6">
                    <label class="sr-only" for="cancel-dispatched-reason">{{ __('Cancellation reason') }}</label>
                    <textarea id="cancel-dispatched-reason" wire:model="cancelDispatchedReason" rows="3" placeholder="{{ __('Why is this dispatched order being cancelled?') }}"
                        class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white"></textarea>
                </div>

                <div class="flex justify-end gap-3">
                    <button type="button" wire:click="closeCancelDispatched" class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                        {{ __('Back') }}
                    </button>
                    <button type="button" wire:click="cancelDispatchedOrder" wire:loading.attr="disabled"
                        class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                        <span wire:loading.remove>{{ __('Cancel dispatched order') }}</span>
                        <span wire:loading>{{ __('Cancelling...') }}</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
    @endif

    {{-- Payment modal (Session 4.7 — deliverable 2): method dropdown
         (bKash/Nagad/bank) + reference; validated by the SERVICE under
         the order row lock — replay / rule / status failures render
         verbatim here (the named-message contract). --}}
    @if($showPaymentModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-modal="true" role="dialog" aria-labelledby="payment-modal-title">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="absolute inset-0 bg-gray-900/50" wire:click="closeRecordPayment"></div>
            <div class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-lg w-full p-6">
                <h3 id="payment-modal-title" class="text-lg font-semibold text-gray-900 dark:text-white mb-2">{{ __('Record advance payment') }}</h3>
                <p class="text-sm text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900 rounded-md p-3 mb-4">
                    {{ __('Recording the FULL advance (:amount Tk — the order total). The reference must identify the money movement (bKash/Nagad TrxID or bank slip number) and can be recorded only once, ever.', ['amount' => number_format((float) $order->total_amount, 2)]) }}
                </p>

                @if($paymentErrors)
                <div class="mb-4 rounded-md bg-red-50 dark:bg-red-900 border-l-4 border-red-400 p-3">
                    <ul class="list-disc list-inside text-sm text-red-700 dark:text-red-300 space-y-1">
                        @foreach($paymentErrors as $err)
                        <li>{{ $err }}</li>
                        @endforeach
                    </ul>
                </div>
                @endif

                <div class="space-y-4 mb-6">
                    <div>
                        <label for="advance-method" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Payment method') }}</label>
                        <select id="advance-method" wire:model="advancePaymentMethod"
                            class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white">
                            @foreach($advancePaymentMethods as $methodValue => $methodLabel)
                            <option value="{{ $methodValue }}">{{ $methodLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="advance-reference" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Payment reference') }}</label>
                        <input id="advance-reference" type="text" wire:model="advancePaymentReference" maxlength="100"
                            placeholder="{{ __('e.g. the bKash TrxID or bank slip number') }}"
                            class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white" />
                    </div>
                </div>

                <div class="flex justify-end gap-3">
                    <button type="button" wire:click="closeRecordPayment" class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                        {{ __('Back') }}
                    </button>
                    <button type="button" wire:click="recordAdvancePayment" wire:loading.attr="disabled"
                        class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                        <span wire:loading.remove>{{ __('Record advance payment') }}</span>
                        <span wire:loading>{{ __('Recording...') }}</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
    @endif
</div>
