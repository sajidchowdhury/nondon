<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Transfers') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Inter-branch transfer requests.') }}</p>
        </div>
        @can('create', \App\Modules\Transfers\Models\TransferRequest::class)
        <a href="{{ route('transfers.create') }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
            {{ __('New Transfer') }}
        </a>
        @endcan
    </div>

    {{-- Filters --}}
    <x-ui.card class="mb-6">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Status') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="statusFilter">
                    <option value="">{{ __('All Statuses') }}</option>
                    @foreach(\App\Modules\Transfers\Models\TransferRequest::STATUSES as $s)
                    <option value="{{ $s }}">{{ ucfirst($s) }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Direction') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="directionFilter">
                    <option value="">{{ __('All Directions') }}</option>
                    <option value="incoming">{{ __('Incoming') }}</option>
                    <option value="outgoing">{{ __('Outgoing') }}</option>
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Requested from') }}" class="w-full sm:w-44">
                <x-ui.input id="tl-date-from" type="date" wire:model.live="dateFrom" value="{{ $dateFrom }}"
                    :disabled="$dateFilterLocked ? 'disabled' : null" :title="$dateFilterLocked ? __('Branch activity history is limited to today (admin-only range).') : null"
                    class="{{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </x-ui.field>
            <x-ui.field label="{{ __('Requested to') }}" class="w-full sm:w-44">
                <x-ui.input id="tl-date-to" type="date" wire:model.live="dateTo" value="{{ $dateTo }}"
                    :disabled="$dateFilterLocked ? 'disabled' : null" :title="$dateFilterLocked ? __('Branch activity history is limited to today (admin-only range).') : null"
                    class="{{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </x-ui.field>
        </x-ui.filter-bar>
        @if($statusFilter || $directionFilter || ($dateFrom && $dateTo && !$dateFilterLocked))
        <div class="mt-3"><x-ui.button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-ui.button></div>
        @endif
        @if($dateFilterLocked)
        <p class="mt-3 text-xs text-gray-400 dark:text-gray-500">{{ __('Showing today transfer activity for your branch. Date-range history is admin-only (ADR-018).') }}</p>
        @endif
    </x-ui.card>

    {{-- Table --}}
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Number') }}" />
                    <x-ui.table.th label="{{ __('From → To') }}" />
                    <x-ui.table.th label="{{ __('Status') }}" />
                    <x-ui.table.th label="{{ __('Requested by') }}" />
                    <x-ui.table.th label="{{ __('Date') }}" />
                    <x-ui.table.th label="{{ __('Items') }}" numeric />
                    <x-ui.table.th label="{{ __('Actions') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($transfers as $transfer)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">{{ $transfer->request_number }}</x-ui.table.td>
                    <x-ui.table.td class="text-gray-900! dark:text-white!">
                        {{ $transfer->fromBranch?->code }} → {{ $transfer->toBranch?->code }}
                        {{-- Session 4.5 (docs/17 §4.5 deliverable 3): online-bound
                             transfers surface the order they source. Regular Phase 3
                             transfers have no online_order_id and show nothing. --}}
                        @if($transfer->onlineOrder)
                        <a href="{{ route('online.orders.show', $transfer->onlineOrder) }}" wire:navigate
                           class="ml-1 inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-amber-50 text-amber-800 ring-1 ring-inset ring-amber-600/20 dark:bg-amber-950/50 dark:text-amber-300 dark:ring-amber-500/30 hover:bg-amber-100 dark:hover:bg-amber-950"
                           title="{{ __('This transfer sources an online order') }}">
                            {{ $transfer->onlineOrder->order_number }}
                        </a>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.td>
                        @php
                            $transferVariant = match($transfer->status) {
                                'pending'    => 'amber',
                                'approved'   => 'amber',
                                'dispatched' => 'amber',
                                'received'   => 'emerald',
                                'rejected'   => 'red',
                                'cancelled'  => 'gray',
                                'discrepancy' => 'red',
                                default      => 'gray',
                            };
                            // The challan flow's dispatched means "goods with
                            // the delivery man" — the owner reads it as
                            // pending receipt at the destination.
                            $transferLabel = $transfer->status === 'dispatched'
                                ? __('Pending receipt')
                                : ucfirst($transfer->status);
                        @endphp
                        <x-ui.badge :variant="$transferVariant">{{ $transferLabel }}</x-ui.badge>
                    </x-ui.table.td>
                    <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $transfer->requestedBy?->full_name ?? $transfer->requestedBy?->username }}</x-ui.table.td>
                    <x-ui.table.td>{{ $transfer->requested_at?->format('Y-m-d H:i') }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $transfer->items()->count() }}</x-ui.table.td>
                    <x-ui.table.row-actions>
                        <a href="{{ route('transfers.show', $transfer) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('View') }}</a>
                    </x-ui.table.row-actions>
                </tr>
                @empty
                <x-ui.table.empty message="{{ __('No transfer requests found.') }}" colspan="7" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="7" />
        </x-ui.table.table>
        @if($transfers->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $transfers->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
