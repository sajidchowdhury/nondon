<?php

namespace App\Modules\StockCount\Services;

use App\Modules\Audit\Events\AuditableEvent;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Garment;
use App\Modules\Inventory\Models\InventoryMovement;
use App\Modules\Inventory\Services\InventoryMovementService;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\FiscalYear;
use App\Modules\Organization\Services\FiscalYearService;
use App\Modules\StockCount\Events\GarmentReportedMissing;
use App\Modules\StockCount\Events\StockCountCompleted;
use App\Modules\StockCount\Events\StockCountDecided;
use App\Modules\StockCount\Events\StockCountInitiated;
use App\Modules\StockCount\Events\StockCountSubmitted;
use App\Modules\StockCount\Exceptions\StockCountException;
use App\Modules\StockCount\Models\StockAdjustment;
use App\Modules\StockCount\Models\StockCount;
use App\Modules\StockCount\Models\StockCountLine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * StockCountService — WF-17/WF-18 as a service (docs/25 §Session 7.2).
 *
 * Session 7.2 delivers INITIATION: the scope resolution, the ONE-transaction
 * expected snapshot written from the LOCKED truth, the freeze for the
 * freezable set, the named refusals (an open count already at the branch,
 * an empty scope, a branch mismatch, a closed FY), the audit inside, the
 * event after. The count (7.3), the submission and the release (7.4) are
 * later sessions' methods on this class.
 *
 * THE TRANSACTION (docs/25 §3.7 decision 1 — the phase's biggest single
 * write, budgeted by docs/06 and measured by the budget test):
 *
 *   1. the BRANCH row locks (FOR NO KEY UPDATE) — the one-open-count-per-
 *      branch guard's serialization point. Two concurrent initiates at one
 *      branch serialize here; the second re-checks the guard under the lock
 *      and finds the first's committed count (the named refusal). NO KEY
 *      UPDATE rather than UPDATE: every sale / receipt / transfer at the
 *      branch inserts FK rows that take a FOR KEY SHARE lock on the branch
 *      row — the guard must serialize initiates, not block the branch's
 *      trade for the length of the snapshot;
 *   2. the open-count guard re-runs under that lock (the pre-transaction
 *      check is a fail-fast UX copy — THIS one is authoritative);
 *   3. the in-scope garment ids resolve INSIDE the transaction — full:
 *      every PRESENT-set garment at the branch (decision 2); selective:
 *      the filter ∩ the branch ∩ the PRESENT set — plus the freeze targets
 *      (`full_branch`: every sellable garment at the branch; `selective`:
 *      the in-scope sellables; `none`: nothing);
 *   4. the union locks ascending in chunks of SNAPSHOT_CHUNK — ONE
 *      transaction, deterministic order (ADR-020 lock discipline), so a
 *      POS sale racing the freeze loses cleanly (55P03 → the named frozen
 *      copy) or wins before the lock (the garment is then `sold`, re-read
 *      as such under FOR UPDATE, and gets no line — the snapshot reads the
 *      locked truth, never the pre-read);
 *   5. the lines are written from the LOCKED truth (expected_status /
 *      expected_branch_id / expected_location_id, was_found = false,
 *      discrepancy_type = none) in bulk chunks of SNAPSHOT_CHUNK;
 *   6. the count row is created with the EXACT expected_count (the CNT
 *      number is taken inside the transaction — a rollback burns no serial)
 *      with status in_progress, started_at, freeze_started_at;
 *   7. every freezable target still sellable under the lock gets ONE
 *      `stock_count_freeze` movement through InventoryMovementService::
 *      record() (reference `stock_count` + the count id, performed_by the
 *      initiator, notes = the freeze reason — WF-18 step 3's "reason");
 *      present-but-not-freezable garments (reserved / damaged /
 *      under_inspection / returned_to_supplier) get their line and NO
 *      movement (decision 2 — a reserved garment belongs to its transfer);
 *   8. the `stock_count.initiate` audit lands INSIDE (payload: scope,
 *      expected / frozen / skipped-not-freezable counts).
 *
 * AFTER the commit: StockCountInitiated (ADR-021).
 *
 * THE NOTES are not a docs/03 column on `stock_counts`: they are the freeze
 * movements' ledger notes (WF-18 step 3 "freeze record: initiator, scope,
 * start time, reason") and the initiate audit's reason — the document's
 * freeze record is the count row + its freeze movements.
 *
 * `freeze_type = full_branch` on a `selective` scope is LEGAL (docs/03
 * defines the two vocabularies independently; WF-18 step 2 names "full
 * branch or selective garments" as the freeze scope): the LINES cover the
 * selective subset, the FREEZE covers every sellable garment at the branch.
 * A `selective` freeze on a `full` scope is refused by name (there is no
 * subset to freeze selectively). The 7.4 release drives every frozen
 * garment from the count's `stock_count_freeze` movements (reference
 * `stock_count` + the count id), so a frozen garment with no line releases
 * correctly — recorded here so 7.4 does not re-derive the set from lines.
 */
class StockCountService
{
    /**
     * The EXPECTED set (decision 2): every garment physically at the branch.
     * `disposed` is gone, `missing` already flagged, `sold` belongs to a
     * customer, `frozen` belongs to another open count, `in_transit` is at
     * no branch — none is expected.
     */
    public const PRESENT_STATUSES = [
        Garment::STATUS_AVAILABLE,
        Garment::STATUS_CLEARANCE,
        Garment::STATUS_RESERVED,
        Garment::STATUS_DAMAGED,
        Garment::STATUS_UNDER_INSPECTION,
        Garment::STATUS_RETURNED_TO_SUPPLIER,
    ];

    /**
     * The FREEZABLE set (decision 2): the sellable pair only.
     */
    public const FREEZABLE_STATUSES = [
        Garment::STATUS_AVAILABLE,
        Garment::STATUS_CLEARANCE,
    ];

    /**
     * The lock-read and line-insert batch size (docs/26 §5.2 — 500 per
     * batch inside the single lock transaction).
     */
    public const SNAPSHOT_CHUNK = 500;

    /**
     * The freeze's per-garment QUERY cost model — pinned by the 1,000-garment
     * budget test (docs/06). Every frozen garment costs exactly five
     * queries through InventoryMovementService::record(): the movement
     * INSERT, the garment UPDATE, the garment.update audit INSERT (the
     * Auditable trait), the projection UPSERT (7.2 — one query, was two)
     * and the inventory.movement audit INSERT. The lines are bulk-inserted
     * (two queries per 1,000). A per-garment re-read (a fresh(), a
     * lock-per-line, an N+1) breaks this number and the test.
     */
    public const FREEZE_QUERIES_PER_GARMENT = 5;

    /**
     * The selective filter's accepted keys (docs/25 §Session 7.2 —
     * products / sizes / garment_ids; the three lists are OR-ed, then
     * intersected with the branch and the PRESENT set).
     */
    public const SCOPE_FILTER_KEYS = ['products', 'sizes', 'garment_ids'];

    public function __construct(
        protected StockCountNumberService $numbers,
        protected FiscalYearService $fiscalYears,
        protected InventoryMovementService $movements,
    ) {}

    /**
     * WF-17 steps 1-2 + WF-18 — initiate a count at a branch: the expected
     * snapshot from the locked truth, the freeze for the freezable set.
     *
     * Every validation runs BEFORE the transaction where it can (fail fast,
     * zero rows); the open-count guard and the garment truths are re-read
     * under their locks inside it (the authoritative copies).
     *
     * @param  array{products?: int|int[], sizes?: int|int[], garment_ids?: int|int[]}|null  $scopeFilter  required for a selective scope; ignored (stored null) for a full scope
     *
     * @throws StockCountException every named refusal (unauthorized / not_your_branch / invalid_scope / invalid_freeze_type / open_count_exists / empty_scope / no_active_fiscal_year)
     * @throws ValidationException the closed-FY refusal (StockCountNumberService — the sales/EXP precedent)
     */
    public function initiate(
        User $supervisor,
        Branch $branch,
        string $scopeType,
        ?array $scopeFilter,
        string $freezeType,
        ?string $notes = null,
    ): StockCount {
        // ── Authority + validations BEFORE the transaction ───────────────
        $this->authorize($supervisor, $branch, $freezeType);
        $this->assertVocabulary($scopeType, $freezeType);

        $filter = $scopeType === StockCount::SCOPE_SELECTIVE
            ? $this->normalizeScopeFilter($scopeFilter)
            : $this->emptyFilter();

        if ($scopeType === StockCount::SCOPE_SELECTIVE && $this->filterIsEmpty($filter)) {
            throw StockCountException::emptyScope();
        }

        // The fail-fast copy of the guard; the authoritative one runs under
        // the branch lock inside the transaction.
        $this->assertNoOpenCount($branch);

        $fiscalYear = $this->activeFiscalYear();

        $notes = trim((string) $notes);
        $notes = $notes === '' ? null : $notes;

        $count = DB::transaction(function () use ($supervisor, $branch, $scopeType, $filter, $freezeType, $notes, $fiscalYear) {
            // 1. Serialize initiates at this branch (see the class docblock
            //    for the FOR NO KEY UPDATE choice).
            Branch::whereKey($branch->id)->lock('for no key update')->firstOrFail();

            // 2. The authoritative open-count guard, under the lock.
            $this->assertNoOpenCount($branch);

            // 3. Resolve the scope + the freeze targets inside the transaction.
            $scopeIds = $this->scopeGarmentIds($branch, $scopeType, $filter);

            if ($scopeIds === []) {
                throw StockCountException::emptyScope();
            }

            $freezeIds = $this->freezeGarmentIds($branch, $scopeType, $freezeType, $scopeIds);

            $lockIds = array_values(array_unique(array_merge($scopeIds, $freezeIds)));
            sort($lockIds);

            $scopeSet = array_fill_keys($scopeIds, true);
            $freezeSet = array_fill_keys($freezeIds, true);

            // 4. Lock ascending in chunks and read the EXPECTED side from
            //    the locked truth. A garment that left the PRESENT set
            //    between the resolve and the lock (a sale that won the
            //    race) is re-read as such here — no line, no freeze.
            $lines = [];
            $toFreeze = [];
            $skippedNotFreezable = 0;
            $now = now();
            $freezing = $freezeType !== StockCount::FREEZE_NONE;

            foreach (array_chunk($lockIds, self::SNAPSHOT_CHUNK) as $chunk) {
                $garments = Garment::query()
                    ->whereIn('id', $chunk)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($garments as $garment) {
                    $isPresent = in_array($garment->current_status, self::PRESENT_STATUSES, true)
                        && (int) $garment->current_branch_id === (int) $branch->id;
                    $inScope = isset($scopeSet[$garment->id]) && $isPresent;
                    $freezable = in_array($garment->current_status, self::FREEZABLE_STATUSES, true)
                        && (int) $garment->current_branch_id === (int) $branch->id;

                    if ($inScope) {
                        $lines[] = [
                            'stock_count_id' => null, // filled once the count row exists
                            'garment_id' => $garment->id,
                            'expected_status' => $garment->current_status,
                            'expected_branch_id' => $garment->current_branch_id,
                            'expected_location_id' => $garment->current_location_id,
                            'physical_status' => null,
                            'physical_location_id' => null,
                            'was_found' => false,
                            'discrepancy_type' => StockCountLine::DISCREPANCY_NONE,
                            'reason' => null,
                            'evidence_path' => null,
                            'created_at' => $now,
                        ];

                        if ($freezing && ! $freezable) {
                            $skippedNotFreezable++;
                        }
                    }

                    if (isset($freezeSet[$garment->id]) && $freezable) {
                        $toFreeze[] = $garment;
                    }
                }
            }

            if ($lines === []) {
                throw StockCountException::emptyScope();
            }

            // 5. The count row — the number inside the transaction (a
            //    rollback burns no serial); the EXACT expected count from
            //    the locked truth.
            $number = $this->numbers->generateNextCountNumber($fiscalYear);

            $count = StockCount::create([
                'count_number' => $number,
                'branch_id' => $branch->id,
                'scope_type' => $scopeType,
                'scope_filter' => $scopeType === StockCount::SCOPE_SELECTIVE ? $filter : null,
                'freeze_type' => $freezeType,
                'freeze_started_at' => $freezing ? $now : null,
                'freeze_released_at' => null,
                'expected_count' => count($lines),
                'physical_count' => 0,
                'discrepancy_count' => 0,
                'status' => StockCount::STATUS_IN_PROGRESS,
                'initiated_by' => $supervisor->id,
                'started_at' => $now,
                'created_at' => $now,
            ]);

            // 6. The lines, in bulk chunks.
            foreach (array_chunk($lines, self::SNAPSHOT_CHUNK) as $chunk) {
                $rows = array_map(function (array $line) use ($count) {
                    $line['stock_count_id'] = $count->id;

                    return $line;
                }, $chunk);

                StockCountLine::insert($rows);
            }

            // 7. The freeze — one governed movement per freezable target.
            $frozen = 0;

            foreach ($toFreeze as $garment) {
                $this->movements->record(
                    $garment,
                    InventoryMovement::TYPE_STOCK_COUNT_FREEZE,
                    [
                        'reference_type' => StockCountNumberService::DOC_TYPE,
                        'reference_id' => $count->id,
                        'performed_by' => $supervisor->id,
                        'notes' => $notes,
                    ],
                );
                $frozen++;
            }

            // 8. Audit INSIDE the transaction (category stock_count — the
            //    Phase 1 preset; reference stock_count + the id).
            event(new AuditableEvent('stock_count.initiate', [
                'category' => 'stock_count',
                'reference_type' => StockCountNumberService::DOC_TYPE,
                'reference_id' => $count->id,
                'new_values' => [
                    'count_number' => $number,
                    'branch_id' => $branch->id,
                    'scope_type' => $scopeType,
                    'scope_filter' => $count->scope_filter,
                    'freeze_type' => $freezeType,
                    'fiscal_year_id' => $fiscalYear->id,
                    'expected_count' => count($lines),
                    'frozen_count' => $frozen,
                    'skipped_not_freezable_count' => $skippedNotFreezable,
                    'status' => StockCount::STATUS_IN_PROGRESS,
                ],
                'reason' => $notes,
                'user_id' => $supervisor->id,
                'branch_id' => $branch->id,
            ]));

            return $count;
        });

        // Domain event AFTER the commit only (ADR-021).
        event(new StockCountInitiated(
            countId: (int) $count->id,
            branchId: (int) $branch->id,
            scopeType: $scopeType,
            freezeType: $freezeType,
            initiatedBy: (int) $supervisor->id,
        ));

        return $count->fresh();
    }

    /*
    |--------------------------------------------------------------------------
    | WF-17 steps 3-4 — the physical count + the completion (Session 7.3)
    |--------------------------------------------------------------------------
    */

    /**
     * WF-17 step 3 — record one scan as a finding.
     *
     * Authority: `stock_count.count` + the own-branch/channel rule (ALL
     * FIVE roles count — the policy). The count must be `in_progress`
     * (the named state refusal). The lookup resolves a barcode (the indexed
     * `garments_barcode_unique` path — the docs/06 budget), a garment id,
     * or a fiscal-year serial (unique PER FISCAL YEAR — ambiguous across
     * years is refused by name); no match is refused by name. Both
     * refusals land BEFORE the transaction — zero side effects.
     *
     * THE TRANSACTION: the COUNT row locks first (a scan and the completion
     * serialize — a scan that arrives after the completion is refused by
     * status, never written under a `counted` document), then the GARMENT
     * row (the physical side is read from a locked truth — a concurrent
     * status change cannot interleave), then:
     *   - the garment HAS a line (the snapshot expected it) → was_found =
     *     true, physical_status = the garment's current status, the stated
     *     physical location, and the LIVE discrepancy preview; a re-scan
     *     UPDATES the same line (UNIQUE(stock_count_id, garment_id) is the
     *     structural backstop);
     *   - the garment has NO line → an `unexpected` line (expected_* NULL,
     *     was_found = true, the physical side) — another branch's garment
     *     (the WF-21 report hangs off the count sheet in 7.6) or a
     *     non-present status; created exactly once, re-scans update it.
     * Audit `stock_count.count` INSIDE (payload: the line + the live
     * discrepancy type). NO domain event per scan — a count may carry
     * thousands; the completion carries the summary.
     *
     * The count still changes NO balance: a scan writes the sheet only.
     *
     * @param  string  $barcodeOrId  barcode | garment id | fiscal-year serial
     * @param  int|null  $physicalLocationId  where the counter found it; NULL = not stated (the wrong_location derivation then relies on the branch comparison only)
     *
     * @throws StockCountException unauthorized / not_your_branch / not_in_status / garment_not_found / ambiguous_lookup
     */
    public function recordFinding(StockCount $count, string $barcodeOrId, User $counter, ?int $physicalLocationId = null): StockCountLine
    {
        $this->authorizeCount($counter, $count, 'recording a count finding');

        $resolved = $this->resolveGarment($barcodeOrId);

        $line = DB::transaction(function () use ($count, $resolved, $counter, $physicalLocationId) {
            $lockedCount = StockCount::whereKey($count->id)->lockForUpdate()->firstOrFail();
            $this->assertInStatus($lockedCount, [StockCount::STATUS_IN_PROGRESS]);

            $garment = Garment::whereKey($resolved->id)->lockForUpdate()->firstOrFail();

            $line = StockCountLine::where('stock_count_id', $lockedCount->id)
                ->where('garment_id', $garment->id)
                ->first();

            if ($line === null) {
                $line = StockCountLine::create([
                    'stock_count_id' => $lockedCount->id,
                    'garment_id' => $garment->id,
                    'expected_status' => null,
                    'expected_branch_id' => null,
                    'expected_location_id' => null,
                    'physical_status' => $garment->current_status,
                    'physical_location_id' => $physicalLocationId,
                    'was_found' => true,
                    'discrepancy_type' => StockCountLine::DISCREPANCY_UNEXPECTED,
                    'created_at' => now(),
                ]);
            } else {
                // The physical side is set on the model FIRST, then the live
                // preview is derived from the NEW physical truth, then saved.
                $line->was_found = true;
                $line->physical_status = $garment->current_status;
                $line->physical_location_id = $physicalLocationId;
                $line->discrepancy_type = $this->deriveFoundDiscrepancy($line, $garment, $lockedCount->isFrozen());
                $line->save();
            }

            // Audit INSIDE the transaction (category stock_count — the Phase
            // 1 preset; reference stock_count + the id).
            event(new AuditableEvent('stock_count.count', [
                'category' => 'stock_count',
                'reference_type' => StockCountNumberService::DOC_TYPE,
                'reference_id' => $lockedCount->id,
                'new_values' => [
                    'stock_count_line_id' => $line->id,
                    'garment_id' => $garment->id,
                    'barcode' => $garment->barcode,
                    'expected' => $line->expected_status !== null,
                    'was_found' => true,
                    'physical_status' => $garment->current_status,
                    'physical_location_id' => $physicalLocationId,
                    'discrepancy_type' => $line->fresh()->discrepancy_type,
                ],
                'user_id' => $counter->id,
                'branch_id' => $lockedCount->branch_id,
            ]));

            return $line->fresh();
        });

        return $line;
    }

    /**
     * WF-17 step 4 — complete the count: `in_progress` → `counted`.
     *
     * Authority: `stock_count.count` + the branch rule (counting STAFF mark
     * the count complete — WF-17 step 4a "Staff marks count as complete";
     * the supervisor's review gate is the SUBMISSION, 7.4). The count row
     * locks (the status re-verified under it — a scan racing the completion
     * serializes on the same row). Every line's FINAL discrepancy_type is
     * derived ONCE here from the final state — the garment's CURRENT
     * status/branch at completion against the line's expectation:
     *   missing        — an expected line the counter did not find;
     *   unexpected     — a line with no expectation (found, never expected);
     *   wrong_location — found elsewhere (the stated physical location ≠ the
     *                    expected one, or the garment's current branch ≠ its
     *                    expected branch);
     *   wrong_status   — found, right place, but the garment's current
     *                    status ≠ its expected status (a reserved garment
     *                    dispatched mid-count is the canonical case).
     * Precedence: unexpected → wrong_location → wrong_status (WF-17 step
     * 4's listing order) — a line carries ONE type. `physical_count` = the
     * found lines (unexpected included — physical may exceed expected),
     * `discrepancy_count` = the non-none lines; `completed_at`,
     * `counted_by`. The derived facts are written ONCE, here — the scan's
     * live preview is never the record. Audit `stock_count.complete` inside;
     * `StockCountCompleted` after the commit. The count still changes NO
     * balance (the projection untouched).
     *
     * @throws StockCountException unauthorized / not_your_branch / not_in_status
     */
    public function complete(StockCount $count, User $actor): StockCount
    {
        $this->authorizeCount($actor, $count, 'completing a stock count');

        $count = DB::transaction(function () use ($count, $actor) {
            $locked = StockCount::whereKey($count->id)->lockForUpdate()->firstOrFail();
            $this->assertInStatus($locked, [StockCount::STATUS_IN_PROGRESS]);

            $found = 0;
            $byType = array_fill_keys(StockCountLine::DISCREPANCY_TYPES, 0);
            $ownFreeze = $locked->isFrozen();

            // Chunked, garments batch-loaded per chunk (one query per 500
            // lines — no per-line re-read), only CHANGED rows written.
            StockCountLine::where('stock_count_id', $locked->id)
                ->chunkById(self::SNAPSHOT_CHUNK, function ($lines) use (&$found, &$byType, $ownFreeze) {
                    $garments = Garment::query()
                        ->whereIn('id', $lines->pluck('garment_id')->filter()->map(fn ($id) => (int) $id)->all())
                        ->get()
                        ->keyBy('id');

                    $updates = [];

                    foreach ($lines as $line) {
                        $type = $this->deriveFinalDiscrepancy($line, $garments->get($line->garment_id), $ownFreeze);

                        if ((bool) $line->was_found) {
                            $found++;
                        }
                        $byType[$type] = ($byType[$type] ?? 0) + 1;

                        if ($type !== $line->discrepancy_type) {
                            $updates[$type][] = $line->id;
                        }
                    }

                    foreach ($updates as $type => $ids) {
                        StockCountLine::whereIn('id', $ids)->update(['discrepancy_type' => $type]);
                    }
                });

            // Every type was seeded at zero — the non-none lines are the discrepancy count.
            $discrepancyCount = array_sum($byType) - $byType[StockCountLine::DISCREPANCY_NONE];

            $locked->update([
                'status' => StockCount::STATUS_COUNTED,
                'physical_count' => $found,
                'discrepancy_count' => $discrepancyCount,
                'completed_at' => now(),
                'counted_by' => $actor->id,
            ]);

            event(new AuditableEvent('stock_count.complete', [
                'category' => 'stock_count',
                'reference_type' => StockCountNumberService::DOC_TYPE,
                'reference_id' => $locked->id,
                'new_values' => [
                    'count_number' => $locked->count_number,
                    'branch_id' => $locked->branch_id,
                    'expected_count' => $locked->expected_count,
                    'physical_count' => $found,
                    'discrepancy_count' => $discrepancyCount,
                    'missing' => $byType[StockCountLine::DISCREPANCY_MISSING],
                    'unexpected' => $byType[StockCountLine::DISCREPANCY_UNEXPECTED],
                    'wrong_location' => $byType[StockCountLine::DISCREPANCY_WRONG_LOCATION],
                    'wrong_status' => $byType[StockCountLine::DISCREPANCY_WRONG_STATUS],
                    'none' => $byType[StockCountLine::DISCREPANCY_NONE],
                    'status' => StockCount::STATUS_COUNTED,
                ],
                'user_id' => $actor->id,
                'branch_id' => $locked->branch_id,
            ]));

            return $locked;
        });

        // Domain event AFTER the commit only (ADR-021).
        event(new StockCountCompleted(
            countId: (int) $count->id,
            branchId: (int) $count->branch_id,
            expectedCount: (int) $count->expected_count,
            physicalCount: (int) $count->physical_count,
            discrepancyCount: (int) $count->discrepancy_count,
        ));

        return $count->fresh();
    }

    /*
    |--------------------------------------------------------------------------
    | WF-17 steps 5-6, the WF-18 release + the cancellation (Session 7.4)
    |--------------------------------------------------------------------------
    */

    /**
     * WF-17 step 5 — the supervisor's reasoned submission: `counted` →
     * `submitted`.
     *
     * Authority: `stock_count.submit` + the own-branch/channel rule (the
     * supervisor reviews and verifies — the count's `verified_by` is the
     * submitting supervisor; the admin's decision is finalize()).
     *
     * EVERY discrepancy line carries a NON-BLANK reason (WF-17 step 5b) —
     * the named refusal names the count, the number of undecided lines and
     * the first undecided line/garment. Evidence is optional per line and
     * stored on the PRIVATE disk (the 6.5 pattern: validated against the
     * config bounds, content-guessed type, deleted again if the
     * transaction fails).
     *
     * THE MISSING LINES APPLIED (docs/25 §3.7 decision 3): each `missing`
     * line's garment gets ONE `missing_report` movement under its lock
     * (ascending id order) INSIDE THIS TRANSACTION — the status tells the
     * truth the moment the supervisor says so (a phantom sellable garment
     * between count and approval is the alternative the decision rejects).
     * A `missing` line whose garment is outside the registry's from-set
     * (sold or moved under a `none`-freeze count) refuses the whole
     * submission by name — nothing written.
     *
     * Audit `stock_count.submit` INSIDE; `GarmentReportedMissing` per
     * applied line and `StockCountSubmitted` AFTER the commit.
     *
     * @param  array<int, string>  $reasons  line id → reason (every discrepant line)
     * @param  array<int, UploadedFile>  $evidence  line id → optional evidence (discrepant lines only; other keys are ignored)
     *
     * @throws StockCountException unauthorized / not_your_branch / not_in_status / undecided_lines / missing_line_unappliable / evidence_rejected
     */
    public function submit(StockCount $count, User $supervisor, array $reasons, array $evidence = []): StockCount
    {
        if (! $supervisor->can('stock_count.submit')) {
            throw StockCountException::unauthorized($supervisor, 'stock_count.submit', 'submitting a stock count');
        }

        if (! $supervisor->can('submit', $count)) {
            throw StockCountException::notYourBranch($supervisor, $count->branch);
        }

        // Evidence is validated + stored BEFORE the transaction, for the
        // discrepant lines only (the count is `counted` — its lines are
        // final); deleted again if the booking fails (no orphan).
        $discrepantIds = StockCountLine::where('stock_count_id', $count->id)
            ->where('discrepancy_type', '<>', StockCountLine::DISCREPANCY_NONE)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $stored = $this->storeEvidenceFiles($evidence, $count, $discrepantIds);

        try {
            [$reported, $reasoned, $evidenceCount] = DB::transaction(function () use ($count, $supervisor, $reasons, $stored) {
                $locked = StockCount::whereKey($count->id)->lockForUpdate()->firstOrFail();
                $this->assertInStatus($locked, [StockCount::STATUS_COUNTED]);

                $discrepant = StockCountLine::where('stock_count_id', $locked->id)
                    ->where('discrepancy_type', '<>', StockCountLine::DISCREPANCY_NONE)
                    ->orderBy('id')
                    ->get();

                // 1. The mandatory reason per discrepancy (WF-17 step 5b).
                $undecided = [];

                foreach ($discrepant as $line) {
                    if (trim((string) ($reasons[$line->id] ?? '')) === '') {
                        $undecided[] = "line #{$line->id} (garment ".($line->garment?->barcode ?? '#'.$line->garment_id).") — {$line->discrepancy_type}";
                    }
                }

                if ($undecided !== []) {
                    throw StockCountException::undecidedLines($locked->count_number, count($undecided), $undecided[0]);
                }

                // 2. THE MISSING LINES: lock their garments ascending and
                //    re-validate against the registry's from-set.
                $missingLines = $discrepant->where('discrepancy_type', StockCountLine::DISCREPANCY_MISSING)->sortBy('garment_id');
                $missingIds = $missingLines->pluck('garment_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

                $garments = $missingIds === []
                    ? collect()
                    : Garment::query()->whereIn('id', $missingIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                foreach ($missingLines as $line) {
                    $garment = $garments->get((int) $line->garment_id);

                    if ($garment === null
                        || ! $this->movements->allowsFrom(InventoryMovement::TYPE_MISSING_REPORT, $garment->current_status)) {
                        throw StockCountException::missingLineUnappliable(
                            (int) $line->id,
                            $garment?->barcode ?? ('#'.$line->garment_id),
                            $garment?->current_status ?? 'missing row'
                        );
                    }
                }

                // 3. The reasons + evidence land on the lines.
                $evidenceCount = 0;

                foreach ($discrepant as $line) {
                    $path = $stored[$line->id] ?? null;
                    $line->update(['reason' => trim((string) $reasons[$line->id]), 'evidence_path' => $path]);

                    if ($path !== null) {
                        $evidenceCount++;
                    }
                }

                // 4. The missing reports — one governed movement per line,
                //    ascending garment order, referenced to the count.
                $reported = [];

                foreach ($missingLines as $line) {
                    $movement = $this->movements->record(
                        $garments->get((int) $line->garment_id),
                        InventoryMovement::TYPE_MISSING_REPORT,
                        [
                            'reference_type' => StockCountNumberService::DOC_TYPE,
                            'reference_id' => $locked->id,
                            'performed_by' => $supervisor->id,
                            'notes' => __('Missing at count :number: :reason', [
                                'number' => $locked->count_number,
                                'reason' => trim((string) $reasons[$line->id]),
                            ]),
                        ],
                    );

                    $reported[] = [(int) $line->garment_id, (int) $movement->id];
                }

                // 5. The document.
                $now = now();
                $locked->update([
                    'status' => StockCount::STATUS_SUBMITTED,
                    'submitted_at' => $now,
                    'verified_by' => $supervisor->id,
                ]);

                // 6. Audit INSIDE the transaction.
                event(new AuditableEvent('stock_count.submit', [
                    'category' => 'stock_count',
                    'reference_type' => StockCountNumberService::DOC_TYPE,
                    'reference_id' => $locked->id,
                    'new_values' => [
                        'count_number' => $locked->count_number,
                        'branch_id' => $locked->branch_id,
                        'discrepancy_count' => $discrepant->count(),
                        'reasoned_count' => $discrepant->count(),
                        'missing_applied_count' => count($reported),
                        'evidence_count' => $evidenceCount,
                        'status' => StockCount::STATUS_SUBMITTED,
                    ],
                    'user_id' => $supervisor->id,
                    'branch_id' => $locked->branch_id,
                ]));

                return [$reported, $discrepant->count(), $evidenceCount];
            });
        } catch (Throwable $e) {
            foreach ($stored as $path) {
                Storage::disk(self::EVIDENCE_DISK)->delete($path);
            }

            throw $e;
        }

        // Domain events AFTER the commit only (ADR-021).
        foreach ($reported as [$garmentId]) {
            event(new GarmentReportedMissing(
                garmentId: $garmentId,
                branchId: (int) $count->branch_id,
                reportedBy: (int) $supervisor->id,
                stockCountId: (int) $count->id,
            ));
        }

        event(new StockCountSubmitted(
            countId: (int) $count->id,
            branchId: (int) $count->branch_id,
            submittedBy: (int) $supervisor->id,
            discrepancyCount: (int) $reasoned,
        ));

        return $count->fresh();
    }

    /**
     * WF-17 step 6 — the admin's whole-count decision on a SUBMITTED count:
     * `submitted` → `approved` (every discrepancy line DECIDED — an
     * adjustment row, approved or rejected, per non-none line) or
     * `rejected` (the admin's mandatory reason; the already-applied missing
     * flags STAY — they are facts the supervisor attested; the admin's
     * rejection is of the count's handling, not of the shelf).
     *
     * THE FREEZE RELEASE (decision 1, WF-18 step 5) on BOTH decisions: the
     * count's `stock_count_freeze` movements drive it (not the lines — a
     * full-branch freeze on a selective scope froze garments without lines);
     * every garment still `frozen` gets ONE `stock_count_release` movement
     * with `to_status` = the freeze's `from_status` (available|clearance —
     * the pre-freeze status the snapshot recorded) under ascending locks; a
     * garment that went MISSING at submission is not released (its truth
     * stands); a garment already released or adjusted is skipped.
     *
     * Audit `stock_count.approve` / `stock_count.reject` INSIDE;
     * `StockCountDecided` AFTER.
     *
     * @throws StockCountException unauthorized / not_in_status / undecided_lines / invalid_adjustment / reason_required
     */
    public function finalize(StockCount $count, User $admin, string $decision, ?string $note = null): StockCount
    {
        $this->assertAdjustmentAdmin($admin, 'deciding a submitted stock count');

        $decision = strtolower(trim($decision));

        if (! in_array($decision, [self::DECISION_APPROVE, self::DECISION_REJECT], true)) {
            throw StockCountException::invalidAdjustment('the whole-count decision is "approve" or "reject"');
        }

        $note = trim((string) $note);
        $note = $note === '' ? null : $note;

        if ($decision === self::DECISION_REJECT && $note === null) {
            throw StockCountException::reasonRequired('the whole-count rejection — the admin records WHY (WF-17 step 6)');
        }

        [$released, $byDecision] = DB::transaction(function () use ($count, $admin, $decision, $note) {
            $locked = StockCount::whereKey($count->id)->lockForUpdate()->firstOrFail();
            $this->assertInStatus($locked, [StockCount::STATUS_SUBMITTED]);

            $byDecision = [];

            if ($decision === self::DECISION_APPROVE) {
                $decidedLineIds = StockAdjustment::where('stock_count_id', $locked->id)
                    ->whereNotNull('stock_count_line_id')
                    ->pluck('stock_count_line_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $undecided = StockCountLine::where('stock_count_id', $locked->id)
                    ->where('discrepancy_type', '<>', StockCountLine::DISCREPANCY_NONE)
                    ->when($decidedLineIds !== [], fn ($query) => $query->whereNotIn('id', $decidedLineIds))
                    ->orderBy('id')
                    ->get();

                if ($undecided->isNotEmpty()) {
                    throw StockCountException::undecidedLines(
                        $locked->count_number,
                        $undecided->count(),
                        "line #{$undecided->first()->id} (garment ".($undecided->first()->garment?->barcode ?? '#'.$undecided->first()->garment_id).") — {$undecided->first()->discrepancy_type}",
                        'decision'
                    );
                }

                $byDecision = StockAdjustment::where('stock_count_id', $locked->id)
                    ->selectRaw('status, count(*) as total')
                    ->groupBy('status')
                    ->pluck('total', 'status')
                    ->all();
            }

            // THE FREEZE RELEASE — both decisions end the count's hold.
            $released = $this->releaseFreeze($locked, $admin);

            $now = now();
            $freezeReleasedAt = $locked->freeze_started_at !== null && $locked->freeze_released_at === null
                ? $now
                : $locked->freeze_released_at;

            if ($decision === self::DECISION_APPROVE) {
                $locked->update([
                    'status' => StockCount::STATUS_APPROVED,
                    'approved_by' => $admin->id,
                    'approved_at' => $now,
                    'freeze_released_at' => $freezeReleasedAt,
                ]);
            } else {
                $locked->update([
                    'status' => StockCount::STATUS_REJECTED,
                    'rejected_by' => $admin->id,
                    'rejected_at' => $now,
                    'rejection_reason' => $note,
                    'freeze_released_at' => $freezeReleasedAt,
                ]);
            }

            event(new AuditableEvent($decision === self::DECISION_APPROVE ? 'stock_count.approve' : 'stock_count.reject', [
                'category' => 'stock_count',
                'reference_type' => StockCountNumberService::DOC_TYPE,
                'reference_id' => $locked->id,
                'new_values' => [
                    'count_number' => $locked->count_number,
                    'branch_id' => $locked->branch_id,
                    'decision' => $decision,
                    'discrepancy_count' => $locked->discrepancy_count,
                    'adjustments_by_decision' => $byDecision,
                    'released_count' => $released,
                    'missing_kept' => $decision === self::DECISION_REJECT,
                    'status' => $locked->status,
                ],
                'reason' => $note,
                'user_id' => $admin->id,
                'branch_id' => $locked->branch_id,
            ]));

            return [$released, $byDecision];
        });

        event(new StockCountDecided(
            countId: (int) $count->id,
            approved: $decision === self::DECISION_APPROVE,
            decidedBy: (int) $admin->id,
        ));

        return $count->fresh();
    }

    /**
     * The initiator's cancellation BEFORE submission (docs/25 §3.4: a
     * "cancelled" count is `rejected` with the initiator's mandatory
     * reason): `planned|in_progress|counted` → `rejected`; the freeze is
     * released the same way (WF-18 step 5 — a cancelled count releases);
     * the lines are RETAINED (history). The Main Branch Admin may cancel
     * any count too; nobody else.
     *
     * @throws StockCountException reason_required / not_your_count / not_in_status
     */
    public function cancel(StockCount $count, User $actor, string $reason): StockCount
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw StockCountException::reasonRequired("the cancellation of count {$count->count_number}");
        }

        $isAdmin = $actor->can('inventory.adjust.approve');

        if (! $isAdmin && (int) $count->initiated_by !== (int) $actor->id) {
            throw StockCountException::notYourCount($actor, $count->count_number);
        }

        DB::transaction(function () use ($count, $actor, $reason, $isAdmin) {
            $locked = StockCount::whereKey($count->id)->lockForUpdate()->firstOrFail();
            $this->assertInStatus($locked, [StockCount::STATUS_PLANNED, StockCount::STATUS_IN_PROGRESS, StockCount::STATUS_COUNTED]);

            if (! $isAdmin && (int) $locked->initiated_by !== (int) $actor->id) {
                throw StockCountException::notYourCount($actor, $locked->count_number);
            }

            $released = $this->releaseFreeze($locked, $actor);
            $now = now();

            $locked->update([
                'status' => StockCount::STATUS_REJECTED,
                'rejected_by' => $actor->id,
                'rejected_at' => $now,
                'rejection_reason' => $reason,
                'freeze_released_at' => $locked->freeze_started_at !== null && $locked->freeze_released_at === null
                    ? $now
                    : $locked->freeze_released_at,
            ]);

            event(new AuditableEvent('stock_count.reject', [
                'category' => 'stock_count',
                'reference_type' => StockCountNumberService::DOC_TYPE,
                'reference_id' => $locked->id,
                'new_values' => [
                    'count_number' => $locked->count_number,
                    'branch_id' => $locked->branch_id,
                    'cancelled' => true,
                    'cancelled_by_initiator' => (int) $locked->initiated_by === (int) $actor->id,
                    'released_count' => $released,
                    'lines_retained' => StockCountLine::where('stock_count_id', $locked->id)->count(),
                    'status' => StockCount::STATUS_REJECTED,
                ],
                'reason' => $reason,
                'user_id' => $actor->id,
                'branch_id' => $locked->branch_id,
            ]));
        });

        // Domain event AFTER the commit only (ADR-021).
        event(new StockCountDecided(
            countId: (int) $count->id,
            approved: false,
            decidedBy: (int) $actor->id,
        ));

        return $count->fresh();
    }

    /*
    |--------------------------------------------------------------------------
    | Submission / decision helpers
    |--------------------------------------------------------------------------
    */

    /** The private disk count evidence lives on (root storage/app/private — the 6.5 pattern). */
    public const EVIDENCE_DISK = 'local';

    public const DECISION_APPROVE = 'approve';

    public const DECISION_REJECT = 'reject';

    protected function assertAdjustmentAdmin(User $actor, string $action): void
    {
        if (! $actor->can('inventory.adjust.approve')) {
            throw StockCountException::unauthorized($actor, 'inventory.adjust.approve', $action);
        }
    }

    /**
     * The WF-18 release: every still-`frozen` garment of the count gets ONE
     * `stock_count_release` movement back to the freeze's `from_status`,
     * driven from the count's freeze movements (ascending garment locks).
     * Garments that went missing at submission are skipped — their truth
     * stands. Returns the number released.
     */
    protected function releaseFreeze(StockCount $count, User $actor): int
    {
        $freezes = InventoryMovement::query()
            ->where('movement_type', InventoryMovement::TYPE_STOCK_COUNT_FREEZE)
            ->where('reference_type', StockCountNumberService::DOC_TYPE)
            ->where('reference_id', $count->id)
            ->orderBy('garment_id')
            ->get(['id', 'garment_id', 'from_status']);

        if ($freezes->isEmpty()) {
            return 0;
        }

        $garments = Garment::query()
            ->whereIn('id', $freezes->pluck('garment_id')->map(fn ($id) => (int) $id)->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $released = 0;

        foreach ($freezes->sortBy('garment_id') as $freeze) {
            $garment = $garments->get((int) $freeze->garment_id);

            if ($garment === null || $garment->current_status !== Garment::STATUS_FROZEN) {
                continue;
            }

            $this->movements->record(
                $garment,
                InventoryMovement::TYPE_STOCK_COUNT_RELEASE,
                [
                    'to_status' => $freeze->from_status,
                    'reference_type' => StockCountNumberService::DOC_TYPE,
                    'reference_id' => $count->id,
                    'performed_by' => $actor->id,
                    'notes' => __('Release of count :number', ['number' => $count->count_number]),
                ],
            );

            $released++;
        }

        return $released;
    }

    /**
     * Validate + store the per-line evidence on the private disk for the
     * DISCREPANT lines only; a failure deletes everything stored so far.
     *
     * @return array<int, string> line id => stored path
     */
    protected function storeEvidenceFiles(array $evidence, StockCount $count, array $discrepantIds): array
    {
        $stored = [];

        try {
            foreach ($evidence as $lineId => $file) {
                if (! $file instanceof UploadedFile || ! in_array((int) $lineId, $discrepantIds, true)) {
                    continue;
                }

                $stored[(int) $lineId] = $this->storeEvidence($file, $count, (int) $lineId);
            }
        } catch (Throwable $e) {
            foreach ($stored as $path) {
                Storage::disk(self::EVIDENCE_DISK)->delete($path);
            }

            throw $e;
        }

        return $stored;
    }

    /**
     * The 6.5 expense-evidence rules applied to a count line's file: valid
     * upload, within the config ceiling, content-guessed type among the
     * allowed kinds, stored under stock-counts/{count_number}/ on the
     * PRIVATE disk with a line-addressable name.
     *
     * @throws StockCountException evidence_rejected
     */
    protected function storeEvidence(UploadedFile $file, StockCount $count, int $lineId): string
    {
        if (! $file->isValid()) {
            throw StockCountException::evidenceRejected(sprintf('the upload did not complete (error code %d)', $file->getError()));
        }

        $maxKb = (int) config('nondon.stock_counts.evidence_max_kb');
        $sizeKb = (int) ceil($file->getSize() / 1024);

        if ($sizeKb > $maxKb) {
            throw StockCountException::evidenceRejected(sprintf('%d KB exceeds the %d KB ceiling', $sizeKb, $maxKb));
        }

        $allowed = (array) config('nondon.stock_counts.evidence_allowed_extensions', []);
        $extension = strtolower((string) ($file->guessExtension() ?? $file->getClientOriginalExtension()));

        if (! in_array($extension, $allowed, true)) {
            throw StockCountException::evidenceRejected(sprintf('type "%s" is not among %s', $extension, implode(', ', $allowed)));
        }

        try {
            $path = $file->storeAs(
                'stock-counts/'.$count->count_number,
                'line-'.$lineId.'-'.now()->format('His').'.'.$extension,
                self::EVIDENCE_DISK,
            );
        } catch (Throwable $e) {
            throw StockCountException::evidenceRejected($e->getMessage());
        }

        if (! is_string($path) || $path === '') {
            throw StockCountException::evidenceRejected('the disk returned no path');
        }

        return $path;
    }

    /**
     * `stock_count.count` + the own-branch/channel rule (the policy is the
     * branch authority) for every scan-side action.
     */
    protected function authorizeCount(User $actor, StockCount $count, string $action): void
    {
        if (! $actor->can('stock_count.count')) {
            throw StockCountException::unauthorized($actor, 'stock_count.count', $action);
        }

        if (! $actor->can('count', $count)) {
            throw StockCountException::notYourBranch($actor, $count->branch);
        }
    }

    protected function assertInStatus(StockCount $count, array $required): void
    {
        if (! in_array($count->status, $required, true)) {
            throw StockCountException::notInStatus($count->count_number, $count->status, $required);
        }
    }

    /**
     * Resolve a scan to exactly one garment — the docs/06 barcode-lookup
     * budget (< 200 ms) rides on `garments_barcode_unique`:
     *   1. the BARCODE, exact (the indexed path — what a scanner emits);
     *   2. a numeric garment id (the PK path — what the count sheet's
     *      picker may pass);
     *   3. the fiscal-year serial printed on the tag — unique PER FISCAL
     *      YEAR only (docs/03), so a serial carried by garments in more
     *      than one year is AMBIGUOUS and refused by name (the barcode is
     *      the unambiguous key).
     * No match is refused by name.
     *
     * @throws StockCountException garment_not_found / ambiguous_lookup
     */
    protected function resolveGarment(string $barcodeOrId): Garment
    {
        $input = trim($barcodeOrId);

        if ($input === '') {
            throw StockCountException::garmentNotFound($barcodeOrId);
        }

        $garment = Garment::query()->where('barcode', $input)->first();

        if ($garment !== null) {
            return $garment;
        }

        if (ctype_digit($input)) {
            $byId = Garment::query()->find((int) $input);

            if ($byId !== null) {
                return $byId;
            }
        }

        $bySerial = Garment::query()->where('fiscal_year_serial', $input)->orderBy('id')->get();

        if ($bySerial->count() > 1) {
            throw StockCountException::ambiguousLookup($input, $bySerial->count());
        }

        if ($bySerial->count() === 1) {
            return $bySerial->first();
        }

        throw StockCountException::garmentNotFound($input);
    }

    /**
     * The LIVE preview of a FOUND line during the count (re-derived ONCE
     * for the record at completion — same rule, final garment state):
     *
     *   unexpected     — no expectation (expected_status NULL);
     *   wrong_status   — the garment's current status ≠ its expected
     *                    status (a reserved garment dispatched mid-count is
     *                    the canonical case: the system believes it is on
     *                    a truck, the counter found it on the shelf). A
     *                    FROZEN garment under THIS count's own freeze is
     *                    NOT a status discrepancy — the freeze is the
     *                    count's own status block (WF-18) and finding it
     *                    frozen is the normal case (the 7.4 release
     *                    restores the pre-freeze status);
     *   wrong_location — found elsewhere: the stated physical location ≠
     *                    the expected one, or the garment's ledger branch
     *                    pointer ≠ its expected branch (a garment received
     *                    at ANOTHER branch mid-count);
     *   none           — found where and as expected.
     *
     * Precedence: status BEFORE location. The plan's literal rule listed
     * location first with the branch-pointer comparison — under it, the
     * plan's own `wrong_status` case (a dispatched garment: the dispatch
     * moves BOTH the status and the branch pointer) would derive
     * `wrong_location`; the system-side status fact is the stronger one
     * and names the admin's correction (7.4), while the stated physical
     * location stays recorded on the line either way. Rule-2 correction
     * recorded in docs/25's execution notes.
     */
    protected function deriveFoundDiscrepancy(StockCountLine $line, ?Garment $garment, bool $ownFreeze = false): string
    {
        if ($line->expected_status === null) {
            return StockCountLine::DISCREPANCY_UNEXPECTED;
        }

        $currentStatus = $garment?->current_status ?? $line->physical_status;

        $statusMatches = $currentStatus === $line->expected_status
            || ($ownFreeze && $currentStatus === Garment::STATUS_FROZEN);

        if (! $statusMatches) {
            return StockCountLine::DISCREPANCY_WRONG_STATUS;
        }

        $wrongLocation = ($line->physical_location_id !== null
            && (int) $line->physical_location_id !== (int) $line->expected_location_id)
            || ($garment !== null && (int) $garment->current_branch_id !== (int) $line->expected_branch_id);

        if ($wrongLocation) {
            return StockCountLine::DISCREPANCY_WRONG_LOCATION;
        }

        return StockCountLine::DISCREPANCY_NONE;
    }

    /**
     * The FINAL type of a line at completion: a not-found EXPECTED line is
     * `missing`; everything else follows the found-line rule with the
     * garment's final state (and the count's own freeze, when it holds one).
     */
    protected function deriveFinalDiscrepancy(StockCountLine $line, ?Garment $garment, bool $ownFreeze): string
    {
        if (! (bool) $line->was_found && $line->expected_status !== null) {
            return StockCountLine::DISCREPANCY_MISSING;
        }

        return $this->deriveFoundDiscrepancy($line, $garment, $ownFreeze);
    }

    /*
    |--------------------------------------------------------------------------
    | Pre-transaction validations
    |--------------------------------------------------------------------------
    */

    /**
     * The initiate token + the own-branch rule (the policy is the branch
     * authority — admin any branch, the online supervisor the channel), and
     * — when a freeze is requested — the freeze token on the same surface.
     */
    protected function authorize(User $actor, Branch $branch, string $freezeType): void
    {
        if (! $actor->can('stock_count.initiate')) {
            throw StockCountException::unauthorized($actor, 'stock_count.initiate', 'initiating a stock count');
        }

        if (! $actor->can('initiate', [StockCount::class, $branch])) {
            throw StockCountException::notYourBranch($actor, $branch);
        }

        if ($freezeType !== StockCount::FREEZE_NONE) {
            if (! $actor->can('stock_count.freeze')) {
                throw StockCountException::unauthorized($actor, 'stock_count.freeze', 'freezing stock for a stock count');
            }

            if (! $actor->can('freeze', [StockCount::class, $branch])) {
                throw StockCountException::notYourBranch($actor, $branch);
            }
        }
    }

    /**
     * The scope / freeze vocabularies + the one cross-rule: a `selective`
     * freeze needs a `selective` scope (a full count's in-scope set is the
     * whole branch — there is no subset to freeze selectively).
     */
    protected function assertVocabulary(string $scopeType, string $freezeType): void
    {
        if (! in_array($scopeType, StockCount::SCOPE_TYPES, true)) {
            throw StockCountException::invalidScope($scopeType);
        }

        if (! in_array($freezeType, StockCount::FREEZE_TYPES, true)) {
            throw StockCountException::invalidFreezeType($freezeType);
        }

        if ($freezeType === StockCount::FREEZE_SELECTIVE && $scopeType !== StockCount::SCOPE_SELECTIVE) {
            throw StockCountException::invalidFreezeType($freezeType);
        }
    }

    /**
     * One OPEN count per branch — the named refusal (docs/25 §3.7 decision
     * 1: the snapshot would otherwise be ambiguous). Called twice per
     * initiate: before the transaction (fail fast) and under the branch
     * lock (authoritative).
     */
    protected function assertNoOpenCount(Branch $branch): void
    {
        $open = StockCount::query()
            ->where('branch_id', $branch->id)
            ->whereIn('status', StockCount::OPEN_STATUSES)
            ->orderBy('id')
            ->first();

        if ($open !== null) {
            throw StockCountException::openCountExists($branch, $open->count_number);
        }
    }

    /**
     * The ACTIVE fiscal year — a count is a "now" document (decision 9).
     * Loaded by the is_active flag rather than the `active` scope so that
     * a closed-but-still-flagged-active year reaches the NAMED closed-FY
     * refusal (StockCountNumberService::assertOpen) instead of a
     * misleading "no active year".
     *
     * @throws StockCountException when no fiscal year is active
     * @throws ValidationException when the active year is closed
     */
    protected function activeFiscalYear(): FiscalYear
    {
        $fiscalYear = FiscalYear::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->first();

        if ($fiscalYear === null) {
            throw StockCountException::noActiveFiscalYear();
        }

        $this->numbers->assertOpen($fiscalYear);

        return $fiscalYear;
    }

    /*
    |--------------------------------------------------------------------------
    | Scope + freeze resolution
    |--------------------------------------------------------------------------
    */

    /**
     * The normalized three-list filter shape (every value a positive int,
     * deduplicated, sorted; unknown keys dropped; scalars accepted).
     *
     * @return array{products: list<int>, sizes: list<int>, garment_ids: list<int>}
     */
    protected function normalizeScopeFilter(?array $filter): array
    {
        $normalized = $this->emptyFilter();

        foreach (self::SCOPE_FILTER_KEYS as $key) {
            $values = $filter[$key] ?? [];
            $values = is_array($values) ? $values : [$values];

            $ints = [];
            foreach ($values as $value) {
                $int = is_numeric($value) ? (int) $value : 0;
                if ($int > 0) {
                    $ints[$int] = $int;
                }
            }

            $ints = array_values($ints);
            sort($ints);
            $normalized[$key] = $ints;
        }

        return $normalized;
    }

    /**
     * @return array{products: list<int>, sizes: list<int>, garment_ids: list<int>}
     */
    protected function emptyFilter(): array
    {
        return ['products' => [], 'sizes' => [], 'garment_ids' => []];
    }

    /**
     * @param  array{products: list<int>, sizes: list<int>, garment_ids: list<int>}  $filter
     */
    protected function filterIsEmpty(array $filter): bool
    {
        return $filter['products'] === [] && $filter['sizes'] === [] && $filter['garment_ids'] === [];
    }

    /**
     * The in-scope garment ids — the branch ∩ the PRESENT set (full), or
     * that set filtered by products ∪ sizes ∪ garment_ids (selective).
     * Ascending id order (the lock order follows).
     *
     * @param  array{products: list<int>, sizes: list<int>, garment_ids: list<int>}  $filter
     * @return list<int>
     */
    protected function scopeGarmentIds(Branch $branch, string $scopeType, array $filter): array
    {
        $query = Garment::query()
            ->where('current_branch_id', $branch->id)
            ->whereIn('current_status', self::PRESENT_STATUSES);

        if ($scopeType === StockCount::SCOPE_SELECTIVE) {
            $query->where(function (Builder $q) use ($filter) {
                if ($filter['products'] !== []) {
                    $q->orWhereIn('product_id', $filter['products']);
                }
                if ($filter['sizes'] !== []) {
                    $q->orWhereIn('product_size_id', $filter['sizes']);
                }
                if ($filter['garment_ids'] !== []) {
                    $q->orWhereIn('id', $filter['garment_ids']);
                }
            });
        }

        return $query->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * The freeze targets (WF-18 step 2 — "full branch or selective
     * garments"): `none` → nothing; `selective` → the in-scope set (the
     * freezable subset is decided under the lock); `full_branch` → every
     * SELLABLE garment at the branch, whether or not the scope is full.
     *
     * @param  list<int>  $scopeIds
     * @return list<int>
     */
    protected function freezeGarmentIds(Branch $branch, string $scopeType, string $freezeType, array $scopeIds): array
    {
        if ($freezeType === StockCount::FREEZE_NONE) {
            return [];
        }

        if ($freezeType === StockCount::FREEZE_SELECTIVE || $scopeType === StockCount::SCOPE_FULL) {
            return $scopeIds;
        }

        return Garment::query()
            ->where('current_branch_id', $branch->id)
            ->whereIn('current_status', self::FREEZABLE_STATUSES)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
