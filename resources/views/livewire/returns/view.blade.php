<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Return') }} <span class="font-mono">{{ $return->return_number }}</span></h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                {{ __('Type') }}: {{ $return->return_type === \App\Modules\Returns\Models\SalesReturn::TYPE_PHYSICAL_POS ? __('In-store (WF-10)') : __('Online (WF-11)') }}
                — {{ __('Created') }}: {{ $return->created_at?->format('Y-m-d H:i') }}
            </p>
        </div>
        <a href="{{ route('returns.index') }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 text-sm font-medium rounded-md shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700">
            {{ __('All Returns') }}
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

    @if(session('error'))
    <div class="mb-4 rounded-md bg-red-50 dark:bg-red-900 p-4">
        <p class="text-sm text-red-800 dark:text-red-200">{{ session('error') }}</p>
    </div>
    @endif

    {{-- Status header --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div class="flex items-center gap-3">
                <span class="inline-flex items-center px-3 py-1 rounded-full text-sm font-medium
                    @switch($return->refund_status)
                        @case('pending') bg-yellow-100 text-yellow-800 dark:bg-yellow-900 dark:text-yellow-200 @break
                        @case('approved') bg-teal-100 text-teal-800 dark:bg-teal-900 dark:text-teal-200 @break
                        @case('rejected') bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200 @break
                        @case('completed') bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200 @break
                        @default bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200
                    @endswitch">
                    {{ ucfirst($return->refund_status) }}
                </span>
                @if($return->is_defective)
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200">{{ __('Contains defective items') }}</span>
                @endif
            </div>
            <div class="text-right">
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Total refund') }}</p>
                <p class="text-2xl font-bold text-gray-900 dark:text-white">{{ number_format((float) $return->total_refund_amount, 2) }}</p>
            </div>
        </div>
    </div>

    {{-- Detail grid --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
        <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-3">{{ __('Original Sale & Customer') }}</h3>
            <dl class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Original invoice') }}</dt>
                    <dd class="mt-1 font-mono text-gray-900 dark:text-white">
                        @if($return->originalSaleInvoice)
                        <a href="{{ route('pos.print-receipt', $return->originalSaleInvoice) }}" class="text-emerald-600 hover:text-emerald-900">{{ $return->originalSaleInvoice->invoice_number }}</a>
                        @else
                        {{ __('—') }}
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Branch') }}</dt>
                    <dd class="mt-1 text-gray-900 dark:text-white">{{ $return->branch?->name }} ({{ $return->branch?->code }})</dd>
                </div>
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Customer') }}</dt>
                    <dd class="mt-1 text-gray-900 dark:text-white">
                        @if($return->customer)
                        {{ $return->customer->phone }}@if($return->customer->name) · {{ $return->customer->name }}@endif
                        @else
                        {{ __('—') }}
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Return reason') }}</dt>
                    <dd class="mt-1 text-gray-900 dark:text-white">{{ $return->return_reason ?? __('—') }}</dd>
                </div>
            </dl>
        </div>

        <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-3">{{ __('Approval Trail') }}</h3>
            <dl class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Initiated by') }}</dt>
                    <dd class="mt-1 text-gray-900 dark:text-white">{{ $return->processor?->full_name ?? $return->processor?->username ?? __('—') }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Approved by') }}</dt>
                    <dd class="mt-1 text-gray-900 dark:text-white">
                        @if($return->approver)
                        {{ $return->approver->full_name ?? $return->approver->username }}
                        <span class="text-xs text-gray-500 dark:text-gray-400">({{ $return->approved_at?->format('Y-m-d H:i') }})</span>
                        @else
                        {{ __('—') }}
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Approval limit at approval') }}</dt>
                    <dd class="mt-1 text-gray-900 dark:text-white">{{ number_format($approvalLimit, 2) }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Completed at') }}</dt>
                    <dd class="mt-1 text-gray-900 dark:text-white">{{ $return->completed_at?->format('Y-m-d H:i') ?? __('—') }}</dd>
                </div>
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Refund method') }}</dt>
                    <dd class="mt-1 text-gray-900 dark:text-white">
                        @if($return->refund_method)
                        {{ ucfirst($return->refund_method) }}@if($return->refund_reference) — <span class="font-mono">{{ $return->refund_reference }}</span>@endif
                        @else
                        {{ __('—') }}
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Cash ledger') }}</dt>
                    <dd class="mt-1 text-gray-900 dark:text-white">
                        @if($cashTransaction)
                        {{ __('refund_disbursement') }} #{{ $cashTransaction->id }} — {{ number_format((float) $cashTransaction->amount, 2) }} ({{ __('balance after') }}: {{ number_format((float) $cashTransaction->balance_after, 2) }})
                        @else
                        {{ __('—') }}
                        @endif
                    </dd>
                </div>
            </dl>
            @if($return->isRejected())
            <div class="mt-4 rounded-md bg-red-50 dark:bg-red-900 p-3">
                <p class="text-sm text-red-800 dark:text-red-200"><strong>{{ __('Rejected') }}</strong>@if($rejectionReason) — {{ $rejectionReason }} @endif</p>
            </div>
            @endif
        </div>
    </div>

    {{-- Items --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
        <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Returned Items') }}</h3>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Product') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Size') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Barcode') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Disposition') }}</th>
                        <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Refund') }}</th>
                    </tr>
                </thead>
                <tbody class="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach($return->items as $item)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700">
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">{{ $item->saleInvoiceItem?->product?->name ?? __('(unknown product)') }}</td>
                        <td class="px-6 py-4 text-sm text-gray-500 dark:text-gray-400">{{ $item->saleInvoiceItem?->productSize?->size_label ?? __('—') }}</td>
                        <td class="px-6 py-4 text-sm font-mono text-gray-900 dark:text-white">{{ $item->garment?->barcode }}</td>
                        <td class="px-6 py-4 text-sm">
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium
                                @switch($item->disposition)
                                    @case('restock') bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200 @break
                                    @case('damaged') bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200 @break
                                    @default bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200
                                @endswitch">
                                {{ ucfirst($item->disposition) }}
                            </span>
                        </td>
                        <td class="px-6 py-4 text-sm text-right text-gray-900 dark:text-white">{{ number_format((float) $item->refund_amount, 2) }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    {{-- Linked damage reports (defective composition) --}}
    @if($damageReports->isNotEmpty())
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
        <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Linked Damage Reports (defective items)') }}</h3>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Report') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Garment') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Status') }}</th>
                        <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">{{ __('Disposition') }}</th>
                    </tr>
                </thead>
                <tbody class="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach($damageReports as $report)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-700">
                        <td class="px-6 py-4 text-sm font-mono text-gray-900 dark:text-white">{{ $report->report_number }}</td>
                        <td class="px-6 py-4 text-sm font-mono text-gray-900 dark:text-white">{{ $report->garment?->barcode }}</td>
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">{{ ucfirst($report->status) }}</td>
                        <td class="px-6 py-4 text-sm text-gray-900 dark:text-white">{{ str_replace('_', ' ', $report->disposition) }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    @endif

    {{-- Exchange linkage --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
        <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-3">{{ __('Exchange') }}</h3>
        @if($return->replacementSaleInvoice)
        <p class="text-sm text-gray-900 dark:text-white">
            {{ __('Linked replacement sale') }}:
            <a href="{{ route('pos.print-receipt', $return->replacementSaleInvoice) }}" class="font-mono text-emerald-600 hover:text-emerald-900">{{ $return->replacementSaleInvoice->invoice_number }}</a>
            ({{ number_format((float) $return->replacementSaleInvoice->total_amount, 2) }})
        </p>
        <p class="mt-2 text-xs text-gray-400 dark:text-gray-500">{{ __('The exchange price difference is the natural net of the two documents — it is never stored on the return.') }}</p>
        @elseif($return->isCompleted())
        <p class="text-sm text-gray-600 dark:text-gray-400 mb-3">
            {{ __('No replacement sale linked. Sell the replacement garment at the POS, then link the new invoice here.') }}
        </p>
        @can('linkExchange', $return)
        <button type="button" wire:click="openExchange" class="inline-flex items-center px-4 py-2 border border-emerald-600 text-emerald-700 dark:text-emerald-300 text-sm font-medium rounded-md shadow-sm hover:bg-emerald-50 dark:hover:bg-emerald-900/30">
            {{ __('Link exchange sale') }}
        </button>
        @endcan
        @else
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('The exchange link is available after the return completes.') }}</p>
        @endif
    </div>

    {{-- Per-state actions --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6">
        <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-3">{{ __('Actions') }}</h3>

        @if($return->isPending())
        <div class="flex flex-wrap gap-3">
            @can('approveLimited', $return)
            <button type="button" wire:click="approve" wire:loading.attr="disabled"
                class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                @if($return->canBeApprovedBy(auth()->user()))
                <span>{{ __('Approve') }}</span>
                @else
                <span title="{{ __('Above the supervisor limit — requires Main Branch Admin approval') }}">{{ __('Approve (will escalate)') }}</span>
                @endif
            </button>
            @endcan
            @can('approveUnlimited', $return)
            <button type="button" wire:click="approve" wire:loading.attr="disabled"
                class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                {{ __('Approve') }}
            </button>
            @endcan
            @can('approveLimited', $return)
            <button type="button" wire:click="openReject"
                class="px-4 py-2 border border-red-600 text-red-700 dark:text-red-300 text-sm font-medium rounded-md shadow-sm hover:bg-red-50 dark:hover:bg-red-900/30">
                {{ __('Reject') }}
            </button>
            @endcan
        </div>
        @elseif($return->isApproved())
        <div class="flex flex-wrap gap-3">
            @can('completePhysical', $return)
            <button type="button" wire:click="openRefund"
                class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('Complete refund') }}
            </button>
            @endcan
        </div>
        @elseif($return->isCompleted())
        <div class="flex flex-wrap gap-3 items-center">
            <span class="text-sm text-gray-500 dark:text-gray-400">{{ __('Print receipt:') }}</span>
            <a href="{{ route('returns.receipt', ['return' => $return, 'format' => '58mm']) }}" target="_blank" rel="noopener"
               class="px-3 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 text-sm font-medium rounded-md shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('58mm') }}
            </a>
            <a href="{{ route('returns.receipt', ['return' => $return, 'format' => '80mm']) }}" target="_blank" rel="noopener"
               class="px-3 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 text-sm font-medium rounded-md shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('80mm') }}
            </a>
            <a href="{{ route('returns.receipt', ['return' => $return, 'format' => 'a4']) }}" target="_blank" rel="noopener"
               class="px-3 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 text-sm font-medium rounded-md shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700">
                {{ __('A4') }}
            </a>
        </div>
        @elseif($return->isRejected())
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('This return was rejected. It touched nothing — no stock, no cash (the durable record above explains why).') }}</p>
        @endif
    </div>

    {{-- Reject modal --}}
    @if($showRejectModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-modal="true" role="dialog" aria-labelledby="reject-modal-title">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="absolute inset-0 bg-gray-900/50" wire:click="closeReject"></div>
            <div class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-lg w-full p-6">
                <h3 id="reject-modal-title" class="text-lg font-semibold text-gray-900 dark:text-white mb-2">{{ __('Reject return') }}</h3>
                <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">{{ __('The refusal is recorded durably (audited) and touches nothing — no stock, no cash. The reason is mandatory.') }}</p>

                @error('rejectReason') <p class="mb-2 text-sm text-red-600">{{ $message }}</p> @enderror

                <div class="mb-6">
                    <label class="sr-only" for="reject-reason">{{ __('Rejection reason') }}</label>
                    <textarea id="reject-reason" wire:model="rejectReason" rows="3" placeholder="{{ __('Why is this return refused?') }}"
                        class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white"></textarea>
                </div>

                <div class="flex justify-end gap-3">
                    <button type="button" wire:click="closeReject" class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                        {{ __('Back') }}
                    </button>
                    <button type="button" wire:click="reject" wire:loading.attr="disabled"
                        class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                        <span wire:loading.remove wire:target="reject">{{ __('Reject') }}</span>
                        <span wire:loading wire:target="reject">{{ __('Rejecting...') }}</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
    @endif

    {{-- Refund (complete) modal --}}
    @if($showRefundModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-modal="true" role="dialog" aria-labelledby="refund-modal-title">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="absolute inset-0 bg-gray-900/50" wire:click="closeRefund"></div>
            <div class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-lg w-full p-6">
                <h3 id="refund-modal-title" class="text-lg font-semibold text-gray-900 dark:text-white mb-2">{{ __('Complete refund') }}</h3>
                <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
                    {{ __('Refund') }}: <strong>{{ number_format((float) $return->total_refund_amount, 2) }}</strong>.
                    {{ __('The completion is one atomic transaction: garments restored, refund debited from the branch cash account, receipt printable afterwards.') }}
                </p>

                @foreach($refundErrors as $field => $messages)
                @foreach((array) $messages as $message)
                <p class="mb-2 text-sm text-red-600">{{ $message }}</p>
                @endforeach
                @endforeach

                <div class="mb-4">
                    <label for="refund-method" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Refund method') }}</label>
                    <select id="refund-method" wire:model.live="refundMethod" wire:change="updatedRefundMethod"
                        class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white">
                        @foreach($this->refundMethods() as $method)
                        <option value="{{ $method->name }}">{{ $method->display_name ?? ucfirst($method->name) }}</option>
                        @endforeach
                    </select>
                </div>

                @php $selectedMethod = $this->refundMethods()->firstWhere('name', $refundMethod); @endphp
                @if($selectedMethod?->requires_reference)
                <div class="mb-4">
                    <label for="refund-reference" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Reference number (required for this method)') }}</label>
                    <input id="refund-reference" type="text" wire:model="refundReference" placeholder="{{ __('The transaction id the rail returned') }}"
                        class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white" />
                </div>
                @endif

                <div class="flex justify-end gap-3 mt-6">
                    <button type="button" wire:click="closeRefund" class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                        {{ __('Back') }}
                    </button>
                    <button type="button" wire:click="complete" wire:loading.attr="disabled"
                        class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                        <span wire:loading.remove wire:target="complete">{{ __('Complete refund') }}</span>
                        <span wire:loading wire:target="complete">{{ __('Completing...') }}</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
    @endif

    {{-- Link exchange modal --}}
    @if($showExchangeModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-modal="true" role="dialog" aria-labelledby="exchange-modal-title">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="absolute inset-0 bg-gray-900/50" wire:click="closeExchange"></div>
            <div class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-lg w-full p-6">
                <h3 id="exchange-modal-title" class="text-lg font-semibold text-gray-900 dark:text-white mb-2">{{ __('Link exchange sale') }}</h3>
                <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
                    {{ __('Enter the invoice number of the replacement POS sale (completed, this branch, after the return). The exchange is two linked documents — the price difference is their natural net.') }}
                </p>

                @foreach($exchangeErrors as $field => $messages)
                @foreach((array) $messages as $message)
                <p class="mb-2 text-sm text-red-600">{{ $message }}</p>
                @endforeach
                @endforeach

                <div class="mb-6">
                    <label class="sr-only" for="exchange-invoice">{{ __('Replacement invoice number') }}</label>
                    <input id="exchange-invoice" type="text" wire:model="exchangeInvoiceNumber" wire:keydown.enter="linkExchange" placeholder="{{ __('e.g. INV-25-00456') }}"
                        class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-emerald-500 focus:border-emerald-500 dark:bg-gray-700 dark:text-white" />
                </div>

                <div class="flex justify-end gap-3">
                    <button type="button" wire:click="closeExchange" class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                        {{ __('Back') }}
                    </button>
                    <button type="button" wire:click="linkExchange" wire:loading.attr="disabled"
                        class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                        <span wire:loading.remove wire:target="linkExchange">{{ __('Link') }}</span>
                        <span wire:loading wire:target="linkExchange">{{ __('Linking...') }}</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
    @endif
</div>
