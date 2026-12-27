<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white font-mono">{{ $sheet->count_number }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('The count sheet — scan the floor onto the lines, the discrepancies are derived live against the locked expected snapshot (WF-17 steps 3-4).') }}
            </p>
        </div>
        <div class="mt-4 sm:mt-0 flex items-center gap-3">
            @php
                $sheetVariant = match ($sheet->status) {
                    'planned' => 'gray',
                    'in_progress', 'counted', 'submitted' => 'amber',
                    'approved' => 'emerald',
                    'rejected' => 'red',
                    default => 'gray',
                };
            @endphp
            <x-ui.badge :variant="$sheetVariant">{{ __(ucfirst(str_replace('_', ' ', $sheet->status))) }}</x-ui.badge>
            @if($sheet->isFrozen())
            <x-ui.badge variant="amber" :dot="true">{{ __('Frozen since :at', ['at' => $sheet->freeze_started_at?->format('Y-m-d H:i')]) }}</x-ui.badge>
            @elseif($sheet->freeze_released_at !== null)
            <x-ui.badge variant="emerald" :dot="true">{{ __('Freeze released :at', ['at' => $sheet->freeze_released_at?->format('Y-m-d H:i')]) }}</x-ui.badge>
            @elseif($sheet->freeze_type === 'none')
            <x-ui.badge variant="gray">{{ __('No freeze') }}</x-ui.badge>
            @endif
            <a href="{{ route('stock-counts.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300">{{ __('Back to counts') }}</a>
        </div>
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif

    @if($errorMessage)
    <div class="mb-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4">
        <p class="text-sm text-red-800 dark:text-red-300">{{ $errorMessage }}</p>
    </div>
    @endif

    {{-- Progress --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3 mb-6">
        <x-ui.kpi label="{{ __('Found') }}" :value="$foundCount.' / '.$expectedCount" icon="package-check" tone="brand" />
        <x-ui.kpi label="{{ __('Discrepant lines') }}" :value="$discrepantCount" icon="triangle-alert" :tone="$discrepantCount > 0 ? 'amber' : 'gray'" />
        <x-ui.kpi label="{{ __('Branch') }}" :value="$sheet->branch?->code.' — '.$sheet->branch?->name" icon="warehouse" tone="gray" />
    </div>

    @if($sheet->scope_type === 'selective')
    <x-ui.card class="mb-4" title="{{ __('The selective scope') }}">
        <p class="text-sm text-gray-600 dark:text-gray-400">
            {{ __('Filtered by: :filters', ['filters' => collect($sheet->scope_filter ?? [])->map(fn ($ids, $key) => $key.' ('.count($ids).')')->implode(', ')]) }}
        </p>
    </x-ui.card>
    @endif

    {{-- Scan box --}}
    @if($canCount)
    <x-ui.card class="mb-4" title="{{ __('Scan a garment') }}">
        <form wire:submit="scan" class="grid grid-cols-1 sm:grid-cols-3 gap-4 items-end">
            <x-ui.field label="{{ __('Barcode / serial / garment id') }}" name="scanInput" class="sm:col-span-2">
                <x-ui.input wire:model="scanInput" class="mt-1 font-mono" placeholder="{{ __('Scan the barcode, then press Enter — rescan is idempotent') }}" wire:keydown.enter.prevent="scan" autofocus />
            </x-ui.field>
            <x-ui.field label="{{ __('Physical location (optional)') }}" name="scanLocationId">
                <x-ui.select wire:model="scanLocationId" class="mt-1">
                    <option value="0">{{ __('Not stated') }}</option>
                    @foreach($locations as $location)
                    <option value="{{ $location->id }}">{{ $location->code }} — {{ $location->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <div class="sm:col-span-3 flex justify-end">
                <x-ui.button type="submit" wire:loading.attr="disabled">{{ __('Record finding') }}</x-ui.button>
            </div>
        </form>
        <div class="mt-3 flex justify-end">
            <x-ui.button variant="primary" wire:click="complete" wire:loading.attr="disabled">{{ __('Complete the count') }}</x-ui.button>
        </div>
    </x-ui.card>
    @endif

    @if($sheet->status === 'counted')
    <div class="mb-4 rounded-md bg-amber-50 dark:bg-amber-950/50 p-4">
        <p class="text-sm text-amber-800 dark:text-amber-300">
            {{ __('The count is completed — :discrepancies discrepant line(s) need a reason per line before you submit.', ['discrepancies' => $discrepantCount]) }}
            @if($canSubmit)
            <a href="{{ route('stock-counts.review', $sheet) }}" wire:navigate class="font-medium underline ml-1">{{ __('Go to the review') }}</a>
            @endif
        </p>
    </div>
    @endif

    {{-- Lines --}}
    <x-ui.table.wrapper title="{{ __('The lines — expected vs physical') }}">
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Garment') }}" />
                    <x-ui.table.th label="{{ __('Product / size') }}" />
                    <x-ui.table.th label="{{ __('Expected') }}" />
                    <x-ui.table.th label="{{ __('Physical') }}" />
                    <x-ui.table.th label="{{ __('Discrepancy') }}" />
                    <x-ui.table.th label="{{ __('Reason') }}" />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($sheet->lines as $line)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">
                        <a href="{{ route('garments.show', $line->garment) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">
                            {{ $line->garment->barcode }}
                        </a>
                        <span class="block text-xs text-gray-400">{{ __('serial :serial', ['serial' => $line->garment->fiscal_year_serial]) }}</span>
                    </x-ui.table.td>
                    <x-ui.table.td>
                        {{ $line->garment->product?->name }}
                        <span class="block text-xs text-gray-400">{{ $line->garment->productSize?->size_label ?? '—' }}</span>
                    </x-ui.table.td>
                    <x-ui.table.td>
                        @if($line->isUnexpected())
                        <span class="text-gray-400">{{ __('Not on the snapshot') }}</span>
                        @else
                        <x-ui.badge variant="gray">{{ __(ucfirst(str_replace('_', ' ', $line->expected_status))) }}</x-ui.badge>
                        <span class="block text-xs text-gray-400 mt-1">
                            {{ $line->expectedBranch?->code ?? '—' }} / {{ $line->expectedLocation?->name ?? __('—') }}
                        </span>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.td>
                        @if($line->was_found)
                        <x-ui.badge variant="emerald" :dot="true">{{ __('Found') }}</x-ui.badge>
                        <span class="block text-xs text-gray-400 mt-1">{{ $line->physicalLocation?->name ?? __('Location not stated') }}</span>
                        @else
                        <x-ui.badge variant="red">{{ __('Not found') }}</x-ui.badge>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.td>
                        @php
                            $discVariant = match ($line->discrepancy_type) {
                                'none' => $line->was_found ? 'emerald' : 'gray',
                                'missing' => 'red',
                                default => 'amber',
                            };
                        @endphp
                        <x-ui.badge :variant="$discVariant">{{ __(ucfirst(str_replace('_', ' ', $line->discrepancy_type))) }}</x-ui.badge>
                    </x-ui.table.td>
                    <x-ui.table.td class="text-gray-600 dark:text-gray-300">{{ $line->reason ?? '—' }}</x-ui.table.td>
                </tr>
                @empty
                <x-ui.table.empty :message="__('No lines yet — initiate the count so the expected snapshot inserts the lines.')" icon="clipboard-list" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="6" />
        </x-ui.table.table>
    </x-ui.table.wrapper>

    {{-- Cancel --}}
    @if($canCancel)
    <div class="mt-6 flex justify-end">
        <x-ui.button variant="ghost" wire:click="openCancel">{{ __('Cancel this count') }}</x-ui.button>
    </div>
    @endif

    @if($showCancel)
    <div class="mt-4 rounded-md border border-border p-4">
        <x-ui.field label="{{ __('Why is this count cancelled?') }}" name="cancelReason" hint="{{ __('The reason is mandatory — the freeze releases and the sheet is retained for the record.') }}">
            <x-ui.textarea wire:model="cancelReason" rows="2" class="mt-1"></x-ui.textarea>
        </x-ui.field>
        <div class="mt-3 flex justify-end gap-3">
            <x-ui.button variant="ghost" wire:click="$set('showCancel', false)">{{ __('Keep the count') }}</x-ui.button>
            <x-ui.button variant="danger" wire:click="confirmCancel" wire:loading.attr="disabled">{{ __('Cancel the count') }}</x-ui.button>
        </div>
    </div>
    @endif
</div>
