<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Closing :date — :branch', ['date' => $closing->closing_date->format('Y-m-d'), 'branch' => $closing->branch?->name]) }}</h1>
            <div class="mt-2 flex flex-wrap items-center gap-2">
                <x-ui.badge :variant="$differenceTone">{{ (float) $closing->discrepancy === 0.0 ? __('Counts match') : __('Difference :difference', ['difference' => number_format((float) $closing->discrepancy, 2)]) }}</x-ui.badge>
                <x-ui.badge variant="gray">{{ ucfirst($closing->status) }}</x-ui.badge>
            </div>
        </div>
        <div class="mt-4 sm:mt-0 flex flex-col sm:items-end gap-2">
            <a href="{{ route('cash.closings.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300">{{ __('Back to closings') }}</a>
            @if($ledgerAccountId)
            <a href="{{ route('cash.accounts.ledger', $ledgerAccountId) }}?date={{ $closing->closing_date->format('Y-m-d') }}" wire:navigate class="text-sm text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">{{ __('That day\'s ledger') }}</a>
            @endif
        </div>
    </div>

    <x-ui.card title="{{ __('The snapshot — never changed after submit') }}" class="mb-6">
        <dl class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4">
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Opening') }}</dt>
                <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $closing->opening_cash, 2) }}</dd>
                <dd class="mt-0.5 text-xs text-gray-500">{{ __('the previous closing\'s counted cash') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Expected') }}</dt>
                <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $closing->expected_closing_cash, 2) }}</dd>
                <dd class="mt-0.5 text-xs text-gray-500">{{ __('from the day\'s ledger') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Counted') }}</dt>
                <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $closing->counted_cash, 2) }}</dd>
                <dd class="mt-0.5 text-xs text-gray-500">{{ __('what was in the drawer') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Difference') }}</dt>
                <dd class="mt-1 text-lg font-semibold tabular-nums {{ (float) $closing->discrepancy < 0 ? 'text-red-700 dark:text-red-300' : ((float) $closing->discrepancy > 0 ? 'text-amber-700 dark:text-amber-300' : 'text-emerald-600 dark:text-emerald-400') }}">{{ number_format((float) $closing->discrepancy, 2) }}</dd>
                <dd class="mt-0.5 text-xs text-gray-500">{{ __('counted − expected (derived, never typed)') }}</dd>
            </div>
        </dl>
        <p class="mt-5 text-xs text-gray-500 dark:text-gray-400">
            {{ __('Submitted by :name on :date.', ['name' => $closing->submitter?->full_name ?? $closing->submitter?->username, 'date' => $closing->submitted_at?->format('Y-m-d H:i')]) }}
        </p>
    </x-ui.card>

    @if($closing->status === 'resolved')
    <x-ui.card title="{{ __('Resolution') }}">
        <p class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Investigated and resolved by :name on :date', ['name' => $closing->investigator?->full_name ?? $closing->investigator?->username ?? '—', 'date' => $closing->resolved_at?->format('Y-m-d H:i') ?? '—']) }}</p>
        <p class="mt-2 text-sm text-gray-600 dark:text-gray-400 whitespace-pre-line">{{ $closing->resolution_notes }}</p>
        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ __('The money facts above were never changed by the resolution — any ledger correction is a separate, reasoned adjustment recorded in the ledger.') }}</p>
    </x-ui.card>
    @elseif($closing->status === 'submitted' && (float) $closing->discrepancy !== 0.0)
    <div class="rounded-md bg-amber-50 dark:bg-amber-950/50 p-4 text-sm text-amber-800 dark:text-amber-300">
        {{ __('The difference is waiting for the Main Branch Admin to investigate and resolve. Nothing is adjusted automatically.') }}
    </div>
    @endif
</div>
