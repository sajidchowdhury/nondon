<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white font-mono">{{ $sheet->count_number }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                @if($canSubmit)
                {{ __('The review — every discrepant line carries a mandatory reason; the missing garments are marked missing only when you submit (WF-17 step 5).') }}
                @elseif($canDecide)
                {{ __('The decision — approve or reject each proposed adjustment, then finalize the count; the freeze releases on either decision (WF-17 step 6, WF-19).') }}
                @else
                {{ __('The count\'s document — the lines, the reasons and the decisions (read-only for your role).') }}
                @endif
            </p>
        </div>
        <div class="mt-4 sm:mt-0 flex items-center gap-3">
            @php
                $sheetVariant = match ($sheet->status) {
                    'planned' => 'gray',
                    'in_progress', 'counted', 'submitted' => 'amber',
                    'approved' => 'emerald',
                    'rejected' => 'red',
                    default => 'gray',
                };
            @endphp
            <x-ui.badge :variant="$sheetVariant">{{ __(ucfirst(str_replace('_', ' ', $sheet->status))) }}</x-ui.badge>
            @if($sheet->isFrozen())
            <x-ui.badge variant="amber" :dot="true">{{ __('Frozen since :at', ['at' => $sheet->freeze_started_at?->format('Y-m-d H:i')]) }}</x-ui.badge>
            @elseif($sheet->freeze_released_at !== null)
            <x-ui.badge variant="emerald" :dot="true">{{ __('Freeze released :at', ['at' => $sheet->freeze_released_at?->format('Y-m-d H:i')]) }}</x-ui.badge>
            @elseif($sheet->freeze_type === 'none')
            <x-ui.badge variant="gray">{{ __('No freeze') }}</x-ui.badge>
            @endif
            <a href="{{ route('stock-counts.show', $sheet) }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300">{{ __('The sheet') }}</a>
            <a href="{{ route('stock-counts.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300">{{ __('Back to counts') }}</a>
        </div>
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

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3 mb-6">
        <x-ui.kpi label="{{ __('Branch') }}" :value="$sheet->branch?->code.' — '.$sheet->branch?->name" icon="warehouse" tone="gray" />
        <x-ui.kpi label="{{ __('Discrepant lines') }}" :value="$discrepantLines->count()" icon="triangle-alert" :tone="$discrepantLines->count() > 0 ? 'amber' : 'gray'" />
        <x-ui.kpi label="{{ __('Submitted by') }}" :value="$verifiedBy?->username ?? '—'" icon="shield-check" tone="gray" />
    </div>

    {{-- THE SUPERVISOR'S REVIEW + SUBMIT (status counted) --}}
    @if($canSubmit)
    @if($missingLines->isNotEmpty())
    <div class="mb-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4">
        <p class="text-sm font-medium text-red-800 dark:text-red-300 mb-1">
            {{ __('These garments will be marked missing when you submit — each gets a missing_report movement at this branch and the garment\'s status becomes missing:') }}
        </p>
        <ul class="list-disc list-inside text-sm text-red-800 dark:text-red-300 font-mono">
            @foreach($missingLines as $line)
            <li>{{ $line->garment->barcode }} — {{ $line->garment->product?->name }} ({{ __('serial :serial', ['serial' => $line->garment->fiscal_year_serial]) }})</li>
            @endforeach
        </ul>
    </div>
    @endif

    <x-ui.card title="{{ __('Reasons for the discrepancies') }}">
        <div class="space-y-6">
            @foreach($discrepantLines as $line)
            @php $lineId = $line->id; @endphp
            <div class="border border-border rounded-md p-4">
                <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-2">
                    <div>
                        <span class="font-mono text-sm text-gray-900 dark:text-white">{{ $line->garment->barcode }}</span>
                        <span class="text-sm text-gray-500 dark:text-gray-400"> — {{ $line->garment->product?->name }} {{ $line->garment->productSize?->size_label }}</span>
                    </div>
                    @php $discVariant = $line->discrepancy_type === 'missing' ? 'red' : 'amber'; @endphp
                    <x-ui.badge :variant="$discVariant">{{ __(ucfirst(str_replace('_', ' ', $line->discrepancy_type))) }}</x-ui.badge>
                </div>
                <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <x-ui.field label="{{ __('Reason (mandatory)') }}" name="reasons.{{ $lineId }}">
                        <x-ui.textarea wire:model="reasons.{{ $lineId }}" rows="2" class="mt-1" placeholder="{{ __('What actually happened on the floor — the admin decides from this') }}"></x-ui.textarea>
                    </x-ui.field>
                    <x-ui.field label="{{ __('Evidence (optional)') }}" name="evidence.{{ $lineId }}" hint="{{ __('jpg / png / webp / pdf, private disk — never publicly reachable.') }}">
                        <input type="file" wire:model="evidence.{{ $lineId }}" accept=".jpg,.jpeg,.png,.webp,.pdf"
                               class="mt-1 block w-full text-sm text-gray-700 dark:text-gray-300 file:mr-3 file:px-3 file:py-1.5 file:rounded-md file:border-0 file:bg-brand-600 file:text-white file:text-sm file:font-medium" />
                    </x-ui.field>
                </div>
            </div>
            @endforeach
        </div>

        @error('reasons.*') <x-ui.error :message="$message" /> @enderror

        <div class="mt-6 flex justify-end">
            <x-ui.button variant="primary" wire:click="submit" wire:loading.attr="disabled">
                {{ __('Submit the count') }}
            </x-ui.button>
        </div>
    </x-ui.card>
    @endif

    {{-- THE ADMIN'S DECISIONS (status submitted) --}}
    @if($canDecide)
    <x-ui.card title="{{ __('The per-line decisions (WF-19)') }}" class="mb-4">
        <div class="space-y-6">
            @foreach($discrepantLines as $line)
            @php
                $lineId = $line->id;
                $adjustment = $lineAdjustments->get($lineId);
                $allowedTypes = $typesForDiscrepancy[$line->discrepancy_type] ?? [];
                $chosenType = $types[$lineId] ?? ($allowedTypes[0] ?? null);
            @endphp
            <div class="border border-border rounded-md p-4">
                <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-2">
                    <div>
                        <span class="font-mono text-sm text-gray-900 dark:text-white">{{ $line->garment->barcode }}</span>
                        <span class="text-sm text-gray-500 dark:text-gray-400"> — {{ $line->garment->product?->name }} {{ $line->garment->productSize?->size_label }}</span>
                        <span class="block text-xs text-gray-400 mt-1">{{ __('Supervisor\'s reason: :reason', ['reason' => $line->reason ?? '—']) }}</span>
                    </div>
                    @php $discVariant = $line->discrepancy_type === 'missing' ? 'red' : 'amber'; @endphp
                    <x-ui.badge :variant="$discVariant">{{ __(ucfirst(str_replace('_', ' ', $line->discrepancy_type))) }}</x-ui.badge>
                </div>

                @if($adjustment)
                <div class="mt-3 rounded-md bg-gray-50 dark:bg-gray-900 p-3">
                    <p class="text-sm text-gray-700 dark:text-gray-300">
                        {{ __('Decided: :status — :type (movement booked through the governed path; a decided adjustment is immutable).', [
                            'status' => __(ucfirst($adjustment->status)),
                            'type' => __(ucfirst(str_replace('_', ' ', $adjustment->adjustment_type))),
                        ]) }}
                        @if($adjustment->status === 'rejected')
                        <span class="block text-xs text-gray-400 mt-1">{{ __('Rejection reason: :reason', ['reason' => $adjustment->rejection_reason]) }}</span>
                        @endif
                    </p>
                </div>
                @else
                <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <x-ui.field label="{{ __('Decision') }}" name="decisions.{{ $lineId }}">
                        <div class="mt-1 flex items-center space-x-4">
                            <label class="flex items-center">
                                <x-ui.radio wire:model.live="decisions.{{ $lineId }}" value="approve" />
                                <span class="ml-2 text-sm text-gray-700 dark:text-gray-300">{{ __('Approve') }}</span>
                            </label>
                            <label class="flex items-center">
                                <x-ui.radio wire:model.live="decisions.{{ $lineId }}" value="reject" />
                                <span class="ml-2 text-sm text-gray-700 dark:text-gray-300">{{ __('Reject') }}</span>
                            </label>
                        </div>
                    </x-ui.field>

                    @if(($decisions[$lineId] ?? 'approve') === 'approve')
                    <x-ui.field label="{{ __('Adjustment type') }}" name="types.{{ $lineId }}" hint="{{ __('The type maps to one governed movement shape (decision 4).') }}">
                        <x-ui.select wire:model.live="types.{{ $lineId }}" class="mt-1">
                            @foreach($allowedTypes as $type)
                            <option value="{{ $type }}">{{ __(ucfirst(str_replace('_', ' ', $type))) }}</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                    @endif
                </div>

                @if(($decisions[$lineId] ?? 'approve') === 'approve')
                <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-3">
                    @if($chosenType === 'status_change')
                    <x-ui.field label="{{ __('New status') }}" name="toStatus.{{ $lineId }}">
                        <x-ui.select wire:model="toStatus.{{ $lineId }}" class="mt-1">
                            <option value="">{{ __('Choose…') }}</option>
                            @foreach($statusChangeTargets as $target)
                            <option value="{{ $target }}">{{ __(ucfirst(str_replace('_', ' ', $target))) }}</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                    @endif

                    @if($chosenType === 'restore' || $chosenType === 'location_change')
                    <x-ui.field label="{{ __('Target branch') }}" name="toBranch.{{ $lineId }}">
                        <x-ui.select wire:model.live="toBranch.{{ $lineId }}" class="mt-1">
                            <option value="">{{ $chosenType === 'restore' ? __('Choose…') : __('This branch (default)') }}</option>
                            @foreach($branches as $branch)
                            <option value="{{ $branch->id }}">{{ $branch->code }} — {{ $branch->name }}</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                    @if(($toBranch[$lineId] ?? 0) !== 0 && $chosenType === 'location_change')
                    <x-ui.field label="{{ __('Target location') }}" name="toLocation.{{ $lineId }}">
                        <x-ui.select wire:model="toLocation.{{ $lineId }}" class="mt-1">
                            <option value="0">{{ __('The branch default') }}</option>
                            @foreach($locationsByBranch->get((int) ($toBranch[$lineId] ?? 0), collect()) as $location)
                            <option value="{{ $location->id }}">{{ $location->code }} — {{ $location->name }}</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                    @endif
                    @endif
                </div>
                @endif

                <x-ui.field label="{{ __('Note') }}" name="notes.{{ $lineId }}" hint="{{ __('Mandatory on reject — the reason is the record (WF-19).') }}" class="mt-3">
                    <x-ui.textarea wire:model="notes.{{ $lineId }}" rows="2" class="mt-1"></x-ui.textarea>
                </x-ui.field>

                <div class="mt-3 flex justify-end">
                    <x-ui.button
                        wire:click="decideLine({{ $lineId }})"
                        wire:loading.attr="disabled">
                        {{ __('Decide this line') }}
                    </x-ui.button>
                </div>
                @endif
            </div>
            @endforeach
        </div>
    </x-ui.card>

    <x-ui.card title="{{ __('Finalize the count') }}">
        <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
            {{ __('Every discrepant line must carry its decision before the count is approved; on approve OR reject the freeze releases — every frozen garment returns to its expected status (missing garments stay missing).') }}
        </p>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <x-ui.field label="{{ __('Decision') }}" name="finalizeDecision">
                <div class="mt-1 flex items-center space-x-4">
                    <label class="flex items-center">
                        <x-ui.radio wire:model="finalizeDecision" value="approve" />
                        <span class="ml-2 text-sm text-gray-700 dark:text-gray-300">{{ __('Approve the count') }}</span>
                    </label>
                    <label class="flex items-center">
                        <x-ui.radio wire:model="finalizeDecision" value="reject" />
                        <span class="ml-2 text-sm text-gray-700 dark:text-gray-300">{{ __('Reject the count') }}</span>
                    </label>
                </div>
            </x-ui.field>
            <x-ui.field label="{{ __('Note') }}" name="finalizeNote" hint="{{ __('Mandatory on reject.') }}">
                <x-ui.textarea wire:model="finalizeNote" rows="2" class="mt-1"></x-ui.textarea>
            </x-ui.field>
        </div>
        <div class="mt-4 flex justify-end">
            <x-ui.button
                variant="{{ $finalizeDecision === 'approve' ? 'primary' : 'danger' }}"
                wire:click="finalize"
                wire:loading.attr="disabled">
                {{ __('Finalize') }}
            </x-ui.button>
        </div>
    </x-ui.card>
    @endif

    {{-- THE DECIDED / READ-ONLY STATE --}}
    @if($sheet->status === 'approved' || $sheet->status === 'rejected')
    <x-ui.card title="{{ __('The decision record') }}">
        <p class="text-sm text-gray-700 dark:text-gray-300">
            @if($sheet->status === 'approved')
            {{ __('Approved by :name at :at — every proposed adjustment was decided; the freeze released.', ['name' => $sheet->approvedBy?->username ?? '—', 'at' => $sheet->approved_at?->format('Y-m-d H:i')]) }}
            @else
            {{ __('Rejected by :name at :at — nothing was adjusted; the freeze released.', ['name' => $sheet->rejectedBy?->username ?? '—', 'at' => $sheet->rejected_at?->format('Y-m-d H:i')]) }}
            @endif
            @if($sheet->rejection_reason)
            <span class="block text-xs text-gray-400 mt-1">{{ __('Reason: :reason', ['reason' => $sheet->rejection_reason]) }}</span>
            @endif
        </p>
    </x-ui.card>
    @endif
</div>
