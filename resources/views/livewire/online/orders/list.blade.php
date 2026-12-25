<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Online Orders') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Online-channel order management (WF-8).') }}</p>
        </div>
        @can('create', \App\Modules\Online\Models\OnlineOrder::class)
        <a href="{{ route('online.orders.create') }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
            {{ __('New Order') }}
        </a>
        @endcan
    </div>

    {{-- Filters --}}
    <x-ui.card class="mb-6">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Status') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="statusFilter">
                    <option value="">{{ __('All Statuses') }}</option>
                    @foreach(\App\Modules\Online\Models\OnlineOrder::statusLabels() as $s => $label)
                    <option value="{{ $s }}">{{ $label }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Payment status') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="paymentStatusFilter">
                    <option value="">{{ __('All Payment Statuses') }}</option>
                    @foreach(\App\Modules\Online\Models\OnlineOrder::paymentStatusLabels() as $ps => $label)
                    <option value="{{ $ps }}">{{ $label }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Customer phone') }}" class="w-full sm:flex-1 sm:min-w-52">
                <x-ui.input id="ol-phone" type="text" wire:model.live.debounce.400ms="phoneSearch" placeholder="{{ __('e.g. 01712...') }}" />
            </x-ui.field>
            <x-ui.field label="{{ __('Created from') }}" class="w-full sm:w-44">
                <x-ui.input id="ol-date-from" type="date" wire:model.live="dateFrom" value="{{ $dateFrom }}"
                    :disabled="$dateFilterLocked ? 'disabled' : null" :title="$dateFilterLocked ? __('Order activity history is limited to today (admin-only range).') : null"
                    class="{{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </x-ui.field>
            <x-ui.field label="{{ __('Created to') }}" class="w-full sm:w-44">
                <x-ui.input id="ol-date-to" type="date" wire:model.live="dateTo" value="{{ $dateTo }}"
                    :disabled="$dateFilterLocked ? 'disabled' : null" :title="$dateFilterLocked ? __('Order activity history is limited to today (admin-only range).') : null"
                    class="{{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </x-ui.field>
        </x-ui.filter-bar>
        @if($statusFilter || $paymentStatusFilter || $phoneSearch || ($dateFrom && $dateTo && !$dateFilterLocked))
        <div class="mt-3"><x-ui.button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-ui.button></div>
        @endif
        @if($dateFilterLocked)
        <p class="mt-3 text-xs text-gray-400 dark:text-gray-500">{{ __('Showing today order activity. Date-range history is admin-only (ADR-018).') }}</p>
        @endif
    </x-ui.card>

    {{-- Table --}}
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Number') }}" />
                    <x-ui.table.th label="{{ __('Customer') }}" />
                    <x-ui.table.th label="{{ __('Items') }}" numeric />
                    <x-ui.table.th label="{{ __('Total') }}" numeric />
                    <x-ui.table.th label="{{ __('Status') }}" />
                    <x-ui.table.th label="{{ __('Payment') }}" />
                    <x-ui.table.th label="{{ __('Age') }}" />
                    <x-ui.table.th label="{{ __('Actions') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($orders as $order)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">{{ $order->order_number }}</x-ui.table.td>
                    <x-ui.table.td class="text-gray-900! dark:text-white!">
                        {{ $order->customer?->phone }}
                        @if($order->customer?->name)
                        <span class="text-gray-500 dark:text-gray-400">· {{ $order->customer->name }}</span>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $order->items_count }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $order->total_amount, 2) }}</x-ui.table.td>
                    <x-ui.table.td>
                        @php
                            // docs/22 §3.1 single mapping: in-flight order stages share
                            // amber (stage detail stays in the label); delivered=paid=
                            // emerald; cancelled=red; unknown=gray.
                            $orderVariant = match($order->status) {
                                'pending_confirmation', 'transfers_pending', 'transfers_dispatched',
                                'transfers_received', 'courier_dispatched' => 'amber',
                                'delivered'  => 'emerald',
                                'cancelled'  => 'red',
                                default      => 'gray',
                            };
                        @endphp
                        <x-ui.badge :variant="$orderVariant">{{ $order->statusLabel() }}</x-ui.badge>
                    </x-ui.table.td>
                    <x-ui.table.td>
                        @php
                            $paymentVariant = match($order->payment_status) {
                                'unpaid', 'cod_pending' => 'amber',
                                'advance_received', 'cod_settled' => 'emerald',
                                'refunded' => 'red',
                                default    => 'gray',
                            };
                        @endphp
                        <x-ui.badge :variant="$paymentVariant">{{ $order->paymentStatusLabel() }}</x-ui.badge>
                    </x-ui.table.td>
                    <x-ui.table.td title="{{ $order->created_at?->format('Y-m-d H:i') }}">{{ $order->created_at?->diffForHumans(short: true) }}</x-ui.table.td>
                    <x-ui.table.row-actions>
                        <a href="{{ route('online.orders.show', $order) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('View') }}</a>
                    </x-ui.table.row-actions>
                </tr>
                @empty
                <x-ui.table.empty message="{{ __('No online orders found.') }}" colspan="8" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="8" />
        </x-ui.table.table>
        @if($orders->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $orders->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
