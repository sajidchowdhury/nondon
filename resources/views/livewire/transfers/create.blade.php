<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('New Transfer') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Request stock from another branch.') }}</p>
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-emerald-50 dark:bg-emerald-950/50 p-4">
        <p class="text-sm text-emerald-800 dark:text-emerald-300">{{ session('success') }}</p>
    </div>
    @endif

    @if($searchError)
    <div class="mb-4 rounded-md bg-red-50 dark:bg-red-900 p-3">
        <p class="text-sm text-red-800 dark:text-red-200">{{ $searchError }}</p>
    </div>
    @endif

    {{-- Session 7.8 (deliverable 7): the service's refusal bag renders on
         the form — the WF-18 frozen refusal above all. A garment that went
         frozen between the picker and the submit (a count froze it) carries
         the named copy under the `garments` key; it renders VERBATIM here
         instead of vanishing. --}}
    @if($errors->has('garments') || $errors->has('branches') || $errors->has('request'))
    <div class="mb-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4">
        <ul class="list-disc list-inside text-sm text-red-800 dark:text-red-300">
            @foreach($errors->all() as $message)
            <li>{{ $message }}</li>
            @endforeach
        </ul>
    </div>
    @endif

    <form wire:submit="submit" class="space-y-6">
        {{-- Branches --}}
        <x-ui.card>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <x-ui.field label="{{ __('Source branch') }} *" name="fromBranchId">
                    <x-ui.select wire:model.live="fromBranchId">
                        <option value="0">{{ __('Select...') }}</option>
                        @foreach($branches as $branch)
                        <option value="{{ $branch->id }}">{{ $branch->code }} — {{ $branch->name }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="{{ __('Destination branch') }} *" name="toBranchId">
                    <x-ui.select wire:model.live="toBranchId">
                        <option value="0">{{ __('Select...') }}</option>
                        @foreach($branches as $branch)
                        <option value="{{ $branch->id }}">{{ $branch->code }} — {{ $branch->name }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
            </div>
        </x-ui.card>

        {{-- Stock picker --}}
        <x-ui.card>
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white mb-3">{{ __('Select garments') }}</h2>
            <div class="flex space-x-2 mb-3">
                <x-ui.input wire:model.live.debounce.300ms="productSearch" wire:input.debounce.300ms="searchStock" type="text" placeholder="{{ __('Search product name, code, or barcode...') }}" class="flex-1" />
            </div>

            @if(! empty($searchResults))
            <div class="border border-gray-200 dark:border-gray-700 rounded-md max-h-60 overflow-y-auto mb-4">
                <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                    @foreach($searchResults as $row)
                    <li class="flex items-center justify-between px-3 py-2">
                        <span class="text-sm text-gray-900 dark:text-white">
                            {{ $row['product_name'] }}
                            @if($row['size_label'])<span class="text-gray-500">— {{ $row['size_label'] }}</span>@endif
                            <span class="text-xs text-gray-400 ml-2">{{ $row['barcode'] }}</span>
                        </span>
                        <button type="button" wire:click="addGarment({{ $row['garment_id'] }})"
                                class="text-sm text-emerald-600 hover:text-emerald-900 dark:text-emerald-400">{{ __('Add') }}</button>
                    </li>
                    @endforeach
                </ul>
            </div>
            @endif

            @if($selectedCount > 0)
            <div class="border-t border-gray-200 dark:border-gray-700 pt-3">
                <p class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">{{ __('Selected garments') }} ({{ $selectedCount }})</p>
                <ul class="space-y-1 max-h-40 overflow-y-auto">
                    @foreach($selectedGarmentIds as $gid)
                    <li class="flex items-center justify-between text-sm">
                        <span class="text-gray-900 dark:text-white">{{ __('Garment') }} #{{ $gid }}</span>
                        <button type="button" wire:click="removeGarment({{ $gid }})" class="text-red-600 hover:text-red-900 dark:text-red-400 text-xs">{{ __('Remove') }}</button>
                    </li>
                    @endforeach
                </ul>
            </div>
            @endif
        </x-ui.card>

        {{-- Notes --}}
        <x-ui.card>
            <x-ui.field label="{{ __('Notes') }}" name="notes">
                <x-ui.textarea wire:model="notes" rows="2"></x-ui.textarea>
            </x-ui.field>
        </x-ui.card>

        <div class="flex justify-end space-x-3">
            <a href="{{ route('transfers.index') }}" wire:navigate class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('Cancel') }}
            </a>
            <x-ui.button type="submit" wire:loading.attr="disabled">
                <span wire:loading.remove>{{ __('Create Transfer') }}</span>
                <span wire:loading>{{ __('Saving...') }}</span>
            </x-ui.button>
        </div>
    </form>
</div>
