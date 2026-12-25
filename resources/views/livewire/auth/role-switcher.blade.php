<div class="space-y-6">
    <div>
        <h2 class="text-xl font-bold text-gray-900 dark:text-white">
            {{ __('Select Active Role') }}
        </h2>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            {{ __('You have multiple roles assigned. Select the role you want to work with for this session.') }}
        </p>
    </div>

    <form wire:submit="switchRole" class="space-y-4">
        @foreach($roles as $role)
        <label class="flex items-start space-x-3 p-4 border border-gray-300 dark:border-gray-600 rounded-md hover:bg-gray-50 dark:hover:bg-gray-700 cursor-pointer">
            <x-ui.radio wire:model="selectedRoleId" value="{{ $role->id }}" class="mt-1" />
            <div class="flex-1">
                <span class="block text-sm font-medium text-gray-900 dark:text-white">
                    {{ $role->display_name ?? $role->name }}
                </span>
                <span class="block text-sm text-gray-500 dark:text-gray-400">
                    {{ $role->description ?? __('No description available') }}
                </span>
            </div>
        </label>
        @endforeach

        @error('selectedRoleId')
            <x-ui.error :message="$message" />
        @enderror

        <div>
            <x-ui.button type="submit" wire:loading.attr="disabled" class="w-full">
                <span wire:loading.remove>{{ __('Continue') }}</span>
                <span wire:loading>{{ __('Switching...') }}</span>
            </x-ui.button>
        </div>
    </form>
</div>
