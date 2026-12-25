<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('New Courier Settlement') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('Enter the courier statement header and its per-order lines, preview the match statuses, then confirm (WF-16).') }}
            </p>
        </div>
        <a href="{{ route('courier.settlements.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-300 mt-4 sm:mt-0">{{ __('Back to list') }}</a>
    </div>

    @if($previewError)
    <div class="mb-4 rounded-md bg-red-50 dark:bg-red-900 border-l-4 border-red-400 p-4" role="alert">
        <p class="text-sm text-red-800 dark:text-red-200">{{ $previewError }}</p>
    </div>
    @endif

    {{-- Header --}}
    <x-ui.card class="mb-6">
        <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-4">{{ __('Statement header') }}</h2>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <x-ui.field label="{{ __('Settlement date') }}" name="settlementDate">
                <x-ui.input type="date" wire:model="settlementDate" class="mt-1" />
            </x-ui.field>
            <x-ui.field label="{{ __('Net amount received (from the statement)') }}" name="netAmountReceived"
                        hint="{{ __('Must reconcile with the sum of the line nets — a mismatch is rejected before anything is written.') }}">
                <x-ui.input type="number" step="0.01" min="0" wire:model="netAmountReceived" class="mt-1" />
            </x-ui.field>
            <x-ui.field label="{{ __('Notes') }}" name="notes">
                <x-ui.input type="text" wire:model="notes" class="mt-1" />
            </x-ui.field>
        </div>
    </x-ui.card>

    {{-- Bulk paste --}}
    <x-ui.card class="mb-6">
        <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-2">{{ __('Paste statement lines') }}</h2>
        <p class="text-sm text-gray-500 dark:text-gray-400 mb-3">
            {{ __('One line per order — reference, collected, charge, fee, net (comma or tab separated; charge/fee optional, net defaults to collected). Replaces the rows below.') }}
        </p>
        <x-ui.textarea wire:model="pasteBox" rows="4"
                  class="font-mono"
                  placeholder="TRK-889001, 1500, 30, 15, 1455"></x-ui.textarea>
        @error('pasteBox') <x-ui.error :message="$message" /> @enderror
        <div class="mt-3">
            <x-ui.button variant="secondary" wire:click="parsePaste">{{ __('Parse into rows') }}</x-ui.button>
        </div>
    </x-ui.card>

    {{-- Lines --}}
    <x-ui.card class="mb-6">
        <div class="flex items-center justify-between mb-4">
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('Statement lines') }}</h2>
            <x-ui.button variant="ghost" size="sm" wire:click="addLine">+ {{ __('Add line') }}</x-ui.button>
        </div>

        {{-- Compact editable statement-line grid — kit tokens; cells stay compact (scope D boundary) --}}
        <div class="scrollbar-thin overflow-x-auto">
            <table class="w-full min-w-full divide-y divide-border text-left text-sm">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-2 py-2 text-left text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Reference (tracking / order no.)') }}</th>
                        <th class="px-2 py-2 text-left text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Collected') }}</th>
                        <th class="px-2 py-2 text-left text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Charge') }}</th>
                        <th class="px-2 py-2 text-left text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Fee') }}</th>
                        <th class="px-2 py-2 text-left text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Net') }}</th>
                        <th class="px-2 py-2"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach($lines as $index => $line)
                    <tr>
                        <td class="px-2 py-1">
                            <input type="text" wire:model="lines.{{ $index }}.ref" maxlength="100"
                                   class="block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white text-sm focus:ring-brand-500 focus:border-brand-500">
                        </td>
                        <td class="px-2 py-1">
                            <input type="number" step="0.01" min="0" wire:model="lines.{{ $index }}.collected"
                                   class="block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white text-sm focus:ring-brand-500 focus:border-brand-500">
                        </td>
                        <td class="px-2 py-1">
                            <input type="number" step="0.01" min="0" wire:model="lines.{{ $index }}.charge"
                                   class="block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white text-sm focus:ring-brand-500 focus:border-brand-500">
                        </td>
                        <td class="px-2 py-1">
                            <input type="number" step="0.01" min="0" wire:model="lines.{{ $index }}.fee"
                                   class="block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white text-sm focus:ring-brand-500 focus:border-brand-500">
                        </td>
                        <td class="px-2 py-1">
                            <input type="number" step="0.01" min="0" wire:model="lines.{{ $index }}.net"
                                   class="block w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white text-sm focus:ring-brand-500 focus:border-brand-500">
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

        <div class="mt-4">
            <x-ui.button variant="secondary" wire:click="previewMatch">{{ __('Preview matching') }}</x-ui.button>
        </div>
    </x-ui.card>

    {{-- Live match-status preview --}}
    @if(!empty($preview))
    <x-ui.card class="mb-6" wire:key="preview-box">
        <div class="flex items-center justify-between mb-4">
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('Match preview') }}</h2>
            @if($preview['disputed'])
            <x-ui.badge variant="red">{{ __('Discrepancies present — review before confirming') }}</x-ui.badge>
            @endif
        </div>

        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Reference') }}" />
                    <x-ui.table.th label="{{ __('Order') }}" />
                    <x-ui.table.th label="{{ __('Collected') }}" numeric />
                    <x-ui.table.th label="{{ __('Net') }}" numeric />
                    <x-ui.table.th label="{{ __('Status') }}" />
                    <x-ui.table.th label="{{ __('Short/Over') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @foreach($preview['lines'] as $previewLine)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $previewLine['ref'] ?: '—' }}</x-ui.table.td>
                    <x-ui.table.td>{{ $previewLine['order_number'] ?? '—' }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $previewLine['collected'] }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $previewLine['net'] }}</x-ui.table.td>
                    <x-ui.table.td>
                        @php
                            $matchVariant = match($previewLine['status']) {
                                'matched'   => 'emerald',
                                'short'     => 'amber',
                                'excess'    => 'amber',
                                'duplicate' => 'red',
                                default     => 'red',
                            };
                        @endphp
                        <x-ui.badge :variant="$matchVariant">{{ $previewLine['status_label'] }}</x-ui.badge>
                    </x-ui.table.td>
                    <x-ui.table.td numeric class="{{ $previewLine['discrepancy'] ? 'text-amber-700! dark:text-amber-300! font-medium' : 'text-gray-400!' }}">
                        {{ $previewLine['discrepancy'] ?? '—' }}
                    </x-ui.table.td>
                </tr>
                @endforeach
            </tbody>
        </x-ui.table.table>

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

        <div class="mt-4">
            <x-ui.button wire:click="confirmSettlement">{{ __('Confirm settlement') }}</x-ui.button>
        </div>
    </x-ui.card>
    @endif
</div>
