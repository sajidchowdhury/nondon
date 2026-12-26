<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Expenses') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                @if($isAdmin)
                    {{ __('Every branch\'s expenses (WF-22). Approve to pay an expense out of its branch drawer, or reject with a reason.') }}
                @else
                    {{ __('Your branch\'s expenses — submit one for the Main Branch Admin to approve (WF-22).') }}
                @endif
            </p>
        </div>
        @if($canSubmit)
        <div class="mt-4 sm:mt-0">
            <a href="{{ route('expenses.create') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('New expense') }}
            </a>
        </div>
        @endif
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif

    <x-ui.card class="mb-4">
        <x-ui.filter-bar>
            <x-ui.field label="{{ __('Status') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="statusFilter">
                    <option value="">{{ __('All') }}</option>
                    <option value="pending">{{ __('Pending') }}</option>
                    <option value="approved">{{ __('Approved') }}</option>
                    <option value="rejected">{{ __('Rejected') }}</option>
                </x-ui.select>
            </x-ui.field>
            @if($isAdmin)
            <x-ui.field label="{{ __('Branch') }}" class="w-full sm:w-52">
                <x-ui.select wire:model.live="branchFilter">
                    <option value="">{{ __('All branches') }}</option>
                    @foreach($branches as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            @endif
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

    <x-ui.table.wrapper>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Expense') }}" />
                    @if($isAdmin)
                    <x-ui.table.th label="{{ __('Branch') }}" />
                    @endif
                    <x-ui.table.th label="{{ __('Category') }}" />
                    <x-ui.table.th label="{{ __('Amount') }}" numeric />
                    <x-ui.table.th label="{{ __('Date') }}" />
                    <x-ui.table.th label="{{ __('Submitted by') }}" />
                    <x-ui.table.th label="{{ __('Evidence') }}" />
                    <x-ui.table.th label="{{ __('Status') }}" />
                </tr>
            </thead>
            <tbody class="divide-y divide-border" wire:loading.remove.delay>
                @forelse($expenses as $expense)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">
                        <a href="{{ route('expenses.show', $expense) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">{{ $expense->expense_number }}</a>
                    </x-ui.table.td>
                    @if($isAdmin)
                    <x-ui.table.td>{{ $expense->branch?->name }}</x-ui.table.td>
                    @endif
                    <x-ui.table.td>{{ $expense->category }}</x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $expense->amount, 2) }}</x-ui.table.td>
                    <x-ui.table.td>{{ $expense->expense_date->format('Y-m-d') }}</x-ui.table.td>
                    <x-ui.table.td>{{ $expense->submitter?->full_name ?? $expense->submitter?->username }}</x-ui.table.td>
                    <x-ui.table.td>
                        @if($expense->evidence_path)
                        <x-ui.badge variant="gray">{{ __('Attached') }}</x-ui.badge>
                        @else
                        <span class="text-gray-400">—</span>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.td>
                        @php
                            $expenseVariant = match($expense->status) {
                                'pending'   => 'amber',
                                'approved'  => 'emerald',
                                'rejected'  => 'red',
                                default     => 'gray',
                            };
                        @endphp
                        <x-ui.badge :variant="$expenseVariant">{{ ucfirst($expense->status) }}</x-ui.badge>
                    </x-ui.table.td>
                </tr>
                @empty
                <x-ui.table.empty :message="__('No expenses in this view yet.')" :colspan="$isAdmin ? 9 : 8" />
                @endforelse
            </tbody>
            <x-ui.skeleton-rows :rows="5" :cols="6" />
        </x-ui.table.table>
        @if($expenses->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $expenses->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
