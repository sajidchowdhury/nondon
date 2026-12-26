<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Cash Discrepancies') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('Closing differences and handover mismatches waiting for investigation (WF-15). You record the facts and the decision — the system never deducts anything on its own.') }}
            </p>
        </div>
    </div>

    <x-ui.card title="{{ __('Closing differences') }}" class="mb-6">
        <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Day') }}" />
                    <x-ui.table.th label="{{ __('Branch') }}" />
                    <x-ui.table.th label="{{ __('Expected') }}" numeric />
                    <x-ui.table.th label="{{ __('Counted') }}" numeric />
                    <x-ui.table.th label="{{ __('Difference') }}" numeric />
                    <x-ui.table.th label="{{ __('Status') }}" />
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse($closings as $closing)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">
                        <a href="{{ route('cash.discrepancies.closings.show', $closing) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">{{ $closing->closing_date->format('Y-m-d') }}</a>
                    </x-ui.table.td>
                    <x-ui.table.td>{{ $closing->branch?->name }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $closing->expected_closing_cash, 2) }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $closing->counted_cash, 2) }}</x-ui.table.td>
                    <x-ui.table.td numeric class="{{ (float) $closing->discrepancy < 0 ? 'text-red-700! dark:text-red-300! font-medium' : 'text-amber-700! dark:text-amber-300! font-medium' }}">{{ number_format((float) $closing->discrepancy, 2) }}</x-ui.table.td>
                    <x-ui.table.td><x-ui.badge variant="amber">{{ ucfirst($closing->status) }}</x-ui.badge></x-ui.table.td>
                </tr>
                @empty
                <x-ui.table.empty :message="__('No closing differences waiting.')" colspan="6" />
                @endforelse
            </tbody>
        </x-ui.table.table>
        </x-ui.table.wrapper>
    </x-ui.card>

    <x-ui.card title="{{ __('Handover mismatches') }}">
        <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Handover') }}" />
                    <x-ui.table.th label="{{ __('Branch') }}" />
                    <x-ui.table.th label="{{ __('Salesperson') }}" />
                    <x-ui.table.th label="{{ __('Entered') }}" numeric />
                    <x-ui.table.th label="{{ __('Counted') }}" numeric />
                    <x-ui.table.th :label="__('Residue on the salesperson account')" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse($handovers as $handover)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">
                        <a href="{{ route('cash.discrepancies.handovers.show', $handover) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">{{ __('Handover #(:id)', ['id' => $handover->id]) }}</a>
                    </x-ui.table.td>
                    <x-ui.table.td>{{ $handover->branch?->name }}</x-ui.table.td>
                    <x-ui.table.td>{{ $handover->fromUser?->full_name ?? $handover->fromUser?->username }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $handover->salesperson_entered_amount, 2) }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $handover->supervisor_entered_amount, 2) }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-red-700! dark:text-red-300! font-medium">{{ number_format((float) $handover->discrepancy_amount, 2) }}</x-ui.table.td>
                </tr>
                @empty
                <x-ui.table.empty :message="__('No handover mismatches waiting.')" colspan="6" />
                @endforelse
            </tbody>
        </x-ui.table.table>
        </x-ui.table.wrapper>
    </x-ui.card>
</div>
