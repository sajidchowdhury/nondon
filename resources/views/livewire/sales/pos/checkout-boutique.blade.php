@php
    $money = fn ($v) => config('app.currency_symbol').number_format((float) $v, 2, '.', '');
    $itemCount = count($cartItems);
    $firstMethod = $paymentMethods->firstWhere('name', $payments[0]['method'] ?? null);
    $needsReference = (bool) ($firstMethod?->requires_reference);
    $showQuickTenders = count($payments) === 1 && count($quickTenders) > 0;
@endphp
{{--
    Checkout pane — boutique layout (docs/30). Hidden until the POS dispatches
    `openCheckout`; renders INSIDE the Sale panel so the cashier collects with
    the cart still in view. The change to return is computed instantly in
    Alpine (integer cents) while the server totals stay the validation truth
    and the pre-Alpine fallback. On success: a light confetti (DOM spans, one
    keyframe, respects prefers-reduced-motion) + the change to hand back.
    Strings the suite asserts on are kept verbatim: "Complete Sale",
    "short by X", "Sale completed", the garment-conflict copy.
--}}
<style>
    .pos-confetti { position: fixed; top: -16px; z-index: 95; width: 8px; height: 13px; border-radius: 2px; pointer-events: none; animation: pos-cfall 1.2s linear forwards; }
    @keyframes pos-cfall { to { transform: translateY(112vh) rotate(720deg); } }
    @media (prefers-reduced-motion: reduce) { .pos-confetti { display: none; } }
</style>
<div
    x-data="{
        total: 0,
        paid: 0,
        change: 0,
        celebrated: false,
        noteOpen: false,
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
            const el = this.$refs.customerPhone ? this.$refs.customerPhone : this.$root.querySelector('.tender-input');
            if (el) el.focus();
        },
        confetti() {
            if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
            const colors = ['#16a34a', '#f5a6c8', '#d4a24e', '#7bd3a8', '#f6c453'];
            for (let i = 0; i < 26; i++) {
                const s = document.createElement('span');
                s.className = 'pos-confetti';
                s.style.left = (4 + Math.random() * 92) + 'vw';
                s.style.background = colors[Math.floor(Math.random() * colors.length)];
                s.style.width = (6 + Math.random() * 5) + 'px';
                s.style.height = (10 + Math.random() * 7) + 'px';
                s.style.borderRadius = Math.random() > 0.5 ? '50%' : '2px';
                s.style.animationDuration = (0.9 + Math.random() * 0.9) + 's';
                s.style.animationDelay = (Math.random() * 0.25) + 's';
                document.body.appendChild(s);
                setTimeout(() => s.remove(), 2300);
            }
        },
        onOpen() {
            if (! this.$wire.isOpen) { this.celebrated = false; return; }
            this.$nextTick(() => { this.loadTotal(); this.recalc(); this.focusFirst(); this.$el.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); });
            if (this.$wire.completedInvoiceId && ! this.celebrated) { this.celebrated = true; this.confetti(); }
        }
    }"
    x-effect="onOpen()"
    x-on:input="recalc()"
    x-on:change="recalc()"
    @keydown.escape.window="if ($wire.isOpen) $wire.dismiss()"
