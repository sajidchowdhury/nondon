<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Bulk Product Import') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Fill the template once, import every product — sizes, one price and the photo file name included.') }}</p>
    </div>
    <div class="mb-4"><a href="{{ route('products.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-300">&larr; {{ __('Back to Products') }}</a></div>

    {{-- How it works --}}
    <x-ui.card class="mb-6">
        <h3 class="text-lg font-medium text-gray-900 dark:text-white mb-4">{{ __('How it works') }}</h3>
        <ol class="list-decimal list-inside space-y-2 text-sm text-gray-700 dark:text-gray-300">
            <li>
                <a href="{{ route('products.import.template') }}"
                   class="inline-flex items-center text-brand-600 hover:text-brand-700 dark:text-brand-400 font-medium">
                    {{ __('Download the Excel template') }}
                </a>
            </li>
            <li>{{ __('Fill one row per product: Code, Name, Sizes (comma separated, e.g. 32,34,36), Standard Price, Minimum Price — the SAME price applies to every size. In the Image column put the photo file name only, e.g. 001.png.') }}</li>
            <li>{{ __('Upload the filled file here and import.') }}</li>
            <li>
                {{ __('Upload the actual photos separately on') }}
                <a href="{{ route('products.images') }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('Product Images') }}</a>
                {{ __('— up to 5 drag-and-drop files at a time, each under 1 MB. A file whose name matches the workbook (001.png) links to its product automatically.') }}
            </li>
        </ol>
    </x-ui.card>

    {{-- Upload form --}}
    <x-ui.card class="mb-6">
        <form wire:submit="import" class="space-y-4">
            <x-ui.field label="{{ __('Template file') }} *" name="file">
                <input type="file" wire:model="file"
                       accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                       class="input mt-1" />
                @error('file')
                <p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            </x-ui.field>
            <div class="flex items-center justify-end gap-3">
                <x-ui.button type="submit" wire:loading.attr="disabled">
                    <span wire:loading.remove>{{ __('Import products') }}</span>
                    <span wire:loading>{{ __('Importing...') }}</span>
                </x-ui.button>
            </div>
        </form>
    </x-ui.card>

    {{-- Summary --}}
    @if($summary)
    <x-ui.card>
        <h3 class="text-lg font-medium text-gray-900 dark:text-white mb-4">{{ __('Import result') }}</h3>
        <div class="flex flex-wrap gap-3 mb-4">
            <span class="inline-flex items-center px-3 py-1 rounded-full text-sm bg-emerald-100 dark:bg-emerald-900 text-emerald-800 dark:text-emerald-200">
                {{ __(':count imported', ['count' => $summary['imported']]) }}
            </span>
            <span class="inline-flex items-center px-3 py-1 rounded-full text-sm bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-300">
                {{ __(':count skipped (duplicates)', ['count' => count($summary['skipped'])]) }}
            </span>
            <span class="inline-flex items-center px-3 py-1 rounded-full text-sm bg-red-100 dark:bg-red-900 text-red-800 dark:text-red-200">
                {{ __(':count failed', ['count' => count($summary['failed'])]) }}
            </span>
        </div>

        @if($summary['images_expected'] > 0)
        <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
            {{ __(':expected product(s) reference a photo file name; :ready file(s) are already uploaded. The rest will link as soon as you upload them on Product Images.', ['expected' => $summary['images_expected'], 'ready' => $summary['images_ready']]) }}
        </p>
        @endif

        @if(count($summary['failed']) > 0)
        <h4 class="text-sm font-semibold text-gray-900 dark:text-white mb-2">{{ __('Failed rows (fix and re-import just these)') }}</h4>
        <x-ui.table.wrapper class="mb-4">
            <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Row') }}" />
                        <x-ui.table.th label="{{ __('Code') }}" />
                        <x-ui.table.th label="{{ __('Problem') }}" />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach($summary['failed'] as $row)
                    <tr>
                        <x-ui.table.td>{{ $row['row'] }}</x-ui.table.td>
                        <x-ui.table.td>{{ $row['code'] ?: '—' }}</x-ui.table.td>
                        <x-ui.table.td>{{ $row['reason'] }}</x-ui.table.td>
                    </tr>
                    @endforeach
                </tbody>
            </x-ui.table.table>
        </x-ui.table.wrapper>
        @endif

        @if(count($summary['skipped']) > 0)
        <h4 class="text-sm font-semibold text-gray-900 dark:text-white mb-2">{{ __('Skipped rows') }}</h4>
        <x-ui.table.wrapper>
            <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Row') }}" />
                        <x-ui.table.th label="{{ __('Code') }}" />
                        <x-ui.table.th label="{{ __('Reason') }}" />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach($summary['skipped'] as $row)
                    <tr>
                        <x-ui.table.td>{{ $row['row'] }}</x-ui.table.td>
                        <x-ui.table.td>{{ $row['code'] }}</x-ui.table.td>
                        <x-ui.table.td>{{ $row['reason'] }}</x-ui.table.td>
                    </tr>
                    @endforeach
                </tbody>
            </x-ui.table.table>
        </x-ui.table.wrapper>
        @endif
    </x-ui.card>
    @endif
</div>
