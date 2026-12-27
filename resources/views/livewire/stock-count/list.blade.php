<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Stock Counts') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                @if($isAdmin)
                    {{ __('Every branch\'s stock counts (WF-17) — the submitted rows wait on your decision.') }}
                @else
                    {{ __('Your branch\'s stock counts — the floor is scanned onto the open sheet, discrepancies are reasoned before submission.') }}
                @endif
            </p>
        </div>
        @if($canInitiate)
        <div class="mt-4 sm:mt-0">
            <a href="{{ route('stock-counts.create') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('Initiate a count') }}
            </a>
        </div>
        @endif
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif

    @if($openCount)
    <div class="mb-4 rounded-md bg-amber-50 dark:bg-amber-950/50 p-4">
        <p class="text-sm text-amber-800 dark:text-amber-300">
            {{ __('Branch ":branch" holds the open count :number — one OPEN count per branch; the initiate form refuses while it stands.', ['branch' => $openCount->branch?->code, 'number' => $openCount->count_number]) }}
            <a href="{{ route('stock-counts.show', $openCount) }}" wire:navigate class="font-medium underline ml-1">{{ __('Open the sheet') }}</a>
        </p>
    </div>
    @endif

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 mb-6">
        <x-ui.kpi label="{{ __('Open counts') }}" :value="$openCountsTotal" icon="clipboard-list" tone="amber" />
        <x-ui.kpi label="{{ __('Awaiting the admin\'s decision') }}" :value="$awaitingDecision" icon="triangle-alert" tone="gray" />
    </div>

    {{-- Filters --}}
    <x-ui.card class="mb-4">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Status') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="statusFilter">
                    <option value="">{{ __('All') }}</option>
                    @foreach(\App\Modules\StockCount\Models\StockCount::STATUSES as $status)
                    <option value="{{ $status }}">{{ __(ucfirst(str_replace('_', ' ', $status))) }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('From') }}" class="w-full sm:w-44">
                <x-ui.input type="date" wire:model.live="dateFrom" :disabled="$dateFilterLocked ? 'disabled' : null" :title="$dateFilterLocked ? __('Non-admins are pinned to today (ADR-018)') : null" class="{{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </x-ui.field>
            <x-ui.field label="{{ __('To') }}" class="w-full sm:w-44">
                <x-ui.input type="date" wire:model.live="dateTo" :disabled="$dateFilterLocked ? 'disabled' : null" :title="$dateFilterLocked ? __('Non-admins are pinned to today (ADR-018)') : null" class="{{ $dateFilterLocked ? 'opacity-60 cursor-not-allowed' : '' }}" />
            </x-ui.field>
        </x-ui.filter-bar>
        <div class="flex justify-end mt-3">
            <x-ui.button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-ui.button>
        </div>
    </x-ui.card>

    {{-- List --}}
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Count') }}" />
                    @if($isAdmin)
                    <x-ui.table.th label="{{ __('Branch') }}" />
                    @endif
                    <x-ui.table.th label="{{ __('Scope') }}" />
                    <x-ui.table.th label="{{ __('Freeze') }}" />
                    <x-ui.table.th label="{{ __('Expected') }}" numeric />
                    <x-ui.table.th label="{{ __('Physical') }}" numeric />
                    <x-ui.table.th label="{{ __('Discrepancies') }}" numeric />
                    <x-ui.table.th label="{{ __('Initiated') }}" />
                    <x-ui.table.th label="{{ __('Status') }}" />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($counts as $count)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">
                        <a href="{{ route('stock-counts.show', $count) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline font-mono">
                            {{ $count->count_number }}
                        </a>
                        @if($count->isFrozen())
                        <x-ui.badge variant="amber" class="ml-2" :dot="true">{{ __('Frozen') }}</x-ui.badge>
                        @endif
                    </x-ui.table.td>
                    @if($isAdmin)
                    <x-ui.table.td>{{ $count->branch?->code }} — {{ $count->branch?->name }}</x-ui.table.td>
                    @endif
                    <x-ui.table.td>{{ __(ucfirst($count->scope_type)) }}</x-ui.table.td>
                    <x-ui.table.td>{{ __(match ($count->freeze_type) { 'none' => 'None', 'full_branch' => 'Full branch', 'selective' => 'Selective', default => $count->freeze_type }) }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $count->expected_count ?? '—' }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ $count->physical_count ?? '—' }}</x-ui.table.td>
                    <x-ui.table.td numeric class="{{ $count->discrepancy_count > 0 ? 'text-amber-700! dark:text-amber-300! font-medium' : 'text-gray-400!' }}">
                        {{ $count->discrepancy_count ?? '—' }}
                    </x-ui.table.td>
                    <x-ui.table.td>
                        {{ $count->initiatedBy?->username ?? '—' }}
                        <span class="block text-xs text-gray-400">{{ $count->created_at?->format('Y-m-d H:i') }}</span>
                    </x-ui.table.td>
                    <x-ui.table.td>
                        @php
                            $countVariant = match ($count->status) {
                                'planned' => 'gray',
                                'in_progress', 'counted', 'submitted' => 'amber',
                                'approved' => 'emerald',
                                'rejected' => 'red',
                                default => 'gray',
                            };
                        @endphp
                        <x-ui.badge :variant="$countVariant">{{ __(ucfirst(str_replace('_', ' ', $count->status))) }}</x-ui.badge>
                        @if($count->status === 'submitted')
                        <span class="block text-xs text-gray-400 mt-1">
                            <a href="{{ route('stock-counts.review', $count) }}" wire:navigate class="text-brand-600 hover:underline">{{ __('Review') }}</a>
                        </span>
                        @endif
                    </x-ui.table.td>
                </tr>
                @empty
                <x-ui.table.empty :message="__('No stock counts in this view yet — initiate one to freeze the in-scope stock.')" icon="clipboard-list" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="6" />
        </x-ui.table.table>
        @if($counts->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $counts->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
