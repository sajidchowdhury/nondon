<div class="space-y-6 max-w-2xl">
    <div>
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Printer Settings') }}</h1>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
            {{ __('Configure the default label format, printer and price visibility for barcode labels.') }}
        </p>
    </div>

    @if(session('success'))
        <div class="rounded-md bg-emerald-50 dark:bg-emerald-950/50 p-4">
            <p class="text-sm text-emerald-800 dark:text-emerald-300">{{ session('success') }}</p>
        </div>
    @endif

    <x-ui.card class="space-y-5">
        <x-ui.field label="{{ __('Default Label Format') }}" name="defaultFormat">
            <x-ui.select id="defaultFormat" wire:model="defaultFormat" class="mt-1">
                @foreach($formats as $formatOption)
                    <option value="{{ $formatOption['key'] }}">{{ $formatOption['name'] }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>

        <x-ui.field label="{{ __('Default Printer') }}" name="defaultPrinter">
            <x-ui.select id="defaultPrinter" wire:model="defaultPrinter" class="mt-1">
                @foreach($printers as $printerOption)
                    <option value="{{ $printerOption }}">{{ $printerOption }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>

        @if($defaultPrinter === 'Other')
            <x-ui.field label="{{ __('Printer Name') }}" name="otherPrinter">
                <x-ui.input id="otherPrinter" type="text" wire:model="otherPrinter"
                            placeholder="{{ __('e.g. Zebra ZT230') }}" class="mt-1" />
            </x-ui.field>
        @endif

        <div>
            <label class="inline-flex items-center cursor-pointer">
                <x-ui.checkbox wire:model="showPrice" />
                <span class="ml-2 text-sm text-gray-700 dark:text-gray-300">{{ __('Show price on label by default') }}</span>
            </label>
        </div>

        <x-ui.field label="{{ __('Barcode Symbology') }}" name="symbology"
                    hint="{{ __('Code 128 is the supported symbology for garment barcodes.') }}">
            <x-ui.select id="symbology" wire:model="symbology" class="mt-1">
                <option value="CODE128">CODE128</option>
            </x-ui.select>
        </x-ui.field>

        {{-- Refund approval limit (Session 5.5 deliverable 4 — admin-only; audited via system_setting.update) --}}
        <div>
            <x-ui.label for="refundApprovalLimit">{{ __('Refund Approval Limit (supervisor)') }}</x-ui.label>
            <x-ui.input id="refundApprovalLimit" type="number" min="0" step="0.01" wire:model="refundApprovalLimit"
                        placeholder="{{ __('Leave empty to use the default') }}" class="mt-1" />
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                {{ __('A branch supervisor may approve refunds up to this amount; above it the return requires Main Branch Admin approval.') }}
                {{ __('Leave empty to use the system default of :amount.', ['amount' => number_format($refundLimitFallback, 2)]) }}
            </p>
            @if($refundLimitOverrideActive)
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                {{ __('A custom limit is currently in effect — clearing the field and saving restores the system default.') }}
            </p>
            @endif
            @error('refundApprovalLimit') <x-ui.error :message="$message" /> @enderror
        </div>

        <div>
            <x-ui.button type="button" wire:click="save">{{ __('Save Settings') }}</x-ui.button>
        </div>
    </x-ui.card>
</div>
