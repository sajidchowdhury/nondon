<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Receive Transfer') }} {{ $transfer->request_number }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                {{ $transfer->fromBranch?->name }} → {{ $transfer->toBranch?->name }}
            </p>
        </div>
        <a href="{{ route('transfers.show', $transfer) }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-300 mt-4 sm:mt-0">{{ __('Back to transfer') }}</a>
    </div>

    @if($scanError)
    <div class="mb-4 rounded-md bg-red-50 dark:bg-red-950/50 p-3">
        <p class="text-sm text-red-800 dark:text-red-300">{{ $scanError }}</p>
    </div>
    @endif

    {{-- Mode toggle — quantity is the default (the challan speaks sizes + counts) --}}
    <x-ui.card class="mb-6">
        <div class="flex space-x-4">
            <label class="inline-flex items-center text-sm text-gray-700 dark:text-gray-300">
                <x-ui.radio wire:model.live="mode" value="quantity" class="mr-2" />
                {{ __('Quantity mode') }}
            </label>
            <label class="inline-flex items-center text-sm text-gray-700 dark:text-gray-300">
                <x-ui.radio wire:model.live="mode" value="scan" class="mr-2" />
                {{ __('Scan mode') }}
            </label>
        </div>
    </x-ui.card>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {{-- Left: scan input or quantity entry --}}
        <div class="space-y-4">
            @if($mode === 'scan')
            <x-ui.card>
                <x-ui.field label="{{ __('Scan garment barcode') }}" name="scanInput">
                    <div class="flex space-x-2">
                        <x-ui.input wire:keydown.enter="scanBarcode" wire:model="scanInput" type="text" autofocus placeholder="NND-25-00001" class="flex-1" />
                        <x-ui.button wire:click="scanBarcode">+</x-ui.button>
                    </div>
                </x-ui.field>
            </x-ui.card>
            @else
            <x-ui.card>
                <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Enter received quantities') }}</h3>
                <p class="text-xs text-gray-500 dark:text-gray-400 mb-3">{{ __('Counts start at the dispatched quantity — lower a number only for what did not arrive. Confirming with everything as-is means the delivery was complete.') }}</p>
                @foreach($quantityGroups as $key => $items)
                <div class="mb-3">
                    <label class="block text-xs text-gray-600 dark:text-gray-400 mb-1">{{ $key }} ({{ __('dispatched') }}: {{ $items->count() }})</label>
                    <x-ui.input wire:model="quantityInputs.{{ $key }}" type="number" min="0" max="{{ $items->count() }}" />
                </div>
                @endforeach
                <button wire:click="applyQuantities" class="mt-2 text-sm text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('Update the summary') }}</button>
            </x-ui.card>
            @endif
        </div>

        {{-- Right: received / missing summary --}}
        <x-ui.card>
            <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-3">{{ __('Receiving summary') }}</h3>
            <div class="space-y-2 text-sm">
                <div class="flex justify-between">
                    <span class="text-gray-600 dark:text-gray-400">{{ __('Expected') }}</span>
                    <span class="font-medium text-gray-900 dark:text-white">{{ $expectedItems->count() }}</span>
                </div>
                <div class="flex justify-between text-brand-600 dark:text-brand-400">
                    <span>{{ __('Received') }}</span>
                    <span class="font-medium">{{ $receivedCount }}</span>
                </div>
                @if($missingCount > 0)
                <div class="flex justify-between text-amber-600 dark:text-amber-400">
                    <span>{{ __('Missing') }}</span>
                    <span class="font-medium">{{ $missingCount }}</span>
                </div>
                @endif
                @if($excessCount > 0)
                <div class="flex justify-between text-red-600 dark:text-red-400">
                    <span>{{ __('Excess') }}</span>
                    <span class="font-medium">{{ $excessCount }}</span>
                </div>
                @endif
            </div>

            @if($hasDiscrepancy)
            <div class="mt-4 border-t border-gray-200 dark:border-gray-700 pt-3">
                <x-ui.field label="{{ __('Discrepancy reason') }} *" name="discrepancyReason">
                    <x-ui.textarea wire:model="discrepancyReason" rows="2"></x-ui.textarea>
                </x-ui.field>
                <p class="mt-1 text-xs text-gray-500">{{ __('Required when there are missing or excess garments.') }}</p>
            </div>
            @endif

            {{-- List of confirmed-received garment ids (for transparency) --}}
            @if(! empty($receivedGarmentIds))
            <div class="mt-3 border-t border-gray-200 dark:border-gray-700 pt-3">
                <p class="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">{{ __('Confirmed received garments') }} ({{ count($receivedGarmentIds) }})</p>
                <ul class="max-h-32 overflow-y-auto space-y-0.5">
                    @foreach($receivedGarmentIds as $gid)
                    <li class="text-xs text-gray-700 dark:text-gray-300">#{{ $gid }}</li>
                    @endforeach
                </ul>
            </div>
            @endif
        </x-ui.card>
    </div>

    {{-- Dispatched items table --}}
    <x-ui.card class="overflow-hidden mt-6" padding="{{ false }}">
        <div class="scrollbar-thin overflow-x-auto">
            <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Garment') }}" />
                        <x-ui.table.th label="{{ __('Product') }}" />
                        <x-ui.table.th label="{{ __('Status') }}" numeric />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach($expectedItems as $item)
                    @php
                        $isReceived = in_array($item->garment_id, $receivedGarmentIds);
                    @endphp
                    <tr class="{{ $isReceived ? 'bg-brand-50 dark:bg-brand-950/50' : '' }}">
                        <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $item->garment?->barcode ?? '#' . $item->garment_id }}</x-ui.table.td>
                        <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $item->product?->name }}@if($item->productSize?->size_label) ({{ $item->productSize->size_label }})@endif</x-ui.table.td>
                        <x-ui.table.td class="text-center">
                            @if($isReceived)
                            <x-ui.badge variant="emerald">{{ __('Received') }}</x-ui.badge>
                            @else
                            <x-ui.badge variant="amber">{{ __('Not received') }}</x-ui.badge>
                            @endif
                        </x-ui.table.td>
                    </tr>
                    @endforeach
                </tbody>
            </x-ui.table.table>
        </div>
    </x-ui.card>

    {{-- Confirm button --}}
    <div class="flex justify-end mt-6">
        <x-ui.button wire:click="confirmReceipt" wire:loading.attr="disabled">
            <span wire:loading.remove>{{ __('Confirm Receipt') }}</span>
            <span wire:loading>{{ __('Processing...') }}</span>
        </x-ui.button>
    </div>
</div>
