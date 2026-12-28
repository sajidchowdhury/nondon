<?php

namespace App\Modules\Transfers\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Catalog\Models\Product;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Inventory\Support\FrozenGarmentRefusal;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Organization\Services\FiscalYearService;
use App\Modules\Transfers\Events\TransferDispatched;
use App\Modules\Transfers\Events\TransferReceived;
use App\Modules\Transfers\Events\TransferRequested;
use App\Modules\Transfers\Models\TransferDiscrepancy;
use App\Modules\Transfers\Models\TransferRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * TransferService — the WF-6 + WF-7 inter-branch transfer lifecycle.
 *
 * Reservation model: implicit. Creating a request records a TYPE_RESERVATION
 * movement per garment (status → reserved, garment_current_stock.
 * reservation_reference_* → transfer_request). Rejecting/cancelling records
 * TYPE_RESERVATION_RELEASE (status → available, ref cleared). Dispatching
 * records TYPE_TRANSFER_DISPATCH (status → in_transit). Receiving records
 * TYPE_TRANSFER_RECEIVE (status → available, branch → destination) for
 * received garments and TYPE_MISSING_REPORT for missing ones (never silently
 * marked received — WF-7 step 3).
 *
 * Concurrency safety (Session 3.12.1 — mirrors SaleService):
 *  Every write runs inside a single DB transaction and follows a consistent
 *  lock hierarchy to avoid deadlocks:
 *    1. the transfer_requests row (when one exists),
 *    2. the garments rows, ALWAYS locked in ascending id order.
 *  Availability is re-validated AFTER the lock is acquired — a garment that
 *  was sold/reserved/released by a concurrent transaction between the UI
 *  read and the write is rejected, never silently overwritten. The garment
 *  row lock is the same primitive SaleService uses, so a concurrent POS sale
 *  and a transfer request on the same garment are serialized by PostgreSQL:
 *  exactly one of them wins, and the loser re-reads committed state and
 *  fails its re-validation with a business error.
 *
 *  Reservation ownership is verified through garment_current_stock.
 *  reservation_reference_* — a request may only dispatch/release garments
 *  that ITS reservation still holds.
 *
 *  AuditableEvents are recorded INSIDE the transaction (an audit entry is
 *  rolled back together with a failed operation — no audit row for a rolled
 *  back transaction). Domain events (TransferRequested/Dispatched/Received)
 *  are dispatched AFTER the transaction commits, so listeners never observe
 *  uncommitted state.
 *
 * All operations are atomic (single DB transaction) and audited.
 */
class TransferService
{
    public function __construct(
        protected InventoryMovementService $inventoryMovementService,
        protected TransferNumberService $transferNumberService,
        protected FiscalYearService $fiscalYearService,
    ) {}

