<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Purchase Details') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $purchase->purchase_number }}</p>
        </div>
        <div class="mt-4 sm:mt-0 flex gap-2">
            @can('update', $purchase)
            <a href="{{ route('purchases.edit', $purchase) }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('Edit') }}
            </a>
            @endcan
            @can('receive', $purchase)
            <a href="{{ route('purchases.receive', $purchase) }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('Receive Goods') }}
            </a>
            @endcan
        </div>
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif

    {{-- Status badge --}}
    <div class="mb-6">
        @switch($purchase->status)
            @case('draft') <x-ui.badge variant="gray">{{ __('Draft') }}</x-ui.badge> @break
            @case('confirmed') <x-ui.badge variant="amber">{{ __('Confirmed') }}</x-ui.badge> @break
            @case('partially_received') <x-ui.badge variant="amber">{{ __('Partially Received') }}</x-ui.badge> @break
            @case('received') <x-ui.badge variant="emerald">{{ __('Received') }}</x-ui.badge> @break
            @case('cancelled') <x-ui.badge variant="red">{{ __('Cancelled') }}</x-ui.badge> @break
        @endswitch
    </div>

    {{-- Header info --}}
    <x-ui.card class="mb-6">
        <dl class="grid grid-cols-1 md:grid-cols-3 gap-6">
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Supplier') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $purchase->supplier?->name ?? __('N/A') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Fiscal Year') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $purchase->fiscalYear?->name ?? __('N/A') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Purchase Date') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $purchase->purchase_date->format('M d, Y') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Expected Delivery') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $purchase->expected_delivery_date?->format('M d, Y') ?? __('N/A') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Created By') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $purchase->creator?->display_name ?? __('N/A') }}</dd>
            </div>
            @if($purchase->confirmed_at)
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Confirmed By') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $purchase->confirmer?->display_name ?? __('N/A') }}</dd>
            </div>
            @endif
            @if(auth()->user()?->hasRole('main_branch_admin'))
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Total Cost') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ number_format((float) $purchase->total_cost, 2) }}</dd>
            </div>
            @endif
            @if($purchase->notes)
            <div class="md:col-span-3">
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Notes') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white whitespace-pre-line">{{ $purchase->notes }}</dd>
            </div>
            @endif
        </dl>
    </x-ui.card>

    {{-- Line items --}}
    <x-ui.table.wrapper title="{{ __('Line Items') }}" class="mb-6">
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Product') }}" />
                    <x-ui.table.th label="{{ __('Size') }}" />
                    <x-ui.table.th label="{{ __('Ordered') }}" numeric />
                    <x-ui.table.th label="{{ __('Received') }}" numeric />
                    <x-ui.table.th label="{{ __('Remaining') }}" numeric />
                    @if(auth()->user()?->hasRole('main_branch_admin'))
                    <x-ui.table.th label="{{ __('Unit Cost') }}" numeric />
                    <x-ui.table.th label="{{ __('Line Total') }}" numeric />
                    @endif
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @foreach($purchase->items as $item)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $item->product?->code }} — {{ $item->product?->name }}</x-ui.table.td>
                    <x-ui.table.td>{{ $item->productSize?->size_label ?? __('N/A') }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $item->ordered_quantity }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $item->received_quantity }}</x-ui.table.td>
                    <x-ui.table.td numeric>{{ $item->remainingQuantity() }}</x-ui.table.td>
                    @if(auth()->user()?->hasRole('main_branch_admin'))
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $item->unit_cost, 2) }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $item->line_total }}</x-ui.table.td>
                    @endif
                </tr>
                @endforeach
            </tbody>
            @if(auth()->user()?->hasRole('main_branch_admin'))
            <tfoot class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <td colspan="6" class="px-4 py-3 text-right text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Grand Total') }}</td>
                    <td class="px-4 py-3 text-sm font-bold text-right tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $purchase->total_cost, 2) }}</td>
                </tr>
            </tfoot>
            @endif
        </x-ui.table.table>
    </x-ui.table.wrapper>

    {{-- Goods receipts --}}
    <div class="mt-6 rounded-lg border border-border bg-surface shadow-xs">
        <div class="border-b border-border px-5 py-3 flex items-center justify-between">
            <h3 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('Goods Receipts') }}</h3>
            @if($purchase->goodsReceipts->isNotEmpty())
            <a href="{{ route('goods-receipts.index') }}" wire:navigate class="text-sm text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('View All') }}</a>
            @endif
        </div>
        <div class="scrollbar-thin overflow-x-auto">
            @if($purchase->goodsReceipts->isNotEmpty())
            <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Receipt Number') }}" />
                        <x-ui.table.th label="{{ __('Date') }}" />
                        <x-ui.table.th label="{{ __('Received By') }}" />
                        <x-ui.table.th label="{{ __('Qty') }}" numeric />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach($purchase->goodsReceipts as $receipt)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                        <x-ui.table.td>
                            <a href="{{ route('goods-receipts.show', $receipt) }}" wire:navigate class="font-medium text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ $receipt->receipt_number }}</a>
                        </x-ui.table.td>
                        <x-ui.table.td>{{ $receipt->received_date->format('M d, Y') }}</x-ui.table.td>
                        <x-ui.table.td>{{ $receipt->receiver?->display_name ?? __('N/A') }}</x-ui.table.td>
                        <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $receipt->total_received_quantity }}</x-ui.table.td>
                    </tr>
                    @endforeach
                </tbody>
            </x-ui.table.table>
            @else
            <div class="px-6 py-12 text-center text-sm text-gray-500 dark:text-gray-400">
                {{ __('No goods receipts yet.') }}
                @can('receive', $purchase)
                <br><a href="{{ route('purchases.receive', $purchase) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('Receive goods now') }}</a>
                @endcan
            </div>
            @endif
        </div>
    </div>
</div>
