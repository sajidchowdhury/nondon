<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Stock Overview') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Stock summary across all branches.') }}</p>
    </div>

    {{-- Branch stock counts --}}
    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6 mb-6">
        @foreach($branches as $branch)
        <x-ui.card>
            <h3 class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ $branch->code }} — {{ $branch->name }}</h3>
            <div class="mt-4 grid grid-cols-3 gap-4">
                <div>
                    <p class="text-2xl font-bold text-brand-600 dark:text-brand-400">{{ $branch->available_count }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Available') }}</p>
                </div>
                <div>
                    <p class="text-2xl font-bold text-amber-600 dark:text-amber-400">{{ $branch->reserved_count }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Reserved') }}</p>
                </div>
                <div>
                    <p class="text-2xl font-bold text-gray-600 dark:text-gray-400">{{ $branch->sold_count }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Sold') }}</p>
                </div>
            </div>
        </x-ui.card>
        @endforeach
    </div>

    {{-- Reservation summary --}}
    @if($reservations->isNotEmpty())
    <x-ui.card class="mb-6" title="{{ __('Active Reservations by Branch') }}">
        <div class="space-y-2">
            @foreach($reservations as $res)
            <div class="flex items-center justify-between p-3 bg-amber-50 dark:bg-amber-950/50 rounded-md">
                <span class="text-sm text-gray-900 dark:text-white">{{ $res->code }} — {{ $res->name }}</span>
                <span class="text-sm font-bold text-amber-700 dark:text-amber-300">{{ $res->reserved_count }} {{ __('reserved') }}</span>
            </div>
            @endforeach
        </div>
    </x-ui.card>
    @endif

    {{-- Product-level summary --}}
    @if(!empty($summary))
    <x-ui.table.wrapper title="{{ __('Stock by Product') }}">
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Product') }}" />
                    <x-ui.table.th label="{{ __('Branch') }}" />
                    <x-ui.table.th label="{{ __('Size') }}" />
                    <x-ui.table.th label="{{ __('Count') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @foreach($summary as $product)
                @foreach($product['branches'] as $branchData)
                @foreach($branchData['sizes'] as $sizeLabel => $count)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $product['code'] }} — {{ $product['product'] }}</x-ui.table.td>
                    <x-ui.table.td>{{ $branchData['code'] }}</x-ui.table.td>
                    <x-ui.table.td>{{ $sizeLabel }}</x-ui.table.td>
                    <x-ui.table.td numeric class="font-medium text-gray-900! dark:text-white!">{{ $count }}</x-ui.table.td>
                </tr>
                @endforeach
                @endforeach
                @endforeach
            </tbody>
        </x-ui.table.table>
    </x-ui.table.wrapper>
    @endif
</div>
