<?php

namespace App\Modules\Transfers\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Identity\Models\User;
use App\Modules\StockCount\Events\TransferDiscrepancyResolved;
use App\Modules\Transfers\Models\TransferDiscrepancy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * TransferDiscrepancyService — the documentation-first disposition (ADR-034's
 * record): the investigate/resolve pair on the pre-carried columns — the Phase 3 hand-off closed (docs/25
 * §Session 7.6 deliverable 3; docs/26 §4.7 crux G; decision 8): WF-7's
 * receive-time discrepancy rows (`open` since Phase 3) get their
 * investigation and their disposition — DOCUMENTATION-FIRST.
 *
 * The principle: the ORIGINAL missing_garment_ids / excess_garment_ids
 * are written ONCE at receive and NEVER mutated — by the investigation or
 * by the resolution. The garments' own states already reflect the facts
 * (the shortage garments went `missing` at receive — Phase 3's writer;
 * the excess garments were received `available`). The resolution does not
 * move, restore or dispose anything: the admin's per-garment decisions
 * (7.4's count-line adjustments, 7.5's recovery/write-off, 7.6's
 * misplaced corrections) are the STOCK actions, linked from the
 * resolution notes by their adjustment ids; this service records the
 * DECISION ABOUT THE DOCUMENT.
 *
 * investigate  — supervisor+ of the RECEIVING branch (the policy; the
 *                admin any) — `open` → `investigating`, investigated_by/at
 *                stamped; the notes are mandatory (the investigation IS
 *                notes — documentation-first) and live on the audit trail
 *                (the schema carries no investigation-notes column, crux
 *                G: no new columns beyond the decision/notes surface).
 * resolve      — the Main Branch Admin ONLY (the disposition authority):
 *                `investigating|open` → `resolved` (a resolve from `open`
 *                is allowed — the admin may skip the investigation
 *                ceremony), resolved_by/at, the decision vocabulary
 *                found_here|found_elsewhere|written_off|no_action (the
 *                000103 CHECK is the structural backstop) + the mandatory
 *                notes carrying the per-garment pointers. Once-only: a
 *                resolved discrepancy is closed history — never
 *                re-resolved (the append-only documentation discipline).
 *
 * Audits INSIDE the transactions (`transfer.discrepancy.investigate` /
 * `.resolve`, category `transfers` — the pre-carried prefix map, pinned by
 * StockCountAuditMappingTest); `TransferDiscrepancyResolved` AFTER the
 * resolve commits only (ADR-021). State-machine and vocabulary refusals
 * are ValidationException with named keys (the Transfers module's own
 * convention — the 7.8 queue renders them inline); the policy refusals
 * are AuthorizationException (the TransferService convention).
 */
class TransferDiscrepancyService
{
    /**
     * WF-21/decision 8 — the receiving branch's supervisor opens the
     * investigation: `open` → `investigating`, investigated_by/at.
     *
     * @throws AuthorizationException not the receiving branch's supervisor+ / not the admin
     * @throws ValidationException blank notes / the row is already investigating or resolved
     */
    public function investigate(TransferDiscrepancy $discrepancy, User $supervisor, string $notes): TransferDiscrepancy
    {
        if (! $supervisor->can('investigate', $discrepancy)) {
            throw new AuthorizationException(__('You do not have permission to investigate this transfer discrepancy.'));
        }

        $notes = trim($notes);

        if ($notes === '') {
            throw ValidationException::withMessages([
                'notes' => __('An investigation requires notes — the documentation-first disposition (WF-21, decision 8) records what was checked and what was found.'),
            ]);
        }

        $row = DB::transaction(function () use ($discrepancy, $supervisor, $notes) {
            // The row lock serializes concurrent investigations; the state
            // is re-read under it.
            $locked = TransferDiscrepancy::whereKey($discrepancy->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== TransferDiscrepancy::STATUS_OPEN) {
                throw ValidationException::withMessages([
                    'status' => __('Transfer discrepancy #:id is ":status" — only an OPEN discrepancy opens an investigation; a resolved row is closed history (decision 8).', [
                        'id' => $locked->id, 'status' => $locked->status,
                    ]),
                ]);
            }

            $locked->update([
                'status' => TransferDiscrepancy::STATUS_INVESTIGATING,
                'investigated_by' => $supervisor->id,
                'investigated_at' => now(),
            ]);

            // Audit INSIDE the transaction (ADR-021) — category `transfers`
            // (the pre-carried prefix map; the transfer.discrepancy.*
            // prefix sits BEFORE the generic transfer. prefix).
            event(new AuditableEvent('transfer.discrepancy.investigate', [
                'category' => 'transfers',
                'reference_type' => 'transfer_discrepancy',
                'reference_id' => $locked->id,
                'new_values' => [
                    'decision' => 'investigating',
                    'discrepancy_id' => $locked->id,
                    'transfer_request_id' => (int) $locked->transfer_request_id,
                    'discrepancy_type' => $locked->discrepancy_type,
                    'missing_garment_ids' => $locked->missing_garment_ids,
                    'excess_garment_ids' => $locked->excess_garment_ids,
                    'investigated_by' => $supervisor->id,
                    'status' => TransferDiscrepancy::STATUS_INVESTIGATING,
                    'notes' => $notes,
                ],
                'reason' => $notes,
                'user_id' => $supervisor->id,
                'branch_id' => $locked->transferRequest?->to_branch_id,
            ]));

            return $locked;
        });

        return $row->fresh();
    }