    /**
     * Create a transfer request and implicitly reserve all the garments.
     *
     * The request runs in its own DB::transaction. When the CALLER is
     * already inside a transaction (Session 4.2 online-order confirmation),
     * that transaction becomes a SAVEPOINT: an outer rollback discards
     * everything created here — the reservation movements, the request
     * items and the transfer.request audit row. The domain event is the
     * one exception — see the $fireDomainEvent parameter.
     *
     * @param  array<int, int>  $garmentIds  garment IDs to transfer (min 1)
     * @param  bool  $systemInitiated  skip the transfer-policy authorization
     *                                 (permission + branch scope). Reserved for
     *                                 ORCHESTRATED flows that have already
     *                                 authorized the composite business action
     *                                 at their own level — currently only
     *                                 OnlineOrderService::confirmOrder(), which
     *                                 holds online.order.confirm and sources
     *                                 from any physical branch by design
     *                                 (docs/17 §3.5: online staff never create
     *                                 transfers through the generic UI, so
     *                                 they hold no transfer.* permissions).
     *                                 Validation and locking are NEVER skipped.
     * @param  bool  $fireDomainEvent  fire TransferRequested after this
     *                                 method's transaction block completes.
     *                                 Leave TRUE for standalone use (this is
     *                                 the commit boundary — Phase 3 discipline).
     *                                 An orchestrator wrapping this call inside
     *                                 its own transaction MUST pass FALSE and
     *                                 re-fire the collected events itself after
     *                                 its OUTER commit: firing inside the
     *                                 savepoint would dispatch listeners against
     *                                 uncommitted state and leak events for
     *                                 transfers an outer rollback later discards
     *                                 (docs/14 §3.12.6, ADR-021).
     *
     * @throws AuthorizationException|ValidationException
     */
    public function createRequest(User $requester, Branch $fromBranch, Branch $toBranch, array $garmentIds, ?string $notes = null, bool $systemInitiated = false, bool $fireDomainEvent = true): TransferRequest
    {
        if (! $systemInitiated) {
            $this->authorize('create', $requester, $fromBranch);
        }

        $this->validateCreate($fromBranch, $toBranch, $garmentIds);

        // Fast pre-transaction validation (clear error messages before we
        // take any locks). The authoritative re-validation happens inside
        // the transaction, under the row locks.
        $this->loadAndValidateGarments($garmentIds, $fromBranch);

        $fiscalYear = FiscalYear::active()->first();
        if (! $fiscalYear) {
            throw ValidationException::withMessages([
                'fiscal_year' => __('No active fiscal year. Cannot create a transfer request.'),
            ]);
        }

        $garmentIds = array_values(array_map('intval', array_unique($garmentIds)));

        $request = DB::transaction(function () use ($requester, $fromBranch, $toBranch, $garmentIds, $fiscalYear, $notes) {
            // Lock the garments in deterministic (ascending id) order, then
            // re-verify availability INSIDE the lock. A concurrent sale or a
            // concurrent transfer request that won the race is detected here.
            $garments = $this->lockGarmentsByIds($garmentIds);

            foreach ($garmentIds as $garmentId) {
                $garment = $garments->get($garmentId);

                if (! $garment) {
                    throw ValidationException::withMessages([
                        'garments' => __('Garment :id not found.', ['id' => $garmentId]),
                    ]);
                }

                // Session 7.2 (docs/25 §3.7 decision 16 — WF-18 step 4): a
                // garment frozen by a stock count is named as such.
                if (! $garment->isAvailable()) {
                    throw ValidationException::withMessages([
                        'garments' => FrozenGarmentRefusal::copy($garment, 'a transfer request')
                            ?? __('Garment :barcode is not available for transfer (current status: :status).', [
                                'barcode' => $garment->barcode,
                                'status' => $garment->current_status,
                            ]),
                    ]);
                }

                if ((int) $garment->current_branch_id !== $fromBranch->id) {
                    throw ValidationException::withMessages([
                        'garments' => __('Garment :barcode is not at the source branch.', ['barcode' => $garment->barcode]),
                    ]);
                }
            }

            $requestNumber = $this->transferNumberService->generateNextRequestNumber($fiscalYear);

            $request = TransferRequest::create([
                'request_number' => $requestNumber,
                'from_branch_id' => $fromBranch->id,
                'to_branch_id' => $toBranch->id,
                'status' => TransferRequest::STATUS_PENDING,
                'requested_by' => $requester->id,
                'requested_at' => now(),
                'notes' => $notes,
            ]);

            // Reserve each garment (implicit reservation — WF-6 step 1f).
            foreach ($garmentIds as $garmentId) {
                $garment = $garments->get($garmentId);

                $this->inventoryMovementService->record(
                    garment: $garment,
                    movementType: InventoryMovement::TYPE_RESERVATION,
                    context: [
                        'reference_type' => 'transfer_request',
                        'reference_id' => $request->id,
                        'performed_by' => $requester->id,
                        'notes' => 'Transfer request '.$requestNumber,
                    ],
                );

                $request->items()->create([
                    'garment_id' => $garment->id,
                    'product_id' => $garment->product_id,
                    'product_size_id' => $garment->product_size_id,
                    'dispatched' => false,
                    'received' => false,
                ]);
            }

            event(new AuditableEvent('transfer.request', [
                'category' => 'transfers',
                'reference_type' => 'transfer_request',
                'reference_id' => $request->id,
                'new_values' => [
                    'request_number' => $requestNumber,
                    'from_branch_id' => $fromBranch->id,
                    'to_branch_id' => $toBranch->id,
                    'item_count' => count($garmentIds),
                ],
                'reason' => null,
            ]));

            return $request->fresh();
        });

        // Standalone calls own the commit boundary: fire here, after a
        // successful commit. Orchestrated (nested/savepoint) callers pass
        // $fireDomainEvent = false and re-fire after their outer commit.
        if ($fireDomainEvent) {
            event(new TransferRequested($request));
        }

        return $request;
    }

