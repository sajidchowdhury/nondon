<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Stock Approvals') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('The Main Branch Admin\'s console — the submitted counts, the pending recovery and misplaced reports; only an approval moves stock (WF-19, decision 4).') }}
            </p>
        </div>
        <a href="{{ route('stock-counts.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300 mt-4 sm:mt-0">{{ __('Back to counts') }}</a>
    </div>

    @if(session('success'))
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ session('success') }}</p>
    </div>
    @endif

    @if($errorMessage)
    <div class="mb-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4">
        <p class="text-sm text-red-800 dark:text-red-300">{{ $errorMessage }}</p>
    </div>
    @endif

    {{-- Queue 1: the submitted counts --}}
    <x-ui.table.wrapper title="{{ __('Submitted counts — waiting for the whole-count decision') }}" class="mb-6">
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Count') }}" />
                    <x-ui.table.th label="{{ __('Branch') }}" />
                    <x-ui.table.th label="{{ __('Submitted') }}" />
                    <x-ui.table.th label="{{ __('Expected / physical / discrepancies') }}" numeric />
                    <x-ui.table.th label="" />
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse($submittedCounts as $count)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $count->count_number }}</x-ui.table.td>
                    <x-ui.table.td>{{ $count->branch?->code }} — {{ $count->branch?->name }}</x-ui.table.td>
                    <x-ui.table.td>
                        {{ $count->verifiedBy?->username ?? '—' }}
                        <span class="block text-xs text-gray-400">{{ $count->submitted_at?->format('Y-m-d H:i') }}</span>
                    </x-ui.table.td>
                    <x-ui.table.td numeric class="text-gray-900! dark:text-white!">
                        {{ $count->expected_count ?? '—' }} / {{ $count->physical_count ?? '—' }} /
                        <span class="{{ $count->discrepancy_count > 0 ? 'text-amber-700! dark:text-amber-300! font-medium' : '' }}">{{ $count->discrepancy_count ?? 0 }}</span>
                    </x-ui.table.td>
                    <x-ui.table.td>
                        <a href="{{ route('stock-counts.review', $count) }}" wire:navigate
                           class="inline-flex items-center px-3 py-1.5 bg-brand-600 hover:bg-brand-700 text-white text-xs font-medium rounded-md">
                            {{ __('Decide the lines') }}
                        </a>
                    </x-ui.table.td>
                </tr>
                @empty
                <x-ui.table.empty :message="__('No count is waiting on a decision.')" icon="clipboard-list" />
                @endforelse
            </tbody>
        </x-ui.table.table>
    </x-ui.table.wrapper>

    {{-- Queue 2: the pending out-of-count reports --}}
    <x-ui.table.wrapper title="{{ __('Pending recovery and misplaced reports — the one shared decision path') }}" class="mb-6">
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Garment') }}" />
                    <x-ui.table.th label="{{ __('Report') }}" />
                    <x-ui.table.th label="{{ __('From → to') }}" />
                    <x-ui.table.th label="{{ __('Filed by') }}" />
                    <x-ui.table.th label="{{ __('Decision') }}" />
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse($pendingReports as $report)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">
                        <a href="{{ route('garments.show', $report->garment) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">
                            {{ $report->garment->barcode }}
                        </a>
                        <span class="block text-xs text-gray-400">{{ $report->garment->product?->name }}</span>
                    </x-ui.table.td>
                    <x-ui.table.td>
                        @php $reportVariant = $report->adjustment_type === 'restore' ? 'emerald' : 'amber'; @endphp
                        <x-ui.badge :variant="$reportVariant">{{ $report->adjustment_type === 'restore' ? __('Recovery (WF-20)') : __('Misplaced (WF-21)') }}</x-ui.badge>
                        <span class="block text-xs text-gray-400 mt-1">{{ $report->reason }}</span>
                    </x-ui.table.td>
                    <x-ui.table.td>
                        {{ $report->fromBranch?->code ?? '—' }} → {{ $report->toBranch?->code ?? '—' }}
                        <span class="block text-xs text-gray-400">{{ __('status: :from → :to', ['from' => $report->from_status, 'to' => $report->to_status]) }}</span>
                    </x-ui.table.td>
                    <x-ui.table.td>
                        {{ $report->submittedBy?->username ?? '—' }}
                        <span class="block text-xs text-gray-400">{{ $report->submitted_at?->format('Y-m-d H:i') }}</span>
                    </x-ui.table.td>
                    <x-ui.table.td>
                        <div class="flex flex-col gap-2">
                            <x-ui.field label="{{ __('Note (mandatory on reject)') }}" name="notes.{{ $report->id }}" class="w-full">
                                <x-ui.textarea wire:model="notes.{{ $report->id }}" rows="2"></x-ui.textarea>
                            </x-ui.field>
                            <div class="flex gap-2">
                                <x-ui.button size="sm" wire:click="decideReport({{ $report->id }}, 'approve')" wire:loading.attr="disabled">
                                    {{ __('Approve') }}
                                </x-ui.button>
                                <x-ui.button size="sm" variant="danger" wire:click="decideReport({{ $report->id }}, 'reject')" wire:loading.attr="disabled">
                                    {{ __('Reject') }}
                                </x-ui.button>
                            </div>
                        </div>
                    </x-ui.table.td>
                </tr>
                @empty
                <x-ui.table.empty :message="__('No recovery or misplaced report is pending.')" icon="package-check" />
                @endforelse
            </tbody>
        </x-ui.table.table>
    </x-ui.table.wrapper>

    {{-- Queue 3: the decided reports (the states shown honestly) --}}
    <x-ui.table.wrapper title="{{ __('Decided reports — the closed history') }}">
        <x-ui.filter-bar class="mb-3">
            <x-ui.field label="{{ __('Status') }}" class="w-full sm:w-44">
                <x-ui.select wire:model.live="statusFilter">
                    <option value="">{{ __('All') }}</option>
                    <option value="approved">{{ __('Approved') }}</option>
                    <option value="rejected">{{ __('Rejected') }}</option>
                </x-ui.select>
            </x-ui.field>
        </x-ui.filter-bar>
        <x-ui.table.table>
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <x-ui.table.th label="{{ __('Garment') }}" />
                    <x-ui.table.th label="{{ __('Report') }}" />
                    <x-ui.table.th label="{{ __('Decision') }}" />
                    <x-ui.table.th label="{{ __('By / at') }}" />
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse($decidedReports as $report)
                <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                    <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">
                        <a href="{{ route('garments.show', $report->garment) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">
                            {{ $report->garment->barcode }}
                        </a>
                    </x-ui.table.td>
                    <x-ui.table.td>{{ $report->adjustment_type === 'restore' ? __('Recovery') : __('Misplaced') }}</x-ui.table.td>
                    <x-ui.table.td>
                        @php $decisionVariant = $report->status === 'approved' ? 'emerald' : 'red'; @endphp
                        <x-ui.badge :variant="$decisionVariant">{{ __(ucfirst($report->status)) }}</x-ui.badge>
                        @if($report->rejection_reason)
                        <span class="block text-xs text-gray-400 mt-1">{{ $report->rejection_reason }}</span>
                        @endif
                    </x-ui.table.td>
                    <x-ui.table.td>
                        {{ $report->approvedBy?->username ?? $report->rejectedBy?->username ?? '—' }}
                        <span class="block text-xs text-gray-400">{{ ($report->approved_at ?? $report->rejected_at)?->format('Y-m-d H:i') }}</span>
                    </x-ui.table.td>
                </tr>
                @empty
                <x-ui.table.empty :message="__('Nothing decided yet.')" icon="package" />
                @endforelse
            </tbody>
        </x-ui.table.table>
        @if($decidedReports->hasPages())
        <div class="border-t border-border px-5 py-3">{{ $decidedReports->links() }}</div>
        @endif
    </x-ui.table.wrapper>
</div>
