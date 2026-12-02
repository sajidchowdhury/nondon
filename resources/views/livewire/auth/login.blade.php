<form wire:submit="login" class="space-y-5">
    <x-ui.field label="{{ __('Username') }}" name="username">
        <x-ui.input
            id="username"
            wire:model="username"
            type="text"
            autocomplete="username"
            required
            autofocus
        />
    </x-ui.field>

    <x-ui.field label="{{ __('Password') }}" name="password">
        <x-ui.input
            id="password"
            wire:model="password"
            type="password"
            autocomplete="current-password"
            required
        />
    </x-ui.field>

    <div class="flex items-center justify-between">
        <label class="flex items-center gap-2">
            <input
                id="remember"
                wire:model="remember"
                type="checkbox"
                class="size-4 rounded border-gray-300 accent-brand-600 dark:border-gray-600 focus-visible:ring-2 focus-visible:ring-brand-500"
            >
            <span class="text-sm text-gray-700 dark:text-gray-300">
                {{ __('Remember me') }}
            </span>
        </label>
    </div>

    <x-ui.button type="submit" class="w-full" wire:loading.attr="disabled">
        <span wire:loading.remove>{{ __('Sign in') }}</span>
        <span wire:loading>{{ __('Signing in...') }}</span>
    </x-ui.button>

    <p class="text-center text-xs text-gray-500 dark:text-gray-400">
        {{ __('Five failed attempts will lock the account.') }}
    </p>
</form>
