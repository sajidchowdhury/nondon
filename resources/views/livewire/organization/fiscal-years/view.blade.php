<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ $fiscalYear->name }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $fiscalYear->date_range }}</p>
        </div>
        @can('activate', $fiscalYear)
        <div class="flex space-x-3 mt-4 sm:mt-0">
            @if(!$fiscalYear->is_closed && !$fiscalYear->is_active)
            <button wire:click="activate" wire:loading.attr="disabled"
                    class="px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                {{ __('Activate') }}
            </button>
            @endif
            @if(!$fiscalYear->is_closed)
            <button type="button" wire:loading.attr="disabled"
                    @click="$dispatch('confirm', { id: 'fy-close', title: {{ Js::from(__('Close fiscal year')) }}, message: {{ Js::from(__('Close this fiscal year? Unsold stock will carry forward.')) }}, confirmText: {{ Js::from(__('Close Fiscal Year')) }} })"
                    class="px-4 py-2 bg-amber-600 hover:bg-amber-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                {{ __('Close Fiscal Year') }}
            </button>
            <span x-data @confirm-yes.window="$event.detail.id === 'fy-close' && $wire.close()" class="hidden" aria-hidden="true"></span>
            @endif
        </div>
        @endcan
    </div>
    <div class="mb-4"><a href="{{ route('fiscal-years.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-300">&larr; {{ __('Back to Fiscal Years') }}</a></div>
    @error('is_active') <p class="mb-4 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
    @error('is_closed') <p class="mb-4 text-sm text-red-600 dark:text-red-400">{{ $message }}</p> @enderror

    {{-- Details --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {{-- Fiscal year info --}}
        <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6">
            <h3 class="text-lg font-medium text-gray-900 dark:text-white mb-4">{{ __('Fiscal Year Details') }}</h3>
            <dl class="space-y-3">
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Name') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $fiscalYear->name }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Start Date') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $fiscalYear->start_date->format('F d, Y') }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('End Date') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $fiscalYear->end_date->format('F d, Y') }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Serial Prefix') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white font-mono">{{ $fiscalYear->serial_prefix }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Status') }}</dt>
                    <dd class="text-sm">
                        @if($fiscalYear->is_closed)
                        <x-ui.badge variant="gray">{{ __('Closed') }}</x-ui.badge>
                        @elseif($fiscalYear->is_active)
                        <x-ui.badge variant="emerald">{{ __('Active') }}</x-ui.badge>
                        @else
                        <x-ui.badge variant="amber">{{ __('Inactive') }}</x-ui.badge>
                        @endif
                    </dd>
                </div>
            </dl>
        </div>

        {{-- Serial info --}}
        <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6">
            <h3 class="text-lg font-medium text-gray-900 dark:text-white mb-4">{{ __('Serial Number Information') }}</h3>
            <dl class="space-y-3">
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Garments Received This Fiscal Year') }}</dt>
                    <dd class="text-2xl font-bold text-gray-900 dark:text-white">{{ $fiscalYear->garments_received_count }}</dd>
                </div>
                @if(!$fiscalYear->is_closed)
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Next Serial Number') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white font-mono text-lg">{{ $previewSerial }}</dd>
                </div>
                <div class="bg-gray-50 dark:bg-gray-800 rounded-md p-3 mt-4">
                    <p class="text-xs text-gray-600 dark:text-gray-300">
                        {{ __('Serial format: YY-NNNNN. The prefix (:prefix) is derived from the start year. Each garment receives the next sequential number.', ['prefix' => $fiscalYear->serial_prefix]) }}
                    </p>
                </div>
                @else
                <div class="bg-gray-50 dark:bg-gray-700 rounded-md p-3 mt-4">
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        {{ __('This fiscal year is closed. No new serials can be generated.') }}
                    </p>
                </div>
                @endif
            </dl>
        </div>
    </div>

    {{-- Branded confirm modal (kit): opened via $dispatch('confirm', …) from the Close Fiscal Year button; the affirmative listener invokes the same Livewire action the native wire:confirm gated before. --}}
    <x-ui.confirm />
</div>
