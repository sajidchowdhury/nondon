{{-- The per-piece garments table: barcode · serial · product · size · branch · status · actions.
     Shared by the PIECES view mode (a paginator) and the grouped view's pieces modal (a collection)
     — ONE markup, so the two can never drift. --}}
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
                            'damaged', 'missing' => 'red',
                            default     => 'gray',
                        };
                    @endphp
                    <x-ui.badge :variant="$statusVariant">{{ $garment->status_label }}</x-ui.badge>
                </x-ui.table.td>
                <x-ui.table.row-actions>
                    <a href="{{ route('garments.show', $garment) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('View') }}</a>
                </x-ui.table.row-actions>
            </tr>
            @empty
            <x-ui.table.empty message="{{ __('No garments found.') }}" colspan="7" />
            @endforelse
        </tbody>
        <x-ui.skeleton-rows :rows="5" :cols="7" />
    </x-ui.table.table>
    @if(method_exists($garments, 'hasPages') && $garments->hasPages())
    <div class="border-t border-border px-5 py-3">{{ $garments->links() }}</div>
    @endif
</x-ui.table.wrapper>
