<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Add Purchase') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Create a new draft purchase order.') }}</p>
    </div>
    <div class="mb-4"><a href="{{ route('purchases.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-300">&larr; {{ __('Back to Purchases') }}</a></div>

    <form wire:submit="create" class="space-y-6">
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

        {{-- Line items section --}}
        <x-ui.card>
            <div class="flex items-center justify-between mb-4">
                <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Line Items') }}</h3>
                <x-ui.button variant="secondary" size="sm" type="button" wire:click="addItem">+ {{ __('Add Item') }}</x-ui.button>
            </div>

            {{-- Compact editable line-item grid — table surface on kit tokens
                 (docs/22 §2.3); cell controls stay compact per scope D boundary. --}}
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
                                <select wire:model="items.{{ $index }}.product_id"
                                        class="block w-full px-2 py-1.5 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-brand-500 focus:border-brand-500 dark:bg-gray-700 dark:text-white">
                                    <option value="">{{ __('Select...') }}</option>
                                    @foreach($products as $product)
                                    <option value="{{ $product->id }}">{{ $product->code }} — {{ $product->name }}</option>
                                    @endforeach
                                </select>
                                @error("items.{$index}.product_id") <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                            </td>
                            <td class="px-3 py-2">
                                <select wire:model="items.{{ $index }}.product_size_id"
                                        class="block w-full px-2 py-1.5 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-brand-500 focus:border-brand-500 dark:bg-gray-700 dark:text-white">
                                    <option value="">{{ __('N/A') }}</option>
                                    @php
                                        $selectedProduct = collect($products)->firstWhere('id', (int) $item['product_id']);
                                    @endphp
                                    @if($selectedProduct)
                                    @foreach($selectedProduct->sizes->where('is_active', true) as $size)
                                    <option value="{{ $size->id }}">{{ $size->size_label }}</option>
                                    @endforeach
                                    @endif
                                </select>
                            </td>
                            <td class="px-3 py-2">
                                <input wire:model="items.{{ $index }}.ordered_quantity" type="number" min="1" step="1" placeholder="0"
                                       class="block w-20 px-2 py-1.5 border border-gray-300 dark:border-gray-600 rounded-md text-sm text-right focus:ring-brand-500 focus:border-brand-500 dark:bg-gray-700 dark:text-white">
                                @error("items.{$index}.ordered_quantity") <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                            </td>
                            @if(auth()->user()?->hasRole('main_branch_admin'))
                            <td class="px-3 py-2">
                                <input wire:model="items.{{ $index }}.unit_cost" type="number" min="0" step="0.01" placeholder="0.00"
                                       class="block w-24 px-2 py-1.5 border border-gray-300 dark:border-gray-600 rounded-md text-sm text-right focus:ring-brand-500 focus:border-brand-500 dark:bg-gray-700 dark:text-white">
                                @error("items.{$index}.unit_cost") <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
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
            <div class="mt-4 flex justify-end">
                <div class="text-sm font-medium text-gray-700 dark:text-gray-300">
                    {{ __('Grand Total') }}: <span class="text-lg text-gray-900 dark:text-white">{{ $this->grandTotal }}</span>
                </div>
            </div>
            @endif
        </x-ui.card>

        <div class="flex justify-end space-x-3">
            <a href="{{ route('purchases.index') }}" wire:navigate
               class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md shadow-sm text-sm font-medium text-gray-700 dark:text-gray-300 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('Cancel') }}
            </a>
            <x-ui.button type="submit" wire:loading.attr="disabled">
                <span wire:loading.remove>{{ __('Save as Draft') }}</span>
                <span wire:loading>{{ __('Saving...') }}</span>
            </x-ui.button>
        </div>
    </form>
</div>
