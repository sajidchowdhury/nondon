<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Add Purchase') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Enter products, quantities and prices — sizes can be sorted out and assigned later on the invoice.') }}</p>
    </div>
    <div class="mb-4"><a href="{{ route('purchases.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-300">&larr; {{ __('Back to Purchases') }}</a></div>

    <form wire:submit.prevent="save" class="space-y-6">
        {{-- Header section --}}
        <x-ui.card title="{{ __('Purchase Details') }}">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <x-ui.field label="{{ __('Supplier') }} *" name="supplier_id">
                    <x-ui.select wire:model="supplier_id">
                        <option value="">{{ __('Select supplier...') }}</option>
                        @foreach($suppliers as $supplier)
                        <option value="{{ $supplier->id }}">{{ $supplier->name }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="{{ __('Fiscal Year') }} *" name="fiscal_year_id">
                    <x-ui.select wire:model="fiscal_year_id">
                        <option value="">{{ __('Select fiscal year...') }}</option>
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

        {{-- Line items — quick-add entry, no ghost rows --}}
        <x-ui.card x-data @line-added.window="$nextTick(() => $refs.productSelect?.focus())">
            <div class="mb-4">
                <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Line Items') }}</h3>
                <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ __('Add a product, press Enter in the quantity or price field to add it and move on — no leftover rows, ever.') }}</p>
            </div>

            {{-- Quick-add bar --}}
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-[1fr_6rem_8rem_auto] gap-2 items-end p-3 rounded-lg border border-dashed border-brand-300 dark:border-brand-700 bg-brand-50/40 dark:bg-brand-950/20">
                <div>
                    <label class="block text-xs font-medium text-gray-600 dark:text-gray-400 mb-1">{{ __('Product') }}</label>
                    <select wire:model="newProduct" wire:keydown.enter.prevent="addLine" x-ref="productSelect"
                            class="block w-full px-2 py-1.5 border border-gray-300 dark:border-gray-600 rounded-md text-sm bg-white dark:bg-gray-700 dark:text-white focus:ring-brand-500 focus:border-brand-500">
                        <option value="">{{ __('Select product...') }}</option>
                        @foreach($products as $product)
                        <option value="{{ $product->id }}">{{ $product->code }} — {{ $product->name }}</option>
                        @endforeach
                    </select>
                    @error('newProduct') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 dark:text-gray-400 mb-1">{{ __('Qty') }}</label>
                    <input wire:model="newQty" wire:keydown.enter.prevent="addLine" type="number" min="1" step="1" placeholder="0"
                           class="block w-full px-2 py-1.5 border border-gray-300 dark:border-gray-600 rounded-md text-sm text-right bg-white dark:bg-gray-700 dark:text-white focus:ring-brand-500 focus:border-brand-500">
                    @error('newQty') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 dark:text-gray-400 mb-1">{{ __('Unit Cost') }}</label>
                    <input wire:model="newCost" wire:keydown.enter.prevent="addLine" type="number" min="0" step="0.01" placeholder="0.00"
                           class="block w-full px-2 py-1.5 border border-gray-300 dark:border-gray-600 rounded-md text-sm text-right bg-white dark:bg-gray-700 dark:text-white focus:ring-brand-500 focus:border-brand-500">
                    @error('newCost') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div>
                    <x-ui.button type="button" variant="secondary" size="sm" wire:click="addLine" class="w-full sm:w-auto whitespace-nowrap">
                        + {{ __('Add line') }}
                    </x-ui.button>
                </div>
            </div>

            {{-- Added lines --}}
            @if(count($items) === 0)
                <div class="mt-4 rounded-md border border-dashed border-gray-300 dark:border-gray-600 p-6 text-center text-sm text-gray-500 dark:text-gray-400">
                    {{ __('No lines yet — pick a product above and press Enter to add the first one.') }}
                </div>
            @else
                <div class="mt-4 scrollbar-thin overflow-x-auto">
                    <table class="w-full min-w-full divide-y divide-border text-left text-sm">
                        <thead class="bg-gray-50 dark:bg-gray-900">
                            <tr>
                                <th class="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400 w-10">#</th>
                                <th class="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Product') }}</th>
                                <th class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Qty') }}</th>
                                <th class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Unit Cost') }}</th>
                                <th class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Line Total') }}</th>
                                <th class="px-3 py-2"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @foreach($items as $index => $item)
                            @php
                                $lineProduct = $products->firstWhere('id', (int) $item['product_id']);
                            @endphp
                            <tr>
                                <td class="px-3 py-2 text-xs text-gray-400 tabular-nums">{{ $index + 1 }}</td>
                                <td class="px-3 py-2">
                                    <div class="text-sm font-medium text-gray-900 dark:text-white">{{ $lineProduct?->code }} — {{ $lineProduct?->name }}</div>
                                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('Size assigned later') }}</div>
                                    @error("items.{$index}.product_id") <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                                </td>
                                <td class="px-3 py-2">
                                    <input wire:model="items.{{ $index }}.ordered_quantity" type="number" min="1" step="1"
                                           class="block w-20 px-2 py-1.5 border border-gray-300 dark:border-gray-600 rounded-md text-sm text-right focus:ring-brand-500 focus:border-brand-500 dark:bg-gray-700 dark:text-white">
                                    @error("items.{$index}.ordered_quantity") <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                                </td>
                                <td class="px-3 py-2">
                                    <input wire:model="items.{{ $index }}.unit_cost" type="number" min="0" step="0.01"
                                           class="block w-24 px-2 py-1.5 border border-gray-300 dark:border-gray-600 rounded-md text-sm text-right focus:ring-brand-500 focus:border-brand-500 dark:bg-gray-700 dark:text-white">
                                    @error("items.{$index}.unit_cost") <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                                </td>
                                <td class="px-3 py-2 text-right text-sm tabular-nums text-gray-900 dark:text-white">
                                    {{ number_format((float) ($item['ordered_quantity'] ?? 0) * (float) ($item['unit_cost'] ?? 0), 2) }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    <button type="button" wire:click="removeLine({{ $index }})"
                                            class="text-red-500 hover:text-red-700 text-sm"
                                            aria-label="{{ __('Remove line') }}">&times;</button>
                                </td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @error('items') <p class="mt-2 text-xs text-red-600">{{ $message }}</p> @enderror

            <div class="mt-4 flex items-center justify-between">
                <div class="text-xs text-gray-500 dark:text-gray-400">
                    {{ __(':count line(s) · :pieces piece(s)', ['count' => count($items), 'pieces' => $this->totalPieces]) }}
                </div>
                <div class="text-sm font-medium text-gray-700 dark:text-gray-300">
                    {{ __('Grand Total') }}: <span class="text-lg text-gray-900 dark:text-white">{{ $this->grandTotal }}</span>
                </div>
            </div>
        </x-ui.card>

        <div class="flex flex-wrap justify-end gap-3">
            <a href="{{ route('purchases.index') }}" wire:navigate
               class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md shadow-sm text-sm font-medium text-gray-700 dark:text-gray-300 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('Cancel') }}
            </a>
            <x-ui.button type="submit" variant="secondary" wire:loading.attr="disabled" wire:target="save">
                <span wire:loading.remove wire:target="save">{{ __('Save as Draft') }}</span>
                <span wire:loading wire:target="save">{{ __('Saving...') }}</span>
            </x-ui.button>
            <x-ui.button type="button" wire:click="saveAndConfirm" wire:loading.attr="disabled" wire:target="saveAndConfirm">
                <span wire:loading.remove wire:target="saveAndConfirm">{{ __('Save & Confirm') }}</span>
                <span wire:loading wire:target="saveAndConfirm">{{ __('Saving...') }}</span>
            </x-ui.button>
        </div>
    </form>
</div>
