<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Damage Report') }} <span class="font-mono">{{ $report->report_number }}</span></h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                {{ __('Reported') }}: {{ $report->reported_at?->format('Y-m-d H:i') }}
                @if($report->verified_at) — {{ __('Verified') }}: {{ $report->verified_at->format('Y-m-d H:i') }}@endif
                @if($report->disposition_at) — {{ __('Decided') }}: {{ $report->disposition_at->format('Y-m-d H:i') }}@endif
            </p>
        </div>
        <a href="{{ route('damage-reports.index') }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 text-sm font-medium rounded-md shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700">
            {{ __('All Damage Reports') }}
        </a>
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

    {{-- Status pipeline --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div class="flex items-center gap-2 flex-wrap">
                @foreach(['pending', 'verified', 'inspected', 'disposed'] as $stage)
                @php $stageReached = collect(['pending', 'verified', 'inspected', 'disposed'])->search($report->status) >= collect(['pending', 'verified', 'inspected', 'disposed'])->search($stage); @endphp
                <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-medium
                    {{ $stageReached ? 'bg-emerald-600 text-white' : 'bg-gray-100 text-gray-500 dark:bg-gray-700 dark:text-gray-400' }}">
                    {{ ucfirst($stage) }}
                </span>
                @if(!$loop->last)
                <span class="text-gray-400 dark:text-gray-500">→</span>
                @endif
                @endforeach
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200">
                    {{ __('Disposition') }}: {{ $dispositionLabels[$report->disposition] ?? ucfirst($report->disposition) }}
                </span>
            </div>
        </div>

        {{-- Actions (policy × state × own-branch) --}}
        <div class="mt-5 flex flex-wrap items-center gap-3">
            @if($canVerify)
            <button wire:click="openVerify"
                    class="inline-flex items-center px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('Verify Damage') }}
            </button>
            @endif
            @if($canRoute)
            <button wire:click="routeToMain" wire:loading.attr="disabled" wire:target="routeToMain"
                    class="inline-flex items-center px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                {{ __('Route to Main Branch') }}
            </button>
            @endif
            @if($actionableForConsole)
            <a href="{{ route('damage-reports.console', ['report' => $report->id]) }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm">
                @if($report->disposition === \App\Modules\DamagedStock\Models\DamageReport::DISPOSITION_RETURN_TO_SUPPLIER)
                {{ __('Handle Supplier Rejection') }}
                @else
                {{ __('Decide Disposition') }}
                @endif
            </a>
            @endif
        </div>
    </div>

    {{-- Detail grid --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
        {{-- Garment --}}
        <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-4">{{ __('Garment') }}</h3>
            <dl class="space-y-3">
                <div class="flex justify-between">
                    <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('Barcode') }}</dt>
                    <dd class="text-sm font-mono text-gray-900 dark:text-white">{{ $report->garment?->barcode }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('Serial') }}</dt>
                    <dd class="text-sm font-mono text-gray-900 dark:text-white">{{ $report->garment?->fiscal_year_serial }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('Product') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $report->garment?->product?->name }} @if($report->garment?->productSize?->size_label)<span class="text-gray-500 dark:text-gray-400">· {{ $report->garment->productSize->size_label }}</span>@endif</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('Current status') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $report->garment?->status_label }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('Current location') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">
                        {{ $report->garment?->currentBranch?->name ?? __('—') }}
                        @if($report->garment?->currentLocation)
                        <span class="text-gray-400 dark:text-gray-500">· {{ $report->garment->currentLocation->name }}</span>
                        @endif
                    </dd>
                </div>
            </dl>
        </div>

        {{-- Report details --}}
        <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-4">{{ __('Report details') }}</h3>
            <dl class="space-y-3">
                <div class="flex justify-between">
                    <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('Reporting branch') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $report->branch?->name }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('Reported by') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $report->reporter?->full_name ?? $report->reporter?->username ?? __('—') }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('Verified by') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $report->verifier?->full_name ?? $report->verifier?->username ?? __('—') }}</dd>
                </div>
                @if($report->dispositionBy)
                <div class="flex justify-between">
                    <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('Disposition by') }}</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $report->dispositionBy->full_name ?? $report->dispositionBy->username }}</dd>
                </div>
                @endif
                @if($verificationNotes)
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('Verification notes') }}</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $verificationNotes }}</dd>
                </div>
                @endif
                @if($report->dispositionNotes)
                <div>
                    <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('Disposition notes') }}</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $report->dispositionNotes }}</dd>
                </div>
                @endif
                <div class="pt-2 border-t border-gray-200 dark:border-gray-700">
                    <dt class="text-sm text-gray-500 dark:text-gray-400">{{ __('Damage description') }}</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $report->damage_description }}</dd>
                </div>
                @if($originatingReturn)
                <div class="rounded-md bg-amber-50 dark:bg-amber-900 border-l-4 border-amber-400 p-3">
                    <p class="text-sm text-amber-800 dark:text-amber-200">
                        {{ __('Defective hand-off: this damage came from return :number.', ['number' => $originatingReturn]) }}
                        @if($originatingReturnId)
                        <a href="{{ route('returns.show', ['return' => $originatingReturnId]) }}" wire:navigate class="font-medium underline">{{ __('Open the return') }}</a>
                        @endif
                    </p>
                </div>
                @endif
            </dl>
        </div>
    </div>

    {{-- Movement chain (movements referenced to THIS report) --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
        <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Movement chain (this report)') }}</h3>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Movement') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('From') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('To') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('By') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('At') }}</th>
                    </tr>
                </thead>
                <tbody class="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                    @forelse($movements as $movement)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700" wire:key="movement-{{ $movement->id }}">
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">{{ ucfirst(str_replace('_', ' ', $movement->movement_type)) }}</td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">
                            {{ $movement->fromBranch?->code ?? '—' }} · {{ ucfirst(str_replace('_', ' ', $movement->from_status)) }}
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">
                            {{ $movement->toBranch?->code ?? '—' }}@if($movement->toLocation) · {{ $movement->toLocation->name }}@endif · {{ ucfirst(str_replace('_', ' ', $movement->to_status)) }}
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">{{ $movement->performedBy?->full_name ?? $movement->performedBy?->username ?? __('System') }}</td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">{{ $movement->performed_at?->format('Y-m-d H:i') }}</td>
                    </tr>
                    @empty
                    <tr><td colspan="5" class="px-6 py-12 text-center text-sm text-gray-500 dark:text-gray-400">{{ __('No movements recorded yet.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- Verification modal --}}
    @if($showVerifyModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-modal="true" role="dialog" aria-labelledby="verify-modal-title">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="absolute inset-0 bg-gray-900/50" wire:click="closeVerify"></div>
            <div class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-lg w-full p-6">
                <h2 id="verify-modal-title" class="text-lg font-medium text-gray-900 dark:text-white mb-2">{{ __('Verify Damage Report') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400 mb-4">{{ __('WF-12 step 2 — confirm the damage physically and sign the hand-off. Notes are recorded on the audit trail.') }}</p>
                @if($verifyErrors)
                <div class="mb-4 rounded-md bg-red-50 dark:bg-red-900 p-4">
                    @foreach($verifyErrors as $messages)
                        @foreach((array) $messages as $message)
                        <p class="text-sm text-red-800 dark:text-red-200">{{ $message }}</p>
                        @endforeach
                    @endforeach
                </div>
                @endif
                <textarea wire:model="verifyNotes" rows="3"
                          aria-label="{{ __('Verification notes') }}"
                          placeholder="{{ __('Findings (optional — recorded on the audit trail)') }}"
                          class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white mb-4"></textarea>
                <div class="flex justify-end gap-3">
                    <button wire:click="closeVerify" class="px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 text-sm font-medium rounded-md hover:bg-gray-50 dark:hover:bg-gray-700">{{ __('Back') }}</button>
                    <button wire:click="verify" wire:loading.attr="disabled" wire:target="verify"
                            class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">{{ __('Verify') }}</button>
                </div>
            </div>
        </div>
    </div>
    @endif
</div>
