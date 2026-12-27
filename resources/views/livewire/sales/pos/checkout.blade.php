@php
    $money = fn ($amount) => config('app.currency_symbol').number_format((float) $amount, 2, '.', '');
    $itemCount = count($cartItems);
    $firstMethod = $paymentMethods->firstWhere('name', $payments[0]['method'] ?? null);
    $showQuickTenders = count($payments) === 1 && $firstMethod && $firstMethod->is_cash_method && count($quickTenders) > 0;
@endphp
{{--
    Checkout sheet (docs/29). Hidden until the component receives `openCheckout`
    ($isOpen). Inside, the change to return is computed INSTANTLY in Alpine
    from the tender inputs (integer cents — no float drift), so the cashier
    sees "return ৳500" while typing 3000 against a ৳2,500 bill, without a
    round-trip. The server-side totalPaid()/changeDue() stay the source of
    truth for validation and are rendered as the pre-Alpine fallback.
--}}
<div
    x-data="{
        total: 0,
        paid: 0,
        change: 0,
        fmt(cents) { return (cents / 100).toFixed(2); },
        loadTotal() {
            const src = this.$refs.totalSource;
            this.total = Math.round(parseFloat(src ? src.dataset.total : '0') * 100);
        },
        recalc() {
            let paid = 0;
            this.$root.querySelectorAll('.tender-input').forEach(el => {
                const v = parseFloat(el.value);
                if (! isNaN(v)) paid += Math.round(v * 100);
            });
            this.paid = paid;
            this.change = paid - this.total;
        },
        tender(amount) {
            const el = this.$root.querySelector('.tender-input');
            if (! el) return;
            el.value = Number(amount).toFixed(2);
            el.dispatchEvent(new Event('input', { bubbles: true }));
            el.dispatchEvent(new Event('change', { bubbles: true }));
            this.recalc();
            el.focus();
        },
        focusFirst() {
            const el = (! this.$wire.walkIn && this.$refs.customerPhone)
                ? this.$refs.customerPhone
                : this.$root.querySelector('.tender-input');
            if (el) el.focus();
        },
        onOpen() {
            if (! this.$wire.isOpen) return;
            this.$nextTick(() => { this.loadTotal(); this.recalc(); this.focusFirst(); });
        }
    }"
    x-effect="onOpen()"
    @keydown.escape.window="if ($wire.isOpen) $wire.dismiss()"
