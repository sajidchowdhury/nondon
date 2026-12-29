<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Hand over your cash') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('When your shift ends, hand the cash you collected to a colleague. They count it in front of you and it moves to the branch drawer — your cash in hand goes down by what they confirm.') }}
            </p>
        </div>
        <a href="{{ route('cash.handovers.index') }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300 mt-4 sm:mt-0">{{ __('Back to handovers') }}</a>
    </div>

    <x-ui.kpi label="{{ __('Your cash in hand') }}" :value="number_format($balance, 2)" icon="arrow-right-left" class="mb-6" />

    {{-- THE ORDER, SAID ONCE (the owner's report, 2026-12-29: hand-over and
         closing "seem confusing — which one user need to do first?"). Each
         number is typed exactly once: the seller's here, the drawer's at the
         closing. --}}
    <x-ui.card class="mb-6">
        <p class="text-sm font-medium text-gray-900 dark:text-white">{{ __('How a day\'s cash closes — two steps, each typed once') }}</p>
        <ol class="mt-2 space-y-1 text-sm text-gray-600 dark:text-gray-400">
            <li class="flex gap-2"><span class="font-semibold text-brand-700 dark:text-brand-300">1</span><span>{{ __('You hand over your cash — a colleague counts it in front of you. Hand over everything before you leave.') }}</span></li>
            <li class="flex gap-2"><span class="font-semibold text-brand-700 dark:text-brand-300">2</span><span>{{ __('The supervisor counts the branch drawer once and closes the day. Cash still in your box is not part of that count.') }}</span></li>
        </ol>
    </x-ui.card>

    @if($balance <= 0)
    <x-ui.card>
        <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('You have no cash to hand over — your cash in hand is 0.00. Cash sales are added to it as you collect them.') }}</p>
    </x-ui.card>
    @else
    <x-ui.card title="{{ __('Handover details') }}">
        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
            <x-ui.field label="{{ __('Amount you are handing over') }}" name="amount" hint="{{ __('Filled in with everything you hold. Keeping some as change money? Type the smaller amount — the rest stays on your name and shows at the day\'s closing.') }}">
                <x-ui.input type="number" step="0.01" min="0" wire:model="amount" class="mt-1" />
            </x-ui.field>
            <x-ui.field label="{{ __('Who will count it') }}" name="receivingSupervisorId" hint="{{ __('Any active colleague of your branch — no designation needed.') }}">
                <x-ui.select wire:model="receivingSupervisorId" class="mt-1">
                    <option value="">{{ __('Choose…') }}</option>
                    @foreach($receivers as $receiver)
                    <option value="{{ $receiver['id'] }}">{{ $receiver['name'] }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Optional note') }}" name="notes" class="sm:col-span-2">
                <x-ui.textarea wire:model="notes" rows="2" class="mt-1" placeholder="{{ __('e.g. end of morning — 500s and 100s separated') }}"></x-ui.textarea>
            </x-ui.field>
        </div>

        @if($errorMessage)
        <div class="mt-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4">
            <p class="text-sm text-red-800 dark:text-red-300">{{ $errorMessage }}</p>
        </div>
        @endif

        <div class="mt-6 flex flex-col sm:flex-row sm:justify-end gap-3">
            <x-ui.button variant="ghost" wire:click="$set('amount', ''); $set('notes', '')">{{ __('Clear') }}</x-ui.button>
            <x-ui.button
                x-data
                @click="$dispatch('confirm', { id: 'handover-submit', title: {{ Js::from(__('Hand over this cash?')) }}, message: {{ Js::from(__('They will count it in front of you. You cannot hand over more than your current balance.')) }}, confirmText: {{ Js::from(__('Record handover')) }} })">
                {{ __('Record handover') }}
            </x-ui.button>
        </div>
    </x-ui.card>
    @endif

    {{-- Kit confirm (scope E): one instance per page; the affirmative
         listener invokes the same Livewire action. --}}
    <span x-data @confirm-yes.window="$event.detail.id === 'handover-submit' && $wire.initiateHandover()" class="hidden" aria-hidden="true"></span>
    <x-ui.confirm tone="brand" />
</div>
