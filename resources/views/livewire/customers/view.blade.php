<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Customer Details') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $customer->display_name }}</p>
        </div>
        @can('update', $customer)
        <a href="{{ route('customers.edit', $customer) }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
            {{ __('Edit Customer') }}
        </a>
        @endcan
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif

    {{-- Customer info --}}
    <x-ui.card class="mb-6">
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
                    <x-ui.badge variant="emerald">{{ __('Active') }}</x-ui.badge>
                    @elseif($customer->isMerged())
                    <x-ui.badge variant="gray">{{ __('Merged') }}</x-ui.badge>
                    @else
                    <x-ui.badge variant="gray">{{ __('Inactive') }}</x-ui.badge>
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
                    <a href="{{ route('customers.show', $customer->mergedInto) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ $customer->mergedInto?->display_name ?? __('N/A') }}</a>
                </dd>
            </div>
            @endif
        </dl>
    </x-ui.card>

    {{-- Purchase history (Session 3.10 — completed sales only; returns history is Phase 5) --}}
    <div class="mb-6">
        <x-ui.table.wrapper title="{{ __('Purchase History') }}">
            @if($history->isEmpty())
            <div class="px-5 py-10 text-center">
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No completed purchases yet. This customer has not made any sale.') }}</p>
            </div>
            @else
            <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Invoice') }}" />
                        <x-ui.table.th label="{{ __('Date') }}" />
                        <x-ui.table.th label="{{ __('Branch') }}" />
                        <x-ui.table.th label="{{ __('Salesperson') }}" />
                        <x-ui.table.th label="{{ __('Items') }}" numeric />
                        <x-ui.table.th label="{{ __('Total') }}" numeric />
                        <x-ui.table.th label="{{ __('Payment') }}" />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach($history as $invoice)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                        <x-ui.table.td class="font-mono">
                            <a href="{{ route('pos.print-receipt', $invoice) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ $invoice->invoice_number }}</a>
                        </x-ui.table.td>
                        <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $invoice->completed_at?->format('Y-m-d H:i') }}</x-ui.table.td>
                        <x-ui.table.td>{{ $invoice->branch?->code }}</x-ui.table.td>
                        <x-ui.table.td>{{ $invoice->salesperson?->full_name ?? $invoice->salesperson?->username ?? __('N/A') }}</x-ui.table.td>
                        <x-ui.table.td numeric class="text-center! text-gray-900! dark:text-white!">{{ $invoice->items->count() }}</x-ui.table.td>
                        <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $invoice->total_amount, 2) }}</x-ui.table.td>
                        <x-ui.table.td>{{ $invoice->payments->pluck('payment_method')->implode(', ') ?: __('—') }}</x-ui.table.td>
                    </tr>
                    @endforeach
                </tbody>
            </x-ui.table.table>
            @endif
        </x-ui.table.wrapper>
        @if(!$history->isEmpty())
        <p class="mt-3 text-xs text-gray-400 dark:text-gray-500">{{ __('Completed sales only.') }}</p>
        @endif
    </div>

    {{-- Return history (Session 5.5 — the Phase 3 placeholder replaced) --}}
    <x-ui.table.wrapper title="{{ __('Return History') }}">
        @if($returnHistory->isEmpty())
        <div class="px-5 py-10 text-center">
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No completed returns yet for this customer.') }}</p>
        </div>
        @else
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Return') }}" />
                    <x-ui.table.th label="{{ __('Original Invoice') }}" />
                    <x-ui.table.th label="{{ __('Date') }}" />
                    <x-ui.table.th label="{{ __('Branch') }}" />
                    <x-ui.table.th label="{{ __('Items') }}" numeric />
                    <x-ui.table.th label="{{ __('Refund Total') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @foreach($returnHistory as $return)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-mono">
                        <a href="{{ route('returns.show', $return) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ $return->return_number }}</a>
                    </x-ui.table.td>
                    <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $return->originalSaleInvoice?->invoice_number ?? __('—') }}</x-ui.table.td>
                    <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $return->completed_at?->format('Y-m-d H:i') }}</x-ui.table.td>
                    <x-ui.table.td>{{ $return->branch?->code }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-center! text-gray-900! dark:text-white!">{{ $return->items->count() }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $return->total_refund_amount, 2) }}</x-ui.table.td>
                </tr>
                @endforeach
            </tbody>
        </x-ui.table.table>
        @endif
    </x-ui.table.wrapper>
</div>
