<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Merge Duplicate Customers') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Select a primary customer and a duplicate. All completed sales of the duplicate move to the primary; the duplicate becomes inactive and points here when looked up. This cannot be undone.') }}</p>
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-green-50 dark:bg-green-900 p-4">
        <p class="text-sm text-green-800 dark:text-green-200">{{ session('success') }}</p>
    </div>
    @endif
    @if($errors->any())
    <div class="mb-4 rounded-md bg-red-50 dark:bg-red-900 p-4">
        @foreach($errors->all() as $error)
        <p class="text-sm text-red-800 dark:text-red-200">{{ $error }}</p>
        @endforeach
    </div>
    @endif

    {{-- Suggested duplicates --}}
    @if(count($suggestions) > 0)
    <div class="bg-yellow-50 dark:bg-yellow-900 rounded-lg shadow p-4 mb-6">
        <h3 class="text-sm font-semibold text-yellow-800 dark:text-yellow-200 mb-2">{{ __('Suggested duplicates') }}</h3>
        <div class="space-y-2">
            @foreach($suggestions as $pair)
            <div class="flex items-center justify-between gap-3 bg-white dark:bg-gray-800 rounded-md px-3 py-2">
                <div class="text-sm text-gray-900 dark:text-white">
                    <span class="font-medium">{{ $pair['primary']->display_name }}</span>
                    <span class="mx-2 text-yellow-600">⇄</span>
                    <span class="font-medium">{{ $pair['duplicate']->display_name }}</span>
                </div>
                <div class="flex gap-2">
                    <button wire:click="selectPrimary({{ $pair['primary']->id }})" class="text-xs px-2 py-1 rounded border border-emerald-500 text-emerald-600 hover:bg-emerald-50 dark:hover:bg-gray-700">{{ __('Use as primary') }}</button>
                    <button wire:click="selectDuplicate({{ $pair['duplicate']->id }})" class="text-xs px-2 py-1 rounded border border-yellow-500 text-yellow-600 hover:bg-yellow-50 dark:hover:bg-gray-700">{{ __('Use as duplicate') }}</button>
                </div>
            </div>
            @endforeach
        </div>
    </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {{-- Primary picker --}}
        <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-4">
            <h3 class="text-sm font-medium text-gray-900 dark:text-white mb-2">{{ __('1. Primary customer') }} <span class="text-xs text-gray-500">{{ __('(keeps the record)') }}</span></h3>
            @if($primary)
            <div class="rounded-md border border-emerald-300 dark:border-emerald-700 p-3 mb-3">
                <p class="text-sm font-medium text-gray-900 dark:text-white">{{ $primary->display_name }}</p>
                <p class="text-xs text-gray-500">{{ __('Sales') }}: {{ $primarySummary['sale_count'] }} · {{ __('Last') }}: {{ $primarySummary['last_sale'] ?? __('never') }}</p>
                <button wire:click="clearPrimary" class="mt-1 text-xs text-gray-500 hover:text-gray-700">{{ __('Change') }}</button>
            </div>
            @else
            <input wire:model.live.debounce.300ms="searchPrimary" type="text" placeholder="{{ __('Search by phone or name') }}"
                   class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md shadow-sm dark:bg-gray-700 dark:text-white text-sm mb-2">
            @if($searchPrimary !== '')
            <div class="max-h-48 overflow-y-auto divide-y divide-gray-100 dark:divide-gray-700 rounded-md border border-gray-200 dark:border-gray-600">
                @forelse($primaryResults as $c)
                <button wire:click="selectPrimary({{ $c->id }})" class="block w-full text-left px-3 py-2 hover:bg-gray-50 dark:hover:bg-gray-700">
                    <span class="text-sm text-gray-900 dark:text-white">{{ $c->display_name }}</span>
                    <span class="text-xs text-gray-400 ml-2">{{ $c->type_label }}</span>
                </button>
                @empty
                <p class="px-3 py-2 text-sm text-gray-500">{{ __('No matches.') }}</p>
                @endforelse
            </div>
            @endif
            @endif
        </div>

        {{-- Duplicate picker --}}
        <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-4">
            <h3 class="text-sm font-medium text-gray-900 dark:text-white mb-2">{{ __('2. Duplicate customer') }} <span class="text-xs text-gray-500">{{ __('(merged away)') }}</span></h3>
            @if($duplicate)
            <div class="rounded-md border border-yellow-300 dark:border-yellow-700 p-3 mb-3">
                <p class="text-sm font-medium text-gray-900 dark:text-white">{{ $duplicate->display_name }}</p>
                <p class="text-xs text-gray-500">{{ __('Sales') }}: {{ $duplicateSummary['sale_count'] }} · {{ __('Last') }}: {{ $duplicateSummary['last_sale'] ?? __('never') }}</p>
                <button wire:click="clearDuplicate" class="mt-1 text-xs text-gray-500 hover:text-gray-700">{{ __('Change') }}</button>
            </div>
            @else
            <input wire:model.live.debounce.300ms="searchDuplicate" type="text" placeholder="{{ __('Search by phone or name') }}"
                   class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md shadow-sm dark:bg-gray-700 dark:text-white text-sm mb-2">
            @if($searchDuplicate !== '')
            <div class="max-h-48 overflow-y-auto divide-y divide-gray-100 dark:divide-gray-700 rounded-md border border-gray-200 dark:border-gray-600">
                @forelse($duplicateResults as $c)
                <button wire:click="selectDuplicate({{ $c->id }})" class="block w-full text-left px-3 py-2 hover:bg-gray-50 dark:hover:bg-gray-700">
                    <span class="text-sm text-gray-900 dark:text-white">{{ $c->display_name }}</span>
                    <span class="text-xs text-gray-400 ml-2">{{ $c->type_label }}</span>
                </button>
                @empty
                <p class="px-3 py-2 text-sm text-gray-500">{{ __('No matches.') }}</p>
                @endforelse
            </div>
            @endif
            @endif
        </div>
    </div>

    {{-- Confirm --}}
    <div class="mt-6 bg-white dark:bg-gray-800 rounded-lg shadow p-4">
        @if($primary && $duplicate)
        <p class="text-sm text-gray-700 dark:text-gray-300 mb-3">
            {{ __('Merge :duplicate into :primary. The duplicate will become inactive and its sales will appear under the primary.', ['duplicate' => $duplicate->display_name, 'primary' => $primary->display_name]) }}
        </p>
        @if(!$confirming)
        <button wire:click="$set('confirming', true)" class="inline-flex items-center px-4 py-2 border border-emerald-600 text-emerald-600 hover:bg-emerald-50 dark:hover:bg-gray-700 text-sm font-medium rounded-md">
            {{ __('Review merge') }}
        </button>
        @else
        <div class="flex items-center gap-3">
            <p class="text-sm text-gray-500">{{ __('Are you sure?') }}</p>
            <button wire:click="confirmMerge" class="inline-flex items-center px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('Yes, merge now') }}
            </button>
            <button wire:click="$set('confirming', false)" class="text-sm text-gray-500 hover:text-gray-700">{{ __('Cancel') }}</button>
        </div>
        @endif
        @else
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Select both a primary and a duplicate customer to enable the merge.') }}</p>
        @endif
    </div>
</div>