>
    @if($isOpen)
        {{-- Backdrop: click = dismiss (keeps the cart before completion, "new sale" after) --}}
        <div class="animate-pos-backdrop fixed inset-0 z-40 bg-gray-950/50 dark:bg-gray-950/70" wire:click="dismiss" aria-hidden="true"></div>

        <div class="fixed inset-0 z-50 flex items-end justify-center sm:items-center sm:p-6" role="dialog" aria-modal="true" aria-labelledby="checkout-title">
            <div class="animate-pos-enter flex max-h-[92vh] w-full flex-col overflow-hidden rounded-t-2xl bg-surface shadow-xl ring-1 ring-border sm:max-w-3xl sm:rounded-2xl">
                <span x-ref="totalSource" class="hidden" data-total="{{ $cartTotal }}" aria-hidden="true"></span>

                {{-- Sheet header --}}
                <header class="flex items-start justify-between gap-4 border-b border-border px-5 py-4">
                    <div class="min-w-0">
                        <h2 id="checkout-title" class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('Checkout') }}</h2>
                        <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-400">
                            @if($completedInvoiceId !== null)
                                {{ __('Collect the payment and hand over the receipt.') }}
                            @else
                                {{ $itemCount }} {{ $itemCount === 1 ? __('piece') : __('pieces') }} · {{ __('Bill') }} <span class="font-semibold text-gray-900 dark:text-white tabular-nums">{{ $money($cartTotal) }}</span>
                            @endif
                        </p>
                    </div>
                    <button type="button" wire:click="dismiss" class="inline-flex size-9 shrink-0 items-center justify-center rounded-md text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-800" aria-label="{{ __('Close') }}">
                        <x-ui.icon name="x" class="size-5" />
                    </button>
                </header>

                @if($completedInvoiceId !== null)
                    {{-- ───────────── Success ───────────── --}}
                    <div class="scrollbar-thin flex-1 overflow-y-auto px-5 py-6">
                        <div class="rounded-xl bg-emerald-50 p-6 text-center ring-1 ring-emerald-600/20 dark:bg-emerald-950/40 dark:ring-emerald-500/30">
                            <div class="mx-auto flex size-14 items-center justify-center rounded-full bg-emerald-600 text-white">
                                <x-ui.icon name="check" class="size-7" />
                            </div>
                            <h3 class="mt-3 text-lg font-semibold text-emerald-900 dark:text-emerald-100">{{ __('Sale completed') }}</h3>
                            <p class="mt-1 text-sm text-emerald-800 dark:text-emerald-200">
                                {{ $completedInvoiceNumber }} · <span class="tabular-nums">{{ $money($completedSaleTotal) }}</span>
                            </p>

                            @if(bccomp($changeToReturn, '0', 2) > 0)
                                <div class="mt-5 rounded-lg bg-white px-4 py-3 text-left ring-1 ring-emerald-600/20 dark:bg-gray-900 dark:ring-emerald-500/30">
                                    <p class="text-xs font-medium tracking-wide text-emerald-700 uppercase dark:text-emerald-300">{{ __('Return this change to the customer') }}</p>
                                    <p class="mt-0.5 text-3xl font-bold text-emerald-700 tabular-nums dark:text-emerald-300">{{ $money($changeToReturn) }}</p>
                                </div>
                            @endif
                        </div>
                        <div class="mt-5 flex flex-wrap justify-center gap-3">
                            {{-- Print receipt (Session 3.5): the print page with the format selector + browser print. --}}
                            <a href="{{ route('pos.print-receipt', ['invoiceId' => $completedInvoiceId]) }}" wire:navigate
                               class="inline-flex items-center gap-2 rounded-lg bg-brand-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-brand-700">
                                <x-ui.icon name="printer" class="size-4" />{{ __('Print receipt') }}
                            </a>
                            <button type="button" wire:click="backToPos" class="inline-flex items-center gap-2 rounded-lg border border-border bg-surface px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-800">
                                <x-ui.icon name="plus" class="size-4" />{{ __('New sale') }}
                            </button>
                        </div>
                    </div>
                @else
                    {{-- ───────────── Collect ───────────── --}}
                    <div class="scrollbar-thin flex-1 overflow-y-auto px-5 py-4">
                        @if($completionError)
                            <div class="mb-4 flex items-start gap-2 rounded-md bg-red-50 p-3 ring-1 ring-red-600/10 dark:bg-red-950/50 dark:ring-red-500/30">
                                <x-ui.icon name="circle-alert" class="mt-0.5 size-4 shrink-0 text-red-600 dark:text-red-400" />
                                <p class="text-sm text-red-800 dark:text-red-200">{{ $completionError }}</p>
                            </div>
                        @endif

                        <div class="grid grid-cols-1 gap-5 md:grid-cols-5">
                            {{-- Customer + pieces --}}
                            <div class="space-y-4 md:col-span-2">
                                <section class="rounded-lg border border-border p-3" aria-label="{{ __('Pieces in this sale') }}">
                                    <ul class="divide-y divide-border">
                                        @foreach($cartItems as $item)
                                            <li class="flex items-center justify-between gap-3 py-1.5 text-sm">
                                                <span class="min-w-0">
                                                    <span class="block truncate text-gray-900 dark:text-white">{{ $item['product_name'] }}</span>
                                                    <span class="block truncate text-xs text-gray-500 dark:text-gray-400">@if($item['size_label']){{ $item['size_label'] }} · @endif{{ $item['barcode'] }}</span>
                                                </span>
                                                <span class="shrink-0 font-medium text-gray-900 tabular-nums dark:text-white">{{ $money($item['final_price']) }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </section>

                                <section class="space-y-3" aria-label="{{ __('Customer') }}">
                                    {{-- Walk-in switch: toggleWalkIn owns the state (a wire:model here would double-flip it) --}}
                                    <button type="button" wire:click="toggleWalkIn" role="switch" aria-checked="{{ $walkIn ? 'true' : 'false' }}"
                                            class="flex w-full items-center gap-3 rounded-lg border border-border px-3 py-2.5 text-left transition-colors hover:bg-gray-50 dark:hover:bg-gray-800 {{ $walkIn ? 'border-brand-500 bg-brand-50 dark:bg-brand-950/30' : '' }}">
                                        <span class="relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors {{ $walkIn ? 'bg-brand-600' : 'bg-gray-300 dark:bg-gray-600' }}" aria-hidden="true">
                                            <span class="inline-block size-5 translate-x-0.5 rounded-full bg-white shadow-sm transition-transform {{ $walkIn ? 'translate-x-[1.375rem]' : '' }}"></span>
                                        </span>
                                        <span class="min-w-0">
                                            <span class="block text-sm font-medium text-gray-900 dark:text-white">{{ __('Walk-in — no customer record') }}</span>
                                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ __('Skip the phone; the sale is recorded without a customer.') }}</span>
                                        </span>
                                    </button>

                                    @if(! $walkIn)
                                        <div>
                                            <label for="checkout-phone" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Phone') }} <span class="text-red-500">*</span></label>
                                            <div class="flex gap-2">
                                                <input
                                                    id="checkout-phone"
                                                    x-ref="customerPhone"
                                                    wire:model="customerPhone"
                                                    wire:keydown.enter="lookupCustomer"
                                                    type="tel"
                                                    inputmode="tel"
                                                    autocomplete="tel"
                                                    placeholder="01XXXXXXXXX"
                                                    class="w-full flex-1 rounded-lg border border-gray-300 px-3 py-2.5 text-base shadow-sm focus:border-brand-500 focus:ring-brand-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                                                >
                                                <button type="button" wire:click="lookupCustomer" wire:loading.attr="disabled" class="rounded-lg border border-border bg-surface px-3 py-2.5 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50 dark:text-gray-200 dark:hover:bg-gray-800">
                                                    <span wire:loading.remove>{{ __('Look up') }}</span>
                                                    <span wire:loading>{{ __('…') }}</span>
                                                </button>
                                            </div>
                                            @error('customerPhone') <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                                        </div>

                                        @if($customerLookupDone && $foundCustomerName)
                                            <div class="flex items-center gap-2 rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300">
                                                <x-ui.icon name="circle-check" class="size-4 shrink-0" />
                                                <span>{{ __('Existing customer') }}: <span class="font-medium">{{ $foundCustomerName }}</span></span>
                                            </div>
                                        @elseif($customerLookupDone)
                                            <div class="flex items-center gap-2 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-700 dark:bg-gray-800 dark:text-gray-300">
                                                <x-ui.icon name="user-round" class="size-4 shrink-0" />
                                                <span>{{ __('New number — a customer record will be created at completion.') }}</span>
                                            </div>
                                        @endif

                                        <div>
                                            <label for="checkout-name" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Name') }} <span class="font-normal text-gray-500">({{ __('optional') }})</span></label>
                                            <input id="checkout-name" wire:model="customerName" type="text" maxlength="255" class="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-base shadow-sm focus:border-brand-500 focus:ring-brand-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                                        </div>
                                    @endif
                                </section>
                            </div>

                            {{-- Payment --}}
                            <div class="space-y-3 md:col-span-3" x-on:input="recalc()" x-on:change="recalc()" aria-label="{{ __('Payment') }}">
                                @foreach($payments as $index => $payment)
                                    @php
                                        $pm = $paymentMethods->firstWhere('name', $payment['method']);
                                        $needsRef = $pm && $pm->requires_reference;
                                    @endphp
                                    <div wire:key="tender-{{ $index }}" class="rounded-xl border border-border p-3 space-y-2">
                                        <div class="flex items-center justify-between">
                                            <span class="text-xs font-medium tracking-wide text-gray-500 uppercase dark:text-gray-400">
                                                {{ count($payments) > 1 ? __('Payment :n', ['n' => $index + 1]) : __('Amount received from the customer') }}
                                            </span>
                                            @if(count($payments) > 1)
                                                <button type="button" wire:click="removePaymentMethod({{ $index }})" class="inline-flex items-center gap-1 text-xs text-red-600 hover:text-red-800 dark:text-red-400">
                                                    <x-ui.icon name="x" class="size-3.5" />{{ __('Remove') }}
                                                </button>
                                            @endif
                                        </div>

                                        <div class="grid grid-cols-1 gap-2 sm:grid-cols-[minmax(0,1fr)_minmax(0,1.5fr)]">
                                            <div>
                                                <label for="pm-method-{{ $index }}" class="mb-1 block text-xs text-gray-600 dark:text-gray-400">{{ __('Method') }}</label>
                                                {{-- .live so the reference field appears the moment a method that needs one is chosen (a deferred model would wait for the next action) --}}
                                                <select id="pm-method-{{ $index }}" wire:model.live="payments.{{ $index }}.method" class="w-full rounded-lg border border-gray-300 px-2 py-2.5 text-sm focus:border-brand-500 focus:ring-brand-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                                                    @foreach($paymentMethods as $method)
                                                        <option value="{{ $method->name }}">{{ $method->display_name }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div>
                                                <label for="pm-amount-{{ $index }}" class="mb-1 block text-xs text-gray-600 dark:text-gray-400">{{ $index === 0 ? __('Cash / amount received') : __('Amount') }}</label>
                                                <div class="relative">
                                                    <span class="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-gray-400">{{ config('app.currency_symbol') }}</span>
                                                    <input
                                                        id="pm-amount-{{ $index }}"
                                                        type="text"
                                                        inputmode="decimal"
                                                        autocomplete="off"
                                                        wire:model="payments.{{ $index }}.amount"
                                                        @if(! $needsRef) wire:keydown.enter="completeSale" @endif
                                                        placeholder="0.00"
                                                        class="tender-input w-full rounded-lg border border-gray-300 py-2.5 pr-3 pl-8 text-right text-lg font-semibold tabular-nums shadow-sm focus:border-brand-500 focus:ring-brand-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                                                    >
                                                </div>
                                            </div>
                                        </div>

                                        @if($needsRef)
                                            <div>
                                                <label for="pm-ref-{{ $index }}" class="mb-1 block text-xs text-gray-600 dark:text-gray-400">{{ __('Reference / Transaction ID') }} <span class="text-red-500">*</span></label>
                                                <input
                                                    id="pm-ref-{{ $index }}"
                                                    wire:model="payments.{{ $index }}.reference"
                                                    wire:keydown.enter="completeSale"
                                                    type="text"
                                                    maxlength="100"
                                                    placeholder="Txn ID"
                                                    class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm shadow-sm focus:border-brand-500 focus:ring-brand-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                                                >
                                            </div>
                                        @endif
                                    </div>
                                @endforeach

                                @if($showQuickTenders)
                                    <div class="flex flex-wrap items-center gap-2" aria-label="{{ __('Quick cash amounts') }}">
                                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('Quick cash') }}</span>
                                        @foreach($quickTenders as $tender)
                                            <button
                                                type="button"
                                                @click="tender({{ Js::from($tender['amount']) }})"
                                                class="inline-flex items-center gap-1 rounded-full border border-border bg-surface px-3 py-1 text-sm font-medium text-gray-700 tabular-nums transition-colors hover:border-brand-400 hover:bg-brand-50 hover:text-brand-800 dark:text-gray-200 dark:hover:border-brand-500 dark:hover:bg-brand-950/40"
                                            >
                                                @if($tender['exact'])<span class="text-brand-700 dark:text-brand-300">{{ __('Exact') }}</span>·@endif
                                                {{ $money($tender['amount']) }}
                                            </button>
                                        @endforeach
                                    </div>
                                @endif

                                @if(count($payments) < 4)
                                    <button type="button" wire:click="addPaymentMethod" class="inline-flex items-center gap-1 text-sm font-medium text-brand-600 hover:text-brand-800 dark:text-brand-400">
                                        <x-ui.icon name="plus" class="size-4" />{{ __('Split payment — add another method') }}
                                    </button>
                                @endif

                                <div>
                                    <label for="checkout-notes" class="mb-1 block text-xs text-gray-600 dark:text-gray-400">{{ __('Notes') }} <span class="font-normal text-gray-500">({{ __('optional') }})</span></label>
                                    <textarea id="checkout-notes" wire:model="notes" rows="2" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm shadow-sm focus:border-brand-500 focus:ring-brand-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white"></textarea>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- Sheet footer: the money picture + the two exits. Always visible (outside the scroll area). --}}
                    <footer class="border-t border-border bg-gray-50/70 px-5 py-4 dark:bg-gray-800/60">
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                            <dl class="space-y-0.5 text-sm">
                                <div class="flex justify-between gap-8 text-gray-600 dark:text-gray-400">
                                    <dt>{{ __('Bill') }}</dt>
                                    <dd class="font-medium tabular-nums">{{ $money($cartTotal) }}</dd>
                                </div>
                                <div class="flex justify-between gap-8 text-gray-600 dark:text-gray-400">
                                    <dt>{{ __('Received') }}</dt>
                                    <dd class="font-medium tabular-nums" x-text="fmt(paid)">{{ $money($totalPaid) }}</dd>
                                </div>
                            </dl>

                            {{-- Change / short — instant (Alpine), server values as the pre-Alpine fallback --}}
                            <div class="text-right" aria-live="polite">
                                <p x-cloak x-show="change > 0" class="text-xs font-medium tracking-wide text-brand-700 uppercase dark:text-brand-300">{{ __('Change to return') }}</p>
                                <p x-cloak x-show="change > 0" class="text-2xl font-bold text-brand-700 tabular-nums dark:text-brand-300">{{ config('app.currency_symbol') }}<span x-text="fmt(change)">{{ $money($changeDue) }}</span></p>
                                <p x-cloak x-show="change &lt; 0" class="text-xs font-medium tracking-wide text-red-600 uppercase dark:text-red-400">{{ __('Still due') }}</p>
                                <p x-cloak x-show="change &lt; 0" class="text-2xl font-bold text-red-600 tabular-nums dark:text-red-400">{{ config('app.currency_symbol') }}<span x-text="fmt(-change)">{{ $money($shortBy) }}</span></p>
                                <p x-cloak x-show="change === 0 && paid > 0" class="inline-flex items-center gap-1.5 text-sm font-semibold text-emerald-700 dark:text-emerald-300">
                                    <x-ui.icon name="check" class="size-4" />{{ __('Exact amount') }}
                                </p>
                            </div>

                            <div class="flex gap-2">
                                <button type="button" wire:click="closeCheckout" class="inline-flex items-center gap-1.5 rounded-lg border border-border bg-surface px-4 py-3 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-800">
                                    {{ __('Back to cart') }}
                                </button>
                                <button type="button" wire:click="completeSale" wire:loading.attr="disabled" class="inline-flex min-w-44 items-center justify-center gap-2 rounded-lg bg-brand-600 px-5 py-3 text-sm font-semibold text-white shadow-sm hover:bg-brand-700 disabled:opacity-50">
                                    <span wire:loading.remove class="inline-flex items-center gap-2">
                                        <x-ui.icon name="check" class="size-4" />{{ __('Complete Sale') }}
                                        <span x-cloak x-show="change > 0" class="rounded bg-white/20 px-1.5 py-0.5 text-xs font-medium tabular-nums">{{ __('return') }} {{ config('app.currency_symbol') }}<span x-text="fmt(change)">{{ $money($changeDue) }}</span></span>
                                    </span>
                                    <span wire:loading class="inline-flex items-center gap-2">
                                        <svg class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" /><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" /></svg>
                                        {{ __('Completing…') }}
                                    </span>
                                </button>
                            </div>
                        </div>
                    </footer>
                @endif
            </div>
        </div>
    @endif
</div>
