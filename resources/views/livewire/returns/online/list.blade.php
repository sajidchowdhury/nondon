<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Online Returns') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('WF-11 — receive, path determination, refunds. Path B returns route to the original branch for the refund.') }}</p>
        </div>
        @can('initiateOnline', \App\Modules\Returns\Models\SalesReturn::class)
        <a href="{{ route('returns.online.initiate') }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
            {{ __('New Online Return') }}
        </a>
        @endcan
    </div>

    {{-- The transactional return-number lookup (ADR-018: single record, any date) --}}
    <x-ui.card class="mb-6">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Find by return number') }}" class="w-full sm:flex-1 sm:min-w-52">
                <x-ui.input id="orl-number" type="text" wire:model="returnNumberSearch" wire:keydown.enter="lookupReturn"
                    placeholder="{{ __('e.g. RET-25-00012') }}" />
            </x-ui.field>
            <div class="flex items-end pb-0.5">
                <x-ui.button variant="secondary" size="md" type="button" wire:click="lookupReturn">{{ __('Open return') }}</x-ui.button>
            </div>
        </x-ui.filter-bar>
        <p class="mt-2 text-xs text-gray-400 dark:text-gray-500">{{ __('A route-back transfer\'s notes name the return — type that number here. Single-return lookup is any date (ADR-018); the list below stays pinned to the operations window.') }}</p>

        @if($lookupError)
        <div class="mt-3 rounded-md bg-amber-50 dark:bg-amber-950/50 border-l-4 border-amber-500 p-3">
            <p class="text-sm text-amber-800 dark:text-amber-300">{{ $lookupError }}</p>
        </div>
        @endif
    </x-ui.card>

    {{-- Filters --}}
    <x-ui.card class="mb-6">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Status') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="statusFilter" aria-label="{{ __('Refund status') }}">
                    <option value="">{{ __('All Statuses') }}</option>
                    @foreach(\App\Modules\Returns\Models\SalesReturn::REFUND_STATUSES as $status)
                    <option value="{{ $status }}">{{ ucfirst($status) }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Customer phone') }}" class="w-full sm:flex-1 sm:min-w-52">
                <x-ui.input id="orl-phone" type="text" wire:model.live.debounce.400ms="phoneSearch" placeholder="{{ __('e.g. 01712...') }}" />
            </x-ui.field>
            <x-ui.field label="{{ __('Created from') }}" class="w-full sm:w-44">
                <x-ui.input id="orl-date-from" type="date" wire:model.live="dateFrom" value="{{ $dateFrom }}"
                    :disabled="$dateFilterLocked ? 'disabled' : null" :title="$dateFilterLocked ? __('Online return activity history is limited to today (admin-only range). Use the return-number lookup for older returns.') : null"
                    class="{{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </x-ui.field>
            <x-ui.field label="{{ __('Created to') }}" class="w-full sm:w-44">
                <x-ui.input id="orl-date-to" type="date" wire:model.live="dateTo" value="{{ $dateTo }}"
                    :disabled="$dateFilterLocked ? 'disabled' : null" :title="$dateFilterLocked ? __('Online return activity history is limited to today (admin-only range). Use the return-number lookup for older returns.') : null"
                    class="{{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </x-ui.field>
        </x-ui.filter-bar>
        @if($statusFilter || $phoneSearch || ($dateFrom && $dateTo && !$dateFilterLocked))
        <div class="mt-3"><x-ui.button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-ui.button></div>
        @endif
        @if($dateFilterLocked)
        <p class="mt-3 text-xs text-gray-400 dark:text-gray-500">{{ __('Showing today\'s online return activity. Date-range history is admin-only (ADR-018).') }}</p>
        @endif
    </x-ui.card>

    {{-- Table --}}
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Number') }}" />
                    <x-ui.table.th label="{{ __('Order') }}" />
                    <x-ui.table.th label="{{ __('Customer') }}" />
                    <x-ui.table.th label="{{ __('Processing branch') }}" />
                    <x-ui.table.th label="{{ __('Items') }}" numeric />
                    <x-ui.table.th label="{{ __('Refund') }}" numeric />
                    <x-ui.table.th label="{{ __('Path') }}" />
                    <x-ui.table.th label="{{ __('State') }}" />
                    <x-ui.table.th label="{{ __('Actions') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($returns as $return)
                @php
                    $rowState = $this->rowState($return);
                    $refundVariant = match($return->refund_status) {
                        'pending'   => 'amber',
                        'approved'  => 'emerald',
                        'rejected'  => 'red',
                        'completed' => 'emerald',
                        default     => 'gray',
                    };
                @endphp
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60" wire:key="return-{{ $return->id }}">
                    <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">{{ $return->return_number }}</x-ui.table.td>
                    <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $return->originalOnlineOrder?->order_number ?? __('—') }}</x-ui.table.td>
                    <x-ui.table.td class="text-gray-900! dark:text-white!">
                        {{ $return->customer?->phone }}
                        @if($return->customer?->name)
                        <span class="text-gray-500 dark:text-gray-400">· {{ $return->customer->name }}</span>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.td>{{ $return->branch?->code }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $return->items_count }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $return->total_refund_amount, 2) }}</x-ui.table.td>
                    <x-ui.table.td>
                        @php $rowPath = $paths[$return->id] ?? null; @endphp
                        @if($rowPath)
                        <x-ui.badge variant="gray" dot>{{ __('Path :path', ['path' => $rowPath]) }}</x-ui.badge>
                        @else
                        <span class="text-xs text-gray-400 dark:text-gray-500">—</span>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.td>
                        @if($rowState === 'refund-held')
                        <x-ui.badge variant="amber"
                            title="{{ __('Waiting for courier settlement — the money is with the courier until WF-16 lands. The refund clears after settlement.') }}">
                            {{ __('Refund held (COD)') }}
                        </x-ui.badge>
                        @elseif($rowState === 'routed')
                        <x-ui.badge variant="amber">{{ __('Routed — branch refund due') }}</x-ui.badge>
                        @else
                        <x-ui.badge :variant="$refundVariant">{{ ucfirst($return->refund_status) }}</x-ui.badge>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.row-actions>
                        <a href="{{ route('returns.online.show', ['returnId' => $return->id]) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('View') }}</a>
                    </x-ui.table.row-actions>
                </tr>
                @empty
                <x-ui.table.empty message="{{ __('No online returns found.') }}" colspan="9" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="9" />
        </x-ui.table.table>
        @if($returns->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $returns->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
