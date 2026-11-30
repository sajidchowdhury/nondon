<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Online Returns') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('WF-11 — receive, path determination, refunds. Path B returns route to the original branch for the refund.') }}</p>
        </div>
        @can('initiateOnline', \App\Modules\Returns\Models\SalesReturn::class)
        <a href="{{ route('returns.online.initiate') }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm">
            {{ __('New Online Return') }}
        </a>
        @endcan
    </div>

    {{-- The transactional return-number lookup (ADR-018: single record, any date) --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-4 mb-6">
        <div class="flex flex-col sm:flex-row gap-3 sm:items-end">
            <div class="flex-1">
                <label for="orl-number" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Find by return number') }}</label>
                <input id="orl-number" type="text" wire:model="returnNumberSearch" wire:keydown.enter="lookupReturn"
                    placeholder="{{ __('e.g. RET-25-00012') }}"
                    class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white" />
            </div>
            <button type="button" wire:click="lookupReturn"
                class="px-4 py-2 border border-emerald-600 text-emerald-700 dark:text-emerald-300 text-sm font-medium rounded-md shadow-sm hover:bg-emerald-50 dark:hover:bg-emerald-900/30">
                {{ __('Open return') }}
            </button>
        </div>
        <p class="mt-2 text-xs text-gray-400 dark:text-gray-500">{{ __('A route-back transfer\'s notes name the return — type that number here. Single-return lookup is any date (ADR-018); the list below stays pinned to the operations window.') }}</p>

        @if($lookupError)
        <div class="mt-3 rounded-md bg-amber-50 dark:bg-amber-900 border-l-4 border-amber-400 p-3">
            <p class="text-sm text-amber-800 dark:text-amber-200">{{ $lookupError }}</p>
        </div>
        @endif
    </div>

    {{-- Filters --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-4 mb-6">
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Status') }}</label>
                <select wire:model.live="statusFilter" aria-label="{{ __('Refund status') }}" class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white">
                    <option value="">{{ __('All Statuses') }}</option>
                    @foreach(\App\Modules\Returns\Models\SalesReturn::REFUND_STATUSES as $status)
                    <option value="{{ $status }}">{{ ucfirst($status) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="orl-phone" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Customer phone') }}</label>
                <input id="orl-phone" type="text" wire:model.live.debounce.400ms="phoneSearch" placeholder="{{ __('e.g. 01712...') }}"
                    class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white" />
            </div>
            <div>
                <label for="orl-date-from" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Created from') }}</label>
                <input id="orl-date-from" type="date" wire:model.live="dateFrom" value="{{ $dateFrom }}"
                    @if($dateFilterLocked) disabled title="{{ __('Online return activity history is limited to today (admin-only range). Use the return-number lookup for older returns.') }}" @endif
                    class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white {{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </div>
            <div>
                <label for="orl-date-to" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Created to') }}</label>
                <input id="orl-date-to" type="date" wire:model.live="dateTo" value="{{ $dateTo }}"
                    @if($dateFilterLocked) disabled title="{{ __('Online return activity history is limited to today (admin-only range). Use the return-number lookup for older returns.') }}" @endif
                    class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white {{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </div>
        </div>
        @if($statusFilter || $phoneSearch || ($dateFrom && $dateTo && !$dateFilterLocked))
        <div class="mt-3"><button wire:click="clearFilters" class="text-sm text-gray-500 hover:text-gray-700">{{ __('Clear filters') }}</button></div>
        @endif
        @if($dateFilterLocked)
        <p class="mt-3 text-xs text-gray-400 dark:text-gray-500">{{ __('Showing today\'s online return activity. Date-range history is admin-only (ADR-018).') }}</p>
        @endif
    </div>

    {{-- Table --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Number') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Order') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Customer') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Processing branch') }}</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Items') }}</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Refund') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Path') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('State') }}</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                    @forelse($returns as $return)
                    @php
                        $rowState = $this->rowState($return);
                    @endphp
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700" wire:key="return-{{ $return->id }}">
                        <td class="px-6 py-4 text-sm font-medium text-gray-900 dark:text-white">{{ $return->return_number }}</td>
                        <td class="px-6 py-4 text-sm font-mono text-gray-900 dark:text-white">{{ $return->originalOnlineOrder?->order_number ?? __('—') }}</td>
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">
                            {{ $return->customer?->phone }}
                            @if($return->customer?->name)
                            <span class="text-gray-500 dark:text-gray-400">· {{ $return->customer->name }}</span>
                            @endif
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">{{ $return->branch?->code }}</td>
                        <td class="px-6 py-4 text-sm text-right text-gray-900 dark:text-white">{{ $return->items_count }}</td>
                        <td class="px-6 py-4 text-sm text-right text-gray-900 dark:text-white">{{ number_format((float) $return->total_refund_amount, 2) }}</td>
                        <td class="px-6 py-4 text-sm">
                            @php $rowPath = $paths[$return->id] ?? null; @endphp
                            @if($rowPath)
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-purple-100 text-purple-800 dark:bg-purple-900 dark:text-purple-200">
                                {{ __('Path :path', ['path' => $rowPath]) }}
                            </span>
                            @else
                            <span class="text-xs text-gray-400 dark:text-gray-500">—</span>
                            @endif
                        </td>
                        <td class="px-6 py-4 text-sm">
                            @if($rowState === 'refund-held')
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-orange-100 text-orange-800 dark:bg-orange-900 dark:text-orange-200"
                                title="{{ __('Waiting for courier settlement — the money is with the courier until WF-16 lands. The refund clears after settlement.') }}">
                                {{ __('Refund held (COD)') }}
                            </span>
                            @elseif($rowState === 'routed')
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-teal-100 text-teal-800 dark:bg-teal-900 dark:text-teal-200">
                                {{ __('Routed — branch refund due') }}
                            </span>
                            @else
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium
                                @switch($return->refund_status)
                                    @case('pending') bg-yellow-100 text-yellow-800 dark:bg-yellow-900 dark:text-yellow-200 @break
                                    @case('approved') bg-teal-100 text-teal-800 dark:bg-teal-900 dark:text-teal-200 @break
                                    @case('rejected') bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200 @break
                                    @case('completed') bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200 @break
                                    @default bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200
                                @endswitch">
                                {{ ucfirst($return->refund_status) }}
                            </span>
                            @endif
                        </td>
                        <td class="px-6 py-4 text-right text-sm font-medium">
                            <a href="{{ route('returns.online.show', ['returnId' => $return->id]) }}" wire:navigate class="text-emerald-600 hover:text-emerald-900">{{ __('View') }}</a>
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="9" class="px-6 py-12 text-center text-sm text-gray-500 dark:text-gray-400">{{ __('No online returns found.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($returns->hasPages())
        <div class="px-6 py-3 border-t border-gray-200 dark:border-gray-700">{{ $returns->links() }}</div>
        @endif
    </div>
</div>
