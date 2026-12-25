<div>
    <div class="mb-6">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Audit Log') }}</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            @if($isAdmin)
            {{ __('All actions across all branches and dates.') }}
            @else
            {{ __('Actions for your branch today only.') }}
            @endif
        </p>
    </div>

    {{-- Filters (admin only — supervisors see today/own-branch only) --}}
    @if($isAdmin)
    <x-ui.card class="mb-6">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Search') }}" class="w-full sm:flex-1 sm:min-w-52">
                <x-ui.input wire:model.live.debounce.300ms="search" type="text" placeholder="{{ __('Action, category, or reference') }}" />
            </x-ui.field>
            <x-ui.field label="{{ __('Category') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="categoryFilter">
                    <option value="">{{ __('All Categories') }}</option>
                    @foreach($categories as $cat)
                    <option value="{{ $cat }}">{{ ucfirst($cat) }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Branch') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="branchFilter">
                    <option value="">{{ __('All Branches') }}</option>
                    @foreach($branches as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->code }} — {{ $branch->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('User') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="userFilter">
                    <option value="">{{ __('All Users') }}</option>
                    @foreach($users as $u)
                    <option value="{{ $u->id }}">{{ $u->username }} ({{ $u->full_name }})</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
        </x-ui.filter-bar>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mt-4">
            <x-ui.field label="{{ __('Date From') }}">
                <x-ui.input wire:model.live="dateFrom" type="date" />
            </x-ui.field>
            <x-ui.field label="{{ __('Date To') }}">
                <x-ui.input wire:model.live="dateTo" type="date" />
            </x-ui.field>
        </div>
        @if($search || $categoryFilter || $actionFilter || $userFilter || $branchFilter || $dateFrom || $dateTo)
        <div class="mt-3"><x-ui.button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-ui.button></div>
        @endif
    </x-ui.card>
    @endif

    {{-- Audit log table --}}
    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Time') }}" />
                    <x-ui.table.th label="{{ __('User') }}" />
                    <x-ui.table.th label="{{ __('Action') }}" />
                    <x-ui.table.th label="{{ __('Category') }}" />
                    <x-ui.table.th label="{{ __('Branch') }}" />
                    <x-ui.table.th label="{{ __('Reference') }}" />
                    <x-ui.table.th label="{{ __('Actions') }}" numeric />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($logs as $log)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td>{{ $log->performed_at->format('M d, Y H:i:s') }}</x-ui.table.td>
                    <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $log->user?->display_name ?? __('System') }}</x-ui.table.td>
                    <x-ui.table.td>
                        <span class="font-mono text-xs text-gray-900! dark:text-white!">{{ $log->action }}</span>
                    </x-ui.table.td>
                    <x-ui.table.td>
                        <x-ui.badge variant="gray">{{ $log->category }}</x-ui.badge>
                    </x-ui.table.td>
                    <x-ui.table.td>{{ $log->branch?->code ?? __('N/A') }}</x-ui.table.td>
                    <x-ui.table.td>
                        @if($log->reference_type)
                        {{ ucfirst(str_replace('_', ' ', $log->reference_type)) }} #{{ $log->reference_id }}
                        @else
                        —
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.row-actions>
                        <a href="{{ route('audit.show', $log) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ __('View') }}</a>
                    </x-ui.table.row-actions>
                </tr>
                @empty
                <x-ui.table.empty message="{{ __('No audit entries found.') }}" colspan="7" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="7" />
        </x-ui.table.table>
        @if($logs->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $logs->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
