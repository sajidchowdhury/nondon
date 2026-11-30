<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('New Online Return') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Receive a customer return at the online channel (WF-11) — the receive step records the physical fact before any refund decision.') }}</p>
        </div>
        <a href="{{ route('returns.online.index') }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 text-sm font-medium rounded-md shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700">
            {{ __('Online Returns') }}
        </a>
    </div>

    {{-- Lookup --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
        <label for="ol-lookup" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Find the order') }}</label>
        <div class="flex flex-col sm:flex-row gap-3">
            <input id="ol-lookup" type="text" wire:model="lookup" wire:keydown.enter="findOrder"
                placeholder="{{ __('Order number, customer phone, or courier tracking reference') }}"
                class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white" />
            <button type="button" wire:click="findOrder" wire:loading.attr="disabled"
                class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                <span wire:loading.remove wire:target="findOrder">{{ __('Find order') }}</span>
                <span wire:loading wire:target="findOrder">{{ __('Searching...') }}</span>
            </button>
        </div>
        <p class="mt-2 text-xs text-gray-400 dark:text-gray-500">{{ __('Order number and tracking references match exactly; phones resolve to the customer\'s orders. A single-order lookup is any date (ADR-018).') }}</p>

        @if($lookupError)
        <div class="mt-4 rounded-md bg-amber-50 dark:bg-amber-900 border-l-4 border-amber-400 p-3">
            <p class="text-sm text-amber-800 dark:text-amber-200">{{ $lookupError }}</p>
        </div>
        @endif
    </div>

    {{-- Ambiguous candidates --}}
    @if(count($candidates) > 0)
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
        <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Matching orders — select the order') }}</h3>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Order') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Status') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Customer') }}</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Total') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Created') }}</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach($candidates as $candidate)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700" wire:key="candidate-{{ $candidate['id'] }}">
                        <td class="px-6 py-4 text-sm font-mono text-gray-900 dark:text-white">{{ $candidate['order_number'] }}</td>
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">{{ $candidate['status_label'] }}</td>
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">{{ $candidate['customer'] ?? __('—') }}</td>
                        <td class="px-6 py-4 text-sm text-right text-gray-900 dark:text-white">{{ number_format($candidate['total_amount'], 2) }}</td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">{{ $candidate['created_at'] }}</td>
                        <td class="px-6 py-4 text-right text-sm font-medium">
                            <button type="button" wire:click="chooseCandidate({{ $candidate['id'] }})" class="text-emerald-600 hover:text-emerald-900">{{ __('Select') }}</button>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    @endif

    @if($order)
    <div wire:key="order-{{ $order->id }}">
        {{-- The order's WF-11 entry story --}}
        @php $eligibility = $this->orderEligibility(); @endphp
        @if($eligibility)
        <div class="mb-6 rounded-md p-4 border-l-4 @if($eligibility['kind'] === 'ok') bg-teal-50 dark:bg-teal-900 border-teal-400 @elseif($eligibility['kind'] === 'zero-refund') bg-amber-50 dark:bg-amber-900 border-amber-400 @else bg-red-50 dark:bg-red-900 border-red-400 @endif" role="status">
            <p class="text-sm @if($eligibility['kind'] === 'ok') text-teal-800 dark:text-teal-200 @elseif($eligibility['kind'] === 'zero-refund') text-amber-800 dark:text-amber-200 @else text-red-800 dark:text-red-200 @endif">
                {{ $eligibility['message'] }}
            </p>
        </div>
        @endif

        {{-- Order header --}}
        <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Order') }}</p>
                    <a href="{{ route('online.orders.show', $order) }}" class="text-lg font-mono font-semibold text-emerald-600 hover:text-emerald-900">{{ $order->order_number }}</a>
                    <span class="ml-2 inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200">{{ $order->statusLabel() }} · {{ $order->paymentStatusLabel() }}</span>
                </div>
                <div class="text-right">
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Customer') }}</p>
                    <p class="text-sm text-gray-900 dark:text-white">
                        {{ $order->customer?->phone }}@if($order->customer?->name) · {{ $order->customer->name }}@endif
                    </p>
                </div>
            </div>
        </div>

        {{-- Items --}}
        <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
            <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
                <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Returnable items — mark defective garments, select what came back') }}</h3>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                    <thead class="bg-gray-50 dark:bg-gray-900">
                        <tr>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Product / size') }}</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Barcode') }}</th>
                            <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Refund') }}</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Item status') }}</th>
                            <th class="px-6 py-3 text-center text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Return') }}</th>
                            <th class="px-6 py-3 text-center text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Defective') }}</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                        @foreach($order->items as $item)
                        @php
                            $isReturned = in_array($item->id, $returnedItemIds);
                            $isReturnable = in_array($item->status, $returnableItemStatuses) && ! $isReturned;
                        @endphp
                        <tr class="hover:bg-gray-50 dark:hover:bg-gray-700" wire:key="item-{{ $item->id }}">
                            <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">
                                {{ $item->product?->name ?? ('#'.$item->product_id) }}
                                @if($item->productSize?->size_label)
                                <span class="text-gray-500 dark:text-gray-400">/ {{ $item->productSize->size_label }}</span>
                                @endif
                            </td>
                            <td class="px-6 py-4 text-sm font-mono text-gray-900 dark:text-white">{{ $item->garment?->barcode ?? __('—') }}</td>
                            <td class="px-6 py-4 text-sm text-right text-gray-900 dark:text-white">{{ number_format((float) $item->final_price, 2) }}</td>
                            <td class="px-6 py-4 text-sm">
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium
                                    @if($isReturned) bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200 @else bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200 @endif">
                                    @if($isReturned){{ __('Returned') }}@else{{ ucfirst(str_replace('_', ' ', $item->status)) }}@endif
                                </span>
                            </td>
                            <td class="px-6 py-4 text-center">
                                @if($isReturnable)
                                <input type="checkbox" wire:model="selected.{{ $item->id }}" aria-label="{{ __('Return this item') }}"
                                    class="h-4 w-4 text-emerald-600 focus:ring-emerald-500 border-gray-300 rounded" />
                                @else
                                <span class="text-gray-400 dark:text-gray-500">—</span>
                                @endif
                            </td>
                            <td class="px-6 py-4 text-center">
                                @if($isReturnable)
                                <input type="checkbox" wire:model="defective.{{ $item->id }}" aria-label="{{ __('Mark this item defective') }}"
                                    title="{{ __('A defective garment composes the damage flow at completion (WF-12) — it routes to Main Branch custody, never the transfer pipeline.') }}"
                                    class="h-4 w-4 text-red-600 focus:ring-red-500 border-gray-300 rounded" />
                                @else
                                <span class="text-gray-400 dark:text-gray-500">—</span>
                                @endif
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        {{-- Reason + initiation --}}
        <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-3">{{ __('Receive the return') }}</h3>

            @foreach($initiateErrors as $field => $messages)
            @foreach((array) $messages as $message)
            <div class="mb-3 rounded-md bg-red-50 dark:bg-red-900 border-l-4 border-red-400 p-3">
                <p class="text-sm text-red-800 dark:text-red-200">{{ $message }}</p>
            </div>
            @endforeach
            @endforeach

            <div class="mb-4">
                <label for="ol-reason" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Return reason') }}</label>
                <textarea id="ol-reason" wire:model="reason" rows="2" placeholder="{{ __('Why is the customer returning this order?') }}"
                    class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white"></textarea>
            </div>

            <p class="text-xs text-gray-400 dark:text-gray-500 mb-4">
                {{ __('The receive step writes only the pending return document — no garment movement, no refund, no cash (the pending-touches-nothing rule). The refund decision follows approval.') }}
            </p>

            <button type="button" wire:click="initiate" wire:loading.attr="disabled"
                class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                <span wire:loading.remove wire:target="initiate">{{ __('Receive return') }}</span>
                <span wire:loading wire:target="initiate">{{ __('Receiving...') }}</span>
            </button>
        </div>
    </div>
    @endif
</div>