    /**
     * Create AND dispatch a size-wise quantity transfer in ONE action —
     * the owner's challan flow (2026-12-28).
     *
     * The UI asks in the buyer's language: "Product A, size 35, stock 23,
     * transfer 10". This method is its engine:
     *
     *  1. duplicate product/size rows on the form are merged (two 5s of the
     *     same pair are one transfer of 10);
     *  2. a fast pre-transaction count refuses overselling BEFORE any lock,
     *     with the live numbers named ("size 35 has 8, you asked 10");
     *  3. inside ONE transaction the candidate garments (qty lowest ids per
     *     pair) are locked in ascending id order and RE-VALIDATED — a sale
     *     or a competing transfer that won the race between our count and
     *     our lock is refused here, never silently substituted;
     *  4. each picked garment is reserved then dispatched (the state
     *     machine's reserved → in_transit path), so the source branch's
     *     sellable stock drops the moment this commits — the goods leave
     *     with the printed challan;
     *  5. the request lands as STATUS_DISPATCHED ("pending receipt at the
     *     destination"), skipping the manual approve/dispatch steps — the
     *     from-branch person prints, signs, hands the challan to the
     *     delivery man, and the to-branch receives against it.
     *
     * The pieces picked are the OLDEST stock (lowest garment ids) of each
     * size — FIFO, so serials flow out in shelf order.
     *
     * @param  array<int, array{product_id: int|string, product_size_id: int|string|null, qty: int|string}>  $sizeLines
     *
     * @throws AuthorizationException|ValidationException
     */
    public function createSizeTransfer(User $requester, Branch $fromBranch, Branch $toBranch, array $sizeLines, ?string $notes = null): TransferRequest
    {
        $this->authorize('create', $requester, $fromBranch);

        if ($fromBranch->id === $toBranch->id) {
            throw ValidationException::withMessages([
                'branches' => __('From and to branches must be different.'),
            ]);
        }

        // Normalize + merge duplicate product/size rows into one need per pair.
        $pairs = [];
        foreach ($sizeLines as $line) {
            $productId = (int) ($line['product_id'] ?? 0);
            $sizeId = isset($line['product_size_id']) && $line['product_size_id'] !== '' && $line['product_size_id'] !== null
                ? (int) $line['product_size_id']
                : null;
            $qty = (int) ($line['qty'] ?? 0);

            if ($productId === 0 || $qty <= 0) {
                continue;
            }

            $key = $productId.'|'.($sizeId ?? 0);
            $pairs[$key]['product_id'] = $productId;
            $pairs[$key]['product_size_id'] = $sizeId;
            $pairs[$key]['qty'] = ($pairs[$key]['qty'] ?? 0) + $qty;
        }

        if ($pairs === []) {
            throw ValidationException::withMessages([
                'garments' => __('Enter a transfer quantity for at least one size.'),
            ]);
        }

        // Deterministic pair order (ascending product id, then size id —
        // PostgreSQL sorts NULLs last ascending, which keeps this stable).
        $pairs = collect($pairs)->sortBy([['product_id', 'asc'], ['product_size_id', 'asc']])->all();

        // Product/size existence + activity (clear errors before any lock).
        $productIds = array_unique(array_column($pairs, 'product_id'));
        $products = Product::with('sizes')->whereIn('id', $productIds)->get()->keyBy('id');

        foreach ($pairs as $pair) {
            $product = $products->get($pair['product_id']);

            if (! $product || ! $product->is_active) {
                throw ValidationException::withMessages([
                    'garments' => __('Product :id does not exist or is not active.', ['id' => $pair['product_id']]),
                ]);
            }

            if ($pair['product_size_id'] !== null) {
                $size = $product->sizes->firstWhere('id', $pair['product_size_id']);

                if (! $size || ! $size->is_active) {
                    throw ValidationException::withMessages([
                        'garments' => __('Size :id is not an active size of product :product.', [
                            'id' => $pair['product_size_id'],
                            'product' => $product->name,
                        ]),
                    ]);
                }
            }
        }

        $fiscalYear = FiscalYear::active()->first();
        if (! $fiscalYear) {
            throw ValidationException::withMessages([
                'fiscal_year' => __('No active fiscal year. Cannot create a transfer request.'),
            ]);
        }

        $sizeLabel = fn (array $pair): ?string => $pair['product_size_id'] === null
            ? null
            : (string) ($products->get($pair['product_id'])?->sizes->firstWhere('id', $pair['product_size_id'])?->size_label ?? $pair['product_size_id']);

        // PHASE 1 — propose the lock set WITHOUT locks: per pair the qty
        // lowest-id available garments at the source branch. A short count
        // refuses here, before any lock, with the live numbers named.
        $candidateIds = [];

        foreach ($pairs as $pair) {
            $ids = Garment::query()
                ->available()
                ->forBranch($fromBranch->id)
                ->forProduct($pair['product_id'])
                ->forSize($pair['product_size_id'])
                ->orderBy('id')
                ->limit($pair['qty'])
                ->pluck('id')
                ->all();

            if (count($ids) < $pair['qty']) {
                throw ValidationException::withMessages([
                    'garments' => __('Cannot transfer :qty piece(s) of :product (:size) — only :available in stock at :branch. Transfers cannot exceed stock.', [
                        'qty' => $pair['qty'],
                        'product' => $products->get($pair['product_id'])?->name,
                        'size' => $sizeLabel($pair) ?? 'no size',
                        'available' => count($ids),
                        'branch' => $fromBranch->name,
                    ]),
                ]);
            }

            $candidateIds = array_merge($candidateIds, $ids);
        }

        $request = DB::transaction(function () use (
            $requester, $fromBranch, $toBranch, $pairs, $candidateIds,
            $products, $sizeLabel, $fiscalYear, $notes,
        ) {
            // PHASE 2 — one deterministic lock acquisition: every candidate
            // garment, ascending id (the same hierarchy as createRequest /
            // dispatch / receive, so a concurrent POS sale and this transfer
            // serialize instead of deadlocking).
            $garments = $this->lockGarmentsByIds($candidateIds);

            // Re-validate per pair UNDER the lock: the authoritative check.
            $picked = collect();

            foreach ($pairs as $pair) {
                $wanted = $garments->filter(function (Garment $garment) use ($fromBranch, $pair) {
                    return $garment->current_status === Garment::STATUS_AVAILABLE
                        && (int) $garment->current_branch_id === $fromBranch->id
                        && (int) $garment->product_id === $pair['product_id']
                        && ($pair['product_size_id'] === null
                            ? $garment->product_size_id === null
                            : (int) $garment->product_size_id === $pair['product_size_id']);
                })->sortBy('id')->take($pair['qty']);

                if ($wanted->count() < $pair['qty']) {
                    // A concurrent transaction consumed stock between the
                    // pre-count and this lock — refuse with live numbers.
                    throw ValidationException::withMessages([
                        'garments' => __('Cannot transfer :qty piece(s) of :product (:size) — stock changed while confirming; only :available piece(s) remain at :branch. Please review the quantities.', [
                            'qty' => $pair['qty'],
                            'product' => $products->get($pair['product_id'])?->name,
                            'size' => $sizeLabel($pair) ?? 'no size',
                            'available' => $wanted->count(),
                            'branch' => $fromBranch->name,
                        ]),
                    ]);
                }

                $picked = $picked->merge($wanted->values());
            }

            // Ascending garment id across ALL pairs — the movement writer's
            // obligation (ADR-020 §2: lock and mutate in id order).
            $picked = $picked->sortBy('id')->values();

            $requestNumber = $this->transferNumberService->generateNextRequestNumber($fiscalYear);

            $request = TransferRequest::create([
                'request_number' => $requestNumber,
                'from_branch_id' => $fromBranch->id,
                'to_branch_id' => $toBranch->id,
                'status' => TransferRequest::STATUS_PENDING,
                'requested_by' => $requester->id,
                'requested_at' => now(),
                'notes' => $notes,
            ]);

            // Reserve every picked garment (the state machine's entry point).
            foreach ($picked as $garment) {
                $this->inventoryMovementService->record(
                    garment: $garment,
                    movementType: InventoryMovement::TYPE_RESERVATION,
                    context: [
                        'reference_type' => 'transfer_request',
                        'reference_id' => $request->id,
                        'performed_by' => $requester->id,
                        'notes' => 'Transfer request '.$requestNumber,
                    ],
                );
            }

            // Item rows in the same deterministic order, then dispatch —
            // the goods leave with the printed challan the moment this
            // transaction commits.
            foreach ($picked as $garment) {
                $item = $request->items()->create([
                    'garment_id' => $garment->id,
                    'product_id' => $garment->product_id,
                    'product_size_id' => $garment->product_size_id,
                    'dispatched' => false,
                    'received' => false,
                ]);

                $this->inventoryMovementService->record(
                    garment: $garment,
                    movementType: InventoryMovement::TYPE_TRANSFER_DISPATCH,
                    context: [
                        'reference_type' => 'transfer_request',
                        'reference_id' => $request->id,
                        'to_branch_id' => $toBranch->id,
                        'performed_by' => $requester->id,
                        'notes' => 'Instant dispatch (challan flow) '.$requestNumber,
                    ],
                );

                $item->update(['dispatched' => true]);
            }

            $request->update([
                'status' => TransferRequest::STATUS_DISPATCHED,
                'dispatched_by' => $requester->id,
                'dispatched_at' => now(),
            ]);

            event(new AuditableEvent('transfer.request', [
                'category' => 'transfers',
                'reference_type' => 'transfer_request',
                'reference_id' => $request->id,
                'new_values' => [
                    'request_number' => $requestNumber,
                    'from_branch_id' => $fromBranch->id,
                    'to_branch_id' => $toBranch->id,
                    'item_count' => $picked->count(),
                    'flow' => 'size-quantity',
                ],
                'reason' => null,
            ]));

            event(new AuditableEvent('transfer.dispatch', [
                'category' => 'transfers',
                'reference_type' => 'transfer_request',
                'reference_id' => $request->id,
                'new_values' => [
                    'request_number' => $requestNumber,
                    'flow' => 'instant-dispatch',
                ],
                'reason' => null,
            ]));

            return $request->fresh();
        });

        // The commit is the boundary — both lifecycle events fire now.
        event(new TransferRequested($request));
        event(new TransferDispatched($request));

        return $request;
    }

