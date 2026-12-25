<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Courier Settlement') }} {{ $settlement->settlement_number }}</h1>
            <div class="mt-2 flex flex-wrap items-center gap-2">
                @php
                    $settlementVariant = match($settlement->status) {
                        'reconciled' => 'emerald',
                        'disputed'   => 'red',
                        'adjusted'   => 'amber',
                        default      => 'gray',
                    };
                @endphp
                <x-ui.badge :variant="$settlementVariant">{{ $settlement->statusLabel() }}</x-ui.badge>
                @if($disputedLineCount > 0)
                <x-ui.badge variant="red">{{ __(':count line(s) need investigation', ['count' => $disputedLineCount]) }}</x-ui.badge>
                @endif
            </div>
        </div>
        <a href="{{ route('courier.settlements.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300 mt-4 sm:mt-0">{{ __('Back to list') }}</a>
    </div>

    {{-- Header --}}
    <x-ui.card class="mb-6">
        <dl class="grid grid-cols-1 md:grid-cols-3 gap-6">
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Settlement date') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $settlement->settlement_date->format('Y-m-d') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Reconciled by') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">
                    {{ $settlement->reconciler?->full_name ?? $settlement->reconciler?->username }}
                    · {{ $settlement->reconciled_at?->format('Y-m-d H:i') }}
                </dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Credited account') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">
                    {{ __('Online channel') }} @if($settlement->cashAccount?->branch) · {{ $settlement->cashAccount->branch->name }} @endif
                </dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Total COD collected') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ number_format((float) $settlement->total_cod_collected, 2) }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Courier charges / COD fees') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">
                    {{ number_format((float) $settlement->total_courier_charges, 2) }} /
                    {{ number_format((float) $settlement->total_cod_fees, 2) }}
                </dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Other deductions (derived)') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ number_format((float) $settlement->total_deductions, 2) }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Net amount received') }}</dt>
                <dd class="mt-1 text-sm font-semibold text-gray-900 dark:text-white">{{ number_format((float) $settlement->net_amount_received, 2) }}</dd>
            </div>
            @if($settlement->notes)
            <div class="md:col-span-2">
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Notes') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $settlement->notes }}</dd>
            </div>
            @endif
        </dl>
    </x-ui.card>

    {{-- Lines --}}
    <div class="rounded-lg border border-border bg-surface shadow-xs overflow-hidden mb-6">
        <div class="px-6 py-4 border-b border-border">
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('Settlement lines') }}</h2>
        </div>
        <div class="scrollbar-thin overflow-x-auto">
            <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Reference') }}" />
                        <x-ui.table.th label="{{ __('Order') }}" />
                        <x-ui.table.th label="{{ __('Collected') }}" numeric />
                        <x-ui.table.th label="{{ __('Charge / Fee') }}" numeric />
                        <x-ui.table.th label="{{ __('Net') }}" numeric />
                        <x-ui.table.th label="{{ __('Match status') }}" />
                        <x-ui.table.th label="{{ __('Short / Over') }}" numeric />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach($settlement->lines as $line)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                        <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $line->courier_tracking_ref ?? '—' }}</x-ui.table.td>
                        <x-ui.table.td class="text-gray-900! dark:text-white!">
                            @if($line->online_order_id && $line->order)
                            <a href="{{ route('online.orders.show', $line->order) }}" wire:navigate class="hover:underline">
                                {{ $line->order->order_number }}
                            </a>
                            @else
                            —
                            @endif
                        </x-ui.table.td>
                        <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $line->cod_collected, 2) }}</x-ui.table.td>
                        <x-ui.table.td numeric>{{ number_format((float) $line->courier_charge, 2) }} / {{ number_format((float) $line->cod_fee, 2) }}</x-ui.table.td>
                        <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $line->net_amount, 2) }}</x-ui.table.td>
                        <x-ui.table.td>
                            @php
                                // docs/22 §3.1 mapping: matched=emerald, short/attention=amber,
                                // duplicate/excess(dup-style)=amber+gray variants, unknown=red.
                                $matchVariant = match($line->match_status) {
                                    'matched'   => 'emerald',
                                    'short'     => 'amber',
                                    'excess'    => 'amber',
                                    'duplicate' => 'red',
                                    default     => 'red',
                                };
                            @endphp
                            <x-ui.badge :variant="$matchVariant">{{ $matchLabels[$line->match_status] }}</x-ui.badge>
                        </x-ui.table.td>
                        <x-ui.table.td numeric class="@if(in_array($line->match_status, ['short', 'excess'])) text-amber-700! dark:text-amber-300! font-medium @else text-gray-400! @endif">
                            @if(in_array($line->match_status, ['short', 'excess']) && $line->order)
                            {{ number_format((float) $line->cod_collected - (float) $line->order->total_amount, 2) }}
                            @else
                            —
                            @endif
                        </x-ui.table.td>
                    </tr>
                    @endforeach
                </tbody>
            </x-ui.table.table>
        </div>
    </div>
</div>
