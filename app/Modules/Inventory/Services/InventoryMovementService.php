<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\GarmentCurrentStock;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Organization\Models\Branch;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class InventoryMovementService
{
    /*
     * The garment status state machine (Session 3.12.9).
     *
     * For each movement type governed by an IMPLEMENTED workflow, this maps
     * the garment from-statuses the movement may legally start from. A
     * movement whose type is absent from the map is NOT yet governed by any
     * implemented workflow and stays unrestricted until its owning phase
     * defines its rules — after Session 7.1 exactly ONE known type remains
     * ungoverned: `sale_offline` (the Phase 8 offline-POS sync; every
     * Phase 7 type was governed by Session 7.1, docs/25 §3.7 decision 11).
     *
     * Sources: every caller in app/ (ReceivingService, SaleService,
     * TransferService, DamageService, ReturnService; from Phase 7 the
     * stock-control flows registered here by Session 7.1 — the count's
     * freeze/release/missing lines and the admin's adjustment/recovery
     * decisions, StockCountService 7.2-7.4 / StockAdjustmentService
     * 7.4-7.6) + the garment status machine in doc 03 §3.5 / doc 04
     * WF-3/WF-6/WF-7/WF-10/WF-12/WF-17/WF-19/WF-20/WF-21.
     */
    protected const ALLOWED_FROM_STATUSES = [
        // Garments are created 'available' by GarmentIdentityService; the
        // receipt movement is recorded afterwards (available → available).
        InventoryMovement::TYPE_GOODS_RECEIPT => [Garment::STATUS_AVAILABLE],

        // POS sells available or clearance stock (Garment::canBeSold()).
        InventoryMovement::TYPE_SALE => [Garment::STATUS_AVAILABLE, Garment::STATUS_CLEARANCE],

        // WF-6: implicit reservation reserves available stock only.
        InventoryMovement::TYPE_RESERVATION => [Garment::STATUS_AVAILABLE],
        InventoryMovement::TYPE_RESERVATION_RELEASE => [Garment::STATUS_RESERVED],

        // WF-7: dispatch moves reserved → in_transit.
        InventoryMovement::TYPE_TRANSFER_DISPATCH => [Garment::STATUS_RESERVED],

        // The instant-dispatch challan flow's mistake-escape (owner request,
        // 2026-12-28): a cancelled in-transit transfer returns its goods to
        // the SOURCE branch's sellable stock. The ONLY legal from-status is
        // in_transit — the transfer path (TransferService::cancelInTransit)
        // is the sole writer, and the to_branch stays the dispatch's origin,
        // so the ledger reads dispatch → undo symmetrically.
        InventoryMovement::TYPE_TRANSFER_CANCEL => [Garment::STATUS_IN_TRANSIT],

        // WF-7: receive/missing act on in-transit garments only — the
        // TRANSFER path (TransferService, Phase 3). Session 7.1 (docs/25
        // §3.7 decision 11) WIDENS missing_report to the stock-control
        // paths below: the count's submission applies its reasoned missing
        // lines from the SELLABLE and FROZEN statuses (a present garment
        // the counter could not find is missing the moment the count says
        // so), and the misplaced report files a garment from any sellable
        // or frozen state. The union is pinned by the drift guard in
        // tests/Feature/StockCount/MovementRegistryTest.php — the transfer
        // path keeps its in_transit membership unchanged.
        InventoryMovement::TYPE_TRANSFER_RECEIVE => [Garment::STATUS_IN_TRANSIT],
        InventoryMovement::TYPE_MISSING_REPORT => [
            Garment::STATUS_IN_TRANSIT,   // WF-7 transfer shortage (Phase 3)
            Garment::STATUS_AVAILABLE,    // WF-17 submission / WF-21 misplaced (Session 7.1)
            Garment::STATUS_CLEARANCE,    // Session 7.1 widening
            Garment::STATUS_FROZEN,       // a frozen garment the count cannot find (Session 7.1)
        ],

        // WF-12 step 1 (Phase 5, Session 5.2 — the roadmap's mandatory
        // registration rule, docs/11 §Phase 5): floor damage reports AND
        // clearance-stock damage reports. POS sells clearance stock, so a
        // clearance garment is damage-reportable too — both from-statuses
        // collapse to `damaged` (the immediate sale block). Reserved/sold/
        // in-transit garments are NOT damage-reportable: a reserved garment
        // belongs to a transfer, a sold garment belongs to a customer —
        // defective SOLD garments arrive through the returns workflow's
        // composition (Session 5.4: return_from_customer restores, then the
        // damage report blocks again — two governed movements, never one
        // custom transition).
        //
        // Session 5.3 widening (docs/19 §Session 5.3 deliverable 2 — the
        // supplier-rejection loop is this session's workflow): a garment
        // already `returned_to_supplier` that the supplier REJECTS re-enters
        // the blocked damaged-stock holding state through DamageService::
        // recordSupplierRejection() — the ONLY writer of this transition
        // (reportDamage still starts from REPORTABLE_STATUSES alone:
        // available|clearance; a fresh report on a supplier-returned garment
        // is not the rejection loop's business). The map is the union of the
        // two entry paths; the union contract is pinned by the drift guard
        // in tests/Feature/Damage/DamageReportTest.php.
        InventoryMovement::TYPE_DAMAGE_REPORT => [
            Garment::STATUS_AVAILABLE,
            Garment::STATUS_CLEARANCE,
            Garment::STATUS_RETURNED_TO_SUPPLIER,
        ],

        // WF-12 step 4 (Phase 5, Session 5.3): Main-Branch custody
        // confirmation — `damaged → under_inspection`, `to_branch = Main
        // Branch` (DamageService::startInspection; the reporter branch's
        // responsibility ends here). A garment can only be taken into
        // custody from `damaged` — anything else never travelled the
        // damage-report path.
        InventoryMovement::TYPE_INSPECTION_START => [Garment::STATUS_DAMAGED],

        // WF-12 step 5 (Phase 5, Session 5.3): the REPAIR outcome ONLY —
        // `under_inspection → available`, back to sellable stock at Main
        // Branch (DamageService::decideDisposition). Every OTHER outcome has
        // its own dedicated movement type below; a repair decision on a
        // garment still `damaged` (custody not taken) is impossible — repair
        // happens after Main Branch physically inspected the garment.
        InventoryMovement::TYPE_INSPECTION_COMPLETE => [Garment::STATUS_UNDER_INSPECTION],

        // WF-10 step 5 (Phase 5, Session 5.4): the customer-return restore —
        // `sold → available`, restock at the ORIGINAL selling branch
        // (ReturnService::completePhysicalReturn). The only legal from-status
        // is `sold`: a garment being returned is with the customer. The
        // restore fires at COMPLETION only — a pending/rejected return never
        // touches stock (docs/19 §3.7 decisions 11 + 14). Defective items
        // compose TWO governed movements (this restore, then the immediate
        // damage report re-blocks) — never one custom `sold → damaged`
        // transition (§3.7 decision 2). The projection's
        // reservation_reference_* clearing on this movement is harmless by
        // construction (sold garments are never reserved) and asserted by
        // test (§3.7 decision 1 note, docs/20 §5.2).
        InventoryMovement::TYPE_RETURN_FROM_CUSTOMER => [Garment::STATUS_SOLD],

        // WF-12 step 5 (Phase 5, Session 5.3): the supplier-return outcome —
        // `damaged|under_inspection → returned_to_supplier`, referenced to
        // the damage report (DamageService::decideDisposition). Legal from
        // BOTH custody states: the admin may decide the supplier return
        // after inspection (under_inspection, at Main) or directly from the
        // routed report while the garment is still `damaged` at the
        // reporting branch (the report row IS the routing document — no
        // custody requirement for a garment leaving to an external party).
        InventoryMovement::TYPE_RETURN_TO_SUPPLIER => [Garment::STATUS_DAMAGED, Garment::STATUS_UNDER_INSPECTION],

        // WF-12 step 5 (Phase 5, Session 5.3): the clearance outcome —
        // `under_inspection|damaged → clearance` (DamageService::
        // decideDisposition). Same dual-custody reasoning as
        // return_to_supplier. NOTE: an already-`clearance` garment is NOT a
        // legal from-status — clearance marking is the disposition's act,
        // applied once to a damaged-flow garment, never a re-mark of
        // existing clearance stock. The `is_clearance` flag is written by
        // THIS service as a context-driven field of the clearance_mark
        // movement — the guard allow-list constraint (GarmentWriterGuardTest
        // green with NO allow-list change; docs/19 §Session 5.3 deliverable 2).
        // Session 7.1 (docs/25 §3.7 decision 17): the "bulk clearance
        // campaigns are Phase 7" note was RE-DEFERRED — a bulk clearance
        // campaign is a pricing/catalog campaign, not a stock-control
        // workflow; the per-garment damaged-stock marking from Phase 5
        // stays the ONLY clearance_mark writer until the Phase 9/10
        // planning surface claims it (honest deferral with a paper trail —
        // the roadmap anchor in docs/11 Phase 9/10).
        InventoryMovement::TYPE_CLEARANCE_MARK => [Garment::STATUS_UNDER_INSPECTION, Garment::STATUS_DAMAGED],

        // WF-12 step 5 (Phase 5, Session 5.3): the disposal outcome —
        // `damaged|under_inspection → disposed` (DamageService::
        // decideDisposition). TERMINAL: `disposed` appears in NO
        // from-status list anywhere in this map — a disposed garment can
        // never re-enter any workflow (the terminality test pins it).
        InventoryMovement::TYPE_DISPOSAL => [Garment::STATUS_DAMAGED, Garment::STATUS_UNDER_INSPECTION],

        /*
         * ─── Session 7.1 (docs/25 §3.7 decision 11): the stock-control
         * ─── types. Four previously ungoverned types become governed; the
         * ─── full transition battery (every legal from-status proven, every
         * ─── illegal one refused with zero side effects) lives in
         * ─── tests/Feature/StockCount/MovementRegistryTest.php.
         */

        // WF-18 (Session 7.1; the freeze flow is 7.2): the count freeze —
        // `available|clearance → frozen` (docs/25 §3.7 decision 1). Only
        // the SELLABLE in-scope garments freeze (decision 2): a `reserved`
        // garment belongs to a transfer and is never touched (in-flight
        // transactions complete or are abandoned — they surface as wrong_
        // status lines at count time); a POS sale racing the freeze loses
        // (55P03 → the frozen copy) or wins before the lock (then the
        // garment is `sold`, not in the freezable set).
        InventoryMovement::TYPE_STOCK_COUNT_FREEZE => [
            Garment::STATUS_AVAILABLE,
            Garment::STATUS_CLEARANCE,
        ],

        // WF-17 step 6 (Session 7.1; the release flow is 7.4): the count
        // release — `frozen → available|clearance` (decision 1). The ONLY
        // legal from-status is `frozen`: a garment being released is held
        // by THIS count's freeze. The TARGET is context-driven —
        // determineToStatus reads the line's recorded expected_status
        // (releaseTarget(): available|clearance ONLY — a release may not
        // smuggle a garment into any other status; the StockCountException::
        // releaseTargetInvalid mirror).
        InventoryMovement::TYPE_STOCK_COUNT_RELEASE => [Garment::STATUS_FROZEN],

        // WF-19 (Session 7.1; the decision flow is 7.4): the admin's
        // approved correction — from the statuses a count can legitimately
        // propose a correction for (docs/25 §3.7 decision 4): the sellable
        // pair (a status_change to clearance or back, a location_change,
        // a write_off of shrunken stock), `missing` (a location correction
        // — "found in the back room" — before a recovery is filed) and
        // `damaged` (a wrong_status correction that does not ride the
        // damage flow). `to_status` comes from context, validated by the
        // flow against the adjustment type's legal targets (7.4). RESERVED/
        // sold/in-transit/returned_to_supplier are NOT correctable here:
        // a reserved garment belongs to a transfer, a sold one to a
        // customer, an in-transit one to WF-7, a supplier-returned one to
        // the Phase 5 loop.
        InventoryMovement::TYPE_STOCK_ADJUSTMENT => [
            Garment::STATUS_AVAILABLE,
            Garment::STATUS_CLEARANCE,
            Garment::STATUS_MISSING,
            Garment::STATUS_DAMAGED,
        ],

        // WF-20 step 4 (Session 7.1; the recovery flow is 7.5): the
        // admin-approved recovery — `missing → available`, to_branch =
        // where the garment was found (docs/25 §3.7 decision 6). The ONLY
        // legal from-status is `missing`: a recovered garment was reported
        // missing (a count submission or a transfer shortage wrote the
        // missing_report); the recovery's `restore` adjustment references
        // that movement via missing_movement_id — the ledger shows BOTH
        // rows forever, nothing deleted or overwritten.
        InventoryMovement::TYPE_RECOVERY => [Garment::STATUS_MISSING],
    ];

    /**
     * Read-only access to the registry's from-set for a governed type —
     * the Phase 7 flows pre-validate a garment's status against the SAME
     * table the state machine will enforce under the lock (Session 7.4: the
     * submission's missing lines and the admin's adjustments refuse by NAME
     * before any lock when the garment is outside the set; the authoritative
     * check remains assertTransitionAllowed() inside record()). A type with
     * no entry (ungoverned) allows any from-status, exactly as record()
     * does.
     */
    public function allowsFrom(string $movementType, string $status): bool
    {
        $allowed = self::ALLOWED_FROM_STATUSES[$movementType] ?? null;

        return $allowed === null || in_array($status, $allowed, true);
    }

    /**
     * Record a new inventory movement.
     *
     * This is the primary — and ONLY — sanctioned path for mutating garment
     * state (ADR-020, docs/10): it atomically records the append-only ledger
     * row, updates the garment, syncs the GarmentCurrentStock projection, and
     * emits the audit event.
     *
     * CALLER OBLIGATIONS (ADR-020 §2 — implemented by SaleService and
     * TransferService; enforced by tests/Unit/Architecture/GarmentWriterGuardTest):
     * 1. Call this INSIDE your own DB::transaction().
     * 2. BEFORE calling, acquire SELECT ... FOR UPDATE on every garment row
     *    you are about to mutate, and lock multi-garment sets in ascending
     *    garments.id order (deadlock freedom).
     * 3. Re-validate availability/saleability AFTER the lock is acquired —
     *    a pre-check outside the transaction is only a UX optimization,
     *    never authoritative.
     *
     * This method itself performs NO locking — it is called under the
     * caller's lock. Garment creation is the sole unlocked write (rows do
     * not exist yet and cannot be contended) and belongs to
     * GarmentIdentityService.
     *
     * It performs the following atomically within a transaction:
     * 1. Validates the garment's current status against the movement's
     *    state-machine rules (rejected movements never write anything)
     * 2. Creates a new movement record (append-only)
     * 3. Captures from_status/to_status and from_branch/to_branch automatically
     * 4. Updates the garment's current_status and current_branch_id
     * 5. Updates the GarmentCurrentStock projection
     * 6. Dispatches InventoryMovementRecorded event for audit
     *
     * @param  string  $movementType  One of InventoryMovement::TYPES
     * @param  array  $context  {
     *                          - to_branch_id: int|null
     *                          - to_location_id: int|null
     *                          - reference_type: string|null
     *                          - reference_id: int|null
     *                          - notes: string|null
     *                          - performed_by: int|null (defaults to authenticated user)
     *                          }
     *
     * @throws InvalidArgumentException when $movementType is not a known
     *                                  InventoryMovement::TYPES value — unknown types are never
     *                                  silently accepted (docs/16 §Session R2)
     * @throws ValidationException when the garment's current status may not
     *                             legally undergo this movement
     */
    public function record(Garment $garment, string $movementType, array $context = []): InventoryMovement
    {
        // State-machine guard FIRST (Session R2, docs/16): a movement type
        // outside InventoryMovement::TYPES is a programmer error, not a
        // business rule violation — reject it loudly instead of silently
        // writing a meaningless ledger row and a no-op projection update.
        // Known-but-ungoverned types continue to pass until their owning
        // phase maps them — after Session 7.1 exactly ONE remains:
        // `sale_offline` (the Phase 8 offline-POS sync).
        $this->assertKnownType($movementType);

        // State-machine guard — an invalid transition never writes a
        // movement row, never touches the garment, and never audits.
        $this->assertTransitionAllowed($movementType, $garment);

        // Capture current state as "from" values
        $fromStatus = $garment->current_status;
        $fromBranchId = $garment->current_branch_id;
        $fromLocationId = $garment->current_location_id;

        // Determine "to" values
        $toBranchId = $context['to_branch_id'] ?? $fromBranchId;
        $toLocationId = $context['to_location_id'] ?? $fromLocationId;
        $toStatus = $this->determineToStatus($movementType, $garment, $context);

        return DB::transaction(function () use (
            $garment, $movementType, $fromStatus, $fromBranchId, $fromLocationId,
            $toBranchId, $toLocationId, $toStatus, $context
        ) {
            // Create the movement record (append-only)
            $movement = InventoryMovement::create([
                'garment_id' => $garment->id,
                'movement_type' => $movementType,
                'from_branch_id' => $fromBranchId,
                'to_branch_id' => $toBranchId,
                'from_location_id' => $fromLocationId,
                'to_location_id' => $toLocationId,
                'from_status' => $fromStatus,
                'to_status' => $toStatus,
                'reference_type' => $context['reference_type'] ?? null,
                'reference_id' => $context['reference_id'] ?? null,
                'performed_by' => $context['performed_by'] ?? Auth::id(),
                'performed_at' => now(),
                'notes' => $context['notes'] ?? null,
            ]);

            // Update the garment's current state. The clearance_mark
            // movement ALSO flips `is_clearance` — written INSIDE this
            // sanctioned service as a context-driven field of the movement
            // (docs/19 §Session 5.3 deliverable 2 / docs/20 §4.4 crux D's
            // allow-list constraint): GarmentWriterGuardTest stays green
            // with NO allow-list change, because the write lives in the one
            // file the guard already sanctions. From commit the garment
            // re-enters the sellable pool as clearance stock (canBeSold()
            // true — POS sells clearance).
            $garmentUpdate = [
                'current_status' => $toStatus,
                'current_branch_id' => $toBranchId,
                'current_location_id' => $toLocationId,
            ];

            if ($movementType === InventoryMovement::TYPE_CLEARANCE_MARK) {
                $garmentUpdate['is_clearance'] = true;
            }

            $garment->update($garmentUpdate);

            // Update the current stock projection
            $this->updateProjection($garment, $movement, $context);

            // Dispatch event for audit logging
            event(new AuditableEvent('inventory.movement', [
                'category' => 'inventory',
                'reference_type' => 'garment',
                'reference_id' => $garment->id,
                'previous_values' => [
                    'status' => $fromStatus,
                    'branch_id' => $fromBranchId,
                ],
                'new_values' => [
                    'status' => $toStatus,
                    'branch_id' => $toBranchId,
                    'movement_type' => $movementType,
                ],
                'reason' => $context['notes'] ?? null,
            ]));

            return $movement;
        });
    }

    /**
     * Reject movement types that are not defined in InventoryMovement::TYPES.
     *
     * Types WITH an ALLOWED_FROM_STATUSES entry are governed by an
     * implemented workflow (state machine applies). Types WITHOUT one are
     * known-but-ungoverned (Phase 5–8 forward declarations) and pass the
     * state machine — but a type that is not even KNOWN (typo, future
     * developer passing an arbitrary string) is rejected here: writing an
     * unknown type would produce a ledger row the state machine cannot
     * reason about and a projection update that means nothing.
     */
    protected function assertKnownType(string $movementType): void
    {
        if (! in_array($movementType, InventoryMovement::TYPES, true)) {
            throw new InvalidArgumentException(
                __('Unknown inventory movement type ":type". Valid types: :types.', [
                    'type' => $movementType,
                    'types' => implode(', ', InventoryMovement::TYPES),
                ])
            );
        }
    }

    /**
     * Validate the garment's current status against the movement type's
     * state-machine rules. Types without an entry are not governed by an
     * implemented workflow yet and pass unrestricted.
     *
     * @throws ValidationException on an illegal transition
     */
    protected function assertTransitionAllowed(string $movementType, Garment $garment): void
    {
        $allowed = self::ALLOWED_FROM_STATUSES[$movementType] ?? null;

        if ($allowed === null) {
            return;
        }

        if (! in_array($garment->current_status, $allowed, true)) {
            throw ValidationException::withMessages([
                'movement' => __('Invalid inventory transition: cannot record :type on garment :barcode while in status :status (allowed: :allowed).', [
                    'type' => $movementType,
                    'barcode' => $garment->barcode,
                    'status' => $garment->current_status,
                    'allowed' => implode(', ', $allowed),
                ]),
            ]);
        }
    }

    /**
     * Determine the "to" status based on the movement type.
     */
    protected function determineToStatus(string $movementType, Garment $garment, array $context): string
    {
        return match ($movementType) {
            InventoryMovement::TYPE_GOODS_RECEIPT => Garment::STATUS_AVAILABLE,
            InventoryMovement::TYPE_TRANSFER_DISPATCH => Garment::STATUS_IN_TRANSIT,
            InventoryMovement::TYPE_TRANSFER_RECEIVE => Garment::STATUS_AVAILABLE,
            InventoryMovement::TYPE_TRANSFER_CANCEL => Garment::STATUS_AVAILABLE,
            InventoryMovement::TYPE_RESERVATION => Garment::STATUS_RESERVED,
            InventoryMovement::TYPE_RESERVATION_RELEASE => Garment::STATUS_AVAILABLE,
            InventoryMovement::TYPE_SALE, InventoryMovement::TYPE_SALE_OFFLINE => Garment::STATUS_SOLD,
            InventoryMovement::TYPE_RETURN_FROM_CUSTOMER => Garment::STATUS_AVAILABLE,
            InventoryMovement::TYPE_RETURN_TO_SUPPLIER => Garment::STATUS_RETURNED_TO_SUPPLIER,
            InventoryMovement::TYPE_DAMAGE_REPORT => Garment::STATUS_DAMAGED,
            InventoryMovement::TYPE_INSPECTION_START => Garment::STATUS_UNDER_INSPECTION,
            InventoryMovement::TYPE_INSPECTION_COMPLETE => Garment::STATUS_AVAILABLE,
            InventoryMovement::TYPE_MISSING_REPORT => Garment::STATUS_MISSING,
            InventoryMovement::TYPE_RECOVERY => Garment::STATUS_AVAILABLE,
            InventoryMovement::TYPE_CLEARANCE_MARK => Garment::STATUS_CLEARANCE,
            InventoryMovement::TYPE_DISPOSAL => Garment::STATUS_DISPOSED,
            InventoryMovement::TYPE_STOCK_ADJUSTMENT => $context['to_status'] ?? $garment->current_status,
            InventoryMovement::TYPE_STOCK_COUNT_FREEZE => Garment::STATUS_FROZEN,
            // Session 7.1 (decision 1): the release target is CONTEXT-driven
            // — the count line's recorded expected_status — validated to a
            // SELLABLE status only (releaseTarget below).
            InventoryMovement::TYPE_STOCK_COUNT_RELEASE => $this->releaseTarget($context),
            default => $garment->current_status,
        };
    }

    /**
     * The stock-count release's CONTEXT-driven target (Session 7.1 —
     * docs/25 §3.7 decision 1): the caller passes the count line's recorded
     * expected_status as context['to_status']; the default restores to
     * `available`. A release may not smuggle a garment into any other
     * status — anything outside available|clearance (the SELLABLE pair) is
     * a ValidationException BEFORE any write (the named refusal the 7.4
     * flow surfaces; StockCountException::releaseTargetInvalid is the
     * typed mirror).
     *
     * @throws ValidationException on a non-sellable target
     */
    protected function releaseTarget(array $context): string
    {
        $target = $context['to_status'] ?? Garment::STATUS_AVAILABLE;

        if (! in_array($target, [Garment::STATUS_AVAILABLE, Garment::STATUS_CLEARANCE], true)) {
            throw ValidationException::withMessages([
                'movement' => __('Invalid stock count release target ":target" — a release restores a garment to available or clearance only (docs/25 §3.7 decision 1).', [
                    'target' => $target,
                ]),
            ]);
        }

        return $target;
    }

    /**
     * Update the GarmentCurrentStock projection.
     *
     * Session 3.12.10: the three ->fresh() calls were redundant — record()
     * has already applied the new state to the in-memory garment via
     * $garment->update() BEFORE updateProjection runs, so the instance
     * attributes ARE the committed values. Each fresh() was an extra SELECT
     * per garment per movement (3 extra queries on every bulk receive /
     * dispatch / checkout).
     *
     * Session 7.2 (docs/06 budget): updateOrCreate (SELECT + UPDATE/INSERT)
     * became ONE upsert — `INSERT ... ON CONFLICT (garment_id) DO UPDATE`,
     * garment_id being the projection's primary key. The end state is
     * identical (every column listed in both branches); the per-movement
     * query count drops by one on every sale, transfer, receipt and the
     * 7.2 freeze (1,000 freeze movements = 1,000 fewer round trips). The
     * projection has no model events, so nothing is bypassed; the three-way
     * consistency battery (tests/Feature/Inventory/ProjectionConsistency
     * Test.php) is the safety net.
     */
    protected function updateProjection(Garment $garment, InventoryMovement $movement, array $context): void
    {
        GarmentCurrentStock::upsert(
            [[
                'garment_id' => $garment->id,
                'current_status' => $garment->current_status,
                'current_branch_id' => $garment->current_branch_id,
                'current_location_id' => $garment->current_location_id,
                'reservation_reference_type' => $movement->movement_type === InventoryMovement::TYPE_RESERVATION
                    ? ($context['reference_type'] ?? null) : null,
                'reservation_reference_id' => $movement->movement_type === InventoryMovement::TYPE_RESERVATION
                    ? ($context['reference_id'] ?? null) : null,
                'last_movement_id' => $movement->id,
                'updated_at' => now(),
            ]],
            ['garment_id'],
            [
                'current_status',
                'current_branch_id',
                'current_location_id',
                'reservation_reference_type',
                'reservation_reference_id',
                'last_movement_id',
                'updated_at',
            ],
        );
    }

    /**
     * Get the full movement history for a garment.
     */
    public function getHistory(Garment $garment): Collection
    {
        // performed_at is a whole-second column: movements recorded within the
        // same second (a dispatch and its receive, a sale's two writes) tie on
        // it, so the insertion order breaks the tie — otherwise PostgreSQL
        // hands them back in arbitrary order.
        return InventoryMovement::forGarment($garment->id)
            ->with(['fromBranch', 'toBranch', 'performedBy'])
            ->orderBy('performed_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();
    }

    /**
     * Get recent movements for a branch.
     */
    public function getRecentMovements(Branch $branch, int $limit = 50): Collection
    {
        return InventoryMovement::forBranch($branch->id)
            ->with(['garment', 'performedBy'])
            ->latestFirst()
            ->limit($limit)
            ->get();
    }

    /**
     * Get movements for a specific reference (e.g., a transfer request or sale invoice).
     */
    public function getForReference(string $referenceType, int $referenceId): Collection
    {
        return InventoryMovement::forReference($referenceType, $referenceId)
            ->with(['garment', 'performedBy'])
            ->latestFirst()
            ->get();
    }
}
