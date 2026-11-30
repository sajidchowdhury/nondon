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
     * implemented workflow (stock counts, adjustments — Phases 7–8) and
     * stays unrestricted until its owning phase defines its rules.
     *
     * Sources: every caller in app/ (ReceivingService, SaleService,
     * TransferService, DamageService, ReturnService) + the garment status
     * machine in doc 03 §3.5 / doc 04 WF-3/WF-6/WF-7/WF-10/WF-12.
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

        // WF-7: receive/missing act on in-transit garments only.
        InventoryMovement::TYPE_TRANSFER_RECEIVE => [Garment::STATUS_IN_TRANSIT],
        InventoryMovement::TYPE_MISSING_REPORT => [Garment::STATUS_IN_TRANSIT],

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
        // existing clearance stock (bulk clearance campaigns are Phase 7).
        // The `is_clearance` flag is written by THIS service as a
        // context-driven field of the clearance_mark movement — the guard
        // allow-list constraint (GarmentWriterGuardTest green with NO
        // allow-list change; docs/19 §Session 5.3 deliverable 2).
        InventoryMovement::TYPE_CLEARANCE_MARK => [Garment::STATUS_UNDER_INSPECTION, Garment::STATUS_DAMAGED],

        // WF-12 step 5 (Phase 5, Session 5.3): the disposal outcome —
        // `damaged|under_inspection → disposed` (DamageService::
        // decideDisposition). TERMINAL: `disposed` appears in NO
        // from-status list anywhere in this map — a disposed garment can
        // never re-enter any workflow (the terminality test pins it).
        InventoryMovement::TYPE_DISPOSAL => [Garment::STATUS_DAMAGED, Garment::STATUS_UNDER_INSPECTION],
    ];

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
        // Unknown-type guard FIRST (Session R2, docs/16): a movement type
        // outside InventoryMovement::TYPES is a programmer error, not a
        // business rule violation — reject it loudly instead of silently
        // writing a meaningless ledger row and a no-op projection update.
        // Known-but-ungoverned types (Phases 5–8, see ALLOWED_FROM_STATUSES)
        // continue to pass until their owning phase maps them.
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
            InventoryMovement::TYPE_STOCK_COUNT_RELEASE => Garment::STATUS_AVAILABLE,
            default => $garment->current_status,
        };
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
     */
    protected function updateProjection(Garment $garment, InventoryMovement $movement, array $context): void
    {
        GarmentCurrentStock::updateOrCreate(
            ['garment_id' => $garment->id],
            [
                'current_status' => $garment->current_status,
                'current_branch_id' => $garment->current_branch_id,
                'current_location_id' => $garment->current_location_id,
                'reservation_reference_type' => $movement->movement_type === InventoryMovement::TYPE_RESERVATION
                    ? ($context['reference_type'] ?? null) : null,
                'reservation_reference_id' => $movement->movement_type === InventoryMovement::TYPE_RESERVATION
                    ? ($context['reference_id'] ?? null) : null,
                'last_movement_id' => $movement->id,
                'updated_at' => now(),
            ]
        );
    }

    /**
     * Get the full movement history for a garment.
     */
    public function getHistory(Garment $garment): Collection
    {
        return InventoryMovement::forGarment($garment->id)
            ->with(['fromBranch', 'toBranch', 'performedBy'])
            ->orderBy('performed_at', 'asc')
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
