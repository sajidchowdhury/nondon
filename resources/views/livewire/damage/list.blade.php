<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Damage Reports') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Defective-garment workflow (WF-12): report → verify → Main Branch custody → disposition.') }}</p>
        </div>
        <div class="mt-4 sm:mt-0 flex flex-wrap items-center gap-3">
            @can('damage.disposition')
            <a href="{{ route('damage-reports.board') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 text-sm font-medium rounded-md shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('Inspection Board') }}
            </a>
            <a href="{{ route('damage-reports.console') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 text-sm font-medium rounded-md shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('Disposition Console') }}
            </a>
            @endcan
            @can('report', \App\Modules\DamagedStock\Models\DamageReport::class)
            <a href="{{ route('damage-reports.create') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('Report Damaged Garment') }}
            </a>
            @endcan
        </div>
    </div>

    {{-- Number lookup (the ADR-018 discovery path: one record, any date) --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-4 mb-6">
        <label for="damage-number" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Find by report number (any date)') }}</label>
        <div class="flex flex-col sm:flex-row gap-3">
            <input id="damage-number" type="text" wire:model="numberSearch" wire:keydown.enter="findReport"
                   placeholder="{{ __('DMG-YY-NNNNN') }}"
                   class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white font-mono" />
            <button wire:click="findReport"
                    class="inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 text-sm font-medium rounded-md shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700 whitespace-nowrap">
                {{ __('Find') }}
            </button>
        </div>
        @if($searchError)
        <p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ $searchError }}</p>
        @endif
    </div>

    {{-- Filters --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-4 mb-6">
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Status') }}</label>
                <select wire:model.live="statusFilter" aria-label="{{ __('Report status') }}" class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white">
                    <option value="">{{ __('All Statuses') }}</option>
                    @foreach(\App\Modules\DamagedStock\Models\DamageReport::STATUSES as $status)
                    <option value="{{ $status }}">{{ ucfirst($status) }}</option>
                    @endforeach
                </select>
            </div>
            @if(!$dateFilterLocked)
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
            <div>
                <label for="damage-date-from" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Reported from') }}</label>
                <input id="damage-date-from" type="date" wire:model.live="dateFrom" value="{{ $dateFrom }}"
                    @if($dateFilterLocked) disabled title="{{ __('Damage-report activity history is limited to today (admin-only range).') }}" @endif
                    class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white {{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </div>
            <div>
                <label for="damage-date-to" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Reported to') }}</label>
                <input id="damage-date-to" type="date" wire:model.live="dateTo" value="{{ $dateTo }}"
                    @if($dateFilterLocked) disabled title="{{ __('Damage-report activity history is limited to today (admin-only range).') }}" @endif
                    class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white {{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </div>
        </div>
        @if($statusFilter || ($branchFilter && !$dateFilterLocked) || ($dateFrom && $dateTo && !$dateFilterLocked))
        <div class="mt-3"><button wire:click="clearFilters" class="text-sm text-gray-500 hover:text-gray-700">{{ __('Clear filters') }}</button></div>
        @endif
        @if($dateFilterLocked)
        <p class="mt-3 text-xs text-gray-400 dark:text-gray-500">{{ __('Showing today damage-report activity. Date-range history is admin-only (ADR-018); aged reports remain discoverable by their report number above.') }}</p>
        @endif
    </div>

    {{-- Table --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Number') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Garment') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Branch') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Reported by') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Status') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Disposition') }}</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                    @forelse($reports as $report)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700" wire:key="damage-report-{{ $report->id }}">
                        <td class="px-6 py-4 text-sm font-mono text-gray-900 dark:text-white">
                            {{ $report->report_number }}
                            <span class="block text-xs text-gray-400 dark:text-gray-500">{{ $report->reported_at?->format('Y-m-d H:i') }}</span>
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">
                            <span class="font-mono">{{ $report->garment?->barcode }}</span>
                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $report->garment?->product?->name }} @if($report->garment?->productSize?->size_label)· {{ $report->garment->productSize->size_label }}@endif</span>
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">{{ $report->branch?->code }}</td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">{{ $report->reporter?->full_name ?? $report->reporter?->username ?? __('—') }}</td>
                        <td class="px-6 py-4 text-sm">
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium
                                @switch($report->status)
                                    @case('pending') bg-yellow-100 text-yellow-800 dark:bg-yellow-900 dark:text-yellow-200 @break
                                    @case('verified') bg-teal-100 text-teal-800 dark:bg-teal-900 dark:text-teal-200 @break
                                    @case('inspected') bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200 @break
                                    @case('disposed') bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200 @break
                                    @default bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200
                                @endswitch">
                                {{ $statusLabels[$report->status] ?? ucfirst($report->status) }}
                            </span>
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">{{ $dispositionLabels[$report->disposition] ?? ucfirst($report->disposition) }}</td>
                        <td class="px-6 py-4 text-right text-sm font-medium">
                            <a href="{{ route('damage-reports.show', ['reportId' => $report->id]) }}" wire:navigate class="text-emerald-600 hover:text-emerald-900">{{ __('View') }}</a>
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="7" class="px-6 py-12 text-center text-sm text-gray-500 dark:text-gray-400">{{ __('No damage reports found.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($reports->hasPages())
        <div class="px-6 py-3 border-t border-gray-200 dark:border-gray-700">{{ $reports->links() }}</div>
        @endif
    </div>
</div>
