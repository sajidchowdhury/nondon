<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Products') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Product catalog with sizes and pricing.') }}</p>
        </div>
        @can('create', \App\Modules\Catalog\Models\Product::class)
        <div class="mt-4 sm:mt-0 flex items-center gap-2">
            @can('import', \App\Modules\Catalog\Models\Product::class)
            <a href="{{ route('products.import') }}" wire:navigate
               class="inline-flex items-center px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('Bulk Import') }}
            </a>
            <a href="{{ route('products.images') }}" wire:navigate
               class="inline-flex items-center px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('Product Images') }}
            </a>
            @endcan
            <a href="{{ route('products.create') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('Add Product') }}
            </a>
        </div>
        @endcan
    </div>

    {{-- Filters --}}
    <x-ui.card class="mb-6">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Search') }}" class="w-full sm:flex-1 sm:min-w-52">
                <x-ui.input wire:model.live.debounce.300ms="search" type="text" placeholder="{{ __('Code or name') }}" />
            </x-ui.field>
            <x-ui.field label="{{ __('Category') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="categoryFilter">
                    <option value="">{{ __('All Categories') }}</option>
                    @foreach($categories as $cat)
                    <option value="{{ $cat }}">{{ $cat }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Status') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="statusFilter">
                    <option value="">{{ __('All Statuses') }}</option>
                    <option value="active">{{ __('Active') }}</option>
                    <option value="inactive">{{ __('Inactive') }}</option>
                </x-ui.select>
            </x-ui.field>
        </x-ui.filter-bar>
        @if($search || $categoryFilter || $statusFilter)
        <div class="mt-3"><x-ui.button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-ui.button></div>
        @endif
    </x-ui.card>

    {{-- Table --}}
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Code') }}" />
                    <x-ui.table.th label="{{ __('Name') }}" />
                    <x-ui.table.th label="{{ __('Category') }}" />
                    <x-ui.table.th label="{{ __('Sizes') }}" />
                    <x-ui.table.th label="{{ __('Status') }}" />
                    <x-ui.table.th label="{{ __('Actions') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($products as $product)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">
                        <div class="flex items-center gap-2">
                            @if($product->image_url)
                            <img src="{{ $product->image_url }}" alt="{{ $product->name }}" class="size-8 rounded object-cover border border-border" />
                            @else
                            <span class="inline-flex size-8 items-center justify-center rounded bg-gray-100 dark:bg-gray-700 text-xs font-semibold text-gray-500 dark:text-gray-400">{{ mb_substr($product->name, 0, 1) }}</span>
                            @endif
                            {{ $product->code }}
                        </div>
                    </x-ui.table.td>
                    <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $product->name }}</x-ui.table.td>
                    <x-ui.table.td>{{ $product->category ?? __('N/A') }}</x-ui.table.td>
                    <x-ui.table.td>
                        @foreach($product->sizes->where('is_active', true) as $size)
                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-300 mr-1">{{ $size->size_label }}</span>
                        @endforeach
                    </x-ui.table.td>
                    <x-ui.table.td>
                        @if($product->is_active)
                        <x-ui.badge variant="emerald">{{ __('Active') }}</x-ui.badge>
                        @else
                        <x-ui.badge variant="gray">{{ __('Inactive') }}</x-ui.badge>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.row-actions>
                        <a href="{{ route('products.show', $product) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 mr-3">{{ __('View') }}</a>
                        @can('update', $product)
                        <a href="{{ route('products.edit', $product) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('Edit') }}</a>
                        @endcan
                    </x-ui.table.row-actions>
                </tr>
                @empty
                <x-ui.table.empty message="{{ __('No products found.') }}" colspan="6" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="6" />
        </x-ui.table.table>
        @if($products->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $products->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
