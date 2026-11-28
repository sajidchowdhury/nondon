<div>
    <div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('All-Branch Stock') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Cross-branch stock visibility — read-only. Restricted commercial data is never shown here.') }}</p>
        </div>
    </div>

    {{-- Filters --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-4 mb-6">
        <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
            <div>
                <label for="cb-search" class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">{{ __('Product search') }}</label>
                <input
                    id="cb-search"
                    type="text"
                    wire:model.live.debounce.300ms="search"
                    placeholder="{{ __('Search by product name or code') }}"
                    class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white text-sm"
                />
            </div>
            <div>
                <label for="cb-branch" class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">{{ __('Branch') }}</label>
                <select
                    id="cb-branch"
                    wire:model.live="branchFilter"
                    class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white text-sm"
                >
                    <option value="">{{ __('All branches') }}</option>
                    @foreach($branches as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->code }} — {{ $branch->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="cb-size" class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">{{ __('Size') }}</label>
                <select
                    id="cb-size"
                    wire:model.live="sizeFilter"
                    class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white text-sm"
                >
                    <option value="">{{ __('All sizes') }}</option>
                    @foreach($sizes as $size)
                    <option value="{{ $size->id }}">{{ $size->size_label }} ({{ $size->product?->name }})</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="cb-status" class="block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">{{ __('Status') }}</label>
                <select
                    id="cb-status"
                    wire:model.live="statusFilter"
                    class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white text-sm"
                >
                    @foreach($statusOptions as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <div class="mt-3 text-right">
            <button wire:click="clearFilters" class="text-xs text-emerald-600 hover:text-emerald-800 dark:text-emerald-400">{{ __('Clear filters') }}</button>
        </div>
    </div>

    {{-- Aggregate grid --}}
    @if($rows->isNotEmpty())
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700 text-sm">
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">{{ __('Product') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">{{ __('Size') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">{{ __('Branch') }}</th>
                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('Available') }}</th>
                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('Reserved') }}</th>
                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('In Transit') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                @foreach($rows as $row)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-700">
                    <td class="px-4 py-3 text-gray-900 dark:text-white">
                        <span class="font-medium">{{ $row->product_name }}</span>
                        <span class="ml-2 text-xs text-gray-400 font-mono">{{ $row->product_code }}</span>
                    </td>
                    <td class="px-4 py-3 text-gray-500 dark:text-gray-400">{{ $row->size_label ?? __('N/A') }}</td>
                    <td class="px-4 py-3 text-gray-900 dark:text-white">
                        <span class="font-mono text-xs">{{ $row->branch_code }}</span>
                        <span class="ml-1">{{ $row->branch_name }}</span>
                    </td>
                    <td class="px-4 py-3 text-right">
                        <span class="{{ $row->available_count > 0 ? 'text-emerald-600 dark:text-emerald-400 font-semibold' : 'text-gray-300 dark:text-gray-600' }}">{{ $row->available_count }}</span>
                    </td>
                    <td class="px-4 py-3 text-right">
                        <span class="{{ $row->reserved_count > 0 ? 'text-yellow-600 dark:text-yellow-400 font-semibold' : 'text-gray-300 dark:text-gray-600' }}">{{ $row->reserved_count }}</span>
                    </td>
                    <td class="px-4 py-3 text-right">
                        <span class="{{ $row->in_transit_count > 0 ? 'text-sky-600 dark:text-sky-400 font-semibold' : 'text-gray-300 dark:text-gray-600' }}">{{ $row->in_transit_count }}</span>
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if($rows->hasPages())
    <div class="px-4 py-3 border-t border-gray-200 dark:border-gray-700">{{ $rows->links() }}</div>
    @endif
    @else
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-12 text-center">
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No stock matches the current filters.') }}</p>
    </div>
    @endif
</div>
