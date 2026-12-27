<div>
    <div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('All-Branch Stock') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Cross-branch stock visibility — read-only. Restricted commercial data is never shown here.') }}</p>
        </div>
    </div>

    {{-- Filters --}}
    <x-ui.card class="mb-6">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Product search') }}" class="w-full sm:flex-1 sm:min-w-52">
                <x-ui.input
                    id="cb-search"
                    type="text"
                    wire:model.live.debounce.300ms="search"
                    placeholder="{{ __('Search by product name or code') }}"
                />
            </x-ui.field>
            <x-ui.field label="{{ __('Branch') }}" class="w-full sm:w-44">
                <x-ui.select id="cb-branch" wire:model.live="branchFilter">
                    <option value="">{{ __('All branches') }}</option>
                    @foreach($branches as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->code }} — {{ $branch->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Size') }}" class="w-full sm:w-44">
                <x-ui.select id="cb-size" wire:model.live="sizeFilter">
                    <option value="">{{ __('All sizes') }}</option>
                    @foreach($sizes as $size)
                    <option value="{{ $size->id }}">{{ $size->size_label }} ({{ $size->product?->name }})</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Status') }}" class="w-full sm:w-44">
                <x-ui.select id="cb-status" wire:model.live="statusFilter">
                    @foreach($statusOptions as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
        </x-ui.filter-bar>
        <div class="mt-3 text-right">
            <x-ui.button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-ui.button>
        </div>
    </x-ui.card>

    {{-- Aggregate grid --}}
    @if($rows->isNotEmpty())
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Product') }}" />
                    <x-ui.table.th label="{{ __('Size') }}" />
                    <x-ui.table.th label="{{ __('Branch') }}" />
                    <x-ui.table.th label="{{ __('Available') }}" numeric />
                    <x-ui.table.th label="{{ __('Reserved') }}" numeric />
                    <x-ui.table.th label="{{ __('In Transit') }}" numeric />
                    <x-ui.table.th label="{{ __('Frozen') }}" numeric />
                    <x-ui.table.th label="{{ __('Missing') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @foreach($rows as $row)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="text-gray-900! dark:text-white!">
                        <span class="font-medium">{{ $row->product_name }}</span>
                        <span class="ml-2 text-xs text-gray-400 font-mono">{{ $row->product_code }}</span>
                    </x-ui.table.td>
                    <x-ui.table.td>{{ $row->size_label ?? __('N/A') }}</x-ui.table.td>
                    <x-ui.table.td class="text-gray-900! dark:text-white!">
                        <span class="font-mono text-xs">{{ $row->branch_code }}</span>
                        <span class="ml-1">{{ $row->branch_name }}</span>
                    </x-ui.table.td>
                    <x-ui.table.td numeric>
                        <span class="{{ $row->available_count > 0 ? 'text-brand-600 dark:text-brand-400 font-semibold' : 'text-gray-300 dark:text-gray-600' }}">{{ $row->available_count }}</span>
                    </x-ui.table.td>
                    <x-ui.table.td numeric>
                        <span class="{{ $row->reserved_count > 0 ? 'text-amber-600 dark:text-amber-400 font-semibold' : 'text-gray-300 dark:text-gray-600' }}">{{ $row->reserved_count }}</span>
                    </x-ui.table.td>
                    <x-ui.table.td numeric>
                        <span class="{{ $row->in_transit_count > 0 ? 'text-gray-700 dark:text-gray-300 font-semibold' : 'text-gray-300 dark:text-gray-600' }}">{{ $row->in_transit_count }}</span>
                    </x-ui.table.td>
                    <x-ui.table.td numeric>
                        <span class="{{ $row->frozen_count > 0 ? 'text-sky-600 dark:text-sky-400 font-semibold' : 'text-gray-300 dark:text-gray-600' }}">{{ $row->frozen_count }}</span>
                    </x-ui.table.td>
                    <x-ui.table.td numeric>
                        <span class="{{ $row->missing_count > 0 ? 'text-red-600 dark:text-red-400 font-semibold' : 'text-gray-300 dark:text-gray-600' }}">{{ $row->missing_count }}</span>
                    </x-ui.table.td>
                </tr>
                @endforeach
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="8" />
        </x-ui.table.table>
        @if($rows->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $rows->links() }}</div>
        @endif
    </x-ui.table.wrapper>
    @else
    <x-ui.card>
        <div class="py-12 text-center">
            <x-ui.icon name="package" class="mx-auto size-10 text-gray-300 dark:text-gray-600" />
            <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('No stock matches the current filters.') }}</p>
        </div>
    </x-ui.card>
    @endif
</div>
