<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Customer Details') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $customer->display_name }}</p>
        </div>
        @can('update', $customer)
        <a href="{{ route('customers.edit', $customer) }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm">
            {{ __('Edit Customer') }}
        </a>
        @endcan
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-green-50 dark:bg-green-900 p-4">
        <p class="text-sm text-green-800 dark:text-green-200">{{ session('success') }}</p>
    </div>
    @endif

    {{-- Customer info --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
        <dl class="grid grid-cols-1 md:grid-cols-2 gap-6">
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Phone') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $customer->phone }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Name') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $customer->name ?? __('N/A') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Type') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $customer->type_label }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Status') }}</dt>
                <dd class="mt-1">
                    @if($customer->is_active)
                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200">{{ __('Active') }}</span>
                    @elseif($customer->isMerged())
                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200">{{ __('Merged') }}</span>
                    @else
                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200">{{ __('Inactive') }}</span>
                    @endif
                </dd>
            </div>
            @if($customer->address)
            <div class="md:col-span-2">
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Address') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $customer->address }}</dd>
            </div>
            @endif
            @if($customer->merged_into_id)
            <div class="md:col-span-2">
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Merged Into') }}</dt>
                <dd class="mt-1 text-sm">
                    <a href="{{ route('customers.show', $customer->mergedInto) }}" wire:navigate class="text-emerald-600 hover:text-emerald-900">{{ $customer->mergedInto?->display_name ?? __('N/A') }}</a>
                </dd>
            </div>
            @endif
        </dl>
    </div>

    {{-- Purchase history (Session 3.10 — completed sales only; returns history is Phase 5) --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6">
        <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-3">{{ __('Purchase History') }}</h3>
        @if($history->isEmpty())
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No completed purchases yet. This customer has not made any sale.') }}</p>
        @else
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Invoice') }}</th>
                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Date') }}</th>
                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Branch') }}</th>
                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Salesperson') }}</th>
                        <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Items') }}</th>
                        <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Total') }}</th>
                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Payment') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach($history as $invoice)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700">
                        <td class="px-4 py-3 text-sm font-mono text-gray-900 dark:text-white">
                            <a href="{{ route('pos.print-receipt', $invoice) }}" wire:navigate class="text-emerald-600 hover:text-emerald-900">{{ $invoice->invoice_number }}</a>
                        </td>
                        <td class="px-4 py-3 text-sm text-gray-900 dark:text-white">{{ $invoice->completed_at?->format('Y-m-d H:i') }}</td>
                        <td class="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">{{ $invoice->branch?->code }}</td>
                        <td class="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">{{ $invoice->salesperson?->full_name ?? $invoice->salesperson?->username ?? __('N/A') }}</td>
                        <td class="px-4 py-3 text-sm text-center text-gray-900 dark:text-white">{{ $invoice->items->count() }}</td>
                        <td class="px-4 py-3 text-sm text-right text-gray-900 dark:text-white">{{ number_format((float) $invoice->total_amount, 2) }}</td>
                        <td class="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">
                            {{ $invoice->payments->pluck('payment_method')->implode(', ') ?: __('—') }}
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="mt-3 text-xs text-gray-400 dark:text-gray-500">{{ __('Completed sales only.') }}</p>
        @endif
    </div>

    {{-- Return history (Session 5.5 — the Phase 3 placeholder replaced) --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mt-6">
        <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-3">{{ __('Return History') }}</h3>
        @if($returnHistory->isEmpty())
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No completed returns yet for this customer.') }}</p>
        @else
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Return') }}</th>
                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Original Invoice') }}</th>
                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Date') }}</th>
                        <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Branch') }}</th>
                        <th class="px-4 py-3 text-center text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Items') }}</th>
                        <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Refund Total') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach($returnHistory as $return)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700">
                        <td class="px-4 py-3 text-sm font-mono text-gray-900 dark:text-white">
                            <a href="{{ route('returns.show', $return) }}" wire:navigate class="text-emerald-600 hover:text-emerald-900">{{ $return->return_number }}</a>
                        </td>
                        <td class="px-4 py-3 text-sm font-mono text-gray-900 dark:text-white">{{ $return->originalSaleInvoice?->invoice_number ?? __('—') }}</td>
                        <td class="px-4 py-3 text-sm text-gray-900 dark:text-white">{{ $return->completed_at?->format('Y-m-d H:i') }}</td>
                        <td class="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">{{ $return->branch?->code }}</td>
                        <td class="px-4 py-3 text-sm text-center text-gray-900 dark:text-white">{{ $return->items->count() }}</td>
                        <td class="px-4 py-3 text-sm text-right text-gray-900 dark:text-white">{{ number_format((float) $return->total_refund_amount, 2) }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif
    </div>
</div>
