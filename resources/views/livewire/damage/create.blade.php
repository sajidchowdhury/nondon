<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Report Damaged Garment') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('WF-12 step 1 — the garment is blocked from sale the instant the report commits.') }}</p>
        </div>
        <a href="{{ route('damage-reports.index') }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 text-sm font-medium rounded-md shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700">
            {{ __('All Damage Reports') }}
        </a>
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-emerald-50 dark:bg-emerald-950/50 p-4">
        <p class="text-sm text-emerald-800 dark:text-emerald-300">{{ session('success') }}</p>
    </div>
    @endif

    {{-- Scan --}}
    <x-ui.card class="mb-6">
        <h2 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-3">{{ __('Scan the garment') }}</h2>
        <div class="flex flex-col sm:flex-row gap-3">
            <x-ui.input type="text" wire:model="scanInput" wire:keydown.enter="findGarment"
                   aria-label="{{ __('Barcode or fiscal-year serial') }}"
                   placeholder="{{ __('Barcode (NND-...) or serial (YY-NNNNN)') }}"
                   class="font-mono" />
            <x-ui.button wire:click="findGarment" wire:loading.attr="disabled" class="whitespace-nowrap">
                {{ __('Find Garment') }}
                <span wire:loading.remove wire:target="findGarment" class="hidden"></span>
            </x-ui.button>
        </div>
        @if($scanError)
        <p class="mt-3 text-sm text-red-600 dark:text-red-400">{{ $scanError }}</p>
        @endif
    </x-ui.card>

    {{-- Resolved garment state (the live state guard) --}}
    @if($garment)
    <x-ui.card class="mb-6">
        <h2 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-4">{{ __('Garment state (live)') }}</h2>
        <dl class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
            <div>
                <dt class="text-xs text-gray-500 dark:text-gray-400 uppercase">{{ __('Barcode') }}</dt>
                <dd class="text-sm font-mono text-gray-900 dark:text-white">{{ $garment['barcode'] }}</dd>
            </div>
            <div>
                <dt class="text-xs text-gray-500 dark:text-gray-400 uppercase">{{ __('Serial') }}</dt>
                <dd class="text-sm font-mono text-gray-900 dark:text-white">{{ $garment['serial'] }}</dd>
            </div>
            <div>
                <dt class="text-xs text-gray-500 dark:text-gray-400 uppercase">{{ __('Product') }}</dt>
                <dd class="text-sm text-gray-900 dark:text-white">{{ $garment['product'] }} @if($garment['size'])<span class="text-gray-500 dark:text-gray-400">· {{ $garment['size'] }}</span>@endif</dd>
            </div>
            <div>
                <dt class="text-xs text-gray-500 dark:text-gray-400 uppercase">{{ __('Current status') }}</dt>
                <dd class="text-sm">
                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium
                        @switch($garment['status'])
                            @case('available') bg-emerald-100 text-emerald-800 dark:bg-emerald-900 dark:text-emerald-200 @break
                            @case('clearance') bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200 @break
                            @case('damaged') bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200 @break
                            @case('under_inspection') bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200 @break
                            @case('sold') bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200 @break
                            @default bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200
                        @endswitch">
                        {{ ucfirst($garment['status']) }}
                    </span>
                    @if($garment['is_clearance'])
                    <span class="ml-1 inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200">{{ __('Clearance') }}</span>
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-xs text-gray-500 dark:text-gray-400 uppercase">{{ __('Current branch') }}</dt>
                <dd class="text-sm text-gray-900 dark:text-white">{{ $garment['branch'] ?? __('—') }}</dd>
            </div>
        </dl>

        {{-- The WF-10 defective hand-off: the originating return deep-link --}}
        @if($originatingReturn)
        <div class="mt-4 rounded-md bg-amber-50 dark:bg-amber-900 border-l-4 border-amber-400 p-4">
            <p class="text-sm text-amber-800 dark:text-amber-200">
                {{ __('This garment was returned as DEFECTIVE via return :number — the damage report may already exist; the workflow continues from the return paperwork.', ['number' => $originatingReturn['number']]) }}
                @if($originatingReturn['id'])
                <a href="{{ route('returns.show', ['return' => $originatingReturn['id']]) }}" wire:navigate class="font-medium underline">{{ __('Open the return') }}</a>
                @endif
            </p>
        </div>
        @endif

        {{-- The report form --}}
        <div class="mt-6 border-t border-gray-200 dark:border-gray-700 pt-6">
            <h2 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-3">{{ __('Damage details') }}</h2>
            @if($reportErrors)
            <div class="mb-4 rounded-md bg-red-50 dark:bg-red-900 p-4">
                @foreach($reportErrors as $messages)
                    @foreach((array) $messages as $message)
                    <p class="text-sm text-red-800 dark:text-red-200">{{ $message }}</p>
                    @endforeach
                @endforeach
            </div>
            @endif
            <div class="space-y-4">
                <x-ui.field label="{{ __('Damage description') }} *" name="description">
                    <x-ui.textarea id="damage-description" wire:model="description" rows="3"
                              placeholder="{{ __('What is damaged? (required — this is the report of record)') }}"></x-ui.textarea>
                </x-ui.field>
                <x-ui.field label="{{ __('Evidence photo path (optional)') }}" name="evidencePath">
                    <x-ui.input id="evidence-path" type="text" wire:model="evidencePath"
                           placeholder="{{ __('Optional reference to the evidence photo') }}" />
                </x-ui.field>
                <div class="flex items-center gap-3">
                    <x-ui.button variant="danger" wire:click="submit" wire:loading.attr="disabled">
                        {{ __('Report Damaged') }}
                    </x-ui.button>
                    <p class="text-xs text-gray-400 dark:text-gray-500">{{ __('Reporting is a stock event: the garment becomes damaged and un-sellable in the same transaction.') }}</p>
                </div>
            </div>
        </div>
    </x-ui.card>
    @endif
</div>
