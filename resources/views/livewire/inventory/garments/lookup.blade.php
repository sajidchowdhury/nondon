<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Garment Lookup') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Quick lookup by barcode or serial number.') }}</p>
    </div>

    <x-ui.card class="max-w-2xl">
        <form wire:submit="lookup" class="space-y-4">
            <div class="flex items-center space-x-4">
                <label class="flex items-center">
                    <x-ui.radio wire:model="searchType" value="barcode" />
                    <span class="ml-2 text-sm text-gray-700 dark:text-gray-300">{{ __('Barcode') }}</span>
                </label>
                <label class="flex items-center">
                    <x-ui.radio wire:model="searchType" value="serial" />
                    <span class="ml-2 text-sm text-gray-700 dark:text-gray-300">{{ __('Serial') }}</span>
                </label>
            </div>
            <div class="flex space-x-2">
                <x-ui.input wire:model="searchTerm" type="text" placeholder="{{ $searchType === 'barcode' ? __('Enter barcode (e.g., NND-25-00001)') : __('Enter serial (e.g., 25-00001)') }}"
                       class="flex-1 font-mono"
                       wire:keydown.enter.prevent="lookup" />
                <x-ui.button type="submit" wire:loading.attr="disabled">
                    {{ __('Lookup') }}
                </x-ui.button>
            </div>
            @error('searchTerm') <x-ui.error :message="$message" /> @enderror
        </form>

        @if($garment)
        <div class="mt-6 border-t border-gray-200 dark:border-gray-700 pt-4">
            <div class="bg-gray-50 dark:bg-gray-700 rounded-md p-4">
                <div class="flex items-center justify-between mb-3">
                    <div>
                        <span class="text-sm font-mono text-gray-900 dark:text-white">{{ $garment->barcode }}</span>
                        {{-- Same §3.1 variant mapping as the garments list table (scope D) --}}
                        @php
                            $statusVariant = match($garment->current_status) {
                                'available' => 'emerald',
                                'reserved'  => 'amber',
                                'sold'      => 'gray',
                                'damaged', 'missing' => 'red',
                                default     => 'gray',
                            };
                        @endphp
                        <x-ui.badge :variant="$statusVariant">{{ $garment->status_label }}</x-ui.badge>
                    </div>
                    <a href="{{ route('garments.show', $garment) }}" wire:navigate class="text-sm text-brand-600 hover:text-brand-700">{{ __('Full Details') }}</a>
                </div>
                <dl class="grid grid-cols-2 gap-3 text-sm">
                    <div><dt class="text-gray-500 dark:text-gray-400">{{ __('Product') }}</dt><dd class="text-gray-900 dark:text-white">{{ $garment->product?->name }}</dd></div>
                    <div><dt class="text-gray-500 dark:text-gray-400">{{ __('Size') }}</dt><dd class="text-gray-900 dark:text-white">{{ $garment->productSize?->size_label ?? __('N/A') }}</dd></div>
                    <div><dt class="text-gray-500 dark:text-gray-400">{{ __('Branch') }}</dt><dd class="text-gray-900 dark:text-white">{{ $garment->currentBranch?->code ?? __('N/A') }}</dd></div>
                    <div><dt class="text-gray-500 dark:text-gray-400">{{ __('Serial') }}</dt><dd class="text-gray-900 dark:text-white font-mono">{{ $garment->fiscal_year_serial }}</dd></div>
                </dl>
            </div>
        </div>
        @endif
    </x-ui.card>

    {{-- Session 7.8: the lookup hooks (deliverable 5) — the same child the
         garment page carries: a missing garment offers the supervisor's
         recovery report, a garment of another branch the misplaced report
         (a valid barcode proves identity, not authority). --}}
    @if($garment)
    <livewire:stock-count.garment-stock-actions :garment="$garment" :key="'lookup-actions-'.$garment->id" />
    @endif
</div>
