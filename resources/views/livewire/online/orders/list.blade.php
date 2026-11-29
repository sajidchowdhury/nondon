<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Online Orders') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Online-channel order management (WF-8).') }}</p>
        </div>
        @can('create', \App\Modules\Online\Models\OnlineOrder::class)
        <a href="{{ route('online.orders.create') }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm">
            {{ __('New Order') }}
        </a>
        @endcan
    </div>

    {{-- Filters --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-4 mb-6">
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-5 gap-4">
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Status') }}</label>
                <select wire:model.live="statusFilter" class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white">
                    <option value="">{{ __('All Statuses') }}</option>
                    @foreach(\App\Modules\Online\Models\OnlineOrder::statusLabels() as $s => $label)
                    <option value="{{ $s }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Payment status') }}</label>
                <select wire:model.live="paymentStatusFilter" class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white">
                    <option value="">{{ __('All Payment Statuses') }}</option>
                    @foreach(\App\Modules\Online\Models\OnlineOrder::paymentStatusLabels() as $ps => $label)
                    <option value="{{ $ps }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="ol-phone" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Customer phone') }}</label>
                <input id="ol-phone" type="text" wire:model.live.debounce.400ms="phoneSearch" placeholder="{{ __('e.g. 01712...') }}"
                    class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white" />
            </div>
            <div>
                <label for="ol-date-from" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Created from') }}</label>
                <input id="ol-date-from" type="date" wire:model.live="dateFrom" value="{{ $dateFrom }}"
                    @if($dateFilterLocked) disabled title="{{ __('Order activity history is limited to today (admin-only range).') }}" @endif
                    class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white {{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </div>
            <div>
                <label for="ol-date-to" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Created to') }}</label>
                <input id="ol-date-to" type="date" wire:model.live="dateTo" value="{{ $dateTo }}"
                    @if($dateFilterLocked) disabled title="{{ __('Order activity history is limited to today (admin-only range).') }}" @endif
                    class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white {{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </div>
        </div>
        @if($statusFilter || $paymentStatusFilter || $phoneSearch || ($dateFrom && $dateTo && !$dateFilterLocked))
        <div class="mt-3"><button wire:click="clearFilters" class="text-sm text-gray-500 hover:text-gray-700">{{ __('Clear filters') }}</button></div>
        @endif
        @if($dateFilterLocked)
        <p class="mt-3 text-xs text-gray-400 dark:text-gray-500">{{ __('Showing today order activity. Date-range history is admin-only (ADR-018).') }}</p>
        @endif
    </div>

    {{-- Table --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Number') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Customer') }}</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Items') }}</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Total') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Status') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Payment') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Age') }}</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                    @forelse($orders as $order)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700">
                        <td class="px-6 py-4 text-sm font-medium text-gray-900 dark:text-white">{{ $order->order_number }}</td>
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">
                            {{ $order->customer?->phone }}
                            @if($order->customer?->name)
                            <span class="text-gray-500 dark:text-gray-400">· {{ $order->customer->name }}</span>
                            @endif
                        </td>
                        <td class="px-6 py-4 text-sm text-right text-gray-900 dark:text-white">{{ $order->items_count }}</td>
                        <td class="px-6 py-4 text-sm text-right text-gray-900 dark:text-white">{{ number_format((float) $order->total_amount, 2) }}</td>
                        <td class="px-6 py-4 text-sm">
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
                        </td>
                        <td class="px-6 py-4 text-sm">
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
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400" title="{{ $order->created_at?->format('Y-m-d H:i') }}">
                            {{ $order->created_at?->diffForHumans(short: true) }}
                        </td>
                        <td class="px-6 py-4 text-right text-sm font-medium">
                            <a href="{{ route('online.orders.show', $order) }}" wire:navigate class="text-emerald-600 hover:text-emerald-900">{{ __('View') }}</a>
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="8" class="px-6 py-12 text-center text-sm text-gray-500 dark:text-gray-400">{{ __('No online orders found.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($orders->hasPages())
        <div class="px-6 py-3 border-t border-gray-200 dark:border-gray-700">{{ $orders->links() }}</div>
        @endif
    </div>
</div>
