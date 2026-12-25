<div>
    {{-- Page header --}}
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Change Password') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Change your password. You will need to enter your current password for verification.') }}</p>
    </div>

    {{-- Form --}}
    <x-ui.card class="max-w-2xl">
        <form wire:submit="change" class="space-y-6">
            {{-- Current password --}}
            <x-ui.field label="{{ __('Current Password') }} *" name="current_password">
                <x-ui.input
                    id="current_password"
                    wire:model="current_password"
                    type="password"
                    autocomplete="current-password"
                    class="mt-1"
                />
            </x-ui.field>

            {{-- Divider --}}
            <div class="border-t border-gray-200 dark:border-gray-700 pt-6">
                <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-4">{{ __('New Password') }}</h3>
            </div>

            {{-- New password --}}
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <x-ui.field label="{{ __('New Password') }} *" name="password">
                    <x-ui.input
                        id="password"
                        wire:model="password"
                        type="password"
                        autocomplete="new-password"
                        class="mt-1"
                    />
                </x-ui.field>
                <x-ui.field label="{{ __('Confirm Password') }} *" name="password_confirmation">
                    <x-ui.input
                        id="password_confirmation"
                        wire:model="password_confirmation"
                        type="password"
                        autocomplete="new-password"
                        class="mt-1"
                    />
                </x-ui.field>
            </div>

            {{-- Password requirements --}}
            <div class="bg-amber-50 dark:bg-amber-950/50 rounded-md p-4">
                <h4 class="text-sm font-medium text-amber-800 dark:text-amber-200 mb-2">{{ __('Password Requirements') }}</h4>
                <ul class="text-sm text-amber-700 dark:text-amber-300 space-y-1">
                    <li>- {{ __('Minimum 8 characters') }}</li>
                    <li>- {{ __('Must contain at least one letter and one number') }}</li>
                    <li>- {{ __('Cannot be the same as your current password') }}</li>
                    <li>- {{ __('Cannot be a commonly-used weak password') }}</li>
                </ul>
            </div>

            {{-- Submit --}}
            <div class="flex justify-end space-x-3 pt-4 border-t border-gray-200 dark:border-gray-700">
                <a href="{{ route('dashboard') }}" wire:navigate
                   class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md shadow-sm text-sm font-medium text-gray-700 dark:text-gray-300 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700">
                    {{ __('Cancel') }}
                </a>
                <x-ui.button type="submit" wire:loading.attr="disabled">
                    <span wire:loading.remove>{{ __('Change Password') }}</span>
                    <span wire:loading>{{ __('Changing...') }}</span>
                </x-ui.button>
            </div>
        </form>
    </x-ui.card>
</div>
