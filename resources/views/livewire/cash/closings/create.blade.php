<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Submit a Daily Closing') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('Expected cash is computed from the ledger for the day; you count the drawer and record what is actually there (WF-14).') }}
            </p>
        </div>
        <a href="{{ route('cash.closings.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300 mt-4 sm:mt-0">{{ __('Back to closings') }}</a>
    </div>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        {{-- The expected-cash breakdown (a pure read of the ledger) --}}
        <x-ui.card title="{{ __('Expected cash in the drawer') }}" class="lg:col-span-2">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3 mb-5">
                @if($isAdmin)
                <x-ui.field label="{{ __('Branch') }}" name="branchId">
                    <x-ui.select wire:model.live="branchId" class="mt-1">
                        @foreach($branches as $branch)
                        <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                @endif
                <x-ui.field label="{{ __('Closing day') }}" name="closingDate">
                    <x-ui.input type="date" wire:model.live="closingDate" class="mt-1" />
                </x-ui.field>
            </div>

            @if($breakdown)
            <p class="text-xs text-gray-500 dark:text-gray-400 mb-3">
                {{ __('Ledger window: :start to :end (application time, :tz)', ['start' => $breakdown['window']['start']->format('Y-m-d H:i'), 'end' => $breakdown['window']['end']->format('Y-m-d H:i'), 'tz' => config('app.timezone')]) }}
                · {{ __('Account: :type', ['type' => $breakdown['account']->account_type]) }}
            </p>
            <dl class="divide-y divide-border text-sm">
                <div class="flex justify-between py-2">
                    <dt class="text-gray-600 dark:text-gray-400">{{ __('Opening — the previous closing\'s counted cash') }}</dt>
                    <dd class="tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $breakdown['opening_cash'], 2) }}</dd>
                </div>
                <div class="flex justify-between py-2">
                    <dt class="text-gray-600 dark:text-gray-400">{{ __('+ Handovers received into the drawer') }}</dt>
                    <dd class="whitespace-nowrap tabular-nums text-gray-900 dark:text-white">+ {{ number_format((float) $breakdown['handover_in'], 2) }}</dd>
                </div>
                @foreach($breakdown['credits'] as $type => $amount)
                    @if($type !== 'handover_in')
                    <div class="flex justify-between py-2">
                        <dt class="text-gray-600 dark:text-gray-400">{{ __('+ :type (ledger)', ['type' => str_replace('_', ' ', $type)]) }}</dt>
                        <dd class="whitespace-nowrap tabular-nums text-gray-900 dark:text-white">+ {{ number_format((float) $amount, 2) }}</dd>
                    </div>
                    @endif
                @endforeach
                <div class="flex justify-between py-2">
                    <dt class="text-gray-600 dark:text-gray-400">{{ __('− Refunds paid out of the drawer') }}</dt>
                    <dd class="whitespace-nowrap tabular-nums text-gray-900 dark:text-white">− {{ number_format((float) $breakdown['refunds'], 2) }}</dd>
                </div>
                <div class="flex justify-between py-2">
                    <dt class="text-gray-600 dark:text-gray-400">{{ __('− Approved expenses paid from the drawer') }}</dt>
                    <dd class="whitespace-nowrap tabular-nums text-gray-900 dark:text-white">− {{ number_format((float) $breakdown['expenses'], 2) }}</dd>
                </div>
                @foreach($breakdown['debits'] as $type => $amount)
                    @if(! in_array($type, ['refund_disbursement', 'expense'], true))
                    <div class="flex justify-between py-2">
                        <dt class="text-gray-600 dark:text-gray-400">{{ __('− :type (ledger)', ['type' => str_replace('_', ' ', $type)]) }}</dt>
                        <dd class="whitespace-nowrap tabular-nums text-gray-900 dark:text-white">− {{ number_format((float) $amount, 2) }}</dd>
                    </div>
                    @endif
                @endforeach
                <div class="flex justify-between py-2 text-base font-semibold">
                    <dt class="text-gray-900 dark:text-white">{{ __('Expected closing cash') }}</dt>
                    <dd class="tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $breakdown['expected_closing_cash'], 2) }}</dd>
                </div>
            </dl>
            <div class="mt-3 rounded-md bg-gray-50 dark:bg-gray-800/60 p-3 text-xs text-gray-600 dark:text-gray-400">
                {{ __('Not yet handed over by salespeople: :residue — shown for information only, never part of expected cash.', ['residue' => number_format((float) $breakdown['salesperson_residue'], 2)]) }}
            </div>
            @elseif($errorMessage === null)
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Choose a branch and a day to see the breakdown.') }}</p>
            @endif

            @if($errorMessage)
            <div class="mt-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4">
                <p class="text-sm text-red-800 dark:text-red-300">{{ $errorMessage }}</p>
            </div>
            @endif
        </x-ui.card>

        {{-- The count --}}
        <div>
            <x-ui.card title="{{ __('Count the drawer') }}">
                <x-ui.field label="{{ __('Counted cash') }}" name="countedCash">
                    <x-ui.input type="number" step="0.01" min="0" wire:model.live="countedCash" class="mt-1" />
                </x-ui.field>
                <x-ui.field label="{{ __('Optional note') }}" name="notes" class="mt-4">
                    <x-ui.textarea wire:model="notes" rows="2" class="mt-1"></x-ui.textarea>
                </x-ui.field>

                @if($breakdown && $countedCash !== '')
                @php
                    $previewDifference = round((float) $countedCash - (float) $breakdown['expected_closing_cash'], 2);
                @endphp
                <div class="mt-5 rounded-md border border-border p-3 text-sm">
                    <div class="flex justify-between">
                        <span class="text-gray-600 dark:text-gray-400">{{ __('Expected') }}</span>
                        <span class="tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $breakdown['expected_closing_cash'], 2) }}</span>
                    </div>
                    <div class="flex justify-between mt-1">
                        <span class="text-gray-600 dark:text-gray-400">{{ __('You count') }}</span>
                        <span class="tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $countedCash, 2) }}</span>
                    </div>
                    <div class="flex justify-between mt-1 font-medium">
                        <span class="text-gray-900 dark:text-white">{{ __('Difference') }}</span>
                        <span class="tabular-nums {{ abs($previewDifference) < 0.005 ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-700 dark:text-amber-300' }}">{{ number_format($previewDifference, 2) }}</span>
                    </div>
                </div>
                @endif
                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('A difference is recorded as a fact for the Main Branch Admin to investigate — nothing is adjusted automatically.') }}</p>

                <div class="mt-5">
                    <x-ui.button
                        x-data
                        class="w-full"
                        @click="$dispatch('confirm', { id: 'closing-submit', title: {{ Js::from(__('Submit this closing?')) }}, message: {{ Js::from(__('A closing is a snapshot — it cannot be changed afterwards. Make sure the count is right.')) }}, confirmText: {{ Js::from(__('Submit closing')) }} })">
                        {{ __('Submit closing') }}
                    </x-ui.button>
                </div>
                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('One closing per branch per day — a second attempt for the same day is refused.') }}</p>
            </x-ui.card>
        </div>
    </div>

    <span x-data @confirm-yes.window="$event.detail.id === 'closing-submit' && $wire.submitClosing()" class="hidden" aria-hidden="true"></span>
    <x-ui.confirm tone="brand" />
</div>
