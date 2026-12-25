<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Create Product') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Add a new product/design to the catalog.') }}</p>
    </div>
    <div class="mb-4"><a href="{{ route('products.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-300">&larr; {{ __('Back to Products') }}</a></div>

    <x-ui.card class="max-w-2xl">
        <form wire:submit="create" class="space-y-6">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <x-ui.field label="{{ __('Code') }} *" name="code">
                    <x-ui.input wire:model="code" type="text" class="mt-1" />
                </x-ui.field>
                <x-ui.field label="{{ __('Category') }}" name="category">
                    <x-ui.input wire:model="category" type="text" list="categories" class="mt-1" />
                    <datalist id="categories"></datalist>
                </x-ui.field>
            </div>
            <x-ui.field label="{{ __('Name') }} *" name="name">
                <x-ui.input wire:model="name" type="text" class="mt-1" />
            </x-ui.field>
            <x-ui.field label="{{ __('Description') }}" name="description">
                <x-ui.textarea wire:model="description" rows="3" class="mt-1"></x-ui.textarea>
            </x-ui.field>

            {{-- Sizes --}}
            <div>
                <x-ui.label class="mb-2">{{ __('Sizes') }}</x-ui.label>
                <div class="flex items-center space-x-2 mb-3">
                    <x-ui.input wire:model="newSize" type="text" placeholder="{{ __('e.g., 32, 34, 36') }}" class="flex-1" wire:keydown.enter.prevent="addSize" />
                    <x-ui.button variant="secondary" type="button" wire:click="addSize">{{ __('Add') }}</x-ui.button>
                </div>
                @if(!empty($sizes))
                <div class="flex flex-wrap gap-2">
                    @foreach($sizes as $index => $size)
                    <span class="inline-flex items-center px-3 py-1 rounded-full text-sm bg-emerald-100 dark:bg-emerald-900 text-emerald-800 dark:text-emerald-200">
                        {{ $size }}
                        <button type="button" wire:click="removeSize({{ $index }})" class="ml-2 text-emerald-600 hover:text-emerald-900">&times;</button>
                    </span>
                    @endforeach
                </div>
                @endif
            </div>

            <div class="flex justify-end space-x-3 pt-4 border-t border-gray-200 dark:border-gray-700">
                <a href="{{ route('products.index') }}" wire:navigate class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">{{ __('Cancel') }}</a>
                <x-ui.button type="submit" wire:loading.attr="disabled">
                    <span wire:loading.remove>{{ __('Create Product') }}</span>
                    <span wire:loading>{{ __('Creating...') }}</span>
                </x-ui.button>
            </div>
        </form>
    </x-ui.card>
</div>
