<div>
    <div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Reservation Board') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Currently reserved garments across all branches. Reservations are released manually — no automatic expiry.') }}</p>
        </div>
        <div class="w-full sm:w-56">
            <label for="rb-ref-filter" class="sr-only">{{ __('Filter by reservation source') }}</label>
            <x-ui.select id="rb-ref-filter" wire:model.live="referenceFilter">
                <option value="all">{{ __('All reservation sources') }}</option>
                <option value="transfer_request">{{ __('Transfer requests') }}</option>
                <option value="online_order">{{ __('Online orders') }}</option>
            </x-ui.select>
        </div>
    </div>

    @if($reservations->isNotEmpty())
    {{-- Summary --}}
    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
        @foreach($reservations as $res)
        <div class="bg-amber-50 dark:bg-amber-950/50 rounded-lg border border-amber-600/20 dark:border-amber-500/30 p-4">
            <p class="text-xs text-amber-700 dark:text-amber-300">{{ $res->code }} — {{ $res->name }}</p>
            <p class="text-2xl font-bold text-amber-800 dark:text-amber-200">{{ $res->reserved_count }}</p>
            <p class="text-xs text-amber-600 dark:text-amber-400">{{ __('reserved') }}</p>
        </div>
        @endforeach
    </div>
    @endif

    {{-- Reserved garments list --}}
    @if($reservedGarments->isNotEmpty())
    @foreach($reservedGarments as $branchId => $garments)
    @php $branch = $branches->get($branchId); @endphp
    <x-ui.table.wrapper class="mb-4" title="{{ $branch?->code ?? __('N/A') }} — {{ $branch?->name ?? __('Unassigned') }} · {{ $garments->count() }} {{ __('garment(s)') }}">
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Barcode') }}" />
                    <x-ui.table.th label="{{ __('Serial') }}" />
                    <x-ui.table.th label="{{ __('Product') }}" />
                    <x-ui.table.th label="{{ __('Size') }}" />
                    <x-ui.table.th label="{{ __('Reserved For') }}" />
                    <x-ui.table.th label="{{ __('Route') }}" />
                    <x-ui.table.th label="{{ __('Actions') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @foreach($garments as $garment)
                @php
                    $ref = $garment->currentStock;
                    $refLabel = __('—');
                    $routeLabel = __('—');
                    $transfer = null;
                    if ($ref?->reservation_reference_type === 'transfer_request') {
                        $transfer = $transferRequests->get($ref->reservation_reference_id);
                        $refLabel = $transfer?->request_number ?? '#'.$ref->reservation_reference_id;
                        if ($transfer) {
                            $routeLabel = ($transfer->fromBranch?->code ?? '?').' → '.($transfer->toBranch?->code ?? '?');
                        }
                    } elseif ($ref?->reservation_reference_type === 'online_order') {
                        $refLabel = __('Order').' #'.$ref->reservation_reference_id;
                    }
                @endphp
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $garment->barcode }}</x-ui.table.td>
                    <x-ui.table.td class="font-mono">{{ $garment->fiscal_year_serial }}</x-ui.table.td>
                    <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $garment->product?->name }}</x-ui.table.td>
                    <x-ui.table.td>{{ $garment->productSize?->size_label ?? __('N/A') }}</x-ui.table.td>
                    <x-ui.table.td>
                        <x-ui.badge variant="amber" class="font-mono">{{ $refLabel }}</x-ui.badge>
                    </x-ui.table.td>
                    <x-ui.table.td class="text-xs">{{ $routeLabel }}</x-ui.table.td>
                    <x-ui.table.row-actions>
                        <a href="{{ route('garments.history', $garment) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 text-xs">{{ __('History') }}</a>
                    </x-ui.table.row-actions>
                </tr>
                @endforeach
            </tbody>
        </x-ui.table.table>
    </x-ui.table.wrapper>
    @endforeach
    @else
    <x-ui.card>
        <div class="py-12 text-center">
            <x-ui.icon name="package" class="mx-auto size-10 text-gray-300 dark:text-gray-600" />
            <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('No reserved garments. All available stock is unreserved.') }}</p>
        </div>
    </x-ui.card>
    @endif
</div>
