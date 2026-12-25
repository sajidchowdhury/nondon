<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Damaged Stock') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Blocked garments by branch and holding location (read-only) — damaged, under inspection, returned to supplier, disposed.') }}</p>
        </div>
        <div class="mt-4 sm:mt-0 flex flex-wrap items-center gap-3">
            @can('report', \App\Modules\DamagedStock\Models\DamageReport::class)
            <a href="{{ route('damage-reports.create') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('Report Damaged Garment') }}
            </a>
            @endcan
        </div>
    </div>

    {{-- Filters --}}
    <x-ui.card class="mb-6">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Status') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="statusFilter" aria-label="{{ __('Garment status') }}">
                    <option value="">{{ __('All Pipeline Statuses') }}</option>
                    @foreach($pipelineStatuses as $status)
                    <option value="{{ $status }}">{{ ucfirst($status) }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            @if($isAdmin)
            <x-ui.field label="{{ __('Branch') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="branchFilter" aria-label="{{ __('Branch') }}">
                    <option value="">{{ __('All Branches') }}</option>
                    @foreach($branches as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            @endif
        </x-ui.filter-bar>
    </x-ui.card>

    {{-- Table --}}
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Barcode') }}" />
                    <x-ui.table.th label="{{ __('Serial') }}" />
                    <x-ui.table.th label="{{ __('Product') }}" />
                    <x-ui.table.th label="{{ __('Status') }}" />
                    <x-ui.table.th label="{{ __('Branch') }}" />
                    <x-ui.table.th label="{{ __('Holding location') }}" />
                    @if($isAdmin)
                    <x-ui.table.th label="{{ __('Purchase cost') }}" numeric />
                    @endif
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($garments as $garment)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60" wire:key="blocked-{{ $garment->id }}">
                    <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $garment->barcode }}</x-ui.table.td>
                    <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $garment->fiscal_year_serial }}</x-ui.table.td>
                    <x-ui.table.td class="text-gray-900! dark:text-white!">
                        {{ $garment->product?->name }}
                        @if($garment->productSize?->size_label)
                        <span class="text-gray-500 dark:text-gray-400">· {{ $garment->productSize->size_label }}</span>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.td>
                        @php
                            $blockedVariant = match($garment->current_status) {
                                'damaged'             => 'red',
                                'under_inspection'    => 'amber',
                                'returned_to_supplier' => 'gray',
                                'disposed'            => 'gray',
                                default               => 'gray',
                            };
                        @endphp
                        <x-ui.badge :variant="$blockedVariant">{{ $garment->status_label }}</x-ui.badge>
                    </x-ui.table.td>
                    <x-ui.table.td>{{ $garment->currentBranch?->code ?? __('—') }}</x-ui.table.td>
                    <x-ui.table.td>{{ $garment->currentLocation?->name ?? __('—') }}</x-ui.table.td>
                    @if($isAdmin)
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $garment->purchase_cost, 2) }}</x-ui.table.td>
                    @endif
                </tr>
                @empty
                <x-ui.table.empty message="{{ __('No damaged or blocked garments.') }}" colspan="{{ $isAdmin ? 7 : 6 }}" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="7" />
        </x-ui.table.table>
        @if($garments->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $garments->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
