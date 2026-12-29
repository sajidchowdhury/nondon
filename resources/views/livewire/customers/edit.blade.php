<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Edit Customer') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $customer->display_name }}</p>
    </div>

    <form wire:submit="save" class="space-y-6">
        <x-ui.card>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <x-ui.field label="{{ __('Phone') }} *" name="phone">
                    <x-ui.input wire:model.blur="phone" type="text" maxlength="50" />
                </x-ui.field>
                <x-ui.field label="{{ __('Name') }}" name="name">
                    <x-ui.input wire:model.blur="name" type="text" maxlength="255" />
                </x-ui.field>
                <div class="md:col-span-2">
                    <x-ui.field label="{{ __('Address') }}" name="address">
                        <x-ui.textarea wire:model.blur="address" rows="2" maxlength="1000"></x-ui.textarea>
                    </x-ui.field>
                </div>
            </div>
        </x-ui.card>

        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <a href="{{ route('customers.show', $customer) }}" wire:navigate
               class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md shadow-sm text-sm font-medium text-gray-700 dark:text-gray-300 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('Cancel') }}
            </a>
            <div class="flex space-x-3">
                @if($customer->is_active)
                <button type="button" wire:loading.attr="disabled"
                        @click="$dispatch('confirm', { id: 'customer-deactivate', title: {{ Js::from(__('Deactivate customer')) }}, message: {{ Js::from(__('Deactivate this customer? They will be excluded from POS lookup.')) }}, confirmText: {{ Js::from(__('Deactivate')) }} })"
                        class="px-4 py-2 border border-red-300 dark:border-red-700 text-red-700 dark:text-red-300 text-sm font-medium rounded-md shadow-sm hover:bg-red-50 dark:hover:bg-red-900 disabled:opacity-50">
                    <span wire:loading.remove wire:target="deactivate">{{ __('Deactivate') }}</span>
                    <span wire:loading wire:target="deactivate">{{ __('Working...') }}</span>
                </button>
                <span x-data @confirm-yes.window="$event.detail.id === 'customer-deactivate' && $wire.deactivate()" class="hidden" aria-hidden="true"></span>
                @endif
                <x-ui.button type="submit" wire:loading.attr="disabled">
                    <span wire:loading.remove>{{ __('Save Changes') }}</span>
                    <span wire:loading>{{ __('Saving...') }}</span>
                </x-ui.button>
            </div>
        </div>
    </form>

    {{-- Branded confirm modal (kit): opened via $dispatch('confirm', …) from the Deactivate button; the affirmative listener invokes the same Livewire action the native wire:confirm gated before. --}}
    <x-ui.confirm />
</div>
