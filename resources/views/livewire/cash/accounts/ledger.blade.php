<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Cash ledger — :type', ['type' => $account->account_type]) }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                @if($account->account_type === 'salesperson')
                    {{ __('Salesperson :name — every row is money that moved on their account; the balance column is what the account held after each row.', ['name' => $account->user?->full_name ?? $account->user?->username]) }}
                @elseif($account->branch)
                    {{ __('The :branch drawer — every row is money that moved; the balance column is what the drawer held after each row.', ['branch' => $account->branch->name]) }}
                @else
                    {{ __('Every row is money that moved on this account; the balance column is what it held after each row.') }}
                @endif
            </p>
        </div>
        <div class="mt-4 sm:mt-0 flex flex-col sm:items-end gap-2">
            <a href="{{ route('cash.accounts.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300">{{ __('Back to accounts') }}</a>
            <div class="text-right">
                <div class="text-xs text-gray-500 dark:text-gray-400">{{ __('Current balance') }}</div>
                <div class="text-xl font-bold tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $account->current_balance, 2) }}</div>
            </div>
        </div>
    </div>

    {{-- Filters (transactional search — any date) --}}
    <x-ui.card class="mb-4">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Type') }}" class="w-full sm:w-48">
                <x-ui.select wire:model.live="typeFilter">
                    <option value="">{{ __('All types') }}</option>
                    @foreach($types as $type)
                    <option value="{{ $type }}">{{ $type }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('From') }}" class="w-full sm:w-44">
                <x-ui.input type="date" wire:model.live="dateFrom" />
            </x-ui.field>
            <x-ui.field label="{{ __('To') }}" class="w-full sm:w-44">
                <x-ui.input type="date" wire:model.live="dateTo" />
            </x-ui.field>
        </x-ui.filter-bar>
        <div class="flex justify-end mt-3">
            <x-ui.button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-ui.button>
        </div>
    </x-ui.card>

    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('When') }}" />
                    <x-ui.table.th label="{{ __('Type') }}" />
                    <x-ui.table.th label="{{ __('Amount') }}" numeric />
                    <x-ui.table.th label="{{ __('Balance after') }}" numeric />
                    <x-ui.table.th label="{{ __('By') }}" />
                    <x-ui.table.th label="{{ __('Reference') }}" />
                    <x-ui.table.th label="{{ __('Notes') }}" />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($rows as $row)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="whitespace-nowrap">{{ $row->performed_at?->format('Y-m-d H:i:s') }}</x-ui.table.td>
                    <x-ui.table.td><span class="font-mono text-xs">{{ $row->transaction_type }}</span></x-ui.table.td>
                    <x-ui.table.td numeric class="{{ (float) $row->amount < 0 ? 'text-red-700! dark:text-red-300!' : 'text-emerald-700! dark:text-emerald-300!' }}">{{ number_format((float) $row->amount, 2) }}</x-ui.table.td>
                    <x-ui.table.td numeric class="tabular-nums text-gray-900! dark:text-white!">{{ number_format((float) $row->balance_after, 2) }}</x-ui.table.td>
                    <x-ui.table.td>{{ $row->performer?->full_name ?? $row->performer?->username }}</x-ui.table.td>
                    <x-ui.table.td class="text-xs text-gray-500 dark:text-gray-400">{{ $row->reference_type ? $row->reference_type.' #'.$row->reference_id : '—' }}</x-ui.table.td>
                    <x-ui.table.td class="text-xs text-gray-500 dark:text-gray-400 max-w-xs truncate">{{ $row->notes }}</x-ui.table.td>
                </tr>
                @empty
                <x-ui.table.empty :message="__('No ledger rows in this range.')" colspan="7" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="6" />
        </x-ui.table.table>
        @if($rows->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $rows->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
