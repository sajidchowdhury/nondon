<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Purchase Details') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $purchase->purchase_number }}</p>
        </div>
        <div class="mt-4 sm:mt-0 flex flex-wrap gap-2">
            @can('update', $purchase)
            <a href="{{ route('purchases.edit', $purchase) }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('Edit') }}
            </a>
            @endcan
            @can('confirm', $purchase)
            <button type="button" wire:loading.attr="disabled" wire:target="confirm"
                    @click="$dispatch('confirm', { id: 'purchase-confirm', tone: 'brand', title: {{ Js::from(__('Confirm purchase')) }}, message: {{ Js::from(__('Confirm this purchase? The goods will be received automatically — every piece gets its barcode and goes into stock right away.')) }}, confirmText: {{ Js::from(__('Confirm & Receive')) }} })"
                    class="inline-flex items-center px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                {{ __('Confirm & Receive') }}
            </button>
            <span x-data @confirm-yes.window="$event.detail.id === 'purchase-confirm' && $wire.confirm()" class="hidden" aria-hidden="true"></span>
            @endcan
            @can('receive', $purchase)
                @if($this->pendingAssignment > 0)
                    <button type="button" disabled
                            title="{{ __('Assign sizes to every product line before receiving goods.') }}"
                            class="inline-flex items-center px-4 py-2 bg-brand-600 text-white text-sm font-medium rounded-md opacity-50 cursor-not-allowed">
                        {{ __('Receive Goods') }}
                    </button>
                @else
                    <a href="{{ route('purchases.receive', $purchase) }}" wire:navigate
                       class="inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
                        {{ __('Receive Goods') }}
                    </a>
                @endif
            @endcan
        </div>
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif

    {{-- Status badge --}}
    <div class="mb-6">
        @switch($purchase->status)
            @case('draft') <x-ui.badge variant="gray">{{ __('Draft') }}</x-ui.badge> @break
            @case('confirmed') <x-ui.badge variant="amber">{{ __('Confirmed') }}</x-ui.badge> @break
            @case('partially_received') <x-ui.badge variant="amber">{{ __('Partially Received') }}</x-ui.badge> @break
            @case('received') <x-ui.badge variant="emerald">{{ __('Received') }}</x-ui.badge> @break
            @case('cancelled') <x-ui.badge variant="red">{{ __('Cancelled') }}</x-ui.badge> @break
        @endswitch
    </div>

    {{-- Size assignment banner: the deferred-size step's call to action --}}
    @if($this->pendingAssignment > 0 && in_array($purchase->status, ['draft', 'confirmed']))
    <div class="mb-6 rounded-md border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-950/40 p-4">
        <div class="flex">
            <div class="shrink-0">
                <x-ui.icon name="triangle-alert" class="size-5 text-amber-600" />
            </div>
            <div class="ml-3">
                <p class="text-sm font-medium text-amber-800 dark:text-amber-200">
                    {{ __('Size assignment pending — :count line(s) have no size breakdown yet.', ['count' => $this->pendingAssignment]) }}
                </p>
                <p class="mt-1 text-xs text-amber-700 dark:text-amber-300">
                    {{ __('Goods cannot be received until every line has its sizes. Use "Assign sizes" on the line below — every size keeps the same purchase price.') }}
                </p>
            </div>
        </div>
    </div>
    @endif

    {{-- Header info --}}
    <x-ui.card class="mb-6">
        <dl class="grid grid-cols-1 md:grid-cols-3 gap-6">
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Supplier') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $purchase->supplier?->name ?? __('N/A') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Fiscal Year') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $purchase->fiscalYear?->name ?? __('N/A') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Purchase Date') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $purchase->purchase_date->format('M d, Y') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Expected Delivery') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $purchase->expected_delivery_date?->format('M d, Y') ?? __('N/A') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Created By') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $purchase->creator?->display_name ?? __('N/A') }}</dd>
            </div>
            @if($purchase->confirmed_at)
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Confirmed By') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $purchase->confirmer?->display_name ?? __('N/A') }}</dd>
            </div>
            @endif
            @if(auth()->user()?->hasRole('main_branch_admin'))
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Total Cost') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ number_format((float) $purchase->total_cost, 2) }}</dd>
            </div>
            @endif
            @if($purchase->notes)
            <div class="md:col-span-3">
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Notes') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white whitespace-pre-line">{{ $purchase->notes }}</dd>
            </div>
            @endif
        </dl>
    </x-ui.card>

    {{-- Line items, grouped by product: "Product A — 50 pcs" over its size rows --}}
    @error('sizes')
    <div class="mb-4 rounded-md bg-red-50 dark:bg-red-900 p-4">
        <p class="text-sm text-red-800 dark:text-red-200">{{ $message }}</p>
    </div>
    @enderror
    @php
        $groups = $purchase->items->groupBy('product_id');
        $isAdmin = auth()->user()?->hasRole('main_branch_admin');
        $colspan = $isAdmin ? 8 : 6;
    @endphp
    <x-ui.table.wrapper title="{{ __('Line Items') }}" class="mb-6">
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Product') }}" />
                    <x-ui.table.th label="{{ __('Size') }}" />
                    <x-ui.table.th label="{{ __('Ordered') }}" numeric />
                    <x-ui.table.th label="{{ __('Received') }}" numeric />
                    <x-ui.table.th label="{{ __('Remaining') }}" numeric />
                    @if($isAdmin)
                    <x-ui.table.th label="{{ __('Unit Cost') }}" numeric />
                    <x-ui.table.th label="{{ __('Line Total') }}" numeric />
                    @endif
                    <x-ui.table.th label="" />
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @foreach($groups as $productId => $groupItems)
                    @php
                        $groupProduct = $groupItems->first()?->product;
                        $groupPending = $groupItems->filter(fn ($i) => $i->needsSizeAssignment())->count();
                    @endphp
                    <tr class="bg-gray-50 dark:bg-gray-900/70">
                        <td colspan="{{ $colspan }}" class="px-4 py-2">
                            <span class="font-medium text-gray-900 dark:text-white">{{ $groupProduct?->code }} — {{ $groupProduct?->name }}</span>
                            <span class="ml-2 text-xs text-gray-500 dark:text-gray-400">
                                {{ __(':pcs pcs total', ['pcs' => $groupItems->sum('ordered_quantity')]) }}
                            </span>
                            @if($groupPending > 0 && in_array($purchase->status, ['draft', 'confirmed']))
                                <span class="ml-2 inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-700 ring-1 ring-amber-600/20 dark:bg-amber-950/50 dark:text-amber-300">
                                    {{ __('sizes pending') }}
                                </span>
                            @endif
                        </td>
                    </tr>
                    @foreach($groupItems as $item)
                        <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                            <td class="px-4 py-2 text-gray-300 dark:text-gray-600 select-none">&mdash;</td>
                            <td class="px-3 py-2">
                                @if($item->product_size_id !== null)
                                    <span class="inline-flex items-center rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700 ring-1 ring-emerald-600/20 dark:bg-emerald-950/50 dark:text-emerald-300">
                                        {{ $item->productSize?->size_label ?? __('N/A') }}
                                    </span>
                                @else
                                    <span class="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-700 ring-1 ring-amber-600/20 dark:bg-amber-950/50 dark:text-amber-300">
                                        {{ __('Unassigned') }}
                                    </span>
                                @endif
                            </td>
                            <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $item->ordered_quantity }}</x-ui.table.td>
                            <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $item->received_quantity }}</x-ui.table.td>
                            <x-ui.table.td numeric>{{ $item->remainingQuantity() }}</x-ui.table.td>
                            @if($isAdmin)
                            <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $item->unit_cost, 2) }}</x-ui.table.td>
                            <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $item->line_total }}</x-ui.table.td>
                            @endif
                            <td class="px-3 py-2 text-right">
                                @if($this->splittable($item))
                                    @if($splittingItemId === $item->id)
                                        <x-ui.button variant="ghost" size="sm" type="button" wire:click="cancelSplit">{{ __('Close') }}</x-ui.button>
                                    @else
                                        <x-ui.button variant="secondary" size="sm" type="button" wire:click="startSplit({{ $item->id }})">
                                            {{ __('Assign sizes') }}
                                        </x-ui.button>
                                    @endif
                                @elseif($item->product_size_id === null)
                                    <span class="text-xs text-gray-400">{{ __('No sizes') }}</span>
                                @endif
                            </td>
                        </tr>

                        {{-- Inline size splitter for this line --}}
                        @if($splittingItemId === $item->id && $this->splitItem !== null)
                            <tr>
                                <td colspan="{{ $colspan }}" class="px-4 py-3 bg-brand-50/40 dark:bg-brand-950/20">
                                    <div class="flex flex-col gap-3">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <p class="text-sm font-medium text-gray-900 dark:text-white">
                                                {{ __('Assign sizes — :pcs pcs of :product to distribute', ['pcs' => $this->splitItem->ordered_quantity, 'product' => $this->splitItem->product?->name ?? '']) }}
                                            </p>
                                            <p class="text-xs text-gray-600 dark:text-gray-400">
                                                {{ __('Same purchase price for every size: :price per piece', ['price' => number_format((float) $this->splitItem->unit_cost, 2)]) }}
                                            </p>
                                        </div>
                                        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-2">
                                            @foreach($this->splitSizes as $size)
                                            <label class="flex items-center gap-2">
                                                <span class="text-xs font-medium text-gray-600 dark:text-gray-300 whitespace-nowrap">{{ $size->size_label }}</span>
                                                <input type="number" min="0" step="1" placeholder="0"
                                                       wire:model="splitQuantities.{{ $size->id }}"
                                                       class="block w-full px-2 py-1 border border-gray-300 dark:border-gray-600 rounded-md text-sm text-right focus:ring-brand-500 focus:border-brand-500 dark:bg-gray-700 dark:text-white">
                                            </label>
                                            @endforeach
                                        </div>
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <p class="text-xs {{ $this->splitUnassigned > 0 ? 'text-amber-700 dark:text-amber-300' : 'text-emerald-700 dark:text-emerald-300' }}">
                                                @if($this->splitUnassigned > 0)
                                                    {{ __(':pcs pcs still unassigned — they stay as an "Unassigned" line you can split again later.', ['pcs' => $this->splitUnassigned]) }}
                                                @else
                                                    {{ __('All :pcs pcs are distributed.', ['pcs' => $this->splitItem->ordered_quantity]) }}
                                                @endif
                                            </p>
                                            <div class="flex gap-2">
                                                <x-ui.button variant="ghost" size="sm" type="button" wire:click="cancelSplit">{{ __('Cancel') }}</x-ui.button>
                                                <x-ui.button variant="primary" size="sm" type="button" wire:click="saveSplit" wire:loading.attr="disabled" wire:target="saveSplit">
                                                    <span wire:loading.remove wire:target="saveSplit">{{ __('Save sizes') }}</span>
                                                    <span wire:loading wire:target="saveSplit">{{ __('Saving...') }}</span>
                                                </x-ui.button>
                                            </div>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @endif
                    @endforeach
                @endforeach
            </tbody>
            @if($isAdmin)
            <tfoot class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <td colspan="{{ $colspan - 1 }}" class="px-4 py-3 text-right text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Grand Total') }}</td>
                    <td class="px-4 py-3 text-sm font-bold text-right tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $purchase->total_cost, 2) }}</td>
                </tr>
            </tfoot>
            @endif
        </x-ui.table.table>
    </x-ui.table.wrapper>

    {{-- Goods receipts --}}
    <div class="mt-6 rounded-lg border border-border bg-surface shadow-xs">
        <div class="border-b border-border px-5 py-3 flex items-center justify-between">
            <h3 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('Goods Receipts') }}</h3>
            @if($purchase->goodsReceipts->isNotEmpty())
            <a href="{{ route('goods-receipts.index') }}" wire:navigate class="text-sm text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('View All') }}</a>
            @endif
        </div>
        <div class="scrollbar-thin overflow-x-auto">
            @if($purchase->goodsReceipts->isNotEmpty())
            <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Receipt Number') }}" />
                        <x-ui.table.th label="{{ __('Date') }}" />
                        <x-ui.table.th label="{{ __('Received By') }}" />
                        <x-ui.table.th label="{{ __('Qty') }}" numeric />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach($purchase->goodsReceipts as $receipt)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                        <x-ui.table.td>
                            <a href="{{ route('goods-receipts.show', $receipt) }}" wire:navigate class="font-medium text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ $receipt->receipt_number }}</a>
                        </x-ui.table.td>
                        <x-ui.table.td>{{ $receipt->received_date->format('M d, Y') }}</x-ui.table.td>
                        <x-ui.table.td>{{ $receipt->receiver?->display_name ?? __('N/A') }}</x-ui.table.td>
                        <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $receipt->total_received_quantity }}</x-ui.table.td>
                    </tr>
                    @endforeach
                </tbody>
            </x-ui.table.table>
            @else
            <div class="px-6 py-12 text-center text-sm text-gray-500 dark:text-gray-400">
                {{ __('No goods receipts yet.') }}
                @can('receive', $purchase)
                    @unless($this->pendingAssignment > 0)
                        <br><a href="{{ route('purchases.receive', $purchase) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('Receive goods now') }}</a>
                    @endunless
                @endcan
            </div>
            @endif
        </div>
    </div>

    {{-- Branded confirm modal for the invoice-level Confirm action --}}
    <x-ui.confirm />
</div>
