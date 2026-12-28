<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Product Images') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Bulk-upload catalog photos — file names link them to products automatically.') }}</p>
    </div>
    <div class="mb-4"><a href="{{ route('products.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-300">&larr; {{ __('Back to Products') }}</a></div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {{-- Upload zone + form --}}
        <div class="lg:col-span-2">
            <x-ui.card class="mb-6">
                <div x-data="{ dragging: false }"
                     x-on:dragover.prevent="dragging = true"
                     x-on:dragleave.prevent="dragging = false"
                     x-on:drop.prevent="dragging = false; $refs.picker.files = $event.dataTransfer.files; $refs.picker.dispatchEvent(new Event('change'))"
                     class="relative">
                    <label for="product-images-picker"
                           class="block border-2 border-dashed rounded-lg p-10 text-center cursor-pointer transition-colors"
                           :class="dragging ? 'border-brand-500 bg-brand-50 dark:bg-brand-900/20' : 'border-gray-300 dark:border-gray-600 hover:bg-gray-50 dark:hover:bg-gray-700/50'">
                        <div class="text-gray-500 dark:text-gray-400">
                            <x-ui.icon name="upload" class="size-8 mx-auto mb-2" />
                            <p class="font-medium text-gray-900 dark:text-white">{{ __('Drag & drop up to 5 images here') }}</p>
                            <p class="text-sm mt-1">{{ __('or click to pick them') }}</p>
                            <p class="text-xs mt-2">{{ __('Each image under 1 MB — jpg, jpeg, png, webp. Files keep their names (001.png links to the product whose workbook row says 001.png).') }}</p>
                        </div>
                        <input id="product-images-picker" x-ref="picker" type="file" multiple
                               accept="image/jpeg,image/png,image/webp"
                               wire:model="files"
                               class="sr-only" />
                    </label>

                    <div wire:loading wire:target="files" class="absolute inset-0 flex items-center justify-center bg-white/70 dark:bg-gray-900/70 rounded-lg">
                        <span class="text-sm text-gray-600 dark:text-gray-300">{{ __('Uploading...') }}</span>
                    </div>
                </div>

                @error('files')
                <p class="mt-3 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror

                @if(count($files) > 0)
                <div class="mt-4 space-y-2">
                    <p class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Picked files') }}</p>
                    @foreach($files as $index => $picked)
                    <div class="flex items-center justify-between px-3 py-2 rounded-md bg-gray-50 dark:bg-gray-700/50 text-sm">
                        <span class="text-gray-800 dark:text-gray-200 truncate">{{ $picked->getClientOriginalName() }} <span class="text-gray-500">({{ number_format($picked->getSize() / 1024) }} KB)</span></span>
                        <button type="button" wire:click="removeFile({{ $index }})" class="text-red-600 hover:text-red-800 dark:text-red-400">&times;</button>
                    </div>
                    @endforeach
                    @error('files.*')
                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
                @endif

                <div class="flex justify-end mt-4">
                    <x-ui.button type="button" wire:click="upload" wire:loading.attr="disabled" :disabled="count($files) === 0">
                        <span wire:loading.remove>{{ __('Upload images') }}</span>
                        <span wire:loading>{{ __('Uploading...') }}</span>
                    </x-ui.button>
                </div>
            </x-ui.card>

            {{-- Last batch results --}}
            @if($results)
            <x-ui.card>
                <h3 class="text-lg font-medium text-gray-900 dark:text-white mb-4">{{ __('Last batch') }}</h3>
                <x-ui.table.wrapper>
                    <x-ui.table.table>
                        <thead class="bg-gray-50 dark:bg-gray-900">
                            <tr>
                                <x-ui.table.th label="{{ __('File') }}" />
                                <x-ui.table.th label="{{ __('Status') }}" />
                                <x-ui.table.th label="{{ __('Linked products') }}" />
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @foreach($results as $result)
                            <tr>
                                <x-ui.table.td>{{ $result['name'] }}</x-ui.table.td>
                                <x-ui.table.td>
                                    @if($result['ok'])
                                    <x-ui.badge variant="emerald">{{ __('Stored') }}</x-ui.badge>
                                    @else
                                    <x-ui.badge variant="red">{{ $result['reason'] }}</x-ui.badge>
                                    @endif
                                </x-ui.table.td>
                                <x-ui.table.td>
                                    @if($result['ok'])
                                    {{ $result['matched'] > 0 ? __(':count product(s) linked', ['count' => $result['matched']]) : __('No product uses this name yet — it links automatically when one does.') }}
                                    @else
                                    —
                                    @endif
                                </x-ui.table.td>
                            </tr>
                            @endforeach
                        </tbody>
                    </x-ui.table.table>
                </x-ui.table.wrapper>
            </x-ui.card>
            @endif
        </div>

        {{-- Stats --}}
        <div>
            <x-ui.card>
                <h3 class="text-lg font-medium text-gray-900 dark:text-white mb-4">{{ __('Catalog photos') }}</h3>
                <dl class="space-y-3 text-sm">
                    <div class="flex justify-between">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Products with a photo') }}</dt>
                        <dd class="font-medium text-gray-900 dark:text-white">{{ $stats['products_with_image'] }} / {{ $stats['total_products'] }}</dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Stored files') }}</dt>
                        <dd class="font-medium text-gray-900 dark:text-white">{{ $stats['stored_files'] }}</dd>
                    </div>
                </dl>
                @if(count($stats['unmatched_files']) > 0)
                <div class="mt-4">
                    <p class="text-sm font-medium text-gray-900 dark:text-white mb-1">{{ __('Waiting for their product') }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400 mb-2">{{ __('These files are stored but no product references the name yet (check spelling in the workbook).') }}</p>
                    <div class="flex flex-wrap gap-1">
                        @foreach(array_slice($stats['unmatched_files'], 0, 24) as $name)
                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs bg-amber-100 dark:bg-amber-900 text-amber-800 dark:text-amber-200">{{ $name }}</span>
                        @endforeach
                        @if(count($stats['unmatched_files']) > 24)
                        <span class="text-xs text-gray-500">+{{ count($stats['unmatched_files']) - 24 }}</span>
                        @endif
                    </div>
                </div>
                @endif
            </x-ui.card>
        </div>
    </div>
</div>
