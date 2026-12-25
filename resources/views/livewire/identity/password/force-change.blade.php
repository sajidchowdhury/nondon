<div class="space-y-6">
    {{-- Header --}}
    <div class="text-center">
        <div class="mx-auto flex items-center justify-center h-12 w-12 rounded-full bg-amber-100 dark:bg-amber-950/50 mb-4">
            <svg class="h-6 w-6 text-amber-600 dark:text-amber-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
            </svg>
        </div>
        <h2 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Change Your Password') }}</h2>
        <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
            {{ __('For security reasons, you must change your password before continuing.') }}
        </p>
    </div>

    {{-- Form --}}
    <form wire:submit="change" class="space-y-6">
        {{-- New password --}}
        <x-ui.field label="{{ __('New Password') }} *" name="password">
            <x-ui.input
                id="password"
                wire:model="password"
                type="password"
                autocomplete="new-password"
                autofocus
                class="mt-1"
            />
        </x-ui.field>

        {{-- Confirm password --}}
        <x-ui.field label="{{ __('Confirm Password') }} *" name="password_confirmation">
            <x-ui.input
                id="password_confirmation"
                wire:model="password_confirmation"
                type="password"
                autocomplete="new-password"
                class="mt-1"
            />
        </x-ui.field>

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
        <div>
            <x-ui.button type="submit" wire:loading.attr="disabled" class="w-full">
                <span wire:loading.remove>{{ __('Change Password and Continue') }}</span>
                <span wire:loading>{{ __('Changing...') }}</span>
            </x-ui.button>
        </div>

        {{-- Logout option --}}
        <div class="text-center">
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">
                    {{ __('Logout instead') }}
                </button>
            </form>
        </div>
    </form>
</div>
