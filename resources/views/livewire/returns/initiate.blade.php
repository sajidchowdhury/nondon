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
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif

    {{-- Lookup --}}
    <x-ui.card class="mb-6">
        <x-ui.field label="{{ __('Original sale (invoice number, phone, or barcode)') }}" name="lookup">
            <div class="flex flex-col sm:flex-row gap-3">
                <x-ui.input id="ri-lookup" type="text" wire:model="lookup" wire:keydown.enter="findSale"
                    placeholder="{{ __('e.g. INV-25-00123 / 01712... / NND-25-00045') }}" />
                <x-ui.button type="button" wire:click="findSale" wire:loading.attr="disabled">
                    <span wire:loading.remove wire:target="findSale">{{ __('Find Sale') }}</span>
                    <span wire:loading wire:target="findSale">{{ __('Searching...') }}</span>
                </x-ui.button>
            </div>
        </x-ui.field>
        @error('lookup') <x-ui.error :message="$message" /> @enderror
        @if($lookupError)
        <p class="mt-2 text-sm text-red-600">{{ $lookupError }}</p>
        @endif
    </x-ui.card>

    {{-- Ambiguous candidates --}}
    @if(count($candidates) > 0)
    <x-ui.card title="{{ __('Matching completed sales') }}" class="mb-6">
        <div class="scrollbar-thin overflow-x-auto">
            <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Invoice') }}" />
                        <x-ui.table.th label="{{ __('Date') }}" />
                        <x-ui.table.th label="{{ __('Customer') }}" />
                        <x-ui.table.th label="{{ __('Total') }}" numeric />
                        <x-ui.table.th label="{{ __('Actions') }}" numeric />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach($candidates as $candidate)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                        <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $candidate['invoice_number'] }}</x-ui.table.td>
                        <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $candidate['completed_at'] }}</x-ui.table.td>
                        <x-ui.table.td>{{ $candidate['customer'] ?? __('N/A') }}</x-ui.table.td>
                        <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format($candidate['total_amount'], 2) }}</x-ui.table.td>
                        <x-ui.table.row-actions>
                            <button type="button" wire:click="chooseCandidate({{ $candidate['id'] }})" class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('Select') }}</button>
                        </x-ui.table.row-actions>
                    </tr>
                    @endforeach
                </tbody>
            </x-ui.table.table>
        </div>
    </x-ui.card>
    @endif

    {{-- Found sale + item selection --}}
    @if($sale)
    <x-ui.card class="mb-6">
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

        <div class="scrollbar-thin overflow-x-auto">
            <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Return') }}" class="w-8" />
                        <x-ui.table.th label="{{ __('Product') }}" />
                        <x-ui.table.th label="{{ __('Size') }}" />
                        <x-ui.table.th label="{{ __('Barcode') }}" />
                        <x-ui.table.th label="{{ __('Price') }}" numeric />
                        <x-ui.table.th label="{{ __('Defective') }}" />
                        <x-ui.table.th label="{{ __('Status') }}" />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach($sale->items as $item)
                    @php $alreadyReturned = in_array($item->id, $returnedLineIds); @endphp
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                        <x-ui.table.td>
                            @if($alreadyReturned)
                            <span title="{{ __('Already returned') }}">—</span>
                            @else
                            <x-ui.checkbox wire:model.live="selected.{{ $item->garment_id }}" aria-label="{{ __('Return this item') }}" />
                            @endif
                        </x-ui.table.td>
                        <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $item->product?->name ?? '(unknown product)' }}</x-ui.table.td>
                        <x-ui.table.td>{{ $item->productSize?->size_label ?? __('—') }}</x-ui.table.td>
                        <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $item->garment?->barcode }}</x-ui.table.td>
                        <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $item->final_price, 2) }}</x-ui.table.td>
                        <x-ui.table.td>
                            @if(!$alreadyReturned && ($selected[$item->garment_id] ?? false))
                            <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                <x-ui.checkbox wire:model.live="defective.{{ $item->garment_id }}" aria-label="{{ __('Mark defective') }}" />
                                {{ __('Defective') }}
                            </label>
                            @else
                            <span class="text-gray-400 dark:text-gray-500 text-sm">—</span>
                            @endif
                        </x-ui.table.td>
                        <x-ui.table.td>
                            @if($alreadyReturned)
                            <x-ui.badge variant="gray">{{ __('Returned') }}</x-ui.badge>
                            @else
                            <x-ui.badge variant="emerald">{{ __('Returnable') }}</x-ui.badge>
                            @endif
                        </x-ui.table.td>
                    </tr>
                    @endforeach
                </tbody>
            </x-ui.table.table>
        </div>

        <p class="mt-3 text-xs text-gray-400 dark:text-gray-500">
            {{ __('Refunds are computed from the original sale prices. Defective items are routed to the damaged-stock flow at completion (WF-12).') }}
        </p>

        {{-- Reason + submit --}}
        <div class="mt-4">
            <x-ui.field label="{{ __('Return reason (required)') }}" name="reason">
                <x-ui.textarea id="ri-reason" wire:model="reason" rows="2" placeholder="{{ __('Why is the customer returning these items?') }}"></x-ui.textarea>
            </x-ui.field>
        </div>

        @foreach($initiateErrors as $field => $messages)
        @foreach((array) $messages as $message)
        <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
        @endforeach
        @endforeach

        <div class="mt-4 flex justify-end">
            <x-ui.button type="button" wire:click="initiate" wire:loading.attr="disabled">
                <span wire:loading.remove wire:target="initiate">{{ __('Initiate Return') }}</span>
                <span wire:loading wire:target="initiate">{{ __('Initiating...') }}</span>
            </x-ui.button>
        </div>
    </x-ui.card>
    @endif
</div>
