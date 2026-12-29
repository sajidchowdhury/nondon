<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ $payment->isCreditNote() ? __('Credit Note') : __('Supplier Payment') }} {{ $payment->payment_number }}</h1>
            <div class="mt-2 flex flex-wrap items-center gap-2">
                @php
                    $paymentVariant = match($payment->status) {
                        'confirmed' => 'emerald',
                        'draft'     => 'amber',
                        'reversed'  => 'gray',
                        default     => 'gray',
                    };
                @endphp
                <x-ui.badge :variant="$paymentVariant">{{ ucfirst($payment->status) }}</x-ui.badge>
                @if($payment->needs_review)
                <x-ui.badge variant="amber">{{ __('Possible duplicate — a confirmed payment with the same amount on the same day exists') }}</x-ui.badge>
                @endif
                @if($payment->reversal_reason)
                <x-ui.badge variant="red">{{ __('Reversed: :reason', ['reason' => $payment->reversal_reason]) }}</x-ui.badge>
                @endif
            </div>
        </div>
        <a href="{{ route('suppliers.show', $payment->supplier_id) }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300 mt-4 sm:mt-0">{{ __('Back to the supplier') }}</a>
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-ui.card title="{{ $payment->isCreditNote() ? __('The credit note') : __('The payment') }}" class="lg:col-span-2 min-w-0">
            <dl class="grid grid-cols-2 gap-5 sm:grid-cols-4">
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Supplier') }}</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $payment->supplier?->display_name ?? $payment->supplier?->name }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Amount') }}</dt>
                    <dd class="mt-1 text-lg font-semibold tabular-nums {{ $payment->isCreditNote() ? 'text-emerald-700 dark:text-emerald-300' : 'text-gray-900 dark:text-white' }}">{{ number_format((float) $payment->amount, 2) }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Date') }}</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $payment->payment_date->format('Y-m-d') }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Method') }}</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $payment->payment_method }}@if($payment->reference_number) <span class="text-xs text-gray-500">· {{ $payment->reference_number }}</span>@endif</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Against purchase') }}</dt>
                    <dd class="mt-1 text-sm">
                        @if($payment->purchase)
                        <a href="{{ route('purchases.show', $payment->purchase) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">{{ $payment->purchase->purchase_number }}</a>
                        @else
                        <span class="text-gray-500 dark:text-gray-400">{{ __('General payment') }}</span>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Recorded') }}</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $payment->recorder?->full_name ?? '—' }} · {{ $payment->created_at?->format('Y-m-d H:i') }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Confirmed') }}</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $payment->confirmer?->full_name ?? '—' }}@if($payment->confirmed_at) · {{ $payment->confirmed_at->format('Y-m-d H:i') }}@endif</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Supplier-return report') }}</dt>
                    <dd class="mt-1 text-sm">
                        @if($payment->damageReport)
                        {{ $payment->damageReport->report_number }}
                        @else
                        <span class="text-gray-500 dark:text-gray-400">—</span>
                        @endif
                    </dd>
                </div>
            </dl>
            @if($payment->notes)
            <p class="mt-4 text-sm text-gray-600 dark:text-gray-400 whitespace-pre-line">{{ $payment->notes }}</p>
            @endif

            @if($payment->isCreditNote())
            <div class="mt-5 rounded-md bg-emerald-50 dark:bg-emerald-950/50 p-4 text-sm text-emerald-800 dark:text-emerald-300">
                {{ __('A credit note REVERSES the owed balance: confirming it reduces what we owe by :amount. No cash moves — the supplier took the goods back.', ['amount' => number_format(abs((float) $payment->amount), 2)]) }}
            </div>
            @else
            <div class="mt-5 rounded-md bg-gray-50 dark:bg-gray-800/60 p-4 text-sm text-gray-600 dark:text-gray-400">
                {{ __('A payment REDUCES what we owe: confirming it moves :amount out of the Main Branch drawer and settles the balance.', ['amount' => number_format(abs((float) $payment->amount), 2)]) }}
            </div>
            @endif

            {{-- The money trail --}}
            <div class="mt-6">
                <p class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Ledger rows for this payment') }}</p>
                <x-ui.table.wrapper class="mt-2">
                    <x-ui.table.table>
                        <thead class="bg-gray-50 dark:bg-gray-900">
                            <tr>
                                <x-ui.table.th label="{{ __('When') }}" />
                                <x-ui.table.th label="{{ __('Type') }}" />
                                <x-ui.table.th label="{{ __('Amount') }}" numeric />
                                <x-ui.table.th label="{{ __('Balance after') }}" numeric />
                                <x-ui.table.th label="{{ __('By') }}" />
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @forelse($ledgerRows as $row)
                            <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                                <x-ui.table.td>{{ $row->performed_at?->format('Y-m-d H:i:s') }}</x-ui.table.td>
                                <x-ui.table.td><span class="font-mono text-xs">{{ $row->transaction_type }}</span></x-ui.table.td>
                                <x-ui.table.td numeric class="{{ (float) $row->amount < 0 ? 'text-red-700! dark:text-red-300!' : 'text-emerald-700! dark:text-emerald-300!' }}">{{ number_format((float) $row->amount, 2) }}</x-ui.table.td>
                                <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $row->balance_after, 2) }}</x-ui.table.td>
                                <x-ui.table.td>{{ $row->performer?->full_name ?? $row->performer?->username }}</x-ui.table.td>
                            </tr>
                            @empty
                            <x-ui.table.empty :message="__('No ledger rows yet — the draft has not moved money.')" colspan="5" />
                            @endforelse
                        </tbody>
                    </x-ui.table.table>
                </x-ui.table.wrapper>
            </div>
        </x-ui.card>

        {{-- The actions with their previews --}}
        <div class="min-w-0">
            @if($isDraft && $canConfirm)
            <x-ui.card title="{{ __('Confirm — the money event') }}">
                <dl class="text-sm space-y-1">
                    <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">{{ __('Outstanding now') }}</dt><dd class="tabular-nums text-gray-900 dark:text-white">{{ number_format($preview['outstanding_before'], 2) }}</dd></div>
                    @if($preview['moves_cash'])
                    <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">{{ __('Leaves the Main Branch drawer') }}</dt><dd class="tabular-nums text-red-700 dark:text-red-300">− {{ number_format(abs((float) $payment->amount), 2) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">{{ __('Main Branch drawer after') }}</dt><dd class="tabular-nums text-gray-900 dark:text-white">{{ number_format($preview['main_balance'] - abs((float) $payment->amount), 2) }}</dd></div>
                    @else
                    <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">{{ __('Cash moved') }}</dt><dd class="text-gray-900 dark:text-white">{{ __('None — a credit note') }}</dd></div>
                    @endif
                    <div class="flex justify-between font-medium"><dt class="text-gray-900 dark:text-white">{{ __('Outstanding after') }}</dt><dd class="tabular-nums {{ $preview['outstanding_after_confirm'] < 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-gray-900 dark:text-white' }}">{{ number_format($preview['outstanding_after_confirm'], 2) }}@if($preview['outstanding_after_confirm'] < 0) <span class="text-xs">({{ __('the supplier owes us') }})</span>@endif</dd></div>
                </dl>

                @if($errorMessage)
                <div class="mt-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4"><p class="text-sm text-red-800 dark:text-red-300">{{ $errorMessage }}</p></div>
                @endif

                <div class="mt-5">
                    <x-ui.button
                        x-data
                        class="w-full"
                        @click="$dispatch('confirm', { id: 'payment-confirm', title: {{ Js::from(__('Confirm this payment?')) }}, message: {{ Js::from(__('The outstanding settles now and — for a payment — the cash leaves the Main Branch drawer. A confirmed payment can only be corrected by a reversal.')) }}, confirmText: {{ Js::from(__('Confirm')) }} })">
                        {{ $payment->isCreditNote() ? __('Confirm credit note') : __('Confirm payment') }}
                    </x-ui.button>
                </div>
            </x-ui.card>
            @endif

            @if($isConfirmed && $canConfirm)
            <x-ui.card title="{{ __('Reverse — the correction') }}">
                <p class="text-sm text-gray-600 dark:text-gray-400">
                    {{ __('A reversal writes the opposite ledger row (a payment comes back into the drawer; a credit note has no cash to reverse) and restores the outstanding. This payment is then marked reversed and can never be confirmed again.') }}
                </p>
                <dl class="mt-3 text-sm space-y-1">
                    <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">{{ __('Outstanding after reversal') }}</dt><dd class="tabular-nums text-gray-900 dark:text-white">{{ number_format($preview['outstanding_after_reversal'], 2) }}</dd></div>
                    @if($payment->isCreditNote())
                    <div class="flex justify-between"><dt class="text-gray-500 dark:text-gray-400">{{ __('Cash') }}</dt><dd class="text-gray-900 dark:text-white">{{ __('None — nothing moved') }}</dd></div>
                    @endif
                </dl>
                <x-ui.field label="{{ __('Reversal reason') }}" name="reversalReason" class="mt-4" hint="{{ __('Required.')}}">
                    <x-ui.textarea wire:model="reversalReason" rows="3" class="mt-1"></x-ui.textarea>
                </x-ui.field>
                @error('reversalReason') <x-ui.error :message="$message" /> @enderror
                @if($errorMessage)
                <div class="mt-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4"><p class="text-sm text-red-800 dark:text-red-300">{{ $errorMessage }}</p></div>
                @endif
                <div class="mt-5">
                    <x-ui.button
                        x-data
                        variant="secondary"
                        class="w-full"
                        @click="$dispatch('confirm', { id: 'payment-reverse', title: {{ Js::from(__('Reverse this payment?')) }}, message: {{ Js::from(__('The opposite ledger row is written and the outstanding is restored. The reversal is final.')) }}, confirmText: {{ Js::from(__('Reverse')) }} })">
                        {{ __('Reverse payment') }}
                    </x-ui.button>
                </div>
            </x-ui.card>
            @endif
        </div>
    </div>

    <span x-data @confirm-yes.window="$event.detail.id === 'payment-confirm' && $wire.confirmPayment()" class="hidden" aria-hidden="true"></span>
    <span x-data @confirm-yes.window="$event.detail.id === 'payment-reverse' && $wire.reversePayment()" class="hidden" aria-hidden="true"></span>
    <x-ui.confirm tone="brand" />
</div>
