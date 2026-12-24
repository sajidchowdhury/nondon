<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Goods Receipt') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $receipt->receipt_number }}</p>
        </div>
        <a href="{{ route('goods-receipts.index') }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md shadow-sm text-sm font-medium text-gray-700 dark:text-gray-300 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700">
            {{ __('Back to Receipts') }}
        </a>
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif

    {{-- Receipt header --}}
    <x-ui.card class="mb-6">
        <dl class="grid grid-cols-1 md:grid-cols-4 gap-6">
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Receipt Number') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $receipt->receipt_number }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Purchase') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">
                    <a href="{{ route('purchases.show', $receipt->purchase) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">
                        {{ $receipt->purchase?->purchase_number }}
                    </a>
                </dd>
            </div>
            @if(auth()->user()?->hasRole('main_branch_admin'))
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Supplier') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $receipt->purchase?->supplier?->name ?? __('N/A') }}</dd>
            </div>
            @endif
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Received Date') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $receipt->received_date->format('M d, Y') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Received By') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $receipt->receiver?->display_name ?? __('N/A') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Total Received') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $receipt->total_received_quantity }} {{ __('garments') }}</dd>
            </div>
            @if($receipt->notes)
            <div class="md:col-span-4">
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Notes') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white whitespace-pre-line">{{ $receipt->notes }}</dd>
            </div>
            @endif
        </dl>
    </x-ui.card>

    {{-- Generated garments --}}
    <x-ui.table.wrapper title="{{ __('Generated Garment Identities') }} · {{ $receipt->garments->count() }} {{ __('garments') }}">
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Barcode') }}" />
                    <x-ui.table.th label="{{ __('Serial') }}" />
                    <x-ui.table.th label="{{ __('Product') }}" />
                    <x-ui.table.th label="{{ __('Size') }}" />
                    @if(auth()->user()?->hasRole('main_branch_admin'))
                    <x-ui.table.th label="{{ __('Cost') }}" numeric />
                    @endif
                    <x-ui.table.th label="{{ __('Status') }}" />
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @foreach($receipt->garments as $garment)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $garment->barcode }}</x-ui.table.td>
                    <x-ui.table.td class="font-mono">{{ $garment->fiscal_year_serial }}</x-ui.table.td>
                    <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $garment->product?->name }}</x-ui.table.td>
                    <x-ui.table.td>{{ $garment->productSize?->size_label ?? __('N/A') }}</x-ui.table.td>
                    @if(auth()->user()?->hasRole('main_branch_admin'))
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $garment->getRawOriginal('purchase_cost'), 2) }}</x-ui.table.td>
                    @endif
                    <x-ui.table.td>
                        <x-ui.badge variant="emerald">{{ __('Available') }}</x-ui.badge>
                    </x-ui.table.td>
                </tr>
                @endforeach
            </tbody>
        </x-ui.table.table>
    </x-ui.table.wrapper>

    {{-- Print labels placeholder (Session 2.7) --}}
    <x-ui.card class="mt-6" title="{{ __('Print Barcode Labels') }}">
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Label printing will be available in Session 2.7.') }}</p>
    </x-ui.card>
</div>
