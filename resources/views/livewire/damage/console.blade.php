<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Disposition Console') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('WF-12 steps 5-6 — the five outcomes, the supplier-rejection loop, and the movement previews.') }}</p>
        </div>
        <div class="mt-4 sm:mt-0 flex flex-wrap items-center gap-3">
            <a href="{{ route('damage-reports.board') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 text-sm font-medium rounded-md shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('Inspection Board') }}
            </a>
            <a href="{{ route('damage-reports.index') }}" wire:navigate
               class="inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 text-sm font-medium rounded-md shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('All Damage Reports') }}
            </a>
        </div>
    </div>

    @if($actionSuccess)
    <div class="mb-4 rounded-md bg-green-50 dark:bg-green-900 p-4">
        <p class="text-sm text-green-800 dark:text-green-200">{{ $actionSuccess }}</p>
    </div>
    @endif

    @if($actionError)
    <div class="mb-4 rounded-md bg-red-50 dark:bg-red-900 p-4">
        <p class="text-sm text-red-800 dark:text-red-200">{{ $actionError }}</p>
    </div>
    @endif

    {{-- The decision queue --}}
    <x-ui.card title="{{ __('Reports awaiting a disposition decision') }} ({{ $reports->count() }})" class="mb-6" padding="{{ false }}">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Number') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Garment') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Status') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Disposition') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Garment status') }}</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                    @forelse($reports as $report)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700" wire:key="console-{{ $report->id }}">
                        <td class="px-6 py-4 text-sm font-mono text-gray-900 dark:text-white">
                            <a href="{{ route('damage-reports.show', ['reportId' => $report->id]) }}" wire:navigate class="text-emerald-600 hover:text-emerald-900">{{ $report->report_number }}</a>
                            @if($report->disposition === \App\Modules\DamagedStock\Models\DamageReport::DISPOSITION_REJECTED_BY_SUPPLIER)
                            <span class="block text-xs text-red-500">{{ __('Rejected by supplier — re-decision required') }}</span>
                            @endif
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">
                            <span class="font-mono">{{ $report->garment?->barcode }}</span>
                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $report->garment?->product?->name }} @if($report->garment?->productSize?->size_label)· {{ $report->garment->productSize->size_label }}@endif</span>
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">{{ ucfirst($report->status) }}</td>
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">{{ ucfirst($report->disposition) }}</td>
                        <td class="px-6 py-4 text-sm">
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium
                                @switch($report->garment?->current_status)
                                    @case('damaged') bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200 @break
                                    @case('under_inspection') bg-yellow-100 text-yellow-800 dark:bg-yellow-900 dark:text-yellow-200 @break
                                    @case('returned_to_supplier') bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200 @break
                                    @default bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200
                                @endswitch">
                                {{ $report->garment?->status_label ?? __('—') }}
                            </span>
                        </td>
                        <td class="px-6 py-4 text-right text-sm font-medium whitespace-nowrap">
                            <x-ui.button size="sm" wire:click="openDecision({{ $report->id }})">
                                {{ __('Decide') }}
                            </x-ui.button>
                            @if($report->disposition === \App\Modules\DamagedStock\Models\DamageReport::DISPOSITION_RETURN_TO_SUPPLIER)
                            <x-ui.button variant="danger" size="sm" class="ml-2" wire:click="openRejection({{ $report->id }})">
                                {{ __('Record Supplier Rejection') }}
                            </x-ui.button>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="6" class="px-6 py-12 text-center text-sm text-gray-500 dark:text-gray-400">{{ __('No reports awaiting a disposition decision.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-ui.card>

    {{-- Decision modal (the five outcomes — preview-truth) --}}
    @if($showDecisionModal && $modalReport)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-modal="true" role="dialog" aria-labelledby="decision-modal-title">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="absolute inset-0 bg-gray-900/50" wire:click="closeDecision"></div>
            <div class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-2xl w-full p-6">
                <h2 id="decision-modal-title" class="text-lg font-medium text-gray-900 dark:text-white mb-1">{{ __('Decide Disposition') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400 mb-4">
                    <span class="font-mono">{{ $modalReport->report_number }}</span>
                    — <span class="font-mono">{{ $modalReport->garment?->barcode }}</span>
                    ({{ $modalReport->garment?->status_label }})
                </p>

                <div class="mb-4">
                    <x-ui.field label="{{ __('Outcome') }}" name="decisionOutcome">
                        <x-ui.select id="decision-outcome" wire:model.live="decisionOutcome">
                            <option value="">{{ __('Choose an outcome…') }}</option>
                            @foreach($previews as $outcome => $preview)
                            <option value="{{ $outcome }}" @if($preview['blocked']) disabled @endif>{{ $preview['label'] }}@if($preview['blocked']) — {{ __('blocked') }}@endif</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                </div>

                {{-- THE MOVEMENT PREVIEW (the truth the service will record) --}}
                @if($decisionOutcome && isset($previews[$decisionOutcome]))
                <div class="mb-4 rounded-md bg-gray-50 dark:bg-gray-900 border-l-4 border-emerald-400 p-4">
                    <p class="text-xs font-medium text-gray-500 dark:text-gray-400 uppercase mb-1">{{ __('This will record') }}</p>
                    <p class="text-sm text-gray-900 dark:text-white font-mono">{{ $previews[$decisionOutcome]['movement'] }}</p>
                    @if($previews[$decisionOutcome]['terminal'])
                    <p class="mt-2 text-sm text-red-600 dark:text-red-400 font-medium">{{ __('TERMINAL — a disposed garment can never re-enter stock or any workflow. This decision is irreversible.') }}</p>
                    @endif
                    @if($decisionOutcome === \App\Modules\DamagedStock\Models\DamageReport::DISPOSITION_RETURN_TO_SUPPLIER)
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('The report row becomes the supplier-return record; the supplier may reject — the loop stays open.') }}</p>
                    @endif
                    @if($decisionOutcome === \App\Modules\DamagedStock\Models\DamageReport::DISPOSITION_KEEP_DAMAGED)
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('The report row becomes final; the garment remains in the damaged holding area, blocked from every sales channel.') }}</p>
                    @endif
                </div>
                @endif

                @if($decisionErrors)
                <div class="mb-4 rounded-md bg-red-50 dark:bg-red-900 p-4">
                    @foreach($decisionErrors as $messages)
                        @foreach((array) $messages as $message)
                        <p class="text-sm text-red-800 dark:text-red-200">{{ $message }}</p>
                        @endforeach
                    @endforeach
                </div>
                @endif

                <div class="mb-4">
                    <x-ui.field name="decisionNotes" label="{{ __('Notes') }}{{ in_array($decisionOutcome, [\App\Modules\DamagedStock\Models\DamageReport::DISPOSITION_RETURN_TO_SUPPLIER, \App\Modules\DamagedStock\Models\DamageReport::DISPOSITION_KEEP_DAMAGED, \App\Modules\DamagedStock\Models\DamageReport::DISPOSITION_DISPOSE], true) ? ' *' : '' }}">
                        <x-ui.textarea id="decision-notes" wire:model="decisionNotes" rows="3"
                                  placeholder="{{ __('Supplier + reference (return_to_supplier) — findings / holding location / disposal justification') }}"></x-ui.textarea>
                    </x-ui.field>
                </div>

                <div class="flex justify-end gap-3">
                    <x-ui.button variant="secondary" wire:click="closeDecision">{{ __('Back') }}</x-ui.button>
                    <x-ui.button wire:click="decide" wire:loading.attr="disabled" wire:target="decide"
                            @if(!$decisionOutcome) disabled @endif>{{ __('Confirm Decision') }}</x-ui.button>
                </div>
            </div>
        </div>
    </div>
    @endif

    {{-- Supplier-rejection modal --}}
    @if($showRejectionModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-modal="true" role="dialog" aria-labelledby="rejection-modal-title">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="absolute inset-0 bg-gray-900/50" wire:click="closeRejection"></div>
            <div class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-lg w-full p-6">
                <h2 id="rejection-modal-title" class="text-lg font-medium text-gray-900 dark:text-white mb-2">{{ __('Record Supplier Rejection') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400 mb-4">{{ __('WF-12 step 6 — the supplier rejected the returned garment. The loop closes on the SAME report: the garment re-enters the damaged holding state and a fresh disposition decision may be made.') }}</p>
                @if($rejectionErrors)
                <div class="mb-4 rounded-md bg-red-50 dark:bg-red-900 p-4">
                    @foreach($rejectionErrors as $messages)
                        @foreach((array) $messages as $message)
                        <p class="text-sm text-red-800 dark:text-red-200">{{ $message }}</p>
                        @endforeach
                    @endforeach
                </div>
                @endif
                <x-ui.textarea wire:model="rejectionReason" rows="3"
                          aria-label="{{ __('Rejection reason') }}"
                          placeholder="{{ __('Why did the supplier reject the garment? (required)') }}" class="mb-4" />
                <div class="flex justify-end gap-3">
                    <x-ui.button variant="secondary" wire:click="closeRejection">{{ __('Back') }}</x-ui.button>
                    <x-ui.button variant="danger" wire:click="reject" wire:loading.attr="disabled" wire:target="reject">{{ __('Record Rejection') }}</x-ui.button>
                </div>
            </div>
        </div>
    </div>
    @endif
</div>
