@php
    // Money display for the boutique screen: glyph from config + plain 2-decimal
    // amounts (no thousands separator — tests and receipts compare "1000.00").
    $money = fn ($v) => config('app.currency_symbol').number_format((float) $v, 2, '.', '');
    $emoji = fn (string $category) => str_contains(strtolower($category), 'bridal') ? '👰'
        : (in_array(strtolower($category), ['new', 'party', 'eid'], true) ? '✨' : '👗');
    $saleCount = $todaySales;
@endphp
{{--
    Boutique POS (docs/30) — layout modelled on the owner's mockup, rendered with
    the Nondon kit (brand tokens, x-ui.icon/badge, the app shell). Search row →
    dress wall (product tiles with size chips; one tap = one piece) → ONE sticky
    Sale/Customer panel that also collects the payment through the Checkout
    component. Tabs, category chips and the dropdown highlight are Alpine-only
    (no round-trip); every add/remove/hold is the same Livewire action as the
    classic screen. F2 search · F4 hold · F6 customer · F9 collect.
--}}
<div
    x-data="{
        tab: 'sale',
        cat: 'all',
        ddOpen: false,
        hl: 0,
        results: {{ count($searchResults) }},
        goPanel() { this.tab = 'sale'; this.$nextTick(() => this.$refs.panel && this.$refs.panel.scrollIntoView({ behavior: 'smooth', block: 'start' })); }
    }"
    @keydown.f2.prevent="$refs.scan && $refs.scan.focus()"
    @keydown.f4.prevent="$wire.holdSale()"
    @keydown.f6.prevent="tab = 'customer'; $nextTick(() => $refs.phone && $refs.phone.focus())"
    @keydown.f9.prevent="if ($wire.cartItems.length) $wire.proceedToCheckout()"
    x-effect="results = $wire.searchResults.length"
    @keydown.escape.window="ddOpen = false"
    @click="ddOpen = false"
    @click.outside="ddOpen = false"
    class="relative pb-24 lg:pb-0"
