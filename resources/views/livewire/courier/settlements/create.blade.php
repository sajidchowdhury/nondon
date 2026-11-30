<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('New Courier Settlement') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('Enter the courier statement header and its per-order lines, preview the match statuses, then confirm (WF-16).') }}
            </p>
        </div>
        <a href="{{ route('courier.settlements.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 mt-4 sm:mt-0">{{ __('Back to list') }}</a>
    </div>

    @if($previewError)
    <div class="mb-4 rounded-md bg-red-50 dark:bg-red-900 border-l-4 border-red-400 p-4" role="alert">
        <p class="text-sm text-red-800 dark:text-red-200">{{ $previewError }}</p>
    </div>
    @endif

    {{-- Header --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
        <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-4">{{ __('Statement header') }}</h2>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Settlement date') }}</label>
                <input type="date" wire:model="settlementDate"
                       class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">
                    {{ __('Net amount received (from the statement)') }}
                </label>
                <input type="number" step="0.01" min="0" wire:model="netAmountReceived"
                       class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('Must reconcile with the sum of the line nets — a mismatch is rejected before anything is written.') }}
                </p>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Notes') }}</label>
                <input type="text" wire:model="notes"
                       class="mt-1 block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
            </div>
        </div>
    </div>

    {{-- Bulk paste --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
        <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-2">{{ __('Paste statement lines') }}</h2>
        <p class="text-sm text-gray-500 dark:text-gray-400 mb-3">
            {{ __('One line per order — reference, collected, charge, fee, net (comma or tab separated; charge/fee optional, net defaults to collected). Replaces the rows below.') }}
        </p>
        <textarea wire:model="pasteBox" rows="4"
                  class="block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white font-mono text-sm"
                  placeholder="TRK-889001, 1500, 30, 15, 1455"></textarea>
        @error('pasteBox') <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
        <button wire:click="parsePaste"
                class="mt-3 inline-flex items-center px-4 py-2 bg-gray-800 dark:bg-gray-200 border border-transparent rounded-md font-semibold text-xs text-white dark:text-gray-800 uppercase tracking-widest hover:bg-gray-700 dark:hover:bg-white">
            {{ __('Parse into rows') }}
        </button>
    </div>

    {{-- Lines --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
        <div class="flex items-center justify-between mb-4">
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('Statement lines') }}</h2>
            <button wire:click="addLine"
                    class="text-sm text-gray-600 dark:text-gray-300 hover:text-gray-800 dark:hover:text-white">
                + {{ __('Add line') }}
            </button>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full">
                <thead>
                    <tr class="text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase tracking-wider">
                        <th class="px-2 py-2">{{ __('Reference (tracking / order no.)') }}</th>
                        <th class="px-2 py-2">{{ __('Collected') }}</th>
                        <th class="px-2 py-2">{{ __('Charge') }}</th>
                        <th class="px-2 py-2">{{ __('Fee') }}</th>
                        <th class="px-2 py-2">{{ __('Net') }}</th>
                        <th class="px-2 py-2"></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($lines as $index => $line)
                    <tr>
                        <td class="px-2 py-1">
                            <input type="text" wire:model="lines.{{ $index }}.ref" maxlength="100"
                                   class="block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white text-sm">
                        </td>
                        <td class="px-2 py-1">
                            <input type="number" step="0.01" min="0" wire:model="lines.{{ $index }}.collected"
                                   class="block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white text-sm">
                        </td>
                        <td class="px-2 py-1">
                            <input type="number" step="0.01" min="0" wire:model="lines.{{ $index }}.charge"
                                   class="block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white text-sm">
                        </td>
                        <td class="px-2 py-1">
                            <input type="number" step="0.01" min="0" wire:model="lines.{{ $index }}.fee"
                                   class="block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white text-sm">
                        </td>
                        <td class="px-2 py-1">
                            <input type="number" step="0.01" min="0" wire:model="lines.{{ $index }}.net"
                                   class="block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white text-sm">
                        </td>
                        <td class="px-2 py-1 text-right">
                            <button wire:click="removeLine({{ $index }})"
                                    class="text-sm text-red-600 dark:text-red-400 hover:text-red-800">{{ __('Remove') }}</button>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <button wire:click="previewMatch"
                class="mt-4 inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md font-semibold text-xs text-gray-700 dark:text-gray-200 uppercase tracking-widest hover:bg-gray-50 dark:hover:bg-gray-700">
            {{ __('Preview matching') }}
        </button>
    </div>

    {{-- Live match-status preview --}}
    @if(!empty($preview))
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6" wire:key="preview-box">
        <div class="flex items-center justify-between mb-4">
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('Match preview') }}</h2>
            @if($preview['disputed'])
            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200">
                {{ __('Discrepancies present — review before confirming') }}
            </span>
            @endif
        </div>

        <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
            <thead class="bg-gray-50 dark:bg-gray-700">
                <tr>
                    <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Reference') }}</th>
                    <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Order') }}</th>
                    <th class="px-3 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Collected') }}</th>
                    <th class="px-3 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Net') }}</th>
                    <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Status') }}</th>
                    <th class="px-3 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Short/Over') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                @foreach($preview['lines'] as $previewLine)
                <tr>
                    <td class="px-3 py-2 text-sm text-gray-900 dark:text-white">{{ $previewLine['ref'] ?: '—' }}</td>
                    <td class="px-3 py-2 text-sm text-gray-500 dark:text-gray-400">{{ $previewLine['order_number'] ?? '—' }}</td>
                    <td class="px-3 py-2 text-sm text-right text-gray-900 dark:text-white">{{ $previewLine['collected'] }}</td>
                    <td class="px-3 py-2 text-sm text-right text-gray-900 dark:text-white">{{ $previewLine['net'] }}</td>
                    <td class="px-3 py-2 text-sm">
                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium
                            @switch($previewLine['status'])
                                @case('matched') bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200 @break
                                @case('short') bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200 @break
                                @case('excess') bg-purple-100 text-purple-800 dark:bg-purple-900 dark:text-purple-200 @break
                                @case('duplicate') bg-orange-100 text-orange-800 dark:bg-orange-900 dark:text-orange-200 @break
                                @default bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200
                            @endswitch">
                            {{ $previewLine['status_label'] }}
                        </span>
                    </td>
                    <td class="px-3 py-2 text-sm text-right {{ $previewLine['discrepancy'] ? 'text-amber-700 dark:text-amber-300 font-medium' : 'text-gray-400' }}">
                        {{ $previewLine['discrepancy'] ?? '—' }}
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>

        <dl class="mt-4 grid grid-cols-2 md:grid-cols-5 gap-4 text-sm">
            <div>
                <dt class="text-gray-500 dark:text-gray-400">{{ __('Collected') }}</dt>
                <dd class="font-medium text-gray-900 dark:text-white">{{ $preview['totals']['collected'] }}</dd>
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">{{ __('Charges') }}</dt>
                <dd class="font-medium text-gray-900 dark:text-white">{{ $preview['totals']['charges'] }}</dd>
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">{{ __('Fees') }}</dt>
                <dd class="font-medium text-gray-900 dark:text-white">{{ $preview['totals']['fees'] }}</dd>
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">{{ __('Deductions (derived)') }}</dt>
                <dd class="font-medium text-gray-900 dark:text-white">{{ $preview['totals']['deductions'] }}</dd>
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">{{ __('Net to credit') }}</dt>
                <dd class="font-medium text-gray-900 dark:text-white">{{ $preview['totals']['net'] }}</dd>
            </div>
        </dl>

        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
            {{ __('Totals are recomputed from the lines at confirm; the online channel cash account is credited the net amount; short and excess lines still settle with the discrepancy recorded on the line.') }}
        </p>

        <button wire:click="confirmSettlement"
                class="mt-4 inline-flex items-center px-4 py-2 bg-green-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-green-700 focus:outline-none focus:ring-2 focus:ring-green-500">
            {{ __('Confirm settlement') }}
        </button>
    </div>
    @endif
</div>
