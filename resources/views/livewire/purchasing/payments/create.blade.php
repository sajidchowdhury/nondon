<div>
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ $creditNote ? __('New Credit Note') : __('New Supplier Payment') }} — {{ $supplier->display_name }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                @if($creditNote)
                    {{ __('A credit note settles a supplier return: the damaged goods the supplier took back. Recording it reduces what we owe — no cash moves (WF-23).') }}
                @else
                    {{ __('Paying the supplier from the Main Branch drawer. Recording creates a draft; the money moves only when you confirm it (WF-23).') }}
                @endif
            </p>
        </div>
        <a href="{{ route('suppliers.show', $supplier) }}" wire:navigate class="text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300 mt-4 sm:mt-0">{{ __('Back to the supplier') }}</a>
    </div>

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3 mb-6">
        <x-ui.kpi label="{{ __('Outstanding — what we owe') }}" :value="number_format($outstanding, 2)" icon="arrow-right-left" :tone="$outstanding < 0 ? 'emerald' : 'brand'" />
        <x-ui.kpi label="{{ __('Main Branch drawer') }}" :value="number_format($mainAccountBalance, 2)" tone="gray" />
        <x-ui.kpi label="{{ __('After confirming') }}" :value="number_format($outstanding - abs((float) ($amount !== '' ? $amount : 0)), 2)" tone="amber" />
    </div>

    <x-ui.card title="{{ $creditNote ? __('Credit note details') : __('Payment details') }}" class="max-w-3xl">
        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2">
            <x-ui.field label="{{ __('Amount') }}" name="amount" hint="{{ $creditNote ? __('The value of the goods returned — type it as a positive number; the credit note is the negative instrument.') : __('What this payment settles.') }}">
                <x-ui.input type="number" step="0.01" min="0" wire:model.live="amount" class="mt-1" />
            </x-ui.field>
            <x-ui.field label="{{ __('Against purchase (optional)') }}" name="purchaseId" hint="{{ __('Received purchases only — the accrued figure is what is owed for that purchase.') }}">
                <x-ui.select wire:model="purchaseId" class="mt-1">
                    <option value="">{{ __('General payment') }}</option>
                    @foreach($purchases as $purchase)
                    <option value="{{ $purchase['id'] }}">{{ $purchase['number'] }} — {{ __('accrued :accrued (ordered :ordered)', ['accrued' => $purchase['accrued'], 'ordered' => $purchase['ordered']]) }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="{{ __('Payment date') }}" name="paymentDate">
                <x-ui.input type="date" wire:model="paymentDate" class="mt-1" />
            </x-ui.field>
            <x-ui.field label="{{ __('Payment method') }}" name="paymentMethod">
                <x-ui.select wire:model.live="paymentMethod" class="mt-1">
                    @foreach($methods as $method)
                    <option value="{{ $method->name }}">{{ $method->display_name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            @if(! $creditNote)
            <x-ui.field label="{{ __('Reference number') }}" name="referenceNumber" hint="{{ __('The bank slip or transaction id — required for cards and mobile rails.') }}">
                <x-ui.input type="text" wire:model="referenceNumber" class="mt-1" />
            </x-ui.field>
            @endif
            @if($creditNote)
            <x-ui.field label="{{ __('Supplier-return report (optional)') }}" name="damageReportId" hint="{{ __('The damage report whose goods the supplier took back — the linkage is recorded on the credit note.') }}">
                <x-ui.select wire:model="damageReportId" class="mt-1">
                    <option value="">{{ __('No report linked') }}</option>
                    @foreach($damageReports as $report)
                    <option value="{{ $report['id'] }}">{{ $report['number'] }} · {{ $report['branch'] }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            @endif
            <x-ui.field label="{{ __('Optional note') }}" name="notes" class="sm:col-span-2">
                <x-ui.textarea wire:model="notes" rows="2" class="mt-1"></x-ui.textarea>
            </x-ui.field>
        </div>

        @if($errorMessage)
        <div class="mt-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4">
            <p class="text-sm text-red-800 dark:text-red-300">{{ $errorMessage }}</p>
        </div>
        @endif

        @php $recordTitle = $creditNote ? __('Record this credit note?') : __('Record this payment draft?'); @endphp
        <div class="mt-6 flex flex-col sm:flex-row sm:justify-end gap-3">
            <x-ui.button
                x-data
                @click="$dispatch('confirm', { id: 'payment-record', title: {{ Js::from($recordTitle) }}, message: {{ Js::from(__('Recording creates a draft. Confirming is the money event — you do that on the payment page.')) }}, confirmText: {{ Js::from(__('Record draft')) }} })">
                {{ __('Record draft') }}
            </x-ui.button>
        </div>
    </x-ui.card>

    <span x-data @confirm-yes.window="$event.detail.id === 'payment-record' && $wire.recordPayment()" class="hidden" aria-hidden="true"></span>
    <x-ui.confirm tone="brand" />
</div>
