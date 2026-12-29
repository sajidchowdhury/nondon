<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Resolve handover #(:id) — :branch', ['id' => $handover->id, 'branch' => $handover->branch?->name]) }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('The counted amount already moved to the drawer; the residue stays on the salesperson\'s account until you record what it is. Any ledger correction is an explicit, reasoned row you enter below — nothing is deducted automatically (WF-15).') }}
            </p>
        </div>
        <div class="mt-4 sm:mt-0 flex flex-col sm:items-end gap-2">
            <a href="{{ route('cash.discrepancies.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300">{{ __('Back to the queue') }}</a>
            <a href="{{ route('cash.handovers.show', $handover) }}" wire:navigate class="text-sm text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">{{ __('The handover') }}</a>
        </div>
    </div>

    <x-ui.card class="mb-6">
        <dl class="grid grid-cols-2 gap-4 sm:grid-cols-4">
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Salesperson') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $handover->fromUser?->full_name ?? $handover->fromUser?->username }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Entered') }}</dt>
                <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $handover->salesperson_entered_amount, 2) }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Counted (moved to the drawer)') }}</dt>
                <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $handover->supervisor_entered_amount, 2) }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Residue') }}</dt>
                <dd class="mt-1 text-lg font-semibold tabular-nums text-red-700 dark:text-red-300">{{ number_format($residue, 2) }}</dd>
            </div>
        </dl>
    </x-ui.card>

    @if($handover->status === 'mismatched')
    <x-ui.card :title="__('Record the resolution')" class="max-w-2xl">
        <x-ui.field label="{{ __('Decision') }}" name="decision">
            <x-ui.select wire:model="decision" class="mt-1">
                <option value="">{{ __('Choose…') }}</option>
                @foreach($decisions as $value)
                <option value="{{ $value }}">{{ ucfirst(str_replace('_', ' ', $value)) }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>
        <x-ui.field label="{{ __('Investigation findings / notes') }}" name="notes" class="mt-4" hint="{{ __('Required — the resolution must be documented.') }}">
            <x-ui.textarea wire:model="notes" rows="4" class="mt-1"></x-ui.textarea>
        </x-ui.field>

        <div class="mt-5">
            <div class="flex items-center justify-between">
                <p class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Ledger corrections — optional') }}</p>
                <x-ui.button variant="ghost" size="sm" wire:click="addAdjustment">+ {{ __('Add a correction') }}</x-ui.button>
            </div>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('e.g. a shortage accepted → a signed correction on the salesperson\'s account. Each correction names its account, a signed amount and a reason; nothing is derived from the decision.') }}</p>

            @foreach($adjustments as $index => $row)
            <div class="mt-3 rounded-md border border-border p-3 space-y-3" wire:key="adj-{{ $index }}">
                <x-ui.field :label="__('Account')" :name="'adjustments.'.$index.'.accountId'">
                    <x-ui.select wire:model="adjustments.{{ $index }}.accountId" class="mt-1">
                        <option value="">{{ __('Choose…') }}</option>
                        @foreach($accountOptions as $option)
                        <option value="{{ $option['id'] }}">{{ $option['label'] }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field :label="__('Signed amount')" :name="'adjustments.'.$index.'.amount'" hint="{{ __('e.g. -50.00 takes the un-reconciled 50.00 off the account; +50.00 adds it.') }}">
                    <x-ui.input type="number" step="0.01" wire:model="adjustments.{{ $index }}.amount" class="mt-1" />
                </x-ui.field>
                <x-ui.field :label="__('Reason (required)')" :name="'adjustments.'.$index.'.reason'">
                    <x-ui.input type="text" wire:model="adjustments.{{ $index }}.reason" class="mt-1" />
                </x-ui.field>
                <x-ui.button variant="ghost" size="sm" wire:click="removeAdjustment({{ $index }})">{{ __('Remove this correction') }}</x-ui.button>
            </div>
            @endforeach
        </div>

        @if($errorMessage)
        <div class="mt-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4">
            <p class="text-sm text-red-800 dark:text-red-300">{{ $errorMessage }}</p>
        </div>
        @endif

        <div class="mt-5">
            <x-ui.button
                x-data
                class="w-full"
                @click="$dispatch('confirm', { id: 'handover-resolve', title: {{ Js::from(__('Resolve this mismatch?')) }}, message: {{ Js::from(__('The resolution is final: the findings, the decision and any corrections you entered are recorded. The handover amounts never change.')) }}, confirmText: {{ Js::from(__('Record resolution')) }} })">
                {{ __('Record resolution') }}
            </x-ui.button>
        </div>
    </x-ui.card>
    @else
    <x-ui.card :title="__('Already resolved')">
        <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Resolved by :name on :date.', ['name' => $handover->resolver?->full_name ?? $handover->resolver?->username, 'date' => $handover->resolved_at?->format('Y-m-d H:i')]) }}</p>
        <p class="mt-2 text-sm text-gray-600 dark:text-gray-400 whitespace-pre-line">{{ $handover->resolution_notes }}</p>
    </x-ui.card>
    @endif

    <span x-data @confirm-yes.window="$event.detail.id === 'handover-resolve' && $wire.resolve()" class="hidden" aria-hidden="true"></span>
    <x-ui.confirm tone="brand" />
</div>
