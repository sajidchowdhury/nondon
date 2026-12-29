<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Expense :number', ['number' => $expense->expense_number]) }}</h1>
            <div class="mt-2 flex flex-wrap items-center gap-2">
                @php
                    $expenseVariant = match($expense->status) {
                        'pending'   => 'amber',
                        'approved'  => 'emerald',
                        'rejected'  => 'red',
                        default     => 'gray',
                    };
                @endphp
                <x-ui.badge :variant="$expenseVariant">{{ $statusLabel }}</x-ui.badge>
                <x-ui.badge variant="gray">{{ $expense->branch?->name }}</x-ui.badge>
            </div>
        </div>
        <a href="{{ route('expenses.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300 mt-4 sm:mt-0">{{ __('Back to expenses') }}</a>
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-ui.card title="{{ __('The expense') }}" class="lg:col-span-2 min-w-0">
            <dl class="grid grid-cols-1 gap-5 sm:grid-cols-2">
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Category') }}</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $expense->category }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Amount') }}</dt>
                    <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $expense->amount, 2) }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Expense date') }}</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $expense->expense_date->format('Y-m-d') }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Submitted') }}</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $expense->submitter?->full_name ?? $expense->submitter?->username }} · {{ $expense->submitted_at?->format('Y-m-d H:i') }}</dd>
                </div>
                <div class="sm:col-span-2">
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Description') }}</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white whitespace-pre-line">{{ $expense->description ?? '—' }}</dd>
                </div>
                <div class="sm:col-span-2">
                    <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Evidence') }}</dt>
                    <dd class="mt-1 text-sm">
                        @if($expense->evidence_path)
                        <a href="{{ route('expenses.evidence', $expense) }}" class="text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">{{ __('Open the evidence file') }}</a>
                        <span class="text-xs text-gray-500 dark:text-gray-400"> · {{ __('stored privately — only you, your branch supervisor and the admin can open it') }}</span>
                        @else
                        <span class="text-gray-500 dark:text-gray-400">{{ __('None attached.') }}</span>
                        @endif
                    </dd>
                </div>
            </dl>

            @if($expense->status === 'rejected')
            <div class="mt-5 rounded-md bg-red-50 dark:bg-red-950/50 p-4">
                <p class="text-sm font-medium text-red-800 dark:text-red-300">{{ __('Rejected by :name on :date', ['name' => $expense->approver?->full_name ?? '—', 'date' => $expense->rejected_at?->format('Y-m-d H:i') ?? '—']) }}</p>
                <p class="mt-1 text-sm text-red-700 dark:text-red-300">{{ $expense->rejection_reason }}</p>
                <p class="mt-2 text-xs text-red-700/80 dark:text-red-300/80">{{ __('A rejected expense is immutable — if the cost was real, submit a fresh expense with a note referencing this one.') }}</p>
            </div>
            @endif

            {{-- The money trail — the document tells the whole story. --}}
            @if($cashRow)
            <div class="mt-6 rounded-md border border-border p-4">
                <p class="text-sm font-medium text-gray-900 dark:text-white">{{ __('The money movement') }}</p>
                <dl class="mt-2 grid grid-cols-2 gap-4 text-sm sm:grid-cols-5">
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Ledger row') }}</dt>
                        <dd class="font-mono text-xs text-gray-900 dark:text-white">{{ $cashRow->transaction_type }} #{{ $cashRow->id }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Amount') }}</dt>
                        <dd class="tabular-nums text-red-700 dark:text-red-300">{{ number_format((float) $cashRow->amount, 2) }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Paid from') }}</dt>
                        <dd class="text-gray-900 dark:text-white">{{ $paidFromLabel }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Box after') }}</dt>
                        <dd class="tabular-nums text-gray-900 dark:text-white">{{ number_format((float) $cashRow->balance_after, 2) }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">{{ __('Paid by') }}</dt>
                        <dd class="text-gray-900 dark:text-white">{{ $cashRow->performer?->full_name ?? '—' }} · {{ $cashRow->performed_at?->format('Y-m-d H:i') }}</dd>
                    </div>
                </dl>
            </div>
            @endif
        </x-ui.card>

        {{-- The admin's decision while pending --}}
        <div class="min-w-0">
            @if($isPending && $canApprove)
            {{-- Only a PRE-DECISION row can still be pending (the owner's
                 decision, 2026-12-29: expenses are paid when recorded). --}}
            <x-ui.card title="{{ __('Settle this older entry') }}">
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('This expense was booked before expenses began to be paid at once. Approving pays it out of the branch drawer; rejecting records a reason and moves nothing.') }}</p>

                @if($errorMessage)
                <div class="mt-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4"><p class="text-sm text-red-800 dark:text-red-300">{{ $errorMessage }}</p></div>
                @endif

                <div class="mt-5">
                    <x-ui.button
                        x-data
                        class="w-full"
                        @click="$dispatch('confirm', { id: 'expense-approve', title: {{ Js::from(__('Approve this expense?')) }}, message: {{ Js::from(__('The amount leaves the branch drawer now. Approved expenses cannot be changed afterwards.')) }}, confirmText: {{ Js::from(__('Approve')) }} })">
                        {{ __('Approve') }}
                    </x-ui.button>
                </div>

                <x-ui.field label="{{ __('Rejection reason') }}" name="rejectReason" class="mt-5" hint="{{ __('Required — the submitter sees it.') }}">
                    <x-ui.textarea wire:model="rejectReason" rows="3" class="mt-1"></x-ui.textarea>
                </x-ui.field>
                @error('rejectReason') <x-ui.error :message="$message" /> @enderror
                <div class="mt-3">
                    <x-ui.button
                        x-data
                        variant="secondary"
                        class="w-full"
                        @click="$dispatch('confirm', { id: 'expense-reject', title: {{ Js::from(__('Reject this expense?')) }}, message: {{ Js::from(__('The submitter will see your reason. No money moves.')) }}, confirmText: {{ Js::from(__('Reject')) }} })">
                        {{ __('Reject') }}
                    </x-ui.button>
                </div>
            </x-ui.card>
            @elseif($isPending)
            <x-ui.card title="{{ __('Waiting to be settled') }}">
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Booked before expenses began to be paid at once — the Main Branch Admin settles these.') }}</p>
            </x-ui.card>
            @elseif($expense->status === 'approved')
            <x-ui.card title="{{ __('Paid') }}">
                <p class="text-sm text-gray-600 dark:text-gray-400">
                    {{ __('Paid by :name on :date — from :payer.', ['name' => $expense->approver?->full_name ?? '—', 'date' => $expense->approved_at?->format('Y-m-d H:i') ?? '—', 'payer' => $payerLabel]) }}
                </p>
            </x-ui.card>
            @endif
        </div>
    </div>

    <span x-data @confirm-yes.window="$event.detail.id === 'expense-approve' && $wire.approveExpense()" class="hidden" aria-hidden="true"></span>
    <span x-data @confirm-yes.window="$event.detail.id === 'expense-reject' && $wire.rejectExpense()" class="hidden" aria-hidden="true"></span>
    <x-ui.confirm tone="brand" />
</div>
