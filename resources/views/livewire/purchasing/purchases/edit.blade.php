<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Edit Purchase') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $purchase->purchase_number }}</p>
    </div>
    <div class="mb-4"><a href="{{ route('purchases.show', $purchase) }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-300">&larr; {{ __('Back to Purchase') }}</a></div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif

    @if(!$purchase->isDraft())
    <div class="mb-4 rounded-md bg-amber-50 dark:bg-amber-950/50 p-4">
        <p class="text-sm text-amber-800 dark:text-amber-300">{{ __('This purchase is :status and cannot be edited. Only draft purchases are editable.', ['status' => $purchase->status]) }}</p>
    </div>
    @endif

    <form wire:submit="update" class="space-y-6">
        {{-- Header section --}}
        <x-ui.card>
            <div class="flex items-center justify-between mb-4">
                <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Purchase Details') }}</h3>
                <div>
                    @switch($purchase->status)
                        @case('draft') <x-ui.badge variant="gray">{{ __('Draft') }}</x-ui.badge> @break
                        @case('confirmed') <x-ui.badge variant="amber">{{ __('Confirmed') }}</x-ui.badge> @break
                        @case('received') <x-ui.badge variant="emerald">{{ __('Received') }}</x-ui.badge> @break
                        @case('cancelled') <x-ui.badge variant="red">{{ __('Cancelled') }}</x-ui.badge> @break
                    @endswitch
                </div>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <x-ui.field label="{{ __('Supplier') }} *" name="supplier_id">
                    <x-ui.select wire:model="supplier_id" :disabled="$purchase->isDraft() ? null : 'disabled'">
                        <option value="">{{ __('Select supplier...') }}</option>
                        @foreach($suppliers as $supplier)
                        <option value="{{ $supplier->id }}">{{ $supplier->name }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="{{ __('Fiscal Year') }}" name="fiscal_year_id">
                    <x-ui.select wire:model="fiscal_year_id" disabled class="opacity-60 cursor-not-allowed">
                        @foreach($fiscalYears as $fy)
                        <option value="{{ $fy->id }}">{{ $fy->name }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="{{ __('Purchase Date') }} *" name="purchase_date">
                    <x-ui.input wire:model="purchase_date" type="date" />
                </x-ui.field>
                <x-ui.field label="{{ __('Expected Delivery') }}" name="expected_delivery_date">
                    <x-ui.input wire:model="expected_delivery_date" type="date" />
                </x-ui.field>
                <div class="md:col-span-2">
                    <x-ui.field label="{{ __('Notes') }}" name="notes">
                        <x-ui.textarea wire:model="notes" rows="2" maxlength="2000"></x-ui.textarea>
                    </x-ui.field>
                </div>
            </div>
        </x-ui.card>

        @if($purchase->isDraft())
        {{-- Line items section (editable for draft) --}}
        <x-ui.card>
            <div class="flex items-center justify-between mb-4">
                <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Line Items') }}</h3>
                <x-ui.button variant="secondary" size="sm" type="button" wire:click="addItem">+ {{ __('Add Item') }}</x-ui.button>
            </div>
            {{-- Compact editable line-item grid — kit tokens; cells stay compact (scope D boundary) --}}
            <div class="scrollbar-thin overflow-x-auto">
                <table class="w-full min-w-full divide-y divide-border text-left text-sm">
                    <thead class="bg-gray-50 dark:bg-gray-900">
                        <tr>
                            <th class="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Product') }}</th>
                            <th class="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Size') }}</th>
                            <th class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Qty') }}</th>
                            @if(auth()->user()?->hasRole('main_branch_admin'))
                            <th class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Unit Cost') }}</th>
                            <th class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Line Total') }}</th>
                            @endif
                            <th class="px-3 py-2"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @foreach($items as $index => $item)
                        <tr>
                            <td class="px-3 py-2">
                                <select wire:model="items.{{ $index }}.product_id" class="block w-full px-2 py-1.5 border border-gray-300 dark:border-gray-600 rounded-md text-sm dark:bg-gray-700 dark:text-white">
                                    <option value="">{{ __('Select...') }}</option>
                                    @foreach($products as $product)
                                    <option value="{{ $product->id }}">{{ $product->code }} — {{ $product->name }}</option>
                                    @endforeach
                                </select>
                            </td>
                            <td class="px-3 py-2">
                                <select wire:model="items.{{ $index }}.product_size_id" class="block w-full px-2 py-1.5 border border-gray-300 dark:border-gray-600 rounded-md text-sm dark:bg-gray-700 dark:text-white">
                                    <option value="">{{ __('N/A') }}</option>
                                    @php $selectedProduct = collect($products)->firstWhere('id', (int) $item['product_id']); @endphp
                                    @if($selectedProduct)
                                    @foreach($selectedProduct->sizes->where('is_active', true) as $size)
                                    <option value="{{ $size->id }}">{{ $size->size_label }}</option>
                                    @endforeach
                                    @endif
                                </select>
                            </td>
                            <td class="px-3 py-2">
                                <input wire:model="items.{{ $index }}.ordered_quantity" type="number" min="1" class="block w-20 px-2 py-1.5 border border-gray-300 dark:border-gray-600 rounded-md text-sm text-right dark:bg-gray-700 dark:text-white">
                            </td>
                            @if(auth()->user()?->hasRole('main_branch_admin'))
                            <td class="px-3 py-2">
                                <input wire:model="items.{{ $index }}.unit_cost" type="number" min="0" step="0.01" class="block w-24 px-2 py-1.5 border border-gray-300 dark:border-gray-600 rounded-md text-sm text-right dark:bg-gray-700 dark:text-white">
                            </td>
                            <td class="px-3 py-2 text-right text-sm tabular-nums text-gray-900 dark:text-white">
                                {{ number_format((float) ($item['ordered_quantity'] ?? 0) * (float) ($item['unit_cost'] ?? 0), 2) }}
                            </td>
                            @endif
                            <td class="px-3 py-2 text-right">
                                @if(count($items) > 1)
                                <button type="button" wire:click="removeItem({{ $index }})" class="text-red-500 hover:text-red-700 text-sm">&times;</button>
                                @endif
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if(auth()->user()?->hasRole('main_branch_admin'))
            <div class="mt-4 flex justify-end text-sm font-medium text-gray-700 dark:text-gray-300">
                {{ __('Grand Total') }}: <span class="ml-2 text-lg text-gray-900 dark:text-white">{{ $this->grandTotal }}</span>
            </div>
            @endif
        </x-ui.card>
        @else
        {{-- Read-only line items for non-draft --}}
        <x-ui.card>
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-4">{{ __('Line Items') }}</h3>
            <div class="scrollbar-thin overflow-x-auto">
            <table class="w-full min-w-full divide-y divide-border text-left text-sm">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Product') }}</th>
                        <th class="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Size') }}</th>
                        <th class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Ordered') }}</th>
                        <th class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Received') }}</th>
                        @if(auth()->user()?->hasRole('main_branch_admin'))
                        <th class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Unit Cost') }}</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach($purchase->items as $item)
                    <tr>
                        <td class="px-3 py-2 text-sm text-gray-900 dark:text-white">{{ $item->product?->name ?? __('N/A') }}</td>
                        <td class="px-3 py-2 text-sm text-gray-500 dark:text-gray-400">{{ $item->productSize?->size_label ?? __('N/A') }}</td>
                        <td class="px-3 py-2 text-sm text-right tabular-nums text-gray-900 dark:text-white">{{ $item->ordered_quantity }}</td>
                        <td class="px-3 py-2 text-sm text-right tabular-nums text-gray-900 dark:text-white">{{ $item->received_quantity }}</td>
                        @if(auth()->user()?->hasRole('main_branch_admin'))
                        <td class="px-3 py-2 text-sm text-right tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $item->unit_cost, 2) }}</td>
                        @endif
                    </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        </x-ui.card>
        @endif

        {{-- Action buttons --}}
        <div class="flex flex-wrap justify-between gap-3">
            <div class="flex gap-3">
                @can('confirm', $purchase)
                <button type="button" wire:loading.attr="disabled" wire:target="confirm"
                        @click="$dispatch('confirm', { id: 'purchase-confirm', tone: 'brand', title: {{ Js::from(__('Confirm purchase')) }}, message: {{ Js::from(__('Confirm this purchase? The goods will be received automatically and it cannot be edited after confirmation.')) }}, confirmText: {{ Js::from(__('Confirm & Receive')) }} })"
                        class="px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                    {{ __('Confirm & Receive') }}
                </button>
                <span x-data @confirm-yes.window="$event.detail.id === 'purchase-confirm' && $wire.confirm()" class="hidden" aria-hidden="true"></span>
                @endcan
                @can('cancel', $purchase)
                <button type="button" wire:loading.attr="disabled" wire:target="cancel"
                        @click="$dispatch('confirm', { id: 'purchase-cancel', title: {{ Js::from(__('Cancel purchase')) }}, message: {{ Js::from(__('Cancel this purchase? This action cannot be undone.')) }}, confirmText: {{ Js::from(__('Cancel Purchase')) }} })"
                        class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                    {{ __('Cancel Purchase') }}
                </button>
                <span x-data @confirm-yes.window="$event.detail.id === 'purchase-cancel' && $wire.cancel()" class="hidden" aria-hidden="true"></span>
                @endcan
            </div>
            <div class="flex gap-3">
                <a href="{{ route('purchases.show', $purchase) }}" wire:navigate
                   class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md shadow-sm text-sm font-medium text-gray-700 dark:text-gray-300 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700">
                    {{ __('Back') }}
                </a>
                @can('update', $purchase)
                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="update">
                    <span wire:loading.remove wire:target="update">{{ __('Save Changes') }}</span>
                    <span wire:loading wire:target="update">{{ __('Saving...') }}</span>
                </x-ui.button>
                @endcan
            </div>
        </div>
    </form>

    {{-- Branded confirm modal (kit): serves BOTH gated actions via event ids
         `purchase-confirm` (per-event tone 'brand') and `purchase-cancel`
         (default danger); the hidden id-filtered listeners invoke the same
         Livewire actions the native confirm() gated before. --}}
    <x-ui.confirm />
</div>
