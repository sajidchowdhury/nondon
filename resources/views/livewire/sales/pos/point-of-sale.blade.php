@php
    // POS money display: the glyph from config + a plain 2-decimal amount
    // (NO thousands separator — tests and the receipt compare "1000.00").
    $money = fn ($amount) => config('app.currency_symbol').number_format((float) $amount, 2, '.', '');
    $atMin = static fn (array $row) => (bool) ($row['at_or_below_minimum'] ?? false);
@endphp
{{--
    POS UX pass (docs/29) — one lookup bar, two modes.

    `mode` is a pure Alpine state on this root: switching Scan ↔ Search
    never costs a Livewire round-trip. Switch by clicking the segmented
    control, pressing F2 / Ctrl+K anywhere on the page, or swiping the card
    horizontally (touch). Every server action is still the Livewire call it
    was before this pass.

    The toast keys on $wire.flashSeq (bumped by the component whenever a
    flash message is set) so a repeated identical message still re-plays.
--}}
<div
    x-data="{
        mode: 'scan',
        touchX: null,
        flashHidden: false,
        lastSeq: -1,
        flashTimer: null,
        setMode(target) {
            this.mode = target;
            this.$nextTick(() => {
                const el = target === 'scan' ? this.$refs.scanInput : this.$refs.searchInput;
                if (el) { el.focus(); if (target === 'scan') el.select(); }
            });
        },
        toggleMode() { this.setMode(this.mode === 'scan' ? 'search' : 'scan'); },
        touchStart(e) { this.touchX = e.touches[0].clientX; },
        touchEnd(e) {
            if (this.touchX === null) return;
            const dx = e.changedTouches[0].clientX - this.touchX;
            this.touchX = null;
            if (Math.abs(dx) > 60) this.toggleMode();
        },
        refocus(ref) { this.$nextTick(() => this.$refs[ref] && this.$refs[ref].focus()); },
        notify() {
            if ($wire.flashSeq === this.lastSeq) return;
            this.lastSeq = $wire.flashSeq;
            this.flashHidden = false;
            clearTimeout(this.flashTimer);
            this.flashTimer = setTimeout(() => { this.flashHidden = true; }, 5000);
        }
    }"
    x-init="lastSeq = $wire.flashSeq"
    x-effect="notify()"
    @keydown.f2.prevent="toggleMode()"
    @keydown.ctrl.k.prevent="toggleMode()"
    class="relative"
