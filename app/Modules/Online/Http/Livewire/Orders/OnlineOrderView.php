<?php

namespace App\Modules\Online\Http\Livewire\Orders;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSize;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Services\StockQueryService;
use App\Modules\Online\Models\OnlineOrder;
use App\Modules\Online\Models\OnlineOrderItem;
use App\Modules\Online\Services\OnlineOrderService;
use App\Modules\Organization\Models\Branch;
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
 * Session 4.6 wires the courier-dispatch form here; Session 4.7 wires the
 * record-payment form — they are intentionally absent in 4.4.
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
    | Render + display helpers
    |--------------------------------------------------------------------------
    */

    public function render()
    {
        $this->authorize('view', $this->order);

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
            'timeline' => $this->buildTimeline(),
            'branchCodes' => Branch::query()->orderBy('id')->pluck('code', 'id'),
            'missingItems' => $this->missingAtOnlineItems(),
        ])->layout('layouts.app');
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