    /**
     * Approve a pending transfer request (source-branch supervisor/admin).
     * Garments remain reserved.
     */
    public function approve(TransferRequest $request, User $approver): TransferRequest
    {
        $this->authorizeApprove($request, $approver);

        return DB::transaction(function () use ($request, $approver) {
            // Lock the request row and re-verify the status inside the lock —
            // a concurrent approve/reject/dispatch is serialized here.
            $request = $this->lockRequest($request);

            if (! $request->isPending()) {
                throw ValidationException::withMessages([
                    'request' => __('Only pending transfer requests can be approved.'),
                ]);
            }

            $request->update([
                'status' => TransferRequest::STATUS_APPROVED,
                'approved_by' => $approver->id,
                'approved_at' => now(),
            ]);

            event(new AuditableEvent('transfer.approve', [
                'category' => 'transfers',
                'reference_type' => 'transfer_request',
                'reference_id' => $request->id,
                'new_values' => ['request_number' => $request->request_number],
                'reason' => null,
            ]));

            return $request->fresh();
        });
    }

    /**
     * Reject a pending/approved transfer request, releasing all reservations.
     */
    public function reject(TransferRequest $request, User $approver, string $reason): TransferRequest
    {
        $this->authorizeApprove($request, $approver);

        return DB::transaction(function () use ($request, $approver, $reason) {
            $request = $this->lockRequest($request);

            if (! in_array($request->status, [TransferRequest::STATUS_PENDING, TransferRequest::STATUS_APPROVED], true)) {
                throw ValidationException::withMessages([
                    'request' => __('Only pending or approved transfer requests can be rejected.'),
                ]);
            }

            $request->load('items.garment');

            // Lock the reserved garments (deterministic order), then release
            // only the ones THIS request still holds.
            $garments = $this->lockGarmentsByIds($request->items->pluck('garment_id')->all());

            foreach ($request->items as $item) {
                $garment = $garments->get($item->garment_id);

                if ($garment && $garment->current_status === Garment::STATUS_RESERVED
                    && $this->isReservedForRequest($garment, $request->id)) {
                    $this->inventoryMovementService->record(
                        garment: $garment,
                        movementType: InventoryMovement::TYPE_RESERVATION_RELEASE,
                        context: [
                            'reference_type' => 'transfer_request',
                            'reference_id' => $request->id,
                            'performed_by' => $approver->id,
                            'notes' => 'Released: '.$reason,
                        ],
                    );
                }
            }

            $request->update([
                'status' => TransferRequest::STATUS_REJECTED,
                'rejected_by' => $approver->id,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ]);

            event(new AuditableEvent('transfer.reject', [
                'category' => 'transfers',
                'reference_type' => 'transfer_request',
                'reference_id' => $request->id,
                'new_values' => ['request_number' => $request->request_number],
                'reason' => $reason,
            ]));

            return $request->fresh();
        });
    }

