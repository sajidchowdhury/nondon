# Phase 3 — Remaining Risks: Remediation Plan
## Nondon ERP Development Plan

**Version:** 1.0
**Date:** 29 November 2026
**Source:** `docs/15-phase-3.12-hardening-report.md` §F (Remaining Risks) + project-owner technical review of the five items.
**Decision (owner):** The five remaining risks are accepted as **documented limitations** where they are safe to defer. They must NOT be turned into a large refactoring project. However, (a) the small subset that must be fixed **now** is executed as short, verifiable sessions R1–R4, and (b) Phase 4 must start with a **Pre-Implementation Safety Review** (Session R5) so the limitations cannot grow into bigger problems inside the new architecture.
**Governing principle:** professional over fast — every NOW session ends with a green full-suite regression and a commit; every deferred item has a named owner phase and a trigger condition, recorded in `docs/11-development-roadmap.md` so it cannot be forgotten.

---

## 1. The Five Risks — Owner Assessment and Decision

| # | Risk (docs/15 §F) | Owner assessment | Decision | When |
|---|---|---|---|---|
| 1 | `createRequest` in-lock re-validation could not be pinned by a narrow-race-window test; combined guarantees proven instead | Not a blocker. The two provable guarantees are proven (second writer blocks on the lock; committed state is re-validated after the lock). The un-testable part is the inherently racy window between the fast pre-check and the lock. **Required confirmation: SaleService and TransferService follow ONE garment row-locking convention and no writer can bypass it.** | **Harden now (R1):** make the convention explicit (ADR), remove the legacy bypass paths in the `Garment` model, and add a mechanical guard test. Do NOT chase the untestable narrow window — the combined-guarantee proof is accepted. | **NOW — Session R1** |
| 2 | CrossBranchStockBrowser aggregates on `garments` instead of the `garment_current_stock` projection | Defer to Phase 7 (stock control), as planned. But a **consistency test** must exist so that when the migration happens (or the data grows), projection-vs-browser drift is caught by the suite, not by users. | **Test now (R3), migrate later:** add the projection/ledger/browser consistency test now; migrate the browser aggregate onto the projection in Phase 7. | **NOW — Session R3** (test) / **Phase 7** (migration) |
| 3 | `transfer_requests.requested_at` has no dedicated index | Not mandatory now. Adding an index speculatively is not free (write amplification); the correct professional move is a **decision record with explicit trigger conditions** and a prepared, reviewed DDL for when a trigger fires. | **Record now (R4):** baseline measurement procedure, trigger conditions, prepared DDL (incl. the composite `(from_branch_id, requested_at)` candidate), owner phase. | **NOW — Session R4** (decision record) / **Phase 7+** (if triggered) |
| 4 | Unmapped movement types (Phases 5–8) are unrestricted by design | The design itself is correct — we cannot restrict transitions whose business rules are not yet defined. But two things must be separated: (a) *known-but-ungoverned* types (Phase 5–8's own constants) staying open **by design** is acceptable; (b) *unknown types* (typo strings, future developers passing arbitrary values) being **silently accepted** is NOT — today `record('nonsense_type')` writes a ledger row and a no-op projection update with zero errors. | **Fix now (R2):** reject types outside `InventoryMovement::TYPES` explicitly. Keep known-but-ungoverned types open until their phases map them (each phase registers its types as it lands). | **NOW — Session R2** / **Phases 5–8** (register each new type) |
| 5 | No OS-level parallel-process concurrency test in CI | The two-connection contention pattern is real row-lock testing, not simulation — accepted. **Honest finding during this review: the repository currently contains NO GitHub Actions workflow at all** (`.github/` does not exist) — the roadmap's Phase 0 CI task was never landed as infrastructure. The Concurrency suite is deterministic and CI-safe by design (`ConcurrencyTestCase`, bounded `lock_timeout`), so it can be adopted by CI verbatim when the pipeline is stood up. | **Accept + record:** CI stand-up (all three suites on PostgreSQL 16) goes to the roadmap (Phase 10, pull-forward allowed); OS-level process-parallel testing stays an optional post-launch decision; production-like load/stress testing goes to pre-launch (Phase 10). | **Roadmap (Phase 10)** — no code now |

**What we deliberately do NOT do** (scope guard — agreed with the owner):
- Do not migrate the stock browser onto the projection now (Phase 7 owns it).
- Do not add the `requested_at` index now (trigger conditions in §3-R4).
- Do not restrict the Phase 5–8 movement types before their owning phases define the business rules.
- Do not build an OS-level process-parallel test harness now (CI-safe two-connection pattern is accepted evidence).
- Do not chase a deterministic test for the narrow in-lock re-check window on `createRequest` (combined guarantees are the proof).

---

## 2. Session Breakdown — Work Executed NOW (before Phase 4 business development)

Each session is deliberately small, independently verifiable, and ends with a commit. Sessions R1–R4 run in order (R1 first — it is the owner's highest-priority confirmation). Regression gate for every session: **full Pest suite green on a clean migrated PostgreSQL database + Pint clean**.

### Session R1 — Garment Row Locking Convention (Risk 1)

**Goal:** guarantee the owner's requirement — *SaleService and TransferService follow the same garment row-locking convention, and no writer can bypass it* — not by convention-on-paper but by removing the bypass paths and adding a mechanical guard.

**Fact base (audited 29 Nov 2026, this planning session):**
The complete inventory of code paths that write `garments.current_status`:

| Writer | Verdict |
|---|---|
| `GarmentIdentityService` (garment creation → initial `available`) | Legitimate — rows do not exist yet; no contention possible |
| `InventoryMovementService::record()` (the single sanctioned mutation path — movement + garment + projection + audit, atomically) | Legitimate — **caller must hold `lockForUpdate()` on the garment row first** (SaleService/TransferService do) |
| `Garment` model legacy methods: `reserve()`, `releaseReservation()`, `markSold()`, `markDamaged()`, `markMissing()`, `markInTransit()`, `relocate()` (+ private `updateCurrentStock()`) | **BYPASS PATHS — dead code, zero callers** in `app/`, `tests/`, `database/` (verified by search). Phase-1-era leftovers that update status + projection directly, skipping the movement ledger, audit, and any locking. A future Phase 4 developer calling `$garment->reserve(...)` would silently corrupt the ledger and dodge the lock entirely. |
| `ReceivingService` (bulk `Garment::whereIn(...)->update(['goods_receipt_id' => ...])`) | Legitimate — writes a bookkeeping FK on freshly-created rows only; never touches `current_status` |

**Subtasks:**
- **R1.1** Writer inventory audit — DONE (table above; re-run the searches as part of the session to confirm no drift since this plan was written).
- **R1.2** Remove the dead bypass methods from `app/Modules/Inventory/Models/Garment.php` (all seven public methods + the now-dead private `updateCurrentStock()` helper). Deletion, not deprecation: deprecation keeps the trap armed for Phase 4; the methods have zero callers and wrong semantics (no ledger, no audit, no lock).
- **R1.3** Write **ADR-020: Garment Row Locking Convention** in `docs/10-architecture-decisions.md`. Contents: (a) every mutation of garment state goes through `InventoryMovementService::record()`; (b) every caller MUST acquire `SELECT … FOR UPDATE` on the garment rows inside its transaction before calling `record()`; (c) garments of a multi-garment operation are always locked in ascending `id` order (deadlock freedom — already implemented in SaleService/TransferService); (d) `record()` itself never locks (it is called inside the caller's lock and transaction); (e) creation is the only unlocked write (rows are new).
- **R1.4** Mechanical guard test (`tests/Unit/Architecture/GarmentWriterGuardTest.php` — source-scanning Pest test): asserts that outside `InventoryMovementService` and `GarmentIdentityService`, no `app/` source writes `current_status` on `Garment` (regex-level scan, with an explicit allow-list). Also asserts the `Garment` model exposes no public status-mutation methods. If a future session adds a new writer, this test forces a conscious allow-list update — the convention is now enforced, not just documented.
- **R1.5** Make the caller obligation explicit in the `InventoryMovementService::record()` docblock (the lock requirement + lock ordering, referencing ADR-020).

**Verification:** full suite green (the guard test + all 5 concurrency tests included); Pint clean; `grep`-verified zero references to the removed methods. Migration-risk check: removal of dead model methods cannot break runtime code (no callers), but the full suite proves it.

### Session R2 — Unknown Movement Type Rejection (Risk 4, NOW part)

**Goal:** `InventoryMovementService::record()` must **explicitly reject** a movement type that is not one of `InventoryMovement::TYPES` — no silent ledger row, no no-op projection write, no audit entry. Known-but-ungoverned types (Phase 5–8 constants not yet in `ALLOWED_FROM_STATUSES`) continue to pass by design — this session must NOT close them.

**Subtasks:**
- **R2.1** Add a `assertKnownType($movementType)` guard as the very first check in `record()` (before the state-machine guard): unknown type → `InvalidArgumentException` naming the offending type. Rationale: an unknown type is a programmer error, not a user-input problem — an exception (HTTP 500 in a worst case) is the correct signal, and it writes nothing.
- **R2.2** Tests (extend `tests/Feature/Inventory/InventoryMovementValidationTest.php`): unknown type → exception AND zero rows in `inventory_movements`, garment unchanged, projection unchanged, no audit row; each of the 11 known-but-ungoverned Phase 5–8 types still executes without the state machine rejecting it (proves the R2 change did not accidentally close the extension point); the 8 governed types keep their existing coverage (regression).

**Verification:** new tests green; full suite green; Pint clean.

### Session R3 — Projection / Ledger / Browser Consistency Test (Risk 2, NOW part)

**Goal:** add the consistency test the owner requires — the stock browser's aggregation, the `garment_current_stock` projection, and the movement ledger (the ground truth) must agree after a realistic battery of operations. This is the safety net that makes the Phase 7 migration of the browser onto the projection low-risk.

**Subtasks:**
- **R3.1** New test (`tests/Feature/Inventory/ProjectionConsistencyTest.php`): drive a battery of committed operations — goods receipt, POS sale, transfer reservation, dispatch, receive, missing report — then assert three-way agreement for every product/size/branch bucket: (a) `CrossBranchStockBrowser` aggregate counts, (b) `garment_current_stock` grouped counts, (c) ledger-derived counts; and `StockProjectionService::reconcile()` reports zero drift. Per-status buckets (`available` / `reserved` / `in_transit`) are asserted individually — status mix-ups are the realistic failure mode.
- **R3.2** Correct the misleading docblock in `StockProjectionService::getAvailableStockForBranch()` — it claims "Uses the garment_current_stock projection for fast reads" but actually queries the `garments` base table. Truth in documentation now; the implementation itself migrates onto the projection in Phase 7 together with the browser (docs/11 Phase 7 note).

**Verification:** new test green against current code (if the three-way agreement fails, that is a real bug to fix before Phase 4 — treat as a blocker, not as a test to loosen); full suite green; Pint clean.

### Session R4 — `requested_at` Index Decision Record (Risk 3)

**Goal:** no schema change now; instead a decision record that makes the future index decision mechanical instead of memory-based.

**Subtasks:**
- **R4.1** Record in §3-R4 below (and it is referenced from `docs/11` Phase 7): current index inventory on `transfer_requests` (`status`, `(from,to)`, `(from,status)`, `(to,status)` — all existing; no time-column index), the affected query (TransferList date-range + branch/status composition), and the **trigger conditions** for adding an index:
  - `transfer_requests` row count exceeds ~100,000, OR
  - `EXPLAIN (ANALYZE, BUFFERS)` on the TransferList history query shows a sequential scan with execution time beyond the performance budget (p95 > 100 ms) on production-representative volumes, OR
  - users report slow transfer-history filtering.
- **R4.2** Prepared DDL (to be reviewed with fresh EXPLAIN output at trigger time — do not execute blindly):
  ```sql
  -- single-column candidate
  CREATE INDEX CONCURRENTLY idx_transfers_requested_at ON transfer_requests (requested_at);
  -- composite candidate if branch+date is the dominant combined filter
  CREATE INDEX CONCURRENTLY idx_transfers_from_branch_requested ON transfer_requests (from_branch_id, requested_at);
  ```
  `CONCURRENTLY` is mandatory in production (no table lock). **R4.3** Measurement procedure: seed production-representative row counts, run `EXPLAIN (ANALYZE, BUFFERS)` on the exact TransferList query, decide single vs composite from the plan, re-measure after.

**Verification:** documentation review only (no code, no schema).

### Session R5 — Phase 4 Pre-Implementation Safety Review (owner's requirement — the Phase 4 gate)

**Goal:** executed at the START of Phase 4 (before the first Phase 4 session writes production code). It converts the owner's five safety questions into checked acceptance criteria so the documented limitations cannot compound inside the new architecture. Deliverable: `docs/18-phase-4-pre-implementation-safety-review.md` with each item checked and evidenced (code reference + test name). (Numbering note: docs/17 is now the Phase 4 session breakdown — `docs/17-phase-4-session-breakdown.md` — which executes this review as its Session 4.0.)

**The checklist (all five mandatory):**
1. **Online order reservation follows the one locking convention** — the online reservation path acquires `SELECT … FOR UPDATE` on garment rows inside its transaction, re-validates after the lock, locks in ascending id order (ADR-020), and is proven by a real PostgreSQL contention test in `tests/Concurrency/` (POS sale vs online reservation; transfer vs online reservation).
2. **Reservation release on payment failure / expiry** — a failed, expired, or cancelled online payment releases the reservation via `TYPE_RESERVATION_RELEASE` with the ownership check (only the owning reference may release), returns the garment to `available`, and cannot release another operation's reservation. A scheduled sweeper (or explicit TTL) decision is recorded — reservations must never be orphaned forever by a crashed payment flow.
3. **Payment callback idempotency** — replaying the same payment callback (double delivery, user double-click, gateway retry) produces exactly one sale, exactly one stock deduction, exactly one ledger entry. Proven by a test that fires the identical callback twice and asserts the second is a no-op. Unique constraint or idempotency key on the callback reference — application logic alone is not acceptable.
4. **No unknown movement types enter in Phase 4** — R2's rejection guard stays green; any NEW movement type Phase 4 introduces is registered in `InventoryMovement::TYPES` and mapped in `ALLOWED_FROM_STATUSES` with tests in the same session that introduces it.
5. **Extension points preserved** — `garment_current_stock` remains the single fast-read projection; any new Phase 4 read-heavy screen documents its projection/index plan (Phase 7 hook) instead of scanning base tables unbounded; the R3 consistency test is extended if Phase 4 adds new projection-relevant operations.

---

## 3. Deferred Work — Owners, Triggers, and Roadmap Anchors

| Item | Owner phase | Trigger / condition | Roadmap anchor |
|---|---|---|---|
| Migrate CrossBranchStockBrowser aggregate (and `StockProjectionService::getAvailableStockForBranch`) onto `garment_current_stock` | **DELIVERED — Phase 7 (Session 7.7, commit `5a9066c`)** — the aggregate's driving table is the projection (`garment_current_stock as gcs`, garments joined only for the product/size keys; the browser gained the Frozen/Missing columns), `getAvailableStockForBranch()` filters on `gcs` while hydrating `Garment` models with their base-table relations; the R3 consistency test EXTENDED first (tracked statuses + frozen/missing, the count → freeze → submission → recovery → adjustment batteries asserted after every step) and a seeded parity test proves the screens render identical numbers to a direct base-table aggregation; EXPLAIN/toSql evidence recorded (docs/25 §Session 7.7) | **DONE** | docs/11 §Phase 7 (updated) |
| `requested_at` / composite index on `transfer_requests` | **DELIVERED — Phase 7 (Session 7.7, commit `5a9066c`)** — the measurement procedure §2-R4 promised was EXECUTED and the decision is **NO INDEX**: at the seeded 10⁵-row volume (one `generate_series` fixture, a year-long `requested_at` spread, the operational status mix), the EXACT TransferList shapes `EXPLAIN (ANALYZE, BUFFERS)` × 21 runs each gave p95 **6.94 ms** (admin date-range count) / **9.34 ms** (admin date-range page) / **6.57 ms** (branch-scoped today count) / **6.54 ms** (branch-scoped today page), buffers 1,539–2,044 hit / 0 read — ALL under the 100 ms budget; no user reports. **No trigger fired → the prepared DDL stays UNEXECUTED.** The procedure is now a permanent test (`tests/Feature/Transfers/RequestedAtIndexDecisionTest.php`) that pins the decision from both sides — the four Phase 3 indexes exist and nothing indexes `requested_at`, AND every p95 < 100 ms; a future breach fails naming the re-evaluation and the prepared `CREATE INDEX CONCURRENTLY` DDL | **DONE** (re-open only through the test's failure path) | docs/11 §Phase 7 (updated) |
| Register Phase 5 movement types (`return_from_customer`, `return_to_supplier`, damage-widening) in `ALLOWED_FROM_STATUSES` | **DELIVERED — Phase 5** (5.4 registered `return_from_customer` `[sold]`, 5.2/5.3 registered the damage family incl. `inspection_start`/`inspection_complete`/`return_to_supplier`/`clearance_mark`/`disposal`; the full transition batteries + `GarmentWriterGuardTest` allow-list integrity proven per session) | Each type's business rules defined | docs/11 §Phase 5 (added) |
| Register Phase 6/7/8 types (`stock_adjustment`, `stock_count_freeze/release`, `clearance_mark`, `disposal`, `recovery`, `inspection_*`) | **Phases 7–8** — Phase 6's share NONE by design, delivered in 6.9 (the money-only phase registered no garment movement type; `Phase6IntegrationTest` proves ZERO movement rows across the whole cash vertical and `GarmentWriterGuardTest` unchanged) | Same rule — registered in the session that introduces them | docs/11 §Phase 7 / §Phase 8 (added) |
| GitHub Actions CI running Unit + Feature + Concurrency suites on PostgreSQL 16 | **Phase 10** (pull-forward allowed at any time — cheap win) | Before go-live, mandatory | docs/11 §Phase 10 (added) |
| Optional OS-level parallel-process concurrency harness | **Post-launch / Phase 10 decision point** | Only if production incidents or load results justify it | docs/11 §Phase 10 (added) |
| Production-like load & stress testing | **Phase 10** (pre-launch, mandatory) | Before go-live | docs/11 §Phase 10 (added) |

---

## 4. Traceability

| Owner review point (Bengali observation) | Plan response |
|---|---|
| ১. Transfer locking acceptable; confirm one convention, no bypass | Sessions R1.1–R1.5 (audit → remove bypass paths → ADR-020 → mechanical guard test) |
| ১. Phase 4 must not break it | Session R5 checklist item 1 (ADR-019/020 adherence + online-reservation contention tests become Phase 4 exit criteria) |
| ২. Browser/projection: defer to Phase 7, add consistency test | Session R3 now; Phase 7 migration anchored in roadmap |
| ৩. `requested_at` index: monitor, verify composite need when filters combine | Session R4 decision record with triggers + prepared DDL |
| ৪. Movement state machine: Phase 3 types safe; new phases must validate; unknown types must not be silently accepted | Session R2 (unknown-type rejection now) + roadmap anchors for Phases 5–8 + R5 checklist item 4 |
| ৪. Do not pre-restrict Phase 5–8 statuses without their rules | Explicit non-goal (§1 scope guard); R2.2 test proves the extension point stays open |
| ৫. CI two-connection test acceptable; OS-level not mandatory; load testing later | Accepted as-is; honest CI-infrastructure finding recorded; roadmap Phase 10 anchors (CI stand-up, optional process-parallel harness, mandatory load testing) |
| Final advice: Phase 4 Pre-Implementation Safety Review | Session R5 — mandatory gate at Phase 4 start, deliverable docs/18 (executed as Session 4.0 of docs/17) |

---

## 5. Execution Order and Commit Plan

| Order | Session | Commit message |
|---|---|---|
| 1 | docs/16 + docs/11 + docs/15 cross-reference (this document set) | `docs(phase-3): remaining-risks remediation plan; roadmap anchors for deferred work` |
| 2 | R1 — locking convention | `refactor(inventory): remove legacy garment status bypass paths; add ADR-020 locking convention + guard test` |
| 3 | R2 — unknown movement type rejection | `fix(inventory): reject unknown movement types explicitly` |
| 4 | R3 — consistency test | `test(inventory): three-way projection/ledger/browser consistency coverage` |
| 5 | R4 — decision record | (landed with this document set — no separate commit required) |
| 6 | R5 — Phase 4 gate | executed as the first Phase 4 activity; deliverable docs/18 |

Regression gate after sessions R1–R3 (R4 is documentation-only): full Pest suite on clean migrated PostgreSQL, all green; Pint clean. The suite is the owner's non-negotiable acceptance evidence — "tests pass" must always mean *these* tests, run fresh, on PostgreSQL.

### 5.1 Execution status (updated 29 November 2026)

| Session | Status | Commit | Suite after session |
|---|---|---|---|
| Docs set (R1–R5 plan + roadmap anchors + R4 decision record) | DONE | 5dce4cf | — |
| R1 — locking convention | DONE | 4899c88 | 941 / 2,760 (was 943 / 2,740) |
| R2 — unknown-type rejection | DONE | e8318af | 956 / 2,793 |
| R3 — consistency test | DONE | f4489d8 | 961 / 2,864 (re-verified 29 Nov: green, 148.9s) |
| R4 — decision record | DONE (landed in 5dce4cf, §3-R4) | — | — |
| R5 — Phase 4 gate | **DONE** — executed as Session 4.0 of docs/17; deliverable `docs/18-phase-4-pre-implementation-safety-review.md` — GATE VERDICT: PASS (all five items checked + evidenced; full suite 961/2,864 + Pint 270 PASS quoted in docs/18 §6) | — | — |
| Phase 4.0 — gate executed (see docs/18) | DONE | 7f92d0e | 961 / 2,864 (re-verified) |
| Phase 4.1 — online orders data model + creation core | DONE | ea8bb05 | 986 / 2,974 |
| Phase 4.2 — atomic confirmation & multi-branch sourcing (ADR-021) | DONE | 3b0540c | 1005 / 3,158 |
| Phase 4.3 — cancellation & manual reservation release | DONE | 74ff685 | 1028 / 3,386 |
| Phase 4.4 — order-management UI | DONE | 03eac75 (+84af1ab browser fixes) | 1054 / 3,527 |
| Phase 4.5 — transfer tracking & receiving sync (ADR-022) | DONE | 45a58d5 | 1072 / 3,619 |
| Phase 4.6 — courier dispatch, delivery, cancel-after-dispatch | DONE | e873caf | 1100 / 3,870 |
| Phase 4.7 — advance/COD payments, idempotent recording (roadmap replay exit criterion) | DONE | 882859a | 1125 / 4,020 |
| Phase 4.8 — courier COD settlement (WF-16) + minimal cash posting; docs/18 §5.1 settlement-line indexes landed | DONE | 982d5b1 | 1150 / 4,175 |
| Phase 4.9 — integration & hardening (final Phase 4 session) | DONE | ef1b9ae | 1177 / 4,528 |

**Phase 4 status: IMPLEMENTATION COMPLETE (10/10 sessions).** Session 4.9 delivered `Phase4IntegrationTest` (26 tests: the full WF-8→WF-9→WF-16 lifecycle E2E with per-garment movement-trail and audit-chain assertions, the advance-payment replay-proof lifecycle, the cancellation matrix, the contention-suite consolidation, the consolidated 5-role permission matrix over every Phase 4 route + the service action matrix, audit completeness with rollback atomicity, the sensitive-data sweep across every non-admin-reachable screen, ADR-018 date pinning, the fiscal-year boundary, the docs/06 performance targets with a SELECT-flatness N+1 detector) plus `CrossModuleContentionTest` (the NEW cross-module case: POS sale vs online confirmation vs physical transfer racing ONE garment on THREE connections — 55P03 ×2, exactly-one-winner, zero drift). Suite 1150/4,175 → 1177/4,528 on fresh PostgreSQL (203.79s, `php -d memory_limit=512M`); Pint 322 files PASS. Phase 4 exits with every roadmap exit criterion for the online vertical green.

**Note on the R1 test-count change (943 → 941 tests, 2,740 → 2,760 assertions):** R1 deleted the seven dead legacy mutators on the `Garment` model (zero callers in `app/` — verified by search at deletion time), which removed the 6 tests that existed ONLY to exercise those dead methods (the "status transitions" block in `GarmentIdentityTest.php`), and added 4 stronger `GarmentWriterGuardTest` tests. Net: −6 +4 = −2 tests. Assertions ROSE (+20) because the guard tests assert more deeply (dynamic source-scan assertions). No behavior coverage was lost: every behavior those dead-method tests exercised (reserve, release, mark-sold/damaged/missing, in-transit, relocate + projection sync) is covered through the sanctioned service paths (`SaleService`, `TransferService`, `InventoryMovementService` — see `TransferServiceTest`, `TransferReceivingTest`, `SaleServiceTest`, `InventoryMovementValidationTest`, `ProjectionConsistencyTest`). Testing deleted dead code is impossible; testing its REAL paths was already done. The −2 is dead-code tests leaving, not coverage.
