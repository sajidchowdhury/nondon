<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Edit Product') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $product->display_name }}</p>
        </div>
        @can('toggleStatus', $product)
        <div class="flex space-x-3 mt-4 sm:mt-0">
            @if($product->is_active)
            <button wire:click="deactivate" wire:loading.attr="disabled" class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">{{ __('Deactivate') }}</button>
            @else
            <button wire:click="activate" wire:loading.attr="disabled" class="px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">{{ __('Activate') }}</button>
            @endif
        </div>
        @endcan
    </div>
    <div class="mb-4"><a href="{{ route('products.show', $product) }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-300">&larr; {{ __('Back to Product') }}</a></div>

    <x-ui.card class="max-w-2xl">
        <form wire:submit="update" class="space-y-6">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <x-ui.field label="{{ __('Code') }} *" name="code">
                    <x-ui.input wire:model="code" type="text" class="mt-1" />
                </x-ui.field>
                <x-ui.field label="{{ __('Category') }}" name="category">
                    <x-ui.input wire:model="category" type="text" class="mt-1" />
                </x-ui.field>
            </div>
            <x-ui.field label="{{ __('Name') }} *" name="name">
                <x-ui.input wire:model="name" type="text" class="mt-1" />
            </x-ui.field>
            <x-ui.field label="{{ __('Description') }}" name="description">
                <x-ui.textarea wire:model="description" rows="3" class="mt-1"></x-ui.textarea>
            </x-ui.field>
            <div class="flex justify-end space-x-3 pt-4 border-t border-gray-200 dark:border-gray-700">
                <a href="{{ route('products.show', $product) }}" wire:navigate class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">{{ __('Cancel') }}</a>
                <x-ui.button type="submit" wire:loading.attr="disabled">
                    <span wire:loading.remove>{{ __('Save Changes') }}</span>
                    <span wire:loading>{{ __('Saving...') }}</span>
                </x-ui.button>
            </div>
        </form>
    </x-ui.card>

    @can('manageSizes', $product)
    <x-ui.card title="{{ __('Sizes') }}" class="mt-6">
        @if($sizes->isNotEmpty())
        <div class="flex flex-wrap gap-2 mb-4">
            @foreach($sizes as $size)
            <span class="inline-flex items-center px-3 py-1 rounded-full text-sm {{ $size->is_active ? 'bg-emerald-100 dark:bg-emerald-900 text-emerald-800 dark:text-emerald-200' : 'bg-gray-100 dark:bg-gray-700 text-gray-500 dark:text-gray-400 line-through' }}">
                {{ $size->size_label }}
                @if($size->is_active)
                <button wire:click="removeSize('{{ $size->size_label }}')" class="ml-2 text-red-600 hover:text-red-900">&times;</button>
                @endif
            </span>
            @endforeach
        </div>
        @endif
        <div class="border-t border-gray-200 dark:border-gray-700 pt-4">
            <div class="flex items-center space-x-2">
                <x-ui.input wire:model="newSize" type="text" placeholder="{{ __('Add size (e.g., 38)') }}" class="flex-1" wire:keydown.enter.prevent="addSize" />
                <x-ui.button wire:click="addSize" wire:loading.attr="disabled">{{ __('Add Size') }}</x-ui.button>
            </div>
            @error('newSize') <x-ui.error :message="$message" /> @enderror
        </div>
    </x-ui.card>
    @endcan

    {{-- Price Management (Session 1.8) --}}
    <x-ui.card title="{{ __('Pricing') }}" class="mt-6">
        <livewire:catalog.prices.price-manager :product="$product" :key="'prices-' . $product->id" />
    </x-ui.card>
</div>
