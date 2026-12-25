<div>
    {{-- Page header --}}
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('User Management') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Manage system users, their roles, and branch assignments.') }}</p>
        </div>
        @can('create', \App\Modules\Identity\Models\User::class)
        <a href="{{ route('users.create') }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm transition">
            <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/>
            </svg>
            {{ __('Add User') }}
        </a>
        @endcan
    </div>

    {{-- Filters --}}
    <x-ui.card class="mb-6">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Search') }}" class="w-full sm:flex-1 sm:min-w-52">
                <x-ui.input
                    wire:model.live.debounce.300ms="search"
                    type="text"
                    placeholder="{{ __('Username, name, or email') }}"
                />
            </x-ui.field>

            <x-ui.field label="{{ __('Branch') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="branchFilter">
                    <option value="">{{ __('All Branches') }}</option>
                    @foreach($branches as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->code }} — {{ $branch->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>

            <x-ui.field label="{{ __('Role') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="roleFilter">
                    <option value="">{{ __('All Roles') }}</option>
                    @foreach($roles as $role)
                    <option value="{{ $role->name }}">{{ $role->display_name ?? $role->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>

            <x-ui.field label="{{ __('Status') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="statusFilter">
                    <option value="">{{ __('All Statuses') }}</option>
                    <option value="active">{{ __('Active') }}</option>
                    <option value="inactive">{{ __('Inactive') }}</option>
                    <option value="locked">{{ __('Locked') }}</option>
                </x-ui.select>
            </x-ui.field>
        </x-ui.filter-bar>

        @if($search || $branchFilter || $roleFilter || $statusFilter)
        <div class="mt-3">
            <x-ui.button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-ui.button>
        </div>
        @endif
    </x-ui.card>

    {{-- User table --}}
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('User') }}" />
                    <x-ui.table.th label="{{ __('Branch') }}" />
                    <x-ui.table.th label="{{ __('Roles') }}" />
                    <x-ui.table.th label="{{ __('Status') }}" />
                    <x-ui.table.th label="{{ __('Last Login') }}" />
                    <x-ui.table.th label="{{ __('Actions') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($users as $user)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="text-gray-900! dark:text-white!">
                        <div class="text-sm font-medium">{{ $user->display_name }}</div>
                        <div class="text-sm text-gray-500 dark:text-gray-400">{{ $user->username }}</div>
                    </x-ui.table.td>
                    <x-ui.table.td>
                        @if($user->assignedBranch)
                        <span class="text-gray-900! dark:text-white!">{{ $user->assignedBranch->code }}</span>
                        <span class="ml-1">{{ $user->assignedBranch->name }}</span>
                        @else
                        <span class="text-gray-400 dark:text-gray-500">{{ __('N/A') }}</span>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.td>
                        @foreach($user->roles as $role)
                        <x-ui.badge variant="emerald" class="mr-1">{{ $role->display_name ?? $role->name }}</x-ui.badge>
                        @endforeach
                    </x-ui.table.td>
                    <x-ui.table.td>
                        @if($user->isLocked())
                        <x-ui.badge variant="red">{{ __('Locked') }}</x-ui.badge>
                        @elseif(!$user->is_active)
                        <x-ui.badge variant="gray">{{ __('Inactive') }}</x-ui.badge>
                        @else
                        <x-ui.badge variant="emerald">{{ __('Active') }}</x-ui.badge>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.td>{{ $user->last_login_at?->format('M d, Y H:i') ?? __('Never') }}</x-ui.table.td>
                    <x-ui.table.row-actions>
                        <a href="{{ route('users.show', $user) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 mr-3">{{ __('View') }}</a>
                        @can('update', $user)
                        <a href="{{ route('users.edit', $user) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('Edit') }}</a>
                        @endcan
                    </x-ui.table.row-actions>
                </tr>
                @empty
                <x-ui.table.empty message="{{ __('No users found.') }}" colspan="6" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="6" />
        </x-ui.table.table>

        {{-- Pagination --}}
        @if($users->hasPages())
        <div class="border-t border-border px-5 py-3">
            {{ $users->links() }}
        </div>
        @endif
    </x-ui.table.wrapper>
</div>
