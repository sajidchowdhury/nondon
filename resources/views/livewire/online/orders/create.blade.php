<div class="max-w-5xl mx-auto">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('New Online Order') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('WF-8 step 1 — a pure document write; stock is verified again at confirmation.') }}</p>
        </div>
        <a href="{{ route('online.orders.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 mt-4 sm:mt-0">{{ __('Back to list') }}</a>
    </div>

    {{-- Errors --}}
    @if($submitErrors)
    <div class="mb-6 rounded-md bg-red-50 dark:bg-red-900 border-l-4 border-red-400 p-4">
        <h3 class="text-sm font-medium text-red-800 dark:text-red-200 mb-2">{{ __('The order could not be created:') }}</h3>
        <ul class="list-disc list-inside text-sm text-red-700 dark:text-red-300 space-y-1">
            @foreach($submitErrors as $err)
            <li>{{ $err }}</li>
            @endforeach
        </ul>
    </div>
    @endif
    @if($errors->any())
    <div class="mb-6 rounded-md bg-red-50 dark:bg-red-900 border-l-4 border-red-400 p-4">
        <ul class="list-disc list-inside text-sm text-red-700 dark:text-red-300 space-y-1">
            @foreach($errors->all() as $err)
            <li>{{ $err }}</li>
            @endforeach
        </ul>
    </div>
    @endif

    {{-- Customer --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
        <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-4">{{ __('Customer') }}</h2>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4 items-end">
            <div>
                <label for="oc-phone" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Phone') }} <span class="text-red-500">*</span></label>
                <div class="flex gap-2">
                    <input id="oc-phone" type="text" wire:model="phone" placeholder="{{ __('e.g. 01712 345678') }}"
                        class="flex-1 block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white" />
                    <button type="button" wire:click="lookupCustomer" wire:loading.attr="disabled"
                        class="px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                        {{ __('Look up') }}
                    </button>
                </div>
                @error('phone') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>
        </div>

        @if($customerResolved)
        <div class="mt-4 rounded-md bg-emerald-50 dark:bg-emerald-900 p-4">
            <p class="text-sm text-emerald-800 dark:text-emerald-200 font-medium">{{ __('Existing customer') }}</p>
            <p class="text-sm text-emerald-700 dark:text-emerald-300 mt-1">
                {{ $resolvedCustomerName ?: __('(no name recorded)') }} · {{ $phone }}
                @if($resolvedCustomerAddress)
                <span class="block text-xs mt-1">{{ $resolvedCustomerAddress }}</span>
                @endif
            </p>
        </div>
        @else
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mt-4">
            <div>
                <label for="oc-name" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Name') }}</label>
                <input id="oc-name" type="text" wire:model="customerName"
                    class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white" />
                <p class="mt-1 text-xs text-gray-400 dark:text-gray-500">{{ __('Recorded for a new customer; an existing customer is linked by phone.') }}</p>
            </div>
            <div>
                <label for="oc-address" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Delivery address') }}</label>
                <input id="oc-address" type="text" wire:model="customerAddress"
                    class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white" />
            </div>
        </div>
        @endif
    </div>

    {{-- Items --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
        <div class="flex items-center justify-between mb-4">
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('Items') }}</h2>
            <button type="button" wire:click="addRow" class="px-3 py-1.5 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('Add item') }}
            </button>
        </div>
        <p class="text-xs text-gray-400 dark:text-gray-500 mb-4">{{ __('One row per ordered unit. Availability and the source-branch recommendation refresh when you pick a product/size; you may override the branch.') }}</p>

        <div class="space-y-4">
            @foreach($itemDrafts as $index => $row)
            <div class="rounded-md border border-gray-200 dark:border-gray-700 p-4">
                <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
                    <div>
                        <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">{{ __('Product') }} <span class="text-red-500">*</span></label>
                        <select wire:model.live="itemDrafts.{{ $index }}.product_id" wire:change="refreshRow({{ $index }})"
                            class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white">
                            <option value="">{{ __('Select product') }}</option>
                            @foreach($products as $product)
                            <option value="{{ $product->id }}">{{ $product->code }} — {{ $product->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">{{ __('Size') }}</label>
                        <select wire:model.live="itemDrafts.{{ $index }}.product_size_id" wire:change="refreshRow({{ $index }})"
                            class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white">
                            <option value="">{{ __('Any size') }}</option>
                            @if(filled($row['product_id']))
                            @foreach(collect($products)->firstWhere('id', (int) $row['product_id'])?->sizes ?? collect() as $size)
                            <option value="{{ $size->id }}">{{ $size->size_label }}</option>
                            @endforeach
                            @endif
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">{{ __('Final price') }} <span class="text-red-500">*</span></label>
                        <input type="number" step="0.01" min="0" wire:model="itemDrafts.{{ $index }}.final_price"
                            class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white" />
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">{{ __('Source branch') }}</label>
                        <select wire:model="itemDrafts.{{ $index }}.source_branch"
                            @if(empty($row['availability'])) disabled title="{{ __('Availability refreshes after a product/size is picked') }}" @endif
                            class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white {{ empty($row['availability']) ? 'opacity-60' : '' }}">
                            @if(empty($row['availability']))
                            <option value="">{{ __('Pick a product first') }}</option>
                            @elseif(collect($row['availability'])->sum() === 0)
                            <option value="">{{ __('No branch has stock — verified again at confirm') }}</option>
                            @else
                            @foreach($row['availability'] as $branchId => $count)
                            @if($count > 0)
                            <option value="{{ $branchId }}">{{ collect($branches)->firstWhere('id', $branchId)?->code ?? $branchId }} ({{ $count }} {{ __('available') }})</option>
                            @endif
                            @endforeach
                            @endif
                        </select>
                    </div>
                </div>
                @if(!empty($row['availability']))
                <div class="mt-2 flex flex-wrap gap-2 text-xs">
                    @foreach($row['availability'] as $branchId => $count)
                    <span class="inline-flex items-center px-2 py-0.5 rounded-full {{ $count > 0 ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900 dark:text-emerald-200' : 'bg-gray-100 text-gray-400 dark:bg-gray-700 dark:text-gray-500' }}">
                        {{ collect($branches)->firstWhere('id', $branchId)?->code ?? $branchId }}: {{ $count }}
                    </span>
                    @endforeach
                </div>
                @endif
                @if(count($itemDrafts) > 1)
                <div class="mt-3 text-right">
                    <button type="button" wire:click="removeRow({{ $index }})" class="text-xs text-red-600 hover:text-red-800">{{ __('Remove row') }}</button>
                </div>
                @endif
            </div>
            @endforeach
        </div>
    </div>

    {{-- Payment --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
        <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-4">{{ __('Payment') }}</h2>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Method') }}</label>
                <select wire:model.live="paymentMethod"
                    class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white">
                    <option value="{{ \App\Modules\Online\Models\OnlineOrder::PAYMENT_METHOD_COD }}">{{ __('Cash on delivery (COD)') }}</option>
                    <option value="{{ \App\Modules\Online\Models\OnlineOrder::PAYMENT_METHOD_ADVANCE }}">{{ __('Full advance') }}</option>
                </select>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Advance amount') }}</label>
                <input type="text" value="{{ $itemsTotal > 0 ? number_format($itemsTotal, 2) : '—' }}" disabled
                    class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm bg-gray-50 dark:bg-gray-700 text-gray-500 dark:text-gray-400 opacity-60 cursor-not-allowed" />
                <p class="mt-1 text-xs text-gray-400 dark:text-gray-500">{{ __('Online orders accept full advance only (docs/01 rule 22) — the advance equals the order total and is recorded at payment capture (Session 4.7).') }}</p>
            </div>
        </div>
        <dl class="mt-4 pt-4 border-t border-gray-200 dark:border-gray-700 flex justify-between text-sm">
            <dt class="font-medium text-gray-700 dark:text-gray-300">{{ __('Order total') }}</dt>
            <dd class="font-bold text-gray-900 dark:text-white">{{ number_format($itemsTotal, 2) }}</dd>
        </dl>
    </div>

    {{-- Submit --}}
    <div class="flex justify-end gap-3">
        <button type="button" wire:click="submit" wire:loading.attr="disabled"
            class="px-6 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
            <span wire:loading.remove>{{ __('Create order') }}</span>
            <span wire:loading>{{ __('Creating...') }}</span>
        </button>
    </div>
</div>
