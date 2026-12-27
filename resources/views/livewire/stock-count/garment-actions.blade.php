<div class="mt-6 border-t border-border pt-5">
    <h3 class="text-sm font-semibold text-gray-900 dark:text-white mb-3">{{ __('Stock control') }}</h3>

    @if($frozenCopy)
    <div class="mb-4 rounded-md bg-amber-50 dark:bg-amber-950/50 p-4">
        <p class="text-sm text-amber-800 dark:text-amber-300">{{ $frozenCopy }}</p>
    </div>
    @endif

    {{-- The pending report state — shown on the garment, decided on the queue --}}
    @if($pendingReport)
    <div class="rounded-md border border-border p-4 mb-4">
        <div class="flex items-center justify-between">
            <div>
                <x-ui.badge variant="amber" :dot="true">{{ __('Pending') }}</x-ui.badge>
                <span class="text-sm text-gray-700 dark:text-gray-300 ml-2">
                    @if($pendingReport->adjustment_type === 'restore')
                    {{ __('Recovery report (WF-20) — restore to available at :branch', ['branch' => $pendingReport->toBranch?->code ?? '—']) }}
                    @else
                    {{ __('Misplaced report (WF-21) — location correction :from → :to', ['from' => $pendingReport->fromBranch?->code ?? '—', 'to' => $pendingReport->toBranch?->code ?? '—']) }}
                    @endif
                </span>
            </div>
            <span class="text-xs text-gray-400">
                {{ __('Filed by :name at :at', ['name' => $pendingReport->submittedBy?->username ?? '—', 'at' => $pendingReport->submitted_at?->format('Y-m-d H:i')]) }}
            </span>
        </div>
        <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ $pendingReport->reason }}</p>
        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
            @can('approve', \App\Modules\StockCount\Models\StockCount::class)
            <a href="{{ route('stock-counts.approvals') }}" wire:navigate class="text-brand-600 hover:underline">{{ __('Decide it on the approval queue') }}</a>
            @elsecan('stock_count.submit')
            {{ __('Waiting on the Main Branch Admin\'s decision — the garment keeps its recorded state until then.') }}
            @endcan
        </p>
    </div>
    @endif

    @if($rejectedReports->isNotEmpty())
    <div class="rounded-md border border-border p-4 mb-4">
        <p class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">{{ __('Rejected reports (the record stays — the garment keeps its recorded state):') }}</p>
        <ul class="space-y-1 text-sm text-gray-600 dark:text-gray-400">
            @foreach($rejectedReports as $report)
            <li>
                <x-ui.badge variant="red">{{ __('Rejected') }}</x-ui.badge>
                <span class="ml-2">{{ $report->adjustment_type === 'restore' ? __('Recovery') : __('Misplaced') }} — {{ $report->rejected_at?->format('Y-m-d H:i') }}</span>
                @if($report->rejection_reason)
                <span class="block text-xs text-gray-400 ml-8">{{ $report->rejection_reason }}</span>
                @endif
            </li>
            @endforeach
        </ul>
    </div>
    @endif

    {{-- The recovery report (WF-20) --}}
    @if($garment->current_status === \App\Modules\Inventory\Models\Garment::STATUS_MISSING)
    @if($canRecover)
    <x-ui.card title="{{ __('Report the recovery (WF-20)') }}" class="mb-4">
        <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
            {{ __('The garment is missing — a supervisor who PHYSICALLY VERIFIED it reports the recovery; the admin\'s approval restores it to available at the branch where it was found. The original missing report stays on the ledger forever.') }}
        </p>
        <div class="grid grid-cols-1 gap-4">
            <x-ui.field label="{{ __('Verification explanation (mandatory)') }}" name="explanation" hint="{{ __('What was verified, where, by whom — the supervisor\'s verification IS the report (WF-20 step 3d).') }}">
                <x-ui.textarea wire:model="explanation" rows="3" class="mt-1" placeholder="{{ __('e.g. Physically verified on our shelf — barcode and condition checked') }}"></x-ui.textarea>
                @error('explanation') <x-ui.error :message="$message" /> @enderror
            </x-ui.field>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <x-ui.field label="{{ __('Found at branch') }}" name="foundBranchId" hint="{{ $isAdmin ? __('The admin names the branch where the garment was found.') : __('Where you verified it — your branch.') }}">
                    @if($isAdmin)
                    <x-ui.select wire:model="foundBranchId" class="mt-1">
                        <option value="0">{{ __('Choose…') }}</option>
                        @foreach($branches as $branch)
                        <option value="{{ $branch->id }}">{{ $branch->code }} — {{ $branch->name }}</option>
                        @endforeach
                    </x-ui.select>
                    @else
                    <x-ui.input type="text" value="{{ __('Your branch') }}" disabled class="mt-1 opacity-60" />
                    @endif
                </x-ui.field>
                <x-ui.field label="{{ __('Evidence (optional)') }}" name="recoveryEvidence" hint="{{ __('jpg / png / webp / pdf, private disk.') }}">
                    <input type="file" wire:model="recoveryEvidence" accept=".jpg,.jpeg,.png,.webp,.pdf"
                           class="mt-1 block w-full text-sm text-gray-700 dark:text-gray-300 file:mr-3 file:px-3 file:py-1.5 file:rounded-md file:border-0 file:bg-brand-600 file:text-white file:text-sm file:font-medium" />
                </x-ui.field>
            </div>
        </div>
        @if($errorMessage)
        <div class="mt-3 rounded-md bg-red-50 dark:bg-red-950/50 p-4">
            <p class="text-sm text-red-800 dark:text-red-300">{{ $errorMessage }}</p>
        </div>
        @endif
        <div class="mt-4 flex justify-end">
            <x-ui.button wire:click="reportRecovery" wire:loading.attr="disabled">{{ __('File the recovery report') }}</x-ui.button>
        </div>
    </x-ui.card>
    @elseif($viewer->can('stock_count.count') && ! $viewer->hasRole('main_branch_admin'))
    <div class="rounded-md bg-gray-50 dark:bg-gray-900 p-4 mb-4">
        <p class="text-sm text-gray-600 dark:text-gray-400">
            {{ __('This garment is missing. A supervisor\'s verified recovery report (WF-20) is what starts the return — escalate to your supervisor if you found it.') }}
        </p>
    </div>
    @endif
    @endif

    {{-- The misplaced report (WF-21) --}}
    @if($isMisplaceable)
    <x-ui.card title="{{ __('Report the misplaced garment (WF-21)') }}" class="mb-4">
        <p class="text-sm text-gray-600 dark:text-gray-400 mb-1">
            {{ __('This garment is RECORDED at :branch — you are scanning it elsewhere. A valid barcode proves identity, not authority: your scan reports it, the finding branch never claims it. The garment becomes missing at its recorded branch and the admin relocates it only by approval.', ['branch' => $garment->currentBranch?->code ?? ('branch #'.$recordedBranchId)]) }}
        </p>
        <div class="grid grid-cols-1 gap-4 mt-3">
            <x-ui.field label="{{ __('Note (optional)') }}" name="misplacedNote" hint="{{ __('What you saw — the factual default note is composed when left blank.') }}">
                <x-ui.textarea wire:model="misplacedNote" rows="2" class="mt-1" placeholder="{{ __('e.g. Scanned on our receiving bench — the tag reads B1 stock') }}"></x-ui.textarea>
            </x-ui.field>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                @if($isAdmin)
                <x-ui.field label="{{ __('Found at branch') }}" name="foundBranchId" hint="{{ __('The admin must name the branch where the garment stands.') }}">
                    <x-ui.select wire:model="foundBranchId" class="mt-1">
                        <option value="0">{{ __('Choose…') }}</option>
                        @foreach($branches as $branch)
                        <option value="{{ $branch->id }}">{{ $branch->code }} — {{ $branch->name }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                @endif
                <x-ui.field label="{{ __('Evidence (optional)') }}" name="misplacedEvidence" hint="{{ __('jpg / png / webp / pdf, private disk.') }}">
                    <input type="file" wire:model="misplacedEvidence" accept=".jpg,.jpeg,.png,.webp,.pdf"
                           class="mt-1 block w-full text-sm text-gray-700 dark:text-gray-300 file:mr-3 file:px-3 file:py-1.5 file:rounded-md file:border-0 file:bg-brand-600 file:text-white file:text-sm file:font-medium" />
                </x-ui.field>
            </div>
        </div>
        @if($errorMessage)
        <div class="mt-3 rounded-md bg-red-50 dark:bg-red-950/50 p-4">
            <p class="text-sm text-red-800 dark:text-red-300">{{ $errorMessage }}</p>
        </div>
        @endif
        <div class="mt-4 flex justify-end">
            <x-ui.button wire:click="reportMisplaced" wire:loading.attr="disabled">{{ __('File the misplaced report') }}</x-ui.button>
        </div>
    </x-ui.card>
    @endif
</div>
