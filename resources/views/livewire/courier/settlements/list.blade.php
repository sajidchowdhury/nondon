<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Courier Settlements') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('Reconciled courier COD statements (WF-16) — the online channel cash account is credited at confirm.') }}
            </p>
        </div>
        <div class="mt-4 sm:mt-0">
            <a href="{{ route('courier.settlements.create') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-gray-800 dark:bg-gray-200 border border-transparent rounded-md font-semibold text-xs text-white dark:text-gray-800 uppercase tracking-widest hover:bg-gray-700 dark:hover:bg-white focus:outline-none focus:ring-2 focus:ring-gray-500 focus:ring-offset-2">
                {{ __('New courier settlement') }}
            </a>
        </div>
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-green-50 dark:bg-green-900 p-4">
        <p class="text-sm text-green-800 dark:text-green-200">{{ session('success') }}</p>
    </div>
    @endif

    {{-- Filters --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-4 mb-4">
        <div class="grid grid-cols-1 md:grid-cols-4 gap-4 items-end">
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Status') }}</label>
                <select wire:model.live="statusFilter"
                        class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                    <option value="">{{ __('All') }}</option>
                    <option value="reconciled">{{ __('Reconciled') }}</option>
                    <option value="disputed">{{ __('Disputed') }}</option>
                    <option value="adjusted">{{ __('Adjusted') }}</option>
                </select>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('From') }}</label>
                <input type="date" wire:model.live="dateFrom" @if($dateFilterLocked) disabled title="{{ __('Non-admins are pinned to today (ADR-018)') }}" @endif
                       class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white disabled:opacity-50">
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('To') }}</label>
                <input type="date" wire:model.live="dateTo" @if($dateFilterLocked) disabled title="{{ __('Non-admins are pinned to today (ADR-018)') }}" @endif
                       class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white disabled:opacity-50">
            </div>
            <div class="flex justify-end">
                <button wire:click="clearFilters" class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">
                    {{ __('Clear filters') }}
                </button>
            </div>
        </div>
    </div>

    {{-- List --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden">
        <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
            <thead class="bg-gray-50 dark:bg-gray-700">
                <tr>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Settlement') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Date') }}</th>
                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Collected') }}</th>
                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Net credited') }}</th>
                    <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Lines') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Reconciled by') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Status') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                @forelse($settlements as $settlement)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-700">
                    <td class="px-4 py-3 text-sm font-medium text-gray-900 dark:text-white">
                        <a href="{{ route('courier.settlements.show', $settlement) }}" wire:navigate class="hover:underline">
                            {{ $settlement->settlement_number }}
                        </a>
                        @if(in_array($settlement->id, $disputedIds))
                        <span class="ml-2 inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200">
                            {{ __('Discrepancies') }}
                        </span>
                        @endif
                    </td>
                    <td class="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">{{ $settlement->settlement_date->format('Y-m-d') }}</td>
                    <td class="px-4 py-3 text-sm text-right text-gray-900 dark:text-white">{{ number_format((float) $settlement->total_cod_collected, 2) }}</td>
                    <td class="px-4 py-3 text-sm text-right text-gray-900 dark:text-white">{{ number_format((float) $settlement->net_amount_received, 2) }}</td>
                    <td class="px-4 py-3 text-sm text-center text-gray-500 dark:text-gray-400">{{ $settlement->lines_count }}</td>
                    <td class="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">{{ $settlement->reconciler?->full_name ?? $settlement->reconciler?->username }}</td>
                    <td class="px-4 py-3 text-sm">
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200">
                            {{ $settlement->statusLabel() }}
                        </span>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="7" class="px-4 py-8 text-center text-sm text-gray-500 dark:text-gray-400">
                        {{ __('No courier settlements yet.') }}
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">
        {{ $settlements->links() }}
    </div>
</div>
