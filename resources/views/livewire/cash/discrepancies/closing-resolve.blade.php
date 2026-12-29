<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Resolve closing :date — :branch', ['date' => $closing->closing_date->format('Y-m-d'), 'branch' => $closing->branch?->name]) }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('Investigate the day\'s ledger, record your findings and decision. Any ledger correction is an explicit, reasoned row you enter below — nothing is deducted automatically (WF-15).') }}
            </p>
        </div>
        <div class="mt-4 sm:mt-0 flex flex-col sm:items-end gap-2">
            <a href="{{ route('cash.discrepancies.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300">{{ __('Back to the queue') }}</a>
            <a href="{{ route('cash.closings.show', $closing) }}" wire:navigate class="text-sm text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">{{ __('The closing') }}</a>
        </div>
    </div>

    <x-ui.card class="mb-6">
        <dl class="grid grid-cols-2 gap-4 sm:grid-cols-4">
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Opening') }}</dt>
                <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $closing->opening_cash, 2) }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Expected') }}</dt>
                <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $closing->expected_closing_cash, 2) }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Counted') }}</dt>
                <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $closing->counted_cash, 2) }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Difference') }}</dt>
                <dd class="mt-1 text-lg font-semibold tabular-nums {{ $difference < 0 ? 'text-red-700 dark:text-red-300' : 'text-amber-700 dark:text-amber-300' }}">{{ number_format($difference, 2) }}</dd>
            </div>
        </dl>
    </x-ui.card>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
        {{-- The investigation: that day's ledger --}}
        <x-ui.card :title="__('That day\'s ledger — :date (application time)', ['date' => $closing->closing_date->format('Y-m-d')])" class="xl:col-span-2 min-w-0">
            <x-ui.table.wrapper>
        <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Time') }}" />
                        <x-ui.table.th label="{{ __('Type') }}" />
                        <x-ui.table.th label="{{ __('Amount') }}" numeric />
                        <x-ui.table.th label="{{ __('Balance after') }}" numeric />
                        <x-ui.table.th label="{{ __('By') }}" />
                        <x-ui.table.th label="{{ __('Notes') }}" />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse($replay as $row)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                        <x-ui.table.td>{{ $row->performed_at?->format('H:i:s') }}</x-ui.table.td>
                        <x-ui.table.td><span class="font-mono text-xs">{{ $row->transaction_type }}</span></x-ui.table.td>
                        <x-ui.table.td numeric class="{{ (float) $row->amount < 0 ? 'text-red-700! dark:text-red-300!' : 'text-emerald-700! dark:text-emerald-300!' }}">{{ number_format((float) $row->amount, 2) }}</x-ui.table.td>
                        <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $row->balance_after, 2) }}</x-ui.table.td>
                        <x-ui.table.td>{{ $row->performer?->full_name ?? $row->performer?->username }}</x-ui.table.td>
                        <x-ui.table.td class="max-w-xs truncate text-xs text-gray-500 dark:text-gray-400">{{ $row->notes }}</x-ui.table.td>
                    </tr>
                    @empty
                    <x-ui.table.empty :message="__('No ledger rows on the branch drawer for this day.')" colspan="6" />
                    @endforelse
                </tbody>
            </x-ui.table.table>
        </x-ui.table.wrapper>
        </x-ui.card>

        {{-- The resolution --}}
        <div class="min-w-0">
            @if($closing->status !== 'resolved')
            <x-ui.card :title="__('Record the resolution')">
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
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Only when the decision requires one. Each correction names its account, a signed amount (+ credits / − debits) and a reason. The system never derives a correction from the decision.') }}</p>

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
                        <x-ui.field :label="__('Signed amount')" :name="'adjustments.'.$index.'.amount'" hint="{{ __('e.g. 50.00 to add cash to the account, -50.00 to take it away.') }}">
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
                        @click="$dispatch('confirm', { id: 'closing-resolve', title: {{ Js::from(__('Resolve this closing?')) }}, message: {{ Js::from(__('The resolution is final: the findings, the decision and any corrections you entered are recorded. The money facts of the closing never change.')) }}, confirmText: {{ Js::from(__('Record resolution')) }} })">
                        {{ __('Record resolution') }}
                    </x-ui.button>
                </div>
            </x-ui.card>
            @else
            <x-ui.card :title="__('Already resolved')">
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Resolved by :name on :date.', ['name' => $closing->investigator?->full_name ?? $closing->investigator?->username, 'date' => $closing->resolved_at?->format('Y-m-d H:i')]) }}</p>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-400 whitespace-pre-line">{{ $closing->resolution_notes }}</p>
            </x-ui.card>
            @endif
        </div>
    </div>

    <span x-data @confirm-yes.window="$event.detail.id === 'closing-resolve' && $wire.resolve()" class="hidden" aria-hidden="true"></span>
    <x-ui.confirm tone="brand" />
</div>
