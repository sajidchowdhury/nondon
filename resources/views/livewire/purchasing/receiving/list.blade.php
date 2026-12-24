<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Goods Receipts') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Goods receiving history and generated garment identities.') }}</p>
    </div>

    {{-- Search --}}
    <x-ui.card class="mb-6">
        <x-ui.filter-bar>
            <x-ui.field class="w-full sm:flex-1 sm:min-w-52">
                <x-ui.input wire:model.live.debounce.300ms="search" type="text" placeholder="{{ __('Search by receipt number or purchase number') }}" />
            </x-ui.field>
        </x-ui.filter-bar>
        @if($search)
        <div class="mt-2"><x-ui.button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear search') }}</x-ui.button></div>
        @endif
    </x-ui.card>

    {{-- Table --}}
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Receipt Number') }}" />
                    <x-ui.table.th label="{{ __('Purchase') }}" />
                    @if(auth()->user()?->hasRole('main_branch_admin'))
                    <x-ui.table.th label="{{ __('Supplier') }}" />
                    @endif
                    <x-ui.table.th label="{{ __('Date') }}" />
                    <x-ui.table.th label="{{ __('Received By') }}" />
                    <x-ui.table.th label="{{ __('Qty') }}" numeric />
                    <x-ui.table.th label="{{ __('Actions') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($receipts as $receipt)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">{{ $receipt->receipt_number }}</x-ui.table.td>
                    <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $receipt->purchase?->purchase_number }}</x-ui.table.td>
                    @if(auth()->user()?->hasRole('main_branch_admin'))
                    <x-ui.table.td>{{ $receipt->purchase?->supplier?->name ?? __('N/A') }}</x-ui.table.td>
                    @endif
                    <x-ui.table.td>{{ $receipt->received_date->format('M d, Y') }}</x-ui.table.td>
                    <x-ui.table.td>{{ $receipt->receiver?->display_name ?? __('N/A') }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $receipt->total_received_quantity }}</x-ui.table.td>
                    <x-ui.table.row-actions>
                        <a href="{{ route('goods-receipts.show', $receipt) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('View') }}</a>
                    </x-ui.table.row-actions>
                </tr>
                @empty
                <x-ui.table.empty message="{{ __('No goods receipts found.') }}" colspan="7" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="7" />
        </x-ui.table.table>
        @if($receipts->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $receipts->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
