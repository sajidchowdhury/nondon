<div>
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between mb-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('Online Return') }} <span class="font-mono">{{ $return->return_number }}</span></h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                {{ __('WF-11') }} — {{ __('Created') }}: {{ $return->created_at?->format('Y-m-d H:i') }}
            </p>
        </div>
        <a href="{{ route('returns.online.index') }}" wire:navigate
           class="mt-4 sm:mt-0 inline-flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 text-sm font-medium rounded-md shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700">
            {{ __('Online Returns') }}
        </a>
    </div>

    @if($actionSuccess)
    <div class="mb-4 rounded-md bg-brand-50 dark:bg-brand-950/50 p-4">
        <p class="text-sm text-brand-800 dark:text-brand-300">{{ $actionSuccess }}</p>
    </div>
    @endif

    @if($actionError)
    <div class="mb-4 rounded-md bg-red-50 dark:bg-red-950/50 border-l-4 border-red-500/40 p-4">
        <p class="text-sm text-red-800 dark:text-red-200">{{ $actionError }}</p>
    </div>
    @endif

    @if(session('error'))
    <div class="mb-4 rounded-md bg-red-50 dark:bg-red-950/50 p-4">
        <p class="text-sm text-red-800 dark:text-red-300">{{ session('error') }}</p>
    </div>
    @endif

    {{-- Status header --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6 mb-6">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div class="flex flex-wrap items-center gap-3">
                @php
                    $refundVariant = match($return->refund_status) {
                        'pending'   => 'amber',
                        'approved'  => 'emerald',
                        'rejected'  => 'red',
                        'completed' => 'emerald',
                        default     => 'gray',
                    };
                @endphp
                <x-ui.badge :variant="$refundVariant">{{ ucfirst($return->refund_status) }}</x-ui.badge>
                @if($pathLabel)
                <x-ui.badge variant="gray" dot>{{ __('Path :path', ['path' => $pathLabel]) }}</x-ui.badge>
                @endif
                @if($refundHeld)
                <x-ui.badge variant="amber">{{ __('Refund held (COD)') }}</x-ui.badge>
                @endif
                @if($zeroRefund)
                <x-ui.badge variant="gray"
                    title="{{ __('Cancelled COD order — the money was never collected; the return routes the garments home with no refund.') }}">
                    {{ __('Zero refund (routing only)') }}
                </x-ui.badge>
                @endif
                @if($return->is_defective)
                <x-ui.badge variant="red">{{ __('Contains defective items') }}</x-ui.badge>
                @endif
            </div>
            <div class="text-right">
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Total refund') }}</p>
                <p class="text-2xl font-bold text-gray-900 dark:text-white">{{ number_format((float) $return->total_refund_amount, 2) }}</p>
            </div>
        </div>

        {{-- The refund-held explanation (plain language — the COD gate) --}}
        @if($refundHeld)
        <div class="mt-4 rounded-md bg-amber-50 dark:bg-amber-950/50 border-l-4 border-amber-500 p-4" role="status">
            <p class="text-sm font-medium text-amber-800 dark:text-amber-300">
                {{ __('Waiting for courier settlement — the money is with the courier.') }}
            </p>
            <p class="mt-1 text-sm text-amber-700 dark:text-amber-300">
                {{ __('This order is cash-on-delivery and its COD has not settled yet (WF-16). Refunding now would spend money that never landed. Complete the courier settlement first, then the refund — the return stays approved in the meantime. Path B routing (moving the garments) is not blocked by the hold.') }}
            </p>
        </div>
        @endif

        {{-- The advisory balance check (ADR-025: the service never refuses a debit for balance) --}}
        @if($balanceShortfall !== null)
        <div class="mt-4 rounded-md bg-amber-50 dark:bg-amber-900 border-l-4 border-amber-400 p-4" role="status">
            <p class="text-sm text-amber-800 dark:text-amber-200">
                {{ __('Advisory: the online-channel balance (:balance) is :shortfall short of the refund amount (:total) — a Path A refund would drive the account negative. Consider Path B (route the garments home first; the original branch refunds the customer and the channel is reimbursed). The system does not block Path A.', [
                    'balance' => number_format($onlineBalance, 2),
                    'shortfall' => number_format($balanceShortfall, 2),
                    'total' => number_format((float) $return->total_refund_amount, 2),
                ]) }}
            </p>
        </div>
        @endif
    </div>

    {{-- Detail grid --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
        <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-3">{{ __('Original Order & Customer') }}</h3>
            <dl class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Order') }}</dt>
                    <dd class="mt-1 font-mono text-gray-900 dark:text-white">
                        @if($order)
                        <a href="{{ route('online.orders.show', $order) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ $order->order_number }}</a>
                        @else
                        {{ __('—') }}
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Order state') }}</dt>
                    <dd class="mt-1 text-gray-900 dark:text-white">
                        @if($order)
                        {{ $order->statusLabel() }} · {{ $order->paymentStatusLabel() }}
                        @else
                        {{ __('—') }}
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Processing branch') }}</dt>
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
                <div class="sm:col-span-2">
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Return reason') }}</dt>
                    <dd class="mt-1 text-gray-900 dark:text-white">{{ $return->return_reason ?? __('—') }}</dd>
                </div>
            </dl>
        </div>

        <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-3">{{ __('Approval Trail') }}</h3>
            <dl class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Received by') }}</dt>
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
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Approval limit') }}</dt>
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
            </dl>
        </div>
    </div>

    {{-- Items --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
        <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Returned Items') }}</h3>
        </div>
        <div class="scrollbar-thin overflow-x-auto">
            <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Product') }}" />
                        <x-ui.table.th label="{{ __('Size') }}" />
                        <x-ui.table.th label="{{ __('Barcode') }}" />
                        <x-ui.table.th label="{{ __('Source branch') }}" />
                        <x-ui.table.th label="{{ __('Disposition') }}" />
                        <x-ui.table.th label="{{ __('Order item') }}" />
                        <x-ui.table.th label="{{ __('Refund') }}" numeric />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach($return->items as $item)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60" wire:key="ritem-{{ $item->id }}">
                        <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $item->onlineOrderItem?->product?->name ?? __('(unknown product)') }}</x-ui.table.td>
                        <x-ui.table.td>{{ $item->onlineOrderItem?->productSize?->size_label ?? __('—') }}</x-ui.table.td>
                        <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $item->garment?->barcode }}</x-ui.table.td>
                        <x-ui.table.td>{{ $item->onlineOrderItem?->sourceBranch?->code ?? __('—') }}</x-ui.table.td>
                        <x-ui.table.td>
                            @php
                                $dispositionVariant = match($item->disposition) {
                                    'restock' => 'emerald',
                                    'damaged' => 'red',
                                    default   => 'gray',
                                };
                            @endphp
                            <x-ui.badge :variant="$dispositionVariant">{{ ucfirst($item->disposition) }}</x-ui.badge>
                        </x-ui.table.td>
                        <x-ui.table.td>{{ str_replace('_', ' ', $item->onlineOrderItem?->status ?? '—') }}</x-ui.table.td>
                        <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $item->refund_amount, 2) }}</x-ui.table.td>
                    </tr>
                    @endforeach
                </tbody>
            </x-ui.table.table>
        </div>
    </div>

    {{-- Garment routing (the route-back transfers) --}}
    @if($routeBackTransfers->isNotEmpty())
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
        <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Garment routing (route-back transfers — the standard engine, unchanged)') }}</h3>
        </div>
        <div class="scrollbar-thin overflow-x-auto">
            <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Transfer') }}" />
                        <x-ui.table.th label="{{ __('To branch') }}" />
                        <x-ui.table.th label="{{ __('Status') }}" />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach($routeBackTransfers as $transfer)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60" wire:key="transfer-{{ $transfer->id }}">
                        <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">
                            <a href="{{ route('transfers.show', $transfer) }}" wire:navigate class="text-brand-600 hover:text-brand-700 dark:text-brand-400">{{ $transfer->request_number }}</a>
                        </x-ui.table.td>
                        <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $transfer->toBranch?->code ?? '#' }}</x-ui.table.td>
                        <x-ui.table.td class="text-gray-900! dark:text-white!">{{ ucfirst(str_replace('_', ' ', $transfer->status)) }}</x-ui.table.td>
                    </tr>
                    @endforeach
                </tbody>
            </x-ui.table.table>
        </div>
    </div>
    @endif

    {{-- Linked damage reports (defective composition) --}}
    @if($damageReports->isNotEmpty())
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
        <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Linked Damage Reports (defective items — WF-12 custody)') }}</h3>
        </div>
        <div class="scrollbar-thin overflow-x-auto">
            <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Report') }}" />
                        <x-ui.table.th label="{{ __('Garment') }}" />
                        <x-ui.table.th label="{{ __('Status') }}" />
                        <x-ui.table.th label="{{ __('Disposition') }}" />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach($damageReports as $report)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60" wire:key="report-{{ $report->id }}">
                        <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $report->report_number }}</x-ui.table.td>
                        <x-ui.table.td class="font-mono text-gray-900! dark:text-white!">{{ $report->garment?->barcode }}</x-ui.table.td>
                        <x-ui.table.td class="text-gray-900! dark:text-white!">{{ ucfirst($report->status) }}</x-ui.table.td>
                        <x-ui.table.td class="text-gray-900! dark:text-white!">{{ str_replace('_', ' ', $report->disposition) }}</x-ui.table.td>
                    </tr>
                    @endforeach
                </tbody>
            </x-ui.table.table>
        </div>
    </div>
    @endif

    {{-- Cash ledger rows (the two-legged entry for Path B) --}}
    @if($cashRows->isNotEmpty())
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-6">
        <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Cash ledger rows (the refund footprint)') }}</h3>
        </div>
        <div class="scrollbar-thin overflow-x-auto">
            <x-ui.table.table>
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <x-ui.table.th label="{{ __('Ledger type') }}" />
                        <x-ui.table.th label="{{ __('Account') }}" />
                        <x-ui.table.th label="{{ __('Amount') }}" numeric />
                        <x-ui.table.th label="{{ __('Balance after') }}" numeric />
                        <x-ui.table.th label="{{ __('Notes') }}" />
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach($cashRows as $row)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/60" wire:key="cash-{{ $row->id }}">
                        <x-ui.table.td class="text-gray-900! dark:text-white!">{{ $row->transaction_type }}</x-ui.table.td>
                        <x-ui.table.td class="text-gray-900! dark:text-white!">
                            {{ $row->account?->account_type === \App\Modules\Courier\Models\CashAccount::TYPE_ONLINE_CHANNEL ? __('Online channel') : __('Branch #'.$row->account?->branch_id) }}
                        </x-ui.table.td>
                        <x-ui.table.td numeric class="{{ (float) $row->amount < 0 ? 'text-red-600! dark:text-red-400!' : 'text-brand-700! dark:text-brand-400!' }}">{{ number_format((float) $row->amount, 2) }}</x-ui.table.td>
                        <x-ui.table.td numeric class="text-gray-900! dark:text-white!">{{ number_format((float) $row->balance_after, 2) }}</x-ui.table.td>
                        <x-ui.table.td>{{ $row->notes }}</x-ui.table.td>
                    </tr>
                    @endforeach
                </tbody>
            </x-ui.table.table>
        </div>
    </div>
    @endif

    {{-- Per-state actions --}}
    <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6">
        <h3 class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-3">{{ __('Actions') }}</h3>

        @if($return->isPending())
        <div class="flex flex-wrap gap-3">
            @if($canApprove)
            <button type="button" wire:click="approve" wire:loading.attr="disabled"
                class="px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                @if((float) $return->total_refund_amount > $approvalLimit && !auth()->user()?->can('return.approve.unlimited'))
                <span title="{{ __('Above the supervisor limit — requires Main Branch Admin approval') }}">{{ __('Approve (will escalate)') }}</span>
                @else
                <span>{{ __('Approve') }}</span>
                @endif
            </button>
            @endif
            @if(! $canApprove)
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Waiting for approval (online supervisor or admin).') }}</p>
            @endif
        </div>
        @elseif($return->isApproved() && ! $routed)
        <div class="space-y-4">
            <p class="text-sm text-gray-600 dark:text-gray-400">
                {{ __('Choose the completion path: Path A refunds NOW from the online-channel account and routes the garments home; Path B routes the garments home FIRST and the original branch refunds the customer afterwards (the channel is reimbursed).') }}
            </p>
            @if($canCompletePathA)
            <button type="button" wire:click="openRefund"
                class="px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm">
                {{ __('Path A — refund now') }}
            </button>
            @endif
            @if($canRoutePathB)
            <button type="button" wire:click="openRoute"
                class="px-4 py-2 border border-brand-600 text-brand-700 dark:text-brand-300 text-sm font-medium rounded-md shadow-sm hover:bg-brand-50 dark:hover:bg-brand-950/50">
                {{ __('Path B — route garments first') }}
            </button>
            @endif
            @if(! $canCompletePathA && ! $canRoutePathB)
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Waiting for the authorized online processor.') }}</p>
            @endif
        </div>
        @elseif($return->isApproved() && $routed)
        <div class="space-y-4">
            <div class="rounded-md bg-brand-50 dark:bg-brand-950/50 border-l-4 border-brand-500 p-3" role="status">
                <p class="text-sm text-brand-800 dark:text-brand-300">
                    {{ __('Path B in progress — the garments are routed to the original branch(es). The refund completes at the branch AFTER the transfer receive (the arrival gate); the online channel is reimbursed in the same transaction.') }}
                </p>
            </div>
            @if($refundHeld)
            <div class="rounded-md bg-amber-50 dark:bg-amber-950/50 border-l-4 border-amber-500 p-3" role="status">
                <p class="text-sm text-amber-800 dark:text-amber-300">
                    {{ __('Waiting for courier settlement — the money is with the courier. The branch refund stays held until the COD settlement lands, even after the garments arrive.') }}
                </p>
            </div>
            @endif
            @if($canProcessBranchRefund)
            <button type="button" wire:click="openBranchRefund" @if($refundHeld) disabled title="{{ __('Waiting for courier settlement — the money is with the courier until WF-16 lands.') }}" @endif wire:loading.attr="disabled"
                class="px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50 disabled:cursor-not-allowed">
                {{ __('Process the branch refund (Path B completion)') }}
            </button>
            @else
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('The branch refund is processed by the original branch supervisor or admin.') }}</p>
            @endif
        </div>
        @elseif($return->isCompleted())
        <p class="text-sm text-gray-500 dark:text-gray-400">
            {{ __('Return completed — the refund rows above are the durable ledger facts (Path :path).', ['path' => $pathLabel ?? 'A/B']) }}
        </p>
        @elseif($return->isRejected())
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('This return was rejected. It touched nothing — no stock, no cash.') }}</p>
        @endif
    </div>

    {{-- Path A refund modal --}}
    @if($showRefundModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-modal="true" role="dialog" aria-labelledby="refund-modal-title">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="absolute inset-0 bg-gray-900/50" wire:click="closeRefund"></div>
            <div class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-lg w-full p-6">
                <h3 id="refund-modal-title" class="text-lg font-semibold text-gray-900 dark:text-white mb-2">{{ __('Path A — refund now') }}</h3>
                <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
                    {{ __('Refund') }}: <strong>{{ number_format((float) $return->total_refund_amount, 2) }}</strong>.
                    {{ __('One atomic transaction: garments restored at the online channel, the refund debited from the online-channel account, the payment status exits through the authority, and the route-back transfers are created through the standard engine.') }}
                </p>

                @php $onlineBal = $onlineBalance === null ? __('unknown') : number_format($onlineBalance, 2); @endphp
                <p class="text-xs text-gray-400 dark:text-gray-500 mb-4">{{ __('Online-channel balance before this refund: :balance (advisory — the system never refuses a debit for balance).', ['balance' => $onlineBal]) }}</p>

                @foreach($refundErrors as $field => $messages)
                @foreach((array) $messages as $message)
                <p class="mb-2 text-sm text-red-600">{{ $message }}</p>
                @endforeach
                @endforeach

                <div class="mb-4">
                    <label for="refund-method" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Refund method') }}</label>
                    <select id="refund-method" wire:model.live="refundMethod" wire:change="updatedRefundMethod"
                        class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-brand-500 focus:border-brand-500 dark:bg-gray-700 dark:text-white">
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
                        class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-brand-500 focus:border-brand-500 dark:bg-gray-700 dark:text-white" />
                </div>
                @endif

                <div class="flex justify-end gap-3 mt-6">
                    <button type="button" wire:click="closeRefund" class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                        {{ __('Back') }}
                    </button>
                    <button type="button" wire:click="completePathA" wire:loading.attr="disabled"
                        class="px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                        <span wire:loading.remove wire:target="completePathA">{{ __('Complete refund (Path A)') }}</span>
                        <span wire:loading wire:target="completePathA">{{ __('Completing...') }}</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
    @endif

    {{-- Path B routing confirmation --}}
    @if($showRouteModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-modal="true" role="dialog" aria-labelledby="route-modal-title">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="absolute inset-0 bg-gray-900/50" wire:click="closeRoute"></div>
            <div class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-lg w-full p-6">
                <h3 id="route-modal-title" class="text-lg font-semibold text-gray-900 dark:text-white mb-2">{{ __('Path B — route garments first') }}</h3>
                <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
                    {{ __('The garments are restored at the online channel and route-back transfer requests are created to their source branches through the standard engine. NO money moves — the return stays approved until the original branch refunds the customer (after the transfer receive).') }}
                </p>

                @if($refundHeld)
                <p class="text-sm text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900 rounded-md p-3 mb-4">
                    {{ __('Note: the COD refund is still held (waiting for the courier settlement) — routing the garments is not blocked by the hold.') }}
                </p>
                @endif

                @foreach($routeErrors as $message)
                <p class="mb-2 text-sm text-red-600">{{ $message }}</p>
                @endforeach

                <div class="flex justify-end gap-3 mt-6">
                    <button type="button" wire:click="closeRoute" class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                        {{ __('Back') }}
                    </button>
                    <button type="button" wire:click="routeBack" wire:loading.attr="disabled"
                        class="px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                        <span wire:loading.remove wire:target="routeBack">{{ __('Route garments (Path B)') }}</span>
                        <span wire:loading wire:target="routeBack">{{ __('Routing...') }}</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
    @endif

    {{-- Path B original-branch refund modal (the two-legged summary) --}}
    @if($showBranchRefundModal)
    <div class="fixed inset-0 z-50 overflow-y-auto" aria-modal="true" role="dialog" aria-labelledby="branch-refund-modal-title">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="absolute inset-0 bg-gray-900/50" wire:click="closeBranchRefund"></div>
            <div class="relative bg-white dark:bg-gray-800 rounded-lg shadow-xl max-w-xl w-full p-6">
                <h3 id="branch-refund-modal-title" class="text-lg font-semibold text-gray-900 dark:text-white mb-2">{{ __('Path B completion — the branch refund') }}</h3>
                <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
                    {{ __('The branch refunds the customer and the online channel is reimbursed in the SAME transaction — the two-legged inter-account entry below shares the return reference.') }}
                </p>

                {{-- The two-legged ledger summary (before confirmation) --}}
                <div class="mb-4 rounded-md border border-gray-200 dark:border-gray-600 overflow-hidden">
                    <x-ui.table.table>
                        <thead class="bg-gray-50 dark:bg-gray-900">
                            <tr>
                                <x-ui.table.th label="{{ __('Leg') }}" />
                                <x-ui.table.th label="{{ __('Account') }}" />
                                <x-ui.table.th label="{{ __('Amount') }}" numeric />
                            </tr>
                        </thead>
                        <tbody class="bg-white dark:bg-gray-800 divide-y divide-border">
                            @foreach($portions as $branchId => $portion)
                            @if($portion > 0)
                            <tr>
                                <x-ui.table.td class="text-gray-900! dark:text-white!">{{ __('1 — refund (branch debit)') }}</x-ui.table.td>
                                <x-ui.table.td class="text-gray-900! dark:text-white!">{{ __('Branch #:id cash account', ['id' => $branchId]) }}</x-ui.table.td>
                                <x-ui.table.td numeric class="text-red-600! dark:text-red-400!">-{{ number_format($portion, 2) }}</x-ui.table.td>
                            </tr>
                            <tr>
                                <x-ui.table.td class="text-gray-900! dark:text-white!">{{ __('2 — reimbursement (online credit)') }}</x-ui.table.td>
                                <x-ui.table.td class="text-gray-900! dark:text-white!">{{ __('Online-channel account') }}</x-ui.table.td>
                                <x-ui.table.td numeric class="text-brand-700! dark:text-brand-400!">+{{ number_format($portion, 2) }}</x-ui.table.td>
                            </tr>
                            @endif
                            @endforeach
                            @if((float) $return->total_refund_amount === 0.0)
                            <tr>
                                <td colspan="3" class="px-4 py-2 text-sm text-gray-500 dark:text-gray-400">
                                    {{ __('Zero refund — the money was never collected (cancelled COD). The completion records only the item/order exits; no cash rows are written.') }}
                                </td>
                            </tr>
                            @endif
                        </tbody>
                    </x-ui.table.table>
                </div>

                @foreach($branchRefundErrors as $field => $messages)
                @foreach((array) $messages as $message)
                <p class="mb-2 text-sm text-red-600">{{ $message }}</p>
                @endforeach
                @endforeach

                <div class="mb-4">
                    <label for="branch-refund-method" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Refund method') }}</label>
                    <select id="branch-refund-method" wire:model.live="branchRefundMethod" wire:change="updatedBranchRefundMethod"
                        class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-brand-500 focus:border-brand-500 dark:bg-gray-700 dark:text-white">
                        @foreach($this->refundMethods() as $method)
                        <option value="{{ $method->name }}">{{ $method->display_name ?? ucfirst($method->name) }}</option>
                        @endforeach
                    </select>
                </div>

                @php $selectedBranchMethod = $this->refundMethods()->firstWhere('name', $branchRefundMethod); @endphp
                @if($selectedBranchMethod?->requires_reference)
                <div class="mb-4">
                    <label for="branch-refund-reference" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">{{ __('Reference number (required for this method)') }}</label>
                    <input id="branch-refund-reference" type="text" wire:model="branchRefundReference" placeholder="{{ __('The transaction id the rail returned') }}"
                        class="block w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm focus:ring-brand-500 focus:border-brand-500 dark:bg-gray-700 dark:text-white" />
                </div>
                @endif

                <div class="flex justify-end gap-3 mt-6">
                    <button type="button" wire:click="closeBranchRefund" class="px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-md text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">
                        {{ __('Back') }}
                    </button>
                    <button type="button" wire:click="processBranchRefund" wire:loading.attr="disabled"
                        class="px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white text-sm font-medium rounded-md shadow-sm disabled:opacity-50">
                        <span wire:loading.remove wire:target="processBranchRefund">{{ __('Complete the branch refund') }}</span>
                        <span wire:loading wire:target="processBranchRefund">{{ __('Completing...') }}</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
    @endif
</div>
