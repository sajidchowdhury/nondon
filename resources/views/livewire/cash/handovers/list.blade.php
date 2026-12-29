<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Hand over cash') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                @if($isAdmin)
                    {{ __('Every branch\'s handovers — who handed cash to whom, and whether it was counted.') }}
                @elseif($canReceive)
                    {{ __('Your branch\'s handovers. Cash handed to you waits at the top of this screen for your count.') }}
                @else
                    {{ __('Hand over your cash at the end of your shift — a colleague counts it and it goes to the branch drawer.') }}
                @endif
            </p>
        </div>
        @if($canInitiate)
        <div class="mt-4 sm:mt-0">
            <a href="{{ route('cash.handovers.create') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('Hand over my cash') }}
            </a>
        </div>
        @endif
    </div>

    {{-- THE COUNT, RIGHT HERE (the owner's report, 2026-12-29: no hassle) —
         the handovers addressed to this user, counted on this screen through
         the SAME service the detail screen calls. --}}
    @if($waitingForMe->isNotEmpty())
    <x-ui.card :title="__('Waiting for you to count (:count)', ['count' => $waitingForMe->count()])" class="mb-6">
        <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Count the cash in front of the person who handed it to you, type what you count, and confirm. It reaches the branch drawer the moment you do.') }}</p>

        @if($notice)
        <div class="mt-4 rounded-md bg-emerald-50 dark:bg-emerald-950/50 p-4">
            <p class="text-sm text-emerald-800 dark:text-emerald-300">{{ $notice }}</p>
        </div>
        @endif

        @if($countError)
        <div class="mt-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4">
            <p class="text-sm text-red-800 dark:text-red-300">{{ $countError }}</p>
        </div>
        @endif

        @foreach($waitingForMe as $handover)
        <div class="mt-4 flex flex-col gap-3 rounded-md border border-border p-4 sm:flex-row sm:items-end">
            <div class="flex-1">
                <p class="text-sm font-medium text-gray-900 dark:text-white">
                    {{ $handover->fromUser?->full_name ?? $handover->fromUser?->username }}
                    <span class="font-normal text-gray-600 dark:text-gray-400">{{ __('says they handed you') }}</span>
                    <span class="tabular-nums">{{ number_format((float) $handover->salesperson_entered_amount, 2) }}</span>
                </p>
                <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $handover->created_at?->format('Y-m-d H:i') }} · <a href="{{ route('cash.handovers.show', $handover) }}" wire:navigate class="text-brand-600 hover:underline dark:text-brand-400">{{ __('Open the handover') }}</a></p>
            </div>
            <x-ui.field :label="__('You counted')" class="w-full sm:w-44">
                <x-ui.input type="number" step="0.01" min="0" wire:model="counted.{{ $handover->id }}" class="mt-1" />
            </x-ui.field>
            <x-ui.button
                x-data
                class="shrink-0"
                @click="$dispatch('confirm', { id: 'quick-receive-{{ $handover->id }}', title: {{ Js::from(__('Confirm this count?')) }}, message: {{ Js::from(__('The amount you typed moves to the branch drawer now.')) }}, confirmText: {{ Js::from(__('Confirm count')) }} })">
                {{ __('Confirm count') }}
            </x-ui.button>
        </div>
        @endforeach
    </x-ui.card>
    @endif

    @if(session('success'))
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif

    @if($canInitiate && ! $isAdmin)
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 mb-6">
        <x-ui.kpi label="{{ __('Your cash in hand') }}" :value="number_format($myBalance, 2)" icon="arrow-right-left" />
        <x-ui.kpi label="{{ __('What it means') }}" :value="__('Cash you collected and have not handed over yet')" tone="gray" :delta="$myBalance > 0 ? __('Hand it over before you leave — the day\'s closing counts the branch drawer only.') : __('All handed over — nothing more to do here.')" />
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
                    @endif
                    @if($isAdmin || $isReceiver)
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
                        @if($isReceiver && $handover->status === 'pending' && (int) $handover->to_user_id === (int) auth()->id())
                        <x-ui.badge variant="amber" class="ml-2">{{ __('Count it') }}</x-ui.badge>
                        @endif
                    </x-ui.table.td>
                    @if($isAdmin || $canReceive)
                    <x-ui.table.td>{{ $handover->branch?->name }}</x-ui.table.td>
                    @endif
                    @if($isAdmin || $isReceiver)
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
                <x-ui.table.empty :message="__('No cash handovers in this view yet.')" :colspan="($isAdmin || $canReceive ? 1 : 0) + ($isAdmin || $isReceiver ? 2 : 0) + 6" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="6" />
        </x-ui.table.table>
        @if($handovers->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $handovers->links() }}</div>
        @endif
    </x-ui.table.wrapper>

    {{-- The quick count's confirm — one listener for every waiting row. --}}
    <span x-data @confirm-yes.window="($event.detail.id ?? '').startsWith('quick-receive-') && $wire.quickReceive(Number($event.detail.id.slice(14)))" class="hidden" aria-hidden="true"></span>
    <x-ui.confirm tone="brand" />
</div>
