<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Edit Supplier') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $supplier->display_name }}</p>
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-green-50 dark:bg-green-900 p-4">
        <p class="text-sm text-green-800 dark:text-green-200">{{ session('success') }}</p>
    </div>
    @endif

    <form wire:submit="update" class="space-y-6">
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

        <x-ui.card title="{{ __('Status') }}">
            <div class="flex items-center gap-3">
                @if($supplier->is_active)
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200">{{ __('Active') }}</span>
                <button wire:click="deactivate" wire:loading.attr="disabled" onclick="return confirm('{{ __('Deactivate this supplier?') }}')"
                        class="px-3 py-1.5 text-sm border border-gray-300 dark:border-gray-600 rounded-md text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700 disabled:opacity-50">
                    {{ __('Deactivate') }}
                </button>
                @else
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200">{{ __('Inactive') }}</span>
                <button wire:click="activate" wire:loading.attr="disabled"
                        class="px-3 py-1.5 text-sm bg-emerald-600 hover:bg-emerald-700 text-white rounded-md disabled:opacity-50">
                    {{ __('Activate') }}
                </button>
                @endif
            </div>
        </x-ui.card>

        <div class="flex justify-end space-x-3">
            <a href="{{ route('suppliers.show', $supplier) }}" wire:navigate
               class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md shadow-sm text-sm font-medium text-gray-700 dark:text-gray-300 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('Cancel') }}
            </a>
            <x-ui.button type="submit" wire:loading.attr="disabled">
                <span wire:loading.remove>{{ __('Save Changes') }}</span>
                <span wire:loading>{{ __('Saving...') }}</span>
            </x-ui.button>
        </div>
    </form>
</div>
