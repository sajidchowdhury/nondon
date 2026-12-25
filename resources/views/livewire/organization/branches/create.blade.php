<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Create Branch') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Add a new branch to the system.') }}</p>
    </div>
    <div class="mb-4">
        <a href="{{ route('branches.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-300">&larr; {{ __('Back to Branches') }}</a>
    </div>

    <x-ui.card class="max-w-2xl">
        <form wire:submit="create" class="space-y-6">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <x-ui.field label="{{ __('Code') }} *" name="code">
                    <x-ui.input wire:model="code" type="text" class="mt-1" />
                </x-ui.field>
                <x-ui.field label="{{ __('Name') }} *" name="name">
                    <x-ui.input wire:model="name" type="text" class="mt-1" />
                </x-ui.field>
            </div>
            <x-ui.field label="{{ __('Type') }} *" name="type">
                <x-ui.select wire:model="type" class="mt-1">
                    <option value="physical">{{ __('Physical Branch') }}</option>
                    <option value="main">{{ __('Main Branch') }}</option>
                    <option value="online">{{ __('Online Channel') }}</option>
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Address') }}" name="address">
                <x-ui.textarea wire:model="address" rows="2" class="mt-1"></x-ui.textarea>
            </x-ui.field>
            <x-ui.field label="{{ __('Phone') }}" name="phone">
                <x-ui.input wire:model="phone" type="text" class="mt-1" />
            </x-ui.field>
            <div class="flex justify-end space-x-3 pt-4 border-t border-gray-200 dark:border-gray-700">
                <a href="{{ route('branches.index') }}" wire:navigate class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">{{ __('Cancel') }}</a>
                <x-ui.button type="submit" wire:loading.attr="disabled">
                    <span wire:loading.remove>{{ __('Create Branch') }}</span>
                    <span wire:loading>{{ __('Creating...') }}</span>
                </x-ui.button>
            </div>
        </form>
    </x-ui.card>
</div>
