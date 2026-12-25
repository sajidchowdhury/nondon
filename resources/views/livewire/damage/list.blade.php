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
               class="inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('Report Damaged Garment') }}
            </a>
            @endcan
        </div>
    </div>

    {{-- Number lookup (the ADR-018 discovery path: one record, any date) --}}
    <x-ui.card class="mb-6">
        <x-ui.field label="{{ __('Find by report number (any date)') }}">
            <div class="flex flex-col sm:flex-row gap-3">
                <x-ui.input id="damage-number" type="text" wire:model="numberSearch" wire:keydown.enter="findReport"
                   placeholder="{{ __('DMG-YY-NNNNN') }}" class="font-mono" />
                <x-ui.button type="button" variant="secondary" wire:click="findReport" class="whitespace-nowrap">{{ __('Find') }}</x-ui.button>
            </div>
        </x-ui.field>
        @if($searchError)
        <p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ $searchError }}</p>
        @endif
    </x-ui.card>

    {{-- Filters --}}
    <x-ui.card class="mb-6">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Status') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="statusFilter" aria-label="{{ __('Report status') }}">
                    <option value="">{{ __('All Statuses') }}</option>
                    @foreach(\App\Modules\DamagedStock\Models\DamageReport::STATUSES as $status)
                    <option value="{{ $status }}">{{ ucfirst($status) }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            @if(!$dateFilterLocked)
            <x-ui.field label="{{ __('Branch') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="branchFilter" aria-label="{{ __('Branch') }}">
                    <option value="">{{ __('All Branches') }}</option>
                    @foreach($branches as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            @endif
            <x-ui.field label="{{ __('Reported from') }}" class="w-full sm:w-44">
                <x-ui.input id="damage-date-from" type="date" wire:model.live="dateFrom" value="{{ $dateFrom }}"
                    :disabled="$dateFilterLocked ? 'disabled' : null" :title="$dateFilterLocked ? __('Damage-report activity history is limited to today (admin-only range).') : null"
                    class="{{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </x-ui.field>
            <x-ui.field label="{{ __('Reported to') }}" class="w-full sm:w-44">
                <x-ui.input id="damage-date-to" type="date" wire:model.live="dateTo" value="{{ $dateTo }}"
                    :disabled="$dateFilterLocked ? 'disabled' : null" :title="$dateFilterLocked ? __('Damage-report activity history is limited to today (admin-only range).') : null"
                    class="{{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </x-ui.field>
        </x-ui.filter-bar>
        @if($statusFilter || ($branchFilter && !$dateFilterLocked) || ($dateFrom && $dateTo && !$dateFilterLocked))
        <div class="mt-3"><x-ui.button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-ui.button></div>
        @endif
        @if($dateFilterLocked)
        <p class="mt-3 text-xs text-gray-400 dark:text-gray-500">{{ __('Showing today damage-report activity. Date-range history is admin-only (ADR-018); aged reports remain discoverable by their report number above.') }}</p>
        @endif
    </x-ui.card>

    {{-- Table --}}
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Number') }}" />
                    <x-ui.table.th label="{{ __('Garment') }}" />
                    <x-ui.table.th label="{{ __('Branch') }}" />
                    <x-ui.table.th label="{{ __('Reported by') }}" />
                    <x-ui.table.th label="{{ __('Status') }}" />
                    <x-ui.table.th label="{{ __('Disposition') }}" />
                    <x-ui.table.th label="{{ __('Actions') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($reports as $report)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60" wire:key="damage-report-{{ $report->id }}">
                    <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">
                        {{ $report->report_number }}
                        <span class="block text-xs text-gray-400 dark:text-gray-500">{{ $report->reported_at?->format('Y-m-d H:i') }}</span>
                    </x-ui.table.td>
                    <x-ui.table.td class="text-gray-900! dark:text-white!">
                        <span class="font-mono">{{ $report->garment?->barcode }}</span>
                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $report->garment?->product?->name }} @if($report->garment?->productSize?->size_label)· {{ $report->garment->productSize->size_label }}@endif</span>
                    </x-ui.table.td>
                    <x-ui.table.td>{{ $report->branch?->code }}</x-ui.table.td>
                    <x-ui.table.td>{{ $report->reporter?->full_name ?? $report->reporter?->username ?? __('—') }}</x-ui.table.td>
                    <x-ui.table.td>
                        @php
                            // docs/22 §3.1 mapping: pending=amber, verified/inspected=
                            // amber (in-flight WF-12 stages), disposed=emerald.
                            $damageVariant = match($report->status) {
                                'pending', 'verified', 'inspected' => 'amber',
                                'disposed' => 'emerald',
                                default    => 'gray',
                            };
                        @endphp
                        <x-ui.badge :variant="$damageVariant">{{ $statusLabels[$report->status] ?? ucfirst($report->status) }}</x-ui.badge>
                    </x-ui.table.td>
                    <x-ui.table.td>{{ $dispositionLabels[$report->disposition] ?? ucfirst($report->disposition) }}</x-ui.table.td>
                    <x-ui.table.row-actions>
                        <a href="{{ route('damage-reports.show', ['reportId' => $report->id]) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('View') }}</a>
                    </x-ui.table.row-actions>
                </tr>
                @empty
                <x-ui.table.empty message="{{ __('No damage reports found.') }}" colspan="7" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="7" />
        </x-ui.table.table>
        @if($reports->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $reports->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
