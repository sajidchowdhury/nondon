<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Suppliers') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Supplier master data for purchasing.') }}</p>
        </div>
        @can('create', \App\Modules\Purchasing\Models\Supplier::class)
        <a href="{{ route('suppliers.create') }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
            {{ __('Add Supplier') }}
        </a>
        @endcan
    </div>

    {{-- Filters --}}
    <x-ui.card class="mb-6">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Search') }}" class="w-full sm:flex-1 sm:min-w-52">
                <x-ui.input wire:model.live.debounce.300ms="search" type="text" placeholder="{{ __('Code, name, or phone') }}" />
            </x-ui.field>
            <x-ui.field label="{{ __('Status') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="statusFilter">
                    <option value="">{{ __('All Statuses') }}</option>
                    <option value="active">{{ __('Active') }}</option>
                    <option value="inactive">{{ __('Inactive') }}</option>
                </x-ui.select>
            </x-ui.field>
        </x-ui.filter-bar>
        @if($search || $statusFilter)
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
                    <x-ui.table.th label="{{ __('Status') }}" />
                    <x-ui.table.th label="{{ __('Actions') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($suppliers as $supplier)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">{{ $supplier->code }}</x-ui.table.td>
                    <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $supplier->name }}</x-ui.table.td>
                    <x-ui.table.td>
                        @if($supplier->is_active)
                        <x-ui.badge variant="emerald">{{ __('Active') }}</x-ui.badge>
                        @else
                        <x-ui.badge variant="gray">{{ __('Inactive') }}</x-ui.badge>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.row-actions>
                        <a href="{{ route('suppliers.show', $supplier) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 mr-3">{{ __('View') }}</a>
                        @can('update', $supplier)
                        <a href="{{ route('suppliers.edit', $supplier) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('Edit') }}</a>
                        @endcan
                    </x-ui.table.row-actions>
                </tr>
                @empty
                <x-ui.table.empty message="{{ __('No suppliers found.') }}" colspan="4" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="4" />
        </x-ui.table.table>
        @if($suppliers->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $suppliers->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
