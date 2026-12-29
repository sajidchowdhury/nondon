<div>
    {{-- Page header --}}
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Edit User') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $user->display_name }} ({{ $user->username }})</p>
    </div>

    {{-- Back link --}}
    <div class="mb-4">
        <a href="{{ route('users.show', $user) }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">
            &larr; {{ __('Back to User') }}
        </a>
    </div>

    {{-- Account status panel --}}
    <x-ui.card class="mb-6">
        <div class="flex items-center justify-between flex-wrap gap-4">
            <div>
                <h3 class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Account Status') }}</h3>
                <div class="mt-1">
                    @if($user->isLocked())
                    <x-ui.badge variant="red">{{ __('Locked') }}</x-ui.badge>
                    @elseif(!$user->is_active)
                    <x-ui.badge variant="gray">{{ __('Inactive') }}</x-ui.badge>
                    @else
                    <x-ui.badge variant="emerald">{{ __('Active') }}</x-ui.badge>
                    @endif
                </div>
            </div>
            <div class="flex space-x-3">
                @if($user->isLocked())
                <button wire:click="unlock" wire:loading.attr="disabled"
                        class="px-3 py-1.5 bg-amber-600 hover:bg-amber-700 text-white text-sm font-medium rounded-md disabled:opacity-50">
                    {{ __('Unlock Account') }}
                </button>
                @endif
                @if($user->is_active)
                <button type="button" wire:loading.attr="disabled"
                        @click="$dispatch('confirm', { id: 'user-deactivate', title: {{ Js::from(__('Deactivate user')) }}, message: {{ Js::from(__('Are you sure you want to deactivate this user?')) }}, confirmText: {{ Js::from(__('Deactivate')) }} })"
                        class="px-3 py-1.5 bg-red-600 hover:bg-red-700 text-white text-sm font-medium rounded-md disabled:opacity-50">
                    {{ __('Deactivate') }}
                </button>
                <span x-data @confirm-yes.window="$event.detail.id === 'user-deactivate' && $wire.deactivate()" class="hidden" aria-hidden="true"></span>
                @else
                <button wire:click="activate" wire:loading.attr="disabled"
                        class="px-3 py-1.5 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md disabled:opacity-50">
                    {{ __('Activate') }}
                </button>
                @endif
            </div>
        </div>
    </x-ui.card>

    {{-- Edit form --}}
    <x-ui.card>
        <form wire:submit="update" class="space-y-6">
            {{-- Username --}}
            <x-ui.field label="{{ __('Username') }} *" name="username">
                <x-ui.input id="username" wire:model="username" type="text" class="mt-1" />
            </x-ui.field>

            {{-- Full Name --}}
            <x-ui.field label="{{ __('Full Name') }} *" name="full_name">
                <x-ui.input id="full_name" wire:model="full_name" type="text" class="mt-1" />
            </x-ui.field>

            {{-- Email --}}
            <x-ui.field label="{{ __('Email') }}" name="email">
                <x-ui.input id="email" wire:model="email" type="email" class="mt-1" />
            </x-ui.field>

            {{-- Branch assignment --}}
            @unless($is_online_channel)
            <x-ui.field label="{{ __('Assigned Branch') }} *" name="assigned_branch_id">
                <x-ui.select id="assigned_branch_id" wire:model="assigned_branch_id" class="mt-1">
                    <option value="">{{ __('Select a branch') }}</option>
                    @foreach($branches as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->code }} — {{ $branch->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            @endunless

            {{-- Submit --}}
            <div class="flex justify-end space-x-3 pt-4 border-t border-gray-200 dark:border-gray-700">
                <a href="{{ route('users.show', $user) }}" wire:navigate
                   class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md shadow-sm text-sm font-medium text-gray-700 dark:text-gray-300 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700">
                    {{ __('Cancel') }}
                </a>
                <x-ui.button type="submit" wire:loading.attr="disabled">
                    <span wire:loading.remove>{{ __('Save Changes') }}</span>
                    <span wire:loading>{{ __('Saving...') }}</span>
                </x-ui.button>
            </div>
        </form>
    </x-ui.card>

    {{-- Password reset section --}}
    <x-ui.card class="mt-6">
        <div class="flex items-center justify-between mb-4">
            <div>
                <h3 class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Password Reset') }}</h3>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Admin can reset the user password. User will be forced to change it on next login.') }}</p>
            </div>
            <x-ui.button variant="secondary" size="sm" wire:click="$toggle('show_password_reset')">
                {{ $show_password_reset ? __('Cancel') : __('Reset Password') }}
            </x-ui.button>
        </div>

        @if($show_password_reset)
        <form wire:submit="resetPassword" class="space-y-4">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <x-ui.field label="{{ __('New Password') }} *" name="new_password">
                    <x-ui.input id="new_password" wire:model="new_password" type="password" class="mt-1" />
                </x-ui.field>
                <x-ui.field label="{{ __('Confirm Password') }} *" name="new_password_confirmation">
                    <x-ui.input id="new_password_confirmation" wire:model="new_password_confirmation" type="password" class="mt-1" />
                </x-ui.field>
            </div>
            <div class="flex justify-end">
                <x-ui.button type="submit" wire:loading.attr="disabled">
                    <span wire:loading.remove>{{ __('Reset Password') }}</span>
                    <span wire:loading>{{ __('Resetting...') }}</span>
                </x-ui.button>
            </div>
        </form>
        @endif
    </x-ui.card>

    {{-- Role Assignment (Session 1.2) --}}
    @can('assignRoles', $user)
    <x-ui.card title="{{ __('Role Assignment') }}" class="mt-6">
        <p class="text-sm text-gray-500 dark:text-gray-400 mb-4">{{ __('All roles can sell. Supervision/admin is an additional permission layer. Assign or remove roles, and set the active role for this user\'s session.') }}</p>
        <livewire:identity.roles.role-assignment :user="$user" :key="'roles-' . $user->id" />
    </x-ui.card>

    {{-- Permission Overrides (Session 1.2) --}}
    <x-ui.card title="{{ __('Permission Overrides') }}" class="mt-6">
        <p class="text-sm text-gray-500 dark:text-gray-400 mb-4">{{ __('Grant or revoke specific permissions for this user, in addition to or overriding their role permissions. Admin-only permissions cannot be granted to non-admin users.') }}</p>
        <livewire:identity.roles.permission-override :user="$user" :key="'perms-' . $user->id" />
    </x-ui.card>
    @endcan

    {{-- Branded confirm modal (kit): opened via $dispatch('confirm', …) from the Deactivate button; the
         affirmative listener invokes the same Livewire action the native wire:confirm gated before.
         NOTE: the embedded role-assignment child keeps its native wire:confirm — the kit confirm listens
         on the window event, so a second instance on this page would double-open (documented in the
         scope E tracker; same composition constraint as the permission-matrix toggle blocker). --}}
    <x-ui.confirm />
</div>
