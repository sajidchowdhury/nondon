<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Customers') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Customer records for sales and lookup. Phone is the primary identifier.') }}</p>
        </div>
        <div class="flex gap-3 mt-4 sm:mt-0">
            @can('create', \App\Modules\Customers\Models\Customer::class)
            <a href="{{ route('customers.create') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('Add Customer') }}
            </a>
            @endcan
            @can('merge', \App\Modules\Customers\Models\Customer::class)
            <a href="{{ route('customers.merge') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 border border-brand-600 text-brand-600 hover:bg-brand-50 dark:hover:bg-gray-700 text-sm font-medium rounded-md shadow-sm">
                {{ __('Merge Duplicates') }}
            </a>
            @endcan
        </div>
    </div>

    {{-- Filters --}}
    <x-ui.card class="mb-6">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Search') }}" class="w-full sm:flex-1 sm:min-w-52">
                <x-ui.input wire:model.live.debounce.300ms="search" type="text" placeholder="{{ __('Phone or name') }}" />
            </x-ui.field>
            <x-ui.field label="{{ __('Type') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="typeFilter">
                    <option value="">{{ __('All Types') }}</option>
                    <option value="walkin">{{ __('Walk-in') }}</option>
                    <option value="online">{{ __('Online') }}</option>
                </x-ui.select>
            </x-ui.field>
            @if(auth()->user()?->hasRole('main_branch_admin'))
            <div class="flex items-end pb-2.5">
                <label class="inline-flex items-center text-sm text-gray-700 dark:text-gray-300">
                    <x-ui.checkbox wire:model.live="includeMerged" class="mr-2" />
                    {{ __('Include merged') }}
                </label>
            </div>
            @endif
        </x-ui.filter-bar>
        @if($search || $typeFilter || $includeMerged)
        <div class="mt-3"><x-ui.button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-ui.button></div>
        @endif
    </x-ui.card>

    {{-- Possible duplicates (admin only, WF-25 heuristic) --}}
    @if(auth()->user()?->hasRole('main_branch_admin') && count($suggestions) > 0)
    <div class="bg-amber-50 dark:bg-amber-950/50 rounded-lg border border-amber-600/20 dark:border-amber-500/30 p-4 mb-6">
        <h3 class="text-sm font-semibold text-amber-800 dark:text-amber-300 mb-2">{{ __('Possible duplicates') }}</h3>
        <p class="text-xs text-amber-700 dark:text-amber-300/90 mb-3">{{ __('Customers with the same name and a matching phone prefix. Review and merge if they are the same person.') }}</p>
        <div class="space-y-2">
            @foreach($suggestions as $pair)
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 bg-white dark:bg-gray-800 rounded-md px-3 py-2">
                <div class="text-sm text-gray-900 dark:text-white">
                    <span class="font-medium">{{ $pair['primary']->display_name }}</span>
                    <span class="mx-2 text-amber-600">⇄</span>
                    <span class="font-medium">{{ $pair['duplicate']->display_name }}</span>
                </div>
                <a href="{{ route('customers.merge') }}" wire:navigate class="text-xs text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('Review merge') }}</a>
            </div>
            @endforeach
        </div>
    </div>
    @endif

    {{-- Table --}}
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Phone') }}" />
                    <x-ui.table.th label="{{ __('Name') }}" />
                    <x-ui.table.th label="{{ __('Type') }}" />
                    <x-ui.table.th label="{{ __('Status') }}" />
                    <x-ui.table.th label="{{ __('Actions') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($customers as $customer)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">{{ $customer->phone }}</x-ui.table.td>
                    <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $customer->name ?? __('N/A') }}</x-ui.table.td>
                    <x-ui.table.td>
                        @if($customer->is_online_customer)
                        <x-ui.badge variant="emerald" dot>{{ __('Online') }}</x-ui.badge>
                        @else
                        <x-ui.badge variant="gray">{{ __('Walk-in') }}</x-ui.badge>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.td>
                        @if($customer->is_active)
                        <x-ui.badge variant="emerald">{{ __('Active') }}</x-ui.badge>
                        @else
                        <x-ui.badge variant="gray">{{ __('Merged') }}</x-ui.badge>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.row-actions>
                        <a href="{{ route('customers.show', $customer) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('View') }}</a>
                    </x-ui.table.row-actions>
                </tr>
                @empty
                <x-ui.table.empty message="{{ __('No customers found.') }}" colspan="5" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="5" />
        </x-ui.table.table>
        @if($customers->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $customers->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
