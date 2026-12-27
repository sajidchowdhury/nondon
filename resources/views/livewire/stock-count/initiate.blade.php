<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Initiate a Stock Count') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('The expected snapshot locks from the branch\'s current truth; a freeze blocks the in-scope garments from every flow until the count releases (WF-17 step 1, WF-18).') }}
            </p>
        </div>
        <a href="{{ route('stock-counts.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300 mt-4 sm:mt-0">{{ __('Back to counts') }}</a>
    </div>

    @if($openCount)
    <div class="mb-4 rounded-md bg-amber-50 dark:bg-amber-950/50 p-4">
        <p class="text-sm text-amber-800 dark:text-amber-300">
            {{ __('Branch ":branch" already holds the open count :number — one OPEN count per branch; the expected snapshot would otherwise be ambiguous. Decide the standing count first (cancel, or carry it through submission).', ['branch' => $openCount->branch?->code, 'number' => $openCount->count_number]) }}
            <a href="{{ route('stock-counts.show', $openCount) }}" wire:navigate class="font-medium underline ml-1">{{ __('Open the standing sheet') }}</a>
        </p>
    </div>
    @endif

    <x-ui.card title="{{ __('Count setup') }}">
        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
            <x-ui.field label="{{ __('Branch') }}" name="branchId" hint="{{ $isAdmin ? __('The admin counts any branch.') : __('You count your own branch.') }}">
                @if($isAdmin)
                <x-ui.select wire:model.live="branchId" class="mt-1">
                    <option value="">{{ __('Choose…') }}</option>
                    @foreach($branches as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->code }} — {{ $branch->name }}</option>
                    @endforeach
                </x-ui.select>
                @else
                <x-ui.input type="text" :value="$branches->firstWhere('id', $branchId)?->code ?? ''" disabled class="mt-1 opacity-60" />
                @endif
                @error('branchId') <x-ui.error :message="$message" /> @enderror
            </x-ui.field>

            <x-ui.field label="{{ __('Scope') }}" name="scopeType" hint="{{ __('A selective count names its products / sizes / garments; a full count takes everything present.') }}">
                <div class="mt-1 flex items-center space-x-4">
                    <label class="flex items-center">
                        <x-ui.radio wire:model="scopeType" value="full" />
                        <span class="ml-2 text-sm text-gray-700 dark:text-gray-300">{{ __('Full') }}</span>
                    </label>
                    <label class="flex items-center">
                        <x-ui.radio wire:model="scopeType" value="selective" />
                        <span class="ml-2 text-sm text-gray-700 dark:text-gray-300">{{ __('Selective') }}</span>
                    </label>
                </div>
            </x-ui.field>
        </div>

        @if($scopeType === 'selective')
        <div class="mt-6 border-t border-border pt-5">
            <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-3">{{ __('The selective scope — name at least one of the three') }}</h3>
            <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
                <x-ui.field label="{{ __('Products') }}" name="selectedProducts" hint="{{ __('Multi-select; Ctrl/Cmd-click for several.') }}">
                    <x-ui.select wire:model="selectedProducts" multiple size="5" class="mt-1">
                        @foreach($products as $product)
                        <option value="{{ $product->id }}">{{ $product->name }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="{{ __('Sizes') }}" name="selectedSizes" hint="{{ __('The size labels on the garment records.') }}">
                    <x-ui.select wire:model="selectedSizes" multiple size="5" class="mt-1">
                        @foreach($sizes as $size)
                        <option value="{{ $size->id }}">{{ $size->size_label }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
            </div>

            <x-ui.field label="{{ __('Garments') }}" name="garmentScan" class="mt-2" hint="{{ __('Scan or type a barcode (or a garment id), press Enter to add it to the scope.') }}">
                <div class="flex space-x-2 mt-1">
                    <x-ui.input wire:model="garmentScan" wire:keydown.enter.prevent="addGarment" class="flex-1 font-mono" placeholder="{{ __('e.g. NND-25-00001') }}" />
                    <x-ui.button variant="secondary" wire:click="addGarment" wire:loading.attr="disabled">{{ __('Add') }}</x-ui.button>
                </div>
                @if($scanError)
                <p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ $scanError }}</p>
                @endif
            </x-ui.field>

            @if($selectedGarmentRows->isNotEmpty())
            <div class="mt-3">
                <x-ui.table.wrapper title="{{ __('In-scope garments') }}">
                    <x-ui.table.table>
                        <thead class="bg-gray-50 dark:bg-gray-900">
                            <tr>
                                <x-ui.table.th label="{{ __('Barcode') }}" />
                                <x-ui.table.th label="{{ __('Product') }}" />
                                <x-ui.table.th label="{{ __('Size') }}" />
                                <x-ui.table.th label="{{ __('Recorded branch') }}" />
                                <x-ui.table.th label="" />
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @foreach($selectedGarmentRows as $garment)
                            <tr>
                                <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $garment->barcode }}</x-ui.table.td>
                                <x-ui.table.td>{{ $garment->product?->name }}</x-ui.table.td>
                                <x-ui.table.td>{{ $garment->productSize?->size_label ?? '—' }}</x-ui.table.td>
                                <x-ui.table.td>{{ $garment->currentBranch?->code ?? '—' }}</x-ui.table.td>
                                <x-ui.table.td>
                                    <x-ui.button variant="ghost" size="icon" wire:click="removeGarment({{ $garment->id }})" title="{{ __('Remove') }}">
                                        <x-ui.icon name="x" />
                                    </x-ui.button>
                                </x-ui.table.td>
                            </tr>
                            @endforeach
                        </tbody>
                    </x-ui.table.table>
                </x-ui.table.wrapper>
            </div>
            @endif
        </div>
        @endif

        <div class="mt-6 border-t border-border pt-5">
            <x-ui.field label="{{ __('Freeze') }}" name="freezeType">
                <x-ui.select wire:model.live="freezeType" class="mt-1">
                    <option value="none">{{ __('No freeze — count against the live stock') }}</option>
                    <option value="full_branch">{{ __('Freeze the whole branch — every sellable garment stops') }}</option>
                    <option value="selective">{{ __('Freeze the selective scope — the in-scope garments stop') }}</option>
                </x-ui.select>
            </x-ui.field>
            @if($freezeType !== 'none')
            <div class="mt-3 rounded-md bg-amber-50 dark:bg-amber-950/50 p-4">
                <p class="text-sm text-amber-800 dark:text-amber-300">
                    {{ __('The branch\'s sellable stock cannot be sold while frozen — a POS sale, a transfer dispatch or an online dispatch of a frozen garment is refused with the named copy until the count is decided and releases the freeze (WF-18).') }}
                </p>
            </div>
            @endif
        </div>

        <x-ui.field label="{{ __('Notes (optional)') }}" name="notes" class="mt-4">
            <x-ui.textarea wire:model="notes" rows="2" class="mt-1" placeholder="{{ __('e.g. Year-end wall-to-wall count') }}"></x-ui.textarea>
        </x-ui.field>

        @if($errorMessage)
        <div class="mt-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4">
            <p class="text-sm text-red-800 dark:text-red-300">{{ $errorMessage }}</p>
        </div>
        @endif

        <div class="mt-6 flex flex-col sm:flex-row sm:justify-end gap-3">
            <x-ui.button
                variant="primary"
                wire:click="initiate"
                wire:loading.attr="disabled">
                {{ __('Initiate the count') }}
            </x-ui.button>
        </div>
    </x-ui.card>
</div>
