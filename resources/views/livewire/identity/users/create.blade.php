<div>
    {{-- Page header --}}
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Create User') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Add a new user to the system.') }}</p>
    </div>

    {{-- Back link --}}
    <div class="mb-4">
        <a href="{{ route('users.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">
            &larr; {{ __('Back to Users') }}
        </a>
    </div>

    {{-- Form --}}
    <x-ui.card>
        <form wire:submit="create" class="space-y-6">
            {{-- Username --}}
            <x-ui.field label="{{ __('Username') }} *" name="username">
                <x-ui.input
                    id="username"
                    wire:model="username"
                    type="text"
                    class="mt-1"
                />
            </x-ui.field>

            {{-- Full Name --}}
            <x-ui.field label="{{ __('Full Name') }} *" name="full_name">
                <x-ui.input
                    id="full_name"
                    wire:model="full_name"
                    type="text"
                    class="mt-1"
                />
            </x-ui.field>

            {{-- Email --}}
            <x-ui.field label="{{ __('Email') }}" name="email">
                <x-ui.input
                    id="email"
                    wire:model="email"
                    type="email"
                    class="mt-1"
                />
            </x-ui.field>

            {{-- Password --}}
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <x-ui.field label="{{ __('Password') }} *" name="password">
                    <x-ui.input
                        id="password"
                        wire:model="password"
                        type="password"
                        class="mt-1"
                    />
                </x-ui.field>
                <x-ui.field label="{{ __('Confirm Password') }} *" name="password_confirmation">
                    <x-ui.input
                        id="password_confirmation"
                        wire:model="password_confirmation"
                        type="password"
                        class="mt-1"
                    />
                </x-ui.field>
            </div>

            {{-- Force password change --}}
            <div class="flex items-center">
                <x-ui.checkbox id="force_password_change" wire:model="force_password_change" />
                <label for="force_password_change" class="ml-2 block text-sm text-gray-700 dark:text-gray-300">
                    {{ __('Force password change on next login') }}
                </label>
            </div>

            {{-- Online channel toggle --}}
            <div class="flex items-center">
                <x-ui.checkbox id="is_online_channel" wire:model="is_online_channel" />
                <label for="is_online_channel" class="ml-2 block text-sm text-gray-700 dark:text-gray-300">
                    {{ __('Online Sales Team member (not a physical branch employee)') }}
                </label>
            </div>

            {{-- Branch assignment --}}
            @unless($is_online_channel)
            <x-ui.field label="{{ __('Assigned Branch') }} *" name="assigned_branch_id">
                <x-ui.select
                    id="assigned_branch_id"
                    wire:model="assigned_branch_id"
                    class="mt-1"
                >
                    <option value="">{{ __('Select a branch') }}</option>
                    @foreach($branches as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->code }} — {{ $branch->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            @else
            <div>
                <x-ui.label>{{ __('Channel') }}</x-ui.label>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                    {{ $onlineBranch?->name ?? __('Online Sales Channel') }}
                </p>
            </div>
            @endunless

            {{-- Roles --}}
            <div>
                <x-ui.label class="mb-2">{{ __('Roles') }}</x-ui.label>
                <p class="text-sm text-gray-500 dark:text-gray-400 mb-3">{{ __('All roles can sell. Supervision/admin is an additional permission layer.') }}</p>
                <div class="space-y-2">
                    @foreach($roles as $role)
                    <label class="flex items-start space-x-3">
                        <x-ui.checkbox
                            class="mt-1"
                            wire:model="selectedRoles"
                            value="{{ $role->name }}"
                        />
                        <div>
                            <span class="block text-sm font-medium text-gray-900 dark:text-white">{{ $role->display_name ?? $role->name }}</span>
                            <span class="block text-sm text-gray-500 dark:text-gray-400">{{ $role->description ?? '' }}</span>
                        </div>
                    </label>
                    @endforeach
                </div>
            </div>

            {{-- Submit --}}
            <div class="flex justify-end space-x-3 pt-4 border-t border-gray-200 dark:border-gray-700">
                <a href="{{ route('users.index') }}" wire:navigate
                   class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md shadow-sm text-sm font-medium text-gray-700 dark:text-gray-300 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700">
                    {{ __('Cancel') }}
                </a>
                <x-ui.button type="submit" wire:loading.attr="disabled">
                    <span wire:loading.remove>{{ __('Create User') }}</span>
                    <span wire:loading>{{ __('Creating...') }}</span>
                </x-ui.button>
            </div>
        </form>
    </x-ui.card>
</div>
