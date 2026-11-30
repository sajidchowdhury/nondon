<?php

namespace App\Modules\Online\Http\Livewire\Orders;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Courier\Models\CourierSettlement;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Services\StockQueryService;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Online\Services\OnlinePaymentService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Returns\Models\ReturnItem;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Transfers\Models\TransferRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * OnlineOrderView — order detail with the status timeline, per-item
 * transfer links and the role-gated lifecycle actions (Session 4.4).
 *
 * THIN OVER THE SERVICES: every action delegates to OnlineOrderService
 * (confirm / cancel / releaseReservation — 4.1-4.3). The component owns
 * ONLY the presentation: which buttons render (policy × state), the
 * reason modals (the services re-enforce reason-required), the confirm
 * modal's final source-branch editor and the display of per-item failure
 * messages verbatim (they name product/size — the 4.2 contract). No
 * business logic: state machines live in the services only.
 *
 * CONFIRM FLOW (deliverable 4): per item the editor lists branches with
 * LIVE available stock (StockQueryService, purchase-cost-safe), pre-filled
 * with the stored creation-time recommendation when it still holds stock,
 * else the lowest branch id with stock (the service's own deterministic
 * rule). On confirm the component resolves ONE explicit garment per item
 * at the selected branch (highest-id available, distinct across items —
 * the service's own in-branch auto-selection rule) and passes them as the
 * documented per-item garment pins (docs/17 §4.2) — what the user sees in
 * the editor is exactly what gets reserved, and availability is re-verified
 * under the row locks at confirm (the "conflicts will name the item"
 * notice). The online-channel branch is never offered as a source
 * (mirroring the service rule).
 *
 * RESERVATION-AGE VISIBILITY (ADR-008 mitigation, docs/18 §2): items with
 * a live reservation display "reserved for Xh" (hours since the backing
 * transfer request was created — the reservation's start).
 *
 * TRANSFER-SYNC SURFACE (Session 4.5): per-item transfer status badges and
 * the derived `missing_at_online` display state (item dispatched + its
 * transfer settled `discrepancy` + the garment did NOT arrive — derived,
 * never stored, docs/03's enum untouched), the "Ready for courier
 * dispatch" gate banner (rendered ONLY when the order is
 * `transfers_received` — the 4.5 gate), and the shortage discrepancy
 * banner with the two documented resolution paths (§3.6 decision 9:
 * cancel the order — 4.3 — or the supervisor requests a replacement
 * transfer manually through the Transfers module; no auto re-sourcing).
 * The cancel button's state list includes `transfers_dispatched` because
 * that is where a shortage order settles — the service remains the
 * authority: genuinely in-transit/received items are rejected there with
 * the named-item 4.3 messages (presentation guard, not business logic).
 *
 * COURIER DISPATCH SURFACE (Session 4.6, docs/17 §4.6 deliverable 5):
 * the dispatch modal (courier name + tracking number — free-text ADR-011,
 * validated in the SERVICE, never here), visible exactly at
 * `transfers_received` (the 4.5 gate); the Mark-delivered action and the
 * Cancel-dispatched action (reason modal, Phase 5 boundary — the service
 * decides refund_pending vs cancelled by payment method) at
 * `courier_dispatched`; the Print-slip links (80mm + A4, new tab — the
 * Phase 3 print transport) from `courier_dispatched` onward. The service
 * is the authority: raced dispatch failures name the item verbatim
 * inside the dispatch modal (the 4.2 named-item contract).
 *
 * PAYMENT CARD (Session 4.7, docs/17 §4.7 deliverable 2): the payment
 * status badge + method badge (4.4) is joined by the payment card —
 * advance orders show the recorded evidence (method / reference /
 * received-at) once `advance_received`, and the single-shot
 * "Record advance payment" modal (method dropdown bKash/Nagad/bank +
 * reference) exactly when `unpaid`; COD orders show the "settles via the
 * courier settlement" hint (4.8 wires settlement visibility). The record
 * action delegates to OnlinePaymentService::recordAdvance — the state
 * machine, row lock and DB backstops live THERE (the replay/Double-submit
 * safety contract); validation errors render verbatim in the modal.
 */
class OnlineOrderView extends Component
{
    public OnlineOrder $order;

    // -- Confirm modal --
    public bool $showConfirmModal = false;

    /** @var array<int, string> item_id => selected source branch id */
    public array $confirmSelections = [];

    /** @var array<int, array<int, int>> item_id => branch_id => available count */
    public array $confirmOptions = [];

    public array $confirmErrors = [];

    // -- Cancel modal --
    public bool $showCancelModal = false;

    public string $cancelReason = '';

    // -- Release modal --
    public bool $showReleaseModal = false;

    public ?int $releaseItemId = null;

    public string $releaseReason = '';

    // -- Dispatch modal (Session 4.6 — WF-9) --
    public bool $showDispatchModal = false;

    public string $courierName = '';

    public string $courierTrackingNumber = '';

    public array $dispatchErrors = [];

    // -- Cancel-after-dispatch modal (Session 4.6 — the Phase 5 boundary) --
    public bool $showCancelDispatchedModal = false;

    public string $cancelDispatchedReason = '';

    // -- Payment modal (Session 4.7 — the single-shot advance recording) --
    public bool $showPaymentModal = false;

    public string $advancePaymentMethod = 'bkash';

    public string $advancePaymentReference = '';

    public array $paymentErrors = [];

    public string $actionError = '';

    public string $actionSuccess = '';

    public function mount(OnlineOrder $order): void
    {
        $this->authorize('view', $order);
        $this->loadOrder($order);
    }

    /*
    |--------------------------------------------------------------------------
    | Confirm flow (final per-item source-branch editor)
    |--------------------------------------------------------------------------
    */

    /** Open the confirm modal and compute the live per-item branch options. */
    public function openConfirm(): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';
        $this->confirmErrors = [];
        $this->confirmSelections = [];
        $this->confirmOptions = [];

        $this->order = $this->order->fresh(['items.product', 'items.productSize', 'items.sourceBranch']);

        if (! $this->order->isPendingConfirmation()) {
            $this->actionError = __('Only pending_confirmation orders can be confirmed.');

            return;
        }

        $stockService = app(StockQueryService::class);

        foreach ($this->order->items->sortBy('id')->values() as $item) {
            $availability = $this->availabilityForItem($stockService, $item);

            $options = collect($availability)->filter(fn (int $count) => $count > 0);

            // Pre-fill: the stored recommendation when it still holds stock,
            // else the lowest branch id with stock (the service's rule).
            $stored = (int) $item->source_branch_id;

            $prefill = $options->has($stored)
                ? (string) $stored
                : (string) ($options->keys()->first() ?? $stored);

            $this->confirmOptions[$item->id] = $availability;
            $this->confirmSelections[$item->id] = $prefill;
        }

        $this->showConfirmModal = true;
    }

    public function closeConfirm(): void
    {
        $this->showConfirmModal = false;
        $this->confirmErrors = [];
    }

    public function confirmOrder(OnlineOrderService $service): void
    {
        $this->confirmErrors = [];
        $this->actionError = '';
        $this->actionSuccess = '';

        try {
            $overrides = $this->resolveConfirmOverrides();

            /** @var User $user */
            $user = auth()->user();
            $this->order = $service->confirmOrder($this->order, $user, $overrides);
            $this->loadOrder($this->order->fresh());

            $this->showConfirmModal = false;
            $this->actionSuccess = __('Order confirmed — reservations created through transfer requests.');
        } catch (ValidationException $e) {
            // Per-item service messages name product/size exactly — displayed
            // verbatim inside the modal (the 4.2 contract).
            $this->confirmErrors = collect($e->errors())->flatten()->filter()->values()->all();
        } catch (AuthorizationException $e) {
            $this->confirmErrors = [$e->getMessage()];
        }
    }

    /**
     * Resolve ONE explicit garment per item at the selected branch — the
     * highest-id available garment, distinct across items (the service's
     * in-branch auto-selection rule), passed as the documented per-item
     * garment pins (docs/17 §4.2). The authoritative availability verdict
     * still happens under the row locks in confirmOrder().
     *
     * @return array<int, int> item_id => garment_id
     *
     * @throws ValidationException naming the item when the selection cannot be served
     */
    protected function resolveConfirmOverrides(): array
    {
        $onlineBranchId = (int) (Branch::query()->onlineChannel()->orderBy('id')->value('id') ?? 0);
        $claimed = [];
        $overrides = [];
        $errors = [];

        $items = $this->order->fresh(['items.product', 'items.productSize'])->items->sortBy('id')->values();

        foreach ($items->values() as $index => $item) {
            $label = $this->itemLabel($item);
            $branchId = (int) ($this->confirmSelections[$item->id] ?? 0);

            if ($branchId <= 0) {
                $errors[] = __('Item :index (:product): select a source branch before confirming.', [
                    'index' => $index + 1,
                    'product' => $label,
                ]);

                continue;
            }

            if ($branchId === $onlineBranchId) {
                $errors[] = __('Item :index (:product): the online channel branch cannot be a source branch.', [
                    'index' => $index + 1,
                    'product' => $label,
                ]);

                continue;
            }

            $garment = Garment::query()
                ->where('product_id', $item->product_id)
                ->when($item->product_size_id !== null, fn ($query) => $query->where('product_size_id', $item->product_size_id))
                ->where('current_status', Garment::STATUS_AVAILABLE)
                ->where('current_branch_id', $branchId)
                ->whereNotIn('id', $claimed)
                ->orderByDesc('id')
                ->first();

            if (! $garment) {
                $branch = Branch::find($branchId);

                $errors[] = __('Item :index (:product): no available garment at :branch right now.', [
                    'index' => $index + 1,
                    'product' => $label,
                    'branch' => $branch?->code ?? ('#'.$branchId),
                ]);

                continue;
            }

            $claimed[] = (int) $garment->id;
            $overrides[$item->id] = (int) $garment->id;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(['items' => $errors]);
        }

        return $overrides;
    }

    /*
    |--------------------------------------------------------------------------
    | Cancel (before dispatch)
    |--------------------------------------------------------------------------
    */

    public function openCancel(): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';
        $this->cancelReason = '';
        $this->showCancelModal = true;
    }

    public function closeCancel(): void
    {
        $this->showCancelModal = false;
    }

    public function cancelOrder(OnlineOrderService $service): void
    {
        $this->actionError = '';

        if (trim($this->cancelReason) === '') {
            $this->addError('cancelReason', __('A cancellation reason is mandatory.'));

            return;
        }

        try {
            /** @var User $user */
            $user = auth()->user();
            $this->order = $service->cancelOrder($this->order, $user, $this->cancelReason);
            $this->loadOrder($this->order->fresh());

            $this->showCancelModal = false;
            $this->actionSuccess = __('Order cancelled — any live reservations were released.');
            $this->cancelReason = '';
        } catch (ValidationException $e) {
            // Blocked-state messages explain WHY (the 4.3 named-item contract).
            $this->actionError = collect($e->errors())->flatten()->filter()->implode(' ');
        } catch (AuthorizationException $e) {
            $this->actionError = $e->getMessage();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Manual reservation release (supervisor / admin only — ADR-008)
    |--------------------------------------------------------------------------
    */

    public function openRelease(int $itemId): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';
        $this->releaseItemId = $itemId;
        $this->releaseReason = '';
        $this->showReleaseModal = true;
    }

    public function closeRelease(): void
    {
        $this->showReleaseModal = false;
        $this->releaseItemId = null;
    }

    public function releaseReservation(OnlineOrderService $service): void
    {
        $this->actionError = '';

        if (trim($this->releaseReason) === '') {
            $this->addError('releaseReason', __('A release reason is mandatory.'));

            return;
        }

        $item = OnlineOrderItem::find($this->releaseItemId);

        if (! $item || (int) $item->online_order_id !== (int) $this->order->id) {
            $this->actionError = __('The selected item does not belong to this order.');

            return;
        }

        try {
            /** @var User $user */
            $user = auth()->user();
            $service->releaseReservation($item, $user, $this->releaseReason);

            $this->loadOrder($this->order->fresh());
            $this->showReleaseModal = false;
            $this->actionSuccess = __('Reservation released — the garment is available again.');
            $this->releaseReason = '';
            $this->releaseItemId = null;
        } catch (ValidationException $e) {
            $this->actionError = collect($e->errors())->flatten()->filter()->implode(' ');
        } catch (AuthorizationException $e) {
            $this->actionError = $e->getMessage();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Courier dispatch + delivery + cancel-after-dispatch (Session 4.6)
    |--------------------------------------------------------------------------
    |
    | THIN over the service (the 4.4 convention): every action delegates
    | to OnlineOrderService; the component owns only the modals and the
    | verbatim display of the service's named-item / payment-matrix
    | failures. Validation lives in the service (ADR-011 free-text rules).
    */

    public function openDispatch(): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';
        $this->dispatchErrors = [];
        $this->courierName = '';
        $this->courierTrackingNumber = '';

        $this->order = $this->order->fresh();

        if ($this->order->status !== OnlineOrder::STATUS_TRANSFERS_RECEIVED) {
            $this->actionError = __('Only orders with every item received at the online channel (transfers_received) can be dispatched.');

            return;
        }

        $this->showDispatchModal = true;
    }

    public function closeDispatch(): void
    {
        $this->showDispatchModal = false;
        $this->dispatchErrors = [];
    }

    public function dispatchOrder(OnlineOrderService $service): void
    {
        $this->dispatchErrors = [];
        $this->actionError = '';
        $this->actionSuccess = '';

        try {
            /** @var User $user */
            $user = auth()->user();
            $this->order = $service->dispatchToCourier($this->order, $user, $this->courierName, $this->courierTrackingNumber);
            $this->loadOrder($this->order->fresh());

            $this->showDispatchModal = false;
            $this->actionSuccess = __('Order dispatched to the courier — garments marked sold through the sanctioned sale path.');
            $this->courierName = '';
            $this->courierTrackingNumber = '';
        } catch (ValidationException $e) {
            // Service messages name the raced item / payment rule exactly —
            // displayed verbatim inside the modal (the 4.2 contract).
            $this->dispatchErrors = collect($e->errors())->flatten()->filter()->values()->all();
        } catch (AuthorizationException $e) {
            $this->dispatchErrors = [$e->getMessage()];
        }
    }

    public function markDelivered(OnlineOrderService $service): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';

        try {
            /** @var User $user */
            $user = auth()->user();
            $this->order = $service->markDelivered($this->order, $user);
            $this->loadOrder($this->order->fresh());

            $this->actionSuccess = __('Order marked delivered — COD settlement remains with the courier settlement flow.');
        } catch (ValidationException $e) {
            $this->actionError = collect($e->errors())->flatten()->filter()->implode(' ');
        } catch (AuthorizationException $e) {
            $this->actionError = $e->getMessage();
        }
    }

    public function openCancelDispatched(): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';
        $this->cancelDispatchedReason = '';

        $this->order = $this->order->fresh();

        if ($this->order->status !== OnlineOrder::STATUS_COURIER_DISPATCHED) {
            $this->actionError = __('Only courier_dispatched orders can be cancelled after dispatch.');

            return;
        }

        $this->showCancelDispatchedModal = true;
    }

    public function closeCancelDispatched(): void
    {
        $this->showCancelDispatchedModal = false;
    }

    public function cancelDispatchedOrder(OnlineOrderService $service): void
    {
        $this->actionError = '';

        if (trim($this->cancelDispatchedReason) === '') {
            $this->addError('cancelDispatchedReason', __('A cancellation reason is mandatory.'));

            return;
        }

        try {
            /** @var User $user */
            $user = auth()->user();
            $this->order = $service->cancelDispatchedOrder($this->order, $user, $this->cancelDispatchedReason);
            $this->loadOrder($this->order->fresh());

            $this->showCancelDispatchedModal = false;
            // Session 5.7: the Phase 4 placeholders name the NOW-REAL flow
            // (the WF-11 online-return surfaces — anchors #14).
            $this->actionSuccess = $this->order->status === OnlineOrder::STATUS_REFUND_PENDING
                ? __('Dispatched order cancelled — resolve the refund through the online-return flow (Returns → Online); the order sits at refund_pending until then.')
                : __('Dispatched order cancelled — route the garments home through the online-return flow (Returns → Online); a cancelled COD order returns with a zero refund.');
            $this->cancelDispatchedReason = '';
        } catch (ValidationException $e) {
            $this->actionError = collect($e->errors())->flatten()->filter()->implode(' ');
        } catch (AuthorizationException $e) {
            $this->actionError = $e->getMessage();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Payment flow (Session 4.7 — docs/17 §4.7 deliverable 2)
    |--------------------------------------------------------------------------
    */

    /** Open the record-payment modal (advance orders, unpaid only). */
    public function openRecordPayment(): void
    {
        $this->actionError = '';
        $this->actionSuccess = '';
        $this->paymentErrors = [];
        $this->advancePaymentMethod = 'bkash';
        $this->advancePaymentReference = '';

        $this->order = $this->order->fresh();

        if ($this->order->payment_method !== OnlineOrder::PAYMENT_METHOD_ADVANCE
            || $this->order->payment_status !== OnlineOrder::PAYMENT_STATUS_UNPAID) {
            $this->actionError = __('Only unpaid advance orders can have an advance payment recorded.');

            return;
        }

        $this->showPaymentModal = true;
    }

    public function closeRecordPayment(): void
    {
        $this->showPaymentModal = false;
        $this->paymentErrors = [];
    }

    public function recordAdvancePayment(OnlinePaymentService $service): void
    {
        $this->paymentErrors = [];
        $this->actionError = '';
        $this->actionSuccess = '';

        try {
            /** @var User $user */
            $user = auth()->user();
            $this->order = $service->recordAdvance($this->order, $user, $this->advancePaymentMethod, $this->advancePaymentReference);
            $this->loadOrder($this->order->fresh());

            $this->showPaymentModal = false;
            $this->actionSuccess = __('Advance payment recorded — the order can dispatch to the courier once every item is received.');
            $this->advancePaymentMethod = 'bkash';
            $this->advancePaymentReference = '';
        } catch (ValidationException $e) {
            // Service messages name the replay / rule / status exactly —
            // displayed verbatim inside the modal (the 4.2 contract).
            $this->paymentErrors = collect($e->errors())->flatten()->filter()->values()->all();
        } catch (AuthorizationException $e) {
            $this->paymentErrors = [$e->getMessage()];
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Render + display helpers
    |--------------------------------------------------------------------------
    */

    public function render()
    {
        $this->authorize('view', $this->order);

        // Session 4.6 (docs/17 §4.6 deliverable 5): the WF-9 lifecycle
        // actions render per the state machine — dispatch exactly at
        // `transfers_received` (the 4.5 gate), deliver / cancel-dispatched
        // exactly at `courier_dispatched`, the print-slip links from
        // `courier_dispatched` onward (the slip carries the courier
        // fields; reprint allowed — delivered + refund_pending keep their
        // slips for reference). The policy owns the dispatch token for all
        // three lifecycle actions (docs/17 §3.5 matrix row "Dispatch to
        // courier"); the SERVICE re-enforces every state rule under the
        // lock — these flags are the presentation guard only.
        $canManageDispatch = (bool) auth()->user()?->can('dispatch', $this->order);

        return view('livewire.online.orders.view', [
            'canConfirm' => auth()->user()?->can('confirm', $this->order) && $this->order->isPendingConfirmation(),
            // Session 4.5: transfers_dispatched joins the render list — the
            // shortage order settles there, and "cancel the order" is its
            // documented resolution path (§3.6 decision 9). The service
            // re-validates every state rule under the lock (in-transit /
            // received garments are named-item rejections there).
            'canCancel' => auth()->user()?->can('cancel', $this->order)
                && in_array($this->order->status, [
                    OnlineOrder::STATUS_PENDING_CONFIRMATION,
                    OnlineOrder::STATUS_TRANSFERS_PENDING,
                    OnlineOrder::STATUS_TRANSFERS_DISPATCHED,
                ], true),
            'canRelease' => auth()->user()?->can('releaseReservation', $this->order),
            'canDispatch' => $canManageDispatch && $this->order->status === OnlineOrder::STATUS_TRANSFERS_RECEIVED,
            'canDeliver' => $canManageDispatch && $this->order->status === OnlineOrder::STATUS_COURIER_DISPATCHED,
            'canCancelDispatched' => $canManageDispatch && $this->order->status === OnlineOrder::STATUS_COURIER_DISPATCHED,
            // Session 4.7 (docs/17 §4.7 deliverable 2): the single-shot
            // record-advance action renders for the policy's payment roles
            // (the §3.5 "Record advance payment" row) exactly when the
            // order is an UNPAID ADVANCE order — after recording, the card
            // shows the evidence. The SERVICE re-enforces every rule under
            // the lock (replay safety) — presentation guard only.
            'canRecordPayment' => (bool) auth()->user()?->can('recordPayment', $this->order)
                && $this->order->payment_method === OnlineOrder::PAYMENT_METHOD_ADVANCE
                && $this->order->payment_status === OnlineOrder::PAYMENT_STATUS_UNPAID,
            'advancePaymentMethods' => OnlinePaymentService::advancePaymentMethodLabels(),
            // The slip exists from dispatch onward — gated by the dispatch
            // timestamp (the courier fields it renders), matching the
            // controller; every post-dispatch state keeps its slip for
            // reference (reprint allowed).
            'canPrintSlip' => $canManageDispatch && $this->order->courier_dispatched_at !== null,
            // Session 4.8 (WF-16 — the 4.7 hint's promised wiring): once a
            // COD order is cod_settled, the payment card names the
            // settlement(s) that claimed it (the claiming statuses only —
            // a duplicate-status line never claims). Bounded: one order's
            // lines → its settlements, ids/numbers/dates only.
            'settlements' => $this->order->payment_status === OnlineOrder::PAYMENT_STATUS_COD_SETTLED
                ? CourierSettlement::query()
                    ->whereHas('lines', function ($q) {
                        $q->where('online_order_id', $this->order->id)
                            ->whereIn('match_status', [
                                CourierSettlement::MATCH_MATCHED,
                                CourierSettlement::MATCH_SHORT,
                                CourierSettlement::MATCH_EXCESS,
                            ]);
                    })
                    ->orderBy('id')
                    ->get(['id', 'settlement_number', 'settlement_date'])
                : collect(),
            'timeline' => $this->buildTimeline(),
            'branchCodes' => Branch::query()->orderBy('id')->pluck('code', 'id'),
            'missingItems' => $this->missingAtOnlineItems(),
            // Session 5.7 — the return story on the order (deliverable 1):
            // the linked returns with their refund states + derived path,
            // the refund-held explanation, and the initiation entry point
            // (the Phase 4 "final until the Phase 5 return path" placeholders
            // are replaced by the now-real WF-11 flow — anchors #14).
            'orderReturns' => $this->orderReturns(),
            'canInitiateReturn' => $this->canInitiateReturn(),
            'returnableItemStatuses' => $this->returnableItemStatuses(),
        ])->layout('layouts.app');
    }

    /*
    |--------------------------------------------------------------------------
    | Session 5.7 — the return story (WF-11 surfacing)
    |--------------------------------------------------------------------------
    */

    /**
     * The online returns linked to this order (the WF-11 story: return
     * numbers, refund states, the derived path per the durable audit
     * record, and the route-back transfer numbers). Bounded: one order's
     * returns → one audit query for the page (no N+1 — the 4.9 pattern).
     *
     * @return Collection<int, array{return: SalesReturn, path: ?string, refund_held: bool, transfers: Collection}>
     */
    protected function orderReturns(): Collection
    {
        $returns = SalesReturn::withoutBranchScope()
            ->with(['items.garment:id,barcode'])
            ->where('original_online_order_id', $this->order->id)
            ->orderByDesc('id')
            ->get();

        if ($returns->isEmpty()) {
            return collect();
        }

        $pathActions = AuditLog::query()
            ->where('reference_type', 'return')
            ->whereIn('reference_id', $returns->pluck('id'))
            ->whereIn('action', ['online_return.complete_path_a', 'online_return.complete_path_b', 'online_return.route_back'])
            ->get(['reference_id', 'action']);

        $returnNumbers = $returns->pluck('return_number');

        // The route-back transfers of these returns (bounded — the notes
        // convention the 5.6 flow writes, one query for the page).
        $transferQuery = TransferRequest::query()->with('toBranch:id,code,name');

        $returnNumbers->each(function (string $number) use ($transferQuery) {
            $transferQuery->orWhere('notes', 'like', '%'.$number.'%');
        });

        $transfersByNumber = [];

        foreach ($transferQuery->orderBy('id')->get() as $transfer) {
            foreach ($returnNumbers as $number) {
                if (str_contains((string) $transfer->notes, $number)) {
                    $transfersByNumber[$number][] = $transfer;
                }
            }
        }

        return $returns->map(function (SalesReturn $return) use ($pathActions, $transfersByNumber) {
            $actions = $pathActions->where('reference_id', $return->id)->pluck('action');

            $path = $actions->contains('online_return.complete_path_a') ? 'A'
                : ($actions->contains('online_return.complete_path_b') ? 'B'
                    : ($actions->contains('online_return.route_back') ? 'B — routed' : null));

            $refundHeld = $return->isApproved()
                && (float) $return->total_refund_amount > 0
                && $this->order->payment_method === OnlineOrder::PAYMENT_METHOD_COD
                && $this->order->payment_status !== OnlineOrder::PAYMENT_STATUS_COD_SETTLED;

            return [
                'return' => $return,
                'path' => $path,
                'refund_held' => $refundHeld,
                'transfers' => collect($transfersByNumber[$return->return_number] ?? []),
            ];
        })->values();
    }

    /**
     * The order is in a WF-11 entry state and at least one item is still
     * returnable (the presentation guard — the initiate widget and the
     * service re-validate every rule under the locks).
     */
    protected function canInitiateReturn(): bool
    {
        $entryState = $this->order->status === OnlineOrder::STATUS_DELIVERED
            || $this->order->status === OnlineOrder::STATUS_REFUND_PENDING
            || ($this->order->status === OnlineOrder::STATUS_CANCELLED && $this->order->payment_method === OnlineOrder::PAYMENT_METHOD_COD);

        if (! $entryState) {
            return false;
        }

        $returnable = $this->returnableItemStatuses();

        if ($returnable === []) {
            return false;
        }

        // Every returnable item already linked to a return → nothing to
        // initiate (the duplicate-prevention display).
        $linked = ReturnItem::whereIn('online_order_item_id', $this->order->items->pluck('id'))->pluck('online_order_item_id');

        return $this->order->items
            ->contains(fn (OnlineOrderItem $item) => in_array($item->status, $returnable, true) && ! $linked->contains($item->id))
            && (bool) auth()->user()?->can('initiateOnline', SalesReturn::class);
    }

    /**
     * The item statuses returnable for the order's entry state (the 5.6
     * receive rule, mirrored for the display).
     *
     * @return array<int, string>
     */
    protected function returnableItemStatuses(): array
    {
        if ($this->order->status === OnlineOrder::STATUS_DELIVERED) {
            return [OnlineOrderItem::STATUS_DELIVERED];
        }

        if ($this->order->status === OnlineOrder::STATUS_REFUND_PENDING
            || ($this->order->status === OnlineOrder::STATUS_CANCELLED && $this->order->payment_method === OnlineOrder::PAYMENT_METHOD_COD)) {
            return [OnlineOrderItem::STATUS_COURIER_DISPATCHED];
        }

        return [];
    }

    /** Live reservation per item (ADR-008 visibility): transfer_requested + released flag unset. */
    protected function buildTimeline(): Collection
    {
        $confirmAt = $this->order->items
            ->map(fn (OnlineOrderItem $item) => $item->transferRequest?->requested_at)
            ->filter()
            ->sort()
            ->first();

        $stages = collect([
            [
                'label' => __('Created (pending confirmation)'),
                'at' => $this->order->created_at,
                'done' => true,
                'current' => $this->order->isPendingConfirmation(),
            ],
            [
                'label' => __('Confirmed — transfer reservations created'),
                'at' => $confirmAt,
                'done' => $confirmAt !== null,
                'current' => $this->order->status === OnlineOrder::STATUS_TRANSFERS_PENDING,
            ],
            [
                'label' => __('Transfers dispatched (garments in transit)'),
                'at' => null,
                'done' => in_array($this->order->status, [OnlineOrder::STATUS_TRANSFERS_DISPATCHED, OnlineOrder::STATUS_TRANSFERS_RECEIVED], true),
                'current' => $this->order->status === OnlineOrder::STATUS_TRANSFERS_DISPATCHED,
            ],
            [
                'label' => __('Received at online channel'),
                'at' => null,
                'done' => $this->order->status === OnlineOrder::STATUS_TRANSFERS_RECEIVED,
                'current' => false,
            ],
            [
                'label' => __('Courier dispatched'),
                'at' => $this->order->courier_dispatched_at,
                'done' => $this->order->courier_dispatched_at !== null,
                'current' => $this->order->status === OnlineOrder::STATUS_COURIER_DISPATCHED,
            ],
            [
                'label' => __('Delivered'),
                'at' => $this->order->delivered_at,
                'done' => $this->order->delivered_at !== null,
                'current' => $this->order->isDelivered(),
            ],
        ]);

        if ($this->order->isCancelled()) {
            $stages->push([
                'label' => __('Cancelled').($this->order->cancellation_reason ? ': '.$this->order->cancellation_reason : ''),
                'at' => $this->order->updated_at,
                'done' => true,
                'current' => true,
            ]);
        }

        // Session 5.7 — the terminal returned stage (the WF-11 story on the
        // timeline; the Returns card below names the returns + paths).
        if ($this->order->status === OnlineOrder::STATUS_RETURNED) {
            $stages->push([
                'label' => __('Returned (WF-11 online return)'),
                'at' => null,
                'done' => true,
                'current' => true,
            ]);
        }

        return $stages;
    }

    /**
     * Live cross-branch availability for one item (branch_id => count),
     * ascending branch id, online-channel branch excluded (it can never
     * source a garment — the service rule). Purchase-cost-safe reads only.
     *
     * @return array<int, int>
     */
    protected function availabilityForItem(StockQueryService $stockService, OnlineOrderItem $item): array
    {
        $onlineBranchId = (int) (Branch::query()->onlineChannel()->orderBy('id')->value('id') ?? 0);

        $product = $item->product ?? Product::find($item->product_id);

        if (! $product) {
            return [];
        }

        $size = $item->product_size_id !== null
            ? ($item->productSize ?? ProductSize::find($item->product_size_id))
            : null;

        $stock = $stockService->getStockForProduct($product, $size);
        $availability = [];

        foreach ($stock->keys()->sort()->values() as $branchId) {
            if ((int) $branchId === $onlineBranchId) {
                continue;
            }

            $availability[(int) $branchId] = $stock->get($branchId)->count();
        }

        return $availability;
    }

    /** Hours since the item's live reservation was created (ADR-008 visibility). */
    public function reservationAgeHours(OnlineOrderItem $item): ?int
    {
        if ($item->status !== OnlineOrderItem::STATUS_TRANSFER_REQUESTED
            || $item->transfer_request_id === null
            || $item->reservation_released_at !== null) {
            return null;
        }

        $startedAt = $item->transferRequest?->requested_at;

        if ($startedAt === null) {
            return null;
        }

        return max(0, (int) floor($startedAt->diffInHours(now())));
    }

    /*
     *----------------------------------------------------------------------
     * Session 4.5 — transfer-sync display helpers (READ-only, derived)
     *----------------------------------------------------------------------
     */

    /**
     * The DERIVED `missing_at_online` display state (docs/17 §4.5
     * deliverable 1 — derived, NOT stored, docs/03's item enum untouched):
     * the item sits at `transfer_dispatched` while its transfer settled in
     * `discrepancy` and the item's garment did NOT arrive (the transfer
     * item's `received` flag is the authoritative arrival record — eager-
     * loaded with the order, no per-item query).
     */
    public function itemMissingAtOnline(OnlineOrderItem $item): bool
    {
        $transfer = $item->transferRequest;

        if ($item->status !== OnlineOrderItem::STATUS_TRANSFER_DISPATCHED
            || ! $transfer
            || $transfer->status !== TransferRequest::STATUS_DISCREPANCY) {
            return false;
        }

        return ! $transfer->items
            ->contains(fn ($transferItem) => (int) $transferItem->garment_id === (int) $item->garment_id
                && $transferItem->received);
    }

    /** The shortage-flagged items of this order (the discrepancy banner's data). */
    protected function missingAtOnlineItems(): Collection
    {
        return $this->order->items
            ->filter(fn (OnlineOrderItem $item) => $this->itemMissingAtOnline($item))
            ->values();
    }

    /**
     * Public so the view can label the shortage-banner items (Session 4.5
     * discrepancy banner) — the same convention as reservationAgeHours().
     */
    public function itemLabel(OnlineOrderItem $item): string
    {
        $product = $item->product ?? Product::find($item->product_id);
        $label = $product?->code ?? ('product #'.$item->product_id);

        $size = $item->product_size_id !== null
            ? ($item->productSize ?? ProductSize::find($item->product_size_id))
            : null;

        if ($size !== null) {
            $label .= ' / '.$size->size_label;
        }

        return $label;
    }

    protected function loadOrder(OnlineOrder $order): void
    {
        $this->order = $order->fresh([
            'items.product',
            'items.productSize',
            'items.sourceBranch:id,code,name',
            'items.transferRequest:id,request_number,status,from_branch_id,to_branch_id,requested_at,online_order_id',
            // Session 4.5: the transfer items' received flags — the derived
            // missing-at-online state reads them (no per-item query).
            'items.transferRequest.items:transfer_request_id,garment_id,received',
            'items.garment:id,barcode',
            'customer:id,phone,name,address',
            'staff:id,username,full_name',
        ]);
    }
}