>
    @if($isOpen)
        <span x-ref="totalSource" class="hidden" data-total="{{ $cartTotal }}" aria-hidden="true"></span>

        @if($completedInvoiceId !== null)
            {{-- ───────── Celebrated ───────── --}}
            <div class="rounded-2xl bg-emerald-50 p-4 text-center ring-1 ring-emerald-600/20 dark:bg-emerald-950/40 dark:ring-emerald-500/30">
                <p class="text-4xl">🎀</p>
                <p class="mt-1 text-base font-extrabold text-emerald-900 dark:text-emerald-100">{{ __('Sale completed') }}</p>
                <p class="mt-0.5 text-sm text-emerald-800 tabular-nums dark:text-emerald-200">{{ $completedInvoiceNumber }} · {{ $money($completedSaleTotal) }}</p>
                @if(bccomp($changeToReturn, '0', 2) > 0)
                    <div class="mt-3 rounded-xl bg-white px-3 py-2 text-left ring-1 ring-emerald-600/20 dark:bg-gray-900 dark:ring-emerald-500/30">
                        <p class="text-[10px] font-bold uppercase tracking-wide text-emerald-700 dark:text-emerald-300">{{ __('Return this change to the customer') }}</p>
                        <p class="text-2xl font-extrabold text-emerald-700 tabular-nums dark:text-emerald-300">{{ $money($changeToReturn) }}</p>
                    </div>
                @endif
                <div class="mt-3 flex flex-wrap justify-center gap-2">
                    <a href="{{ route('pos.print-receipt', ['invoiceId' => $completedInvoiceId]) }}" wire:navigate class="inline-flex items-center gap-1.5 rounded-lg bg-brand-600 px-3.5 py-2 text-xs font-extrabold text-white hover:bg-brand-700">
                        <x-ui.icon name="printer" class="size-4" />{{ __('Print receipt') }}
                    </a>
                    <button type="button" wire:click="backToPos" class="inline-flex items-center gap-1.5 rounded-lg border border-border bg-surface px-3.5 py-2 text-xs font-extrabold text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-800">
                        <x-ui.icon name="plus" class="size-4" />{{ __('New sale') }}
                    </button>
                </div>
            </div>
        @else
            {{-- ───────── Collect ───────── --}}
            <div class="flex items-center gap-2 border-t border-border pt-3">
                <h3 class="text-sm font-extrabold text-gray-900 dark:text-white">🎀 {{ __('Collect :amount', ['amount' => $money($cartTotal)]) }}</h3>
                <span class="text-[11px] font-semibold text-gray-500 dark:text-gray-400">{{ $itemCount }} {{ $itemCount === 1 ? __('piece') : __('pieces') }}</span>
                <button type="button" wire:click="closeCheckout" class="ml-auto rounded-md p-1 text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-800" aria-label="{{ __('Back to cart') }}"><x-ui.icon name="x" class="size-4" /></button>
            </div>

            @if($completionError)
                <div class="flex items-start gap-2 rounded-xl bg-red-50 px-3 py-2.5 text-sm text-red-800 ring-1 ring-red-600/10 dark:bg-red-950/50 dark:text-red-200 dark:ring-red-500/30" role="alert">
                    <x-ui.icon name="circle-alert" class="mt-0.5 size-4 shrink-0" />
                    <span>{{ $completionError }}</span>
                </div>
            @endif

            {{-- Customer: attached chip, or phone lookup, or walk-in --}}
            <div class="flex flex-col gap-2">
                @if($walkIn)
                    <div class="flex items-center gap-2 rounded-xl border border-brand-500 bg-brand-50 px-3 py-2 text-sm font-semibold text-brand-800 dark:bg-brand-950/30 dark:text-brand-200">
                        <x-ui.icon name="check" class="size-4" />
                        <span>{{ __('Walk-in — no customer record') }}</span>
                        <button type="button" wire:click="toggleWalkIn" class="ml-auto text-xs font-semibold text-gray-500 hover:text-red-600 dark:text-gray-400">{{ __('change') }}</button>
                    </div>
                @elseif($customerId)
                    <div class="flex items-center gap-2 rounded-xl border border-dashed border-brand-500 bg-brand-50 px-3 py-2 text-sm font-semibold text-brand-800 dark:bg-brand-950/30 dark:text-brand-200">
                        <x-ui.icon name="user-round" class="size-4" />
                        <span class="truncate">{{ $foundCustomerName }} <span class="font-normal text-brand-700/80 dark:text-brand-300/80">{{ $customerPhone }}</span></span>
                        <button type="button" wire:click="detachCustomer" class="ml-auto text-xs font-semibold text-gray-500 hover:text-red-600 dark:text-gray-400">{{ __('detach') }}</button>
                    </div>
                    @if($customerName)
                        <p class="text-[11.5px] text-gray-500 dark:text-gray-400">{{ __('Name') }}: {{ $customerName }}</p>
                    @endif
                @else
                    <div class="flex gap-2">
                        <input x-ref="customerPhone" wire:model="customerPhone" wire:keydown.enter="lookupCustomer" type="tel" inputmode="tel" autocomplete="tel" placeholder="{{ __('Customer phone — existing or new') }}" class="min-w-0 flex-1 rounded-xl border border-border px-3 py-2.5 text-sm shadow-sm focus:border-brand-500 focus:ring-brand-500 dark:bg-gray-700 dark:text-white">
                        <button type="button" wire:click="lookupCustomer" wire:loading.attr="disabled" class="shrink-0 rounded-xl border border-border bg-surface px-3 py-2.5 text-xs font-extrabold text-gray-700 hover:bg-gray-50 disabled:opacity-50 dark:text-gray-200">{{ __('Look up') }}</button>
                    </div>
                    @error('customerPhone') <p class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    @if($customerLookupDone && $foundCustomerName)
                        <p class="inline-flex items-center gap-1.5 text-xs font-semibold text-emerald-700 dark:text-emerald-300"><x-ui.icon name="circle-check" class="size-4" />{{ __('Existing customer') }}: {{ $foundCustomerName }}</p>
                    @elseif($customerLookupDone)
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('New number — a customer record will be created at completion.') }}</p>
                    @endif
                    <label class="flex items-center gap-2">
                        <input wire:model="customerName" type="text" maxlength="255" placeholder="{{ __('Name (optional)') }}" class="min-w-0 flex-1 rounded-xl border border-border px-3 py-2 text-sm shadow-sm focus:border-brand-500 focus:ring-brand-500 dark:bg-gray-700 dark:text-white">
                    </label>
                    <button type="button" wire:click="toggleWalkIn" class="self-start text-xs font-semibold text-gray-500 hover:text-brand-700 dark:text-gray-400">{{ __('No record? Sell as walk-in →') }}</button>
                @endif
            </div>

            {{-- Collection method chips (one line) --}}
            <div>
                <p class="mb-1.5 text-[11px] font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Collection method') }}</p>
                <div class="flex flex-wrap gap-1.5">
                    @foreach($paymentMethods as $method)
                        {{-- Server-rendered active state: the $set round-trip re-renders the chips (no Alpine class merge to fight) --}}
                        <button type="button" wire:click="$set('payments.0.method', '{{ $method->name }}')"
                                class="rounded-lg border px-3 py-1.5 text-xs font-extrabold transition-colors {{ ($payments[0]['method'] ?? '') === $method->name ? 'border-brand-600 bg-brand-600 text-white' : 'border-border bg-surface text-gray-600 hover:border-brand-400 dark:text-gray-300' }}">
                            {{ $method->display_name }}
                        </button>
                    @endforeach
                </div>
            </div>

            {{-- Amount received + quick tenders + reference --}}
            <div class="flex flex-col gap-2">
                <div class="flex gap-2">
                    <div class="relative min-w-0 flex-1">
                        <span class="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-gray-400">{{ config('app.currency_symbol') }}</span>
                        <input type="text" inputmode="decimal" autocomplete="off" wire:model="payments.0.amount" @if(! $needsReference) wire:keydown.enter="completeSale" @endif placeholder="0.00"
                               class="tender-input w-full rounded-xl border border-border py-2.5 pr-3 pl-8 text-right text-lg font-extrabold tabular-nums shadow-sm focus:border-brand-500 focus:ring-brand-500 dark:bg-gray-700 dark:text-white">
                    </div>
                    @if($needsReference)
                        <input wire:model="payments.0.reference" wire:keydown.enter="completeSale" type="text" maxlength="100" placeholder="{{ __('Txn ID') }}" class="min-w-0 flex-1 rounded-xl border border-border px-3 py-2.5 text-sm shadow-sm focus:border-brand-500 focus:ring-brand-500 dark:bg-gray-700 dark:text-white">
                    @endif
                </div>
                @if($showQuickTenders)
                    <div class="flex flex-wrap gap-1.5">
                        <span class="self-center text-[11px] font-bold text-gray-500 dark:text-gray-400">{{ $firstMethod?->is_cash_method ? __('Quick cash') : __('Amount') }}</span>
                        @foreach($quickTenders as $tender)
                            @continue(! $firstMethod?->is_cash_method && ! $tender['exact'])
                            <button type="button" @click="tender({{ Js::from($tender['amount']) }})"
                                    class="rounded-lg border border-border px-2.5 py-1 text-xs font-bold text-gray-700 tabular-nums transition-colors hover:border-brand-400 hover:bg-brand-50 hover:text-brand-800 dark:text-gray-200 dark:hover:bg-brand-950/40">
                                @if($tender['exact'])<span class="text-brand-700 dark:text-brand-300">{{ __('Exact') }}</span> · @endif{{ $money($tender['amount']) }}
                            </button>
                        @endforeach
                    </div>
                @endif
            </div>

            {{-- Change / short — instant --}}
            <div class="rounded-xl border border-dashed border-brand-500 bg-brand-50 px-3.5 py-2.5 dark:bg-brand-950/30" aria-live="polite">
                <div class="flex items-center justify-between">
                    <span class="text-[13px] font-semibold text-gray-600 dark:text-gray-300">{{ __('Received') }} <b class="tabular-nums" x-text="fmt(paid)">{{ $money($totalPaid) }}</b> · {{ __('Bill') }} <b class="tabular-nums">{{ $money($cartTotal) }}</b></span>
                </div>
                <div class="mt-1 flex items-center justify-between">
                    <span class="text-[13px] font-semibold text-gray-500 dark:text-gray-400">{{ __('Change due') }}</span>
                    <b class="text-xl text-brand-700 tabular-nums dark:text-brand-300">{{ config('app.currency_symbol') }}<span x-text="fmt(change)">{{ $money($changeDue) }}</span></b>
                </div>
                <p x-cloak x-show="change &lt; 0" class="mt-1 text-sm font-extrabold text-red-600 dark:text-red-400">{{ __('Still due') }} {{ config('app.currency_symbol') }}<span x-text="fmt(-change)">{{ $money($shortBy) }}</span></p>
                <p x-cloak x-show="change === 0 && paid > 0" class="mt-1 inline-flex items-center gap-1 text-xs font-extrabold text-emerald-700 dark:text-emerald-300"><x-ui.icon name="check" class="size-3.5" />{{ __('Exact amount') }}</p>
            </div>

            {{-- Notes (collapsible) --}}
            <div>
                <button type="button" @click="noteOpen = ! noteOpen" class="inline-flex items-center gap-1 text-xs font-semibold text-gray-500 hover:text-brand-700 dark:text-gray-400">📝 {{ noteOpen ? __('Hide note') : __('Add a note (gift wrap, alterations…)') }}</button>
                <textarea x-show="noteOpen" x-cloak wire:model="notes" rows="2" placeholder="{{ __('e.g. hem shortening by Friday') }}" class="mt-2 w-full rounded-lg border border-border px-3 py-2 text-sm shadow-sm focus:border-brand-500 focus:ring-brand-500 dark:bg-gray-700 dark:text-white"></textarea>
            </div>

            <div class="grid grid-cols-[1fr_2.4fr] gap-2">
                <button type="button" wire:click="closeCheckout" class="rounded-xl border border-border bg-surface px-3 py-3 text-[13px] font-bold text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-800">{{ __('Back to cart') }}</button>
                <button type="button" wire:click="completeSale" wire:loading.attr="disabled" class="rounded-xl bg-brand-600 px-4 py-3 text-sm font-extrabold text-white shadow-lg shadow-brand-600/25 transition-all hover:bg-brand-700 disabled:opacity-50">
                    <span wire:loading.remove class="inline-flex items-center gap-1.5"><x-ui.icon name="check" class="size-4" />{{ __('Complete Sale') }}</span>
                    <span wire:loading class="inline-flex items-center gap-2">
                        <svg class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" /><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" /></svg>
                        {{ __('Completing…') }}
                    </span>
                </button>
            </div>
            <p class="text-[11px] leading-relaxed text-gray-500 dark:text-gray-400">{{ __('💡 bKash, Nagad, bank transfer and card ask for the transaction reference. The minimum price rule still applies to every discount.') }}</p>
        @endif
    @endif
</div>
