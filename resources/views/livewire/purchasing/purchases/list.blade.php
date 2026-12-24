<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Purchases') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Purchase orders and goods receiving.') }}</p>
        </div>
        @can('create', \App\Modules\Purchasing\Models\Purchase::class)
        <a href="{{ route('purchases.create') }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
            {{ __('Add Purchase') }}
        </a>
        @endcan
    </div>

    {{-- Filters --}}
    <x-ui.card class="mb-6">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Search') }}" class="w-full sm:flex-1 sm:min-w-52">
                <x-ui.input wire:model.live.debounce.300ms="search" type="text" placeholder="{{ __('Purchase number or supplier') }}" />
            </x-ui.field>
            <x-ui.field label="{{ __('Supplier') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="supplierFilter">
                    <option value="">{{ __('All Suppliers') }}</option>
                    @foreach($suppliers as $supplier)
                    <option value="{{ $supplier->id }}">{{ $supplier->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Status') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="statusFilter">
                    <option value="">{{ __('All Statuses') }}</option>
                    <option value="draft">{{ __('Draft') }}</option>
                    <option value="confirmed">{{ __('Confirmed') }}</option>
                    <option value="partially_received">{{ __('Partially Received') }}</option>
                    <option value="received">{{ __('Received') }}</option>
                    <option value="cancelled">{{ __('Cancelled') }}</option>
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Fiscal Year') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="fiscalYearFilter">
                    <option value="">{{ __('All Years') }}</option>
                    @foreach($fiscalYears as $fy)
                    <option value="{{ $fy->id }}">{{ $fy->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
        </x-ui.filter-bar>
        @if($search || $supplierFilter || $statusFilter || $fiscalYearFilter)
        <div class="mt-3"><x-ui.button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-ui.button></div>
        @endif
    </x-ui.card>

    {{-- Table --}}
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Number') }}" />
                    <x-ui.table.th label="{{ __('Supplier') }}" />
                    <x-ui.table.th label="{{ __('Date') }}" />
                    <x-ui.table.th label="{{ __('Items') }}" />
                    @if(auth()->user()?->hasRole('main_branch_admin'))
                    <x-ui.table.th label="{{ __('Total Cost') }}" numeric />
                    @endif
                    <x-ui.table.th label="{{ __('Status') }}" />
                    <x-ui.table.th label="{{ __('Actions') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($purchases as $purchase)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">{{ $purchase->purchase_number }}</x-ui.table.td>
                    <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $purchase->supplier?->name ?? __('N/A') }}</x-ui.table.td>
                    <x-ui.table.td>{{ $purchase->purchase_date->format('M d, Y') }}</x-ui.table.td>
                    <x-ui.table.td>{{ $purchase->items_count ?? $purchase->items->count() }}</x-ui.table.td>
                    @if(auth()->user()?->hasRole('main_branch_admin'))
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $purchase->total_cost, 2) }}</x-ui.table.td>
                    @endif
                    <x-ui.table.td>
                        @switch($purchase->status)
                            @case('draft')
                                <x-ui.badge variant="gray">{{ __('Draft') }}</x-ui.badge>
                                @break
                            @case('confirmed')
                                <x-ui.badge variant="amber">{{ __('Confirmed') }}</x-ui.badge>
                                @break
                            @case('partially_received')
                                <x-ui.badge variant="amber">{{ __('Partially Received') }}</x-ui.badge>
                                @break
                            @case('received')
                                <x-ui.badge variant="emerald">{{ __('Received') }}</x-ui.badge>
                                @break
                            @case('cancelled')
                                <x-ui.badge variant="red">{{ __('Cancelled') }}</x-ui.badge>
                                @break
                        @endswitch
                    </x-ui.table.td>
                    <x-ui.table.row-actions>
                        <a href="{{ route('purchases.show', $purchase) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 mr-3">{{ __('View') }}</a>
                        @can('update', $purchase)
                        <a href="{{ route('purchases.edit', $purchase) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('Edit') }}</a>
                        @endcan
                    </x-ui.table.row-actions>
                </tr>
                @empty
                <x-ui.table.empty message="{{ __('No purchases found.') }}" colspan="{{ auth()->user()?->hasRole('main_branch_admin') ? 7 : 6 }}" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="7" />
        </x-ui.table.table>
        @if($purchases->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $purchases->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
