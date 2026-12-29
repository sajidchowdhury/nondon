@php
    // Money display for the boutique screen: glyph from config + plain 2-decimal
    // amounts (no thousands separator — tests and receipts compare "1000.00").
    $money = fn ($v) => config('app.currency_symbol').number_format((float) $v, 2, '.', '');
    $emoji = fn (string $category) => str_contains(strtolower($category), 'bridal') ? '👰'
        : (in_array(strtolower($category), ['new', 'party', 'eid'], true) ? '✨' : '👗');
@endphp
{{--
    Boutique POS (docs/30) — layout modelled on the owner's mockup, now wearing
    the PREMIUM SKIN (docs/30 §7): the rose boutique palette lives in
    resources/css/pos.css, namespaced under .npos and pushed ONLY on this page,
    so the rest of the ERP keeps the emerald kit byte-for-byte. Search row →
    dress wall (product tiles with size chips; one tap = one piece) → ONE sticky
    Sale/Customer panel that also collects the payment through the Checkout
    component. Tabs, category chips and the dropdown highlight are Alpine-only
    (no round-trip); every add/remove/hold is the same Livewire action as the
    classic screen. F2 search · F4 hold · F6 customer · F9 collect.

    Skin pass rules (the docs/29 lesson): every wire: / x- directive, every
    translated string the suite asserts on, every wire:key and aria-label is
    byte-identical to the previous boutique markup — ONLY classes changed.
--}}
@push('styles')
    @vite(['resources/css/pos.css'])
@endpush
<div
    x-data="{
        tab: 'sale',
        cat: 'all',
        ddOpen: false,
        hl: 0,
        hits: [],
        exact: null,
        forQuery: null,
        searching: false,
        controller: null,
        timer: null,
        money(v) { return {{ Js::from(config('app.currency_symbol')) }} + Number(v).toFixed(2); },
        cancel() {
            clearTimeout(this.timer);
            if (this.controller) this.controller.abort();
            this.hits = []; this.exact = null; this.ddOpen = false; this.forQuery = null;
        },
        async search(q) {
            q = (q || '').trim();
            clearTimeout(this.timer);
            if (this.controller) this.controller.abort();
            if (! q) { this.cancel(); return; }
            this.controller = new AbortController();
            this.timer = setTimeout(async () => {
                this.searching = true;
                try {
                    const res = await fetch('{{ route('pos.search') }}?q=' + encodeURIComponent(q), {
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                        signal: this.controller.signal,
                    });
                    const data = await res.json();
                    this.hits = data.results ?? [];
                    this.exact = data.exact ?? null;
                    this.forQuery = q;
                    this.hl = 0;
                    this.ddOpen = this.hits.length > 0 || !! this.exact;
                } catch (e) {
                    if (e.name !== 'AbortError') { this.hits = []; this.exact = null; this.ddOpen = false; this.forQuery = null; }
                } finally {
                    this.searching = false;
                }
            }, 200);
        },
        async pick(i) {
            const hit = this.hits[i];
            if (! hit) return;
            this.ddOpen = false;
            await this.$wire.addByProductAndSize(hit.product_id, hit.size_id);
            if (this.$refs.scan) this.search(this.$refs.scan.value);
        },
        // The typed text as a tag/serial/first hit — the server path. The dropdown
        // never answers for it afterwards: a scanner's Enter arrives before the
        // 200 ms debounce even fires, and the box must be empty for the next scan.
        async submitTag(value) {
            this.cancel();
            await this.$wire.lookupSubmit(value);
            if (! this.$wire.scanInput && this.$refs.scan) this.$refs.scan.value = '';
        },
        async enter() {
            const value = this.$refs.scan ? this.$refs.scan.value : '';
            const fresh = this.forQuery === value.trim();
            if (fresh && this.exact) { await this.submitTag(value); return; }
            if (fresh && this.hits.length > 0) { await this.pick(this.hl); return; }
            await this.submitTag(value);
        },
        goPanel() { this.tab = 'sale'; this.$nextTick(() => this.$refs.panel && this.$refs.panel.scrollIntoView({ behavior: 'smooth', block: 'start' })); }
    }"
    @keydown.f2.prevent="$refs.scan && $refs.scan.focus()"
    @keydown.f4.prevent="$wire.holdSale()"
    @keydown.f6.prevent="tab = 'customer'; $nextTick(() => $refs.phone && $refs.phone.focus())"
    @keydown.f9.prevent="if ($wire.cartItems.length) $wire.proceedToCheckout()"
    @keydown.escape.window="ddOpen = false"
    @click="ddOpen = false"
    @click.outside="ddOpen = false"
    class="npos relative"
