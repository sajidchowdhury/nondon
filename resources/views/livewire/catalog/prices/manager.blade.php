<div>
    {{-- Current prices --}}
    <div class="mb-6">
        <h4 class="text-sm font-medium text-gray-900 dark:text-white mb-3">{{ __('Current Prices') }}</h4>
        @if($currentPrices->isNotEmpty())
        <div class="space-y-2">
            @foreach($currentPrices as $price)
            <div class="flex items-center justify-between p-3 bg-gray-50 dark:bg-gray-800 rounded-md">
                <div class="flex items-center space-x-4">
                    <div>
                        <span class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ $price->type_label }}</span>
                        <div class="text-sm font-medium text-gray-900 dark:text-white">
                            {{ __('Standard') }}: {{ number_format((float)$price->standard_price, 2) }}
                        </div>
                        <div class="text-sm text-gray-500 dark:text-gray-400">
                            {{ __('Minimum') }}: {{ number_format((float)$price->minimum_price, 2) }}
                        </div>
                    </div>
                </div>
                <div class="text-xs text-gray-500 dark:text-gray-400">
                    {{ __('Effective from') }} {{ $price->effective_from->format('M d, Y') }}
                </div>
            </div>
            @endforeach
        </div>
        @else
        <p class="text-sm text-gray-400 dark:text-gray-500">{{ __('No prices set yet.') }}</p>
        @endif
    </div>

    {{-- Set new price form --}}
    @can('create', \App\Modules\Catalog\Models\ProductPrice::class)
    <div class="border-t border-border pt-4">
        <h4 class="text-sm font-medium text-gray-900 dark:text-white mb-3">{{ __('Set New Price') }}</h4>
        <form wire:submit="setPrice" class="space-y-4">
            <x-ui.field label="{{ __('Applies To') }}">
                <x-ui.select wire:model="product_size_id">
                    <option value="">{{ __('All Sizes') }}</option>
                    @foreach($sizes as $size)
                    <option value="{{ $size->id }}">{{ __('Size :label', ['label' => $size->size_label]) }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <x-ui.field label="{{ __('Standard Price') }} *">
                    <x-ui.input wire:model="standard_price" type="number" step="0.01" min="0" placeholder="0.00" />
                    @error('standard_price') <x-ui.error :message="$message" /> @enderror
                </x-ui.field>
                <x-ui.field label="{{ __('Minimum Price') }} *">
                    <x-ui.input wire:model="minimum_price" type="number" step="0.01" min="0" placeholder="0.00" />
                    @error('minimum_price') <x-ui.error :message="$message" /> @enderror
                </x-ui.field>
            </div>
            <div class="bg-gray-50 dark:bg-gray-800 rounded-md p-3">
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Setting a new price will close the previous price period. Historical invoices retain the price at sale time.') }}</p>
            </div>
            <x-ui.button type="submit" wire:loading.attr="disabled">
                <span wire:loading.remove>{{ __('Set Price') }}</span>
                <span wire:loading>{{ __('Setting...') }}</span>
            </x-ui.button>
        </form>
    </div>
    @endcan

    {{-- Price history --}}
    @if($priceHistory->isNotEmpty())
    <div class="border-t border-border pt-4 mt-6">
        <h4 class="text-sm font-medium text-gray-900 dark:text-white mb-3">{{ __('Price History') }}</h4>
        <x-ui.table.wrapper>
            <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Applies To') }}" />
                        <x-ui.table.th label="{{ __('Standard') }}" numeric />
                        <x-ui.table.th label="{{ __('Minimum') }}" numeric />
                        <x-ui.table.th label="{{ __('From') }}" />
                        <x-ui.table.th label="{{ __('To') }}" />
                        <x-ui.table.th label="{{ __('Set By') }}" />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach($priceHistory as $price)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                        <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $price->type_label }}</x-ui.table.td>
                        <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float)$price->standard_price, 2) }}</x-ui.table.td>
                        <x-ui.table.td numeric>{{ number_format((float)$price->minimum_price, 2) }}</x-ui.table.td>
                        <x-ui.table.td>{{ $price->effective_from->format('M d, Y') }}</x-ui.table.td>
                        <x-ui.table.td>{{ $price->effective_to?->format('M d, Y') ?? __('Active') }}</x-ui.table.td>
                        <x-ui.table.td>{{ $price->setByUser?->display_name ?? __('System') }}</x-ui.table.td>
                    </tr>
                    @endforeach
                </tbody>
            </x-ui.table.table>
        </x-ui.table.wrapper>
    </div>
    @endif
</div>
