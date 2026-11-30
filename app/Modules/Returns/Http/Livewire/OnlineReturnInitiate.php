<?php

namespace App\Modules\Returns\Http\Livewire;

use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerService;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Returns\Models\ReturnItem;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Returns\Services\OnlineReturnService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * OnlineReturnInitiate — the WF-11 receive/initiate widget (Session 5.7,
 * docs/19 §Session 5.7 deliverable 1 — the 5.5 ReturnInitiate pattern
 * over the 5.6 core).
 *
 * THE LOOKUP (the settlement matching's lookup habits, adapted): exact
 * ORDER NUMBER → exact COURIER TRACKING REF → customer PHONE (normalized,
 * merged-duplicate-resolved — the ReturnService::findOriginalSale
 * convention). A phone matching several orders renders the candidate list
 * (most recent first); a tracking-ref collision renders one too. No date
 * pinning: ADR-018's transactional-search boundary — a single-order lookup
 * is any date for every permitted role; the today-pin belongs to the
 * aggregate list screens.
 *
 * THE RECEIVE STEP RECORDS THE PHYSICAL FACT BEFORE ANY REFUND DECISION
 * (WF-11 steps 1-2): the component renders the order's eligibility state
 * honestly (delivered → the 7-day window deadline; refund_pending → the
 * Phase 4 boundary the flow resolves; cancelled COD → the zero-refund
 * routing story), and the initiation call delegates EVERY rule to
 * OnlineReturnService::receiveOnlineReturn (5.6) — which handles all three
 * entry states, writes only the pending document (NO garment movement, NO
 * refund, NO cash) and rejects everything else with named messages.
 * Service errors are flattened verbatim into the widget (the 4.4/5.5
 * pattern — never paraphrased, never a bare 403).
 *
 * ITEM SELECTION with per-item defective marking (disposition
 * restock|damaged): defective items drive the WF-11 → WF-12 composition at
 * completion (the auto-created damage report AT the online channel). Lines
 * already linked to a return are displayed non-selectable (the duplicate
 * display — the service remains the authority).
 *
 * purchase_cost and supplier data are structurally absent — the Returns
 * module never reads them.
 */
class OnlineReturnInitiate extends Component
{
    public string $lookup = '';

    /** The found order (the widget operates one order at a time). */
    public ?OnlineOrder $order = null;

    /** @var array<int, array{id: int, order_number: string, status: string, status_label: string, total_amount: float, customer: ?string, created_at: string}> */
    public array $candidates = [];

    /** @var array<int, bool> online_order_item_id => selected for return */
    public array $selected = [];

    /** @var array<int, bool> online_order_item_id => defective marking */
    public array $defective = [];

    public string $reason = '';

    public string $lookupError = '';

    /** @var array<string, string> flattened service errors, keyed by field */
    public array $initiateErrors = [];

    public function mount(): void
    {
        $this->authorize('initiateOnline', SalesReturn::class);

        // The order view's entry point (?order=ORD-…): pre-load the order
        // through the same lookup path (an unpermitted order is simply not
        // found — the order table is channel-wide and every order belongs
        // to the one online channel).
        $preset = trim((string) request()->query('order', ''));

        if ($preset !== '') {
            $this->lookup = $preset;
            $this->findOrder();
        }
    }

    /** WF-11 step 1 — the order lookup. */
    public function findOrder(): void
    {
        $this->resetOrderState();
        $this->lookupError = '';

        $lookup = trim($this->lookup);

        if ($lookup === '') {
            $this->lookupError = __('Enter an order number, customer phone, or courier tracking reference.');

            return;
        }

        // ── 1. Exact order number ─────────────────────────────────────────
        $order = OnlineOrder::where('order_number', $lookup)->first();

        if ($order) {
            $this->loadOrder($order);

            return;
        }

        // ── 2. Exact courier tracking reference (the WF-16 matching habit) ─
        $trackingMatches = OnlineOrder::where('courier_tracking_number', $lookup)
            ->orderByDesc('id')
            ->limit(2)
            ->get();

        if ($trackingMatches->count() === 1) {
            $this->loadOrder($trackingMatches->first());

            return;
        }

        if ($trackingMatches->count() > 1) {
            $this->candidates = $trackingMatches->map(fn (OnlineOrder $candidate) => $this->candidateSummary($candidate))->values()->all();
            $this->lookupError = __(':count orders carry tracking ref :lookup — select the order.', [
                'count' => count($this->candidates),
                'lookup' => $lookup,
            ]);

            return;
        }

        // ── 3. Customer phone (normalized, merged-duplicate-resolved) ─────
        $normalized = app(CustomerService::class)->normalizePhone($lookup);

        $customer = Customer::where('phone', $normalized)->first();

        if ($customer && $customer->isMerged()) {
            $customer = Customer::find($customer->merged_into_id);
        }

        if ($customer) {
            $orders = OnlineOrder::where('customer_id', $customer->id)
                ->orderByDesc('id')
                ->limit(5)
                ->get();

            if ($orders->count() === 1) {
                $this->loadOrder($orders->first());

                return;
            }

            if ($orders->count() > 1) {
                $this->candidates = $orders->map(fn (OnlineOrder $candidate) => $this->candidateSummary($candidate))->values()->all();
                $this->lookupError = __(':count orders match phone :lookup — select the order.', [
                    'count' => count($this->candidates),
                    'lookup' => $lookup,
                ]);

                return;
            }
        }

        $this->lookupError = __('No order found for :lookup — nothing to receive.', ['lookup' => $lookup]);
    }

    /** Select one ambiguous candidate by order id. */
    public function chooseCandidate(int $orderId): void
    {
        $candidate = collect($this->candidates)->firstWhere('id', $orderId);

        if ($candidate === null) {
            return;
        }

        $order = OnlineOrder::find($candidate['id']);

        $this->resetOrderState();

        if (! $order) {
            $this->lookupError = __('No order found for :lookup — nothing to receive.', ['lookup' => $candidate['order_number']]);

            return;
        }

        $this->loadOrder($order);
    }

    protected function resetOrderState(): void
    {
        $this->order = null;
        $this->candidates = [];
        $this->selected = [];
        $this->defective = [];
        $this->reason = '';
        $this->initiateErrors = [];
    }

    /** @return array{id: int, order_number: string, status: string, status_label: string, total_amount: float, customer: ?string, created_at: string} */
    protected function candidateSummary(OnlineOrder $candidate): array
    {
        return [
            'id' => $candidate->id,
            'order_number' => $candidate->order_number,
            'status' => $candidate->status,
            'status_label' => $candidate->statusLabel(),
            'total_amount' => (float) $candidate->total_amount,
            'customer' => $candidate->customer?->display_name ?? $candidate->customer?->phone,
            'created_at' => $candidate->created_at?->format('Y-m-d H:i') ?? '',
        ];
    }

    protected function loadOrder(OnlineOrder $order): void
    {
        $order->load([
            'items.product:id,code,name',
            'items.productSize:id,size_label',
            'items.garment:id,barcode,current_status',
            'customer:id,phone,name',
        ]);

        $this->order = $order;
        $this->selected = [];
        $this->defective = [];
    }

    /** The order's WF-11 entry story (the receive step's context banner). */
    public function orderEligibility(): ?array
    {
        if (! $this->order) {
            return null;
        }

        $order = $this->order;

        if ($order->status === OnlineOrder::STATUS_DELIVERED) {
            $days = (int) config('nondon.return_policy.return_period_days', 7);
            $deadline = $order->delivered_at?->copy()->addDays($days);

            return [
                'kind' => $deadline !== null && now()->gt($deadline) ? 'blocked' : 'ok',
                'message' => $deadline !== null
                    ? __('Delivered order — the return window closes :deadline (:days days after delivery).', [
                        'deadline' => $deadline->format('Y-m-d H:i'),
                        'days' => $days,
                    ])
                    : __('Delivered order.'),
            ];
        }

        if ($order->status === OnlineOrder::STATUS_REFUND_PENDING) {
            return [
                'kind' => 'ok',
                'message' => __('Refund-pending order (cancel-after-dispatch) — this return resolves the Phase 4 boundary: the garments are received back, then the refund follows Path A or B.'),
            ];
        }

        if ($order->status === OnlineOrder::STATUS_CANCELLED && $order->payment_method === OnlineOrder::PAYMENT_METHOD_COD) {
            return [
                'kind' => 'zero-refund',
                'message' => __('Cancelled COD order — the money was never collected: the return routes the garments home with a ZERO refund (no cash rows, no payment transition).'),
            ];
        }

        return [
            'kind' => 'blocked',
            'message' => __('Order :number is :status — only a delivered, refund_pending, or cancelled (COD) order can be returned.', [
                'number' => $order->order_number,
                'status' => $order->statusLabel(),
            ]),
        ];
    }

    /** WF-11 steps 1-5 — receive + initiate the pending return document. */
    public function initiate(OnlineReturnService $service): void
    {
        $this->initiateErrors = [];

        if (! $this->order) {
            $this->initiateErrors = ['lookup' => __('Find the original order first.')];

            return;
        }

        $selectedIds = collect($this->selected)->filter()->keys()->map(fn ($id) => (int) $id)->values()->all();

        $dispositions = [];

        foreach ($selectedIds as $itemId) {
            $dispositions[$itemId] = ($this->defective[$itemId] ?? false) ? ReturnItem::DISPOSITION_DAMAGED : ReturnItem::DISPOSITION_RESTOCK;
        }

        try {
            $return = $service->receiveOnlineReturn(
                $this->order->fresh(),
                $selectedIds,
                $this->reason,
                auth()->user(),
                $dispositions,
            );
        } catch (AuthorizationException $e) {
            $this->initiateErrors = ['authorization' => $e->getMessage()];

            return;
        } catch (ValidationException $e) {
            // Service errors flattened verbatim (the 4.4/5.5 pattern — the
            // named window / status / duplicate failures render as-is).
            $this->initiateErrors = $e->errors();

            return;
        }

        session()->flash('success', __('Online return :number received (pending approval).', ['number' => $return->return_number]));

        $this->redirect(route('returns.online.show', ['returnId' => $return->id]), navigate: true);
    }

    public function render()
    {
        $this->authorize('initiateOnline', SalesReturn::class);

        // The order's return state per line: which items are already
        // returned (the duplicate-prevention display — a returned line is
        // not selectable; the service remains the authority).
        $returnedItemIds = $this->order
            ? ReturnItem::whereIn('online_order_item_id', $this->order->items->pluck('id'))->pluck('online_order_item_id')->all()
            : [];

        $returnableItemStatuses = $this->order
            ? $this->returnableItemStatuses($this->order)
            : [];

        return view('livewire.returns.online.initiate', [
            'returnedItemIds' => $returnedItemIds,
            'returnableItemStatuses' => $returnableItemStatuses,
        ])->layout('layouts.app');
    }

    /**
     * The item statuses returnable for this order's entry state (the
     * service's receive rule, mirrored for the display — the service
     * re-validates under the lock): delivered items for a delivered order;
     * courier_dispatched items for the cancel-after-dispatch states.
     *
     * @return array<int, string>
     */
    protected function returnableItemStatuses(OnlineOrder $order): array
    {
        if ($order->status === OnlineOrder::STATUS_DELIVERED) {
            return [OnlineOrderItem::STATUS_DELIVERED];
        }

        if ($order->status === OnlineOrder::STATUS_REFUND_PENDING
            || ($order->status === OnlineOrder::STATUS_CANCELLED && $order->payment_method === OnlineOrder::PAYMENT_METHOD_COD)) {
            return [OnlineOrderItem::STATUS_COURIER_DISPATCHED];
        }

        return [];
    }
}
