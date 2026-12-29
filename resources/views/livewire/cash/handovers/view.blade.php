<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Cash Handover #(:id)', ['id' => $handover->id]) }}</h1>
            <div class="mt-2 flex flex-wrap items-center gap-2">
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
                <x-ui.badge variant="gray">{{ $handover->branch?->name }}</x-ui.badge>
            </div>
        </div>
        <a href="{{ route('cash.handovers.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300 mt-4 sm:mt-0">{{ __('Back to handovers') }}</a>
    </div>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        {{-- The honest record --}}
        <x-ui.card title="{{ __('The record') }}" class="lg:col-span-2">
            <dl class="grid grid-cols-1 gap-5 sm:grid-cols-2">
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Handed over by') }}</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $handover->fromUser?->full_name ?? $handover->fromUser?->username }}</dd>
                    <dd class="mt-0.5 text-xs text-gray-500">{{ $handover->salesperson_confirmed_at?->format('Y-m-d H:i') }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Counted by') }}</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $handover->toUser?->full_name ?? $handover->toUser?->username }}</dd>
                    <dd class="mt-0.5 text-xs text-gray-500">{{ $handover->supervisor_confirmed_at?->format('Y-m-d H:i') ?? __('Not counted yet') }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Salesperson entered') }}</dt>
                    <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $handover->salesperson_entered_amount, 2) }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Counted amount') }}</dt>
                    <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-900 dark:text-white">{{ $handover->status === 'pending' ? '—' : number_format((float) $handover->supervisor_entered_amount, 2) }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Difference') }}</dt>
                    <dd class="mt-1 text-sm {{ $handover->status === 'mismatched' ? 'text-amber-700 dark:text-amber-300 font-medium' : 'text-gray-900 dark:text-white' }}">
                        {{ $handover->status === 'pending' ? '—' : number_format((float) $handover->discrepancy_amount, 2) }}
                    </dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Money moved') }}</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">
                        {{ $handover->status === 'pending' ? __('Nothing yet — money moves when the counter confirms the count.') : __('The counted amount moved to the branch drawer.') }}
                    </dd>
                </div>
            </dl>

            @if($handover->status === 'mismatched')
            <div class="mt-5 rounded-md bg-amber-50 dark:bg-amber-950/50 p-4">
                <p class="text-sm text-amber-800 dark:text-amber-300">
                    {{ __('The counted amount was moved to the branch drawer. The difference (:difference) stays on the salesperson\'s account until the Main Branch Admin resolves it — nothing was written off.', ['difference' => number_format(abs((float) $handover->discrepancy_amount), 2)]) }}
                </p>
            </div>
            @endif

            @if($handover->status === 'resolved')
            <div class="mt-5 rounded-md bg-gray-50 dark:bg-gray-800/60 p-4">
                <p class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Resolved by :name on :date', ['name' => $handover->resolver?->full_name ?? $handover->resolver?->username ?? '—', 'date' => $handover->resolved_at?->format('Y-m-d H:i') ?? '—']) }}</p>
                @if($handover->resolution_notes)
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $handover->resolution_notes }}</p>
                @endif
            </div>
            @endif
        </x-ui.card>

        {{-- Receive / count --}}
        <div>
            @if($canReceive)
            <x-ui.card title="{{ __('Count the cash') }}">
                <x-ui.field label="{{ __('Amount you counted') }}" name="countedAmount">
                    <x-ui.input type="number" step="0.01" min="0" wire:model="countedAmount" class="mt-1" />
                </x-ui.field>
                <x-ui.field label="{{ __('Optional note') }}" name="note" class="mt-4">
                    <x-ui.textarea wire:model="note" rows="2" class="mt-1"></x-ui.textarea>
                </x-ui.field>

                @if($errorMessage)
                <div class="mt-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4">
                    <p class="text-sm text-red-800 dark:text-red-300">{{ $errorMessage }}</p>
                </div>
                @endif

                <div class="mt-5">
                    <x-ui.button
                        x-data
                        class="w-full"
                        @click="$dispatch('confirm', { id: 'handover-receive', title: {{ Js::from(__('Confirm the counted amount?')) }}, message: {{ Js::from(__('The counted amount moves to the branch drawer now — a difference stays on the salesperson account.')) }}, confirmText: {{ Js::from(__('Confirm count')) }} })">
                        {{ __('Confirm count') }}
                    </x-ui.button>
                </div>
            </x-ui.card>
            @elseif($handover->status === 'pending')
            <x-ui.card title="{{ __('Waiting to be counted') }}">
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Only the colleague named on this handover can count it.') }}</p>
            </x-ui.card>
            @endif

            @if($outcome)
            <x-ui.card class="mt-4" title="{{ $outcome['matched'] ? __('Counts match') : __('Counts differ') }}">
                @if($outcome['matched'])
                <x-ui.badge variant="emerald">{{ __('Matched') }}</x-ui.badge>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
                    {{ __('The counted amount :counted moved to the branch drawer.', ['counted' => $outcome['counted']]) }}
                    {{ (float) $outcome['salesperson_balance_after'] > 0
                        ? __(':left is still in :giver\'s cash box — they can hand it over any time.', ['left' => $outcome['salesperson_balance_after'], 'giver' => $handover->fromUser?->full_name ?? $handover->fromUser?->username])
                        : __('Their cash box is empty — nothing more to hand over.') }}
                </p>
                @else
                <x-ui.badge variant="red">{{ __('Mismatch') }}</x-ui.badge>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
                    {{ __('The counted amount :counted moved to the branch drawer. The difference :residue stays on the salesperson\'s account until the Main Branch Admin resolves it.', ['counted' => $outcome['counted'], 'residue' => $outcome['residue']]) }}
                </p>
                @endif
                <dl class="mt-3 grid grid-cols-2 gap-3 text-sm">
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Salesperson balance now') }}</dt>
                        <dd class="tabular-nums text-gray-900 dark:text-white">{{ $outcome['salesperson_balance_after'] }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Branch drawer now') }}</dt>
                        <dd class="tabular-nums text-gray-900 dark:text-white">{{ $outcome['branch_balance_after'] }}</dd>
                    </div>
                </dl>
            </x-ui.card>
            @endif
        </div>
    </div>

    <span x-data @confirm-yes.window="$event.detail.id === 'handover-receive' && $wire.receiveHandover()" class="hidden" aria-hidden="true"></span>
    <x-ui.confirm tone="brand" />
</div>
