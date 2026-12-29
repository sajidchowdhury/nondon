<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Edit Branch') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $branch->display_name }}</p>
        </div>
        <div class="flex space-x-3 mt-4 sm:mt-0">
            @if($branch->is_active)
            <button type="button" wire:loading.attr="disabled"
                    @click="$dispatch('confirm', { id: 'branch-deactivate', title: {{ Js::from(__('Deactivate branch')) }}, message: {{ Js::from(__('Deactivate this branch?')) }}, confirmText: {{ Js::from(__('Deactivate')) }} })"
                    class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                {{ __('Deactivate') }}
            </button>
            <span x-data @confirm-yes.window="$event.detail.id === 'branch-deactivate' && $wire.deactivate()" class="hidden" aria-hidden="true"></span>
            @else
            <button wire:click="activate" wire:loading.attr="disabled"
                    class="px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                {{ __('Activate') }}
            </button>
            @endif
        </div>
    </div>
    <div class="mb-4"><a href="{{ route('branches.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-300">&larr; {{ __('Back to Branches') }}</a></div>
    @error('is_active') <x-ui.error :message="$message" /> @enderror

    {{-- Branch details form --}}
    <x-ui.card class="max-w-2xl">
        <form wire:submit="update" class="space-y-6">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <x-ui.field label="{{ __('Code') }} *" name="code">
                    <x-ui.input wire:model="code" type="text" class="mt-1" />
                </x-ui.field>
                <x-ui.field label="{{ __('Name') }} *" name="name">
                    <x-ui.input wire:model="name" type="text" class="mt-1" />
                </x-ui.field>
            </div>
            <x-ui.field label="{{ __('Type') }}" name="type">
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
                    <span wire:loading.remove>{{ __('Save Changes') }}</span>
                    <span wire:loading>{{ __('Saving...') }}</span>
                </x-ui.button>
            </div>
        </form>
    </x-ui.card>

    {{-- Stock locations --}}
    @can('manageStockLocations', $branch)
    <x-ui.card title="{{ __('Stock Locations') }}" class="mt-6">
        {{-- Existing locations --}}
        @if($stockLocations->isNotEmpty())
        <div class="space-y-2 mb-6">
            @foreach($stockLocations as $location)
            <div class="flex items-center justify-between p-3 bg-gray-50 dark:bg-gray-700 rounded-md">
                <div>
                    <span class="text-sm font-medium text-gray-900 dark:text-white">{{ $location->code }} — {{ $location->name }}</span>
                    <span class="ml-2 text-xs text-gray-500 dark:text-gray-400">{{ $location->type_label }}</span>
                    @if(!$location->is_active)
                    <x-ui.badge variant="gray">{{ __('Inactive') }}</x-ui.badge>
                    @endif
                </div>
                @if($location->is_active)
                <button wire:click="deactivateLocation({{ $location->id }})" class="text-sm text-red-600 hover:text-red-900">{{ __('Deactivate') }}</button>
                @endif
            </div>
            @endforeach
        </div>
        @endif

        {{-- Add location form --}}
        <div class="border-t border-gray-200 dark:border-gray-700 pt-4">
            <h4 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-3">{{ __('Add Stock Location') }}</h4>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <x-ui.field label="{{ __('Code') }}" name="locationCode">
                    <x-ui.input wire:model="locationCode" type="text" class="mt-1" />
                </x-ui.field>
                <x-ui.field label="{{ __('Name') }}" name="locationName">
                    <x-ui.input wire:model="locationName" type="text" class="mt-1" />
                </x-ui.field>
                <x-ui.field label="{{ __('Type') }}" name="locationType">
                    <x-ui.select wire:model="locationType" class="mt-1">
                        @foreach(\App\Modules\Organization\Models\StockLocation::TYPES as $value => $label)
                        <option value="{{ $value }}">{{ __($label) }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
            </div>
            <div class="mt-4">
                <x-ui.button wire:click="addStockLocation" wire:loading.attr="disabled">
                    <span wire:loading.remove>{{ __('Add Location') }}</span>
                    <span wire:loading>{{ __('Adding...') }}</span>
                </x-ui.button>
            </div>
        </div>
    </x-ui.card>
    @endcan

    {{-- Branded confirm modal (kit): opened via $dispatch('confirm', …) from the Deactivate button; the affirmative listener invokes the same Livewire action the native wire:confirm gated before. --}}
    <x-ui.confirm />
</div>
