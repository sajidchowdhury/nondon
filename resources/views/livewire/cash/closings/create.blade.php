<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Close the day') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('Two steps, each typed once: everyone hands over their cash, then you count the branch drawer. The system tells you the number the drawer should hold — you only count.') }}
            </p>
        </div>
        <a href="{{ route('cash.closings.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300 mt-4 sm:mt-0">{{ __('Back to closings') }}</a>
    </div>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="lg:col-span-2 space-y-6">
            @if($isAdmin || ! $isToday)
            <x-ui.card>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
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
            </x-ui.card>
            @else
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __(':branch · :date', ['branch' => $closingBranch?->name, 'date' => now()->format('d F Y')]) }}</p>
            @endif

            {{-- STEP 1 — who still holds cash. The owner's report (2026-12-29):
                 "after handover the money why will he put different amount during
                 closing … then data will be mismatch" — the answer is shown, not
                 explained: this cash is NOT part of the count below. --}}
            <x-ui.card>
                <p class="text-xs font-semibold uppercase tracking-wide text-brand-700 dark:text-brand-300">{{ __('Step 1 of 2 · Everyone hands over their cash') }}</p>

                @if(! $isToday || $closingBranch?->is_online_channel)
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ __('A past day is closed from the drawer\'s own money movements — nobody\'s cash box is involved.') }}</p>
                @else
                {{-- A handover waiting for THIS user's count: the drawer already
                     holds that money, so the figure in step 2 is off until it is
                     confirmed — said first, with the way there. --}}
                @if($pendingForMe > 0)
                <div class="mt-3 rounded-md bg-amber-50 dark:bg-amber-950/50 p-4">
                    <p class="text-sm font-medium text-amber-900 dark:text-amber-200">
                        {{ $pendingForMe === 1 ? __('1 handover is waiting for YOUR count.') : __(':count handovers are waiting for YOUR count.', ['count' => $pendingForMe]) }}
                    </p>
                    <p class="mt-1 text-sm text-amber-800 dark:text-amber-300">
                        {{ __('Confirm the count first — the drawer already holds that money, so the figure in step 2 is off until you do.') }}
                        <a href="{{ route('cash.handovers.index') }}" wire:navigate class="font-medium underline">{{ __('Go to Hand over cash') }}</a>
                    </p>
                </div>
                @endif

                @if(count($holders) === 0)
                <p class="mt-2 flex items-center gap-2 text-sm text-emerald-700 dark:text-emerald-300">
                    <span class="flex size-5 items-center justify-center rounded-full bg-emerald-100 dark:bg-emerald-900/40" aria-hidden="true">✓</span>
                    {{ __('Everyone has handed over. The whole day\'s cash is in the drawer — count it in step 2.') }}
                </p>
                @else
                <ul class="mt-3 divide-y divide-border">
                    @foreach($holders as $holder)
                    <li class="flex flex-col gap-1 py-2 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <p class="text-sm font-medium text-gray-900 dark:text-white">
                                {{ (int) $holder['id'] === (int) auth()->id() ? __('You') : $holder['name'] }}
                                <span class="font-normal text-gray-500 dark:text-gray-400">·</span>
                                <span class="tabular-nums">{{ number_format($holder['balance'], 2) }}</span>
                            </p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ (int) $holder['id'] === (int) auth()->id() ? __('your cash box — hand it over first, or leave it for tomorrow') : __('still in their cash box — not in the drawer') }}</p>
                        </div>
                        @if((int) $holder['id'] === (int) auth()->id() && $canInitiate)
                        <a href="{{ route('cash.handovers.create') }}" wire:navigate class="text-sm font-medium text-brand-600 hover:underline dark:text-brand-400">{{ __('Hand over my cash') }} →</a>
                        @endif
                    </li>
                    @endforeach
                </ul>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ __('This cash is not part of the count below. Count only the money in the branch drawer.') }}</p>
                @endif
                @endif

                @if($errorMessage)
                <div class="mt-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4">
                    <p class="text-sm text-red-800 dark:text-red-300">{{ $errorMessage }}</p>
                </div>
                @endif
            </x-ui.card>

            {{-- STEP 2 — the one number the drawer should hold (the ledger-derived
                 breakdown, decision 5 — every term a plain line). --}}
            <x-ui.card>
                <p class="text-xs font-semibold uppercase tracking-wide text-brand-700 dark:text-brand-300">{{ __('Step 2 of 2 · Count the branch drawer') }}</p>

                @if($breakdown)
                <dl class="mt-3 divide-y divide-border text-sm">
                    <div class="flex justify-between py-2">
                        <dt class="text-gray-600 dark:text-gray-400">{{ __('Opening — what the drawer held after the previous closing') }}</dt>
                        <dd class="tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $breakdown['opening_cash'], 2) }}</dd>
                    </div>
                    <div class="flex justify-between py-2">
                        <dt class="text-gray-600 dark:text-gray-400">{{ __('+ Handed over by staff') }}</dt>
                        <dd class="whitespace-nowrap tabular-nums text-gray-900 dark:text-white">+ {{ number_format((float) $breakdown['handover_in'], 2) }}</dd>
                    </div>
                    @foreach($breakdown['credits'] as $type => $amount)
                        @if($type !== 'handover_in')
                        <div class="flex justify-between py-2">
                            <dt class="text-gray-600 dark:text-gray-400">{{ __('+ :type', ['type' => ucfirst(str_replace('_', ' ', (string) $type))]) }}</dt>
                            <dd class="whitespace-nowrap tabular-nums text-gray-900 dark:text-white">+ {{ number_format((float) $amount, 2) }}</dd>
                        </div>
                        @endif
                    @endforeach
                    <div class="flex justify-between py-2">
                        <dt class="text-gray-600 dark:text-gray-400">{{ __('− Expenses paid from the drawer') }}</dt>
                        <dd class="whitespace-nowrap tabular-nums text-gray-900 dark:text-white">− {{ number_format((float) $breakdown['expenses'], 2) }}</dd>
                    </div>
                    <div class="flex justify-between py-2">
                        <dt class="text-gray-600 dark:text-gray-400">{{ __('− Refunds paid from the drawer') }}</dt>
                        <dd class="whitespace-nowrap tabular-nums text-gray-900 dark:text-white">− {{ number_format((float) $breakdown['refunds'], 2) }}</dd>
                    </div>
                    @foreach($breakdown['debits'] as $type => $amount)
                        @if(! in_array($type, ['refund_disbursement', 'expense'], true))
                        <div class="flex justify-between py-2">
                            <dt class="text-gray-600 dark:text-gray-400">{{ __('− :type', ['type' => ucfirst(str_replace('_', ' ', (string) $type))]) }}</dt>
                            <dd class="whitespace-nowrap tabular-nums text-gray-900 dark:text-white">− {{ number_format((float) $amount, 2) }}</dd>
                        </div>
                        @endif
                    @endforeach
                    <div class="flex justify-between py-2 text-base font-semibold">
                        <dt class="text-gray-900 dark:text-white">{{ __('Should be in the drawer') }}</dt>
                        <dd class="tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $breakdown['expected_closing_cash'], 2) }}</dd>
                    </div>
                </dl>
                <div class="mt-3 rounded-md bg-gray-50 dark:bg-gray-800/60 p-3 text-xs text-gray-600 dark:text-gray-400">
                    {{ __('Still in staff cash boxes: :residue — not part of this count.', ['residue' => number_format((float) $breakdown['salesperson_residue'], 2)]) }}
                </div>
                @elseif($errorMessage === null)
                <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('Choose a branch and a day to see the figure.') }}</p>
                @endif
            </x-ui.card>
        </div>

        {{-- The count — ONE number, typed once. --}}
        <div>
            <x-ui.card :title="__('You counted the drawer')">
                <x-ui.field label="{{ __('Counted cash') }}" name="countedCash" hint="{{ __('Count only the money in the branch drawer.') }}">
                    <x-ui.input type="number" step="0.01" min="0" wire:model.live="countedCash" class="mt-1" />
                </x-ui.field>

                @if($breakdown && $countedCash !== '')
                @php
                    $previewDifference = round((float) $countedCash - (float) $breakdown['expected_closing_cash'], 2);
                    $residue = (float) $breakdown['salesperson_residue'];
                @endphp
                <div class="mt-5 rounded-md border border-border p-3 text-sm">
                    <div class="flex justify-between">
                        <span class="text-gray-600 dark:text-gray-400">{{ __('Should be') }}</span>
                        <span class="tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $breakdown['expected_closing_cash'], 2) }}</span>
                    </div>
                    <div class="flex justify-between mt-1">
                        <span class="text-gray-600 dark:text-gray-400">{{ __('You counted') }}</span>
                        <span class="tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $countedCash, 2) }}</span>
                    </div>
                    <div class="flex justify-between mt-1 font-medium">
                        <span class="text-gray-900 dark:text-white">{{ __('Difference') }}</span>
                        <span class="tabular-nums {{ abs($previewDifference) < 0.005 ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-700 dark:text-amber-300' }}">{{ number_format($previewDifference, 2) }}</span>
                    </div>
                </div>

                {{-- THE HINTS — the mismatch the owner described is caught BEFORE it is saved. --}}
                @if(abs($previewDifference) < 0.005)
                <p class="mt-3 flex items-start gap-2 text-sm text-emerald-700 dark:text-emerald-300"><span aria-hidden="true">✓</span>{{ __('The drawer holds exactly what it should.') }}</p>
                @elseif($previewDifference < 0)
                <p class="mt-3 text-sm text-amber-800 dark:text-amber-200">
                    {{ __('The drawer is :amount short.', ['amount' => number_format(abs($previewDifference), 2)]) }}
                    @if($residue > 0)
                        {{ __('Cash still in staff cash boxes (:residue) is not in the drawer — if that is where it is, the shortage is explained and nothing needs fixing.', ['residue' => number_format($residue, 2)]) }}
                    @endif
                </p>
                @else
                <p class="mt-3 text-sm text-amber-800 dark:text-amber-200">
                    {{ __('The drawer holds :amount MORE than it should.', ['amount' => number_format($previewDifference, 2)]) }}
                    @if($residue > 0)
                        {{ __('Staff still have :residue in their cash boxes — if some of it was put into the drawer without a handover, record that handover first (Cash → Hand over cash), then close.', ['residue' => number_format($residue, 2)]) }}
                    @else
                        {{ __('Check for money that came in without being recorded.') }}
                    @endif
                </p>
                @endif
                @endif

                <x-ui.field label="{{ __('Optional note') }}" name="notes" class="mt-4">
                    <x-ui.textarea wire:model="notes" rows="2" class="mt-1"></x-ui.textarea>
                </x-ui.field>

                <div class="mt-5">
                    <x-ui.button
                        x-data
                        class="w-full"
                        @click="$dispatch('confirm', { id: 'closing-submit', title: {{ Js::from(__('Close the day with this count?')) }}, message: {{ Js::from(__('A closing is a snapshot — it cannot be changed afterwards. Make sure the count is right.')) }}, confirmText: {{ Js::from(__('Close the day')) }} })">
                        {{ __('Close the day') }}
                    </x-ui.button>
                </div>
                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('One closing per branch per day. A difference is recorded for the Main Branch Admin to look into — nothing is adjusted automatically.') }}</p>
            </x-ui.card>
        </div>
    </div>

    <span x-data @confirm-yes.window="$event.detail.id === 'closing-submit' && $wire.submitClosing()" class="hidden" aria-hidden="true"></span>
    <x-ui.confirm tone="brand" />
</div>