    /**
     * Dispatch an approved transfer (source-branch supervisor/admin).
     * Garments → in_transit.
     */
    public function dispatch(TransferRequest $request, User $dispatcher): TransferRequest
    {
        $this->authorizeDispatch($request, $dispatcher);

        $request = DB::transaction(function () use ($request, $dispatcher) {
            $request = $this->lockRequest($request);

            if (! $request->isApproved()) {
                throw ValidationException::withMessages([
                    'request' => __('Only approved transfer requests can be dispatched.'),
                ]);
            }

            $request->load('items.garment');
            $toBranchId = $request->to_branch_id;

            $garments = $this->lockGarmentsByIds($request->items->pluck('garment_id')->all());

            // Re-verify every garment is still reserved FOR THIS REQUEST before
            // dispatching anything — dispatch is all-or-nothing (WF-7 step 2).
            foreach ($request->items as $item) {
                $garment = $garments->get($item->garment_id);

                if (! $garment) {
                    throw ValidationException::withMessages([
                        'request' => __('Garment :id referenced by this transfer no longer exists.', [
                            'id' => $item->garment_id,
                        ]),
                    ]);
                }

                if ($garment->current_status !== Garment::STATUS_RESERVED
                    || ! $this->isReservedForRequest($garment, $request->id)) {
                    throw ValidationException::withMessages([
                        'request' => FrozenGarmentRefusal::copy($garment, 'a transfer dispatch')
                            ?? __('Garment :barcode is no longer reserved for this transfer (current status: :status). Dispatch cancelled.', [
                                'barcode' => $garment->barcode,
                                'status' => $garment->current_status,
                            ]),
                    ]);
                }
            }

            foreach ($request->items as $item) {
                $garment = $garments->get($item->garment_id);

                $this->inventoryMovementService->record(
                    garment: $garment,
                    movementType: InventoryMovement::TYPE_TRANSFER_DISPATCH,
                    context: [
                        'reference_type' => 'transfer_request',
                        'reference_id' => $request->id,
                        'to_branch_id' => $toBranchId,
                        'performed_by' => $dispatcher->id,
                        'notes' => 'Dispatch '.$request->request_number,
                    ],
                );

                $item->update(['dispatched' => true]);
            }

            $request->update([
                'status' => TransferRequest::STATUS_DISPATCHED,
                'dispatched_by' => $dispatcher->id,
                'dispatched_at' => now(),
            ]);

            event(new AuditableEvent('transfer.dispatch', [
                'category' => 'transfers',
                'reference_type' => 'transfer_request',
                'reference_id' => $request->id,
                'new_values' => ['request_number' => $request->request_number],
                'reason' => null,
            ]));

            return $request->fresh();
        });

        event(new TransferDispatched($request));

        return $request;
    }

