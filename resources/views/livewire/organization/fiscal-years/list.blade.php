<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Fiscal Years') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Manage fiscal years and serial number sequences. Fiscal year runs July 1 to June 30.') }}</p>
        </div>
        @can('create', \App\Modules\Organization\Models\FiscalYear::class)
        <a href="{{ route('fiscal-years.create') }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
            {{ __('Add Fiscal Year') }}
        </a>
        @endcan
    </div>

    {{-- Current fiscal year banner --}}
    @if($currentFiscalYear)
    <div class="bg-brand-50 dark:bg-brand-950/50 border border-brand-200 dark:border-brand-800 rounded-lg p-4 mb-6">
        <div class="flex items-center">
            <div class="flex-shrink-0">
                <svg class="h-5 w-5 text-brand-400" fill="currentColor" viewBox="0 0 20 20">
                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                </svg>
            </div>
            <div class="ml-3">
                <h3 class="text-sm font-medium text-brand-800 dark:text-brand-300">{{ __('Current Active Fiscal Year') }}</h3>
                <p class="text-sm text-brand-700 dark:text-brand-400">
                    {{ $currentFiscalYear->name }} — {{ $currentFiscalYear->date_range }}
                    ({{ __('Serial prefix') }}: {{ $currentFiscalYear->serial_prefix }})
                </p>
            </div>
        </div>
    </div>
    @else
    <div class="bg-amber-50 dark:bg-amber-950/50 border border-amber-600/20 dark:border-amber-500/30 rounded-lg p-4 mb-6">
        <p class="text-sm text-amber-800 dark:text-amber-300">
            {{ __('No active fiscal year. Please activate a fiscal year to enable garment receiving.') }}
        </p>
    </div>
    @endif

    {{-- Fiscal years table --}}
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Name') }}" />
                    <x-ui.table.th label="{{ __('Date Range') }}" />
                    <x-ui.table.th label="{{ __('Prefix') }}" />
                    <x-ui.table.th label="{{ __('Garments Received') }}" numeric />
                    <x-ui.table.th label="{{ __('Status') }}" />
                    <x-ui.table.th label="{{ __('Actions') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse($fiscalYears as $fy)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">{{ $fy->name }}</x-ui.table.td>
                    <x-ui.table.td>{{ $fy->date_range }}</x-ui.table.td>
                    <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $fy->serial_prefix }}-XXXXX</x-ui.table.td>
                    <x-ui.table.td numeric>{{ $fy->garments_received_count }}</x-ui.table.td>
                    <x-ui.table.td>
                        @if($fy->is_closed)
                        <x-ui.badge variant="gray">{{ __('Closed') }}</x-ui.badge>
                        @elseif($fy->is_active)
                        <x-ui.badge variant="emerald">{{ __('Active') }}</x-ui.badge>
                        @else
                        <x-ui.badge variant="amber">{{ __('Inactive') }}</x-ui.badge>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.row-actions>
                        <a href="{{ route('fiscal-years.show', $fy) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('View') }}</a>
                    </x-ui.table.row-actions>
                </tr>
                @empty
                <x-ui.table.empty message="{{ __('No fiscal years found.') }}" colspan="6" />
                @endforelse
            </tbody>
        </x-ui.table.table>
    </x-ui.table.wrapper>
</div>
