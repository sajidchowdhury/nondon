<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Cash Accounts & Ledger') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('The branch drawer and the salespeople\'s balances, with every ledger row behind them. Balances are mirrors of the ledger — nothing here is typed by hand.') }}
            </p>
        </div>
        @if($isAdmin)
        <div class="mt-4 sm:mt-0">
            <x-ui.button variant="secondary" wire:click="openOpeningForm">{{ __('Record an opening balance') }}</x-ui.button>
        </div>
        @endif
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif

    @if($branches->count() > 1)
    <x-ui.card class="mb-4">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Branch') }}" class="w-full sm:w-64">
                <x-ui.select wire:model.live="branchFilter">
                    @foreach($branches as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
        </x-ui.filter-bar>
    </x-ui.card>
    @endif

    @if($openingFormOpen)
    <x-ui.card :title="__('Record an opening balance')" class="mb-6 max-w-xl">
        <p class="mb-4 text-xs text-gray-500 dark:text-gray-400">{{ __('Writes one ledger row (positive credits the account, negative debits it). The reason is kept with the audit record.') }}</p>
        <x-ui.field label="{{ __('Account') }}" name="openingAccountId">
            <x-ui.select wire:model="openingAccountId" class="mt-1">
                <option value="">{{ __('Choose…') }}</option>
                @foreach($openingAccounts as $account)
                <option value="{{ $account->id }}">{{ $account->account_type }} — {{ $account->branch?->name }} (balance {{ number_format((float) $account->current_balance, 2) }})</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>
        <x-ui.field label="{{ __('Signed amount') }}" name="openingAmount" class="mt-4">
            <x-ui.input type="number" step="0.01" wire:model="openingAmount" class="mt-1" />
        </x-ui.field>
        <x-ui.field label="{{ __('Reason') }}" name="openingReason" class="mt-4" hint="{{ __('Required.') }}">
            <x-ui.input type="text" wire:model="openingReason" class="mt-1" />
        </x-ui.field>
        @if($errorMessage)
        <div class="mt-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4"><p class="text-sm text-red-800 dark:text-red-300">{{ $errorMessage }}</p></div>
        @endif
        <div class="mt-5 flex flex-col sm:flex-row sm:justify-end gap-3">
            <x-ui.button variant="ghost" wire:click="$set('openingFormOpen', false)">{{ __('Cancel') }}</x-ui.button>
            <x-ui.button wire:click="postOpeningBalance">{{ __('Record opening balance') }}</x-ui.button>
        </div>
    </x-ui.card>
    @endif

    @if($summary)
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3 mb-6">
        <x-ui.kpi :label="__('Branch drawer — :branch', ['branch' => $summary['branch']->name])" :value="$summary['branch_account'] ? number_format((float) $summary['branch_account']->current_balance, 2) : '—'" icon="arrow-right-left" />
        <x-ui.kpi :label="__('Not yet handed over by salespeople')" :value="number_format($summary['not_yet_handed_over'], 2)" tone="amber" />
        <x-ui.kpi :label="__('Salespeople holding cash')" :value="(string) $summary['salesperson_accounts']->count()" tone="gray" />
    </div>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
        <x-ui.card :title="__('Branch drawer')">
            @if($summary['branch_account'])
            <dl class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Current balance (ledger mirror)') }}</dt>
                    <dd class="mt-1 text-2xl font-bold tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $summary['branch_account']->current_balance, 2) }}</dd>
                </div>
                <a href="{{ route('cash.accounts.ledger', $summary['branch_account']) }}" wire:navigate class="text-sm text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">{{ __('Open the ledger') }}</a>
            </dl>
            @else
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No branch drawer account for this branch.') }}</p>
            @endif
        </x-ui.card>

        <x-ui.card :title="__('Salespeople\'s accounts')">
            <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Salesperson') }}" />
                        <x-ui.table.th label="{{ __('Balance') }}" numeric />
                        <x-ui.table.th label="{{ __('Ledger') }}" />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse($summary['salesperson_accounts'] as $account)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                        <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $account->user?->full_name ?? $account->user?->username }}</x-ui.table.td>
                        <x-ui.table.td numeric class="tabular-nums text-gray-900! dark:text-white!">{{ number_format((float) $account->current_balance, 2) }}</x-ui.table.td>
                        <x-ui.table.td><a href="{{ route('cash.accounts.ledger', $account) }}" wire:navigate class="text-sm text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">{{ __('Ledger') }}</a></x-ui.table.td>
                    </tr>
                    @empty
                    <x-ui.table.empty :message="__('No salesperson has collected cash at this branch yet.')" colspan="3" />
                    @endforelse
                </tbody>
            </x-ui.table.table>
        </x-ui.card>
    </div>
    @elseif($channelAccount)
    <x-ui.card :title="__('Online channel account')">
        <dl class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Current balance (ledger mirror)') }}</dt>
                <dd class="mt-1 text-2xl font-bold tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $channelAccount->current_balance, 2) }}</dd>
            </div>
            <a href="{{ route('cash.accounts.ledger', $channelAccount) }}" wire:navigate class="text-sm text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">{{ __('Open the ledger') }}</a>
        </dl>
        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ __('The online channel has no physical drawer — its money is the COD settlements credited here.') }}</p>
    </x-ui.card>
    @else
    <x-ui.card><p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No cash account for this branch.') }}</p></x-ui.card>
    @endif
</div>
