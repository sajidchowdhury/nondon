@php
    $money = fn ($v) => config('app.currency_symbol').number_format((float) $v, 2, '.', '');
    $itemCount = count($cartItems);
    $firstMethod = $paymentMethods->firstWhere('name', $payments[0]['method'] ?? null);
    $needsReference = (bool) ($firstMethod?->requires_reference);
    $showQuickTenders = count($payments) === 1 && count($quickTenders) > 0;
@endphp
{{--
    Checkout pane — boutique layout (docs/30), premium skin (docs/30 §7).
    Hidden until the POS dispatches `openCheckout`; renders INSIDE the Sale
    panel so the cashier collects with the cart still in view. The change to
    return is computed instantly in Alpine (integer cents) while the server
    totals stay the validation truth and the pre-Alpine fallback. On success:
    a light confetti (DOM spans, one keyframe, respects prefers-reduced-motion)
    + the change to hand back. Strings the suite asserts on are kept verbatim:
    "Complete Sale", "short by X", "Sale completed", the garment-conflict copy.
    All presentation classes are the .npos skin (resources/css/pos.css) — the
    root carries `ncheckout`; every wire: / x- directive is byte-identical to
    the previous boutique markup (the docs/29 lesson).

    ONE root element (owner report 2026-12-29: "click Collect and nothing
    happens"). Livewire attaches to the FIRST root and rewrites only that on
    every update — when the confetti <style> sat beside the pane as a second
    root, the pane opened server-side but the browser never redrew it. The
    style block therefore lives INSIDE the root div.
--}}
<div class="ncheckout"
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
            const colors = ['#D81E7B', '#F5A6C8', '#D4A24E', '#7BD3A8', '#8AB4FF', '#F6C453'];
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
    <style>
        .pos-confetti { position: fixed; top: -16px; z-index: 95; width: 8px; height: 13px; border-radius: 2px; pointer-events: none; animation: pos-cfall 1.2s linear forwards; }
        @keyframes pos-cfall { to { transform: translateY(112vh) rotate(720deg); } }
        @media (prefers-reduced-motion: reduce) { .pos-confetti { display: none; } }
    </style>
    @if($isOpen)
        <span x-ref="totalSource" class="hidden" data-total="{{ $cartTotal }}" aria-hidden="true"></span>

        @if($completedInvoiceId !== null)
            {{-- ───────── Celebrated ───────── --}}
            <div class="npos-success">
                <p class="npos-em">🎀</p>
                <b>{{ __('Sale completed') }}</b>
                <p class="npos-success-meta">{{ $completedInvoiceNumber }} · {{ $money($completedSaleTotal) }}</p>
                @if(bccomp($changeToReturn, '0', 2) > 0)
                    <div class="npos-changeret">
                        <small>{{ __('Return this change to the customer') }}</small>
                        <b>{{ $money($changeToReturn) }}</b>
                    </div>
                @endif
                <div class="npos-success-actions">
                    <a href="{{ route('pos.print-receipt', ['invoiceId' => $completedInvoiceId]) }}" wire:navigate class="npos-btn npos-btn-sm" style="display: inline-flex; align-items: center; gap: 6px;">
                        <x-ui.icon name="printer" />{{ __('Print receipt') }}
                    </a>
                    <button type="button" wire:click="backToPos" class="npos-ghostbtn" style="padding: 9px 14px; font-size: 12.5px; display: inline-flex; align-items: center; gap: 6px;">
                        <x-ui.icon name="plus" />{{ __('New sale') }}
                    </button>
                </div>
            </div>
        @else
            {{-- ───────── Collect ───────── --}}
            <div class="npos-chead">
                <h3>🎀 {{ __('Collect :amount', ['amount' => $money($cartTotal)]) }}</h3>
                <span class="npos-hint">{{ $itemCount }} {{ $itemCount === 1 ? __('piece') : __('pieces') }}</span>
                <button type="button" wire:click="closeCheckout" class="npos-cclose" aria-label="{{ __('Back to cart') }}"><x-ui.icon name="x" /></button>
            </div>

            @if($completionError)
                <div class="npos-alert" style="margin-bottom: 0;" role="alert">
                    <x-ui.icon name="circle-alert" />
                    <span>{{ $completionError }}</span>
                </div>
            @endif

            {{-- Customer: attached chip, or phone lookup, or walk-in --}}
            <div class="flex flex-col gap-2">
                @if($walkIn)
                    <div class="npos-attach">
                        <x-ui.icon name="check" />
                        <span>{{ __('Walk-in — no customer record') }}</span>
                        <button type="button" wire:click="toggleWalkIn">{{ __('change') }}</button>
                    </div>
                @elseif($customerId)
                    <div class="npos-attach">
                        <x-ui.icon name="user-round" />
                        <span class="truncate">{{ $foundCustomerName }} <span class="font-normal" style="color: var(--nmut);">{{ $customerPhone }}</span></span>
                        <button type="button" wire:click="detachCustomer">{{ __('detach') }}</button>
                    </div>
                    @if($customerName)
                        <p class="npos-hint">{{ __('Name') }}: {{ $customerName }}</p>
                    @endif
                @else
                    <div class="flex gap-2">
                        <input x-ref="customerPhone" wire:model="customerPhone" wire:keydown.enter="lookupCustomer" type="tel" inputmode="tel" autocomplete="tel" placeholder="{{ __('Customer phone — existing or new') }}" class="npos-input">
                        <button type="button" wire:click="lookupCustomer" wire:loading.attr="disabled" class="npos-ghostbtn shrink-0" style="padding: 9px 14px; font-size: 12.5px;">{{ __('Look up') }}</button>
                    </div>
                    @error('customerPhone') <p class="npos-cerr">{{ $message }}</p> @enderror
                    @if($customerLookupDone && $foundCustomerName)
                        <p class="npos-okline"><x-ui.icon name="circle-check" />{{ __('Existing customer') }}: {{ $foundCustomerName }}</p>
                    @elseif($customerLookupDone)
                        <p class="npos-hint">{{ __('New number — a customer record will be created at completion.') }}</p>
                    @endif
                    <label class="flex items-center gap-2">
                        <input wire:model="customerName" type="text" maxlength="255" placeholder="{{ __('Name (optional)') }}" class="npos-input" style="padding: 8px 14px; font-size: 13px;">
                    </label>
                    <button type="button" wire:click="toggleWalkIn" class="npos-notebtn self-start">{{ __('No record? Sell as walk-in →') }}</button>
                @endif
            </div>

            {{-- Collection method chips (one line) --}}
            <div>
                <p class="npos-lbl">{{ __('Collection method') }}</p>
                <div class="npos-paygrid">
                    @foreach($paymentMethods as $method)
                        {{-- Server-rendered active state: the $set round-trip re-renders the chips (no Alpine class merge to fight) --}}
                        <button type="button" wire:click="$set('payments.0.method', '{{ $method->name }}')"
                                class="npos-paychip {{ ($payments[0]['method'] ?? '') === $method->name ? 'npos-paychip-active' : '' }}">
                            {{ $method->display_name }}
                        </button>
                    @endforeach
                </div>
            </div>

            {{-- Amount received + quick tenders + reference --}}
            <div class="flex flex-col gap-2">
                <div class="flex gap-2">
                    <div class="npos-tenderwrap">
                        <span class="npos-cur">{{ config('app.currency_symbol') }}</span>
                        <input type="text" inputmode="decimal" autocomplete="off" wire:model="payments.0.amount" @if(! $needsReference) wire:keydown.enter="completeSale" @endif placeholder="0.00"
                               class="tender-input npos-tender">
                    </div>
                    @if($needsReference)
                        <input wire:model="payments.0.reference" wire:keydown.enter="completeSale" type="text" maxlength="100" placeholder="{{ __('Txn ID') }}" class="npos-input">
                    @endif
                </div>
                @if($showQuickTenders)
                    <div class="npos-quick">
                        <span class="npos-quicklbl">{{ $firstMethod?->is_cash_method ? __('Quick cash') : __('Amount') }}</span>
                        @foreach($quickTenders as $tender)
                            @continue(! $firstMethod?->is_cash_method && ! $tender['exact'])
                            <button type="button" @click="tender({{ Js::from($tender['amount']) }})"
                                    class="npos-qbtn">
                                @if($tender['exact'])<span class="npos-qexact">{{ __('Exact') }}</span> · @endif{{ $money($tender['amount']) }}
                            </button>
                        @endforeach
                    </div>
                @endif
            </div>

            {{-- Change / short — instant --}}
            <div class="npos-change" aria-live="polite">
                <div class="npos-change-row">
                    <span class="npos-change-lbl">{{ __('Received') }} <b x-text="fmt(paid)">{{ $money($totalPaid) }}</b> · {{ __('Bill') }} <b>{{ $money($cartTotal) }}</b></span>
                </div>
                {{-- Three mutually exclusive states: change due (overpaid) · still due (short) · exact.
                     Before, an unpaid pane read "Change due ৳-2500.00" beside "Still due ৳2500.00". --}}
                <div class="npos-change-row" x-show="change > 0" x-cloak>
                    <span class="npos-change-lbl" style="font-weight: 700;">{{ __('Change due') }}</span>
                    <b class="npos-change-amt">{{ config('app.currency_symbol') }}<span x-text="fmt(change)">{{ $money($changeDue) }}</span></b>
                </div>
                <p x-cloak x-show="change &lt; 0" class="npos-change-short">{{ __('Still due') }} {{ config('app.currency_symbol') }}<span x-text="fmt(-change)">{{ $money($shortBy) }}</span></p>
                <p x-cloak x-show="change === 0 && paid > 0" class="npos-change-exact"><x-ui.icon name="check" />{{ __('Exact amount') }}</p>
            </div>

            {{-- Notes (collapsible) --}}
            <div>
                {{-- noteOpen is ALPINE state: Blade must never echo it ({{ noteOpen }} was the
                     "Undefined constant noteOpen" crash that kept the whole checkout pane
                     — payment chips included — from ever rendering). --}}
                <button type="button" @click="noteOpen = ! noteOpen" class="npos-notebtn">📝 <span x-show="! noteOpen">{{ __('Add a note (gift wrap, alterations…)') }}</span><span x-show="noteOpen" x-cloak>{{ __('Hide note') }}</span></button>
                <textarea x-show="noteOpen" x-cloak wire:model="notes" rows="2" placeholder="{{ __('e.g. hem shortening by Friday') }}" class="npos-input npos-note"></textarea>
            </div>

            <div class="grid grid-cols-[1fr_2.4fr] gap-2">
                <button type="button" wire:click="closeCheckout" class="npos-ghostbtn" style="padding: 12px 10px; justify-content: center;">{{ __('Back to cart') }}</button>
                <button type="button" wire:click="completeSale" wire:loading.attr="disabled" class="npos-collect">
                    <span wire:loading.remove class="inline-flex items-center gap-1.5"><x-ui.icon name="check" />{{ __('Complete Sale') }}</span>
                    <span wire:loading class="inline-flex items-center gap-2">
                        <svg class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" /><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" /></svg>
                        {{ __('Completing…') }}
                    </span>
                </button>
            </div>
            <p class="npos-hint">{{ __('💡 bKash, Nagad, bank transfer and card ask for the transaction reference. The minimum price rule still applies to every discount.') }}</p>
        @endif
    @endif
</div>
