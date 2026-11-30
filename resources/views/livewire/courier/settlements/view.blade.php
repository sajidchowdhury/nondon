<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Courier Settlement') }} {{ $settlement->settlement_number }}</h1>
            <div class="mt-2 flex flex-wrap items-center gap-2">
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200">
                    {{ $settlement->statusLabel() }}
                </span>
                @if($disputedLineCount > 0)
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200">
                    {{ __(':count line(s) need investigation', ['count' => $disputedLineCount]) }}
                </span>
                @endif
            </div>
        </div>
        <a href="{{ route('courier.settlements.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 mt-4 sm:mt-0">{{ __('Back to list') }}</a>
    </div>

    {{-- Header --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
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
    </div>

    {{-- Lines --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
        <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('Settlement lines') }}</h2>
        </div>
        <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
            <thead class="bg-gray-50 dark:bg-gray-700">
                <tr>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Reference') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Order') }}</th>
                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Collected') }}</th>
                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Charge / Fee') }}</th>
                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Net') }}</th>
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Match status') }}</th>
                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-300 uppercase tracking-wider">{{ __('Short / Over') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                @foreach($settlement->lines as $line)
                <tr>
                    <td class="px-4 py-3 text-sm text-gray-900 dark:text-white">{{ $line->courier_tracking_ref ?? '—' }}</td>
                    <td class="px-4 py-3 text-sm text-gray-900 dark:text-white">
                        @if($line->online_order_id && $line->order)
                        <a href="{{ route('online.orders.show', $line->order) }}" wire:navigate class="text-gray-900 dark:text-white hover:underline">
                            {{ $line->order->order_number }}
                        </a>
                        @else
                        —
                        @endif
                    </td>
                    <td class="px-4 py-3 text-sm text-right text-gray-900 dark:text-white">{{ number_format((float) $line->cod_collected, 2) }}</td>
                    <td class="px-4 py-3 text-sm text-right text-gray-500 dark:text-gray-400">
                        {{ number_format((float) $line->courier_charge, 2) }} / {{ number_format((float) $line->cod_fee, 2) }}
                    </td>
                    <td class="px-4 py-3 text-sm text-right text-gray-900 dark:text-white">{{ number_format((float) $line->net_amount, 2) }}</td>
                    <td class="px-4 py-3 text-sm">
                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium
                            @switch($line->match_status)
                                @case('matched') bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200 @break
                                @case('short') bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200 @break
                                @case('excess') bg-purple-100 text-purple-800 dark:bg-purple-900 dark:text-purple-200 @break
                                @case('duplicate') bg-orange-100 text-orange-800 dark:bg-orange-900 dark:text-orange-200 @break
                                @default bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200
                            @endswitch">
                            {{ $matchLabels[$line->match_status] }}
                        </span>
                    </td>
                    <td class="px-4 py-3 text-sm text-right
                        @if(in_array($line->match_status, ['short', 'excess']))
                        text-amber-700 dark:text-amber-300 font-medium
                        @else
                        text-gray-400
                        @endif">
                        @if(in_array($line->match_status, ['short', 'excess']) && $line->order)
                        {{ number_format((float) $line->cod_collected - (float) $line->order->total_amount, 2) }}
                        @else
                        —
                        @endif
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
