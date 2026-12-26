<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Daily Cash Closings') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('One closing per branch per day — a snapshot of expected vs counted cash. Submitted closings never change (WF-14).') }}
            </p>
        </div>
        @if($canSubmit)
        <div class="mt-4 sm:mt-0">
            <a href="{{ route('cash.closings.create') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('Submit a closing') }}
            </a>
        </div>
        @endif
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif

    {{-- Filters --}}
    <x-ui.card class="mb-4">
        <x-ui.filter-bar>
            @if($isAdmin)
            <x-ui.field label="{{ __('Branch') }}" class="w-full sm:w-52">
                <x-ui.select wire:model.live="branchFilter">
                    <option value="">{{ __('All branches') }}</option>
                    @foreach($branches as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            @endif
            <x-ui.field label="{{ __('From') }}" class="w-full sm:w-44">
                <x-ui.input type="date" wire:model.live="dateFrom" />
            </x-ui.field>
            <x-ui.field label="{{ __('To') }}" class="w-full sm:w-44">
                <x-ui.input type="date" wire:model.live="dateTo" />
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
                    <x-ui.table.th label="{{ __('Closing day') }}" />
                    @if($isAdmin)
                    <x-ui.table.th label="{{ __('Branch') }}" />
                    @endif
                    <x-ui.table.th label="{{ __('Opening') }}" numeric />
                    <x-ui.table.th label="{{ __('Expected') }}" numeric />
                    <x-ui.table.th label="{{ __('Counted') }}" numeric />
                    <x-ui.table.th label="{{ __('Difference') }}" numeric />
                    <x-ui.table.th label="{{ __('Submitted by') }}" />
                    <x-ui.table.th label="{{ __('Status') }}" />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($closings as $closing)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">
                        <a href="{{ route('cash.closings.show', $closing) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">
                            {{ $closing->closing_date->format('Y-m-d') }}
                        </a>
                    </x-ui.table.td>
                    @if($isAdmin)
                    <x-ui.table.td>{{ $closing->branch?->name }}</x-ui.table.td>
                    @endif
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $closing->opening_cash, 2) }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $closing->expected_closing_cash, 2) }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $closing->counted_cash, 2) }}</x-ui.table.td>
                    <x-ui.table.td numeric class="{{ (float) $closing->discrepancy === 0.0 ? 'text-gray-400!' : 'font-medium ' . ((float) $closing->discrepancy < 0 ? 'text-red-700! dark:text-red-300!' : 'text-amber-700! dark:text-amber-300!') }}">
                        {{ number_format((float) $closing->discrepancy, 2) }}
                    </x-ui.table.td>
                    <x-ui.table.td>{{ $closing->submitter?->full_name ?? $closing->submitter?->username }}</x-ui.table.td>
                    <x-ui.table.td>
                        @php
                            $closingVariant = match($closing->status) {
                                'submitted'     => (float) $closing->discrepancy === 0.0 ? 'emerald' : 'amber',
                                'investigating' => 'amber',
                                'resolved'      => 'gray',
                                default         => 'gray',
                            };
                        @endphp
                        <x-ui.badge :variant="$closingVariant">{{ ucfirst($closing->status) }}</x-ui.badge>
                    </x-ui.table.td>
                </tr>
                @empty
                <x-ui.table.empty :message="__('No closings in this range yet.')" :colspan="$isAdmin ? 8 : 7" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="6" />
        </x-ui.table.table>
        @if($closings->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $closings->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
