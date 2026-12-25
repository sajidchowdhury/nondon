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
    <x-ui.card class="mb-6">
        <x-ui.field label="{{ __('Find the order') }}" name="lookup">
            <div class="flex flex-col sm:flex-row gap-3">
                <x-ui.input id="ol-lookup" type="text" wire:model="lookup" wire:keydown.enter="findOrder"
                    placeholder="{{ __('Order number, customer phone, or courier tracking reference') }}" />
                <x-ui.button type="button" wire:click="findOrder" wire:loading.attr="disabled">
                    <span wire:loading.remove wire:target="findOrder">{{ __('Find order') }}</span>
                    <span wire:loading wire:target="findOrder">{{ __('Searching...') }}</span>
                </x-ui.button>
            </div>
        </x-ui.field>
        <p class="mt-2 text-xs text-gray-400 dark:text-gray-500">{{ __('Order number and tracking references match exactly; phones resolve to the customer\'s orders. A single-order lookup is any date (ADR-018).') }}</p>

        @if($lookupError)
        <div class="mt-4 rounded-md bg-amber-50 dark:bg-amber-900 border-l-4 border-amber-400 p-3">
            <p class="text-sm text-amber-800 dark:text-amber-200">{{ $lookupError }}</p>
        </div>
        @endif
    </x-ui.card>

    {{-- Ambiguous candidates --}}
    @if(count($candidates) > 0)
    <x-ui.card title="{{ __('Matching orders — select the order') }}" class="mb-6" padding="{{ false }}">
        <div class="scrollbar-thin overflow-x-auto">
            <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Order') }}" />
                        <x-ui.table.th label="{{ __('Status') }}" />
                        <x-ui.table.th label="{{ __('Customer') }}" />
                        <x-ui.table.th label="{{ __('Total') }}" numeric />
                        <x-ui.table.th label="{{ __('Created') }}" />
                        <x-ui.table.th label="{{ __('Actions') }}" numeric />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach($candidates as $candidate)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60" wire:key="candidate-{{ $candidate['id'] }}">
                        <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $candidate['order_number'] }}</x-ui.table.td>
                        <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $candidate['status_label'] }}</x-ui.table.td>
                        <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $candidate['customer'] ?? __('—') }}</x-ui.table.td>
                        <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format($candidate['total_amount'], 2) }}</x-ui.table.td>
                        <x-ui.table.td>{{ $candidate['created_at'] }}</x-ui.table.td>
                        <x-ui.table.row-actions>
                            <button type="button" wire:click="chooseCandidate({{ $candidate['id'] }})" class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('Select') }}</button>
                        </x-ui.table.row-actions>
                    </tr>
                    @endforeach
                </tbody>
            </x-ui.table.table>
        </div>
    </x-ui.card>
    @endif

    @if($order)
    <div wire:key="order-{{ $order->id }}">
        {{-- The order's WF-11 entry story --}}
        @php $eligibility = $this->orderEligibility(); @endphp
        @if($eligibility)
        <div class="mb-6 rounded-md p-4 border-l-4 @if($eligibility['kind'] === 'ok') bg-brand-50 dark:bg-brand-950/50 border-brand-500 @elseif($eligibility['kind'] === 'zero-refund') bg-amber-50 dark:bg-amber-950/50 border-amber-500 @else bg-red-50 dark:bg-red-950/50 border-red-500/40 @endif" role="status">
            <p class="text-sm @if($eligibility['kind'] === 'ok') text-brand-800 dark:text-brand-300 @elseif($eligibility['kind'] === 'zero-refund') text-amber-800 dark:text-amber-300 @else text-red-800 dark:text-red-300 @endif">
                {{ $eligibility['message'] }}
            </p>
        </div>
        @endif

        {{-- Order header --}}
        <x-ui.card class="mb-6">
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Order') }}</p>
                    <a href="{{ route('online.orders.show', $order) }}" class="text-lg font-mono font-semibold text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ $order->order_number }}</a>
                    <x-ui.badge variant="gray">{{ $order->statusLabel() }} · {{ $order->paymentStatusLabel() }}</x-ui.badge>
                </div>
                <div class="text-right">
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Customer') }}</p>
                    <p class="text-sm text-gray-900 dark:text-white">
                        {{ $order->customer?->phone }}@if($order->customer?->name) · {{ $order->customer->name }}@endif
                    </p>
                </div>
            </div>
        </x-ui.card>

        {{-- Items --}}
        <x-ui.card title="{{ __('Returnable items — mark defective garments, select what came back') }}" class="mb-6" padding="{{ false }}">
            <div class="scrollbar-thin overflow-x-auto">
                <x-ui.table.table>
                    <thead class="bg-gray-50 dark:bg-gray-900">
                        <tr>
                            <x-ui.table.th label="{{ __('Product / size') }}" />
                            <x-ui.table.th label="{{ __('Barcode') }}" />
                            <x-ui.table.th label="{{ __('Refund') }}" numeric />
                            <x-ui.table.th label="{{ __('Item status') }}" />
                            <x-ui.table.th label="{{ __('Return') }}" numeric />
                            <x-ui.table.th label="{{ __('Defective') }}" numeric />
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @foreach($order->items as $item)
                        @php
                            $isReturned = in_array($item->id, $returnedItemIds);
                            $isReturnable = in_array($item->status, $returnableItemStatuses) && ! $isReturned;
                        @endphp
                        <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60" wire:key="item-{{ $item->id }}">
                            <x-ui.table.td class="text-gray-900! dark:text-white!">
                                {{ $item->product?->name ?? ('#'.$item->product_id) }}
                                @if($item->productSize?->size_label)
                                <span class="text-gray-500 dark:text-gray-400">/ {{ $item->productSize->size_label }}</span>
                                @endif
                            </x-ui.table.td>
                            <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $item->garment?->barcode ?? __('—') }}</x-ui.table.td>
                            <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $item->final_price, 2) }}</x-ui.table.td>
                            <x-ui.table.td>
                                @if($isReturned)
                                <x-ui.badge variant="emerald">{{ __('Returned') }}</x-ui.badge>
                                @else
                                <x-ui.badge variant="gray">{{ ucfirst(str_replace('_', ' ', $item->status)) }}</x-ui.badge>
                                @endif
                            </x-ui.table.td>
                            <x-ui.table.td class="text-center">
                                @if($isReturnable)
                                <x-ui.checkbox wire:model="selected.{{ $item->id }}" aria-label="{{ __('Return this item') }}" />
                                @else
                                <span class="text-gray-400 dark:text-gray-500">—</span>
                                @endif
                            </x-ui.table.td>
                            <x-ui.table.td class="text-center">
                                @if($isReturnable)
                                <x-ui.checkbox wire:model="defective.{{ $item->id }}" aria-label="{{ __('Mark this item defective') }}"
                                    title="{{ __('A defective garment composes the damage flow at completion (WF-12) — it routes to Main Branch custody, never the transfer pipeline.') }}" />
                                @else
                                <span class="text-gray-400 dark:text-gray-500">—</span>
                                @endif
                            </x-ui.table.td>
                        </tr>
                        @endforeach
                    </tbody>
                </x-ui.table.table>
            </div>
        </x-ui.card>

        {{-- Reason + initiation --}}
        <x-ui.card class="mb-6">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-3">{{ __('Receive the return') }}</h3>

            @foreach($initiateErrors as $field => $messages)
            @foreach((array) $messages as $message)
            <div class="mb-3 rounded-md bg-red-50 dark:bg-red-950/50 border-l-4 border-red-500/40 p-3">
                <p class="text-sm text-red-800 dark:text-red-300">{{ $message }}</p>
            </div>
            @endforeach
            @endforeach

            <div class="mb-4">
                <x-ui.field label="{{ __('Return reason') }}" name="reason">
                    <x-ui.textarea id="ol-reason" wire:model="reason" rows="2" placeholder="{{ __('Why is the customer returning this order?') }}"></x-ui.textarea>
                </x-ui.field>
            </div>

            <p class="text-xs text-gray-400 dark:text-gray-500 mb-4">
                {{ __('The receive step writes only the pending return document — no garment movement, no refund, no cash (the pending-touches-nothing rule). The refund decision follows approval.') }}
            </p>

            <x-ui.button type="button" wire:click="initiate" wire:loading.attr="disabled">
                <span wire:loading.remove wire:target="initiate">{{ __('Receive return') }}</span>
                <span wire:loading wire:target="initiate">{{ __('Receiving...') }}</span>
            </x-ui.button>
        </x-ui.card>
    </div>
    @endif
</div>