>
    {{-- ───────────── Header: title, branch, the day so far, sale type ───────────── --}}
    <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Point of Sale') }}</h1>
            <p class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-gray-600 dark:text-gray-400">
                <x-ui.icon name="building-2" class="size-4" />
                @if($branchName)
                    {{ $branchName }}
                @else
                    {{ __('No active branch assigned.') }}
                @endif
                <span class="text-gray-300 dark:text-gray-600">·</span>
                <span>{{ __('Today') }}: <b class="text-gray-900 dark:text-white">{{ $todaySales }}</b> {{ $saleCount === 1 ? __('sale') : __('sales') }} · <b class="text-gray-900 dark:text-white">{{ $money($todayCollected) }}</b> {{ __('collected') }}</span>
            </p>
        </div>
        <div class="inline-flex w-fit rounded-lg bg-gray-100 p-1 dark:bg-gray-800" role="group" aria-label="{{ __('Sale type') }}">
            <label class="cursor-pointer">
                <input type="radio" wire:model="saleType" value="retail" class="peer sr-only">
                <span class="block rounded-md px-3 py-1.5 text-sm font-medium text-gray-500 peer-checked:bg-white peer-checked:text-gray-900 peer-checked:shadow-sm dark:peer-checked:bg-gray-900 dark:peer-checked:text-white">{{ __('Retail') }}</span>
            </label>
            <label class="cursor-pointer">
                <input type="radio" wire:model="saleType" value="wholesale" class="peer sr-only">
                <span class="block rounded-md px-3 py-1.5 text-sm font-medium text-gray-500 peer-checked:bg-white peer-checked:text-gray-900 peer-checked:shadow-sm dark:peer-checked:bg-gray-900 dark:peer-checked:text-white">{{ __('Wholesale') }}</span>
            </label>
        </div>
    </div>

    {{-- ───────────── Search row: tag code in, dress out ───────────── --}}
    <div class="mb-4 flex items-stretch gap-2">
        <div class="relative min-w-0 flex-1" @click.stop>
            <div class="flex items-center gap-3 rounded-xl border-2 border-brand-600 bg-surface px-4 py-2.5 shadow-sm dark:bg-gray-800">
                <x-ui.icon name="scan-barcode" class="size-5 shrink-0 text-brand-600 dark:text-brand-400" />
                <input
                    x-ref="scan"
                    type="text"
                    inputmode="text"
                    autocomplete="off"
                    autofocus
                    wire:model.live.debounce.300ms="searchTerm"
                    wire:input.debounce.300ms="searchProducts"
                    @focus="ddOpen = true"
                    @keydown.enter.prevent="ddOpen && hl > 0 && $refs['result' + hl] ? $refs['result' + hl].click() : $wire.lookupSubmit($refs.scan.value)"
                    @keydown.arrow-down.prevent="hl = Math.min(hl + 1, results - 1)"
                    @keydown.arrow-up.prevent="hl = Math.max(hl - 1, 0)"
                    placeholder="{{ __('Scan the tag, or type the dress name / code — NND-25-00001, 25-00001, Rose Bloom') }}"
                    class="min-w-0 flex-1 border-0 bg-transparent text-base text-gray-900 placeholder:text-gray-400 focus:outline-none focus:ring-0 dark:text-white dark:placeholder:text-gray-500"
                >
                <span wire:loading wire:target="searchTerm" class="text-gray-400">
                    <svg class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" /><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" /></svg>
                </span>
                <kbd class="hidden rounded-md border border-border bg-gray-50 px-1.5 py-0.5 text-[11px] font-semibold text-gray-500 sm:inline-block dark:bg-gray-700 dark:text-gray-300">F2</kbd>
            </div>

            {{-- Matches at this branch (server-rendered; Alpine keeps the highlight) --}}
            @if(! empty($searchResults))
                <div x-show="ddOpen" x-cloak class="absolute inset-x-0 top-full z-40 mt-2 overflow-hidden rounded-xl border border-border bg-surface shadow-xl dark:bg-gray-800" role="listbox">
                    <p class="px-4 pt-3 pb-1 text-[11px] font-bold uppercase tracking-wide text-gray-500">{{ __('Matches at your branch') }}</p>
                    @foreach($searchResults as $i => $row)
                        <button
                            type="button"
                            x-ref="result{{ $i }}"
                            role="option"
                            wire:click="addByGarmentId({{ $row['garment_id'] }})"
                            @click="ddOpen = false"
                            @mouseenter="hl = {{ $i }}"
                            class="flex w-full items-center gap-3 border-b border-border/60 px-4 py-2.5 text-left text-sm last:border-0 hover:bg-brand-50 dark:hover:bg-brand-950/30"
                            :class="hl === {{ $i }} ? 'bg-brand-50 dark:bg-brand-950/30' : ''"
                        >
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-semibold text-gray-900 dark:text-white">
                                    {{ $row['product_name'] }}
                                    @if($row['size_label'])
                                        <span class="ml-1 rounded border border-border px-1.5 py-0.5 text-[11px] font-medium text-gray-600 dark:text-gray-300">{{ $row['size_label'] }}</span>
                                    @endif
                                </span>
                                <span class="block truncate text-xs text-gray-500 dark:text-gray-400">{{ $row['barcode'] }} · {{ $row['serial'] }}</span>
                            </span>
                            <span class="shrink-0 font-bold text-brand-700 tabular-nums dark:text-brand-300">{{ $money($row['price']) }}</span>
                            <span class="shrink-0 rounded-md bg-brand-600 px-2.5 py-1 text-xs font-bold text-white">{{ __('Add') }}</span>
                        </button>
                    @endforeach
                    <p class="bg-gray-50 px-4 py-2 text-[11px] leading-relaxed text-gray-500 dark:bg-gray-900 dark:text-gray-400">{{ __('↑ ↓ choose · Enter adds the highlighted (or the first) · Esc closes · an exact tag code is added instantly') }}</p>
                </div>
            @endif
        </div>

        <button type="button" wire:click="holdSale" wire:loading.attr="disabled" class="inline-flex shrink-0 items-center gap-2 rounded-xl border border-border bg-surface px-4 py-2.5 text-sm font-bold text-gray-700 hover:border-brand-400 hover:text-brand-700 disabled:opacity-50 dark:text-gray-200 dark:hover:text-brand-300">
            <span class="text-base leading-none">⏸</span>
            <span class="hidden sm:inline">{{ __('Hold') }}</span>
            <kbd class="rounded-md border border-border bg-gray-50 px-1.5 py-0.5 text-[11px] font-semibold text-gray-500 dark:bg-gray-700 dark:text-gray-300">F4</kbd>
        </button>
    </div>

    {{-- Errors (inline, persistent) --}}
    @if($scanError)
        <div class="mb-4 flex items-start gap-2 rounded-xl bg-red-50 px-4 py-2.5 text-sm text-red-800 ring-1 ring-red-600/10 dark:bg-red-950/50 dark:text-red-200 dark:ring-red-500/30" role="alert">
            <x-ui.icon name="circle-alert" class="mt-0.5 size-4 shrink-0" />
            <span>{{ $scanError }}</span>
        </div>
    @endif

    <div class="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_360px] xl:grid-cols-[minmax(0,1fr)_400px]">
        {{-- ═══════════════ LEFT · the dress wall ═══════════════ --}}
        <section class="min-w-0" aria-label="{{ __('Dress wall') }}">
            {{-- Category chips (client-side filter) --}}
            <div class="scrollbar-thin -mx-1 flex gap-2 overflow-x-auto px-1 pb-2">
                <button type="button" @click="cat = 'all'" class="rounded-full border px-3.5 py-2 text-sm font-semibold whitespace-nowrap transition-colors"
                        :class="cat === 'all' ? 'border-brand-600 bg-brand-600 text-white' : 'border-border bg-surface text-gray-600 hover:border-brand-400 dark:text-gray-300'">
                    {{ __('All dresses') }}
                </button>
                @foreach($categories as $category)
                    <button type="button" @click="cat = {{ Js::from($category) }}" class="rounded-full border px-3.5 py-2 text-sm font-semibold whitespace-nowrap transition-colors"
                            :class="cat === {{ Js::from($category) }} ? 'border-brand-600 bg-brand-600 text-white' : 'border-border bg-surface text-gray-600 hover:border-brand-400 dark:text-gray-300'">
                        {{ $emoji($category) }} {{ $category }}
                    </button>
                @endforeach
            </div>

            {{-- Fast movers today --}}
            @if(! empty($fastMovers))
                <div class="scrollbar-thin -mx-1 flex items-center gap-2 overflow-x-auto px-1 py-2">
                    <span class="shrink-0 text-xs font-bold text-gray-500 dark:text-gray-400">⚡ {{ __('Fast movers today') }}</span>
                    @foreach($fastMovers as $fm)
                        @php $fmSize = collect($tiles)->firstWhere('id', $fm['id']); $fmSizeId = $fmSize ? collect($fmSize['sizes'])->first(fn ($s) => $s['count'] > 0) : null; @endphp
                        <button type="button"
                                @if($fmSizeId) wire:click="addByProductAndSize({{ $fm['id'] }}, {{ $fmSizeId['id'] }})" @endif
                                @disabled(! $fmSizeId)
                                class="inline-flex shrink-0 items-center gap-1.5 rounded-full border border-border bg-surface px-3 py-1.5 text-xs font-semibold text-gray-700 transition-colors hover:border-brand-400 hover:bg-brand-50 disabled:opacity-50 dark:text-gray-200 dark:hover:bg-brand-950/40">
                            {{ $emoji('') }} {{ $fm['name'] }}
                            @if($fm['price']) <b class="text-brand-700 dark:text-brand-300">{{ $money($fm['price']) }}</b> @endif
                            <span class="text-gray-400">· {{ $fm['sold'] }} {{ __('sold') }}</span>
                        </button>
                    @endforeach
                </div>
            @endif

            {{-- Tiles --}}
            @if(empty($tiles))
                <div class="rounded-2xl border border-dashed border-border bg-surface p-10 text-center">
                    <p class="text-4xl">👗</p>
                    <p class="mt-3 font-semibold text-gray-800 dark:text-gray-100">{{ __('No sellable pieces at this branch yet') }}</p>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Receive stock from a purchase first — the wall fills itself.') }}</p>
                </div>
            @else
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 2xl:grid-cols-4">
                    @foreach($tiles as $tile)
                        @php
                            $defaultSize = collect($tile['sizes'])->first(fn ($s) => $s['count'] > 0);
                            $defaultSizeId = $defaultSize ? (int) $defaultSize['id'] : ($tile['sizes'] === [] ? 0 : -1);
                            $out = $tile['count'] <= 0;
                            // Single-quoted on purpose: "$wire" inside double quotes would be PHP-interpolated.
                            $tileAction = $defaultSizeId === 0
                                ? '$wire.addByProductAndSize('.$tile['id'].', null)'
                                : ($defaultSizeId > 0 ? '$wire.addByProductAndSize('.$tile['id'].', '.$defaultSizeId.')' : '');
                        @endphp
                        <div
                            x-show="cat === 'all' || cat === {{ Js::from($tile['category']) }}"
                            @click="{{ $tileAction }}"
                            role="button"
                            tabindex="0"
                            @keydown.enter.prevent="$el.click()"
                            class="flex cursor-pointer flex-col gap-1.5 rounded-2xl border border-border bg-gradient-to-br p-3.5 text-left shadow-xs transition-all hover:-translate-y-0.5 hover:border-brand-400 hover:shadow-md dark:bg-gradient-to-br dark:from-gray-800 dark:to-gray-800 {{ $tile['gradient'] }} {{ $out ? 'cursor-not-allowed opacity-55 hover:translate-y-0 hover:shadow-xs' : '' }}"
                            aria-label="{{ $tile['name'] }} · {{ $money($tile['price']) }}"
                        >
                            <span class="text-3xl leading-none drop-shadow-sm">{{ $emoji($tile['category']) }}</span>
                            <span class="line-clamp-2 text-[13px] leading-tight font-bold text-gray-900 dark:text-white">{{ $tile['name'] }}</span>
                            <span class="text-[10.5px] font-medium text-gray-500 dark:text-gray-400">{{ $tile['code'] }}</span>
                            <span class="text-sm font-extrabold text-brand-700 dark:text-brand-300 tabular-nums">
                                @if($tile['price_from']) {{ __('from') }} @endif
                                {{ $tile['price'] !== null ? $money($tile['price']) : __('no price') }}
                            </span>
                            <span class="flex flex-wrap gap-1">
                                @foreach($tile['sizes'] as $size)
                                    <button type="button"
                                            @click.stop="{{ $size['count'] > 0 ? '$wire.addByProductAndSize('.$tile['id'].', '.$size['id'].')' : '' }}"
                                            @disabled($size['count'] <= 0)
                                            class="rounded-md border border-border bg-white px-2 py-1 text-[11px] font-bold text-gray-700 transition-colors hover:border-brand-600 hover:bg-brand-600 hover:text-white disabled:cursor-not-allowed disabled:text-gray-400 disabled:line-through disabled:opacity-40 disabled:hover:border-border disabled:hover:bg-white dark:bg-gray-700 dark:text-gray-200"
                                            title="{{ $size['count'] }} {{ __('pieces') }}"
                                    >{{ $size['label'] }}</button>
                                @endforeach
                            </span>
                            <span class="mt-auto self-start">
                                @if($tile['count'] > 5)
                                    <x-ui.badge variant="emerald">{{ $tile['count'] }} {{ __('pcs') }}</x-ui.badge>
                                @elseif($tile['count'] > 0)
                                    <x-ui.badge variant="amber">{{ __('Low') }} · {{ $tile['count'] }}</x-ui.badge>
                                @else
                                    <x-ui.badge variant="red">{{ __('Out of stock') }}</x-ui.badge>
                                @endif
                            </span>
                        </div>
                    @endforeach
                </div>
            @endif

            {{-- Keyboard legend --}}
            <p class="mt-4 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
                <span><kbd class="rounded-md border border-border bg-surface px-1.5 py-0.5 font-semibold">F2</kbd> {{ __('search') }}</span>
                <span><kbd class="rounded-md border border-border bg-surface px-1.5 py-0.5 font-semibold">Enter</kbd> {{ __('adds') }}</span>
                <span><kbd class="rounded-md border border-border bg-surface px-1.5 py-0.5 font-semibold">F4</kbd> {{ __('hold') }}</span>
                <span><kbd class="rounded-md border border-border bg-surface px-1.5 py-0.5 font-semibold">F6</kbd> {{ __('customer') }}</span>
                <span><kbd class="rounded-md border border-border bg-surface px-1.5 py-0.5 font-semibold">F9</kbd> {{ __('collect') }}</span>
                <span><kbd class="rounded-md border border-border bg-surface px-1.5 py-0.5 font-semibold">Esc</kbd> {{ __('close') }}</span>
            </p>
        </section>

        {{-- ═══════════════ RIGHT · one panel: Sale | Customer ═══════════════ --}}
        <aside x-ref="panel" class="scrollbar-thin flex flex-col gap-3 rounded-2xl border border-border bg-surface p-4 shadow-sm lg:sticky lg:top-20 lg:max-h-[calc(100vh-6rem)] lg:overflow-y-auto" aria-label="{{ __('Sale panel') }}">
            <div class="grid grid-cols-2 gap-1.5 rounded-xl bg-gray-100 p-1 dark:bg-gray-800" role="tablist">
                <button type="button" role="tab" :aria-selected="tab === 'sale'" @click="tab = 'sale'" class="rounded-lg py-2 text-sm font-bold transition-colors" :class="tab === 'sale' ? 'bg-surface text-brand-700 shadow-sm dark:bg-gray-900 dark:text-brand-300' : 'text-gray-500 dark:text-gray-400'">🛍️ {{ __('Sale') }}</button>
                <button type="button" role="tab" :aria-selected="tab === 'customer'" @click="tab = 'customer'" class="rounded-lg py-2 text-sm font-bold transition-colors" :class="tab === 'customer' ? 'bg-surface text-brand-700 shadow-sm dark:bg-gray-900 dark:text-brand-300' : 'text-gray-500 dark:text-gray-400'">👤 {{ __('Customer') }}</button>
            </div>

            {{-- ───────── Sale pane ───────── --}}
            <div x-show="tab === 'sale'" class="flex flex-col gap-3">
                <div class="flex items-center gap-2">
                    <h2 class="text-base font-extrabold text-gray-900 dark:text-white">🎀 {{ __('New sale') }}</h2>
                    <span class="rounded-full border border-border bg-gray-50 px-2.5 py-0.5 text-[11px] font-bold text-brand-700 dark:bg-gray-700 dark:text-brand-300">{{ now()->format('d M · H:i') }}</span>
                    @if($itemCount > 0)
                        <button type="button" wire:click="clearCart" wire:confirm="{{ __('Clear the entire cart?') }}" class="ml-auto rounded-md border border-border px-2.5 py-1 text-xs font-semibold text-gray-500 hover:border-red-300 hover:text-red-600 dark:text-gray-400">{{ __('Clear') }}</button>
                    @endif
                </div>

                {{-- Attached customer chip --}}
                @if($attachedCustomerId)
                    <div class="flex items-center gap-2 rounded-xl border border-dashed border-brand-500 bg-brand-50 px-3 py-2 text-sm font-semibold text-brand-800 dark:bg-brand-950/30 dark:text-brand-200">
                        <x-ui.icon name="user-round" class="size-4" />
                        <span class="truncate">{{ $attachedCustomerName }} <span class="font-normal text-brand-700/80 dark:text-brand-300/80">{{ $attachedCustomerPhone }}</span></span>
                        <button type="button" wire:click="detachCustomer" class="ml-auto text-xs font-semibold text-gray-500 hover:text-red-600 dark:text-gray-400">{{ __('detach') }}</button>
                    </div>
                @endif

                {{-- Held sales --}}
                @if(! empty($heldSales))
                    <div class="flex flex-wrap items-center gap-2 text-xs">
                        <span class="font-bold text-gray-500 dark:text-gray-400">⏸ {{ __('On hold') }}</span>
                        @foreach($heldSales as $i => $held)
                            <span class="inline-flex items-center gap-1 rounded-full border border-border bg-gray-50 py-0.5 pr-1 pl-2.5 dark:bg-gray-700">
                                <button type="button" wire:click="resumeHeld({{ $i }})" class="font-semibold text-gray-700 hover:text-brand-700 dark:text-gray-200">{{ $held['at'] }} · {{ count($held['items']) }} {{ __('pcs') }}</button>
                                <button type="button" wire:click="discardHeld({{ $i }})" wire:confirm="{{ __('Discard this held sale?') }}" class="rounded-full p-0.5 text-gray-400 hover:text-red-600" aria-label="{{ __('Discard') }}"><x-ui.icon name="x" class="size-3.5" /></button>
                            </span>
                        @endforeach
                    </div>
                @endif

                {{-- Cart (grouped by product + size) --}}
                @if(empty($cartGroups))
                    <p class="rounded-xl bg-gray-50 px-3 py-6 text-center text-sm text-gray-500 dark:bg-gray-800 dark:text-gray-400">{{ __('Cart is empty — scan a tag or tap a dress and a size.') }}</p>
                @else
                    <ul class="divide-y divide-dashed divide-border">
                        @foreach($cartGroups as $group)
                            @php
                                $first = $group['pieces'][0];
                                $firstId = (int) $first['garment_id'];
                                $lastId = (int) $group['pieces'][count($group['pieces']) - 1]['garment_id'];
                                $groupTotal = array_sum(array_map(fn ($p) => (float) $p['final_price'], $group['pieces']));
                                $atMin = collect($group['pieces'])->contains(fn ($p) => $p['at_or_below_minimum']);
                            @endphp
                            <li class="flex items-start gap-2.5 py-2.5" wire:key="cart-{{ $firstId }}">
                                <span class="mt-0.5 text-lg leading-none">👗</span>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-[13px] font-semibold text-gray-900 dark:text-white">
                                        {{ $group['name'] }}
                                        @if($group['is_clearance'])<span class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold text-amber-800 dark:bg-amber-900 dark:text-amber-200">{{ __('clearance') }}</span>@endif
                                    </p>
                                    <p class="truncate text-[11.5px] text-gray-500 dark:text-gray-400">
                                        @if($group['size']){{ __('size') }} <b class="text-brand-700 dark:text-brand-300">{{ $group['size'] }}</b> · @endif
                                        <span class="tabular-nums">{{ $money($group['standard_price']) }}</span> {{ __('each') }} · {{ $first['barcode'] }}
                                    </p>
                                    <div class="mt-1.5 flex flex-wrap items-center gap-2">
                                        <span class="inline-flex items-center gap-1">
                                            <button type="button" wire:click="addAnother({{ $firstId }})" class="grid size-6 place-items-center rounded-md border border-border bg-gray-50 text-sm font-extrabold text-brand-700 hover:bg-brand-50 dark:bg-gray-700 dark:text-brand-300" aria-label="{{ __('One more of this size') }}">+</button>
                                            <span class="min-w-4 text-center text-[13px] font-bold tabular-nums">{{ count($group['pieces']) }}</span>
                                            <button type="button" wire:click="removeFromCart({{ $lastId }})" class="grid size-6 place-items-center rounded-md border border-border bg-gray-50 text-sm font-extrabold text-brand-700 hover:bg-brand-50 disabled:opacity-40 dark:bg-gray-700 dark:text-brand-300" aria-label="{{ __('One less') }}">−</button>
                                        </span>
                                        <label class="inline-flex items-center gap-1 text-[11px] font-semibold text-gray-500 dark:text-gray-400">
                                            {{ __('Discount') }}
                                            <input type="number" step="0.01" min="0" inputmode="decimal" wire:model="discountInputs.{{ $firstId }}" wire:blur="applyDiscountToGroup({{ $firstId }})" placeholder="0.00"
                                                   class="w-20 rounded-md border border-border px-2 py-1 text-right text-xs tabular-nums focus:border-brand-500 focus:ring-brand-500 dark:bg-gray-700 dark:text-white">
                                        </label>
                                        @error("discount.{$firstId}")
                                            <p class="w-full text-[11px] text-red-600 dark:text-red-400">{{ $message }}</p>
                                        @enderror
                                    </div>
                                </div>
                                <span class="shrink-0 text-[13px] font-extrabold tabular-nums {{ $atMin ? 'text-amber-700 dark:text-amber-300' : 'text-gray-900 dark:text-white' }}">{{ $money($groupTotal) }}</span>
                                <button type="button" wire:click="removeFromCart({{ $lastId }})" wire:loading.attr="disabled" class="shrink-0 rounded p-1 text-xs text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40" aria-label="{{ __('Remove one') }}">✕</button>
                            </li>
                        @endforeach
                    </ul>
                @endif

                {{-- Totals --}}
                <dl class="flex flex-col gap-1 text-[13.5px]">
                    <div class="flex justify-between text-gray-600 dark:text-gray-400"><dt>{{ __('Subtotal') }}</dt><dd class="tabular-nums">{{ $money($subtotal) }}</dd></div>
                    <div class="flex justify-between text-gray-600 dark:text-gray-400"><dt>{{ __('Discount') }}</dt><dd class="tabular-nums">− {{ $money($totalDiscount) }}</dd></div>
                    <div class="flex justify-between border-t border-border pt-2 text-[17px] font-extrabold text-gray-900 dark:text-white"><dt>{{ __('Total') }}</dt><dd class="text-brand-700 tabular-nums dark:text-brand-300">{{ $money($totalAmount) }}</dd></div>
                </dl>

                {{-- Collect → opens the checkout pane right here (F9) --}}
                @if($itemCount > 0)
                    <button type="button" wire:click="proceedToCheckout" wire:loading.attr="disabled" class="flex w-full items-center justify-center gap-2 rounded-xl bg-brand-600 px-4 py-3.5 text-[15px] font-extrabold text-white shadow-lg shadow-brand-600/25 transition-all hover:bg-brand-700 hover:-translate-y-px disabled:opacity-50">
                        <span wire:loading.remove class="inline-flex items-center gap-2">🎀 {{ __('Collect :amount', ['amount' => $money($totalAmount)]) }} <kbd class="rounded-md bg-white/20 px-1.5 py-0.5 text-[11px] font-semibold">F9</kbd></span>
                        <span wire:loading class="inline-flex items-center gap-2">
                            <svg class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" /><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" /></svg>
                            {{ __('Opening…') }}
                        </span>
                    </button>
                    <p class="text-[11.5px] leading-relaxed text-gray-500 dark:text-gray-400">💡 {{ __('The tag code is enough — type the digits and the dress jumps out. Attach a customer in the Customer tab, or tick Walk-in while collecting.') }}</p>
                @endif

                {{-- Checkout pane (hidden until Collect). Same component as the classic screen. --}}
                <livewire:checkout />
            </div>

            {{-- ───────── Customer pane ───────── --}}
            <div x-show="tab === 'customer'" x-cloak class="flex flex-col gap-3">
                <div class="flex gap-2">
                    <input x-ref="phone" wire:model="customerPhone" wire:keydown.enter="lookupPosCustomer" type="tel" inputmode="tel" autocomplete="tel" placeholder="{{ __('Existing customer — phone, e.g. 017XXXXXXXX') }}" class="min-w-0 flex-1 rounded-xl border border-border px-3.5 py-2.5 text-sm shadow-sm focus:border-brand-500 focus:ring-brand-500 dark:bg-gray-700 dark:text-white">
                    <button type="button" wire:click="lookupPosCustomer" wire:loading.attr="disabled" class="shrink-0 rounded-xl bg-brand-600 px-4 py-2.5 text-sm font-extrabold text-white hover:bg-brand-700 disabled:opacity-50">{{ __('Look up') }}</button>
                </div>
                @error('customerPhone') <p class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror

                @if($customerCard === [])
                    <p class="rounded-xl bg-gray-50 px-3 py-4 text-center text-[13px] leading-relaxed text-gray-500 dark:bg-gray-800 dark:text-gray-400">{{ __('Phone of an existing customer — her visits and sizes show up here. A new number is created automatically when the sale completes.') }}</p>
                @elseif(empty($customerCard['found']))
                    <p class="rounded-xl border border-dashed border-border px-3 py-4 text-center text-[13px] text-gray-600 dark:text-gray-300">{{ __('No customer with this number yet — a new record will be created when you collect with this phone.') }}</p>
                @else
                    <div class="flex flex-col gap-2.5 rounded-2xl border border-border p-3.5">
                        <div class="flex items-center gap-2.5">
                            <span class="grid size-10 shrink-0 place-items-center rounded-full bg-gradient-to-br from-brand-300 to-brand-600 text-sm font-extrabold text-white">{{ Str::of($customerCard['name'])->explode(' ')->map(fn ($w) => Str::upper(Str::substr($w, 0, 1)))->take(2)->implode('') }}</span>
                            <span class="min-w-0">
                                <span class="block truncate text-sm font-extrabold text-gray-900 dark:text-white">{{ $customerCard['name'] }}</span>
                                <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $customerCard['phone'] }}</span>
                            </span>
                            @if($customerCard['visits'] !== null)
                                <span class="ml-auto shrink-0 rounded-lg border border-border bg-gray-50 px-2.5 py-1 text-center dark:bg-gray-700">
                                    <span class="block text-[10px] font-bold uppercase tracking-wide text-gray-500">{{ __('visits') }}</span>
                                    <span class="block text-sm font-extrabold text-gray-900 dark:text-white">{{ $customerCard['visits'] }}</span>
                                </span>
                            @endif
                        </div>
                        @if($customerCard['can_view'])
                            <div class="grid grid-cols-2 gap-2">
                                <div class="rounded-lg bg-gray-50 px-2.5 py-2 text-center dark:bg-gray-700"><b class="block text-sm text-gray-900 dark:text-white">{{ $money($customerCard['lifetime']) }}</b><span class="text-[10.5px] font-semibold text-gray-500">{{ __('lifetime') }}</span></div>
                                <div class="rounded-lg bg-gray-50 px-2.5 py-2 text-center dark:bg-gray-700"><b class="block text-sm text-gray-900 dark:text-white">{{ $customerCard['favourite_size'] ?: '—' }}</b><span class="text-[10.5px] font-semibold text-gray-500">{{ __('fav. size') }}</span></div>
                            </div>
                            @if($customerCard['last_visit'])
                                <p class="text-[11.5px] text-gray-500 dark:text-gray-400">{{ __('Last visit') }} · {{ $customerCard['last_visit'] }}</p>
                            @endif
                        @endif
                        <div class="grid grid-cols-2 gap-2">
                            @if($attachedCustomerId === (int) $customerCard['id'])
                                <button type="button" wire:click="detachCustomer" class="rounded-lg border border-border px-3 py-2.5 text-xs font-extrabold text-gray-700 hover:bg-gray-50 dark:text-gray-200">{{ __('Detach ✕') }}</button>
                                <span class="grid place-items-center rounded-lg bg-emerald-50 text-xs font-extrabold text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300">✓ {{ __('Attached to this sale') }}</span>
                            @else
                                <button type="button" wire:click="attachCustomer" class="col-span-2 rounded-lg bg-brand-600 px-3 py-2.5 text-xs font-extrabold text-white hover:bg-brand-700">👤 {{ __('Attach to sale') }}</button>
                            @endif
                        </div>
                    </div>
                @endif

                <p class="text-[11.5px] leading-relaxed text-gray-500 dark:text-gray-400">{{ __('Tip: the Customer tab does not block the sale — collect as Walk-in when a customer has no record.') }}</p>
            </div>
        </aside>
    </div>

    {{-- Mobile bar: count + total, jumps to the panel --}}
    <div class="fixed inset-x-0 bottom-0 z-40 flex items-center justify-between gap-3 border-t border-border bg-surface px-4 py-2.5 shadow-[0_-6px_20px_rgba(0,0,0,0.10)] lg:hidden dark:bg-gray-800">
        <span class="text-[13px] font-bold text-gray-900 dark:text-white">{{ $itemCount }} {{ $itemCount === 1 ? __('item') : __('items') }} · <span class="text-brand-700 dark:text-brand-300">{{ $money($totalAmount) }}</span><small class="block text-[11px] font-semibold text-gray-500">{{ __('Tap to collect') }}</small></span>
        <button type="button" @click="goPanel()" class="rounded-lg bg-brand-600 px-4 py-2 text-[13px] font-extrabold text-white">{{ __('View sale') }} →</button>
    </div>
</div>
