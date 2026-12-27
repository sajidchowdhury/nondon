# Phase 7: Stock Control — Session Breakdown
## Nondon ERP Development Plan

**Project:** Nondon
**Version:** 1.0
**Date:** 27 December 2026
**Status:** PHASE 7 COMPLETE — all ten sessions (7.0–7.9) implemented, tested and pushed. The final session 7.9 commit `c9b5479` (suite **2,223/14,672** on fresh PostgreSQL). Next: the Phase 8 planning gate (offline POS sync).
**Phase:** 7 of 10 (Stock Control)
**Estimated duration:** 2-3 weeks (10 sessions)
**Depends on:** Phases 1–6 — COMPLETE (Phase 6 closed at `657eb25` with **1,923 tests / 10,919 assertions**; the money chain is closed end to end — stock control never touches money)

---

## Progress Tracker

| Session | Status | Commit |
|---|---|---|
| 7.0 Phase 7 Pre-Implementation Safety Review (GATE) | COMPLETE | d441e85 |
| 7.1 Stock-Control Data Model, Numbering, Policies + the Movement Registry | COMPLETE | 65b47be |
| 7.2 Stock Count Initiate — Expected Snapshot + Freeze (WF-17 steps 1-2, WF-18) | COMPLETE | 24c5138 |
| 7.3 Physical Count + Completion (WF-17 steps 3-4) | COMPLETE | 6eac340 |
| 7.4 Submission, Adjustment Approval + Freeze Release (WF-17 steps 5-6, WF-19) | COMPLETE | ba49a45 |
| 7.5 Missing Garment Report + Recovery (WF-20) | COMPLETE | c5182dc |
| 7.6 Misplaced/Unidentified Garment + the Transfer-Discrepancy Disposition (WF-21, the Phase 3 hand-off) | COMPLETE | ec0362a |
| 7.7 Projection Migration + the `requested_at` Index Decision (docs/16 R3/R4) | COMPLETE | 5a9066c |
| 7.8 Stock Control UI — Counts, Approvals, Recovery, Freeze Refusals | COMPLETE | c0b9d7c |
| 7.9 Phase 7 Integration & Hardening | COMPLETE | c9b5479 |

---

## 1. Purpose

Phase 7 makes the physical inventory auditable: branch stock can be counted (full or selective), frozen while counted, reconciled through mandatory-reason discrepancies, and corrected ONLY through admin-approved adjustments — every correction a governed movement on the append-only ledger. It closes the garment lifecycle's last open loop — a garment that is not where the system says it is — through the missing report and the admin-approved recovery, and the misplaced-garment path whose principle is the phase's motto: **a valid barcode proves identity, not authority.**

By the end of the phase:

- A supervisor can initiate a full or selective count, freeze the in-scope stock, have staff scan the floor, complete the count with derived discrepancies, and submit it with a reason per discrepancy.
- The Main Branch Admin reviews each discrepancy and approves or rejects the proposed adjustment; only approved adjustments change official inventory — through `InventoryMovementService::record()` (ADR-020), never a direct write.
- A missing garment (from a count or a transfer shortage) is recovered through a supervisor's verification and the admin's approval, with the original missing report never erased.
- A garment found at the wrong branch is reported by any staff member, investigated, and relocated only by an admin-approved adjustment.
- The stock browser's aggregate reads migrate onto the `garment_current_stock` projection under the three-way consistency test (docs/16 R3), and the `requested_at` index decision is made on measured numbers (docs/16 R4).

**Non-goals (explicit):** bulk clearance campaigns (re-deferred — §3.7 decision 17), offline POS sync (Phase 8), stock alerts/notification rules (Phase 9 — the count documents carry the facts), any money movement (Phase 6 closed the money chain; stock control writes zero cash rows).

---

## 2. Session Execution Rules — MANDATORY FOR EVERY SESSION (non-negotiable)

The Phase 6 rules (docs/23 §2) carried forward unchanged in spirit, with the Phase 7 surfaces substituted. The ONE rule that changes is rule 11: Phase 6 was the money-only phase that registered no garment movement type; **Phase 7 IS the phase that registers its movement types** — the registry rule now binds.

**Before writing any code:**

1. **Verify the previous work is actually done.** The previous session's row in the Progress Tracker says COMPLETE with a real commit hash, that commit is **pushed to GitHub**, and `git status` is clean. Then run the full Pest suite fresh — green BEFORE you start.
2. **Read this session's plan and its acceptance criteria completely.** Re-read WF-17/WF-18/WF-19/WF-20/WF-21 (docs/04), docs/03 §3.5 (the movement vocabulary) and §3.12 (the stock-control tables), docs/16 §3 (the carry-forward rows), ADR-020/021/023/024 + the ADRs this phase records, and the gate document `docs/26`. If the plan conflicts with reality discovered in the code, fix the plan first (update this document in the same commit) — never silently improvise.
3. **Work on a clean, freshly migrated PostgreSQL test database** for every full-suite run. Never SQLite, never in-memory. **Never run two Pest processes against `nondon_test` concurrently** (the 6.9 harness finding — two `migrate:fresh` races produce dozens of spurious failures).

**While implementing:**

4. **Every acceptance criterion gets at least one named test** before the session can be marked complete (`describe`/`it`, `beforeEach` seeders, `tests/Feature`, `tests/Concurrency`, `tests/Unit/Architecture`).
5. **Concurrency-critical writes follow ADR-020's discipline without exception:** every garment a flow mutates is locked `lockForUpdate()` in ascending-id order INSIDE the transaction BEFORE `InventoryMovementService::record()` is called, and re-validated under the lock. Multi-garment flows (a full-branch freeze, a count's missing-report batch) lock the whole set ascending in ONE transaction — a POS sale racing a freeze loses cleanly (55P03 → the named refusal) or wins before the lock (then the garment is simply not in the freezable set — the snapshot reads the locked truth).
6. **New failure found mid-session → regression test first**, then the fix.
7. **No test may be weakened, skipped, deleted, or loosened.** A superseded behavior gets a replacement test with a documented rationale.
8. **Authorization is enforced and proven:** every new route/Livewire component is gated by a Policy + the permission tokens; the five-role matrix (200 vs 403) is covered by tests in the same session that builds the route. Purchase cost and supplier data never appear on any count/adjustment screen for non-admins (docs/05 §4.1) — verified by test. Count evidence files are never publicly reachable — verified by test (the 6.5 private-disk pattern).
9. **Every state-changing action is audited** inside its transaction; domain events fire after commit only (ADR-021). `AuditService::inferCategory()` maps the new prefixes (`stock_count.` → inventory, `garment.missing`/`garment.recover` → inventory, `transfer.discrepancy.` → transfers) — extended in 7.1 and proven by test.
10. **No scope creep, no silent deferral.** Anything discovered that belongs to Phases 8–10 gets an explicit `@deferred(Phase N)` note plus a roadmap anchor in `docs/11-development-roadmap.md` in the same commit.
11. **The registry rule binds this phase.** Every movement type Phase 7 governs (`stock_count_freeze`, `stock_count_release`, `stock_adjustment`, `recovery`, and the WIDENED `missing_report`) is registered in `ALLOWED_FROM_STATUSES` in the session that introduces it (7.1), with the FULL transition battery (every legal from-status proven, every illegal one refused with zero side effects — the Phase 5 `DamageReportTest` drift-guard pattern), and `determineToStatus()` corrected where the phase needs a context-driven target (the release — decision 1). `GarmentWriterGuardTest`'s allow-list does NOT grow: every garment write goes through `InventoryMovementService::record()`; a flow that needs a direct write is wrong, not the guard. `InventoryMovement::TYPES` stays the closed 19-type vocabulary — no type is added (every Phase 7 type has existed since Phase 1).
12. **Record the numbers in the commit message:** tests and assertions before → after (baseline at planning time: **1,923 / 10,919**). Coverage may only move in the direction of *stronger*.
13. **Full regression gate:** the complete suite green on the freshly migrated PostgreSQL database, `./vendor/bin/pint --test` clean, `php artisan route:list` verified if routes changed.
14. **Commit with a conventional message** (`feat(stock): …`, `feat(inventory): …`, `test(phase-7): …`, `docs(phase-7): …`) and **PUSH TO GITHUB in the same session**.
15. **Update the Progress Tracker** with the commit hash; update `docs/11` Phase 7 status when the phase completes; create an ADR in `docs/10` for every architectural decision (decision without ADR is a lost decision). **Gate to the next session:** only when all rules hold.

---

## 3. Session Overview

### 3.1 Dependency graph

```
7.0 GATE (docs/25 + docs/26)
 └─► 7.1 Data model + numbering + policies + tokens + THE MOVEMENT REGISTRY
      ├─► 7.2 Initiate + expected snapshot + freeze (WF-17 s1-2, WF-18)
      │    └─► 7.3 Count + complete (WF-17 s3-4)
      │         └─► 7.4 Submit + adjustment approval + release (WF-17 s5-6, WF-19)
      │              ├─► 7.5 Missing report + recovery (WF-20)
      │              └─► 7.6 Misplaced garment + transfer-discrepancy disposition (WF-21)
      ├─► 7.7 Projection migration + the requested_at decision (docs/16 R3/R4) — independent of 7.2-7.6 in code, sequenced after them so the consistency battery can include the count operations
      └─► 7.8 UI (consumes 7.2-7.6 + 7.7's browser)
           └─► 7.9 Integration & hardening (consumes everything)
```

### 3.2 Why the phase is split this way

- **The registry is a session of its own (7.1)** because it is where the garment state machine changes shape: four previously ungoverned types become governed, one is widened, and the release's target becomes context-driven. Getting that right — with the full battery — before any flow builds on it is the Phase 5 lesson (the damage flow's from-set union drift).
- **The count is split at its three natural transactions (7.2 / 7.3 / 7.4):** initiate (the snapshot + the freeze — one transaction, thousands of garments, the phase's biggest single write), count (many small idempotent scans), decide (the admin's per-line adjustments + the release). Each has its own contention profile and its own tests.
- **Missing/recovery (7.5) and misplaced (7.6) share a mechanism but not a workflow:** both are "a pending adjustment + the admin's approval → a governed movement", but WF-20 starts from a missing garment and WF-21 creates the missing report from a scan at the wrong branch. Splitting them keeps each session's state machine legible; 7.6 also closes the Phase 3 transfer-discrepancy hand-off, whose rows already carry the resolution columns.
- **The projection migration (7.7) is isolated** because it changes how every stock screen READS without changing what any flow writes — the three-way consistency test is its safety net, and it must be the only thing in flight when it lands.
- **UI (7.8) after every service exists** (the 6.7/6.8 pattern: zero business logic in components).

### 3.3 What Phases 1–6 already provide — do NOT rebuild

- **The garment status machine and the append-only movement ledger** (`InventoryMovementService::record()` — the ONE sanctioned garment-state mutation path, ADR-020; the projection sync inside; the `InventoryMovementRecorded` audit event). Phase 7 calls it; it never writes a garment directly.
- **The 19-type movement vocabulary with every Phase 7 type already present** (`InventoryMovement::TYPES` + the constants `TYPE_STOCK_ADJUSTMENT`, `TYPE_STOCK_COUNT_FREEZE`, `TYPE_STOCK_COUNT_RELEASE`, `TYPE_MISSING_REPORT`, `TYPE_RECOVERY`); `determineToStatus()` already maps all five (the release needs the context correction — decision 1). The vocabulary is **app-enforced only** — the live `inventory_movements` table carries NO CHECK constraint on `movement_type` (verified at HEAD `657eb25`: 7 constraints, all keys/FKs); `assertKnownType()` is the gate. docs/03 §3.5 shows a CHECK that does not exist — the gate records the drift (docs/26 §3.1); Phase 7 does not add it (a CHECK on a 10⁶-row ledger is a migration risk for zero gain — the service already refuses unknown types before any write).
- **The garment statuses `frozen` and `missing`** with their scopes, the `NON_SALEABLE_STATUSES` list (rule 2 correction: the Garment constant's own name; the plan's `NON_SALEABLE_STATUSES` was a transcription slip) (a frozen garment is already non-saleable), and the POS's pre-carried refusal copy (`PointOfSale.php:462` — "Garment :barcode is frozen for stock count.").
- **The governed `missing_report` from in_transit** (the WF-7 transfer-shortage path — `TransferService` writes it for garments that did not arrive; 7.1 widens its from-set).
- **`transfer_discrepancies` with the resolution columns pre-carried** (`status` open/investigating/resolved, `investigated_by`, `resolved_by`, `resolution_notes`) — Phase 3 recorded the rows; 7.6 resolves them.
- **The `garment_current_stock` projection + `StockProjectionService`** and the **three-way consistency test** (`tests/Feature/Inventory/ProjectionConsistencyTest.php` — browser / projection / ledger per product×size×branch×status bucket, available/reserved/in_transit tracked today) — 7.7's safety net.
- **The GarmentLookup / GarmentView screens** (Phase 3/5) — the scan surface WF-21's report hangs off.
- **The damage module's every disposition** (Phase 5) — Phase 7 adds NO disposition (see §3.7 decision 18 for the roadmap's "disposition refinement" wording).
- **The lock discipline, the audit-inside/events-after discipline, the number-service pattern** (nine services at advisory offsets 9000000–9000008), **the component kit + the 6.7/6.8 UI patterns**, **the 6.9 integration-test pattern** (a real-days lifecycle, the 5-role matrices, audit completeness, the sensitive sweep, ADR-018, FY gates, docs/06 budgets, the contention consolidation).

