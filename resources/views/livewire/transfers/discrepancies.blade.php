<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Transfer Discrepancies') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('The receiving branch\'s shortage / excess / wrong-item rows (WF-7 step 2e) — investigated by the supervisor, dispositioned by the admin. The queue moves nothing: the garments\' own states carry the facts (decision 8).') }}
            </p>
        </div>
        <a href="{{ route('transfers.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300 mt-4 sm:mt-0">{{ __('Back to transfers') }}</a>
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
                    <option value="open">{{ __('Open') }}</option>
                    <option value="investigating">{{ __('Investigating') }}</option>
                    <option value="resolved">{{ __('Resolved') }}</option>
                </x-ui.select>
            </x-ui.field>
        </x-ui.filter-bar>
    </x-ui.card>

    <div class="space-y-4">
        @forelse($discrepancies as $row)
        <x-ui.card>
            <div class="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-4">
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <a href="{{ route('transfers.show', $row->transferRequest) }}" wire:navigate class="font-mono text-sm font-medium text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">
                            {{ $row->transferRequest?->request_number ?? __('Transfer #:id', ['id' => $row->transfer_request_id]) }}
                        </a>
                        @php
                            $typeVariant = $row->discrepancy_type === 'shortage' ? 'red' : 'amber';
                            $statusVariant = match ($row->status) {
                                'open' => 'amber',
                                'investigating' => 'amber',
                                'resolved' => 'emerald',
                                default => 'gray',
                            };
                        @endphp
                        <x-ui.badge :variant="$typeVariant">{{ __(ucfirst(str_replace('_', ' ', $row->discrepancy_type))) }}</x-ui.badge>
                        <x-ui.badge :variant="$statusVariant">{{ __(ucfirst($row->status)) }}</x-ui.badge>
                    </div>
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
                        {{ __('Received at :branch — from :from', ['branch' => $row->transferRequest?->toBranch?->code ?? '—', 'from' => $row->transferRequest?->fromBranch?->code ?? '—']) }}
                        <span class="block text-xs text-gray-400 mt-1">{{ __('Recorded reason: :reason', ['reason' => $row->reason ?? '—']) }}</span>
                    </p>

                    {{-- The garment links — the originals never mutate (decision 8) --}}
                    @if($row->missing_garment_ids)
                    <p class="mt-2 text-sm text-gray-700 dark:text-gray-300">
                        {{ __('Missing garments:') }}
                        @foreach($row->missing_garment_ids as $garmentId)
                        <a href="{{ route('garments.show', $garmentId) }}" wire:navigate class="font-mono text-brand-600 hover:underline mr-2">#{{ $garmentId }}</a>
                        @endforeach
                    </p>
                    @endif
                    @if($row->excess_garment_ids)
                    <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">
                        {{ __('Excess garments:') }}
                        @foreach($row->excess_garment_ids as $garmentId)
                        <a href="{{ route('garments.show', $garmentId) }}" wire:navigate class="font-mono text-brand-600 hover:underline mr-2">#{{ $garmentId }}</a>
                        @endforeach
                    </p>
                    @endif

                    @if($row->status === 'investigating')
                    <p class="mt-2 text-xs text-gray-400">
                        {{ __('Under investigation by :name since :at', ['name' => $row->investigatedBy?->username ?? '—', 'at' => $row->investigated_at?->format('Y-m-d H:i')]) }}
                    </p>
                    @endif
                    @if($row->isResolved())
                    <p class="mt-2 text-xs text-gray-400">
                        {{ __('Resolved as ":decision" by :name at :at', [
                            'decision' => __(str_replace('_', ' ', $row->resolution_decision)),
                            'name' => $row->resolvedBy?->username ?? '—',
                            'at' => $row->resolved_at?->format('Y-m-d H:i'),
                        ]) }}
                        <span class="block mt-1">{{ __('Notes: :notes', ['notes' => $row->resolution_notes]) }}</span>
                    </p>
                    @endif
                </div>

                {{-- The actions — investigate (supervisor+) and resolve (admin) --}}
                <div class="w-full lg:w-96 shrink-0 space-y-4">
                    @if($canInvestigate && $row->status === 'open')
                    <div class="border border-border rounded-md p-3">
                        <p class="text-xs font-medium text-gray-700 dark:text-gray-300 mb-2">{{ __('Open the investigation') }}</p>
                        <x-ui.field label="{{ __('Investigation notes (mandatory)') }}" name="investigateNotes.{{ $row->id }}" class="mb-2">
                            <x-ui.textarea wire:model="investigateNotes.{{ $row->id }}" rows="2" placeholder="{{ __('What was checked and what was found — the documentation-first disposition (decision 8)') }}"></x-ui.textarea>
                        </x-ui.field>
                        <div class="flex justify-end">
                            <x-ui.button size="sm" wire:click="investigate({{ $row->id }})" wire:loading.attr="disabled">{{ __('Start the investigation') }}</x-ui.button>
                        </div>
                    </div>
                    @endif

                    @if($canResolve && $row->status !== 'resolved')
                    <div class="border border-border rounded-md p-3">
                        <p class="text-xs font-medium text-gray-700 dark:text-gray-300 mb-2">{{ __('The disposition (the Main Branch Admin, once)') }}</p>
                        <x-ui.field label="{{ __('Decision') }}" name="resolveDecisions.{{ $row->id }}" class="mb-2">
                            <x-ui.select wire:model="resolveDecisions.{{ $row->id }}">
                                <option value="">{{ __('Choose…') }}</option>
                                @foreach($decisions as $decision)
                                <option value="{{ $decision }}">{{ __(str_replace('_', ' ', $decision)) }}</option>
                                @endforeach
                            </x-ui.select>
                        </x-ui.field>
                        <x-ui.field label="{{ __('Resolution notes (mandatory — the per-garment pointers live here)') }}" name="resolveNotes.{{ $row->id }}" class="mb-2">
                            <x-ui.textarea wire:model="resolveNotes.{{ $row->id }}" rows="2" placeholder="{{ __('e.g. write-off adjustments #12/#13 settled the shortage; the excess was received in error') }}"></x-ui.textarea>
                        </x-ui.field>
                        <div class="flex justify-end">
                            <x-ui.button size="sm" variant="primary" wire:click="resolve({{ $row->id }})" wire:loading.attr="disabled">{{ __('Resolve') }}</x-ui.button>
                        </div>
                    </div>
                    @endif

                    {{-- The named keys rendered INLINE under the row (the Transfers convention) --}}
                    @if(isset($rowErrors[$row->id]))
                    <div class="rounded-md bg-red-50 dark:bg-red-950/50 p-3">
                        <p class="text-sm text-red-800 dark:text-red-300">{{ $rowErrors[$row->id] }}</p>
                    </div>
                    @endif
                </div>
            </div>
        </x-ui.card>
        @empty
        <x-ui.card>
            <x-ui.table.empty :message="__('No transfer discrepancy in this view — a shortage or excess is recorded at receive (WF-7 step 2e).')" icon="truck" />
        </x-ui.card>
        @endforelse
    </div>

    @if($discrepancies->hasPages())
    <div class="border-t border-border px-5 py-3 mt-4">{{ $discrepancies->links() }}</div>
    @endif
</div>
