<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Cash Handovers') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                @if($canReceive && ! $isAdmin)
                    {{ __('Your branch\'s handovers — pending rows addressed to you are waiting to be counted (WF-13).') }}
                @elseif($isAdmin)
                    {{ __('Every branch\'s cash handovers (WF-13).') }}
                @else
                    {{ __('Your cash handovers — hand the day\'s collected cash to your supervisor for counting (WF-13).') }}
                @endif
            </p>
        </div>
        @if($canInitiate)
        <div class="mt-4 sm:mt-0">
            <a href="{{ route('cash.handovers.create') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('New cash handover') }}
            </a>
        </div>
        @endif
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif

    @if($canInitiate && ! $isAdmin)
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 mb-6">
        <x-ui.kpi label="{{ __('Your cash balance') }}" :value="number_format($myBalance, 2)" icon="arrow-right-left" />
        <x-ui.kpi label="{{ __('What it means') }}" :value="__('Cash you have collected and not yet handed over')" tone="gray" />
    </div>
    @endif

    {{-- Filters --}}
    <x-ui.card class="mb-4">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Status') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="statusFilter">
                    <option value="">{{ __('All') }}</option>
                    <option value="pending">{{ __('Pending') }}</option>
                    <option value="matched">{{ __('Matched') }}</option>
                    <option value="mismatched">{{ __('Mismatched') }}</option>
                    <option value="resolved">{{ __('Resolved') }}</option>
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
                    <x-ui.table.th label="{{ __('Handover') }}" />
                    @if($isAdmin || $canReceive)
                    <x-ui.table.th label="{{ __('Branch') }}" />
                    <x-ui.table.th label="{{ __('From') }}" />
                    <x-ui.table.th label="{{ __('To') }}" />
                    @endif
                    <x-ui.table.th label="{{ __('Entered') }}" numeric />
                    <x-ui.table.th label="{{ __('Counted') }}" numeric />
                    <x-ui.table.th label="{{ __('Difference') }}" numeric />
                    <x-ui.table.th label="{{ __('Initiated') }}" />
                    <x-ui.table.th label="{{ __('Status') }}" />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($handovers as $handover)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">
                        <a href="{{ route('cash.handovers.show', $handover) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">
                            {{ __('Handover #(:id)', ['id' => $handover->id]) }}
                        </a>
                        @if($canReceive && $handover->status === 'pending' && (int) $handover->to_user_id === (int) auth()->id())
                        <x-ui.badge variant="amber" class="ml-2">{{ __('Count it') }}</x-ui.badge>
                        @endif
                    </x-ui.table.td>
                    @if($isAdmin || $canReceive)
                    <x-ui.table.td>{{ $handover->branch?->name }}</x-ui.table.td>
                    <x-ui.table.td>{{ $handover->fromUser?->full_name ?? $handover->fromUser?->username }}</x-ui.table.td>
                    <x-ui.table.td>{{ $handover->toUser?->full_name ?? $handover->toUser?->username }}</x-ui.table.td>
                    @endif
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $handover->salesperson_entered_amount, 2) }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $handover->status === 'pending' ? '—' : number_format((float) $handover->supervisor_entered_amount, 2) }}</x-ui.table.td>
                    <x-ui.table.td numeric class="{{ $handover->status === 'mismatched' ? 'text-amber-700! dark:text-amber-300! font-medium' : 'text-gray-400!' }}">
                        {{ $handover->status === 'pending' ? '—' : number_format((float) $handover->discrepancy_amount, 2) }}
                    </x-ui.table.td>
                    <x-ui.table.td>{{ $handover->created_at?->format('Y-m-d H:i') }}</x-ui.table.td>
                    <x-ui.table.td>
                        @php
                            $handoverVariant = match($handover->status) {
                                'pending'    => 'amber',
                                'matched'    => 'emerald',
                                'mismatched' => 'red',
                                'resolved'   => 'gray',
                                default      => 'gray',
                            };
                        @endphp
                        <x-ui.badge :variant="$handoverVariant">{{ ucfirst($handover->status) }}</x-ui.badge>
                    </x-ui.table.td>
                </tr>
                @empty
                <x-ui.table.empty :message="__('No cash handovers in this view yet.')" :colspan="$isAdmin || $canReceive ? 9 : 6" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="6" />
        </x-ui.table.table>
        @if($handovers->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $handovers->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