>
    {{-- ───────────── Header: the title only (the branch/today line and the
         Retail/Wholesale toggle were removed at the owner's request, 2026-12-29;
         saleType stays 'retail' — one selling price, ADR-014) ───────────── --}}
    <div class="npos-head">
        <div>
            <h1 class="npos-title">{{ __('Point of Sale') }}</h1>
        </div>
    </div>

    {{-- ───────────── Search row: tag code in, dress out ───────────── --}}
    <div class="npos-searchrow">
        <div class="npos-searchwrap" @click.stop>
            <div class="npos-search">
                <x-ui.icon name="scan-barcode" />
                <input
                    x-ref="scan"
                    type="text"
                    inputmode="text"
                    autocomplete="off"
                    autofocus
                    @input="search($el.value)"
                    @focus="if (hits.length) ddOpen = true"
                    @keydown.enter.prevent="enter()"
                    @keydown.arrow-down.prevent="if (hits.length) { ddOpen = true; hl = Math.min(hl + 1, hits.length - 1) }"
                    @keydown.arrow-up.prevent="hl = Math.max(hl - 1, 0)"
                    placeholder="{{ __('Scan the tag, or type the dress name / code — NND-25-00001, 25-00001, Rose Bloom') }}"
                >
                <span x-show="searching" x-cloak class="npos-spin">
                    <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" /><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" /></svg>
                </span>
                <kbd class="npos-kbd hidden sm:inline-block">F2</kbd>
            </div>

            {{-- Matches at this branch — ONE row per dress × size with the piece count
                 (the owner's complaint: a size with 10 pieces showed 10 identical lines);
                 a full tag code/serial shows that exact piece first. Alpine-rendered from
                 the /pos/search feed: a search never re-renders the dress wall. --}}
            <div x-show="ddOpen && (hits.length > 0 || exact)" x-cloak class="npos-dd" role="listbox">
                <p class="npos-ddhead">{{ __('Matches at your branch') }}</p>
                <template x-if="exact">
                    <button type="button" role="option" @click="enter()" @mouseenter="hl = 0" class="npos-ddrow npos-ddrow-hl">
                        <span class="min-w-0 flex-1">
                            <span class="npos-ddname">
                                <span x-text="exact.product_name"></span>
                                <span x-show="exact.size_label" class="ml-1 rounded border px-1.5 py-0.5 text-[11px] font-medium" style="border-color: var(--nline); color: var(--nmut);" x-text="exact.size_label"></span>
                            </span>
                            <span class="npos-ddcode" x-text="'↵ ' + exact.barcode + ' · ' + exact.serial"></span>
                        </span>
                        <span class="npos-ddadd">{{ __('Add this tag') }}</span>
                    </button>
                </template>
                <template x-for="(hit, i) in hits" :key="hit.key">
                    <button type="button" role="option" @click="pick(i)" @mouseenter="hl = i"
                            class="npos-ddrow" :class="hl === i ? 'npos-ddrow-hl' : ''">
                        <span class="min-w-0 flex-1">
                            <span class="npos-ddname">
                                <span x-text="hit.product_name"></span>
                                <span x-show="hit.size_label" class="ml-1 rounded border px-1.5 py-0.5 text-[11px] font-medium" style="border-color: var(--nline); color: var(--nmut);" x-text="hit.size_label"></span>
                                <span class="npos-ddstock ml-2" x-text="hit.available + (hit.available === 1 ? ' pc' : ' pcs')"></span>
                            </span>
                            <span class="npos-ddcode" x-text="hit.product_code"></span>
                        </span>
                        <span class="npos-ddprice" x-text="money(hit.price)"></span>
                        <span class="npos-ddadd">{{ __('Add one') }}</span>
                    </button>
                </template>
                <p class="npos-ddfoot">{{ __('↑ ↓ choose · Enter adds the highlighted (a full tag code adds that tag) · Esc closes') }}</p>
            </div>
        </div>

        <button type="button" wire:click="holdSale" wire:loading.attr="disabled" class="npos-ghostbtn shrink-0">
            <span class="text-base leading-none">⏸</span>
            <span class="hidden sm:inline">{{ __('Hold') }}</span>
            <kbd class="npos-kbd">F4</kbd>
        </button>
    </div>

    {{-- Errors (inline, persistent) --}}
    @if($scanError)
        <div class="npos-alert" role="alert">
            <x-ui.icon name="circle-alert" />
            <span>{{ $scanError }}</span>
        </div>
    @endif

    <div class="npos-main">
        {{-- ═══════════════ LEFT · the dress wall ═══════════════ --}}
        <section class="min-w-0" aria-label="{{ __('Dress wall') }}">
            {{-- Category chips (client-side filter) --}}
            <div class="npos-chips -mx-1 px-1">
                <button type="button" @click="cat = 'all'" class="npos-chip"
                        :class="cat === 'all' ? 'npos-chip-active' : ''">
                    {{ __('All dresses') }}
                </button>
                @foreach($categories as $category)
                    <button type="button" @click="cat = {{ Js::from($category) }}" class="npos-chip"
                            :class="cat === {{ Js::from($category) }} ? 'npos-chip-active' : ''">
                        {{ $emoji($category) }} {{ $category }}
                    </button>
                @endforeach
            </div>

            {{-- Fast movers today --}}
            @if(! empty($fastMovers))
                <div class="npos-fastmove -mx-1 px-1">
                    <span class="npos-fmlbl">⚡ {{ __('Fast movers today') }}</span>
                    @foreach($fastMovers as $fm)
                        @php $fmSize = collect($tiles)->firstWhere('id', $fm['id']); $fmSizeId = $fmSize ? collect($fmSize['sizes'])->first(fn ($s) => $s['count'] > 0) : null; @endphp
                        <button type="button"
                                @if($fmSizeId) wire:click="addByProductAndSize({{ $fm['id'] }}, {{ $fmSizeId['id'] }})" @endif
                                @disabled(! $fmSizeId)
                                class="npos-fm">
                            {{ $emoji('') }} {{ $fm['name'] }}
                            @if($fm['price']) <b>{{ $money($fm['price']) }}</b> @endif
                            <span style="color: var(--nmut);">· {{ $fm['sold'] }} {{ __('sold') }}</span>
                        </button>
                    @endforeach
                </div>
            @endif

            {{-- Tiles --}}
            @if(empty($tiles))
                <div class="npos-wallempty">
                    <p class="npos-em">👗</p>
                    <b>{{ __('No sellable pieces at this branch yet') }}</b>
                    <span>{{ __('Receive stock from a purchase first — the wall fills itself.') }}</span>
                </div>
            @else
                <div class="npos-wall">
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
                            class="npos-tile {{ $tile['gradient'] }} {{ $out ? 'npos-tile-out' : '' }}"
                            aria-label="{{ $tile['name'] }} · {{ $money($tile['price']) }}"
                        >
                            <span class="npos-em">{{ $emoji($tile['category']) }}</span>
                            <span class="npos-tname">{{ $tile['name'] }}</span>
                            <span class="npos-tcode">{{ $tile['code'] }}</span>
                            <span class="npos-tprice">
                                @if($tile['price_from']) {{ __('from') }} @endif
                                {{ $tile['price'] !== null ? $money($tile['price']) : __('no price') }}
                            </span>
                            <span class="npos-sizes">
                                @foreach($tile['sizes'] as $size)
                                    <button type="button"
                                            @click.stop="{{ $size['count'] > 0 ? '$wire.addByProductAndSize('.$tile['id'].', '.$size['id'].')' : '' }}"
                                            @disabled($size['count'] <= 0)
                                            class="npos-size"
                                            title="{{ $size['count'] }} {{ __('pieces') }}"
                                    >{{ $size['label'] }}</button>
                                @endforeach
                            </span>
                            <span class="mt-auto self-start">
                                @if($tile['count'] > 5)
                                    <span class="npos-badge npos-badge-ok">{{ $tile['count'] }} {{ __('pcs') }}</span>
                                @elseif($tile['count'] > 0)
                                    <span class="npos-badge npos-badge-low">{{ __('Low') }} · {{ $tile['count'] }}</span>
                                @else
                                    <span class="npos-badge npos-badge-out">{{ __('Out of stock') }}</span>
                                @endif
                            </span>
                        </div>
                    @endforeach
                </div>
            @endif

            {{-- Keyboard legend --}}
            <p class="npos-legend">
                <span><kbd class="npos-kbd">F2</kbd> {{ __('search') }}</span>
                <span><kbd class="npos-kbd">Enter</kbd> {{ __('adds') }}</span>
                <span><kbd class="npos-kbd">F4</kbd> {{ __('hold') }}</span>
                <span><kbd class="npos-kbd">F6</kbd> {{ __('customer') }}</span>
                <span><kbd class="npos-kbd">F9</kbd> {{ __('collect') }}</span>
                <span><kbd class="npos-kbd">Esc</kbd> {{ __('close') }}</span>
            </p>
        </section>

        {{-- ═══════════════ RIGHT · one panel: Sale | Customer ═══════════════ --}}
        <aside x-ref="panel" class="npos-panel" aria-label="{{ __('Sale panel') }}">
            <div class="npos-tabs" role="tablist">
                <button type="button" role="tab" :aria-selected="tab === 'sale'" @click="tab = 'sale'" class="npos-tab" :class="tab === 'sale' ? 'npos-tab-active' : ''">🛍️ {{ __('Sale') }}</button>
                <button type="button" role="tab" :aria-selected="tab === 'customer'" @click="tab = 'customer'" class="npos-tab" :class="tab === 'customer' ? 'npos-tab-active' : ''">👤 {{ __('Customer') }}</button>
            </div>

            {{-- ───────── Sale pane ───────── --}}
            <div x-show="tab === 'sale'" class="flex flex-col gap-3">
                <div class="npos-invhead">
                    <h2>🎀 {{ __('New sale') }}</h2>
                    <span class="npos-invno">{{ now()->format('d M · H:i') }}</span>
                    @if($itemCount > 0)
                        <button type="button" wire:click="clearCart" wire:confirm="{{ __('Clear the entire cart?') }}" class="npos-clear">{{ __('Clear') }}</button>
                    @endif
                </div>

                {{-- Attached customer chip --}}
                @if($attachedCustomerId)
                    <div class="npos-attach">
                        <x-ui.icon name="user-round" />
                        <span class="truncate">{{ $attachedCustomerName }} <span class="font-normal" style="color: var(--nmut);">{{ $attachedCustomerPhone }}</span></span>
                        <button type="button" wire:click="detachCustomer">{{ __('detach') }}</button>
                    </div>
                @endif

                {{-- Held sales --}}
                @if(! empty($heldSales))
                    <div class="npos-heldrow">
                        <span class="npos-heldlbl">⏸ {{ __('On hold') }}</span>
                        @foreach($heldSales as $i => $held)
                            <span class="npos-heldchip">
                                <button type="button" wire:click="resumeHeld({{ $i }})">{{ $held['at'] }} · {{ count($held['items']) }} {{ __('pcs') }}</button>
                                <button type="button" wire:click="discardHeld({{ $i }})" wire:confirm="{{ __('Discard this held sale?') }}" class="npos-heldx" aria-label="{{ __('Discard') }}"><x-ui.icon name="x" /></button>
                            </span>
                        @endforeach
                    </div>
                @endif

                {{-- Cart (grouped by product + size) --}}
                @if(empty($cartGroups))
                    <p class="npos-emptcart">{{ __('Cart is empty — scan a tag or tap a dress and a size.') }}</p>
                @else
                    <ul class="npos-cartlist">
                        @foreach($cartGroups as $group)
                            @php
                                $first = $group['pieces'][0];
                                $firstId = (int) $first['garment_id'];
                                $lastId = (int) $group['pieces'][count($group['pieces']) - 1]['garment_id'];
                                $groupTotal = array_sum(array_map(fn ($p) => (float) $p['final_price'], $group['pieces']));
                                $atMin = collect($group['pieces'])->contains(fn ($p) => $p['at_or_below_minimum']);
                            @endphp
                            <li class="npos-crow" wire:key="cart-{{ $firstId }}">
                                <span class="npos-cem">👗</span>
                                <div class="npos-cmeta">
                                    <p class="npos-cname">
                                        {{ $group['name'] }}
                                        @if($group['is_clearance'])<span class="npos-cclear">{{ __('clearance') }}</span>@endif
                                    </p>
                                    <p class="npos-csub">
                                        @if($group['size']){{ __('size') }} <b>{{ $group['size'] }}</b> · @endif
                                        <span style="font-variant-numeric: tabular-nums;">{{ $money($group['standard_price']) }}</span> {{ __('each') }} · {{ $first['barcode'] }}
                                    </p>
                                    <div class="npos-cctrl">
                                        <span class="npos-stepper">
                                            <button type="button" wire:click="addAnother({{ $firstId }})" class="npos-step" aria-label="{{ __('One more of this size') }}">+</button>
                                            <span class="npos-qty">{{ count($group['pieces']) }}</span>
                                            <button type="button" wire:click="removeFromCart({{ $lastId }})" class="npos-step" aria-label="{{ __('One less') }}">−</button>
                                        </span>
                                        <label class="npos-disclbl">
                                            {{ __('Discount') }}
                                            <input type="number" step="0.01" min="0" inputmode="decimal" wire:model="discountInputs.{{ $firstId }}" wire:blur="applyDiscountToGroup({{ $firstId }})" placeholder="0.00"
                                                   class="npos-disc">
                                        </label>
                                        @error("discount.{$firstId}")
                                            <p class="npos-diserr">{{ $message }}</p>
                                        @enderror
                                    </div>
                                </div>
                                <span class="npos-cline {{ $atMin ? 'npos-cline-low' : '' }}">{{ $money($groupTotal) }}</span>
                                <button type="button" wire:click="removeFromCart({{ $lastId }})" wire:loading.attr="disabled" class="npos-del" aria-label="{{ __('Remove one') }}">✕</button>
                            </li>
                        @endforeach
                    </ul>
                @endif

                {{-- Totals --}}
                <dl class="npos-totals">
                    <div class="npos-trow"><dt>{{ __('Subtotal') }}</dt><dd style="font-variant-numeric: tabular-nums;">{{ $money($subtotal) }}</dd></div>
                    <div class="npos-trow"><dt>{{ __('Discount') }}</dt><dd style="font-variant-numeric: tabular-nums;">− {{ $money($totalDiscount) }}</dd></div>
                    <div class="npos-trow npos-tgrand"><dt>{{ __('Total') }}</dt><dd style="font-variant-numeric: tabular-nums;">{{ $money($totalAmount) }}</dd></div>
                </dl>

                {{-- Collect → opens the checkout pane right here (F9) --}}
                @if($itemCount > 0)
                    <button type="button" wire:click="proceedToCheckout" wire:loading.attr="disabled" class="npos-collect">
                        <span wire:loading.remove class="inline-flex items-center gap-2">🎀 {{ __('Collect :amount', ['amount' => $money($totalAmount)]) }} <kbd class="npos-kbd" style="background: rgba(255,255,255,.2); border-color: rgba(255,255,255,.35); color: #fff;">F9</kbd></span>
                        <span wire:loading class="inline-flex items-center gap-2">
                            <svg class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" /><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" /></svg>
                            {{ __('Opening…') }}
                        </span>
                    </button>
                    <p class="npos-hint">💡 {{ __('The tag code is enough — type the digits and the dress jumps out. Attach a customer in the Customer tab, or tick Walk-in while collecting.') }}</p>
                @endif

                {{-- Checkout pane (hidden until Collect). Same component as the classic screen. --}}
                <livewire:checkout />
            </div>

            {{-- ───────── Customer pane ───────── --}}
            <div x-show="tab === 'customer'" x-cloak class="flex flex-col gap-3">
                <div class="flex gap-2">
                    <input x-ref="phone" wire:model="customerPhone" wire:keydown.enter="lookupPosCustomer" type="tel" inputmode="tel" autocomplete="tel" placeholder="{{ __('Existing customer — phone, e.g. 017XXXXXXXX') }}" class="npos-input">
                    <button type="button" wire:click="lookupPosCustomer" wire:loading.attr="disabled" class="npos-btn npos-btn-sm shrink-0">{{ __('Look up') }}</button>
                </div>
                @error('customerPhone') <p class="npos-cerr">{{ $message }}</p> @enderror

                @if($customerCard === [])
                    <p class="npos-state">{{ __('Phone of an existing customer — her visits and sizes show up here. A new number is created automatically when the sale completes.') }}</p>
                @elseif(empty($customerCard['found']))
                    <p class="npos-state" style="border: 1px dashed var(--nline);">{{ __('No customer with this number yet — a new record will be created when you collect with this phone.') }}</p>
                @else
                    <div class="npos-ccard">
                        <div class="npos-cc-top">
                            <span class="npos-av">{{ Str::of($customerCard['name'])->explode(' ')->map(fn ($w) => Str::upper(Str::substr($w, 0, 1)))->take(2)->implode('') }}</span>
                            <span class="min-w-0">
                                <span class="npos-cc-name truncate">{{ $customerCard['name'] }}</span>
                                <span class="npos-cc-phone">{{ $customerCard['phone'] }}</span>
                            </span>
                            @if($customerCard['visits'] !== null)
                                <span class="npos-cc-visits">
                                    <small>{{ __('visits') }}</small>
                                    <b>{{ $customerCard['visits'] }}</b>
                                </span>
                            @endif
                        </div>
                        @if($customerCard['can_view'])
                            <div class="npos-cc-stats">
                                <span class="npos-cc-stat"><b>{{ $money($customerCard['lifetime']) }}</b><span>{{ __('lifetime') }}</span></span>
                                <span class="npos-cc-stat"><b>{{ $customerCard['favourite_size'] ?: '—' }}</b><span>{{ __('fav. size') }}</span></span>
                            </div>
                            @if($customerCard['last_visit'])
                                <p class="npos-cc-last">{{ __('Last visit') }} · {{ $customerCard['last_visit'] }}</p>
                            @endif
                        @endif
                        <div class="npos-cc-actions">
                            @if($attachedCustomerId === (int) $customerCard['id'])
                                <button type="button" wire:click="detachCustomer" class="npos-ghostbtn" style="padding: 11px; font-size: 12.5px; justify-content: center;">{{ __('Detach ✕') }}</button>
                                <span class="npos-attached-ok">✓ {{ __('Attached to this sale') }}</span>
                            @else
                                <button type="button" wire:click="attachCustomer" class="npos-btn col-span-2">👤 {{ __('Attach to sale') }}</button>
                            @endif
                        </div>
                    </div>
                @endif

                <p class="npos-hint">{{ __('Tip: the Customer tab does not block the sale — collect as Walk-in when a customer has no record.') }}</p>
            </div>
        </aside>
    </div>

    {{-- Mobile bar: count + total, jumps to the panel --}}
    <div class="npos-mob">
        <span class="npos-mob-info">{{ $itemCount }} {{ $itemCount === 1 ? __('item') : __('items') }} · <span style="color: var(--npd);">{{ $money($totalAmount) }}</span><small>{{ __('Tap to collect') }}</small></span>
        <button type="button" @click="goPanel()" class="npos-mob-btn">{{ __('View sale') }} →</button>
    </div>
</div>
