# Phase 7 — Pre-Implementation Safety Review (Session 7.0 GATE)
## Nondon ERP Development Plan

**Version:** 1.0
**Date:** 27 December 2026
**Executes:** `docs/25-phase-7-session-breakdown.md` §Session 7.0 (the phase's own mandatory gate — the docs/18 / docs/20 / docs/24 pattern carried forward)
**Session:** 7.0 of `docs/25-phase-7-session-breakdown.md` — **no Phase 7 feature code exists in this diff**
**Codebase state reviewed:** `main` @ `657eb25` (the Phase 6 closure commit), working tree clean; zero application/schema/route changes by this session.

**GATE VERDICT: PASS — all five items CHECKED. Session 7.1 may begin.**

---

## 0. Verification Environment (honesty note)

The same sandbox machine that closed Phase 6 (Session 6.9, hours earlier); the portable runtime survived under `/home/z/runtime` and the checkout is the working tree at HEAD `657eb25`. Every result below comes from THIS machine, THIS session, on a freshly migrated database — and from ONE Pest process at a time (the 6.9 harness finding: two concurrent runs race `migrate:fresh` on `nondon_test`; the full-suite log of this review is a single uninterrupted run).

| Step | Result |
|---|---|
| Codebase state | `main = 657eb25` (the Phase 6 closure: roadmap → implementation complete, docs/16 type-share row, status board 6 → DONE), `git status` clean; the closure commits `95ad1b0` (the 6.9 suites) and `657eb25` verified pushed to `origin/main` before any evidence was collected |
| Runtime | PHP 8.4.23 (static-php-cli build, `/home/z/runtime/php/php`), PostgreSQL 17.6.0 (portable server binaries, `/home/z/runtime/pg`) — the identical toolchain that produced every Phase 6 baseline |
| Database | `nondon_test` on 127.0.0.1:5433, `migrate:fresh --env=testing --force` re-ran the full **52-migration** set clean (48 module migrations + 4 in `database/migrations`; Phase 6 added 000094–000099) |
| Per-machine env note (honesty) | `APP_KEY` is supplied via the RUN-TIME ENVIRONMENT ONLY — never written to any committed file (the committed `.env.testing` keeps `APP_KEY=` empty; the docs/24 §0 discipline unchanged) |
| Runner note | `php -d memory_limit=1G vendor/bin/pest` — the same runner-note disclosure docs/20/docs/24 made; the suite exceeds the 128M CLI default |
| Baseline regression | **1,923 passed / 10,919 assertions, 424.13s, exit 0** on the fresh-migrated `nondon_test` — EXACT match with the baseline recorded in `docs/CURRENT-STATUS.md` (the Phase 6 closure at `95ad1b0`/`657eb25`: 1,923/10,919) |
| Pint | 472 files PASS (the Phase 6 final count, unchanged — consistent with a docs-only diff) |
| Boot sanity | `php artisan route:list` renders — **Showing [128] routes** (the Phase 6 final count; Phase 7 adds none until 7.8) |

The suite is the owner's non-negotiable acceptance evidence (docs/25 §2 rules 1/12): "tests pass" means *these* 1,923 tests, run fresh, on PostgreSQL — re-proven before this review, so any failure a Phase 7 session sees later is its own.

---

## 1. Checklist Item 1 — All 16 Phase 7 Anchors Verified Present and Accurate

docs/25 §3.8 lists the inventory; every row was read at HEAD `657eb25` in this session. "Present — accurate" means the quoted text exists at the cited location AND the live schema/code state matches the claim.

| # | Anchor (docs/25 §3.8) | Evidence this session | Status | Consumed by |
|---|---|---|---|---|
| 1 | The ungoverned movement types — "stock counts, adjustments — Phases 7–8 … stays unrestricted until its owning phase defines its rules" | `InventoryMovementService.php` :24-26 read verbatim; the `ALLOWED_FROM_STATUSES` map dumped by reflection at HEAD: **14 governed types; `stock_count_freeze`, `stock_count_release`, `stock_adjustment`, `recovery` ABSENT** (the Phase 7 share); `missing_report => [in_transit]` only | PRESENT — accurate | 7.1 (the registry battery) |
| 2 | The known-but-ungoverned pass-through — "Known-but-ungoverned types (Phases 5–8 …) continue to pass until their owning phase maps them" | `InventoryMovementService.php` :193-195 read verbatim (`assertKnownType()` runs; `assertTransitionAllowed()` passes an unmapped type) | PRESENT — accurate | 7.1 |
| 3 | Bulk clearance campaigns — "bulk clearance campaigns are Phase 7" | `InventoryMovementService.php` :124 read verbatim; the roadmap's Phase 7 tasks contain NO bulk campaign — docs/25 decision 17 RE-DEFERS it (Phase 9/10 planning surface) with the pointer moved in 7.1 | PRESENT — accurate; the deferral recorded, not silently dropped | 7.1 (the pointer) |
| 4 | `determineToStatus()` — the release hard-coded to `available`; `stock_adjustment` already context-driven | `InventoryMovementService.php` :330-352 read verbatim: `TYPE_STOCK_COUNT_RELEASE => Garment::STATUS_AVAILABLE`, `TYPE_STOCK_ADJUSTMENT => $context['to_status'] ?? …`, `TYPE_RECOVERY => STATUS_AVAILABLE`, `TYPE_MISSING_REPORT => STATUS_MISSING` | PRESENT — accurate (the release needs the context correction — decision 1) | 7.1 |
| 5 | The projection migration — "Migrating read paths onto the projection is a deliberate Phase 7 decision (docs/11 Phase 7), gated by the three-way consistency test" | `StockProjectionService.php` :124-127 read verbatim; `getAvailableStockForBranch()` at :131 queries the base table (the R3.2-corrected docblock) | PRESENT — accurate | 7.7 |
| 6 | The transfer discrepancy hand-off (three sites) | `TransferDiscrepancy.php` :13-14, migration 000062 :18, `TransferService.php` :516-519 — all three read verbatim | PRESENT — accurate | 7.6 |
| 7 | The pre-carried resolution columns on `transfer_discrepancies` | migration 000062 :20-23 (`status` default `open`, `investigated_by`, `resolved_by`, `resolution_notes`) + :31 (`idx status`) read verbatim | PRESENT — accurate (Phase 3 built Phase 7's resolution surface) | 7.6 |
| 8 | docs/16 §3 deferred-work rows (the browser migration / `requested_at` / the type registration) | `docs/16` :115, :116, :118 read verbatim (:118 already carries Phase 6's "share NONE, delivered in 6.9") | PRESENT — accurate | 7.1 / 7.7 |
| 9 | The Phase 5 projection hook — "those buckets as additional safety-net assertions" | `docs/19` :767 read verbatim | PRESENT — accurate | 7.7 |
| 10 | The POS frozen copy, pre-carried since Phase 3 | `PointOfSale.php` :462 read verbatim (`STATUS_FROZEN => 'Garment :barcode is frozen for stock count.'`) + :461 (`STATUS_MISSING`) | PRESENT — accurate | 7.2 (the test), 7.8 (the other screens) |
| 11 | The garment statuses + scopes | `Garment.php` :48 (`STATUS_MISSING`), :50 (`STATUS_FROZEN`), :68-69 (`STATUSES`), :84-85 (`NON_SALEABLE_STATUSES`), :211/:216 (the scopes), :277 (`isMissing()`) — all read | PRESENT — accurate (`frozen` already non-saleable) | 7.1 / 7.2 |
| 12 | The movement type constants (five Phase 7 types in `TYPES` since Phase 1) | `InventoryMovement.php` :42-50 read verbatim | PRESENT — accurate | 7.1 |
| 13 | The governed `missing_report` from in_transit (the WF-7 shortage writer) | `TransferService.php` :33, :489 read verbatim (`movementType: TYPE_MISSING_REPORT` for the missing ids) | PRESENT — accurate | 7.1 (the widening), 7.5 (the recovery's starting point) |
| 14 | The docs/11 Phase 7 carry-forward list | `docs/11` §Phase 7 "Carry-forward work from Phase 3 (docs/16 §3)" — three rows read | PRESENT — accurate | 7.7 |
| 15 | The online supervisor's count grants — docs/05 vs the seeder DRIFT | `docs/05` :233-234 ("Initiate stock count / Apply stock count freeze … online supervisor Yes"); the seeder's grants dumped from the SEEDED database at HEAD: `online_supervisor => damage.report, inventory.view.all_branches` — **`stock_count.initiate`/`freeze` ABSENT** (admin + branch supervisor hold them) | PRESENT — the DRIFT is real; docs/25 §3.6 schedules the correction in 7.1 | 7.1 |
| 16 | The docs/03 movement CHECK that does not exist | Live `nondon_test`: `select count(*) from pg_constraint where conrelid='inventory_movements'::regclass` → **7** (pkey + 6 FKs; zero CHECK constraints); migration 000032 contains no CHECK; `InventoryMovement::TYPES` + `assertKnownType()` are the gate | PRESENT — the docs/03 drift recorded (§3.1); Phase 7 adds NO CHECK (a CHECK on a 10⁶-row ledger is a migration risk for zero gain — the service refuses unknown types before any write) | 7.1 (the docblock note) |

**Zero semantic drift** in the sixteen anchors; two documented doc-vs-code facts (the seeder grant drift #15, the missing CHECK #16) — both assigned to 7.1 with the plan's decision recorded.

---

## 2. Checklist Item 2 — Baseline Regression Re-Proven

### 2.1 Full regression (fresh-migrated `nondon_test`, PostgreSQL 17.6)

| Metric | Result | Matches the recorded baseline? |
|---|---|---|
| Tests | **1,923 passed, 0 failed** | EXACT (docs/CURRENT-STATUS: 1,923) |
| Assertions | **10,919** | EXACT (10,919) |
| Duration | 424.13 s | consistent (the 6.9 run: 426.50 s) |
| Database | `migrate:fresh --env=testing --force` → 52 migrations, clean | — |
| Process discipline | ONE Pest process for the whole run (the 6.9 finding applied) | — |

### 2.2 The named suites the phase extends (all inside the full run above)

`ProjectionConsistencyTest` (the three-way oracle 7.7 extends), `GarmentWriterGuardTest` (the 4-entry allow-list 7.1 must leave unchanged), `DamageReportTest` (the from-set union drift guard — the pattern 7.1's registry battery copies), `Phase6IntegrationTest` + `Phase6CrossModuleContentionTest` (the 6.9 close), the eight Phase 6 race suites — the 6.9 consolidation block proves their registration by file and by the 55P03 / exactly-one-winner names; this review re-ran the complete set once.

### 2.3 Style

`./vendor/bin/pint --test` → **PASS, 472 files** (the Phase 6 final count; a docs-only diff cannot change it).

### 2.4 Why this matters for Phase 7 specifically

Phase 7 changes the garment state machine's governed set — the one artifact every POS sale, transfer, return and damage report depends on. A registry mistake (a wrong from-set, a release that turns clearance stock into regular stock) would corrupt stock the whole business sells against. The baseline is re-proven so that the first registry battery failure in 7.1 is unambiguously the registry's, not an inherited one — and the three-way consistency test (projection / ledger / browser) is green TODAY, so 7.7's migration starts from an agreed state.

---

## 3. Checklist Item 3 — The Stock-Chain Fact Base Mechanically Extracted and Pinned

### 3.1 The live-DB garment/movement schema at HEAD (extracted from the fresh-migrated `nondon_test`)

| Fact | Extraction | Result |
|---|---|---|
| `inventory_movements` constraints | `pg_constraint` on the table | **7**: `inventory_movements_pkey` + 6 FKs (garment, from/to branch, from/to location, performed_by). **NO CHECK on `movement_type`** — docs/03 §3.5's 19-value CHECK does not exist in the schema |
| The movement vocabulary | `InventoryMovement::TYPES` + `assertKnownType()` (`InventoryMovementService.php` :190-195) | 19 constants :18-54, every Phase 7 type present; unknown types refused before any write — the vocabulary is app-enforced |
| `garments.current_status` | `information_schema.columns` + `pg_constraint` | `character varying(30) NOT NULL DEFAULT 'available'`; **0 CHECK constraints on `garments`** — the 11-status vocabulary is app-enforced (`Garment::STATUSES`, `NON_SALEABLE_STATUSES`) |
| `garment_current_stock` columns | `information_schema` | `garment_id, current_status, current_branch_id, current_location_id, reservation_reference_type, reservation_reference_id, last_movement_id, updated_at` — the projection carries everything 7.7's aggregate needs (status + branch per garment) |
| Indexes on `garments` / `garment_current_stock` | `pg_indexes` | `garments_barcode_unique`, `idx_garments_status_branch`, `idx_garments_available`, `idx_garments_product_size`, `idx_garments_serial`, `idx_gcs_status_branch` … — the scan lookup (barcode) and the branch/status scans are indexed |
| Stock-control tables | `pg_tables like 'stock_%'` | **`stock_locations` only** — `stock_counts`, `stock_count_lines`, `stock_adjustments` do NOT exist (7.1 creates them) |
| `transfer_discrepancies` resolution columns | migration 000062 :20-23 | pre-carried (anchor 7) |
| Applied migrations | `select count(*) from migrations` | **52** |

### 3.2 The governed-type map (dumped by reflection at HEAD)

```
goods_receipt              => [available]
sale                       => [available, clearance]
reservation                => [available]
reservation_release        => [reserved]
transfer_dispatch          => [reserved]
transfer_receive           => [in_transit]
missing_report             => [in_transit]
damage_report              => [available, clearance, returned_to_supplier]
inspection_start           => [damaged]
inspection_complete        => [under_inspection]
return_from_customer       => [sold]
return_to_supplier         => [damaged, under_inspection]
clearance_mark             => [under_inspection, damaged]
disposal                   => [damaged, under_inspection]
```

Absent (Phase 7's share): `stock_count_freeze`, `stock_count_release`, `stock_adjustment`, `recovery` — they pass ungoverned today (anchor 2). `sale_offline` is Phase 8's and stays absent. docs/25 decision 11 pins the from-sets 7.1 adds and the one widening (`missing_report`).

### 3.3 The garment writer guard + the projection oracle (the pattern Phase 7 extends)

- `GarmentWriterGuardTest`'s allow-list: **4 entries** (`InventoryMovementService`, `GarmentIdentityService`, `StockProjectionService`, the `Garment` model). Phase 7 adds NO entry — every garment write goes through `record()` (docs/25 rule 11).
- `ProjectionConsistencyTest`: three sources (browser aggregate / projection grouped / ledger-derived from each garment's latest movement's `to_status`/`to_branch_id`) per product×size×branch×status; the tracked statuses today are `available / reserved / in_transit` (the Phase 5 buckets `damaged / under_inspection / returned_to_supplier / disposed` were added per docs/19 :767 — 7.7 adds `frozen / missing` + the count operations).

### 3.4 The seeder's stock token bindings (extracted from the seeded database at HEAD)

| Role | Stock-related grants |
|---|---|
| main_branch_admin | `damage.report, damage.verify, damage.disposition, inventory.view.all_branches, inventory.adjust.approve, stock_count.initiate, stock_count.freeze` |
| branch_supervisor | `damage.report, damage.verify, inventory.view.all_branches, stock_count.initiate, stock_count.freeze` |
| salesperson | `damage.report, inventory.view.all_branches` |
| online_team | `damage.report, inventory.view.all_branches` |
| online_supervisor | `damage.report, inventory.view.all_branches` — **NO `stock_count.*`** (docs/05 §4 says Yes → the drift 7.1 corrects) |

All `stock_%` tokens in the database: `stock_count.freeze`, `stock_count.initiate` (two). All `inventory.%` tokens: `inventory.adjust.approve`, `inventory.view.all_branches`. The four NEW tokens docs/25 §3.6 plans (`stock_count.count`, `stock_count.submit`, `garment.missing.report`, `garment.recovery.submit`) exist nowhere yet — 7.1 adds them with the docs/05 amendment.

### 3.5 The number-service registry (the pattern `StockCountNumberService` copies)

Nine services at HEAD: FY 9000000 · Sale 9000001 · Transfer 9000002 · OnlineOrder 9000003 · CourierSettlement 9000004 · RET 9000005 · DMG 9000006 · EXP 9000007 · SPAY 9000008. `stock_counts.count_number` (docs/03 §3.12, VARCHAR(50) UNIQUE) has no service yet — 7.1 adds `CNT` at **9000009** (the next offset; never reuse).

### 3.6 The projection/browser read paths (7.7's migration surface)

`StockProjectionService::getAvailableStockForBranch()` (:131-) groups the base `garments` table (the R3.2-corrected docblock says so); `CrossBranchStockBrowser` aggregates `Garment` rows per product/size/branch with status buckets; the per-garment list reads resolve product/size relations from the base tables. 7.7 moves the aggregates onto `garment_current_stock` (which carries status + branch per garment) and leaves the relations alone.

---

## 4. The Design Cruxes — DECIDED (no "we'll figure it out during implementation")

The binding restatement of docs/25 §3.7 (decisions 1-18); each carries its rejected alternative and lands as an ADR in its implementing session's commit.

### 4.1 Crux A — The freeze is STATUS-based; the release is context-driven (docs/25 §3.7 decision 1; ADR in 7.1/7.2)

Freeze = `stock_count_freeze` movements on the freezable set (`available|clearance → frozen`) inside the ONE snapshot transaction (lock ascending → lines from the locked truth → freeze movements → number → commit). Release = `stock_count_release` movements whose target is the count line's `expected_status` — `determineToStatus(release)` becomes `$context['to_status'] ?? available`, validated to a sellable target (a release may not smuggle a garment into any other status). A POS sale racing the freeze loses (55P03 → the frozen copy) or wins before the lock (then the garment is sold — no line, not frozen). REJECTED: a freeze table / a `frozen_at` flag (docs/03 has neither; the `frozen` status is already refused by `canBeSold()`, by `reservation => [available]`, and by the POS copy since Phase 3); a per-garment freeze table (the count lines already record the expected status).

### 4.2 Crux B — The freezable set vs the expected set (decision 2)

Expected = every PRESENT-set garment at the branch (`available, clearance, reserved, damaged, under_inspection, returned_to_supplier`; `in_transit` excluded); frozen = `available|clearance` only (reserved garments belong to transfers; damaged ones to the damage flow; WF-18's in-progress rule honored by never touching them). Garments that become present during a freeze are not frozen — they surface as `unexpected` (tested, documented). REJECTED: freezing everything present (breaks in-flight transfers); excluding reserved garments from the expected set (a phantom line).

### 4.3 Crux C — The count never changes balances; missing is a STATUS fact at SUBMIT (decision 3)

Initiate/count/complete write zero balance changes. At SUBMIT — the supervisor having reasoned every discrepancy — the `missing` lines' garments get `missing_report` movements (`available|clearance|frozen → missing`, the widened from-set) in the same transaction. REJECTED: flagging at completion (unreasoned); flagging at admin approval (phantom stock stays sellable).

### 4.4 Crux D — Adjustments are the admin's explicit per-line decisions — the ONLY `stock_adjustment` writers (decision 4; ADR in 7.4)

WF-19 literal: approve → the `stock_adjustments` row + the governed movement under the lock (`status_change`/`location_change`/`write_off → disposed`/`restore → the recovery movement`); reject → the reason, the garment untouched. A structural guard scans `record()` callers by type (the 6.4 adjustment-guard pattern applied to movements). REJECTED: supervisor adjustments (the BRD fraud rule); automatic adjustments.

### 4.5 Crux E — Adjustments are PROPOSED then DECIDED (decision 5; the docs/03 §3.12 amendment)

`stock_adjustments` gains `status` + a NULLABLE `approved_by` + the rejection/link/evidence columns; the recovery and misplaced reports are PENDING adjustments. REJECTED: a `recovery_reports` table (speculative; the recovery IS an approved restore adjustment).

### 4.6 Crux F — Recovery and misplaced preserve history forever (decisions 6-7; ADR in 7.5/7.6)

Recovery: a pending `restore` adjustment referencing the original `missing_report` movement → the admin's approval → the `recovery` movement (`missing → available` at the found branch); both ledger rows remain forever. Misplaced: any staff scans a garment at the wrong branch → `missing_report` at the recorded branch + a pending `location_change` → the admin's approval → the `stock_adjustment` movement to the found branch; "a valid barcode proves identity, not authority"; never available at two branches. REJECTED: flipping the missing movement (append-only); a `found` status; a `misplaced_reports` table; `under_inspection` (the damage flow owns it).

### 4.7 Crux G — The transfer-discrepancy disposition is documentation-first (decision 8; ADR in 7.6)

`investigate` / `resolve` on the pre-carried columns; the garment lists never mutated; the garments' states already reflect the facts (shortages `missing` since Phase 3; excess received `available`). REJECTED: new columns beyond the decision/notes; automatic dispositions.

### 4.8 Crux H — Numbering, tokens, the registry, the projection, the deferrals (decisions 9-18)

CNT-{YY}-{NNNNN} at offset 9000009, the active FY at initiation; adjustments carry no number. FOUR new tokens + the online-supervisor grant correction, amended openly in 7.1 (docs/05 + seeder + matrix tests). The registry: four from-sets + the `missing_report` widening + the context-driven release; the allow-list unchanged. The projection migration under the extended three-way test; the `requested_at` decision on measured numbers. Bulk clearance campaigns RE-DEFERRED to Phase 9/10 (the pointer moves in 7.1); the roadmap's "disposition refinement" adds NO disposition (decision 18). REJECTED: a number for adjustments (docs/03 gives none); mapping the four new surfaces onto existing tokens (a salesperson counts but must not initiate — the matrix hole is genuine); adding the movement CHECK (a 10⁶-row rewrite for zero gain).

---

## 5. Checklist Item 5 — Extension Points and Performance Plan (the docs/24 §5 pattern)

**Verdict: CHECKED — the plan below is binding on the sessions that build each surface.**

### 5.1 Index plan (binding on 7.1's migrations; docs/24 §5.1 pattern)

| Table | Index | Purpose |
|---|---|---|
| `stock_counts` | `UNIQUE(count_number)` (docs/03) | the number's uniqueness |
| `stock_counts` | `idx_stock_counts_branch_status (branch_id, status)` | the open-count guard (7.2) + the branch's count list |
| `stock_counts` | `idx_stock_counts_status_submitted (status, submitted_at)` | the admin approval queue (7.8) |
| `stock_count_lines` | `UNIQUE(stock_count_id, garment_id)` | one line per garment per count — the idempotent-scan backstop (7.3) |
| `stock_count_lines` | `idx_stock_count_lines_discrepancy ON (stock_count_id) WHERE discrepancy_type <> 'none'` | the review / approval surfaces read only discrepant lines |
| `stock_count_lines` | `idx_stock_count_lines_garment (garment_id)` | a garment's count history (the lookup hooks) |
| `stock_adjustments` | `idx_stock_adjustments_status (status, submitted_at)` | the pending-adjustment queue |
| `stock_adjustments` | `idx_stock_adjustments_garment (garment_id)` | a garment's adjustment history |
| `stock_adjustments` | `UNIQUE(stock_count_line_id) WHERE stock_count_line_id IS NOT NULL` | a line decided exactly once (7.4) |
| `stock_adjustments` | `UNIQUE(garment_id) WHERE status = 'pending' AND stock_count_id IS NULL` | one pending out-of-count report (recovery / misplaced) per garment (7.5/7.6) |

### 5.2 Performance commitments (the docs/06 budgets, tested in 7.2/7.3/7.9)

- The barcode scan lookup (`garments_barcode_unique`) < 200 ms on seeded volume (7.3).
- The expected snapshot + freeze of 1,000 garments in ONE transaction under a measured budget — target < 3 s on the harness, the number RECORDED in 7.2's commit message (a full-branch count of thousands is chunked at 500 inserts per batch inside the single lock transaction; the lock-order rule admits no partial freeze).
- The count / approval lists < 40 queries each (eager-loaded relations — the 6.9 bound).
- The three-way consistency test runs after every count/adjustment/recovery step (7.7).

### 5.3 ADR-018 + timezone discipline (binding on every Phase 7 surface)

Operational lists (open counts, the approval queue, the pending reports) pin non-admins to TODAY (server-side; crafted windows ignored); transactional searches (the count history, a garment's adjustment history) allow any date, branch-scoped. Every timestamp the app stamps (`started_at`, `completed_at`, `submitted_at`, `approved_at`, `rejected_at`, the lines' `created_at`, the movements' `performed_at`) is app-side `now()` — never `useCurrent()` (the Phase 6 decision 16 carried forward).

### 5.4 Phase 8+ hooks — restated, untouched

- `sale_offline` stays ungoverned (Phase 8's offline POS owns it).
- Bulk clearance campaigns → the Phase 9/10 planning surface (decision 17; the pointer moves in 7.1).
- Stock alerts / notification rules → Phase 9 (the count documents carry the facts; no alert writer in Phase 7).
- The `bank_deposit` cash type and the Phase 9 cash-report email — Phase 6's re-deferences, untouched by this phase (stock control writes zero cash rows — asserted in 7.9).

---

## 6. Evidence (fresh runs, this machine, 27 December 2026)

- Baseline: `php -d memory_limit=1G vendor/bin/pest` → `Tests: 1923 passed (10919 assertions)`, `Duration: 424.13s` — one uninterrupted run on the fresh-migrated `nondon_test`.
- Pint: `./vendor/bin/pint --test` → PASS 472 files.
- Routes: `php artisan route:list` → Showing [128] routes.
- Live-DB extraction: `pg_constraint` / `information_schema` / `pg_indexes` / `pg_tables` / `migrations` queries on `nondon_test` (the §3.1 table).
- Reflection dump of `InventoryMovementService::ALLOWED_FROM_STATUSES` (§3.2) and the seeded-role permission dump (§3.4) via the bootstrapped application at HEAD.

---

## 7. Gate Checklist — Final

- [x] **Item 1** — All 16 anchors verified present and accurate at HEAD `657eb25` (§1); zero semantic drift; two documented facts (the seeder grant drift, the absent movement CHECK) assigned to 7.1.
- [x] **Item 2** — Baseline re-proven: 1,923/10,919 exact match, Pint 472 PASS, route:list boots (128) (§2).
- [x] **Item 3** — Stock-chain fact base mechanically extracted: the live schema (no movement CHECK, no garment status CHECK, the projection columns, the indexes, the absent stock tables), the governed-type map, the token grants, the writer allow-list, the projection/browser paths (§3).
- [x] **Item 4** — Eighteen design decisions DECIDED in writing with rejected alternatives (§4 / docs/25 §3.7): the status-based freeze · the freezable/expected sets · missing-at-submit · admin-only adjustments · proposed-then-decided adjustments · history-preserving recovery/misplaced · documentation-first discrepancy resolution · numbering/tokens/registry/projection/deferrals.
- [x] **Item 5** — Index plan + performance + ADR-018/timezone discipline binding on the implementing sessions (§5).
- [x] **No feature code, no schema change, no route change in this session's diff** (docs-only: docs/25 new, docs/26 new, docs/11 gate annotation, docs/25 tracker row, CURRENT-STATUS next-actions).
- [x] **Committed AND pushed** (`docs(phase-7): session breakdown + pre-implementation safety review — gate PASS, anchors evidenced, cruxes decided` — `d441e85`).

**GATE VERDICT: PASS. Session 7.1 (Stock-Control Data Model, Numbering, Policies + the Movement Registry) may begin.**

**Gate decisions carried into implementation:** ADR-031 in 7.1 (the status-based freeze + the context-driven release + the registry from-sets); ADR-032 in 7.4 (adjustments as the admin's explicit per-line decisions + the proposed-then-decided adjustment model); ADR-033 in 7.5/7.6 (history-preserving recovery + the misplaced-garment-as-missing-report model); ADR-034 in 7.6 (documentation-first transfer-discrepancy resolution); the 7.7 projection decision record (the R3 migration + the R4 index measurement) — recorded in the session commits, cross-referenced from docs/11.

---

## 8. Traceability

| Gate item | Source claim | Verified by |
|---|---|---|
| §1 anchors 1-16 | docs/25 §3.8 | File-by-file reads at HEAD + the live-DB constraint/table extraction (§3.1) + the reflection dump (§3.2) |
| §2 baseline | docs/CURRENT-STATUS Phase 6 line + docs/25 header | The fresh run of §6 |
| §3 fact base | docs/25 §3.3/§3.5/§3.6 | The mechanical extractions of §3 |
| §4 cruxes | docs/25 §3.7 decisions 1-18 | Decisions restated binding; ADR assignments named |
| §5 plan | docs/25 §Session 7.0 item 5 | The index/performance tables above |
| Session plan | docs/25 (this commit) | The breakdown doc's 10 sessions with acceptance criteria |
