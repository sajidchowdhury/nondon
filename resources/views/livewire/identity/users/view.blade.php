<div>
    {{-- Page header --}}
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ $user->display_name }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $user->username }}</p>
        </div>
        @can('update', $user)
        <a href="{{ route('users.edit', $user) }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
            {{ __('Edit User') }}
        </a>
        @endcan
    </div>

    {{-- Back link --}}
    <div class="mb-4">
        <a href="{{ route('users.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">
            &larr; {{ __('Back to Users') }}
        </a>
    </div>

    {{-- User details --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {{-- Profile --}}
        <x-ui.card>
            <h3 class="text-lg font-medium text-gray-900 dark:text-white mb-4">{{ __('Profile') }}</h3>
            <dl class="space-y-3">
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Username') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $user->username }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Full Name') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $user->full_name }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Email') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $user->email ?? __('N/A') }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Branch') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">
                        @if($user->assignedBranch)
                        {{ $user->assignedBranch->code }} — {{ $user->assignedBranch->name }}
                        @else
                        {{ __('N/A') }}
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Roles') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">
                        @foreach($user->roles as $role)
                        <x-ui.badge variant="emerald" class="mr-1">{{ $role->display_name ?? $role->name }}</x-ui.badge>
                        @endforeach
                    </dd>
                </div>
            </dl>
        </x-ui.card>

        {{-- Account status --}}
        <x-ui.card>
            <h3 class="text-lg font-medium text-gray-900 dark:text-white mb-4">{{ __('Account Status') }}</h3>
            <dl class="space-y-3">
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Status') }}</dt>
                    <dd class="text-sm">
                        @if($user->isLocked())
                        <x-ui.badge variant="red">{{ __('Locked') }}</x-ui.badge>
                        @elseif(!$user->is_active)
                        <x-ui.badge variant="gray">{{ __('Inactive') }}</x-ui.badge>
                        @else
                        <x-ui.badge variant="emerald">{{ __('Active') }}</x-ui.badge>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Last Login') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $user->last_login_at?->format('M d, Y H:i:s') ?? __('Never') }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Last Login IP') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $user->last_login_ip ?? __('N/A') }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Password Changed') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $user->password_changed_at?->format('M d, Y H:i') ?? __('N/A') }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Failed Login Attempts') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $user->failed_login_attempts }}</dd>
                </div>
                @if($user->isLocked())
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Locked At') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $user->locked_at?->format('M d, Y H:i:s') }}</dd>
                </div>
                @endif
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Created') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $user->created_at->format('M d, Y H:i') }}</dd>
                </div>
            </dl>
        </x-ui.card>
    </div>

    {{-- Login history --}}
    <x-ui.table.wrapper class="mt-6" title="{{ __('Recent Login Activity') }}">
        @if($loginAttempts->isNotEmpty())
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Time') }}" />
                    <x-ui.table.th label="{{ __('IP Address') }}" />
                    <x-ui.table.th label="{{ __('Result') }}" />
                    <x-ui.table.th label="{{ __('Reason') }}" />
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @foreach($loginAttempts as $attempt)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $attempt->attempted_at->format('M d, Y H:i:s') }}</x-ui.table.td>
                    <x-ui.table.td>{{ $attempt->ip_address ?? __('N/A') }}</x-ui.table.td>
                    <x-ui.table.td>
                        @if($attempt->success)
                        <x-ui.badge variant="emerald">{{ __('Success') }}</x-ui.badge>
                        @else
                        <x-ui.badge variant="red">{{ __('Failed') }}</x-ui.badge>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.td>{{ $attempt->failure_reason ?? __('') }}</x-ui.table.td>
                </tr>
                @endforeach
            </tbody>
        </x-ui.table.table>
        @else
        <div class="px-5 py-8">
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No login activity recorded.') }}</p>
        </div>
        @endif
    </x-ui.table.wrapper>
</div>
