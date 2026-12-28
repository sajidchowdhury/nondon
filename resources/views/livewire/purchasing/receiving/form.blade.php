<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Receive Goods') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $purchase->purchase_number }} — {{ $purchase->supplier?->name }}</p>
    </div>
    <div class="mb-4"><a href="{{ route('purchases.show', $purchase) }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-300">&larr; {{ __('Back to Purchase') }}</a></div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif

    {{-- Status check: only confirmed/partially_received can be received --}}
    @if(!$purchase->canBeReceived())
    <div class="mb-4 rounded-md bg-amber-50 dark:bg-amber-950/50 p-4">
        <p class="text-sm text-amber-800 dark:text-amber-300">
            {{ __('This purchase cannot be received. Current status: :status', ['status' => $purchase->status]) }}
        </p>
    </div>
    @endif

    <form wire:submit="receive">
        {{-- Purchase summary --}}
        <x-ui.card class="mb-6">
            <dl class="grid grid-cols-1 md:grid-cols-4 gap-4">
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Purchase Number') }}</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $purchase->purchase_number }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Supplier') }}</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $purchase->supplier?->name }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Purchase Date') }}</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $purchase->purchase_date->format('M d, Y') }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Status') }}</dt>
                    <dd class="mt-1">
                        @switch($purchase->status)
                            @case('confirmed') <x-ui.badge variant="amber">{{ __('Confirmed') }}</x-ui.badge> @break
                            @case('partially_received') <x-ui.badge variant="amber">{{ __('Partially Received') }}</x-ui.badge> @break
                            @case('received') <x-ui.badge variant="emerald">{{ __('Received') }}</x-ui.badge> @break
                        @endswitch
                    </dd>
                </div>
            </dl>
        </x-ui.card>

        {{-- Line items receiving table --}}
        <x-ui.card title="{{ __('Line Items — Enter Received Quantities') }}" class="mb-6" padding="{{ false }}">
            <div class="scrollbar-thin overflow-x-auto">
                <x-ui.table.table>
                    <thead class="bg-gray-50 dark:bg-gray-900">
                        <tr>
                            <x-ui.table.th label="{{ __('Product') }}" />
                            <x-ui.table.th label="{{ __('Size') }}" />
                            <x-ui.table.th label="{{ __('Ordered') }}" numeric />
                            <x-ui.table.th label="{{ __('Received') }}" numeric />
                            <x-ui.table.th label="{{ __('Remaining') }}" numeric />
                            <x-ui.table.th label="{{ __('Receive Now') }}" numeric />
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @foreach($purchase->items as $item)
                        @php
                            $remaining = $item->remainingQuantity();
                            $isFullyReceived = $remaining <= 0;
                            $needsSizes = $item->needsSizeAssignment();
                        @endphp
                        <tr class="{{ ($isFullyReceived || $needsSizes) ? 'opacity-60' : '' }}">
                            <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $item->product?->code }} — {{ $item->product?->name }}</x-ui.table.td>
                            <x-ui.table.td>
                                @if($needsSizes)
                                    <span class="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-700 ring-1 ring-amber-600/20 dark:bg-amber-950/50 dark:text-amber-300">
                                        {{ __('Unassigned') }}
                                    </span>
                                @else
                                    {{ $item->productSize?->size_label ?? __('N/A') }}
                                @endif
                            </x-ui.table.td>
                            <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $item->ordered_quantity }}</x-ui.table.td>
                            <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $item->received_quantity }}</x-ui.table.td>
                            <x-ui.table.td numeric class="{{ $remaining > 0 ? 'text-gray-900! dark:text-white!' : 'text-gray-400!' }}">{{ $remaining }}</x-ui.table.td>
                            <x-ui.table.td class="text-right">
                                @if($needsSizes)
                                    <a href="{{ route('purchases.show', $purchase) }}" wire:navigate
                                       class="text-xs text-brand-600 hover:text-brand-700 dark:text-brand-400">
                                        {{ __('Assign sizes first') }}
                                    </a>
                                @else
                                    <input type="number"
                                           min="0"
                                           max="{{ $remaining }}"
                                           wire:model.live="receivedQuantities.{{ $item->id }}"
                                           placeholder="0"
                                           @disabled($isFullyReceived || !$purchase->canBeReceived())
                                           class="block w-24 ml-auto px-2 py-1.5 border border-gray-300 dark:border-gray-600 rounded-md text-sm text-right focus:ring-brand-500 focus:border-brand-500 dark:bg-gray-700 dark:text-white">
                                    @error("receivedQuantities.{{ $item->id }}") <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                                @endif
                            </x-ui.table.td>
                        </tr>
                        @endforeach
                    </tbody>
                </x-ui.table.table>
            </div>
        </x-ui.card>

        {{-- Notes --}}
        <x-ui.card class="mb-6">
            <x-ui.field label="{{ __('Receiving Notes') }}" name="notes">
                <x-ui.textarea wire:model="notes" rows="2" maxlength="2000"
                               placeholder="{{ __('Optional notes about this receipt...') }}"></x-ui.textarea>
            </x-ui.field>
        </x-ui.card>

        @error('quantities')
        <div class="mb-4 rounded-md bg-red-50 dark:bg-red-900 p-4">
            <p class="text-sm text-red-800 dark:text-red-200">{{ $message }}</p>
        </div>
        @enderror

        {{-- Action buttons --}}
        <div class="flex justify-end space-x-3">
            <a href="{{ route('purchases.show', $purchase) }}" wire:navigate
               class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md shadow-sm text-sm font-medium text-gray-700 dark:text-gray-300 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('Cancel') }}
            </a>
            <x-ui.button type="submit"
                    wire:loading.attr="disabled"
                    :disabled="$purchase->canBeReceived() ? null : 'disabled'">
                <span wire:loading.remove>{{ __('Receive & Generate Identities') }}</span>
                <span wire:loading>{{ __('Receiving...') }}</span>
            </x-ui.button>
        </div>
    </form>
</div>
