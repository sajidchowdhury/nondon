<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Returns') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Customer returns management (WF-10).') }}</p>
        </div>
        @can('initiatePhysical', \App\Modules\Returns\Models\SalesReturn::class)
        <a href="{{ route('returns.initiate') }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
            {{ __('New Return') }}
        </a>
        @endcan
    </div>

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
            @if(!$dateFilterLocked)
            <x-ui.field label="{{ __('Branch') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="branchFilter" aria-label="{{ __('Branch') }}">
                    <option value="">{{ __('All Branches') }}</option>
                    @foreach($branches as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            @endif
            <x-ui.field label="{{ __('Customer phone') }}" class="w-full sm:flex-1 sm:min-w-52">
                <x-ui.input id="rl-phone" type="text" wire:model.live.debounce.400ms="phoneSearch" placeholder="{{ __('e.g. 01712...') }}" />
            </x-ui.field>
            <x-ui.field label="{{ __('Created from') }}" class="w-full sm:w-44">
                <x-ui.input id="rl-date-from" type="date" wire:model.live="dateFrom" value="{{ $dateFrom }}"
                    :disabled="$dateFilterLocked ? 'disabled' : null" :title="$dateFilterLocked ? __('Return activity history is limited to today (admin-only range).') : null"
                    class="{{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </x-ui.field>
            <x-ui.field label="{{ __('Created to') }}" class="w-full sm:w-44">
                <x-ui.input id="rl-date-to" type="date" wire:model.live="dateTo" value="{{ $dateTo }}"
                    :disabled="$dateFilterLocked ? 'disabled' : null" :title="$dateFilterLocked ? __('Return activity history is limited to today (admin-only range).') : null"
                    class="{{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </x-ui.field>
        </x-ui.filter-bar>
        @if($statusFilter || $phoneSearch || (!$dateFilterLocked && $branchFilter) || ($dateFrom && $dateTo && !$dateFilterLocked))
        <div class="mt-3"><x-ui.button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-ui.button></div>
        @endif
        @if($dateFilterLocked)
        <p class="mt-3 text-xs text-gray-400 dark:text-gray-500">{{ __('Showing today return activity. Date-range history is admin-only (ADR-018).') }}</p>
        @endif
    </x-ui.card>

    {{-- Table --}}
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Number') }}" />
                    <x-ui.table.th label="{{ __('Original invoice') }}" />
                    <x-ui.table.th label="{{ __('Customer') }}" />
                    <x-ui.table.th label="{{ __('Branch') }}" />
                    <x-ui.table.th label="{{ __('Items') }}" numeric />
                    <x-ui.table.th label="{{ __('Refund') }}" numeric />
                    <x-ui.table.th label="{{ __('Status') }}" />
                    <x-ui.table.th label="{{ __('Actions') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($returns as $return)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">{{ $return->return_number }}</x-ui.table.td>
                    <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $return->originalSaleInvoice?->invoice_number ?? __('—') }}</x-ui.table.td>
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
                        @php
                            $refundVariant = match($return->refund_status) {
                                'pending'   => 'amber',
                                'approved'  => 'emerald',
                                'rejected'  => 'red',
                                'completed' => 'emerald',
                                default     => 'gray',
                            };
                        @endphp
                        <x-ui.badge :variant="$refundVariant">{{ ucfirst($return->refund_status) }}</x-ui.badge>
                    </x-ui.table.td>
                    <x-ui.table.row-actions>
                        <a href="{{ route('returns.show', $return) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('View') }}</a>
                    </x-ui.table.row-actions>
                </tr>
                @empty
                <x-ui.table.empty message="{{ __('No returns found.') }}" colspan="8" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="8" />
        </x-ui.table.table>
        @if($returns->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $returns->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
