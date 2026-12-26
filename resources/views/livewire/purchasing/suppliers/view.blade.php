<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Supplier Details') }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $supplier->display_name }}</p>
        </div>
        <div class="mt-4 sm:mt-0 flex flex-wrap gap-3">
            @can('update', $supplier)
            <a href="{{ route('suppliers.edit', $supplier) }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('Edit Supplier') }}
            </a>
            @endcan
            @if($canRecordPayment)
            <a href="{{ route('supplier-payments.create', $supplier) }}" wire:navigate
               class="inline-flex items-center px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('New supplier payment') }}
            </a>
            <a href="{{ route('supplier-payments.create', ['supplier' => $supplier, 'credit' => 1]) }}" wire:navigate
               class="inline-flex items-center px-4 py-2 border border-border text-sm font-medium rounded-md text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-800">
                {{ __('New credit note') }}
            </a>
            @endif
        </div>
    </div>

    {{-- Success flash on the E-sweep tokens (same pattern as suppliers/edit) --}}
    @if(session('success'))
    <div class="mb-4 rounded-md bg-emerald-50 dark:bg-emerald-950/50 p-4">
        <p class="text-sm text-emerald-800 dark:text-emerald-300">{{ session('success') }}</p>
    </div>
    @endif

    {{-- The supplier money (Session 6.8 — WF-23): the live outstanding + the payment activity. --}}
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3 mb-6">
        <x-ui.kpi label="{{ __('Outstanding — what we owe') }}" :value="number_format((float) $supplier->outstanding_balance, 2)" icon="arrow-right-left" :tone="(float) $supplier->outstanding_balance < 0 ? 'emerald' : 'brand'" />
        <x-ui.kpi label="{{ __('Confirmed payments') }}" :value="(string) $payments->where('status', 'confirmed')->count()" tone="gray" />
        <x-ui.kpi label="{{ __('Flagged for review') }}" :value="(string) $payments->where('needs_review', true)->count()" tone="amber" />
    </div>

    {{-- Supplier info --}}
    <x-ui.card class="mb-6">
        <dl class="grid grid-cols-1 md:grid-cols-2 gap-6">
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Code') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $supplier->code }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Name') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $supplier->name }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Contact Person') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $supplier->contact_person ?? __('N/A') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Phone') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $supplier->phone ?? __('N/A') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Email') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $supplier->email ?? __('N/A') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Address') }}</dt>
                <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $supplier->address ?? __('N/A') }}</dd>
            </div>
            <div>
                <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">{{ __('Status') }}</dt>
                <dd class="mt-1">
                    <x-ui.badge :variant="$supplier->is_active ? 'emerald' : 'gray'">{{ $supplier->is_active ? __('Active') : __('Inactive') }}</x-ui.badge>
                </dd>
            </div>
        </dl>
        <p class="mt-4 text-xs text-gray-500 dark:text-gray-400">
            {{ __('The outstanding balance accrues when goods are received and settles when a payment is confirmed (or a credit note is recorded). A negative balance means the supplier owes us.') }}
        </p>
    </x-ui.card>

    {{-- Payment history (WF-23) --}}
    <x-ui.card title="{{ __('Payments') }}" class="mb-6">
        <x-ui.table.wrapper>
            <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Payment') }}" />
                        <x-ui.table.th label="{{ __('Date') }}" />
                        <x-ui.table.th label="{{ __('Amount') }}" numeric />
                        <x-ui.table.th label="{{ __('Method') }}" />
                        <x-ui.table.th label="{{ __('Status') }}" />
                        <x-ui.table.th label="{{ __('Review') }}" />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse($payments as $payment)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                        <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">
                            <a href="{{ route('supplier-payments.show', $payment) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">{{ $payment->payment_number }}</a>
                            @if($payment->amount < 0)
                            <x-ui.badge variant="gray" class="ml-2">{{ __('Credit note') }}</x-ui.badge>
                            @endif
                        </x-ui.table.td>
                        <x-ui.table.td>{{ $payment->payment_date->format('Y-m-d') }}</x-ui.table.td>
                        <x-ui.table.td numeric class="{{ (float) $payment->amount < 0 ? 'text-emerald-700! dark:text-emerald-300!' : 'text-gray-900! dark:text-white!' }}">{{ number_format((float) $payment->amount, 2) }}</x-ui.table.td>
                        <x-ui.table.td>{{ $payment->payment_method }}</x-ui.table.td>
                        <x-ui.table.td>
                            @php
                                $paymentVariant = match($payment->status) {
                                    'confirmed' => 'emerald',
                                    'draft'     => 'amber',
                                    'reversed'  => 'gray',
                                    default     => 'gray',
                                };
                            @endphp
                            <x-ui.badge :variant="$paymentVariant">{{ ucfirst($payment->status) }}</x-ui.badge>
                        </x-ui.table.td>
                        <x-ui.table.td>
                            @if($payment->needs_review && $payment->status !== 'reversed')
                            <x-ui.badge variant="amber">{{ __('Possible duplicate — review') }}</x-ui.badge>
                            @else
                            <span class="text-gray-400">—</span>
                            @endif
                        </x-ui.table.td>
                    </tr>
                    @empty
                    <x-ui.table.empty :message="__('No payments recorded for this supplier yet.')" colspan="6" />
                    @endforelse
                </tbody>
            </x-ui.table.table>
        </x-ui.table.wrapper>
    </x-ui.card>

    {{-- Received purchases — the accrual's numbers (Session 6.6) --}}
    <x-ui.card title="{{ __('Received purchases') }}">
        <x-ui.table.wrapper>
            <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Purchase') }}" />
                        <x-ui.table.th label="{{ __('Status') }}" />
                        <x-ui.table.th label="{{ __('Units received') }}" numeric />
                        <x-ui.table.th label="{{ __('Ordered cost') }}" numeric />
                        <x-ui.table.th label="{{ __('Accrued — owed for this purchase') }}" numeric />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse($purchases as $purchase)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60">
                        <x-ui.table.td class="font-medium text-gray-900! dark:text-white!">
                            <a href="{{ route('purchases.show', $purchase) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400 hover:underline">{{ $purchase->purchase_number }}</a>
                        </x-ui.table.td>
                        <x-ui.table.td><x-ui.badge variant="gray">{{ ucfirst(str_replace('_', ' ', $purchase->status)) }}</x-ui.badge></x-ui.table.td>
                        <x-ui.table.td numeric>{{ (int) ($purchase->received_quantity ?? 0) }}</x-ui.table.td>
                        <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $purchase->total_cost, 2) }}</x-ui.table.td>
                        <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format($purchase->accruedCost(), 2) }}</x-ui.table.td>
                    </tr>
                    @empty
                    <x-ui.table.empty :message="__('No goods received from this supplier yet — the outstanding accrues at receiving.')" colspan="5" />
                    @endforelse
                </tbody>
            </x-ui.table.table>
        </x-ui.table.wrapper>
    </x-ui.card>
</div>