    /**
     * Receive a dispatched transfer at the destination branch.
     *
     * @param  array<int, int>  $receivedGarmentIds  the garment IDs confirmed received
     */
    public function receive(TransferRequest $request, User $receiver, array $receivedGarmentIds, ?string $discrepancyReason = null): TransferRequest
    {
        $this->authorizeReceive($request, $receiver);

        $request->load(['items.garment', 'toBranch']);
        $toBranch = $request->toBranch;
        $toLocationId = $toBranch?->stockLocations()->first()?->id;

        // DETERMINISTIC ITEM ORDER (Session 5.6 hardening note): the
        // relation load order is undefined under PostgreSQL — a heap-layout
        // change flips array_diff's result order and the discrepancy's
        // missing_garment_ids with it (the full-suite flake). The item id
        // order IS the creation order (items are appended sequentially at
        // request creation), so sorting here makes the discrepancy pins
        // reproducible — the tests' documented "in item order".
        $orderedItems = $request->items->sortBy('id')->values();

        // Expected = all dispatched item garment ids; received = the passed set.
        $expectedIds = $orderedItems->where('dispatched', true)->pluck('garment_id')->all();
        $receivedSet = array_values(array_unique(array_map('intval', $receivedGarmentIds)));
        $missingIds = array_values(array_diff($expectedIds, $receivedSet));
        $excessIds = array_values(array_diff($receivedSet, $expectedIds));

        $request = DB::transaction(function () use (
            $request, $receiver, $receivedSet, $missingIds, $excessIds,
            $expectedIds, $toBranch, $toLocationId, $discrepancyReason, $orderedItems,
        ) {
            $request = $this->lockRequest($request);

            if (! $request->isDispatched()) {
                throw ValidationException::withMessages([
                    'request' => __('Only dispatched transfer requests can be received.'),
                ]);
            }

            // Lock every EXPECTED garment (received ones AND missing ones both
            // change state). Excess garments belong to another document and are
            // never mutated here — they are only flagged in the discrepancy row.
            $garments = $this->lockGarmentsByIds($expectedIds);

            // Receive each expected garment that was confirmed received
            // (the same deterministic item order as the discrepancy pins).
            foreach ($orderedItems->where('dispatched', true) as $item) {
                $garment = $garments->get($item->garment_id);

                if (! $garment) {
                    throw ValidationException::withMessages([
                        'request' => __('Garment :id referenced by this transfer no longer exists.', [
                            'id' => $item->garment_id,
                        ]),
                    ]);
                }

                if ($garment->current_status !== Garment::STATUS_IN_TRANSIT) {
                    throw ValidationException::withMessages([
                        'request' => __('Garment :barcode is not in transit for this transfer (current status: :status). Receiving cancelled.', [
                            'barcode' => $garment->barcode,
                            'status' => $garment->current_status,
                        ]),
                    ]);
                }

                if (in_array($garment->id, $receivedSet, true)) {
                    $this->inventoryMovementService->record(
                        garment: $garment,
                        movementType: InventoryMovement::TYPE_TRANSFER_RECEIVE,
                        context: [
                            'reference_type' => 'transfer_request',
                            'reference_id' => $request->id,
                            'to_branch_id' => $toBranch?->id,
                            'to_location_id' => $toLocationId,
                            'performed_by' => $receiver->id,
                            'notes' => 'Receive '.$request->request_number,
                        ],
                    );
                    $item->update(['received' => true]);
                } else {
                    // Missing garments → flagged 'missing', never silently received.
                    $this->inventoryMovementService->record(
                        garment: $garment,
                        movementType: InventoryMovement::TYPE_MISSING_REPORT,
                        context: [
                            'reference_type' => 'transfer_request',
                            'reference_id' => $request->id,
                            'performed_by' => $receiver->id,
                            'notes' => 'Missing on receive of '.$request->request_number,
                        ],
                    );
                }
            }

            // Determine final status.
            $allReceived = empty($missingIds) && empty($excessIds);
            $hasShortage = ! empty($missingIds);
            $hasExcess = ! empty($excessIds);

            $finalStatus = $allReceived
                ? TransferRequest::STATUS_RECEIVED
                : ($hasShortage
                    ? TransferRequest::STATUS_DISCREPANCY
                    : TransferRequest::STATUS_PARTIALLY_RECEIVED);

            $request->update([
                'status' => $finalStatus,
                'received_by' => $receiver->id,
                'received_at' => now(),
            ]);

            // Record discrepancy rows if anything didn't match. Shortage and
            // excess are semantically different investigation cases (Phase 7
            // disposition), so a receiving event that has BOTH records two
            // rows — one per type — with the same reason. A single-type event
            // records exactly one row (unchanged from Phase 3).
            if ($hasShortage) {
                TransferDiscrepancy::create([
                    'transfer_request_id' => $request->id,
                    'discrepancy_type' => TransferDiscrepancy::TYPE_SHORTAGE,
                    'reason' => $discrepancyReason,
                    'missing_garment_ids' => $missingIds,
                    'excess_garment_ids' => null,
                    'status' => TransferDiscrepancy::STATUS_OPEN,
                ]);
            }

            if ($hasExcess) {
                TransferDiscrepancy::create([
                    'transfer_request_id' => $request->id,
                    'discrepancy_type' => TransferDiscrepancy::TYPE_EXCESS,
                    'reason' => $discrepancyReason,
                    'missing_garment_ids' => null,
                    'excess_garment_ids' => $excessIds,
                    'status' => TransferDiscrepancy::STATUS_OPEN,
                ]);
            }

            event(new AuditableEvent('transfer.receive', [
                'category' => 'transfers',
                'reference_type' => 'transfer_request',
                'reference_id' => $request->id,
                'new_values' => [
                    'request_number' => $request->request_number,
                    'received_count' => count($receivedSet),
                    'missing_count' => count($missingIds),
                    'excess_count' => count($excessIds),
                    'final_status' => $finalStatus,
                ],
                'reason' => null,
            ]));

            return $request->fresh();
        });

        event(new TransferReceived($request));

        return $request;
    }

