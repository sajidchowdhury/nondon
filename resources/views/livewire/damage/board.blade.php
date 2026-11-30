<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Inspection Board') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('WF-12 step 4 — Main Branch custody of routed damaged garments.') }}</p>
        </div>
        <div class="mt-4 sm:mt-0 flex flex-wrap items-center gap-3">
            @can('damage.disposition')
            <a href="{{ route('damage-reports.console') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 text-sm font-medium rounded-md shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('Disposition Console') }}
            </a>
            @endcan
            <a href="{{ route('damage-reports.index') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 text-sm font-medium rounded-md shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('All Damage Reports') }}
            </a>
        </div>
    </div>

    @if($actionSuccess)
    <div class="mb-4 rounded-md bg-green-50 dark:bg-green-900 p-4">
        <p class="text-sm text-green-800 dark:text-green-200">{{ $actionSuccess }}</p>
    </div>
    @endif

    @if($actionError)
    <div class="mb-4 rounded-md bg-red-50 dark:bg-red-900 p-4">
        <p class="text-sm text-red-800 dark:text-red-200">{{ $actionError }}</p>
    </div>
    @endif

    {{-- A. Awaiting custody --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
        <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700 flex items-center justify-between">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Awaiting Main Branch custody') }} ({{ $awaitingCustody->count() }})</h3>
            <span class="text-xs text-gray-400 dark:text-gray-500">{{ __('verified + routed — the garment physically awaits reception') }}</span>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Number') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Garment') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Reporting branch') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Verified by') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Damage') }}</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                    @forelse($awaitingCustody as $report)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700" wire:key="awaiting-{{ $report->id }}">
                        <td class="px-6 py-4 text-sm font-mono text-gray-900 dark:text-white">
                            <a href="{{ route('damage-reports.show', ['reportId' => $report->id]) }}" wire:navigate class="text-emerald-600 hover:text-emerald-900">{{ $report->report_number }}</a>
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">
                            <span class="font-mono">{{ $report->garment?->barcode }}</span>
                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $report->garment?->product?->name }} @if($report->garment?->productSize?->size_label)· {{ $report->garment->productSize->size_label }}@endif</span>
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">{{ $report->branch?->code }}</td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">{{ $report->verifier?->full_name ?? $report->verifier?->username ?? __('—') }}</td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400 max-w-xs truncate" title="{{ $report->damage_description }}">{{ \Illuminate\Support\Str::limit($report->damage_description, 60) }}</td>
                        <td class="px-6 py-4 text-right text-sm font-medium">
                            @if($canTakeCustody)
                            <button wire:click="takeCustody({{ $report->id }})" wire:loading.attr="disabled" wire:target="takeCustody({{ $report->id }})"
                                    class="inline-flex items-center px-3 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-medium rounded-md shadow-sm disabled:opacity-50">
                                {{ __('Take into custody') }}
                            </button>
                            @else
                            <span class="text-xs text-gray-400 dark:text-gray-500">{{ __('Custody is Main-Branch authority') }}</span>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="6" class="px-6 py-12 text-center text-sm text-gray-500 dark:text-gray-400">{{ __('No routed reports awaiting custody.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- B. In custody / under inspection --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
        <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700 flex items-center justify-between">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Under inspection') }} ({{ $inCustody->count() }})</h3>
            <span class="text-xs text-gray-400 dark:text-gray-500">{{ __('in Main Branch custody — awaiting the disposition decision') }}</span>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Number') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Garment') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Reporting branch') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Custody taken by') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Custody at') }}</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                    @forelse($inCustody as $report)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700" wire:key="custody-{{ $report->id }}">
                        <td class="px-6 py-4 text-sm font-mono text-gray-900 dark:text-white">
                            <a href="{{ route('damage-reports.show', ['reportId' => $report->id]) }}" wire:navigate class="text-emerald-600 hover:text-emerald-900">{{ $report->report_number }}</a>
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">
                            <span class="font-mono">{{ $report->garment?->barcode }}</span>
                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $report->garment?->product?->name }} @if($report->garment?->productSize?->size_label)· {{ $report->garment->productSize->size_label }}@endif</span>
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">{{ $report->branch?->code }}</td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">
                            {{ ($custodyMovements[$report->id]?->performedBy?->full_name ?? $custodyMovements[$report->id]?->performedBy?->username) ?? __('—') }}
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">{{ $custodyMovements[$report->id]?->performed_at?->format('Y-m-d H:i') ?? __('—') }}</td>
                        <td class="px-6 py-4 text-right text-sm font-medium">
                            @can('damage.disposition')
                            <a href="{{ route('damage-reports.console', ['report' => $report->id]) }}" wire:navigate class="text-emerald-600 hover:text-emerald-900">{{ __('Decide disposition') }}</a>
                            @else
                            <span class="text-xs text-gray-400 dark:text-gray-500">{{ __('Decision is admin authority') }}</span>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="6" class="px-6 py-12 text-center text-sm text-gray-500 dark:text-gray-400">{{ __('No garments under inspection.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- C. The outcomes trail (ADR-018 window) --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden">
        <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-3">{{ __('Disposition trail') }}</h3>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label for="trail-from" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Decided from') }}</label>
                    <input id="trail-from" type="date" wire:model.live="trailDateFrom" value="{{ $trailDateFrom }}"
                        @if($dateFilterLocked) disabled title="{{ __('Disposition history is limited to today (admin-only range).') }}" @endif
                        class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white {{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
                </div>
                <div>
                    <label for="trail-to" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Decided to') }}</label>
                    <input id="trail-to" type="date" wire:model.live="trailDateTo" value="{{ $trailDateTo }}"
                        @if($dateFilterLocked) disabled title="{{ __('Disposition history is limited to today (admin-only range).') }}" @endif
                        class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white {{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
                </div>
            </div>
            @if($dateFilterLocked)
            <p class="mt-2 text-xs text-gray-400 dark:text-gray-500">{{ __('Showing today disposition outcomes. Date-range history is admin-only (ADR-018).') }}</p>
            @endif
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Number') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Garment') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Branch') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Outcome') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Decided by') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('At') }}</th>
                    </tr>
                </thead>
                <tbody class="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                    @forelse($trail as $report)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700" wire:key="trail-{{ $report->id }}">
                        <td class="px-6 py-4 text-sm font-mono text-gray-900 dark:text-white">
                            <a href="{{ route('damage-reports.show', ['reportId' => $report->id]) }}" wire:navigate class="text-emerald-600 hover:text-emerald-900">{{ $report->report_number }}</a>
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">
                            <span class="font-mono">{{ $report->garment?->barcode }}</span>
                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $report->garment?->product?->name }}</span>
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">{{ $report->branch?->code }}</td>
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">{{ $dispositionLabels[$report->disposition] ?? ucfirst($report->disposition) }}</td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">{{ $report->dispositionBy?->full_name ?? $report->dispositionBy?->username ?? __('—') }}</td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">{{ $report->disposition_at?->format('Y-m-d H:i') }}</td>
                    </tr>
                    @empty
                    <tr><td colspan="6" class="px-6 py-12 text-center text-sm text-gray-500 dark:text-gray-400">{{ __('No disposition outcomes in this window.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($trail->hasPages())
        <div class="px-6 py-3 border-t border-gray-200 dark:border-gray-700">{{ $trail->links() }}</div>
        @endif
    </div>
</div>
