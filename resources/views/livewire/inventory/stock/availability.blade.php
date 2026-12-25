<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Stock Availability') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Available garments across all branches. Cross-branch visibility for customer service.') }}</p>
    </div>

    {{-- Filters --}}
    <x-ui.card class="mb-6">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Search') }}" class="w-full sm:flex-1 sm:min-w-52">
                <x-ui.input wire:model.live.debounce.300ms="search" type="text" placeholder="{{ __('Barcode, serial, or product') }}" />
            </x-ui.field>
            <x-ui.field label="{{ __('Branch') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="branchFilter">
                    <option value="">{{ __('All Branches') }}</option>
                    @foreach($branches as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->code }} — {{ $branch->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Product') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="productFilter">
                    <option value="">{{ __('All Products') }}</option>
                    @foreach($products as $product)
                    <option value="{{ $product->id }}">{{ $product->code }} — {{ $product->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Size') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="sizeFilter" :disabled="$this->productFilter ? null : 'disabled'">
                    <option value="">{{ __('All Sizes') }}</option>
                    @foreach($sizes as $size)
                    <option value="{{ $size->id }}">{{ $size->size_label }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
        </x-ui.filter-bar>
        @if($search || $branchFilter || $productFilter || $sizeFilter)
        <div class="mt-3"><x-ui.button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-ui.button></div>
        @endif
    </x-ui.card>

    {{-- Table --}}
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Barcode') }}" />
                    <x-ui.table.th label="{{ __('Serial') }}" />
                    <x-ui.table.th label="{{ __('Product') }}" />
                    <x-ui.table.th label="{{ __('Size') }}" />
                    <x-ui.table.th label="{{ __('Branch') }}" />
                    <x-ui.table.th label="{{ __('Status') }}" />
                    <x-ui.table.th label="{{ __('Actions') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($garments as $garment)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $garment->barcode }}</x-ui.table.td>
                    <x-ui.table.td class="font-mono">{{ $garment->fiscal_year_serial }}</x-ui.table.td>
                    <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $garment->product?->name ?? __('N/A') }}</x-ui.table.td>
                    <x-ui.table.td>{{ $garment->productSize?->size_label ?? __('N/A') }}</x-ui.table.td>
                    <x-ui.table.td>{{ $garment->currentBranch?->code ?? __('N/A') }}</x-ui.table.td>
                    <x-ui.table.td>
                        @php
                            $statusVariant = match($garment->current_status) {
                                'available' => 'emerald',
                                'reserved'  => 'amber',
                                'sold'      => 'gray',
                                default     => 'gray',
                            };
                        @endphp
                        <x-ui.badge :variant="$statusVariant">{{ $garment->status_label }}</x-ui.badge>
                    </x-ui.table.td>
                    <x-ui.table.row-actions>
                        <a href="{{ route('garments.show', $garment) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 mr-2">{{ __('View') }}</a>
                        <a href="{{ route('garments.history', $garment) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('History') }}</a>
                    </x-ui.table.row-actions>
                </tr>
                @empty
                <x-ui.table.empty message="{{ __('No garments found.') }}" colspan="7" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="7" />
        </x-ui.table.table>
        @if($garments->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $garments->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