    /**
     * Cancel a pending/approved transfer request, releasing all reservations.
     * Cannot cancel a dispatched request (the goods have left).
     *
     * @param  bool  $systemInitiated  skip the requester-or-admin actor check.
     *                                 Reserved for ORCHESTRATED flows that have
     *                                 already authorized the composite business
     *                                 action at their own level and verified the
     *                                 request↔owner linkage — currently only
     *                                 OnlineOrderService::cancelOrder(), which
     *                                 holds online.order.cancel, verified
     *                                 transfer.online_order_id == order.id, and
     *                                 cancels requests whose requester is the
     *                                 order's confirmer (not the cancelling
     *                                 actor — docs/17 §4.3; mirrors the
     *                                 $systemInitiated contract of
     *                                 createRequest()). State guards, locking
     *                                 and the per-garment ownership re-check
     *                                 are NEVER skipped.
     *
     * @throws AuthorizationException|ValidationException
     */
    public function cancel(TransferRequest $request, User $actor, string $reason, bool $systemInitiated = false): TransferRequest
    {
        // Requester or admin can cancel; only pending or approved. An
        // orchestrated caller skips ONLY this actor-identity check — every
        // business guard below still applies.
        if (! $systemInitiated && (int) $request->requested_by !== $actor->id && ! $actor->hasRole('main_branch_admin')) {
            throw new AuthorizationException(__('Only the requester or an admin can cancel a transfer request.'));
        }

        return DB::transaction(function () use ($request, $actor, $reason) {
            $request = $this->lockRequest($request);

            if (! $request->canCancel()) {
                throw ValidationException::withMessages([
                    'request' => __('Only pending or approved transfer requests can be cancelled.'),
                ]);
            }

            $request->load('items.garment');

            $garments = $this->lockGarmentsByIds($request->items->pluck('garment_id')->all());

            foreach ($request->items as $item) {
                $garment = $garments->get($item->garment_id);

                if ($garment && $garment->current_status === Garment::STATUS_RESERVED
                    && $this->isReservedForRequest($garment, $request->id)) {
                    $this->inventoryMovementService->record(
                        garment: $garment,
                        movementType: InventoryMovement::TYPE_RESERVATION_RELEASE,
                        context: [
                            'reference_type' => 'transfer_request',
                            'reference_id' => $request->id,
                            'performed_by' => $actor->id,
                            'notes' => 'Cancelled: '.$reason,
                        ],
                    );
                }
            }

            $request->update([
                'status' => TransferRequest::STATUS_CANCELLED,
                'rejection_reason' => $reason,
            ]);

            event(new AuditableEvent('transfer.cancel', [
                'category' => 'transfers',
                'reference_type' => 'transfer_request',
                'reference_id' => $request->id,
                'new_values' => ['request_number' => $request->request_number],
                'reason' => $reason,
            ]));

            return $request->fresh();
        });
    }

