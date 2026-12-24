<div class="space-y-6">
    <div>
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Print Labels') }}</h1>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
            {{ __('Select garments by receipt or ID range, choose a label format, preview, then print.') }}
        </p>
    </div>

    <x-ui.card class="space-y-6">
        {{-- Selection mode --}}
        <div>
            <x-ui.label>{{ __('Select Garments') }}</x-ui.label>
            <div class="mt-2 flex items-center space-x-6">
                <label class="inline-flex items-center cursor-pointer">
                    <x-ui.radio wire:model="selectionMode" value="receipt" />
                    <span class="ml-2 text-sm text-gray-700 dark:text-gray-300">{{ __('By Goods Receipt') }}</span>
                </label>
                <label class="inline-flex items-center cursor-pointer">
                    <x-ui.radio wire:model="selectionMode" value="range" />
                    <span class="ml-2 text-sm text-gray-700 dark:text-gray-300">{{ __('By Garment ID Range') }}</span>
                </label>
            </div>
        </div>

        @if($selectionMode === 'receipt')
            {{-- Receipt selector --}}
            <x-ui.field label="{{ __('Goods Receipt') }}" name="receiptId">
                <x-ui.select id="receipt" wire:model="receiptId" class="mt-1 max-w-2xl!">
                    <option value="">— {{ __('Select a receipt') }} —</option>
                    @foreach($receipts as $receipt)
                        <option value="{{ $receipt->id }}">
                            {{ $receipt->receipt_number }} — {{ $receipt->purchase?->purchase_number }} ({{ $receipt->garments_count }} {{ __('garments') }})
                        </option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
        @else
            {{-- Garment ID range --}}
            <div class="flex items-end space-x-4">
                <x-ui.field label="{{ __('First Garment ID') }}" name="fromGarmentId">
                    <x-ui.input id="fromGarmentId" type="number" min="1" wire:model.number="fromGarmentId" class="mt-1 w-40!" />
                </x-ui.field>
                <x-ui.field label="{{ __('Last Garment ID') }}" name="toGarmentId">
                    <x-ui.input id="toGarmentId" type="number" min="1" wire:model.number="toGarmentId" class="mt-1 w-40!" />
                </x-ui.field>
            </div>
        @endif

        {{-- Format + price visibility --}}
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <x-ui.field label="{{ __('Label Format') }}" name="format">
                <x-ui.select id="format" wire:model="format" class="mt-1">
                    @foreach($formats as $formatOption)
                        <option value="{{ $formatOption['key'] }}">{{ $formatOption['name'] }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <div class="flex items-end pb-2">
                <label class="inline-flex items-center cursor-pointer">
                    <x-ui.checkbox wire:model="showPrice" />
                    <span class="ml-2 text-sm text-gray-700 dark:text-gray-300">{{ __('Show price on label') }}</span>
                </label>
            </div>
        </div>

        {{-- Actions --}}
        <div class="flex flex-wrap items-center gap-3">
            <x-ui.button type="button" wire:click="loadPreview">{{ __('Preview') }}</x-ui.button>
            <a href="{{ $this->printSheetUrl() }}" target="_blank" rel="noopener"
               class="px-4 py-2 bg-gray-800 hover:bg-gray-700 dark:bg-gray-600 dark:hover:bg-gray-500 text-white text-sm font-medium rounded-md shadow-sm focus:outline-none focus:ring-2 focus:ring-gray-500">
                {{ __('Print') }}
            </a>
            <span class="text-xs text-gray-500 dark:text-gray-400">
                {{ __('Print opens a new tab with correctly sized label pages and the browser print dialog.') }}
            </span>
        </div>
        @error('preview') <x-ui.error :message="$message" /> @enderror
    </x-ui.card>

    {{-- Inline preview --}}
    @if($previewLabels !== null)
        <x-ui.card>
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('Label Preview') }}</h2>

            @if($previewNote)
                <p class="mt-1 text-sm text-amber-700 dark:text-amber-400">{{ $previewNote }}</p>
            @endif

            @if(count($previewLabels) === 0)
                <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('No garments found for this selection.') }}</p>
            @else
                <div class="mt-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    @foreach($previewLabels as $label)
                        <div class="border border-gray-200 dark:border-gray-700 rounded-md p-3 flex flex-col items-center gap-1">
                            <img src="{{ $label['barcode_image'] }}" alt="Barcode {{ $label['barcode'] }}"
                                 class="w-full object-contain" style="height: {{ $label['format']['barcode_height_px'] }}px;">
                            <div class="text-sm font-bold text-gray-900 dark:text-white">{{ $label['serial'] }}</div>
                            <div class="text-sm text-center text-gray-700 dark:text-gray-300">{{ $label['product_name'] }}</div>
                            @if($label['size_label'])
                                <div class="text-xs font-semibold text-gray-900 dark:text-white">{{ $label['size_label'] }}</div>
                            @endif
                            @if(array_key_exists('standard_price', $label) && $label['standard_price'] !== null)
                                <div class="text-sm font-semibold text-gray-900 dark:text-white">
                                    {{ number_format((float) $label['standard_price'], 2) }}
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </x-ui.card>
    @endif
</div>
