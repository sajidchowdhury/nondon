<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('New Return') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Process a customer return (WF-10) — look up the original sale by invoice number, customer phone, or garment barcode.') }}</p>
        </div>
        <a href="{{ route('returns.index') }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 text-sm font-medium rounded-md shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700">
            {{ __('All Returns') }}
        </a>
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-green-50 dark:bg-green-900 p-4">
        <p class="text-sm text-green-800 dark:text-green-200">{{ session('success') }}</p>
    </div>
    @endif

    {{-- Lookup --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-4 mb-6">
        <label for="ri-lookup" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Original sale (invoice number, phone, or barcode)') }}</label>
        <div class="flex flex-col sm:flex-row gap-3">
            <input id="ri-lookup" type="text" wire:model="lookup" wire:keydown.enter="findSale"
                placeholder="{{ __('e.g. INV-25-00123 / 01712... / NND-25-00045') }}"
                class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white" />
            <button type="button" wire:click="findSale" wire:loading.attr="disabled"
                class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                <span wire:loading.remove wire:target="findSale">{{ __('Find Sale') }}</span>
                <span wire:loading wire:target="findSale">{{ __('Searching...') }}</span>
            </button>
        </div>
        @error('lookup') <p class="mt-2 text-sm text-red-600">{{ $message }}</p> @enderror
        @if($lookupError)
        <p class="mt-2 text-sm text-red-600">{{ $lookupError }}</p>
        @endif
    </div>

    {{-- Ambiguous candidates --}}
    @if(count($candidates) > 0)
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-4 mb-6">
        <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-3">{{ __('Matching completed sales') }}</h3>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Invoice') }}</th>
                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Date') }}</th>
                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Customer') }}</th>
                        <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Total') }}</th>
                        <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach($candidates as $candidate)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700">
                        <td class="px-4 py-2 text-sm font-mono text-gray-900 dark:text-white">{{ $candidate['invoice_number'] }}</td>
                        <td class="px-4 py-2 text-sm text-gray-900 dark:text-white">{{ $candidate['completed_at'] }}</td>
                        <td class="px-4 py-2 text-sm text-gray-500 dark:text-gray-400">{{ $candidate['customer'] ?? __('N/A') }}</td>
                        <td class="px-4 py-2 text-sm text-right text-gray-900 dark:text-white">{{ number_format($candidate['total_amount'], 2) }}</td>
                        <td class="px-4 py-2 text-right text-sm">
                            <button type="button" wire:click="chooseCandidate({{ $candidate['id'] }})" class="text-emerald-600 hover:text-emerald-900">{{ __('Select') }}</button>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    @endif

    {{-- Found sale + item selection --}}
    @if($sale)
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-4">
            <div>
                <h3 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('Original Sale') }}: <span class="font-mono">{{ $sale->invoice_number }}</span></h3>
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ __('Completed') }}: {{ $sale->completed_at?->format('Y-m-d H:i') }}
                    @if($sale->customer) — {{ __('Customer') }}: {{ $sale->customer->phone }}@if($sale->customer->name) · {{ $sale->customer->name }}@endif @endif
                </p>
            </div>
            <div class="text-right">
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Sale total') }}</p>
                <p class="text-lg font-semibold text-gray-900 dark:text-white">{{ number_format((float) $sale->total_amount, 2) }}</p>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase w-8">{{ __('Return') }}</th>
                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Product') }}</th>
                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Size') }}</th>
                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Barcode') }}</th>
                        <th class="px-4 py-2 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Price') }}</th>
                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Defective') }}</th>
                        <th class="px-4 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Status') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach($sale->items as $item)
                    @php $alreadyReturned = in_array($item->id, $returnedLineIds); @endphp
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700">
                        <td class="px-4 py-2">
                            @if($alreadyReturned)
                            <span title="{{ __('Already returned') }}">—</span>
                            @else
                            <input type="checkbox" wire:model.live="selected.{{ $item->garment_id }}" aria-label="{{ __('Return this item') }}"
                                class="h-4 w-4 text-emerald-600 focus:ring-emerald-500 border-gray-300 rounded" />
                            @endif
                        </td>
                        <td class="px-4 py-2 text-sm text-gray-900 dark:text-white">{{ $item->product?->name ?? '(unknown product)' }}</td>
                        <td class="px-4 py-2 text-sm text-gray-500 dark:text-gray-400">{{ $item->productSize?->size_label ?? __('—') }}</td>
                        <td class="px-4 py-2 text-sm font-mono text-gray-900 dark:text-white">{{ $item->garment?->barcode }}</td>
                        <td class="px-4 py-2 text-sm text-right text-gray-900 dark:text-white">{{ number_format((float) $item->final_price, 2) }}</td>
                        <td class="px-4 py-2">
                            @if(!$alreadyReturned && ($selected[$item->garment_id] ?? false))
                            <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                <input type="checkbox" wire:model.live="defective.{{ $item->garment_id }}" aria-label="{{ __('Mark defective') }}"
                                    class="h-4 w-4 text-red-600 focus:ring-red-500 border-gray-300 rounded" />
                                {{ __('Defective') }}
                            </label>
                            @else
                            <span class="text-gray-400 dark:text-gray-500 text-sm">—</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-sm">
                            @if($alreadyReturned)
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200">{{ __('Returned') }}</span>
                            @else
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200">{{ __('Returnable') }}</span>
                            @endif
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <p class="mt-3 text-xs text-gray-400 dark:text-gray-500">
            {{ __('Refunds are computed from the original sale prices. Defective items are routed to the damaged-stock flow at completion (WF-12).') }}
        </p>

        {{-- Reason + submit --}}
        <div class="mt-4">
            <label for="ri-reason" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Return reason (required)') }}</label>
            <textarea id="ri-reason" wire:model="reason" rows="2" placeholder="{{ __('Why is the customer returning these items?') }}"
                class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white"></textarea>
        </div>

        @foreach($initiateErrors as $field => $messages)
        @foreach((array) $messages as $message)
        <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
        @endforeach
        @endforeach

        <div class="mt-4 flex justify-end">
            <button type="button" wire:click="initiate" wire:loading.attr="disabled"
                class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                <span wire:loading.remove wire:target="initiate">{{ __('Initiate Return') }}</span>
                <span wire:loading wire:target="initiate">{{ __('Initiating...') }}</span>
            </button>
        </div>
    </div>
    @endif
</div>