    /**
     * Cancel a DISPATCHED (in transit) transfer back to the source branch's
     * stock — the instant-dispatch challan flow's mistake-escape.
     *
     * The challan flow dispatches goods at creation, so a WRONG transfer can
     * no longer be caught in the pending/approved window that cancel()
     * covers. Until the destination receives, the source branch can undo
     * the whole transfer: every in-transit garment records a governed
     * transfer_cancel movement (in_transit → available, branch → source)
     * and the request becomes cancelled. Once ANY garment has been received
     * the window is closed — receive() owns the document from there.
     *
     * @throws AuthorizationException|ValidationException
     */
    public function cancelInTransit(TransferRequest $request, User $actor, string $reason): TransferRequest
    {
        // Same authority as cancel(): the requester or an admin.
        if ((int) $request->requested_by !== $actor->id && ! $actor->hasRole('main_branch_admin')) {
            throw new AuthorizationException(__('Only the requester or an admin can cancel a transfer request.'));
        }

        return DB::transaction(function () use ($request, $actor, $reason) {
            $request = $this->lockRequest($request);

            if (! $request->canCancelInTransit()) {
                throw ValidationException::withMessages([
                    'request' => __('Only a dispatched transfer that has not been received yet can be cancelled back to stock.'),
                ]);
            }

            $request->load('items.garment');

            $garments = $this->lockGarmentsByIds($request->items->pluck('garment_id')->all());
            $fromBranch = Branch::find($request->from_branch_id);
            $fromLocationId = $fromBranch?->stockLocations()->first()?->id;

            foreach ($request->items as $item) {
                $garment = $garments->get($item->garment_id);

                if (! $garment || $garment->current_status !== Garment::STATUS_IN_TRANSIT) {
                    throw ValidationException::withMessages([
                        'request' => __('Garment :barcode is not in transit — this transfer cannot be cancelled as a whole.', [
                            'barcode' => $garment?->barcode ?? ('#'.$item->garment_id),
                        ]),
                    ]);
                }

                $this->inventoryMovementService->record(
                    garment: $garment,
                    movementType: InventoryMovement::TYPE_TRANSFER_CANCEL,
                    context: [
                        'reference_type' => 'transfer_request',
                        'reference_id' => $request->id,
                        'to_branch_id' => (int) $request->from_branch_id,
                        'to_location_id' => $fromLocationId,
                        'performed_by' => $actor->id,
                        'notes' => 'Cancelled in transit: '.$reason,
                    ],
                );
            }

            $request->update([
                'status' => TransferRequest::STATUS_CANCELLED,
                'rejection_reason' => $reason,
            ]);

            event(new AuditableEvent('transfer.cancel_in_transit', [
                'category' => 'transfers',
                'reference_type' => 'transfer_request',
                'reference_id' => $request->id,
                'new_values' => ['request_number' => $request->request_number],
                'reason' => $reason,
            ]));

            return $request->fresh();
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Concurrency primitives (Session 3.12.1)
    |--------------------------------------------------------------------------
    */

    /**
     * Lock a transfer request row inside the current transaction and return
     * the freshly-read (locked) instance. Status re-validation by callers
     * happens AFTER this lock, so two concurrent transitions of the same
     * request are serialized on this row.
     */
    protected function lockRequest(TransferRequest $request): TransferRequest
    {
        return TransferRequest::whereKey($request->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * Lock garment rows inside the current transaction, ALWAYS in ascending
     * id order (deterministic lock acquisition prevents deadlocks between
     * concurrent transfer operations and between transfers and POS sales,
     * which use the same ordering), and return them keyed by id.
     *
     * @param  array<int, int>  $garmentIds
     * @return Collection<int, Garment>
     */
    protected function lockGarmentsByIds(array $garmentIds): Collection
    {
        $ids = array_map('intval', array_unique($garmentIds));

        if ($ids === []) {
            return collect();
        }

        return Garment::whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /**
     * Verify the garment's live reservation reference (garment_current_stock
     * projection) still points at THIS transfer request. The projection row
     * is the authoritative record of WHICH document holds the reservation.
     */
    protected function isReservedForRequest(Garment $garment, int $requestId): bool
    {
        $projection = GarmentCurrentStock::query()
            ->where('garment_id', $garment->id)
            ->first();

        return $projection !== null
            && $projection->reservation_reference_type === 'transfer_request'
            && (int) $projection->reservation_reference_id === $requestId;
    }

    /*
    |--------------------------------------------------------------------------
    | Validation helpers
    |--------------------------------------------------------------------------
    */

    protected function validateCreate(Branch $fromBranch, Branch $toBranch, array $garmentIds): void
    {
        if ($fromBranch->id === $toBranch->id) {
            throw ValidationException::withMessages([
                'branches' => __('From and to branches must be different.'),
            ]);
        }

        if (empty($garmentIds)) {
            throw ValidationException::withMessages([
                'garments' => __('At least one garment is required for a transfer request.'),
            ]);
        }
    }

    /**
     * Load and validate each garment: must be available AND at the from-branch.
     *
     * This is the fast pre-transaction pass (clear error messages before any
     * lock is taken). The authoritative version runs inside the transaction
     * under the row locks.
     *
     * @return array<int, Garment>
     */
    protected function loadAndValidateGarments(array $garmentIds, Branch $fromBranch): array
    {
        $garmentIds = array_map('intval', array_unique($garmentIds));
        $garments = Garment::whereIn('id', $garmentIds)->get()->keyBy('id');

        $resolved = [];
        foreach ($garmentIds as $id) {
            $garment = $garments->get($id);
            if (! $garment) {
                throw ValidationException::withMessages([
                    'garments' => __('Garment :id not found.', ['id' => $id]),
                ]);
            }

            // Session 7.2 (decision 16): the frozen copy is named on the
            // pre-transaction pass too — the same refusal either side of the lock.
            if (! $garment->isAvailable()) {
                throw ValidationException::withMessages([
                    'garments' => FrozenGarmentRefusal::copy($garment, 'a transfer request')
                        ?? __('Garment :barcode is not available for transfer (current status: :status).', [
                            'barcode' => $garment->barcode,
                            'status' => $garment->current_status,
                        ]),
                ]);
            }

            if ((int) $garment->current_branch_id !== $fromBranch->id) {
                throw ValidationException::withMessages([
                    'garments' => __('Garment :barcode is not at the source branch.', ['barcode' => $garment->barcode]),
                ]);
            }

            $resolved[] = $garment;
        }

        return $resolved;
    }

    /*
    |--------------------------------------------------------------------------
    | Authorization
    |--------------------------------------------------------------------------
    */

    protected function authorize(string $action, User $user, Branch $fromBranch): void
    {
        // Delegates to the TransferRequestPolicy via $user->can().
        // For create, the policy checks transfer.request.create.
        if (! $user->can('create', TransferRequest::class)) {
            throw new AuthorizationException(__('You do not have permission to create a transfer request.'));
        }

        // Branch scope (Security §5.2, Session 3.11 hardening): the requester
        // must belong to the SOURCE branch — a supervisor at B1 cannot request
        // a transfer of garments held at B2. Admin is exempt (main branch HQ).
        if (! $user->hasRole('main_branch_admin')
            && (int) $user->assigned_branch_id !== (int) $fromBranch->id) {
            throw new AuthorizationException(__('You can only request transfers from your own branch.'));
        }
    }

    protected function authorizeApprove(TransferRequest $request, User $user): void
    {
        if (! $user->can('approve', $request)) {
            throw new AuthorizationException(__('You do not have permission to approve this transfer request.'));
        }
    }

    protected function authorizeDispatch(TransferRequest $request, User $user): void
    {
        if (! $user->can('dispatch', $request)) {
            throw new AuthorizationException(__('You do not have permission to dispatch this transfer request.'));
        }
    }

    protected function authorizeReceive(TransferRequest $request, User $user): void
    {
        if (! $user->can('receive', $request)) {
            throw new AuthorizationException(__('You do not have permission to receive this transfer request.'));
        }
    }
}
