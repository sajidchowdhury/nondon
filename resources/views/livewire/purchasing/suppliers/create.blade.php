<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Add Supplier') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Create a new supplier record.') }}</p>
    </div>

    <form wire:submit="create" class="space-y-6">
        <x-ui.card>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <x-ui.field label="{{ __('Supplier Code') }} *" name="code">
                    <x-ui.input wire:model.blur="code" type="text" maxlength="50" />
                </x-ui.field>
                <x-ui.field label="{{ __('Supplier Name') }} *" name="name">
                    <x-ui.input wire:model.blur="name" type="text" maxlength="255" />
                </x-ui.field>
                <x-ui.field label="{{ __('Contact Person') }}" name="contact_person">
                    <x-ui.input wire:model.blur="contact_person" type="text" maxlength="255" />
                </x-ui.field>
                <x-ui.field label="{{ __('Phone') }}" name="phone">
                    <x-ui.input wire:model.blur="phone" type="text" maxlength="50" />
                </x-ui.field>
                <x-ui.field label="{{ __('Email') }}" name="email">
                    <x-ui.input wire:model.blur="email" type="email" maxlength="255" />
                </x-ui.field>
                <div class="md:col-span-2">
                    <x-ui.field label="{{ __('Address') }}" name="address">
                        <x-ui.textarea wire:model.blur="address" rows="2" maxlength="1000"></x-ui.textarea>
                    </x-ui.field>
                </div>
            </div>
        </x-ui.card>

        <div class="flex justify-end space-x-3">
            <a href="{{ route('suppliers.index') }}" wire:navigate
               class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md shadow-sm text-sm font-medium text-gray-700 dark:text-gray-300 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('Cancel') }}
            </a>
            <x-ui.button type="submit" wire:loading.attr="disabled">
                <span wire:loading.remove>{{ __('Create Supplier') }}</span>
                <span wire:loading>{{ __('Saving...') }}</span>
            </x-ui.button>
        </div>
    </form>
</div>