    /**
     * The admin's disposition — `investigating|open` → `resolved`, the
     * decision vocabulary + the mandatory notes (the per-garment pointers:
     * which adjustments — 7.4/7.5/7.6 — settled which garments). The
     * garment lists are NEVER touched; nothing moves.
     *
     * @param  string  $decision  found_here | found_elsewhere | written_off | no_action
     *
     * @throws AuthorizationException not the Main Branch Admin / not the receiving branch's authority
     * @throws ValidationException unknown decision / blank notes / the row is already resolved
     */
    public function resolve(TransferDiscrepancy $discrepancy, User $admin, string $decision, string $notes): TransferDiscrepancy
    {
        if (! $admin->can('resolve', $discrepancy)) {
            throw new AuthorizationException(__('You do not have permission to resolve this transfer discrepancy — the disposition is the Main Branch Admin\'s.'));
        }

        $decision = strtolower(trim($decision));

        if (! in_array($decision, TransferDiscrepancy::DECISIONS, true)) {
            throw ValidationException::withMessages([
                'decision' => __('Unknown disposition ":decision" — the vocabulary is found_here | found_elsewhere | written_off | no_action (decision 8).', [
                    'decision' => $decision,
                ]),
            ]);
        }

        $notes = trim($notes);

        if ($notes === '') {
            throw ValidationException::withMessages([
                'notes' => __('A resolution requires notes — the per-garment pointers (the adjustment ids that settled each garment) live here; nothing moves silently (decision 8).'),
            ]);
        }

        $row = DB::transaction(function () use ($discrepancy, $admin, $decision, $notes) {
            $locked = TransferDiscrepancy::whereKey($discrepancy->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === TransferDiscrepancy::STATUS_RESOLVED) {
                throw ValidationException::withMessages([
                    'status' => __('Transfer discrepancy #:id is already resolved — a resolution is ONCE-only; the row is closed history (decision 8).', [
                        'id' => $locked->id,
                    ]),
                ]);
            }

            // The lists are read for the AUDIT only — never written; the
            // pre-resolution status is captured from the locked row (never
            // from the passed-in model, which may be stale).
            $missingIds = $locked->missing_garment_ids;
            $fromStatus = $locked->status;

            $locked->update([
                'status' => TransferDiscrepancy::STATUS_RESOLVED,
                'resolved_by' => $admin->id,
                'resolved_at' => now(),
                'resolution_decision' => $decision,
                'resolution_notes' => $notes,
            ]);

            // Audit INSIDE the transaction (ADR-021).
            event(new AuditableEvent('transfer.discrepancy.resolve', [
                'category' => 'transfers',
                'reference_type' => 'transfer_discrepancy',
                'reference_id' => $locked->id,
                'new_values' => [
                    'decision' => $decision,
                    'discrepancy_id' => $locked->id,
                    'transfer_request_id' => (int) $locked->transfer_request_id,
                    'discrepancy_type' => $locked->discrepancy_type,
                    'missing_garment_ids' => $missingIds,
                    'excess_garment_ids' => $locked->excess_garment_ids,
                    'resolved_by' => $admin->id,
                    'from_status' => $fromStatus,
                    'status' => TransferDiscrepancy::STATUS_RESOLVED,
                    'resolution_notes' => $notes,
                ],
                'reason' => $notes,
                'user_id' => $admin->id,
                'branch_id' => $locked->transferRequest?->to_branch_id,
            ]));

            return $locked;
        });

        // Domain event AFTER the commit only (ADR-021).
        event(new TransferDiscrepancyResolved(
            discrepancyId: (int) $row->id,
            transferRequestId: (int) $row->transfer_request_id,
            resolvedBy: (int) $admin->id,
            decision: $decision,
        ));

        return $row->fresh();
    }
}
