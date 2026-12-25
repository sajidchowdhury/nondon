<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Branches') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Manage business branches and stock locations.') }}</p>
        </div>
        @can('create', \App\Modules\Organization\Models\Branch::class)
        <a href="{{ route('branches.create') }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
            {{ __('Add Branch') }}
        </a>
        @endcan
    </div>

    {{-- Filters --}}
    <x-ui.card class="mb-6">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Search') }}" class="w-full sm:flex-1 sm:min-w-52">
                <x-ui.input wire:model.live.debounce.300ms="search" type="text" placeholder="{{ __('Code or name') }}" />
            </x-ui.field>
            <x-ui.field label="{{ __('Type') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="typeFilter">
                    <option value="">{{ __('All Types') }}</option>
                    <option value="main">{{ __('Main Branch') }}</option>
                    <option value="physical">{{ __('Physical Branch') }}</option>
                    <option value="online">{{ __('Online Channel') }}</option>
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Status') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="statusFilter">
                    <option value="">{{ __('All Statuses') }}</option>
                    <option value="active">{{ __('Active') }}</option>
                    <option value="inactive">{{ __('Inactive') }}</option>
                </x-ui.select>
            </x-ui.field>
        </x-ui.filter-bar>
        @if($search || $typeFilter || $statusFilter)
        <div class="mt-3"><x-ui.button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-ui.button></div>
        @endif
    </x-ui.card>

    {{-- Table --}}
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Code') }}" />
                    <x-ui.table.th label="{{ __('Name') }}" />
                    <x-ui.table.th label="{{ __('Type') }}" />
                    <x-ui.table.th label="{{ __('Users') }}" numeric />
                    <x-ui.table.th label="{{ __('Status') }}" />
                    <x-ui.table.th label="{{ __('Actions') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($branches as $branch)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">{{ $branch->code }}</x-ui.table.td>
                    <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $branch->name }}</x-ui.table.td>
                    <x-ui.table.td>
                        @php
                            $typeVariant = $branch->is_online_channel ? 'emerald' : 'gray';
                        @endphp
                        <x-ui.badge :variant="$typeVariant" :dot="$branch->is_online_channel">{{ $branch->type_label }}</x-ui.badge>
                    </x-ui.table.td>
                    <x-ui.table.td>{{ $branch->users_count ?? 0 }}</x-ui.table.td>
                    <x-ui.table.td>
                        @if($branch->is_active)
                        <x-ui.badge variant="emerald">{{ __('Active') }}</x-ui.badge>
                        @else
                        <x-ui.badge variant="gray">{{ __('Inactive') }}</x-ui.badge>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.row-actions>
                        @can('update', $branch)
                        <a href="{{ route('branches.edit', $branch) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('Edit') }}</a>
                        @endcan
                    </x-ui.table.row-actions>
                </tr>
                @empty
                <x-ui.table.empty message="{{ __('No branches found.') }}" colspan="6" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="6" />
        </x-ui.table.table>
        @if($branches->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $branches->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
