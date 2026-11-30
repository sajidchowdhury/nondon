<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Damaged Stock') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Blocked garments by branch and holding location (read-only) — damaged, under inspection, returned to supplier, disposed.') }}</p>
        </div>
        <div class="mt-4 sm:mt-0 flex flex-wrap items-center gap-3">
            @can('report', \App\Modules\DamagedStock\Models\DamageReport::class)
            <a href="{{ route('damage-reports.create') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('Report Damaged Garment') }}
            </a>
            @endcan
        </div>
    </div>

    {{-- Filters --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-4 mb-6">
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Status') }}</label>
                <select wire:model.live="statusFilter" aria-label="{{ __('Garment status') }}" class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white">
                    <option value="">{{ __('All Pipeline Statuses') }}</option>
                    @foreach($pipelineStatuses as $status)
                    <option value="{{ $status }}">{{ ucfirst($status) }}</option>
                    @endforeach
                </select>
            </div>
            @if($isAdmin)
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Branch') }}</label>
                <select wire:model.live="branchFilter" aria-label="{{ __('Branch') }}" class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white">
                    <option value="">{{ __('All Branches') }}</option>
                    @foreach($branches as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                    @endforeach
                </select>
            </div>
            @endif
        </div>
    </div>

    {{-- Table --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Barcode') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Serial') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Product') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Status') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Branch') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Holding location') }}</th>
                        @if($isAdmin)
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Purchase cost') }}</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                    @forelse($garments as $garment)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700" wire:key="blocked-{{ $garment->id }}">
                        <td class="px-6 py-4 text-sm font-mono text-gray-900 dark:text-white">{{ $garment->barcode }}</td>
                        <td class="px-6 py-4 text-sm font-mono text-gray-900 dark:text-white">{{ $garment->fiscal_year_serial }}</td>
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">
                            {{ $garment->product?->name }}
                            @if($garment->productSize?->size_label)
                            <span class="text-gray-500 dark:text-gray-400">· {{ $garment->productSize->size_label }}</span>
                            @endif
                        </td>
                        <td class="px-6 py-4 text-sm">
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium
                                @switch($garment->current_status)
                                    @case('damaged') bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200 @break
                                    @case('under_inspection') bg-yellow-100 text-yellow-800 dark:bg-yellow-900 dark:text-yellow-200 @break
                                    @case('returned_to_supplier') bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200 @break
                                    @case('disposed') bg-slate-100 text-slate-800 dark:bg-slate-900 dark:text-slate-200 @break
                                    @default bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200
                                @endswitch">
                                {{ $garment->status_label }}
                            </span>
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">{{ $garment->currentBranch?->code ?? __('—') }}</td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">{{ $garment->currentLocation?->name ?? __('—') }}</td>
                        @if($isAdmin)
                        <td class="px-6 py-4 text-sm text-right text-gray-900 dark:text-white">{{ number_format((float) $garment->purchase_cost, 2) }}</td>
                        @endif
                    </tr>
                    @empty
                    <tr><td colspan="{{ $isAdmin ? 7 : 6 }}" class="px-6 py-12 text-center text-sm text-gray-500 dark:text-gray-400">{{ __('No damaged or blocked garments.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($garments->hasPages())
        <div class="px-6 py-3 border-t border-gray-200 dark:border-gray-700">{{ $garments->links() }}</div>
        @endif
    </div>
</div>
