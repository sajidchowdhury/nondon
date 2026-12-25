<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Courier Settlements') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('Reconciled courier COD statements (WF-16) — the online channel cash account is credited at confirm.') }}
            </p>
        </div>
        <div class="mt-4 sm:mt-0">
            <a href="{{ route('courier.settlements.create') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('New courier settlement') }}
            </a>
        </div>
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif

    {{-- Filters --}}
    <x-ui.card class="mb-4">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Status') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="statusFilter">
                    <option value="">{{ __('All') }}</option>
                    <option value="reconciled">{{ __('Reconciled') }}</option>
                    <option value="disputed">{{ __('Disputed') }}</option>
                    <option value="adjusted">{{ __('Adjusted') }}</option>
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('From') }}" class="w-full sm:w-44">
                <x-ui.input type="date" wire:model.live="dateFrom" :disabled="$dateFilterLocked ? 'disabled' : null" :title="$dateFilterLocked ? __('Non-admins are pinned to today (ADR-018)') : null" class="{{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </x-ui.field>
            <x-ui.field label="{{ __('To') }}" class="w-full sm:w-44">
                <x-ui.input type="date" wire:model.live="dateTo" :disabled="$dateFilterLocked ? 'disabled' : null" :title="$dateFilterLocked ? __('Non-admins are pinned to today (ADR-018)') : null" class="{{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </x-ui.field>
        </x-ui.filter-bar>
        <div class="flex justify-end mt-3">
            <x-ui.button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-ui.button>
        </div>
    </x-ui.card>

    {{-- List --}}
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Settlement') }}" />
                    <x-ui.table.th label="{{ __('Date') }}" />
                    <x-ui.table.th label="{{ __('Collected') }}" numeric />
                    <x-ui.table.th label="{{ __('Net credited') }}" numeric />
                    <x-ui.table.th label="{{ __('Lines') }}" numeric />
                    <x-ui.table.th label="{{ __('Reconciled by') }}" />
                    <x-ui.table.th label="{{ __('Status') }}" />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($settlements as $settlement)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">
                        <a href="{{ route('courier.settlements.show', $settlement) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">
                            {{ $settlement->settlement_number }}
                        </a>
                        @if(in_array($settlement->id, $disputedIds))
                        <x-ui.badge variant="red" class="ml-2">{{ __('Discrepancies') }}</x-ui.badge>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.td>{{ $settlement->settlement_date->format('Y-m-d') }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $settlement->total_cod_collected, 2) }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $settlement->net_amount_received, 2) }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-center!">{{ $settlement->lines_count }}</x-ui.table.td>
                    <x-ui.table.td>{{ $settlement->reconciler?->full_name ?? $settlement->reconciler?->username }}</x-ui.table.td>
                    <x-ui.table.td>
                        @php
                            $settlementVariant = match($settlement->status) {
                                'reconciled' => 'emerald',
                                'disputed'   => 'red',
                                'adjusted'   => 'amber',
                                default      => 'gray',
                            };
                        @endphp
                        <x-ui.badge :variant="$settlementVariant">{{ $settlement->statusLabel() }}</x-ui.badge>
                    </x-ui.table.td>
                </tr>
                @empty
                <x-ui.table.empty message="{{ __('No courier settlements yet.') }}" colspan="7" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="7" />
        </x-ui.table.table>
        @if($settlements->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $settlements->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