>
    {{-- Flash toast (success / error). Server-rendered text; Alpine only times it out. --}}
    <div class="pointer-events-none fixed inset-x-0 top-20 z-[60] flex justify-center px-4 sm:justify-end sm:pr-8" aria-live="polite">
        <div
            x-cloak
            x-show="! flashHidden && ($wire.scanSuccess || $wire.scanError)"
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0 -translate-y-2"
            x-transition:enter-end="opacity-100 translate-y-0"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="opacity-100"
            x-transition:leave-end="opacity-0"
            class="pointer-events-auto flex max-w-sm items-start gap-2 rounded-lg px-4 py-2.5 text-sm shadow-lg ring-1"
            :class="$wire.scanError
                ? 'bg-red-50 text-red-800 ring-red-600/20 dark:bg-red-950/70 dark:text-red-200 dark:ring-red-500/30'
                : 'bg-emerald-50 text-emerald-800 ring-emerald-600/20 dark:bg-emerald-950/70 dark:text-emerald-200 dark:ring-emerald-500/30'"
        >
            <span x-show="$wire.scanError" class="mt-0.5 shrink-0"><x-ui.icon name="circle-alert" class="size-4" /></span>
            <span x-show="! $wire.scanError" class="mt-0.5 shrink-0"><x-ui.icon name="circle-check" class="size-4" /></span>
            <span x-text="$wire.scanSuccess || $wire.scanError">{{ $scanSuccess ?: $scanError }}</span>
        </div>
    </div>

    {{-- Page header: branch chip + sale type (deferred model — rides along with the next action) --}}
    <div class="mb-5 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Point of Sale') }}</h1>
            <p class="mt-1 flex items-center gap-1.5 text-sm text-gray-600 dark:text-gray-400">
                <x-ui.icon name="building-2" class="size-4" />
                @if($branchName)
                    {{ __('Branch: :name', ['name' => $branchName]) }}
                @else
                    {{ __('No active branch assigned.') }}
                @endif
            </p>
        </div>

        <div class="inline-flex w-fit rounded-lg bg-gray-100 p-1 dark:bg-gray-800" role="group" aria-label="{{ __('Sale type') }}">
            <label class="cursor-pointer">
                <input type="radio" wire:model="saleType" value="retail" class="peer sr-only">
                <span class="block rounded-md px-3 py-1.5 text-sm font-medium text-gray-500 transition-colors peer-checked:bg-white peer-checked:text-gray-900 peer-checked:shadow-sm dark:peer-checked:bg-gray-900 dark:peer-checked:text-white">
                    {{ __('Retail') }}
                </span>
            </label>
            <label class="cursor-pointer">
                <input type="radio" wire:model="saleType" value="wholesale" class="peer sr-only">
                <span class="block rounded-md px-3 py-1.5 text-sm font-medium text-gray-500 transition-colors peer-checked:bg-white peer-checked:text-gray-900 peer-checked:shadow-sm dark:peer-checked:bg-gray-900 dark:peer-checked:text-white">
                    {{ __('Wholesale') }}
                </span>
            </label>
        </div>
    </div>

    <div class="grid grid-cols-1 gap-5 lg:grid-cols-12">
        {{-- ───────────────────────── Lookup: one bar, two modes ───────────────────────── --}}
        <section
            class="rounded-xl bg-surface shadow-sm ring-1 ring-border lg:col-span-5 lg:self-start"
            @touchstart.passive="touchStart($event)"
            @touchend.passive="touchEnd($event)"
            aria-label="{{ __('Look up a garment') }}"
        >
            {{-- Sliding segmented control --}}
            <div class="flex items-center justify-between gap-3 border-b border-border px-4 py-3">
                <div class="relative grid w-full max-w-xs grid-cols-2 rounded-lg bg-gray-100 p-1 select-none dark:bg-gray-800" role="tablist" aria-label="{{ __('Lookup mode') }}">
                    <span
                        aria-hidden="true"
                        class="absolute inset-y-1 left-1 w-[calc(50%-0.25rem)] rounded-md bg-white shadow-sm ring-1 ring-border transition-transform duration-200 ease-out dark:bg-gray-900"
                        :class="mode === 'search' ? 'translate-x-full' : ''"
                    ></span>
                    <button
                        type="button"
                        role="tab"
                        :aria-selected="mode === 'scan'"
                        @click="setMode('scan')"
                        class="relative z-10 flex items-center justify-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium transition-colors"
                        :class="mode === 'scan'
                            ? 'text-gray-900 dark:text-white'
                            : 'text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200'"
                    >
                        <x-ui.icon name="scan-barcode" class="size-4" />
                        <span>{{ __('Scan') }}</span>
                    </button>
                    <button
                        type="button"
                        role="tab"
                        :aria-selected="mode === 'search'"
                        @click="setMode('search')"
                        class="relative z-10 flex items-center justify-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium transition-colors"
                        :class="mode === 'search'
                            ? 'text-gray-900 dark:text-white'
                            : 'text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200'"
                    >
                        <x-ui.icon name="search" class="size-4" />
                        <span>{{ __('Search') }}</span>
                    </button>
                </div>
                <div class="hidden items-center gap-1 text-xs text-gray-500 sm:flex dark:text-gray-400" aria-hidden="true">
                    <kbd class="rounded border border-border bg-surface px-1.5 py-0.5 font-mono text-[11px]">F2</kbd>
                    <span>{{ __('or') }}</span>
                    <kbd class="rounded border border-border bg-surface px-1.5 py-0.5 font-mono text-[11px]">Ctrl</kbd>
                    <kbd class="rounded border border-border bg-surface px-1.5 py-0.5 font-mono text-[11px]">K</kbd>
                    <span>{{ __('to switch') }}</span>
                </div>
            </div>

            {{-- SCAN panel --}}
            <div
                x-show="mode === 'scan'"
                x-transition:enter="transition ease-out duration-150"
                x-transition:enter-start="opacity-0 -translate-x-2"
                x-transition:enter-end="opacity-100 translate-x-0"
                class="p-4"
            >
                <label for="pos-scan" class="sr-only">{{ __('Scan barcode or serial') }}</label>
                <div class="flex gap-2">
                    <div class="relative flex-1">
                        <x-ui.icon name="scan-line" class="pointer-events-none absolute top-1/2 left-3 size-5 -translate-y-1/2 text-gray-400" />
                        <input
                            id="pos-scan"
                            x-ref="scanInput"
                            wire:model="scanInput"
                            wire:keydown.enter="scanBarcode"
                            type="text"
                            inputmode="text"
                            autocomplete="off"
                            autofocus
                            placeholder="{{ __('Scan or type a barcode / serial — e.g. NND-25-00001 or 25-00001') }}"
                            class="w-full rounded-lg border border-gray-300 py-3 pr-3 pl-10 text-base shadow-sm placeholder:text-gray-400 focus:border-brand-500 focus:ring-brand-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white dark:placeholder:text-gray-500"
                        >
                    </div>
                    <button
                        type="button"
                        wire:click="scanBarcode"
                        wire:loading.attr="disabled"
                        @click="refocus('scanInput')"
                        class="inline-flex items-center gap-1.5 rounded-lg bg-brand-600 px-4 py-3 text-sm font-medium whitespace-nowrap text-white shadow-sm hover:bg-brand-700 disabled:opacity-50"
                    >
                        <span wire:loading.remove class="inline-flex items-center gap-1.5"><x-ui.icon name="plus" class="size-4" />{{ __('Add') }}</span>
                        <span wire:loading class="inline-flex items-center gap-1.5">
                            <svg class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" /><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" /></svg>
                            {{ __('Adding') }}…
                        </span>
                    </button>
                </div>
                <p class="mt-2 flex items-start gap-1.5 text-xs text-gray-500 dark:text-gray-400">
                    <x-ui.icon name="zap" class="mt-0.5 size-3.5 shrink-0" />
                    <span>{{ __('Hardware scanners that type + Enter are supported. Focus stays here, so you can scan piece after piece.') }}</span>
                </p>
            </div>

            {{-- SEARCH panel --}}
            <div
                x-show="mode === 'search'"
                x-cloak
                x-transition:enter="transition ease-out duration-150"
                x-transition:enter-start="opacity-0 translate-x-2"
                x-transition:enter-end="opacity-100 translate-x-0"
                class="p-4"
            >
                <label for="pos-search" class="sr-only">{{ __('Search by product or barcode') }}</label>
                <div class="relative">
                    <x-ui.icon name="search" class="pointer-events-none absolute top-1/2 left-3 size-5 -translate-y-1/2 text-gray-400" />
                    <input
                        id="pos-search"
                        x-ref="searchInput"
                        type="search"
                        inputmode="search"
                        autocomplete="off"
                        wire:model.live.debounce.300ms="searchTerm"
                        wire:keydown.escape="$set('searchTerm', '')"
                        placeholder="{{ __('Type a product name, code, barcode or serial…') }}"
                        class="w-full rounded-lg border border-gray-300 py-3 pr-10 pl-10 text-base shadow-sm placeholder:text-gray-400 focus:border-brand-500 focus:ring-brand-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white dark:placeholder:text-gray-500"
                    >
                    <span wire:loading wire:target="searchTerm" class="absolute top-1/2 right-3 -translate-y-1/2 text-gray-400">
                        <svg class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" /><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" /></svg>
                    </span>
                </div>

                @if(! empty($searchResults))
                    <ul class="scrollbar-thin mt-3 max-h-[28rem] divide-y divide-border overflow-y-auto rounded-lg border border-border" role="listbox" aria-label="{{ __('Matching garments at your branch') }}">
                        @foreach($searchResults as $row)
                            @php $inCart = in_array((int) $row['garment_id'], array_map('intval', $inCartIds), true); @endphp
                            <li role="option">
                                <button
                                    type="button"
                                    @if(! $inCart) wire:click="addByGarmentId({{ $row['garment_id'] }})" @endif
                                    @disabled($inCart)
                                    @click="refocus('searchInput')"
                                    class="flex w-full items-center justify-between gap-3 px-3 py-2.5 text-left transition-colors
                                        @if($inCart) bg-gray-50 opacity-60 dark:bg-gray-800 @else hover:bg-gray-50 active:bg-brand-50 dark:hover:bg-gray-700 dark:active:bg-brand-950/40 @endif"
                                >
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-sm font-medium text-gray-900 dark:text-white">
                                            {{ $row['product_name'] }}
                                            @if($row['size_label'])
                                                <span class="ml-1 inline-flex items-center rounded border border-border px-1.5 py-0.5 text-[11px] font-medium text-gray-600 dark:text-gray-300">{{ $row['size_label'] }}</span>
                                            @endif
                                            @if($row['is_clearance'])
                                                <span class="ml-1 inline-flex items-center rounded px-1.5 py-0.5 text-[11px] font-medium bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200">{{ __('clearance') }}</span>
                                            @endif
                                        </span>
                                        <span class="block truncate text-xs text-gray-500 dark:text-gray-400">{{ $row['barcode'] }} · {{ $row['serial'] }}</span>
                                    </span>
                                    <span class="flex shrink-0 items-center gap-2">
                                        <span class="text-sm font-semibold text-gray-900 dark:text-white tabular-nums">{{ $money($row['price']) }}</span>
                                        @if($inCart)
                                            <span class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium text-gray-600 ring-1 ring-gray-600/20 ring-inset dark:text-gray-300 dark:ring-gray-500/30">
                                                <x-ui.icon name="check" class="size-3" />{{ __('In cart') }}
                                            </span>
                                        @else
                                            <x-ui.icon name="plus" class="size-4 text-brand-600 dark:text-brand-400" />
                                        @endif
                                    </span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                    <p class="mt-2 flex items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400">
                        <x-ui.icon name="info" class="size-3.5" />
                        {{ __('Only pieces that can be sold at your branch are listed.') }}
                    </p>
                @elseif(trim($searchTerm) !== '')
                    <p class="mt-3 rounded-md bg-gray-50 px-3 py-2.5 text-sm text-gray-600 dark:bg-gray-800 dark:text-gray-400">
                        {{ __('No matching pieces at your branch. Try a barcode, serial or fewer letters.') }}
                    </p>
                @endif
            </div>
        </section>

        {{-- ───────────────────────── Cart ───────────────────────── --}}
        <section class="flex flex-col rounded-xl bg-surface shadow-sm ring-1 ring-border lg:sticky lg:top-20 lg:col-span-7 lg:max-h-[calc(100vh-9.5rem)]" aria-label="{{ __('Cart') }}">
            <header class="flex items-center justify-between gap-3 border-b border-border px-4 py-3">
                <h2 class="flex items-center gap-2 text-base font-semibold text-gray-900 dark:text-white">
                    <x-ui.icon name="shopping-cart" class="size-4 text-brand-600 dark:text-brand-400" />
                    {{ __('Cart') }}
                    <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-600 dark:bg-gray-700 dark:text-gray-300">{{ $itemCount }}</span>
                </h2>
                @if($itemCount > 0)
                    <button
                        type="button"
                        wire:click="clearCart"
                        wire:confirm="{{ __('Clear the entire cart?') }}"
                        class="inline-flex items-center gap-1 rounded-md px-2 py-1 text-sm text-red-600 hover:bg-red-50 hover:text-red-800 dark:text-red-400 dark:hover:bg-red-950/40"
                    >
                        <x-ui.icon name="trash-2" class="size-4" />{{ __('Clear') }}
                    </button>
                @endif
            </header>

            @if(empty($cartItems))
                <div class="flex flex-1 flex-col items-center justify-center px-6 py-16 text-center">
                    <div class="flex size-14 items-center justify-center rounded-full bg-gray-100 dark:bg-gray-800">
                        <x-ui.icon name="scan-line" class="size-7 text-gray-400" />
                    </div>
                    <p class="mt-4 text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Cart is empty') }}</p>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Scan a barcode or search to add items.') }}</p>
                    <button x-show="mode === 'scan'" type="button" @click="toggleMode()" class="mt-4 text-sm font-medium text-brand-600 hover:text-brand-700 dark:text-brand-400">
                        {{ __('Switch to product search') }} →
                    </button>
                </div>
            @else
                <ul class="scrollbar-thin flex-1 divide-y divide-border overflow-y-auto">
                    @foreach($cartItems as $row)
                        <li wire:key="cart-{{ $row['garment_id'] }}" class="flex items-start gap-3 px-4 py-3">
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-medium text-gray-900 dark:text-white">
                                    {{ $row['product_name'] }}
                                    @if($row['is_clearance'])
                                        <span class="ml-1 inline-flex items-center rounded px-1.5 py-0.5 text-[11px] font-medium bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200">{{ __('clearance') }}</span>
                                    @endif
                                </p>
                                <p class="mt-0.5 truncate text-xs text-gray-500 dark:text-gray-400">
                                    @if($row['size_label']){{ $row['size_label'] }} · @endif{{ $row['barcode'] }}
                                </p>
                                <div class="mt-2 flex flex-wrap items-center gap-2">
                                    <label for="discount-{{ $row['garment_id'] }}" class="text-xs text-gray-500 dark:text-gray-400">{{ __('Discount') }}</label>
                                    <input
                                        id="discount-{{ $row['garment_id'] }}"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        inputmode="decimal"
                                        wire:model="discountInputs.{{ $row['garment_id'] }}"
                                        wire:blur="applyDiscount({{ $row['garment_id'] }})"
                                        placeholder="0.00"
                                        class="w-24 rounded-md border border-gray-300 px-2 py-1 text-right text-sm tabular-nums focus:border-brand-500 focus:ring-brand-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                                    >
                                    @error("discount.{$row['garment_id']}")
                                        <p class="w-full text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                                    @enderror
                                </div>
                            </div>
                            <div class="shrink-0 text-right">
                                @if(bc-comp((string) ($row['applied_discount'] ?? '0'), '0', 2) > 0)
                                    <p class="text-xs text-gray-400 line-through tabular-nums dark:text-gray-500">{{ $money($row['standard_price']) }}</p>
                                @endif
                                <p class="text-sm font-semibold tabular-nums {{ $atMin($row) ? 'text-amber-700 dark:text-amber-300' : 'text-gray-900 dark:text-white' }}">
                                    {{ $money($row['final_price']) }}
                                </p>
                                <button
                                    type="button"
                                    wire:click="removeFromCart({{ $row['garment_id'] }})"
                                    class="mt-1 inline-flex items-center gap-1 rounded px-1 py-0.5 text-xs text-red-600 hover:bg-red-50 hover:text-red-800 dark:text-red-400 dark:hover:bg-red-950/40"
                                    aria-label="{{ __('Remove :name', ['name' => $row['product_name']]) }}"
                                >
                                    <x-ui.icon name="x" class="size-3.5" />{{ __('Remove') }}
                                </button>
                            </div>
                        </li>
                    @endforeach
                </ul>

                {{-- Totals + checkout — pinned to the bottom of the cart column --}}
                <footer class="border-t border-border bg-gray-50/70 px-4 py-3 dark:bg-gray-800/60">
                    <dl class="space-y-1 text-sm">
                        <div class="flex justify-between text-gray-600 dark:text-gray-400">
                            <dt>{{ __('Subtotal') }}</dt>
                            <dd class="tabular-nums">{{ $money($subtotal) }}</dd>
                        </div>
                        <div class="flex justify-between text-gray-600 dark:text-gray-400">
                            <dt>{{ __('Total discount') }}</dt>
                            <dd class="tabular-nums">{{ $money($totalDiscount) }}</dd>
                        </div>
                        <div class="flex justify-between pt-1 text-lg font-bold text-gray-900 dark:text-white">
                            <dt>{{ __('Total') }}</dt>
                            <dd class="tabular-nums">{{ $money($totalAmount) }}</dd>
                        </div>
                    </dl>
                    <button
                        type="button"
                        wire:click="proceedToCheckout"
                        wire:loading.attr="disabled"
                        class="mt-3 flex w-full items-center justify-center gap-2 rounded-lg bg-brand-600 px-4 py-3.5 text-base font-semibold text-white shadow-sm hover:bg-brand-700 disabled:opacity-50"
                    >
                        <span wire:loading.remove class="inline-flex items-center gap-2">
                            {{ __('Checkout') }}
                            <span class="rounded-md bg-white/20 px-2 py-0.5 text-xs font-medium">{{ $itemCount }} {{ $itemCount === 1 ? __('item') : __('items') }} · {{ $money($totalAmount) }}</span>
                            <x-ui.icon name="arrow-right" class="size-5" />
                        </span>
                        <span wire:loading class="inline-flex items-center gap-2">
                            <svg class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" /><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" /></svg>
                            {{ __('Opening checkout…') }}
                        </span>
                    </button>
                </footer>
            @endif
        </section>
    </div>

    {{-- Checkout sheet (Session 3.4). Mounted inline; stays hidden until it receives openCheckout. --}}
    <livewire:checkout />
</div>
