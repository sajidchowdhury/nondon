<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('New Transfer') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            {{ __('Search a product, enter the quantity per size, create the transfer and print the challan. The goods are on the way the moment you confirm — the receiving branch signs off on receipt.') }}
        </p>
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-emerald-50 dark:bg-emerald-950/50 p-4 flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-emerald-800 dark:text-emerald-300">{{ session('success') }}</p>
        @if($challanUrl)
            <a href="{{ $challanUrl }}" target="_blank" rel="noopener" class="text-sm font-medium text-brand-700 dark:text-brand-300 hover:underline">{{ __('Open the challan again') }} ↗</a>
        @endif
    </div>
    @endif

    @if($errors->has('garments') || $errors->has('branches') || $errors->has('request'))
    <div class="mb-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4">
        <ul class="list-disc list-inside text-sm text-red-800 dark:text-red-300">
            @foreach($errors->all() as $message)
            <li>{{ $message }}</li>
            @endforeach
        </ul>
    </div>
    @endif

    <form x-data="transferPicker()" @transfer-context-changed.window="term = ''; results = []; open = false; picked = []"
          @open-challan.window="window.open($event.detail.url, '_blank', 'noopener')" @submit.prevent="submit()" class="space-y-6">
        {{-- Branches --}}
        <x-ui.card>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <x-ui.field label="{{ __('Source branch') }} *" name="fromBranchId">
                    <x-ui.select wire:model.live="fromBranchId">
                        <option value="0">{{ __('Select...') }}</option>
                        @foreach($branches as $branch)
                        <option value="{{ $branch->id }}">{{ $branch->code }} — {{ $branch->name }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="{{ __('Destination branch') }} *" name="toBranchId">
                    <x-ui.select wire:model.live="toBranchId">
                        <option value="0">{{ __('Select...') }}</option>
                        @foreach($branches as $branch)
                        <option value="{{ $branch->id }}">{{ $branch->code }} — {{ $branch->name }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
            </div>
        </x-ui.card>

        {{-- Product search + size-wise quantity board --}}
        <x-ui.card>
            <div class="flex items-center justify-between mb-3">
                <h2 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('Products to transfer') }}</h2>
                <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('Stock shown is live for the source branch — a transfer can never exceed it.') }}</span>
            </div>

            <script>
                // The size-board transfer picker (owner request, 2026-12-28):
                // search a product → the board shows its sizes with live
                // stock → type the qty per size → create. The feed is
                // /transfers/product-search (products the SOURCE branch can
                // actually send), queried straight from Alpine with a 200ms
                // debounce, so a 1000-product catalog stays instant and the
                // qty typing never round-trips. Only the final submit touches
                // Livewire — and the service re-validates every qty against
                // live stock under lock, so an over-stock line is refused
                // even if the board went stale.
                window.transferPicker = () => ({
                    term: '',
                    results: [],
                    open: false,
                    loading: false,
                    highlight: 0,
                    picked: [],
                    submitting: false,
                    controller: null,
                    branchId() {
                        return parseInt(this.$wire.fromBranchId) || 0;
                    },
                    async search() {
                        const q = this.term.trim();
                        const branch = this.branchId();
                        if (this.controller) this.controller.abort();
                        if (q === '' || branch === 0) {
                            this.results = [];
                            this.open = false;
                            this.loading = false;
                            return;
                        }
                        this.loading = true;
                        this.controller = new AbortController();
                        try {
                            const res = await fetch('{{ route('transfers.product-search') }}?from_branch_id=' + branch + '&q=' + encodeURIComponent(q), {
                                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                                signal: this.controller.signal,
                            });
                            const data = await res.json();
                            this.results = (data.results ?? []).map(p => ({
                                ...p,
                                sizes: p.sizes.map(s => ({ ...s, qty: 0 })),
                            }));
                            this.highlight = 0;
                            this.open = true;
                        } catch (e) {
                            if (e.name !== 'AbortError') this.open = false;
                        } finally {
                            this.loading = false;
                        }
                    },
                    addProduct(index) {
                        const product = this.results[index];
                        if (! product) return;
                        if (this.picked.some(p => p.id === product.id)) {
                            this.open = false;
                            return;
                        }
                        this.picked.push(product);
                        this.open = false;
                        this.term = '';
                        this.results = [];
                        this.$nextTick(() => {
                            const first = document.querySelector('[data-qty-focus^="' + product.id + '-"]');
                            if (first && ! first.disabled) first.focus();
                        });
                    },
                    removeProduct(id) {
                        this.picked = this.picked.filter(p => p.id !== id);
                    },
                    fillAll(product) {
                        product.sizes.forEach(s => { s.qty = s.stock > 0 ? s.stock : 0; });
                    },
                    productTotal(product) {
                        return product.sizes.reduce((t, s) => t + (parseInt(s.qty) || 0), 0);
                    },
                    totalPieces() {
                        return this.picked.reduce((t, p) => t + this.productTotal(p), 0);
                    },
                    lines() {
                        const out = [];
                        this.picked.forEach(p => {
                            p.sizes.forEach(s => {
                                const q = parseInt(s.qty) || 0;
                                if (q > 0) out.push({ product_id: p.id, product_size_id: s.id, qty: q });
                            });
                        });
                        return out;
                    },
                    async submit() {
                        if (this.submitting) return;
                        this.submitting = true;
                        try {
                            await this.$wire.submitLines(this.lines());
                        } finally {
                            this.submitting = false;
                        }
                    },
                });
            </script>

            {{-- Search box --}}
            <div class="relative">
                <div class="relative">
                    <input type="text" x-ref="transferSearch" x-model="term"
                           @input.debounce.200ms="search()"
                           @focus="if (term.trim() !== '' && results.length > 0) open = true"
                           @click.outside="open = false"
                           @keydown.arrow-down.prevent="if (open && results.length) highlight = (highlight + 1) % results.length"
                           @keydown.arrow-up.prevent="if (open && results.length) highlight = (highlight - 1 + results.length) % results.length"
                           @keydown.enter.prevent="addProduct(highlight)"
                           @keydown.escape="open = false"
                           autocomplete="off"
                           placeholder="{{ __('Search product by name or code...') }}"
                           class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm bg-white dark:bg-gray-700 dark:text-white focus:ring-brand-500 focus:border-brand-500">
                    <div class="absolute inset-y-0 right-2 flex items-center pointer-events-none">
                        <svg x-show="loading" class="animate-spin h-4 w-4 text-gray-400" viewBox="0 0 24 24" fill="none"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path></svg>
                    </div>
                </div>
                <p x-show="branchId() === 0" class="mt-1 text-xs text-amber-600 dark:text-amber-400">{{ __('Select the source branch first — the search shows only what that branch has in stock.') }}</p>

                {{-- Results dropdown — product cards with size-wise stock --}}
                <div x-show="open" x-cloak class="absolute z-30 mt-1 w-full max-h-96 overflow-y-auto rounded-md border border-gray-200 dark:border-gray-600 bg-white dark:bg-gray-800 shadow-lg divide-y divide-gray-100 dark:divide-gray-700">
                    <template x-for="(product, index) in results" :key="product.id">
                        <button type="button" @click="addProduct(index)" @mouseenter="highlight = index"
                                class="w-full text-left px-3 py-2.5"
                                :class="index === highlight ? 'bg-brand-50 dark:bg-brand-950/50' : ''">
                            <div class="flex items-center justify-between">
                                <div class="text-sm">
                                    <span class="font-medium text-gray-900 dark:text-white" x-text="product.code"></span>
                                    <span class="text-gray-900 dark:text-white" x-text="' — ' + product.name"></span>
                                </div>
                                <div class="flex items-center gap-2">
                                    <span class="text-xs text-gray-500 dark:text-gray-400">
                                        <span x-text="product.total_stock"></span> {{ __('in stock') }}
                                    </span>
                                    <span class="text-xs font-medium px-2 py-0.5 rounded-full"
                                          :class="picked.some(p => p.id === product.id) ? 'bg-gray-200 text-gray-500 dark:bg-gray-700 dark:text-gray-400' : 'bg-brand-600 text-white'"
                                          x-text="picked.some(p => p.id === product.id) ? '{{ __('added') }}' : '+ {{ __('Add') }}'">
                                    </span>
                                </div>
                            </div>
                            <div class="mt-1 flex flex-wrap gap-1.5">
                                <template x-for="size in product.sizes" :key="(size.id ?? 0) + '-' + size.stock">
                                    <span class="text-xs px-1.5 py-0.5 rounded bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300"
                                          x-text="(size.label ? size.label : '{{ __('No size') }}') + ': ' + size.stock"></span>
                                </template>
                            </div>
                        </button>
                    </template>
                    <template x-if="! loading && results.length === 0">
                        <div class="px-3 py-3 text-xs text-gray-500 dark:text-gray-400">{{ __('No products with stock match — check the spelling or the code.') }}</div>
                    </template>
                </div>
            </div>

            {{-- Size board per picked product --}}
            <div x-show="picked.length > 0" class="mt-5 space-y-4" x-cloak>
                <template x-for="product in picked" :key="product.id">
                    <div class="rounded-lg border border-gray-200 dark:border-gray-700 overflow-hidden">
                        <div class="flex items-center justify-between px-3 py-2 bg-gray-50 dark:bg-gray-900">
                            <div class="text-sm font-medium text-gray-900 dark:text-white">
                                <span x-text="product.code"></span>
                                <span x-text="' — ' + product.name"></span>
                                <span class="ml-2 text-xs font-normal text-gray-500 dark:text-gray-400" x-text="'{{ __('Stock') }}: ' + product.total_stock"></span>
                            </div>
                            <div class="flex items-center gap-3">
                                <button type="button" @click="fillAll(product)" class="text-xs text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('Fill all stock') }}</button>
                                <span class="text-xs font-medium text-brand-700 dark:text-brand-300" x-show="productTotal(product) > 0" x-text="'→ ' + productTotal(product)"></span>
                                <button type="button" @click="removeProduct(product.id)" class="text-red-500 hover:text-red-700 text-sm" aria-label="{{ __('Remove product') }}">&times;</button>
                            </div>
                        </div>
                        <div class="divide-y divide-gray-100 dark:divide-gray-700">
                            <template x-for="size in product.sizes" :key="size.id ?? 'ns'">
                                <div class="flex items-center gap-3 px-3 py-2" :class="size.stock === 0 ? 'opacity-50' : ''">
                                    <span class="inline-flex items-center rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700 ring-1 ring-emerald-600/20 dark:bg-emerald-950/50 dark:text-emerald-300 w-20 justify-center" x-text="size.label ? size.label : '{{ __('No size') }}'"></span>
                                    <span class="text-xs text-gray-500 dark:text-gray-400 w-28">
                                        {{ __('Stock') }}: <span class="font-medium text-gray-700 dark:text-gray-300" x-text="size.stock"></span>
                                    </span>
                                    <span class="text-xs text-gray-400">→</span>
                                    <div class="flex items-center gap-1.5">
                                        <input type="number" min="0" :max="size.stock" step="1" x-model.number="size.qty"
                                               :disabled="size.stock === 0"
                                               :data-qty-focus="product.id + '-' + (size.id ?? 'ns')"
                                               {{-- Enter never submits the form from a qty field — the owner clicks Create Transfer. --}}
                                               @keydown.enter.prevent
                                               class="block w-20 px-2 py-1.5 border rounded-md text-sm text-right focus:ring-brand-500 focus:border-brand-500 disabled:bg-gray-100 disabled:text-gray-400 dark:disabled:bg-gray-800 border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-700 dark:text-white">
                                        <span class="text-xs text-gray-400" x-text="'/ ' + size.stock"></span>
                                    </div>
                                    <span class="text-xs text-red-600 dark:text-red-400" x-show="(parseInt(size.qty) || 0) > size.stock">{{ __('More than stock') }}</span>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>
            </div>

        </x-ui.card>

        {{-- Notes --}}
        <x-ui.card>
            <x-ui.field label="{{ __('Notes') }}" name="notes">
                <x-ui.textarea wire:model="notes" rows="2"></x-ui.textarea>
            </x-ui.field>
        </x-ui.card>

        <div class="flex flex-wrap items-center justify-between gap-3">
            <a href="{{ route('transfers.index') }}" wire:navigate class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('Cancel') }}
            </a>
            <div class="flex items-center gap-4">
                <span class="text-sm text-gray-600 dark:text-gray-400">
                    <span class="font-medium text-gray-900 dark:text-white" x-text="totalPieces()"></span>
                    {{ __('piece(s) to transfer') }}
                </span>
                <button type="submit"
                        :disabled="totalPieces() === 0 || submitting"
                        class="px-5 py-2 bg-brand-600 hover:bg-brand-700 disabled:opacity-50 disabled:cursor-not-allowed text-white text-sm font-medium rounded-md shadow-sm">
                    <span x-show="! submitting">{{ __('Create Transfer') }}</span>
                    <span x-show="submitting" x-cloak>{{ __('Creating...') }}</span>
                </button>
            </div>
        </div>
    </form>
</div>
