<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Garments') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Stock grouped by product, sizes, branch and status. Click a row to see its pieces.') }}</p>
    </div>

    {{-- Filters (shared by both views: one query, two presentations) --}}
    <x-ui.card class="mb-6">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Search') }}" class="w-full sm:flex-1 sm:min-w-52">
                <x-ui.input wire:model.live.debounce.300ms="search" type="text" placeholder="{{ __('Barcode or serial') }}" />
            </x-ui.field>
            <x-ui.field label="{{ __('Branch') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="branchFilter">
                    <option value="">{{ __('All Branches') }}</option>
                    @foreach($branches as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->code }} — {{ $branch->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Status') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="statusFilter">
                    <option value="">{{ __('All Statuses') }}</option>
                    @foreach($statuses as $status)
                    <option value="{{ $status }}">{{ ucfirst(str_replace('_', ' ', $status)) }}</option>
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
            <x-ui.field label="{{ __('View') }}" class="w-full sm:w-64">
                <div class="flex rounded-md border border-border overflow-hidden" role="group" aria-label="{{ __('View mode') }}">
                    <button type="button" wire:click="$set('viewMode', 'grouped')"
                        class="flex-1 px-3 py-2 text-sm font-medium transition-colors {{ $viewMode === 'grouped' ? 'bg-brand-600 text-white' : 'bg-surface text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-800' }}">
                        {{ __('Grouped by product') }}
                    </button>
                    <button type="button" wire:click="$set('viewMode', 'pieces')"
                        class="flex-1 px-3 py-2 text-sm font-medium transition-colors {{ $viewMode === 'pieces' ? 'bg-brand-600 text-white' : 'bg-surface text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-800' }}">
                        {{ __('Pieces') }}
                    </button>
                </div>
            </x-ui.field>
        </x-ui.filter-bar>
        @if($search || $branchFilter || $statusFilter || $productFilter)
        <div class="mt-3"><x-ui.button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-ui.button></div>
        @endif
    </x-ui.card>

    @if($viewMode === 'grouped')
    {{-- One row per product × branch × status --}}
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Product') }}" />
                    <x-ui.table.th label="{{ __('Sizes') }}" />
                    <x-ui.table.th label="{{ __('Branch') }}" />
                    <x-ui.table.th label="{{ __('Status') }}" />
                    <x-ui.table.th label="{{ __('Pieces') }}" numeric />
                    <x-ui.table.th label="{{ __('Actions') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($groups as $group)
                @php
                    $branchId = $group->current_branch_id !== null ? (int) $group->current_branch_id : null;
                    $sizes = $groupSizes[\App\Modules\Inventory\Http\Livewire\Garments\GarmentList::groupKey((int) $group->product_id, $branchId, (string) $group->current_status)] ?? [];
                    $sizeLabels = collect($sizes)->pluck('label')->map(fn ($label) => $label ?? __('No size'))->unique()->implode(', ');
                    $sizeBreakdown = collect($sizes)->map(fn ($s) => ($s['label'] ?? __('No size')).': '.$s['pieces'])->implode(' · ');
                    $groupPieces = (int) $group->pieces;
                    $statusVariant = match($group->current_status) {
                        'available' => 'emerald',
                        'reserved'  => 'amber',
                        'sold'      => 'gray',
                        'damaged', 'missing' => 'red',
                        default     => 'gray',
                    };
                @endphp
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60 cursor-pointer"
                    wire:click="showPieces({{ $group->product_id }}, {{ $branchId ?? 'null' }}, '{{ $group->current_status }}')">
                    <x-ui.table.td class="text-gray-900! dark:text-white!">
                        <span class="font-medium">{{ $group->product?->name ?? __('N/A') }}</span>
                        @if($group->product?->code)
                            <span class="ml-1 font-mono text-xs text-gray-500 dark:text-gray-400">{{ $group->product->code }}</span>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.td title="{{ $sizeBreakdown }}">{{ $sizeLabels ?: '—' }}</x-ui.table.td>
                    <x-ui.table.td>{{ $group->currentBranch?->code ?? __('N/A') }}</x-ui.table.td>
                    <x-ui.table.td>
                        <x-ui.badge :variant="$statusVariant">{{ $group->status_label }}</x-ui.badge>
                    </x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $groupPieces }} {{ $groupPieces === 1 ? __('pc') : __('pcs') }}</x-ui.table.td>
                    <x-ui.table.row-actions>
                        <button type="button" wire:click.stop="showPieces({{ $group->product_id }}, {{ $branchId ?? 'null' }}, '{{ $group->current_status }}')"
                            class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('View pieces') }}</button>
                    </x-ui.table.row-actions>
                </tr>
                @empty
                <x-ui.table.empty message="{{ __('No garments found.') }}" colspan="6" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="6" />
        </x-ui.table.table>
        @if($groups->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $groups->links() }}</div>
        @endif
    </x-ui.table.wrapper>
    @else
    {{-- The original per-piece table --}}
    @include('livewire.inventory.garments._pieces', ['garments' => $garments])
    @endif

    {{-- Pieces modal: the per-piece table for ONE product × branch × status (the same markup as the Pieces view) --}}
    @if($piecesGroup !== null)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-modal="true" role="dialog" aria-labelledby="garment-pieces-title" wire:keydown.escape.window="closePieces">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="absolute inset-0 bg-gray-900/50" wire:click="closePieces"></div>
            <div class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-4xl w-full p-6">
                <div class="mb-4 flex items-start justify-between gap-4">
                    <div>
                        <h3 id="garment-pieces-title" class="text-lg font-semibold text-gray-900 dark:text-white">{{ __('Pieces') }}</h3>
                        <p class="text-sm text-gray-600 dark:text-gray-400">{{ $piecesTitle }}</p>
                    </div>
                    <button type="button" wire:click="closePieces"
                        class="inline-flex size-9 items-center justify-center rounded-md text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-800"
                        aria-label="{{ __('Close') }}">
                        <x-ui.icon name="x" class="size-5" />
                    </button>
                </div>
                @include('livewire.inventory.garments._pieces', ['garments' => $pieces])
                <div class="mt-4 flex justify-end">
                    <x-ui.button variant="ghost" wire:click="closePieces">{{ __('Close') }}</x-ui.button>
                </div>
            </div>
        </div>
    </div>
    @endif
</div>