### 3.4 Naming conventions (must follow docs/03 exactly)

- Tables: `stock_counts`, `stock_count_lines`, `stock_adjustments` — docs/03 §3.12 EXACTLY, plus the documented docs/03-compatible extension columns the workflows need (the Phase 6 `needs_review`/`reversal_reason` precedent; a docs/03 §3.12 amendment lands in 7.1's commit — decision 5):
  - `stock_counts`: `rejected_by`, `rejected_at`, `rejection_reason` (a whole-count rejection or the initiator's cancellation — the status vocabulary `planned|in_progress|counted|submitted|approved|rejected` stays exactly docs/03's; "cancelled" is `rejected` with the initiator's mandatory reason).
  - `stock_count_lines`: none beyond docs/03 (`garment_id` NULLABLE in docs/03 — an unexpected garment line still carries the scanned garment's id; a line with `expected_status` NULL marks "unexpected").
  - `stock_adjustments`: `status` (`pending|approved|rejected`), `submitted_at`, `rejected_by`, `rejected_at`, `rejection_reason`, `stock_count_line_id` (nullable FK → the exact discrepancy), `evidence_path`, `missing_movement_id` (nullable FK → the original missing report for recovery/misplaced adjustments); **`approved_by` becomes NULLABLE** (docs/03 says NOT NULL — impossible for a PROPOSED-then-decided adjustment; amended in 7.1 with the rationale in the migration docblock).
- Number format: `CNT-{YY}-{NNNNN}` (advisory offset **9000009**, `StockCountNumberService`, the `ReturnNumberService` pattern verbatim, FY-scoped by the ACTIVE fiscal year at initiation — a count is never back-dated; a closed active FY refuses). The full advisory-offset registry after this phase: 9000000 FY · 9000001 Sale · 9000002 Transfer · 9000003 OnlineOrder · 9000004 CourierSettlement · 9000005 RET · 9000006 DMG · 9000007 EXP · 9000008 SPAY · **9000009 CNT (new)**. Adjustments and recoveries carry NO number (docs/03 gives them none): they reference the count (`stock_count_id`), the line, or the missing movement.
- Ledger references (movement `reference_type` values): `'stock_count'` (freeze + release movements reference the count), `'stock_adjustment'` (adjustment + recovery movements reference the `stock_adjustments` row — a recovery IS an approved restore adjustment; the `recovery` movement's reference points at the adjustment whose `missing_movement_id` points back at the missing report). Matching the existing `'sale_invoice'`/`'return'`/`'cash_handover'` conventions.
- Audits: `stock_count.initiate`, `stock_count.count`, `stock_count.complete`, `stock_count.submit`, `stock_count.approve`, `stock_count.reject`, `stock.adjustment.approve`, `stock.adjustment.reject`, `garment.missing`, `garment.recover`, `garment.misplaced`, `transfer.discrepancy.investigate`, `transfer.discrepancy.resolve` — categories `inventory` (the `stock_count.`/`stock_adjustment.`/`garment.` prefixes extend the existing map) and `transfers` (the existing prefix). No new audit VERB outside this list without a docs/04 pointer.
- Module paths: `app/Modules/StockCount/` (NEW module — rule 2 correction: the Phase 0 slot parked in AppServiceProvider at HEAD 657eb25 is `// \App\Modules\StockCount\StockCountServiceProvider::class,` — the slot's own name is the authority, the plan's `StockControl` spelling pre-dates it — `StockCount`, `StockCountLine`, `StockAdjustment` models; `StockCountService`, `StockCountNumberService`, `StockAdjustmentService`, `GarmentRecoveryService`, `MisplacedGarmentService`; `StockCountServiceProvider` with the migration + policy slots); the transfer-discrepancy resolution lives in `app/Modules/Transfers/Services/TransferDiscrepancyService.php` (the rows are the Transfers module's). Livewire under `resources/views/livewire/stock-count/` (rule 2 correction, same reason).

### 3.5 Permission matrix expectation (from docs/05 §4 + RolePermissionSeeder — enforced via Policies)

| Action | Token | main_branch_admin | branch_supervisor | salesperson | online_team | online_supervisor |
|---|---|---|---|---|---|---|
| Initiate stock count | `stock_count.initiate` | Yes | Yes (own branch) | No | No | Yes (docs/05 — **NOT yet in the seeder**: the 7.1 grant correction) |
| Apply stock count freeze | `stock_count.freeze` | Yes | Yes (own branch) | No | No | Yes (docs/05 — **NOT yet in the seeder**: the 7.1 grant correction) |
| Count (scan / record findings) | `stock_count.count` — **NEW** | Yes | Yes (own branch) | Yes (own branch) | Yes (online channel) | Yes (online channel) |
| Submit count with reasons | `stock_count.submit` — **NEW** | Yes | Yes (own branch) | No | No | Yes (online channel) |
| Report a misplaced garment | `garment.missing.report` — **NEW** | Yes | Yes | Yes | Yes | Yes |
| Submit a recovery report | `garment.recovery.submit` — **NEW** | Yes | Yes (own branch) | No | No | Yes (online channel) |
| Approve / reject adjustments, counts, recoveries, location corrections | `inventory.adjust.approve` (admin) | Yes | No | No | No | No |
| Investigate transfer discrepancies | `stock_count.initiate` (supervisor+ read/investigate) + `inventory.adjust.approve` to resolve | Yes | Yes (own branch) | No | No | Yes (online channel) |
| View counts / adjustments (read) | derived: the submit token OR the approve token, branch-scoped (the 6.x read-scoping rule — no new tokens) | Yes | own branch | own counting sheets only | online channel | online channel |

Read scoping: a salesperson sees the count sheets they are counting on; a supervisor their branch's counts and adjustments; the online supervisor the channel's; the admin everything. Purchase cost and supplier data never appear on any of these screens (docs/05 §4.1).

### 3.6 New permission tokens — the docs/05 amendment plan

**FOUR new tokens** — a genuine matrix hole, amended openly (the docs/23 §3.6 rule: "if implementation discovers a genuine hole, the fix is a docs/05 token-list amendment + seeder update + matrix tests in the SAME commit"). docs/05 §4 has rows only for initiate / freeze / approve-adjustment; the workflows need counting staff, submission, the misplaced report and the recovery submission, and none of the existing tokens expresses them (a salesperson counts but must not initiate; a supervisor submits but the admin approves). The amendment lands in **7.1**: docs/05 §3.5 (the token list) + §4 (the matrix rows above) + `RolePermissionSeeder` (the four tokens with their role grants) + the matrix tests. The `module` field: `stock_count` for the two count tokens, `inventory` for the two garment tokens.

**ONE seeder drift correction** (not a new token): docs/05 §4 grants `stock_count.initiate` and `stock_count.freeze` to the online supervisor; the seeder grants them only to admin + branch supervisor (verified at HEAD `657eb25`). 7.1 adds the online supervisor's grants so the online channel can be counted (the matrix is the authority; the 5.7 precedent for grant corrections landing with the session that first operates the flow).

### 3.7 Key design decisions resolved in this plan (Appendix-B style)

1. **The freeze is STATUS-based and the release is context-driven.** A freeze sets every freezable in-scope garment to `frozen` through a `stock_count_freeze` movement (`available|clearance → frozen`); the release writes `stock_count_release` movements whose target is the count line's recorded `expected_status` (`frozen → available` or `frozen → clearance`) — `determineToStatus(STOCK_COUNT_RELEASE)` moves from the hard-coded `available` to `$context['to_status'] ?? available` in 7.1. The snapshot and the freeze are ONE transaction: the in-scope garment rows are locked ascending, the lines are written from the LOCKED truth (expected status / branch / location), the freeze movements are recorded, the count number is taken — commit. A POS sale racing the freeze either loses (55P03 → the named refusal; its garment was frozen first) or wins before the lock (the garment is then `sold`, not in the freezable set, and gets no line). REJECTED: a separate `stock_freezes` table or a `frozen_at` flag on garments (docs/03 has neither; every sale/transfer/online path would need a new guard branch — the `frozen` status is already refused by `canBeSold()`, by `ALLOWED_FROM_STATUSES[reservation] = [available]`, and by the POS copy that has existed since Phase 3); a per-garment freeze table (schema growth for what the count lines already record).
2. **The freezable set is `available|clearance`; the expected set is everything physically at the branch.** A count's expected lines cover every garment whose `current_branch_id` is the branch and whose status is in the PRESENT set — `available`, `clearance`, `reserved`, `damaged`, `under_inspection`, `returned_to_supplier` (a `disposed` garment is gone; a `missing` one is already flagged; a `sold` one belongs to a customer; a `frozen` one belongs to another open count — none is expected). Only `available|clearance` garments are frozen (the others are already blocked from normal sale; freezing a `reserved` garment would break the transfer that owns it, and WF-18's "in-progress transactions complete or are abandoned" is honored by never touching them). `in_transit` garments are at no branch and are excluded. Garments that BECOME present during a freeze (a return restores one to available, a transfer receive lands one) are not frozen — they surface as `unexpected` lines at count time, which is the honest outcome and the count's own safety net (recorded as a known, tested limitation). REJECTED: freezing every present garment (breaks in-flight transfers and the damage flow); excluding reserved garments from the expected set (the counter would find a garment the count pretends does not exist).
3. **The count never changes balances; the missing flag is a STATUS fact applied at SUBMISSION.** WF-17's post-condition holds: initiating, counting and completing a count write zero balance changes (the freeze is a status block, not a balance change — the projection's `frozen` bucket is a status bucket). When the supervisor SUBMITS the count — having reviewed and reasoned every discrepancy — the `missing` lines are applied: each missing garment gets a `missing_report` movement (`→ missing`) under its lock, in the same transaction as the submission. REJECTED: flagging at completion (the supervisor has not reviewed or reasoned yet; a scan missed by a careless counter would mark a present garment missing); flagging only at admin approval (until then the system shows a phantom garment as sellable — the POS would accept the barcode and the sale would fail at the physical scan; the status must tell the truth the moment the count says so).
4. **Adjustments are the admin's explicit, reasoned, per-line decisions — the ONLY writers of `stock_adjustment` movements.** WF-19 literal: the admin decides each submitted discrepancy; an approval writes the `stock_adjustments` row AND the governed movement in one transaction under the garment lock; a rejection records the reason and leaves the garment untouched. The four adjustment types map to movement shapes: `status_change` → a `stock_adjustment` movement to the admin's chosen status; `location_change` → a `stock_adjustment` movement with `to_branch_id`/`to_location_id` from the admin (status unchanged); `write_off` → a `stock_adjustment` movement to `disposed` (the garment is gone for good); `restore` → a `recovery` movement (`missing → available`, to-branch = where it was found) — the `recovery` type exists for exactly this and WF-20 names it. REJECTED: supervisor-side adjustments (the BRD's fraud rule — "only the Main Branch Admin approves adjustments"); automatic adjustment on count completion (violates "stock count does not automatically change balances").
5. **Adjustments are PROPOSED then DECIDED — `stock_adjustments` gains `status` + a nullable `approved_by` (a docs/03 §3.12 amendment).** The recovery report (WF-20 step 3d: "Supervisor submits recovery report") and the misplaced report (WF-21 step 3a) are adjustments that exist BEFORE the admin decides them; docs/03's `approved_by BIGINT NOT NULL` cannot represent a pending row. 7.1 amends docs/03 §3.12 in the same commit as the migration (nullable `approved_by`, `status`, `submitted_at`, `rejected_by/at`, `rejection_reason`, `stock_count_line_id`, `evidence_path`, `missing_movement_id`) with the rationale in the migration docblock — the Phase 6 extension-column precedent. REJECTED: a separate `recovery_reports` table (speculative schema; the recovery IS an approved restore adjustment).
6. **Recovery preserves the missing report forever.** A recovery starts from a `missing` garment (from a count's submission or a transfer shortage — both wrote a `missing_report` movement); the supervisor's verification creates a pending `restore` adjustment whose `missing_movement_id` points at that movement; the admin's approval writes the `recovery` movement and marks the adjustment approved; a rejection records the reason and the garment stays missing. The ledger shows both rows forever (append-only); nothing is deleted or overwritten. REJECTED: flipping the original missing movement (append-only violation); a `found` status (the garment is `available` where it is — the recovery movement says so).
7. **A misplaced garment is a missing report at the recorded branch + a pending location correction — zero new tables.** WF-21: any staff member scans a barcode at a branch that is not the garment's recorded branch → `reportMisplaced()`: the garment is physically NOT at its recorded branch, so it is reported missing there (`missing_report` movement, notes naming the found branch) and a pending `location_change` adjustment is created (to-branch = the found branch, evidence optional); the admin investigates (the movement history) and approves → a `stock_adjustment` movement (`missing → available` at the found branch) — or rejects (stays missing; physical handling offline). "A valid barcode proves identity, not authority": the finding branch never claims the garment without the approval. The garment can never appear available at two branches — it is `missing` from the moment of the report. REJECTED: a `misplaced_reports` table (docs/03 has none); marking it `under_inspection` (the damage flow owns that status — Phase 5's inspection custody); leaving it available at the recorded branch until the admin acts (the phantom-stock problem decision 3 rejects).
8. **The transfer-discrepancy disposition is documentation-first on the pre-carried columns.** `TransferDiscrepancyService::investigate()` (supervisor+ → `investigating`, `investigated_by/at`, notes) and `::resolve()` (admin → `resolved`, `resolved_by/at`, `resolution_notes`, a decision: `found_here` / `found_elsewhere` / `written_off` / `no_action`) — the ORIGINAL row's garment lists are never mutated. The garments' own paths are the existing ones: a shortage's garments are already `missing` (TransferService) → recovery (7.5) or write-off; excess garments already sit `available` at the receiving branch — the Phase 3 flow received them — and an admin's `location_change`/`write_off` decision disposes of them; wrong-item garments ride the same decisions. REJECTED: new columns beyond notes/decision (the Phase 3 table already carries the resolution surface); automatic dispositions.
9. **Numbering: CNT-{YY}-{NNNNN}, the active FY at initiation; adjustments carry no number.** `StockCountNumberService` (offset 9000009) resolves the ACTIVE fiscal year when the count is initiated — a count is a "now" document (you cannot count a branch yesterday); a closed active FY refuses with the named message (the sales/EXP/SPAY precedent). Adjustments and recoveries reference their count / line / missing movement (docs/03 gives them no number column) — no number service for them.
10. **Tokens: four NEW + one seeder correction, amended openly (§3.6).** The matrix hole is genuine; the amendment lands in 7.1 with docs/05 + seeder + matrix tests in one commit.
11. **The registry: four types governed, one widened, the release context-driven — the allow-list unchanged.** 7.1 registers `stock_count_freeze => [available, clearance]`, `stock_count_release => [frozen]`, `stock_adjustment => [available, clearance, missing, damaged]` (the admin's correction may start from a sellable, a missing, or a damaged garment — a selective count can expect any present status; `to_status` from context, validated against the adjustment type's legal targets), `recovery => [missing]`, and WIDENS `missing_report => [in_transit, available, clearance, frozen]` (the transfer path keeps in_transit; the count's submission and the misplaced report add the sellable and frozen statuses). `determineToStatus()` gains the context-driven release. `GarmentWriterGuardTest`'s allow-list does NOT change.
12. **The projection migration rides the extended three-way test; the index decision is measured.** 7.7 moves `CrossBranchStockBrowser` and `StockProjectionService::getAvailableStockForBranch()` onto `garment_current_stock` ONLY after the consistency battery tracks `frozen` and `missing` too and drives a count → freeze → adjustment → recovery sequence before asserting agreement (docs/19 §3.7 decision 7's hook). The R4 `requested_at` decision: seed a realistic volume, run EXPLAIN (ANALYZE, BUFFERS), record the numbers in the session's commit; `CREATE INDEX CONCURRENTLY` only if a trigger condition is met (row volume ~10⁵+, p95 > 100 ms, or a user report) — never speculatively.
13. **Time and FY: counts are "now" documents; the ledger's timestamps stay app-side.** `stock_counts.started_at/submitted_at/approved_at`, the lines' timestamps and the movements' `performed_at` are stamped app-side `now()` (decision 16 of Phase 6 carried forward — never `useCurrent()`); the operational lists (open counts, the approval queue) pin non-admins to today (ADR-018); the count history is a transactional search (any date, branch-scoped). The CNT number's FY is the active year (decision 9).
14. **Audit inside / events after — the verb list closed.** Every action audits inside its transaction with the inventory/transfers category; the domain events (`StockCountInitiated`, `StockCountCompleted`, `StockCountSubmitted`, `StockCountDecided`, `StockAdjustmentDecided`, `GarmentReportedMissing`, `GarmentRecovered`, `GarmentReportedMisplaced`, `TransferDiscrepancyResolved`) dispatch after commit with primitive payloads. A rolled-back freeze / submit / approval leaves zero audit rows and zero movements (tested with a forced failure — the 6.9 pattern).
15. **The online channel counts the same way.** The online supervisor initiates/freezes/submits on the channel (the 7.1 grant fix); the channel's present garments (`available` for future online sales, `reserved` for confirmed orders awaiting dispatch) are expected; only `available` ones are frozen — an online confirmation reserves `available` only, so a frozen channel garment is refused by the state machine with the named copy.
16. **The frozen refusal copy is named everywhere a non-sellable garment is refused.** The POS has had "frozen for stock count" since Phase 3; 7.2 adds the status-specific copy to the transfer-request, transfer-dispatch, online-confirmation and return paths' refusals (`GarmentNotAvailableException` carries the status; the services' messages name it) — the WF-18 requirement "blocked with message" holds on every path, tested.
17. **Bulk clearance campaigns are re-deferred to the Phase 9/10 planning surface.** The `clearance_mark` note in `InventoryMovementService` ("bulk clearance campaigns are Phase 7") refers to marking many garments clearance at once — a pricing/catalog campaign, not a stock-control workflow; the Phase 7 roadmap tasks do not include it. 7.1 moves the `@deferred` pointer to Phase 9/10 with the semantics recorded (a bulk `clearance_mark` from `available` — the per-garment damaged-stock marking from Phase 5 stays the only writer until then) — honest deferral with a paper trail, never a silent drop.
18. **The roadmap's "Damaged Stock (disposition refinement)" module line adds NO disposition.** Phase 5 delivered every docs/04 disposition; the refinement Phase 7 actually owns is the stock-count integration: a count line that finds a garment in a different status (`wrong_status`) is corrected by the admin's `status_change` adjustment — it creates NO damage report (a damage report is a Phase 5 custody document with its own flow; a count is not a damage report). Recorded so no session invents a new disposition.

### 3.8 The Phase 7 anchor inventory (verified 27 December 2026 at HEAD `657eb25` — the gate's fact base)

Every boundary earlier phases parked for this phase, with its code location. Session 7.0 re-verifies each in `docs/26`; Sessions 7.1-7.7 consume them:

| # | Anchor | Location |
|---|---|---|
| 1 | The ungoverned movement types — "A movement whose type is absent from the map is NOT yet governed by any implemented workflow (stock counts, adjustments — Phases 7–8) and stays unrestricted until its owning phase defines its rules" | `app/Modules/Inventory/Services/InventoryMovementService.php` :24-26 (docblock), the `ALLOWED_FROM_STATUSES` map :31+ — `stock_count_freeze`/`stock_count_release`/`stock_adjustment`/`recovery` ABSENT, `missing_report => [in_transit]` only (reflection-verified at HEAD) |
| 2 | The known-but-ungoverned pass-through — "Known-but-ungoverned types (Phases 5–8, see ALLOWED_FROM_STATUSES) continue to pass until their owning phase maps them" | `InventoryMovementService.php` :193-195 |
| 3 | Bulk clearance campaigns — "bulk clearance campaigns are Phase 7" (the `clearance_mark` note) — RE-DEFERRED by decision 17 | `InventoryMovementService.php` :124 |
| 4 | `determineToStatus()` — the release hard-coded `=> Garment::STATUS_FROZEN`'s counterpart `STATUS_AVAILABLE` (:349-350 region), `stock_adjustment` already context-driven | `InventoryMovementService.php` :330-352 |
| 5 | The projection migration — "Migrating read paths onto the projection is a deliberate Phase 7 decision (docs/11 Phase 7), gated by the three-way consistency test" | `app/Modules/Inventory/Services/StockProjectionService.php` :124-127 |
| 6 | The transfer discrepancy hand-off — "Full investigation/disposition is Phase 7 (Stock Control); Phase 3 only records the discrepancy and surfaces it" | `app/Modules/Transfers/Models/TransferDiscrepancy.php` :13-14; `app/Modules/Transfers/Database/Migrations/2025_01_01_000062_create_transfer_discrepancies_table.php` :18; `app/Modules/Transfers/Services/TransferService.php` :516-519 ("Shortage and excess are semantically different investigation cases (Phase 7 disposition)") |
| 7 | The pre-carried resolution columns on `transfer_discrepancies` — `status` open/investigating/resolved, `investigated_by`, `resolved_by`, `resolution_notes` (Phase 3 built Phase 7's resolution surface) | migration 000062 :20-23, :31 |
| 8 | docs/16 §3 deferred-work rows — "Migrate CrossBranchStockBrowser aggregate (and `StockProjectionService::getAvailableStockForBranch`) onto `garment_current_stock` — Phase 7"; "`requested_at` / composite index on `transfer_requests` — Phase 7+ / operations (trigger conditions)"; "Register Phase 6/7/8 types (`stock_adjustment`, `stock_count_freeze/release`, … `recovery` …) — Phases 7–8 (Phase 6's share NONE, delivered in 6.9)" | `docs/16-phase-3-remaining-risks-remediation-plan.md` :115, :116, :118 |
| 9 | The Phase 5 projection hook — "Projection migration hook (Phase 7): Phase 5 adds new status-mix buckets … the browser/projection migration remains Phase 7's work with those buckets as additional safety-net assertions" | `docs/19-phase-5-session-breakdown.md` :767 |
| 10 | The POS frozen copy, pre-carried since Phase 3 — `Garment::STATUS_FROZEN => __('Garment :barcode is frozen for stock count.')` | `app/Modules/Sales/Http/Livewire/POS/PointOfSale.php` :462 (the `STATUS_MISSING` copy :461) |
| 11 | The garment statuses + scopes — `STATUS_MISSING`, `STATUS_FROZEN` in `STATUSES` and `NON_SALEABLE_STATUSES`, the `missing()`/`frozen()` scopes, `isMissing()` | `app/Modules/Inventory/Models/Garment.php` :48, :50, :68-69, :84-85, :211, :216, :277 |
| 12 | The movement type constants — `TYPE_STOCK_ADJUSTMENT`, `TYPE_STOCK_COUNT_FREEZE`, `TYPE_STOCK_COUNT_RELEASE`, `TYPE_MISSING_REPORT`, `TYPE_RECOVERY` (in `TYPES` since Phase 1) | `app/Modules/Inventory/Models/InventoryMovement.php` :42-50 |
| 13 | The governed `missing_report` from in_transit — the WF-7 shortage writer ("received garments and TYPE_MISSING_REPORT for missing ones (never silently …)") | `app/Modules/Transfers/Services/TransferService.php` :33, :489 |
| 14 | The docs/11 Phase 7 carry-forward list — the three docs/16 rows restated under "Carry-forward work from Phase 3 (docs/16 §3)" | `docs/11-development-roadmap.md` §Phase 7 |
| 15 | The online supervisor's count grants — docs/05 §4 "Initiate stock count / Apply stock count freeze: online supervisor Yes" vs the seeder (admin + branch supervisor only — the DRIFT 7.1 corrects) | `docs/05-security-design.md` :233-234; `database/seeders/RolePermissionSeeder.php` :127-128 (tokens), :179 (the supervisor grant list — no online-supervisor grant) |
| 16 | The docs/03 movement CHECK that does not exist — `inventory_movements.movement_type` has NO CHECK in the live DB (7 constraints, all keys/FKs); the vocabulary is `InventoryMovement::TYPES` + `assertKnownType()` (app-enforced) | `docs/03-database-design.md` :445-454 vs the live schema at HEAD; `InventoryMovementService.php` :190-195 |

---

## Session 7.0: Phase 7 Pre-Implementation Safety Review (GATE)

**Goal:** Before any stock-control code: evidence every `@deferred(Phase 7)` anchor at HEAD, re-prove the baseline, extract the stock-chain fact base mechanically (the live movement vocabulary, the governed-type map, the status machine, the token grants, the writer allow-list, the projection/browser code paths), decide the design cruxes in writing with rejected alternatives, and bind the index/performance/timezone plan — `docs/26-phase-7-pre-implementation-safety-review.md`, the docs/18/20/24 pattern.

**Estimated time:** 2-3 hours

### Prerequisites
- Phase 6 closed (`657eb25`, pushed, 1,923/10,919).

### Deliverables
1. `docs/25-phase-7-session-breakdown.md` (this document — 10 sessions 7.0-7.9, the 18 design decisions, the 16-anchor inventory, the token amendment plan).
2. `docs/26-phase-7-pre-implementation-safety-review.md` — the five checklist items: anchors verified / baseline re-proven / the stock-chain fact base / the cruxes decided / the extension-points plan; the GATE VERDICT.
3. `docs/11` Phase 7 annotated with the gate result; `docs/CURRENT-STATUS.md` next actions → Session 7.1.

### Acceptance criteria — Session 7.0
- [x] `docs/26` exists with all five items checked, each carrying a code reference and named evidence (the 16 anchors read verbatim at HEAD `657eb25`).
- [x] All design cruxes decided in writing with the rejected alternatives documented (§3.7 decisions 1-18; the gate restates them binding).
- [x] Full suite green on fresh PostgreSQL (1,923/10,919 exact — one uninterrupted run, 424.13s) + Pint 472 clean — evidence quoted in docs/26 §0/§2/§6.
- [x] No feature code, no schema change, no route change in this session's diff (route:list 128 unchanged).
- [x] Committed AND pushed (`docs(phase-7): session breakdown + pre-implementation safety review — gate PASS, anchors evidenced, cruxes decided` — `d441e85`).

---

## Session 7.1: Stock-Control Data Model, Numbering, Policies + the Movement Registry

**Goal:** Land the three stock-control tables per docs/03 §3.12 (with the documented amendment — decision 5), the new `StockCount` module skeleton (models, provider, policies, events), the `CNT` number service, the docs/05 token amendment + the seeder grants, the audit map — and THE MOVEMENT REGISTRY: the four ungoverned types governed with the full transition battery, `missing_report` widened, the release context-driven, the allow-list unchanged. NO business flows.

**Estimated time:** 4-5 hours

### Prerequisites
- Session 7.0 gate PASS.

### Deliverables

**1. Migrations (3 tables, docs/03 §3.12 EXACTLY + the amendment):**
- `stock_counts` (count_number UNIQUE, branch_id, scope_type CHECK full|selective, scope_filter JSONB, freeze_type CHECK none|full_branch|selective, freeze_started_at/released_at, expected_count/physical_count/discrepancy_count, status CHECK planned|in_progress|counted|submitted|approved|rejected, initiated_by/counted_by/verified_by/approved_by, started_at/completed_at/submitted_at/approved_at, created_at) + the extension columns `rejected_by`, `rejected_at`, `rejection_reason` (decision 5). NO `useCurrent()` — every timestamp app-side (decision 13).
- `stock_count_lines` (garment_id NULLABLE, expected_status/expected_branch_id/expected_location_id (docs/03 has expected_branch_id; add expected_location_id — the WF-17 "expected location"), physical_status, physical_location_id, was_found, discrepancy_type CHECK none|missing|unexpected|wrong_location|wrong_status, reason, evidence_path, created_at) — `UNIQUE(stock_count_id, garment_id)` (one line per garment per count — the idempotent-scan backstop), indexes per docs/24 §5.1-style plan (the gate binds it).
- `stock_adjustments` (stock_count_id NULLABLE, garment_id, adjustment_type CHECK status_change|location_change|write_off|restore, from/to_status, from/to_branch_id, from/to_location_id, reason NOT NULL, submitted_by, approved_by NULLABLE, approved_at, created_at) + the extension columns `status` CHECK pending|approved|rejected, `submitted_at`, `rejected_by`, `rejected_at`, `rejection_reason`, `stock_count_line_id` (nullable FK), `evidence_path`, `missing_movement_id` (nullable FK → inventory_movements.restrictOnDelete).
- The GENERATED columns: `stock_counts.discrepancy_count` is a stored count? docs/03 defines it as INT — written by the completion from the derived lines (not GENERATED — the derivation needs the line semantics); record the choice.
- **docs/03 §3.12 amended in the same commit** (the nullable `approved_by` + the extension columns, the rationale).

**2. `StockCountNumberService`** — `CNT-{YY}-{NNNNN}`, offset 9000009, the active FY at initiation (closed FY refused by name), the registry docblock updated.

**3. Models + module:** `StockCount`, `StockCountLine`, `StockAdjustment` (relations, `$timestamps` per docs/03 — `stock_count_lines` has created_at only; `stock_adjustments` created_at only → `$timestamps = false` with app-side stamps), `StockCountServiceProvider` (migrations + the central-route convention note), the nine events with primitive payloads.

**4. Policies:** `StockCountPolicy` (initiate / freeze / count / submit / approve / viewAny / view with the branch scoping), `StockAdjustmentPolicy` (propose / recoveryReport / misplacedReport / approve / viewAny / view), `TransferDiscrepancyPolicy` (investigate / resolve / viewAny) — registered in `AuthServiceProvider`'s map; the five-role matrix asserted policy-by-policy.

**5. The token amendment (§3.6):** docs/05 §3.5 + §4 (the four new rows + the matrix) + `RolePermissionSeeder` (the four tokens; the online supervisor's `stock_count.initiate`/`freeze` correction) + the matrix tests; the `inferCategory()` map (`stock_count.` → inventory, `garment.` → inventory, `transfer.discrepancy.` → transfers) proven.

**6. THE MOVEMENT REGISTRY (rule 11):** `ALLOWED_FROM_STATUSES` += `stock_count_freeze => [available, clearance]`, `stock_count_release => [frozen]`, `stock_adjustment => [available, clearance, missing, damaged]`, `recovery => [missing]`; `missing_report` widened to `[in_transit, available, clearance, frozen]`; `determineToStatus(STOCK_COUNT_RELEASE) => $context['to_status'] ?? available` (validated: the target must be a SELLABLE status — available|clearance — a release may not smuggle a garment into any other status); the full transition battery per type (every legal from-status → the exact to-status + projection row; every illegal one → the named refusal, zero side effects); the drift guard (the Phase 5 pattern: the map's union pinned); `GarmentWriterGuardTest` allow-list UNCHANGED (asserted by the test staying green with the same four entries); the `@deferred` pointers consumed (anchors 1, 2, 3, 4, 11, 12, 13, 16 — the bulk-clearance note re-deferred to Phase 9/10).

### Acceptance criteria — Session 7.1
- [x] Schema conformance proven against live PostgreSQL (every docs/03 §3.12 column, the CHECKs, the FKs, the UNIQUE line backstop, the extension columns; the amendment in docs/03 — StockCountSchemaTest, 25 tests, raw 23514/23505 proofs with negative controls).
- [x] CNT numbering sequential within the FY, restarting per FY, closed-FY refusal named AND counter-free (StockCountNumberServiceTest, 6 tests; the offset registry 9000000-9000009 drift-guarded).
- [x] The four new tokens + the seeder correction: the five-role matrix per policy method (the three policies — StockCountPolicyMatrixTest, 22 tests), docs/05 amended.
- [x] The registry: the full transition battery for the four governed types + the widened `missing_report` + the context-driven release (including the release's target validation — the named refusal); the allow-list unchanged (MovementRegistryTest, 21 tests — the whole-map drift guard; the guard test green with the same four entries).
- [x] Audit categories proven; events declared (StockCountAuditMappingTest, 8 tests — the Phase-1-preset stock_count category; the nine primitive payloads).
- [x] Full suite green on fresh PostgreSQL, Pint clean. Committed AND pushed (2,001/12,105 — ONE uninterrupted run, 436.16s; route:list 128 unchanged).

---

## Session 7.2: Stock Count Initiate — Expected Snapshot + Freeze (WF-17 steps 1-2, WF-18)

**Goal:** `StockCountService::initiate()` — the scope resolution, the ONE-transaction expected snapshot from the locked truth, the freeze (WF-18) for the freezable set, the named refusals (an open count already at the branch, an empty scope, a branch mismatch, a closed FY), the audit + event, and the frozen refusal copy on every path that refuses a non-sellable garment. The phase's biggest single write, budgeted and measured.

**Estimated time:** 4-5 hours

### Prerequisites
- Session 7.1 complete.

### Deliverables

**1. `StockCountService::initiate(User $supervisor, Branch $branch, string $scopeType, ?array $scopeFilter, string $freezeType, ?string $notes): StockCount`**
- Authority (`stock_count.initiate` + the own-branch rule; the admin any branch; the online supervisor the channel) and validations BEFORE the transaction: scope_type/freeze_type vocabulary; `selective` requires a non-empty filter (products / sizes / garment_ids) and resolves to at least one garment; freeze_type `selective` only with a `selective` scope; no OPEN count (`planned|in_progress|counted|submitted`) at the branch — the named refusal (one count at a time per branch — the snapshot would otherwise be ambiguous); the active FY open (CNT number).
- THE TRANSACTION (decision 1): resolve the in-scope garment ids (full: every PRESENT-set garment at the branch — decision 2; selective: the filter ∩ the branch ∩ the PRESENT set) → lock them `lockForUpdate()` in ascending id order → write the lines from the LOCKED truth (`expected_status`, `expected_branch_id`, `expected_location_id`, `was_found = false`, `discrepancy_type = none`) → if freeze: `InventoryMovementService::record(TYPE_STOCK_COUNT_FREEZE)` for each `available|clearance` garment (context: reference `stock_count` + id, performed_by) — the non-freezable present garments get lines but NO freeze movement → `freeze_started_at`, `started_at`, `status = in_progress`, the counts → the `stock_count.initiate` audit inside (payload: scope, expected count, frozen count, skipped-not-freezable count) → commit → `StockCountInitiated` after.
- Chunking: for a full count (thousands of garments) the inserts are chunked (500/batch) but the LOCK set is one transaction — the lock-order rule admits no partial freeze.
- The named refusals as a typed `StockCountException` (the 6.2 convention).

**2. The frozen refusal copy on every path (decision 16):** `TransferService::createRequest` (the reservation refusal), `OnlineOrderService::confirmOrder` (the sourcing refusal), the return's garment checks — wherever `GarmentNotAvailableException`/the status check refuses a non-available garment, the message names "frozen for stock count" for `STATUS_FROZEN` (the POS already does) — tested per path.

**3. Contention suite (`tests/Concurrency/StockCountFreezeConcurrencyTest.php`):** freeze-initiate vs POS sale on the same garment (the sale blocks 55P03 → refuses with the frozen copy; the reverse order: the sale wins → the garment is sold, no line, not frozen); two concurrent initiates at one branch (exactly one count — the open-count guard under the lock); freeze vs transfer dispatch of a reserved garment (the reserved garment is not frozen → the dispatch proceeds — the decision-2 proof).

**4. Performance (docs/06):** the snapshot + freeze of 1,000 garments completes under a measured, recorded budget (target < 3 s on the harness; the number recorded in the commit message) and the scan-side lookups stay < 200 ms (7.3).

### Acceptance criteria — Session 7.2
- [x] Full + selective counts produce exact expected lines from the locked truth; the PRESENT-set rule and the freezable rule proven line by line (reserved/damaged present-not-frozen; in_transit excluded; sold/missing/frozen excluded).
- [x] The freeze blocks a POS sale by status with the named copy; the release path (7.4) restores `clearance` as `clearance` (the battery in 7.1 pins the mechanism; 7.2 proves the count lines carry the expected status).
- [x] One open count per branch (the named refusal, contention-proven).
- [x] Audit inside / event after; a failed initiate (an exception mid-transaction) leaves ZERO lines, ZERO freeze movements, ZERO audit rows.
- [x] The 1,000-garment budget measured and recorded.
- [x] Full suite green on fresh PostgreSQL, Pint clean. Committed AND pushed.

### Execution notes — Session 7.2 (recorded with the implementation, 27 December 2026)

- **The one-open-count guard serializes on the BRANCH row.** The plan placed the guard among the pre-transaction validations; a pre-transaction check cannot stop two concurrent initiates (there is nothing to lock). The service keeps the fail-fast check AND re-runs the guard under `SELECT … FOR NO KEY UPDATE` on the branch row, taken FIRST inside the transaction — two initiates serialize there and the loser finds the winner's committed count (the two-connection test). FOR NO KEY UPDATE, not FOR UPDATE: every FK insert referencing the branch (a sale invoice, a receipt) takes `FOR KEY SHARE` on the branch row and must not block for the snapshot's length. ADR-031 §4.
- **`full_branch` freeze on a `selective` scope is LEGAL** (docs/03 defines the two vocabularies independently; WF-18 step 2 names "full branch or selective garments" as the freeze scope): the lines cover the selective subset, the freeze covers every sellable at the branch — so the 7.4 release must iterate the count's `stock_count_freeze` movements, not the lines. Only a `selective` freeze on a `full` scope is refused by name. ADR-031 §2.
- **The freeze reason has no `stock_counts` column** (docs/03 §3.12 gives none): the initiate's notes are the freeze movements' ledger notes and the `stock_count.initiate` audit's reason — WF-18 step 3's freeze record is the count row plus its freeze movements. ADR-031 §6.
- **The budget: the query cost model PINNED, the wall time RECORDED.** 1,000 garments (full scope, full-branch freeze): **3,324 ms wall standalone on the sandbox harness; 5,021 queries — 5.02 per garment, the pinned model** (movement INSERT, garment UPDATE, its `garment.update` audit, the projection UPSERT, the `inventory.movement` audit) + a constant. The plan's 3 s target is not met on this sandbox (~0.4 ms per query round trip; the same test measured 7.1 s inside the full-suite run under load) and would be on a typical harness; the budget test asserts the QUERY COUNT (deterministic — a per-garment re-read breaks it) and a 10 s sanity ceiling, and records the number. The projection sync became ONE upsert (`INSERT … ON CONFLICT (garment_id) DO UPDATE`, was SELECT + UPDATE) — one fewer query on EVERY movement in the system, end state identical, the three-way consistency battery unchanged and green. ADR-031 §5.
- **The frozen copy needed two more sites than the plan named:** the online order CREATION's source-branch check and the confirmation's PRE-SELECTION refuse a frozen garment before the under-lock check is ever reached (the garment is no longer "available stock") — both now name the freeze (failure-path-only queries, zero happy-path cost). The under-lock sites keep the copy for the genuine race. ADR-031 §7.
- **Small supporting changes:** `StockCountNumberService::assertOpen()` became PUBLIC (the ExpenseService pattern — the closed-FY refusal fires BEFORE the transaction); `StockCount` gained datetime casts for its app-side stamps (decision 13 — `isFrozen()` and the 7.3/7.4 state checks compare datetimes, never raw strings); `StockCountException` gained the `no_active_fiscal_year` shape (the 15th) and `emptyScope`'s copy now covers a full count of an empty branch.
- **ADR-031 recorded in this session** — the gate assigned it to 7.1 but 7.1's commit did not create it; it now covers the registry from-sets (7.1) AND the initiate decisions (7.2). Rule 15's gap closed, named.
- **Numbers:** suite **2,001/12,105 → 2,049/12,472** on fresh PostgreSQL (ONE uninterrupted run, 451.96s); Pint 503 files clean; route:list 128 unchanged (service-only session — the 7.8 UI builds on it).

---

## Session 7.3: Physical Count + Completion (WF-17 steps 3-4)

**Goal:** The counting staff's scan surface as a service — idempotent findings (expected / unexpected / wrong location), the completion with the four derived discrepancy types and the counts — and the < 200 ms barcode lookup budget.

**Estimated time:** 4 hours

### Prerequisites
- Session 7.2 complete.

### Deliverables

**1. `StockCountService::recordFinding(StockCount $count, string $barcodeOrId, User $counter, ?int $physicalLocationId = null): StockCountLine`**
- Authority (`stock_count.count` + the branch rule); the count must be `in_progress` (the named state refusal); the barcode lookup (the indexed `garments_barcode_unique` path — < 200 ms) with the ambiguous/nonexistent refusals named.
- Lock the garment row (`lockForUpdate`), then: if the garment has a line → `was_found = true`, `physical_status = the garment's current status`, `physical_location_id`, and the live `discrepancy_type` preview (wrong_location if the physical location ≠ expected_location_id or the garment's current_branch_id ≠ expected_branch_id; wrong_status if `current_status ≠ expected_status`; else none) — an idempotent re-scan UPDATES the line (the UNIQUE backstop); if the garment has NO line → an `unexpected` line (garment_id, `expected_*` NULL, `was_found = true`, physical location) — the garment may belong to another branch (the WF-21 path is reported from the count sheet in 7.6) or be a non-present status.
- `stock_count.count` audit inside (payload: the line, the live discrepancy type); no event per scan (a count may have thousands) — the completion carries the summary.

**2. `StockCountService::complete(StockCount $count, User $supervisor): StockCount`** — state `in_progress` → `counted`; lock the count row; re-derive every line's final `discrepancy_type` (missing for `!was_found` expected lines; unexpected; wrong_location; wrong_status) — the derived facts are written ONCE here; `physical_count` (found lines), `discrepancy_count`, `completed_at`, `counted_by`; the `stock_count.complete` audit inside; `StockCountCompleted` after. The count still changes NO balance (the projection untouched except the freeze's own rows).

**3. Tests:** the four discrepancy types each (a present garment scanned → none; a present garment not scanned → missing; a garment of another branch scanned → unexpected; a present garment scanned at another location → wrong_location; a garment whose status changed during the count (a reserved one dispatched) → wrong_status); the idempotent re-scan; the counter's authority (a salesperson counts at their own branch only; another branch's counter refused); the lookup budget; the line-count exactness.

### Acceptance criteria — Session 7.3
- [x] Every finding shape a named test; the re-scan idempotent; the unexpected line created exactly once.
- [x] The completion derives the four discrepancy types exactly, writes the counts, changes no balance (the projection's sellable buckets identical before/after).
- [x] The barcode lookup < 200 ms on seeded volume.
- [x] Audit inside / event after. Full suite green on fresh PostgreSQL, Pint clean. Committed AND pushed.

### Execution notes — Session 7.3 (recorded with the implementation, 27 December 2026)

- **Rule-2 correction A — STATUS BEFORE LOCATION in the derivation.** The plan's live-preview rule listed the location comparison first WITH the garment's `current_branch_id` comparison; under that order the plan's own `wrong_status` case (a reserved garment dispatched mid-count — the dispatch moves BOTH the status and the ledger's branch pointer) would derive `wrong_location`. The service derives `unexpected → wrong_status → wrong_location → none`: the system-side status fact is the stronger one and names the admin's correction (7.4), while the stated physical location stays recorded on the line either way. Tested with the dispatched-reserved case (`wrong_status`) and the received-at-another-branch case (status unchanged, branch pointer moved → `wrong_location`).
- **Rule-2 correction B — THE COUNT'S OWN FREEZE IS NOT A STATUS DISCREPANCY.** The snapshot is written from the pre-freeze truth (`expected_status` = available/clearance — the status the 7.4 release restores) and the freeze then sets the garment `frozen`; under the plan's literal `current_status ≠ expected_status` rule EVERY frozen garment the counter finds would be flagged `wrong_status`. A `frozen` garment under the count's own freeze matches its expectation (the freeze is the count's status block, WF-18) — live and at completion. A frozen garment never scanned is still `missing`.
- **The scan and the completion serialize on the COUNT row, taken FIRST.** `recordFinding` locks the count row, re-verifies `in_progress`, then the garment row (the physical side is read from a locked truth); `complete` locks the count row, re-verifies, then chunk-reads the lines with the garments batch-loaded per 500 (no per-line re-read). A scan that arrives after the completion is refused by status — never written under a `counted` document; two counters scanning the same unexpected garment serialize on the count row and the retry UPDATES the one line (`tests/Concurrency/StockCountScanConcurrencyTest.php`, 2 tests — the UNIQUE backstop never violated).
- **The completion's authority is `stock_count.count` + the branch rule** (counting STAFF mark the count complete — WF-17 step 4a "Staff marks count as complete"); the supervisor's gate is the SUBMISSION (7.4). The derived facts are written ONCE, from the FINAL state: a reserved garment scanned clean and dispatched afterwards derives `wrong_status` at completion (tested) — the scan's live preview is never the record.
- **The lookup resolves three keys, all named on refusal:** the barcode (the indexed `garments_barcode_unique` path — EXPLAIN proven), a numeric garment id (the PK), and the fiscal-year serial (unique PER FISCAL YEAR — the same serial in two years is `ambiguous_lookup`, refused by name; no match is `garment_not_found`). Two new `StockCountException` shapes (16 and 17).
- **The lookup budget:** one scan (lookup + both locks + the line + the audit) among **5,000 seeded garments: 3.94 ms standalone (4.17 ms inside the full-suite run)** — the whole call, against the 200 ms budget that was set for the lookup alone; EXPLAIN shows `Index Scan` on `garments_barcode_unique`.
- **Numbers:** suite **2,049/12,472 → 2,074/12,611** on fresh PostgreSQL (ONE uninterrupted run, 444.57s); Pint 505 files clean; route:list 128 unchanged (service-only — the 7.8 UI builds on it). The pre-session baseline was re-proven green on a freshly initialized database after a sandbox recycle (2,049/12,472, 437.50s).
- **A `$physicalLocationId` of NULL is a legitimate scan** ("the counter did not state a shelf"): the location half of the rule then rests on the ledger branch pointer alone — documented on the method.

---

## Session 7.4: Submission, Adjustment Approval + Freeze Release (WF-17 steps 5-6, WF-19)

**Goal:** The supervisor's reasoned submission (the missing lines applied as `missing_report` movements — decision 3), the admin's per-line adjustment decisions (WF-19 — the ONLY `stock_adjustment` writers), the whole-count approval/rejection, the freeze RELEASE restoring each garment's expected status (decision 1), and the cancellation path.

**Estimated time:** 5-6 hours

### Prerequisites
- Session 7.3 complete.

### Deliverables

**1. `StockCountService::submit(StockCount $count, User $supervisor, array $reasons, array $evidence = []): StockCount`** — state `counted` → `submitted`; EVERY discrepancy line needs a non-blank reason (the named refusal naming the line/garment — "mandatory reason", WF-17 step 5b); evidence optional per line (the private disk — the 6.5 pattern); THE MISSING LINES APPLIED: each `missing` line's garment → `missing_report` movement (`available|clearance|frozen → missing`) under its lock (ascending), inside the SAME transaction — the status tells the truth the moment the supervisor says so (decision 3); `submitted_at`; the `stock_count.submit` audit inside (payload: the reasoned lines, the missing count); `StockCountSubmitted` after.

**2. `StockAdjustmentService::decide(StockAdjustment|StockCountLine $target, User $admin, string $decision, array $fields = [], ?string $note = null): StockAdjustment`** — the admin's per-line decision (WF-19 step 2-4):
- `approve`: the `stock_adjustments` row (type + from/to status/branch/location per the line's discrepancy: missing → `write_off` (→ disposed) or `restore` (the garment was found after all — the `recovery` movement, to-branch = where found) or a plain rejection; unexpected → `status_change`/`location_change`/`write_off`; wrong_location → `location_change`; wrong_status → `status_change`) + the governed movement under the garment lock (`stock_adjustment` or `recovery`) + the projection sync inside `record()` + the `stock.adjustment.approve` audit inside; `StockAdjustmentDecided` after.
- `reject`: the row → `rejected`, the reason mandatory, the garment untouched; `stock.adjustment.reject` inside.
- The admin-only authority (`inventory.adjust.approve`); the state guards (the count `submitted`; a line decided once — the `UNIQUE(stock_count_line_id)` on approved/rejected adjustments, the idempotency backstop).

**3. `StockCountService::finalize(StockCount $count, User $admin, string $decision, ?string $note): StockCount`** — `submitted` → `approved` (every discrepancy line decided) or `rejected` (the whole count rejected — the admin's reason; already-applied missing flags STAY — they are facts); THE FREEZE RELEASE: every still-`frozen` garment of the count → `stock_count_release` movement with `to_status = the line's expected_status` (available|clearance — decision 1; garments that went missing stay missing — no release), under ascending locks; `freeze_released_at`, `approved_at`/`rejected_at`; the `stock_count.approve`/`reject` audit inside; `StockCountDecided` after.

**4. `StockCountService::cancel(StockCount $count, User $initiator, string $reason): StockCount`** — the initiator's cancellation before submission (`planned|in_progress|counted` → `rejected` with the mandatory reason; the freeze released the same way; the lines retained — history).

**5. Structural guard:** the `stock_adjustment`/`recovery` writers' allow-list — no code path outside `StockAdjustmentService` + `StockCountService::submit` (the missing reports) writes those types (the 6.4 adjustment-guard pattern applied to movements: the `InventoryMovementService::record()` callers scanned by type).

**6. Contention suite (`tests/Concurrency/StockAdjustmentConcurrencyTest.php`):** approve vs POS sale on the garment (the loser refuses — a sold garment cannot be adjusted; a adjusted-to-missing garment cannot be sold); two approvals of one line (exactly one); release vs sale (the release's lock vs the sale's lock — the sale after the release succeeds, before it refuses frozen).

### Acceptance criteria — Session 7.4
- [x] Submission: a missing reason refused by name; the missing lines → `missing_report` movements exactly; the audit + event.
- [x] The four adjustment types → their exact movements + projection rows; the admin-only matrix; the once-only decision; the rejection leaves the garment untouched.
- [x] Finalize: the release restores `clearance` as `clearance` and `available` as `available`; a missing garment is not released; a rejected count keeps the missing flags.
- [x] The structural writer guard; contention green; audit inside / events after.
- [x] Full suite green on fresh PostgreSQL, Pint clean. Committed AND pushed.

### Execution notes — Session 7.4 (recorded with the implementation, 27 December 2026)

- **`decide()` takes the count LINE (rule-2 refinement of the plan's `StockAdjustment|StockCountLine` union).** A submitted count's line and a PROPOSED pending out-of-count report have different state guards (a `submitted` count vs a `pending` row outside any count); the out-of-count decisions (WF-20 recovery, WF-21 misplaced) are Sessions 7.5/7.6's on this service's shared shape. One exception shape serves both gates with its context: `undecidedLines()` says "without a reason" at submission and "without a decision" at approval, naming the count, the number and the first line/garment.
- **A line is decided ONCE and atomically** — one `stock_adjustments` row per line (`uq_stock_adjustments_line_decided`), created as `approved` (the row + the governed movement in one transaction) or `rejected` (the mandatory reason; the garment, its projection and the ledger untouched). A rejected row records the declined TYPE and NULL targets; a decided line is immutable (the named `already_decided` refusal — two concurrent decisions serialize on the count row and the retry finds the row).
- **The `status_change` targets:** available, clearance, damaged, under_inspection, missing, returned_to_supplier — what a count correction can mean. `reserved`/`in_transit`/`sold`/`frozen` belong to other flows and `disposed` is a write_off's job; `missing` IS a target (the admin may decide a found garment is in fact gone — flagged, findable again through WF-20). The registry is the authority under the lock: a garment outside the type's from-set is refused BY NAME (the canonical case — a reserved garment dispatched mid-count is `in_transit`; the transfer must settle first). `InventoryMovementService::allowsFrom()` is the read-only mirror of the registry's from-set the flows pre-validate against (the authoritative check remains inside `record()`).
- **The release is driven by the count's FREEZE MOVEMENTS, never the lines** (ADR-031 §2's consequence proven: a full-branch freeze on a selective scope froze garments without lines — the test shows them released); each still-`frozen` garment returns to the freeze's `from_status` — clearance as clearance, available as available; a garment that went missing at submission is skipped. `finalize()` releases on BOTH decisions (an approved count and a rejected one both end the hold); a rejected count KEEPS the missing flags (the supervisor attested facts). `cancel()` is the initiator's (or the admin's) pre-submission `rejected` with a mandatory reason — the freeze released, the lines retained.
- **The release-vs-sale race is decided by the committed STATUS, not a lock** (the plan assumed the sale would block): a POS sale on a frozen garment is refused BEFORE any lock is attempted, so the release never contends with a sale on the same garment. The two-connection suite proves the refusal-before, the success-after, and the second-finalize race on the count row (55P03) instead; the approve-vs-sale race is proven in both directions (the sale wins → the approval refused by the registry's from-set with `sold` named; the adjustment wins → adjusted-to-missing, the sale refused with `missing` carried).
- **Evidence:** per discrepant line, the PRIVATE disk under `stock-counts/{count_number}/line-{id}-{time}.{ext}`, config `nondon.stock_counts.evidence_*` (the 6.5 bounds: valid upload, size ceiling, content-guessed type), deleted on any failure (no orphan); never the public disk — asserted by test.
- **The structural guard** (`tests/Unit/Architecture/StockControlWriterGuardTest.php`, the CashWriterGuard pattern): the five Phase 7 movement types are named only by the registry, StockCountService, StockAdjustmentService, TransferService (Phase 3's WF-7 shortage writer) and the Phase 3 history screen's display-LABEL map (a pure reader — pinned separately). Self-tested; a new writer must join the allow-list.
- **Numbers:** suite **2,074/12,611 → 2,119/13,079** on fresh PostgreSQL (ONE uninterrupted run, 450.37s); Pint 511 files clean; route:list 128 unchanged (service-only — the 7.8 UI builds on it). New suites: StockCountSubmissionTest 12, StockAdjustmentDecisionTest 17, StockCountFinalizeTest 8, StockControlWriterGuardTest 4, StockAdjustmentConcurrencyTest 4. The pre-session baseline was re-proven green on a freshly initialized database after another sandbox recycle (2,074/12,611, 436.28s).

---

## Session 7.5: Missing Garment Report + Recovery (WF-20)

**Goal:** Close the garment lifecycle's last open loop: a `missing` garment (from a count's submission or a transfer shortage) is found, verified by a supervisor, and restored ONLY by the admin's approval through a `recovery` movement — the original missing report linked forever. Plus the write-off (the missing garment declared gone) as the admin's `write_off` decision.

**Estimated time:** 3-4 hours

### Prerequisites
- Session 7.4 complete.

### Deliverables

**1. `GarmentRecoveryService::report(Garment $garment, User $supervisor, string $explanation, ?UploadedFile $evidence = null, ?int $foundAtBranchId = null): StockAdjustment`** — the garment must be `missing` (the named state refusal); the supervisor's own-branch rule for the FOUND branch (where they stand); a PENDING `restore` adjustment (decision 5/6) with `missing_movement_id` = the garment's `missing_report` movement (the latest — looked up once, stored on the row), the explanation (mandatory), the evidence on the private disk; the `garment.recover` audit's REPORT half inside (`garment.recovery.report`? — keep the verb list: audit `garment.recover` with `new_values.decision = 'reported'`); `GarmentRecoveryReported` after.

**2. `GarmentRecoveryService::decide(StockAdjustment $report, User $admin, string $decision, ?string $note = null): StockAdjustment`** — approve → the `recovery` movement (`missing → available`, `to_branch_id` = the found branch, `to_location_id` optional, reference `stock_adjustment` + the adjustment id) under the garment lock; the garment is `available` where it physically is; the adjustment → `approved`; `garment.recover` audit inside; `GarmentRecovered` after. Reject → the reason, the garment stays missing. Delegation: the decide path MAY be `StockAdjustmentService::decide()` (one decision code path for every adjustment — the recovery's `restore` type is the WF-19 mapping) — 7.5 implements the REPORT half and proves the restore through the shared decide.

**3. The write-off:** the admin's `write_off` on a missing garment (from a count line, a transfer shortage, or a recovery report) → `stock_adjustment` movement `missing → disposed` — the garment is gone for good; its history complete (the missing movement, the adjustment, the disposal).

**4. Tests:** the full loop (a transfer-shortage missing garment → reported → approved → available at the found branch; the ledger shows the `missing_report` AND the `recovery` rows referencing each other through the adjustment; the history preserved after `fresh()`); the rejected report (stays missing, the reason recorded); the double report refused (one pending report per missing garment — the backstop); the write-off; the admin-only matrix; the scan entry (a missing garment's barcode → the GarmentLookup path is 7.8's, the service entry tested here).

### Acceptance criteria — Session 7.5
- [x] Missing → report → approve → `recovery` movement exact (`missing → available` at the found branch) with the original missing report referenced on both rows; the append-only history intact.
- [x] Reject / double-report / write-off each named; the admin-only matrix.
- [x] Audit inside / events after. Full suite green on fresh PostgreSQL, Pint clean. Committed AND pushed.

### Execution notes — Session 7.5 (recorded with the implementation, 27 December 2026)

- **`GarmentRecoveryReported` is the TENTH domain event** (7.1 declared nine): the recovery's report half needed its own post-commit event — the plan named it; it mirrors GarmentReportedMissing/GarmentRecovered. `GarmentRecoveryService::decide()` DELEGATES to `StockAdjustmentService::decidePending()` — ONE decision code path for every adjustment (ADR-032's refinement made concrete); the pending path handles both report kinds (7.5's `restore`, 7.6's `location_change`) with the movement mapping driven by the row's own type, and the audit verb follows the workflow (`garment.recover` for a recovery — `decision = reported|approved|rejected`, category `inventory`; the WF-19 verbs for a location correction).
- **The evidence uploader is now SHARED**: `StockCount\Support\EvidenceStore` (extracted from 7.4's StockCountService — same config bounds, same named refusals, same private disk) serves the count lines and the recovery reports; a random suffix prevents same-second overwrites (a refused duplicate's evidence must not clobber the winner's file — found by test).
- **The report links the ORIGINAL missing report at REPORT time** (`missing_movement_id` = the garment's latest `missing_report` movement, looked up once under the garment lock) — never re-derived at decision time, so a later missing report cannot hijack the recovery's history (decision 6).
- **The write-off is the missing garment's OTHER exit** (`StockAdjustmentService::writeOffMissing()`): an out-of-count missing garment (a transfer shortage, or after a rejected recovery report) is declared gone for good — one `stock_adjustment` movement `missing → disposed` with the mandatory reason; the history complete (the missing report, the adjustment, the disposal). A PENDING recovery report is decided first (rejected with its reason, then written off — two honest rows, never a silent overwrite); the registry refuses a write-off outside its from-set (a sold garment is not the admin's to dispose).
- **The structural guard's allow-list grew by one READER**: GarmentRecoveryService reads the garment's missing_report movement (to link it); every garment write still goes through the shared decidePending (StockControlWriterGuardTest pins it).
- **Numbers:** suite **2,119/13,079 → 2,136/13,260** on fresh PostgreSQL (ONE uninterrupted run, 456.99s); Pint 516 files clean; route:list 128 unchanged (service-only). New suites: GarmentRecoveryTest 16, RecoveryReportConcurrencyTest 1 (two concurrent reports on one garment — the garment lock serializes, the loser is refused by name). The pre-session baseline was aborted after a self-inflicted two-process collision (the 6.9 rule) and re-proven by the final full run.

---

## Session 7.6: Misplaced/Unidentified Garment + the Transfer-Discrepancy Disposition (WF-21, the Phase 3 hand-off)

**Goal:** The staff scan that finds a garment at the wrong branch (decision 7: a missing report at the recorded branch + a pending location correction; "a valid barcode proves identity, not authority"), and the Phase 3 `transfer_discrepancies` rows' documentation-first resolution (decision 8).

**Estimated time:** 3-4 hours

### Prerequisites
- Session 7.5 complete.

### Deliverables

**1. `MisplacedGarmentService::report(Garment $garment, User $reporter, ?string $note = null, ?UploadedFile $evidence = null): StockAdjustment`** — authority `garment.missing.report` (any staff, any branch — the reporter's own branch is the FOUND branch); the garment's recorded branch must differ from the reporter's branch (else the named refusal — a garment at its own branch is not misplaced); the garment must be in a sellable/present status (`available|clearance|reserved`? — a `reserved` misplaced garment belongs to a transfer: report it (it IS missing from where it should be) but the resolution coordinates with the transfer — decide: `available|clearance` only; a misplaced `reserved`/`damaged`/… garment is refused with the pointer to the transfer/damage flow); ONE transaction: the `missing_report` movement (`available|clearance → missing`, notes naming the found branch, reference `stock_adjustment` + the pending adjustment's id — the adjustment row is created first in the same transaction) + the PENDING `location_change` adjustment (from_branch = recorded, to_branch = found, `missing_movement_id` = that movement, the reporter's note/evidence); the `garment.misplaced` audit inside; `GarmentReportedMisplaced` after. The garment can never appear available at two branches — it is missing from the recorded branch the moment the report lands.

**2. The decision rides `StockAdjustmentService::decide()`** — approve → a `stock_adjustment` movement `missing → available` with `to_branch_id` = the found branch (+ location) — the location correction WF-21 step 5; reject → stays missing (physical handling offline). Tested through the shared path.

**3. `TransferDiscrepancyService`** (the Transfers module): `investigate(TransferDiscrepancy $discrepancy, User $supervisor, string $notes)` (`open` → `investigating`, `investigated_by/at`; supervisor+ of the receiving branch or admin) and `resolve(TransferDiscrepancy $discrepancy, User $admin, string $decision, string $notes)` (`investigating|open` → `resolved`, `resolved_by/at`, the decision vocabulary `found_here|found_elsewhere|written_off|no_action`) — documentation-first: the ORIGINAL `missing_garment_ids`/`excess_garment_ids` never mutated; the garments' own states already reflect the facts (the shortage garments went `missing` at receive — Phase 3; the excess garments were received `available`); the resolution's pointer: the admin's adjustment decisions for the garments (7.4/7.5/7.6) are linked from the notes/decision; the `transfer.discrepancy.investigate/resolve` audits inside (category transfers); `TransferDiscrepancyResolved` after. A `TransferDiscrepancyPolicy` (investigate / resolve / viewAny) from 7.1.

**4. Tests:** the misplaced report (the status → missing at the recorded branch; the pending adjustment; the garment NOT available at the found branch); approve → `stock_adjustment` movement to the found branch; reject → stays missing; the own-branch refusal; the reserved/damaged refusal with the pointer; the all-five-roles report matrix; the admin-only decision; the transfer-discrepancy investigate/resolve state machine (open → investigating → resolved; a resolve from `open` allowed for the admin; the once-only guard; the garment lists untouched); the audit chain.

### Acceptance criteria — Session 7.6
- [x] Misplaced: report → missing at the recorded branch + a pending `location_change`; approve → the location correction movement exact; reject → stays missing; the principles proven (never available at two branches; the reporter's branch never claims it).
- [x] The transfer-discrepancy resolution: the states, the once-only guard, the original lists immutable, the audits.
- [x] Audit inside / events after. Full suite green on fresh PostgreSQL, Pint clean. Committed AND pushed.

### Execution notes — Session 7.6 (recorded with the implementation, 27 December 2026)

- **The misplaced row carries from_status = to_status = the PRE-REPORT sellable status** (available|clearance) — a `location_change` approves NO status change; the report's `missing` is the investigation state, never a business status; the approval restores EXACTLY the captured status (a `clearance` garment comes back clearance, never silently upgraded — found while writing the test, pinned by it). The approval's MOVEMENT is `missing → to_status` (record() captures the actual from) TO the found branch; the ledger tells the whole available → missing → available story through the two rows the adjustment references.
- **The missing_report movement's reference IS the pending row** — the row is created FIRST, the movement second (reference `stock_adjustment` + the row), and the row's `missing_movement_id` is set before the audit, all in ONE transaction: the decision-6 link shape, born rather than looked up (the recovery looks up an EXISTING missing report; the misplaced report CREATES its own). WF-21 principle 7 lands the moment the report does — the projection agrees (missing at the recorded branch, never available at the found branch).
- **The one-pending mirror runs BEFORE the status check, on purpose**: the garment the report made missing is missing BECAUSE of the pending row — the truthful refusal for a second report is the one-pending one, not the misplaceable-status pointer to the recovery flow (found by test; the 7.5 UNIQUE backstop covers both report kinds).
- **`foundAtBranchId` is the 7.5 parameter shape**: the plan's signature named four params, but the User factory assigns every user a branch — a branchless reporter (a real data edge) refuses by name, and the admin NAMES where they stand; the all-five-roles matrix proves every role reports at its own ground (the online roles at the channel). Two new named refusals: `garment_not_misplaced` (own branch) and `garment_not_misplaceable` (the pointer to the owning flow — a transfer, the damage flow, the count, the recovery flow).
- **The transfer-discrepancy surface is the workflow's named columns + the decision vocabulary ONLY** (crux G's "no new columns beyond the decision/notes"): migration 000103 adds `investigated_at`, `resolved_at`, `resolution_decision` (+ the CHECK — proven by raw 23514; no DB-clock defaults, decision 13/16). The INVESTIGATE notes live ON THE AUDIT (there is no investigation-notes column; the append-only audit trail IS the documentation-first record); the RESOLUTION notes live on the row with the decision vocabulary — the per-garment pointers (the 7.4/7.5/7.6 adjustment ids) ride the notes, never a schema pointer.
- **The refusal exception type follows the module**: the misplaced service throws the stock-control `StockCountException` (its module's convention — the 7.8 lookup renders from the shape); `TransferDiscrepancyService` throws `ValidationException` with named keys for the state machine / vocabulary / blank notes and `AuthorizationException` for the policy (the Transfers module's own convention — the 7.8 queue renders inline). The policy matrix itself is 7.1's (StockCountPolicyMatrixTest) — 7.6 tests the SERVICES.
- **Numbers:** suite **2,136/13,260 → 2,165/13,543** on fresh PostgreSQL (ONE uninterrupted run, 464.52s); Pint 521 files clean; route:list 128 unchanged (service-only). New suites: MisplacedGarmentTest 17, TransferDiscrepancyTest 12 (the REAL WF-7 fixtures — shortage and excess through the receive flow, exactly as 7.5's recovery test drives the shortage).

---

## Session 7.7: Projection Migration + the `requested_at` Index Decision (docs/16 R3/R4)

**Goal:** The Phase 3 carry-forward: move the `CrossBranchStockBrowser` aggregate and `StockProjectionService::getAvailableStockForBranch()` onto the `garment_current_stock` projection under the EXTENDED three-way consistency test (frozen + missing buckets, the count → freeze → adjustment → recovery sequence), and make the `transfer_requests.requested_at` index decision on measured numbers.

**Estimated time:** 3 hours

### Prerequisites
- Sessions 7.1-7.6 complete (the battery must drive the new operations).

### Deliverables

**1. The consistency battery extended** (`tests/Feature/Inventory/ProjectionConsistencyTest.php`): the tracked statuses gain `frozen` and `missing`; the operation battery gains a full count (freeze → release), a `missing_report` from a count submission, a `recovery`, a `stock_adjustment` (location + status + write-off) — the three sources must agree per product×size×branch×status bucket after every step.

**2. The migration:** `CrossBranchStockBrowser`'s aggregate reads `garment_current_stock` (grouped by product/size via the garment join — the projection carries status/branch/location per garment); `getAvailableStockForBranch()` reads the projection; the per-garment list reads keep their base-table relations (products/sizes) — the docblocks corrected to the truth; `EXPLAIN` on the migrated queries recorded.

**3. The R4 decision:** seed a realistic `transfer_requests` volume (10⁵ rows via a fixture), `EXPLAIN (ANALYZE, BUFFERS)` the operational `requested_at` queries, record p95/rows/buffers in the commit; the trigger conditions evaluated in writing (volume / p95 > 100 ms / user report) — `CREATE INDEX CONCURRENTLY` in a migration ONLY if met; otherwise the decision record updated (docs/16 §3 R4 row + the docs/11 note).

### Acceptance criteria — Session 7.7
- [x] The extended battery green after the migration (three-way agreement incl. frozen/missing and the count operations).
- [x] The browser + `getAvailableStockForBranch()` read the projection (EXPLAIN/`toSql` evidence); the stock screens render identical numbers before/after (a seeded parity test).
- [x] The R4 numbers recorded; the index added ONLY on trigger (or the record updated).
- [x] Full suite green on fresh PostgreSQL, Pint clean. Committed AND pushed.

### Execution notes — Session 7.7 (what the implementation taught)

- **The migration is a JOIN-SHAPE change, not a schema change — zero DDL.** The projection already carries everything the browser filters on (`current_status`, `current_branch_id` — `idx_gcs_status_branch`); the aggregate flips its driving table (`garment_current_stock as gcs` joined to `garments` for the product/size keys and the display names) and `getAvailableStockForBranch()` filters on `gcs.current_status`/`gcs.current_branch_id` while hydrating full `Garment` models (`select('garments.*')`, relations from the base tables — the projection carries no product/size/fiscal data). The battery extension is the whole safety net: tracked statuses gain `frozen` + `missing`, and three new stock-control batteries drive the REAL 7.2–7.6 flows (the freeze → release count with clearance restored AS clearance, the submission's missing reports feeding an in-count write-off AND a rejected line whose garment goes to the out-of-count recovery, the WF-19 location/status corrections with the mid-count damage as the wrong_status source) — three-way agreement asserted after EVERY step.
- **The browser's tracked set grew to FIVE statuses and that is a deliberate UX change, pinned by the old battery's updated expectation**: the original battery asserted the in-transit loss disappears from the board (2 rows); now it asserts THREE rows — the missing garment sits visible in its missing bucket at B2. A missing garment that the stock screen cannot see was exactly the blind spot WF-20 exists to close; the Frozen/Missing columns carry the count operations onto the screen the supervisor already watches.
- **Pest's `toContain` takes NO message argument** — `expect($html)->toContain('>1<', 'message')` asserts the MESSAGE as a second needle (found while writing the parity test, pinned by the green run); only `toBe`/`toBeIn`-style expectations accept the failure-message parameter in this Pest version.
- **The parity test IS the "identical numbers before/after" criterion made mechanical**: "before" is recomputed in-test as a direct base-table aggregation (the 3.9-era oracle shape) and compared bucket-for-bucket with the migrated browser — including the sizeless LEFT JOIN rows — plus the migrated list read's ids-in-order against the base table's and the relations resolved from the base tables. The toSql assertions pin the state predicates on `gcs` (the five FILTER clauses, the `in` binding — never `garments.current_status`).
- **EXPLAIN evidence recorded on a 900-garment bulk fixture** (one `generate_series` insert + mirrored projection rows — the honest seeding shape for a measurement): browser aggregate planning 0.59 ms / execution 2.813 ms (root Aggregate, cost 55.59, relations garments+branches+garment_current_stock+products+product_sizes); available-for-branch planning 0.077 ms / execution 0.31 ms (root Sort, cost 16.53, shared blocks 588 hit / 0 read). The plans are dumped by the evidence test and re-derivable any time.
- **THE R4 DECISION: NO INDEX — the measured numbers are decisive and they are recorded in the test.** `RequestedAtIndexDecisionTest` seeds 10⁵ transfer_requests in ONE `generate_series` fixture (a realistic year-long `requested_at` spread, the operational status mix, M/B1/B2 cycling) and runs the EXACT TransferList shapes (the count query AND the page query, admin date-range and branch-scoped) 21 repetitions each: p95 admin date-range count **6.94 ms** / page **9.34 ms**; branch-scoped today count **6.57 ms** / page **6.54 ms**; buffers 1,539–2,044 hit / **0 read**; plan rows 1 and 25. ALL FOUR under the 100 ms budget; volume is the fixture's (production is nowhere near 10⁵); no user reports — **no trigger fires, so the prepared DDL stays UNEXECUTED** (docs/16 §3-R4 row updated in this session's docs commit). The test pins the decision from both sides: the four Phase 3 indexes exist and nothing indexes `requested_at`, AND every p95 < 100 ms — a future breach FAILS with a message naming the re-evaluation procedure and the prepared `CREATE INDEX CONCURRENTLY` DDL, so the decision cannot rot silently.
- **Numbers:** suite **2,165/13,543 → 2,171/13,843** on fresh PostgreSQL (ONE uninterrupted run, 476.34s); Pint 523 files clean; route:list 128 unchanged (the browser is the same route, now projection-read). New suites: ProjectionReadMigrationTest 2 (parity + evidence), RequestedAtIndexDecisionTest 1 (the R4 procedure); ProjectionConsistencyTest +3 batteries (8 → 11, 325 assertions in file).

---

## Session 7.8: Stock Control UI — Counts, Approvals, Recovery, Freeze Refusals

**Goal:** The stock-control surfaces on the component kit (the 6.7/6.8 conventions — zero business logic): the count list + initiate, the count sheet (scan box, the lines with the discrepancy highlights, complete), the discrepancy review + submit, the admin approval console, the garment lookup's missing/misplaced/recovery actions, the transfer-discrepancy queue, and the frozen refusal shown on the POS/transfer/online screens.

**Estimated time:** 5-6 hours

### Prerequisites
- Sessions 7.2-7.7 complete.

### Deliverables

**1. Count list + initiate:** the operational list (non-admins today-pinned per ADR-018; the admin any range) with the status badges; the initiate form (full / selective with product/size/garment pickers, the freeze choice with the "the branch's sellable stock cannot be sold while frozen" copy), the open-count refusal rendered verbatim.

**2. The count sheet:** the scan box (barcode input → `recordFinding`, the < 200 ms feedback), the lines table (expected vs physical, the live discrepancy badge, the unexpected rows), the progress (found / expected), the complete action.

**3. The review + submit:** the discrepancy lines with a mandatory reason per line + optional evidence (the 6.5 upload pattern), the missing-count warning ("these garments will be marked missing when you submit"), the submit.

**4. The admin approval console:** the submitted counts queue, the per-line decision (approve with the adjustment fields / reject with the reason), the finalize (approve/reject the count), the release status shown.

**5. The garment lookup hooks:** a `missing` garment's banner → the recovery report (supervisor: explanation + evidence + the found branch); a garment of another branch scanned → the misplaced report (any staff) with the "a valid barcode proves identity, not authority" copy; the pending/rejected states shown.

**6. The transfer-discrepancy queue (admin/supervisor):** the open/investigating rows, the investigate/resolve actions, the garment links.

**7. The freeze refusal on the operational screens:** the POS/transfer/online surfaces show the named frozen refusal (the Livewire error mapping for `STATUS_FROZEN` — the POS has it; the others gain it).

**8. Kit + hygiene:** kit components, token classes, skeleton rows, responsive at the five widths (the 6.7 probe), dark-mode safe, `npm run build` green, the compile-and-lint structural guard over the stock-control views, the five-role route matrices for every new route, the sensitive-data sweep (purchase cost never on a count screen for non-admins), evidence in `storage/app/public/scope-stock1/`.

### Acceptance criteria — Session 7.8
- [x] Every surface live, routed, policy-gated (the five-role matrices per §3.5).
- [x] Every service rule surfaced honestly (the frozen copy, the mandatory reasons, the missing warning, the identity-not-authority copy, the release status).
- [x] Kit + responsive + dark evidence; structural checks; build green.
- [x] Full suite green on fresh PostgreSQL, Pint clean, `route:list` verified. Committed AND pushed.

### Execution notes — Session 7.8 (what the implementation taught)

- **The surfaces live as six full-page Livewire components + one embedded child, all zero-logic**: `stock-counts.index` (the list: ADR-018's today pin enforced SERVER-side for non-admins — crafted date ranges ignored, the disabled inputs are presentation only; the one-open-count banner links the standing sheet), `stock-counts.create` (full/selective with product/size/garment pickers, the freeze choice with its copy), `stock-counts.show` (the sheet: scan box → `recordFinding`, the lines with the live discrepancy badges, found/expected progress, complete, the initiator/admin cancel), `stock-counts.review` (the supervisor's mandatory-reason + evidence form and the missing-count warning; the ADMIN's per-line decision panels — the type picker constrained by `TYPES_FOR_DISCREPANCY`, restore's `to_branch`, location_change's `to_location` — and the finalize with the release status), `stock-counts.approvals` (the admin queue: submitted counts → the review, pending recovery/misplaced reports decided inline through the ONE `decidePending` path, the decided history), and `transfers/discrepancies.index` (the WF-21 queue with inline investigate/resolve + the garment links). The garment hooks are an EMBEDDED child (`stock-count.garment-stock-actions`) on the garment view + lookup — a `missing` garment offers the supervisor's recovery report, a sellable foreign-branch garment offers the misplaced report under the identity-not-authority copy, and the pending/rejected states render with the admin's queue pointer. Livewire aliases register in the module providers (the 7.1 docblock anticipated exactly this); routes 128 → 134, with `transfers/discrepancies` INSIDE the transfers group BEFORE the parameterized `{transfer}` (the cash discrepancies rule — registered after, it bound "discrepancies" as a bigint and 500'd every role).
- **The frozen refusal's last display gap was the transfer-CREATE form** (deliverable 7): the service throws the named copy under the `garments` key since 7.2, but the form rendered no error bag — a garment frozen between the picker and the submit vanished silently. The fix is the bag rendered verbatim (no component-code change — zero test weakening); the POS/online surfaces already carried the mapping.
- **`StockAdjustment`'s app-side stamps now cast to datetime** — the 7.1 model had no casts and the UI formats the stamps (the queue's filed-at/decided-at, the garment page's pending/rejected states); the 7.4–7.6 tests' null-checks are unaffected, verified by their still-green suites.
- **`assertSee(..., escape=false)` cannot match copy containing an apostrophe** — Blade escapes it (`&#039;`); needles are apostrophe-free substrings (found while writing the initiate test; the two-day hour went to an apparent test-order pollution that was really this). `assertSet` reads the component's SNAPSHOT — the queue's per-row error bag is asserted with it, not `assertViewHas` (view data does not carry public-property state).
- **The evidence probe found ONE real responsive defect, fixed in-session**: the approval queue's tables rode bare `x-ui.card` frames and overflowed the document at 390–1280 (743 px at 390); they now ride `x-ui.table.wrapper` (the kit's card + horizontal scroll) and the probe is clean at all five widths. The wrapper's `title` attr double-escapes `&` (card unescapes, wrapper does not) — the copy says "and". Evidence: 20 shots in `storage/app/public/scope-stock1/` (admin list/queue/review/discrepancies + supervisor initiate/sheet/review + the garment hooks, light+dark at 1280, 390/1920 on the operational surfaces), seeded by `scripts/seed_stock_ui_evidence.php` (the REAL services: four counts at four branches — the one-open-count guard forbids four open states at one branch — the WF-7 shortage, the pending recovery + misplaced reports) + `scripts/stock_ui_evidence.sh`.
- **Numbers:** suite **2,171/13,843 → 2,206/14,344** on fresh PostgreSQL (ONE uninterrupted run, 509.06s; the pre-session baseline re-proven green on the restored runtime first — 2,171/13,843, 475.46s); Pint 531 files clean; `route:list` 134 (+6); `npm run build` green. New suite: StockCountUiTest 35 (487 assertions in file).

---

## Session 7.9: Phase 7 Integration & Hardening

**Goal:** End-to-end proof of the whole Phase 7 vertical: the full count lifecycle (initiate → freeze → count → complete → submit → approve → release → a POS sale of a released garment succeeds) with every movement row exact and the three-way projection agreement; the selective count; the adjustment trail; the missing → recovery loop with history preserved; the misplaced flow; the transfer-discrepancy resolution; the five-role matrices over every Phase 7 route; audit completeness with rollback atomicity; the sensitive sweep; ADR-018; the FY gate; the docs/06 budgets; the contention consolidation; the documentation closure.

**Estimated time:** 3-4 hours

### Prerequisites
- Sessions 7.1-7.8 complete.

### Deliverables

**1. `tests/Feature/Phase7IntegrationTest.php`** (the 6.9 pattern — describe blocks, the p7 helpers):
- The lifecycle E2E: a branch with seeded stock → initiate full + freeze → a POS sale of a frozen garment REFUSED by status (the named copy) → scan findings (present / missing / unexpected / wrong location) → complete → submit with reasons (the missing garment → `missing`) → the admin decides each line (a `location_change`, a `write_off`, a `restore`) → finalize → the release restores every frozen garment to its expected status (a clearance garment to clearance) → a POS sale of a released garment SUCCEEDS → every movement row on the counted garments listed type/from/to/reference exact; the three-way projection agreement at every step.
- The selective count (by product) freezes only the matching garments; a non-matching garment stays sellable during the count.
- The missing → recovery loop: the count's missing garment → reported → approved → `recovery` → available at the found branch; the original `missing_report` row still references the count; the history list shows both.
- The misplaced flow + the transfer-discrepancy resolution (a transfer with a shortage + an excess → the shortage garments missing, the excess received; the discrepancy investigated → resolved; a recovery and a write-off decided).
- The five-role route matrix over every Phase 7 route + the branch/channel walls.
- Audit completeness (every Phase 7 verb with category + actor) + a forced mid-transaction failure leaving zero movements/audit rows.
- The sensitive sweep (the 777.77 cost absent from every non-admin count screen; the private evidence path never leaks).
- ADR-018 (the count list today pin; the history any date); the FY gate (CNT in the active FY; a closed FY refuses); ZERO cash rows across the whole vertical (stock control never touches money).
- docs/06: the 1,000-garment snapshot+freeze budget, the scan lookup < 200 ms, the lists' bounded query counts, the binding indexes present.
- The contention consolidation (the Phase 7 race suites registered) + the ADR cross-refs.

**2. `tests/Concurrency/Phase7CrossModuleContentionTest.php`** — the real multi-connection race: freeze-initiate vs POS sale vs transfer dispatch on one garment set; two counts on one branch; approve vs sale; release vs sale — every loser blocks (55P03) or refuses by name; the projection/ledger agree after every interleaving.

**3. Hygiene + docs closure:** Pint clean; the full suite green on fresh PostgreSQL (final numbers in the commit); `route:list`; `docs/11` Phase 7 → implementation complete; this tracker; the re-deferred anchors restated (bulk clearance → Phase 9/10); `CURRENT-STATUS` phase board 7 → DONE, next actions → the Phase 8 planning gate.

### Acceptance criteria — Session 7.9
- [x] `Phase7IntegrationTest` green with every describe block listed in the commit message (13 tests: the lifecycle E2E, the selective count, the recovery loop, the misplaced + WF-21 resolution, the permission matrix, audit completeness + rollback atomicity, the sensitive sweep, ADR-018, the FY gates, the docs/06 budgets, the contention consolidation, the documentation closure).
- [x] `Phase7CrossModuleContentionTest` green (the FOUR real races on the three-connection harness, exactly-one-winner, zero projection/ledger drift after every interleaving).
- [x] Full suite green on fresh PostgreSQL (**2,223/14,672**, ONE uninterrupted run, 507.23s), Pint 534 files clean, `route:list` 134 boots.
- [x] Docs closure complete (roadmap Phase 7 → IMPLEMENTATION COMPLETE with the anchors restated; docs/06's Phase 7 measured-budget table; the tracker; ADR-031..035 cross-referenced from their code).
- [x] Committed AND pushed (`test(phase-7): integration & hardening — full lifecycle, permissions, audit`).

### Execution notes — Session 7.9 (what the implementation taught)

- **The lifecycle E2E settles the frozen-adjustment question the 7.4 fixtures left open**: the registry's `stock_adjustment` from-set has NO `frozen` — a frozen garment's wrong_location correction is refused BY NAME at decide time, and the honest WF-19 answers it with a reasoned REJECT while the release restores the garment where it was (the scan never moved the garment — the LINE carries the floor's fact). The real movements ride the NON-frozen discrepant lines: the write_off (the returned garment, B.3's documented unexpected), the location_change (the foreign garment — the FinalizeTest X shape, its `to_location` must belong to the target branch), the restore (the missing line). The 7.4 fixtures worked because they ran FREEZE_NONE; the E2E now pins the frozen case explicitly.
- **The B.3 unexpected line is exercised for real**: a SOLD garment RETURNED mid-count (`return_from_customer`, sold → available) lands UNEXPECTED on the snapshot, and its write_off is registry-legal (available in the from-set) — the documented limitation became the documented test.
- **The three-way oracle has TWO shapes**: the per-garment agreement (row == projection == the latest movement's branch) covers every garment including factory-seeded stock; the bucket agreement is restricted to the MOVED set (garments with at least one movement — factory rows carry no ledger history; the FULL everything-through-real-flows battery remains ProjectionConsistencyTest's).
- **The cross-module race findings**: the freeze-initiate holds EVERY present garment's row (the snapshot set), so a dispatch of a present-not-freezable garment blocks 55P03 too — and its retry SUCCEEDS (the freeze skipped it); the sale's retry refuses frozen by name (the status check precedes any lock — 7.4's finding, re-proven); the finalize's in-flight status must read on the ALT connection (the passed-in model's fresh() re-reads its own committed connection — the pc6 pattern's subtlety).
- **Audit completeness has a trap of its own**: `auth()->login()` stamps the user row and the Auditable trait writes a `user.update` row — the refused-action baseline must be captured AFTER the login and asserted BEFORE the logout, or the session's own audit rows masquerade as leaks.
- **Numbers:** suite **2,206/14,344 → 2,223/14,672** on fresh PostgreSQL (ONE uninterrupted run, 507.23s; the pre-session baseline re-proven 2,206/14,344, 498.80s); Pint 534 files clean; `route:list` 134 unchanged (test-only + docblock session). New suites: Phase7IntegrationTest 13 (281 assertions), Phase7CrossModuleContentionTest 4 (47 assertions). **PHASE 7 IS COMPLETE — the phase board moves to DONE; next: the Phase 8 planning gate.**

---

## Appendix A — Reference Documents

| Document | Use |
|---|---|
| `docs/04-inventory-workflow.md` WF-17/WF-18/WF-19/WF-20/WF-21 | The workflows this phase implements literally |
| `docs/03-database-design.md` §3.5 (movement vocabulary), §3.12 (stock-control tables) | The schema (amended by 7.1 — decision 5) |
| `docs/05-security-design.md` §3.5/§4 | The permission matrix (amended by 7.1 — §3.6) |
| `docs/10-architecture-decisions.md` ADR-020/021/023/024 + the new Phase 7 ADRs (031+) | The lock/event/custody decisions this phase extends |
| `docs/11-development-roadmap.md` §Phase 7 + the carry-forward list | The phase scope + the docs/16 rows |
| `docs/16-phase-3-remaining-risks-remediation-plan.md` R3/R4 | The projection migration + the index decision |
| `docs/19-phase-5-session-breakdown.md` §3.7 decision 7 | The projection hook |
| `docs/23`/`docs/24` (Phase 6), `docs/25`/`docs/26` (this phase) | The session/gate pattern |
| `tests/Feature/Inventory/ProjectionConsistencyTest.php` | The three-way oracle 7.7 extends |

## Appendix B — Open Points Carried Into Implementation

- **B.1 — The count's `verified_by` column (docs/03 §3.12):** the workflow has no separate verification step for the count itself (the supervisor submits; the admin approves) — 7.4 records `verified_by` = the submitting supervisor (the review IS the verification) or leaves it NULL with the docblock recording the mapping; decide in 7.4 with a one-line note.
- **B.2 — `discrepancy_count` stored vs derived:** docs/03 defines an INT column; the completion writes it from the derived lines (7.3); no GENERATED column (the derivation is semantic, not arithmetic). Recorded.
- **B.3 — A frozen garment and a concurrent return:** a return of a sold garment restores it to `available` (not frozen) — it surfaces as `unexpected` at count time (decision 2's known limitation); if the count is full-scope with freeze, the supervisor's reason explains it. No code change; tested as the documented outcome in 7.9.
- **B.4 — Excess garments at transfer receive are `available` at the receiving branch already** (Phase 3's flow received them); WF-21's "found at the wrong branch" path for them is the transfer-discrepancy resolution (decision 8), not a misplaced report — their recorded branch IS the receiving branch. The gate records it so 7.6 does not double-report.
- **B.5 — The `expected_location_id` column is an extension** (docs/03 §3.12 has `expected_branch_id` only; WF-17 step 2b says "expected branch" — location added because WF-17 step 4c names "wrong location"); amended in docs/03 by 7.1.
