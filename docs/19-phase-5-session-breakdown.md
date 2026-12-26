# Phase 5: Returns & Damaged Stock — Session Breakdown
## Nondon ERP Development Plan

**Project:** Nondon
**Version:** 1.0
**Date:** 30 November 2026
**Status:** Planning complete — ready for implementation (implementation starts ONLY after Session 5.0 passes the gate)
**Phase:** 5 of 10 (Returns & Damaged Stock)
**Estimated duration:** 3-4 weeks (10 sessions)
**Depends on:** Phase 1 (Foundation) — COMPLETE, Phase 2 (Purchasing & Barcode) — COMPLETE, Phase 3 (Sales & Transfers, incl. 3.12 hardening) — COMPLETE, Remediation R1–R4 (docs/16) — COMPLETE, Phase 4 (Online Orders & Courier, incl. 4.0 gate docs/18) — COMPLETE (final suite 1177 tests / 4,528 assertions, ef1b9ae), R5 — delivered as Phase 4's Session 4.0

---

## Progress Tracker

| Session | Status | Commit |
|---|---|---|
| 5.0 Phase 5 Pre-Implementation Safety Review (GATE) | COMPLETE | 2f76b42 (docs/20) |
| 5.1 Returns & Damaged-Stock Data Model, Numbering & Policy Surface | COMPLETE | b7cf159 |
| 5.2 Damaged Stock Core I — Damage Report, Immediate Sale Block, Verification & Main-Branch Routing | COMPLETE | 84cff37 |
| 5.3 Damaged Stock Core II — Inspection, Disposition Decisions & Supplier Returns | COMPLETE | 470d778 |
| 5.4 Physical Returns Core — Eligibility, Duplicate Prevention, Approval Limits & Refund Recording (WF-10) | COMPLETE | 636d877 |
| 5.5 Physical Returns UI & Return Receipt Printing | COMPLETE | 9b3af44 |
| 5.6 Online Returns Core — Two Refund Paths, Garment Routing Back, Payment-Status Exits (WF-11) | COMPLETE | 4fbf131 |
| 5.7 Online Returns UI — Receive, Path Determination, Refund Processing | COMPLETE | 92fa8a7 |
| 5.8 Damaged Stock UI — Report Flow, Inspection Board, Disposition Console | COMPLETE | 9854f4c |
| 5.9 Phase 5 Integration & Hardening | COMPLETE | 6e80acc (Phase5IntegrationTest 35 tests + Phase5CrossModuleContentionTest; suite 1,585/7,138 → 1,621/7,649 on fresh PostgreSQL; Pint 378 files PASS; route:list boots) |

---

## 1. Purpose

This document splits Phase 5 (Returns & Damaged Stock) into 10 focused development sessions. Each session is a self-contained unit of work with clear deliverables, dependencies, and acceptance criteria.

**Principle: best solution, not quickest.** The same rule that governed Phases 1–4 governs Phase 5: we are building software that must stay correct for years under concurrent multi-branch use, not a demo that works once. Phase 5 touches the three most sensitive surfaces in the system at once — **the append-only movement ledger (garment state transitions for returned/defective garments), money leaving the business (refunds), and the online order/payment state machines that Phase 4 explicitly parked for this phase** — so every risk-critical transaction gets its own core-service session before any UI depends on it, mirroring the Phase 2 (2.4 core → 2.5 UI), Phase 3 (3.2/3.4 core → 3.3/3.4 UI) and Phase 4 (4.2 core → 4.4 UI) pattern.

Sessions are sequential. Each builds on the previous one. Do not start a session until the previous session is complete, tested, committed, AND pushed to GitHub (see §2 — these execution rules are non-negotiable).

**Scope boundary (what is NOT in Phase 5):**

- **Full cash management** (salesperson cash accounts, cash handovers, daily closings, expense management, supplier payments, cash-discrepancy resolution) is **Phase 6**. Phase 5 creates ONLY the minimal cash footprint required by WF-10/WF-11 refunds — the `refund_disbursement` writer (the ledger type was already reserved in the Phase 4 `cash_transactions` CHECK vocabulary) and a minimal `branch` cash-account type widening — a documented cross-module hand-off, exactly like Phase 4 owning the online-channel account for WF-16 and Phase 3 owning `payment_methods` for Phase 6 (§3.7 decision 3).
- **Payment-gateway webhooks / automated refund callbacks** remain future (docs/02). All refunds are manually recorded by staff, with the same double-submit-safe manual-recording discipline Phase 4 used for advance payments.
- **Stock counts, adjustments, and bulk clearance campaigns** are Phase 7. Phase 5 lands ONLY the per-garment clearance disposition a damaged garment can receive from the admin's inspection decision (WF-12 step 5) — a single-garment, inspection-driven action, not a stock-control program.
- **Reporting, dashboards, return-rate analytics, damaged-stock reports** are Phase 9. Phase 5 screens are operational, not analytical; any aggregate a Phase 5 screen needs is a bounded query, never a report engine.
- **Offline POS (Phase 8)** — offline returns do not exist; returns are an online-mode-only workflow in this phase.
- **API endpoints** (`/api/v1/returns/...` shapes in docs/07 §9 are referenced, not built — Livewire-first, matching Phases 1–3; the sync API belongs to Phase 8).
- **Supplier money settlement for returned goods** (credit notes, replacement purchases, supplier payment linkage) is Phase 6 (`supplier_payments`). Phase 5 records the supplier-return FACT and the rejection handling (WF-12 step 6) — factual, not financial (§3.7 decision 9).
- **Customer-facing storefront / customer-initiated return requests** are out of scope — returns are staff-initiated at the branch or online channel, per WF-10/WF-11.
- **Formal per-category `return_policies` management UI** is deferred with an explicit trigger (§3.7 decision 7) — Phase 5 enforces the policy snapshot taken at sale time and a single admin-configured approval limit.

---

## 2. Session Execution Rules — MANDATORY FOR EVERY SESSION (non-negotiable)

These rules exist so that no session is ever "finished" in a way that trades long-term correctness for speed. Every session, without exception, is executed according to this checklist. If a rule cannot be satisfied, the session is NOT complete. They are the Phase 4 rules (docs/17 §2) carried forward unchanged, with the Phase 5 module names substituted.

**Before writing any code:**
1. **Verify the previous work is actually done.** The previous session's row in the Progress Tracker (top of this file) says COMPLETE with a real commit hash, that commit is **pushed to GitHub**, and `git status` is clean. Then run the full Pest suite fresh — it must be green **before** you start, so any failure you see later is yours, not inherited.
2. **Read this session's plan and its acceptance criteria completely** before implementing. Re-read the referenced workflows and ADRs (WF-10/WF-11/WF-12, ADR-006/008/010/017/018/020/021, docs/16 §Session R2 / §3, and the gate document docs/20). If the plan conflicts with reality discovered in the code, fix the plan first (update this document in the same commit) — never silently improvise.
3. **Work on a clean, freshly migrated PostgreSQL test database** for every full-suite run (`php artisan migrate:fresh --env=testing --force`, PostgreSQL 16 — never SQLite, never in-memory). "Tests pass" always means *these* tests, run fresh, on PostgreSQL.

**While implementing:**
4. **Every acceptance criterion gets at least one named test** before the session can be marked complete. Write the tests into the test file named in the session plan, following the existing Pest conventions (`describe`/`it`, `beforeEach` seeders, `tests/Feature`, `tests/Concurrency`, `tests/Unit/Architecture`).
5. **Concurrency-critical writes follow ADR-020**: `SELECT … FOR UPDATE` on garment rows inside the caller's transaction, garments locked in ascending `id` order, re-validation AFTER the lock, mutation ONLY via `InventoryMovementService::record()`. Cash accounts are locked with the same discipline (account row AFTER document/garment rows — the `CourierSettlementService` global ordering). Any new garment writer outside the allow-list must fail `GarmentWriterGuardTest` — if that test fails, the design is wrong, not the test.
6. **New failure found mid-session → regression test first**, then the fix. A bug fixed without a test proving the bug is a bug that will return.
7. **No test may be weakened, skipped, deleted, or loosened** to make the suite green. If a test is genuinely obsolete, the commit message must document exactly what was removed and why, with the before/after test and assertion counts (rule 12).
8. **Authorization is enforced and proven**: every new route/Livewire component is gated by a Policy + the permission tokens (`return.initiate`, `return.approve.limited`, `return.approve.unlimited`, `online.refund.approve.limited` — already declared in `RolePermissionSeeder` since Phase 1 — plus the NEW `damage.*` tokens this phase registers, §3.6), and the permission matrix (all 5 roles, 200 vs 403) is covered by tests in the same session that builds the route. `purchase_cost` and supplier data must never appear in any Phase 5 response for non-admin — verified by test.
9. **Every state-changing action is audited** (`AuditableEvent`/`AuditService`, inside the transaction — audit is atomic with the business write; rolled-back transactions leave no audit rows). Domain events fire only on success, only after commit (ADR-021 discipline). `AuditService::inferCategory()` already maps `return.` → `returns` and `damage.` → `damaged_stock` (verified at the Phase 4 gate) — the new modules' actions must land in those categories.
10. **No scope creep, no silent deferral.** Anything discovered that belongs to Phase 6–9 gets an explicit `@deferred(Phase N)` note plus a roadmap anchor in `docs/11-development-roadmap.md` in the same commit — never a silent omission and never a "quick fix" implementation of another phase's scope.
11. **The movement-type rule (the roadmap's mandatory Phase 5 clause, docs/11 §Phase 5):** every movement type this phase introduces or widens (`return_from_customer`, `return_to_supplier`, widened `damage_report` rules, `inspection_start`/`inspection_complete` if the routing decision lands them, `clearance_mark`, `disposal`) MUST be registered in `InventoryMovementService::ALLOWED_FROM_STATUSES` with transition tests **in the same session that implements the workflow that uses it**. Unknown types are rejected outright by the R2 guard — silent acceptance is no longer possible, and Phase 5 must not silently RELY on the "ungoverned types pass" extension point either: a type becomes governed in the session that gives it a business workflow.
12. **Record the numbers in the commit message**: tests and assertions before → after (baseline at planning time: **1177 / 4,528**). If the test COUNT drops, the message must explain precisely which tests were removed and why. Coverage may only move in the direction of *stronger*.
13. **Full regression gate:** the complete Pest suite green on the freshly migrated PostgreSQL database, `./vendor/bin/pint` clean, `php artisan route:list` verified if routes changed — before the session can be marked complete.
14. **Commit with a conventional message** (`feat(returns): …` / `feat(damage): …` / `test(phase-5): …` / `docs(phase-5): …`) and **PUSH TO GITHUB in the same session**. Unpushed sessions must never accumulate; the repository on GitHub must always reflect the true state of the work.
15. **Update the Progress Tracker** (top of this file) with the commit hash, and update `docs/11-development-roadmap.md` Phase 5 status when the phase or a major milestone completes. Update/create an ADR in `docs/10` for any architectural decision made during the session (decision without ADR is a lost decision). **Gate to the next session:** only when all rules hold does the next session start. If blocked or uncertain, STOP and document the blocker in this file's session section — a blocked session honestly recorded is professional; a session faked to completion is not.

---

## 3. Session Overview

| Session | Module | Focus | Estimated time | Depends on |
|---|---|---|---|---|
| 5.0 | (gate) | Pre-Implementation Safety Review — `@deferred(Phase 5)` anchor inventory evidenced, baseline re-verified, the four Phase 5 design cruxes decided in writing → docs/20 | 2-3 hours | Phase 4 complete |
| 5.1 | Returns + DamagedStock | `returns` / `return_items` / `damage_reports` migrations per docs/03 §3.9/§3.13, duplicate-return backstop indexes, `ReturnNumberService` (RET, offset 9000005) + `DamageReportNumberService` (DMG, offset 9000006), models, policies, events, module skeletons — NO business flows | 3-4 hours | 5.0 |
| 5.2 | DamagedStock | WF-12 steps 1-3: `DamageService::reportDamage` (immediate sale block), supervisor verification, custody routing to Main Branch; **widened `damage_report` registration** (`[available, clearance]`) with transition tests | 4-5 hours | 5.1 |
| 5.3 | DamagedStock | WF-12 steps 4-6: inspection outcomes, admin disposition (repair / supplier return / clearance / keep damaged / dispose), supplier rejection handling; **`return_to_supplier`, `inspection_*`, `clearance_mark`, `disposal` registrations** with transition tests | 3-4 hours | 5.2 |
| 5.4 | Returns | WF-10 core: sale lookup (phone/invoice/barcode), eligibility (original branch + snapshot window), duplicate prevention (state guard + DB backstop), approval limits, refund method recording, minimal cash debit (`refund_disbursement`), defective-path composition; **`return_from_customer` registration** (`[sold]`) with transition tests | 4-5 hours | 5.1, 5.2 |
| 5.5 | Returns | WF-10 UI: initiate widget (phone/invoice/barcode lookup), item selection with defective marking, approval modals, refund method modal, return receipt printing (58/80mm/A4), customer-history returns section | 3-4 hours | 5.4 |
| 5.6 | Returns + Online | WF-11 core: online return receive, Path A (refund from online cash) / Path B (route garment, original branch refunds, money back to online), garment routing back via the standard transfer engine, `OnlinePaymentService` refund transitions, COD-refund-after-settlement rule, `refund_pending` resolution | 4-5 hours | 5.4 |
| 5.7 | Returns + Online | WF-11 UI: receive-return step, path determination, refund modals, Path B original-branch refund screen, order-view return surfacing | 3-4 hours | 5.6 |
| 5.8 | DamagedStock | WF-12 UI: damage report flow, verification modal, Main-Branch inspection board, admin disposition console (incl. supplier rejection), damaged-stock browser | 3-4 hours | 5.3 |
| 5.9 | Integration | `Phase5IntegrationTest` — full lifecycle, 5-role permission matrix, contention consolidation, audit, sensitive data, ADR-018, fiscal-year gates, performance, documentation closure | 3-4 hours | 5.1–5.8 |

**Total:** 10 sessions, approximately 32-42 hours of focused development (3-4 weeks per the roadmap).

### 3.1 Dependency graph

```
Phase 4 (COMPLETE — online orders, courier, COD settlement, minimal cash)
    │  (OnlineOrderService cancel-after-dispatch boundary → refund_pending;
    │   OnlinePaymentService refund transitions RESERVED;
    │   online_channel cash account EXISTS; refund_disbursement type RESERVED)
    ▼
5.0 PRE-IMPLEMENTATION SAFETY REVIEW (GATE — docs/20)  ← no feature code before this passes
    │  (four design cruxes decided: exchange modeling, damaged routing,
    │   refund cash boundary, supplier-return record modeling)
    ▼
5.1 Returns + Damaged-Stock DATA MODEL (both modules' tables, numbering, policies)
    │
    ├──────────────────────────────┐
    ▼                              │
5.2 Damage Core I (report/block/   │
    verify/route to Main)          │
    │  (damage_report WIDENED:     │
    │   [available, clearance])    │
    ▼                              │
5.3 Damage Core II (inspection,    │
    disposition, supplier returns, │
    supplier rejection)            │
    │  (return_to_supplier,        │
    │   inspection_*, clearance_mark,
    │   disposal REGISTERED)       │
    ▼                              ▼
5.4 Physical Returns Core (WF-10) ── defective path composes 5.2
    │  (return_from_customer       │  (return → available → damage_report)
    │   REGISTERED: [sold];        │
    │   refund_disbursement writer │
    │   + branch account widened)  │
    ▼                              │
5.5 Physical Returns UI ◄──────────┘
    │
    ▼
5.6 Online Returns Core (WF-11) ── uses 5.4 primitives + 5.2 defective routing
    │  (Path A / Path B; garment routed back via the STANDARD transfer engine;
    │   OnlinePaymentService refund transitions; COD-settled precondition)
    ▼
5.7 Online Returns UI
    │
    ▼
5.8 Damaged Stock UI (report flow, inspection board, disposition console)
    │
    ▼
5.9 Phase 5 Integration & Hardening
```

### 3.2 Why the phase is split this way

- **Why a gate session (5.0) comes first.** Phase 4 parked seven explicit boundaries for Phase 5 (`refund_pending` orders, `returned`/`refunded` status exits, the `refund_disbursement` ledger type, the void refusal, the customer-history placeholder, the commented module slots, the movement-type registrations). A gate that inventories every anchor with code evidence — and decides the four design cruxes BEFORE any code exists — is what kept Phase 4 honest (docs/18), and it is cheap (2-3 hours) against the cost of a silently compounded wrong decision inside refund money flows.
- **Why damaged stock is built BEFORE physical returns (5.2/5.3 before 5.4), reversing the roadmap's task listing order.** WF-10 step 5 requires a defective return to be routed to WF-12 at the counter, and WF-11 has the same junction. If returns core were built first, its defective path would have to stub the damage flow or grow a half-built damage module inside a returns session — exactly the mixing of two risk-critical state machines docs/17 §3.2 rejected for Phase 4. Building the damage core first means Session 5.4's defective path COMPOSES an already-tested flow, and Session 5.2's "immediate block" invariant is proven before any return can trigger it. The roadmap's task numbering (returns first) is a feature listing, not a build order; this document is the build order.
- **Why damaged stock is split into two sessions (5.2 + 5.3).** The damage lifecycle has two halves with different actors, different authorization surfaces, and different failure modes: (a) the floor-level report/verify/route flow (must block sale the instant it commits — a race with POS checkout must be contention-tested), and (b) the inspection/disposition decisions at Main Branch (five disposition outcomes + supplier rejection, each a distinct movement-type registration with its own transition tests). One session holding both would hide a second state machine inside an already-large session — the exact anti-pattern §3.2 of docs/17 warns against.
- **Why physical returns core (5.4) precedes its UI (5.5) and why the same holds for online (5.6 → 5.7) and damage (5.3 → 5.8).** The established core-first pattern (2.4→2.5, 3.2/3.4→3.3, 4.2→4.4): eligibility, duplicate prevention, approval limits and refund recording are correctness surfaces that must be proven at service level (including concurrency) before any screen can depend on them. UI sessions then exercise the services end-to-end early, exposing integration friction while the change surface is still small.
- **Why online returns (5.6) come after physical returns (5.4).** WF-11's garment routing back to the original branch reuses the physical return primitives (return restore → standard transfer), the same refund-approval machinery, and the same duplicate-prevention backstops. Online returns add two genuinely new risk surfaces — the two refund paths with inter-account money movement, and the online order/payment state-machine exits — and those deserve a session that is not also establishing the return fundamentals.
- **Why the damaged-stock UI (5.8) comes late.** The disposition console is admin-only and its decisions land in 5.3's services; the report flow is exercised service-first through 5.4's defective-return composition. Placing the UI session late lets it cover all three screens (report, inspection board, disposition console) in one pass against finished services — three small Livewire surfaces, no new business rules.

### 3.3 What Phases 1–4 (and remediation) already provide — do NOT rebuild

| Component | Location | Relevance to Phase 5 |
|---|---|---|
| `InventoryMovementService` | `app/Modules/Inventory/Services/InventoryMovementService.php` | The ONE sanctioned garment-state mutation path (ADR-020) with the R2 unknown-type rejection (docs/16 §R2) and the R1 guard test. Every Phase 5 garment transition (`return_from_customer`, widened `damage_report`, `return_to_supplier`, `inspection_*`, `clearance_mark`, `disposal`) goes through `record()` — registration in `ALLOWED_FROM_STATUSES` + transition tests is the roadmap's mandatory in-session rule (rule 11). Its `determineToStatus()` ALREADY maps every Phase 5 type; only the from-status governance is missing. Note: `updateProjection()` clears `reservation_reference_*` on every non-reservation movement — safe for Phase 5 because returns/disposals only ever touch sold/damaged garments, never reserved ones (assert in tests). |
| `GarmentWriterGuardTest` | `tests/Unit/Architecture/GarmentWriterGuardTest.php` | Mechanical proof that no writer bypasses the locking convention — the is_clearance flag write for the clearance disposition MUST be implemented inside `InventoryMovementService` (context-driven) or the guard fails; this is a design constraint, not a nuisance (§3.7 decision 8). |
| `SaleService` + `SaleInvoice` | `app/Modules/Sales/` | Completed invoices are immutable — `void()` throws by design ("Use the Returns module (Phase 5)"). Returns LINK to the original invoice; they never mutate it. `SaleInvoice::canBeReturned()` (completed + snapshot present) and `return_policy_snapshot` (7-day window + `original_branch_only`) are the eligibility inputs — already snapshotted at sale time since Phase 3. Sale invoice items are garment-granular (1 item = 1 garment, no qty column), so a return maps 1:1 to an item row — this is what makes the duplicate-return backstop a simple partial unique index (§3.7 decision 10). |
| `OnlineOrderService` | `app/Modules/Online/Services/OnlineOrderService.php` | The cancel-after-dispatch boundary (Session 4.6) already produces `refund_pending` (advance) / `cancelled` (COD) with garments left `sold` — Phase 5's WF-11 path resolves `refund_pending` and routes the garments back. Delivered orders are explicitly NOT cancellable ("returns are handled by the returns workflow (Phase 5)") — WF-11 owns them now. Item statuses `returned`/`refunded` and order statuses `returned` are pre-declared, CHECK-constrained, and unwritten. |
| `OnlinePaymentService` | `app/Modules/Online/Services/OnlinePaymentService.php` | The payment-status authority. Its transition map already documents `advance_received → refunded / partially_refunded` as Phase 5 ONLY, with attempts rejected by `throwIllegalAdvanceTransition()`. Phase 5 refund transitions MUST be implemented through this service so the map stays the single authority — never beside it. The partial-unique advance-reference index (`online_orders_advance_reference_unique`) is the at-most-once money-recording precedent to mirror for refunds. |
| `CourierSettlementService` | `app/Modules/Courier/Services/CourierSettlementService.php` | The cash-posting reference implementation: account row locked AFTER documents (deterministic global ordering), `balance_after` computed under the lock, one append-only ledger row per movement of money, hand-off guard test asserting ONLY the sanctioned transaction type is written. Phase 5's `refund_disbursement` debits copy this pattern exactly (§3.7 decision 3). The COD claim index (`courier_settlement_lines_order_claim_unique`) is what makes the COD-refund-after-settlement rule (§3.7 decision 5) testable. |
| `cash_accounts` / `cash_transactions` | `app/Modules/Courier/` migrations 000080/000081 | Minimal Phase 4 footprint: ONLY the `online_channel` account type exists (the CHECK grows with the first real need — Phase 5's `branch` widening is exactly that moment, §3.7 decision 3); the `cash_transactions` type CHECK ALREADY carries `refund_disbursement` — no CHECK alteration needed for the ledger type. |
| `TransferService` | `app/Modules/Transfers/Services/TransferService.php` | The reservation engine — reused UNCHANGED for WF-11's garment routing back to the original branch (the garment is first restored `available` at the online channel by `return_from_customer`, then transferred as normal stock per §3.7 decision 1). Phase 5 must NOT widen the WF-6/7 transfer pipeline to carry sold/damaged garments (§3.7 decision 8). |
| `CustomerService` + customer history | `app/Modules/Customers/` | Customer lookup by phone (WF-10 search path); `findOrCreateByPhone`; the customer view explicitly reserves the returns-history section ("Return history appears with the Returns module (Phase 5)") — Session 5.5 fills it. Merged-duplicate exclusion (3.10) applies to return lookups. |
| `PaymentMethod` + seeder | `app/Modules/Sales/Models/PaymentMethod.php` | Refund methods = the SAME seeded method vocabulary (cash, bkash, nagad, bank_transfer, card); `requires_reference` and `is_cash_method` flags drive refund validation. |
| `ReceiptService` + print infrastructure | `app/Modules/Sales/Services/ReceiptService.php`, `resources/views/sales/receipts/*`, `layouts/print.blade.php` | Return receipt printing (WF-10 step 6) reuses the browser-print transport, the 58/80mm/A4 pattern, and the ADR-010 no-tax-line rules. |
| Permission tokens | `database/seeders/RolePermissionSeeder.php` | `return.initiate`, `return.approve.limited`, `return.approve.unlimited`, `online.refund.approve.limited` are seeded since Phase 1 but checked NOWHERE yet — Phase 5 is where they become live. GRANT GAPS to fix in-session: salesperson lacks `return.initiate` (docs/05 §4.1 says YES), online_team lacks the online-initiate grant (docs/05 §4.1 says YES). The `damage.*` tokens do not exist anywhere and are added this phase (§3.6). |
| `AuditService` | `app/Modules/Audit/Services/AuditService.php` | Category inference ALREADY maps `return.` → `returns` and `damage.` → `damaged_stock` (verified at the Phase 4 gate) — new audit actions land in the right categories for free; failures never block business ops. |
| `StockQueryService` / `ReservationBoard` | `app/Modules/Inventory/` | Read-only surfaces used by return/exchange screens to locate stock; `ReservationBoard` is NOT touched (returns never touch reserved garments — asserted in tests). |
| `ReconcileStockProjection` + `ProjectionConsistencyTest` | `app/Console/Commands/ReconcileStockProjection.php`, `tests/Feature/Inventory/ProjectionConsistencyTest.php` | The R3 three-way consistency battery is extended in 5.4/5.6/5.9 with return and damage cases (guard rails must cover the new transitions). |
| `ConcurrencyTestCase` | `tests/ConcurrencyTestCase.php` | The two-connection real row-lock contention harness (bounded `lock_timeout`, table truncation) — 5.2/5.4/5.6 add `DamageReportConcurrencyTest`, `ReturnConcurrencyTest`, `OnlineReturnConcurrencyTest` on it. Feature-file contention is deterministic-only (the RefreshDatabase outer transaction hides committed fixtures from a second PDO session — the 4.1/4.9 documented constraint). |
| `SystemSetting` | `app/Modules/Purchasing/Models/SystemSetting.php` | The existing key/value override store (config → DB row resolution order) hosts the refund approval limit (§3.7 decision 7) — no new settings infrastructure. |
| `HasBranchScope` | `app/Shared/Traits/HasBranchScope.php` | Document models with `branch_id` (returns is one) get branch-scoping automatically; admin sees all. Garment-level checks use explicit `current_branch_id` comparisons under locks, as everywhere else. |

**Phase 5 gaps to fill (nothing here exists yet):**
- No `app/Modules/Returns/` module (models, `ReturnService`, policies, events, Livewire components) — the provider slot is commented in `AppServiceProvider`.
- No `app/Modules/DamagedStock/` module (`DamageService`, policy, Livewire components) — the provider slot is commented in `AppServiceProvider`.
- No `returns` / `return_items` / `damage_reports` tables.
- No `RET-` / `DMG-` number services (advisory offsets 9000005 / 9000006 are free — the registry is 9000000 FY, 9000001 INV, 9000002 TR, 9000003 ORD, 9000004 CS).
- No return receipt views; no returns/damaged-stock routes or nav entries.
- No refund transitions in `OnlinePaymentService`; no writer for `refund_disbursement`; no `branch` cash-account type.
- No `damage.*` permission tokens; three grant gaps in the seeder (§3.6).

### 3.4 Naming conventions (must follow doc 03 exactly)

- `returns` / `return_items` / `damage_reports` (docs/03 §3.9 / §3.13 — no deviations, no extra tables without an ADR).
- Return numbers `RET-YY-NNNNN` (fiscal-year serial, `document_sequences` + advisory lock offset **9000005**); damage report numbers `DMG-YY-NNNNN` (offset **9000006**) — formats follow the established `{PREFIX}-{YY}-{NNNNN}` pattern (INV/TR/ORD/CS); record both offsets in the registry comment of each number service and in the 5.1 commit message.
- `return_type` enum exactly: `physical_pos`, `online`. `refund_status` enum exactly: `pending`, `approved`, `rejected`, `completed`. `return_items.disposition` enum exactly: `restock`, `damaged`, `return_to_main`, `return_to_supplier`, `clearance` (docs/03 §3.9).
- `damage_reports.status` enum exactly: `pending`, `verified`, `inspected`, `disposed`; `damage_reports.disposition` enum exactly: `pending`, `send_to_main`, `repair`, `return_to_supplier`, `clearance`, `keep_damaged`, `dispose`, `rejected_by_supplier` (docs/03 §3.13).
- Refund methods reuse `payment_methods.name` exactly (`cash`, `bkash`, `nagad`, `bank_transfer`, `card`) — no new method strings.
- Online order exits use the PRE-DECLARED enums only: order `returned`, item `returned`/`refunded`, payment status `refunded`/`partially_refunded`. **No new enum values anywhere** — every Phase 5 exit state was already declared and CHECK-constrained in Phase 4's migrations.
- Movement types: `return_from_customer`, `return_to_supplier`, `damage_report`, `inspection_start`, `inspection_complete`, `clearance_mark`, `disposal` — all already in `InventoryMovement::TYPES`; Phase 5 only adds GOVERNANCE (`ALLOWED_FROM_STATUSES` entries), never new type constants.
- Cash ledger: `refund_disbursement` only (already in the type CHECK); cash-account type `branch` added to the `cash_accounts` CHECK by 5.4's migration.
- Permission tokens: `return.*` (exists), `damage.report`, `damage.verify`, `damage.disposition` (new, `{module}.{action}` per docs/05 §3.4).

### 3.5 Permission matrix expectation (from docs/05 §4.1 + RolePermissionSeeder — enforced via Policies)

| Action | main_branch_admin | branch_supervisor | salesperson | online_team | online_supervisor |
|---|---|---|---|---|---|
| Initiate physical return (`return.initiate`) | YES | YES (own branch) | YES | no | no |
| Approve physical return within limit (`return.approve.limited`) | YES | YES (own branch) | no | no | no |
| Approve physical return above limit (`return.approve.unlimited`) | YES | no | no | no | no |
| Initiate online return (`return.initiate`, policy-scoped to the online channel) | YES | no | no | YES | YES |
| Approve online refund within limit (`online.refund.approve.limited`) | YES | no | no | no | YES |
| Approve online refund above limit (`return.approve.unlimited`) | YES | no | no | no | no |
| Report damaged garment (`damage.report` — NEW) | YES | YES | YES | YES | YES |
| Verify damage report (`damage.verify` — NEW) | YES | YES (own branch) | no | no | no |
| Approve damage disposition (`damage.disposition` — NEW) | YES | no | no | no | no |
| Process Path B refund at original branch (`return.initiate` + `return.approve.limited` context) | YES | YES (own branch) | no | no | no |
| View returns / damaged stock | YES (all) | YES (own branch) | own+today | online-scoped | online-scoped |

**Seeder corrections this phase must land (in the session that first enforces the token):**
1. `salesperson` gains `return.initiate` (docs/05 §4.1 "Initiate physical return — Salesperson: Yes"; the Phase 1 seeder omitted it because the token had no consumer until now).
2. `online_team` gains the online-return initiate grant — implemented by granting `return.initiate` with the online-channel policy scope (§3.7 decision 12) rather than a new token.
3. New tokens `damage.report` (all five roles), `damage.verify` (supervisor + admin), `damage.disposition` (admin only) are added to the seeder and granted.

Branch scope: returns carry `branch_id` (the processing branch) → `HasBranchScope` applies; damaged-garment routing crosses branches BY DESIGN (branch → Main Branch), so the damage module's read surfaces scope by custody state, not just current branch — specified per session. The exact matrix is asserted per-route in the UI sessions and consolidated in 5.9 (mirrors Phase 3's 3.11 pattern).

### 3.6 New permission tokens — naming and registration plan

Per docs/05 §3.4 (`{module}.{action}` convention). Registered in `RolePermissionSeeder` in **Session 5.2** (first enforcement), granted per §3.5, and covered by policy tests in the same session:

| Token | Module | Rationale |
|---|---|---|
| `damage.report` | damaged_stock | docs/05 §4.1 "Report damaged garment — all roles Yes"; floor-level action |
| `damage.verify` | damaged_stock | docs/05 §4.1 supervisor verification (WF-12 step 2); admin implicit |
| `damage.disposition` | damaged_stock | docs/05 §4.1 "Approve damage disposition — Main Admin only" (WF-12 step 5) |

The `return.*` / `online.refund.approve.limited` tokens already exist — Phase 5 only wires Policies to them and fixes the two grant gaps (§3.5). **No new return-side tokens are created** (§3.7 decision 12).

### 3.7 Key design decisions resolved in this plan (Appendix-B style)

1. **Online return garment routing reuses the transfer engine — no pipeline widening (ADR-006 alignment).** The garment arrives at the online channel physically but is still `sold` in the ledger (courier dispatch marked it sold in Phase 4). WF-11's flow is therefore: online staff receives the garment → `return_from_customer` records `sold → available` AT the online branch (one governed movement, the same type physical returns use) → the garment is routed back to the original physical branch as a NORMAL transfer (`TransferService::createRequest → approve → dispatch → receive`), because the transfer engine requires `available` garments and must stay untouched. The alternative — widening WF-6/7 to carry `sold`/`damaged` garments — is REJECTED: the pipeline's contention guarantees (docs/16 §R1, `TransferConcurrencyTest`) are built on the available-stock state machine and would be put at risk for a low-volume administrative flow. `return_from_customer`'s projection update clears `reservation_reference_*` — harmless here (sold garments are never reserved) and asserted by test.
2. **Movement-type registration plan (the roadmap's mandatory rule).** Registrations land IN the session that implements the workflow (rule 11), each with transition tests + zero-side-effect rejection tests:
   - 5.2: `TYPE_DAMAGE_REPORT` widened `[available]` → `[available, clearance]` (floor stock AND clearance stock can be reported damaged; POS sells clearance stock, so clearance garments are damage-reportable).
   - 5.3: `TYPE_RETURN_TO_SUPPLIER` `[damaged, under_inspection]` → `returned_to_supplier`; `TYPE_INSPECTION_START` `[damaged]` → `under_inspection`; `TYPE_INSPECTION_COMPLETE` `[under_inspection]` → `available` (repair outcome only); `TYPE_CLEARANCE_MARK` `[under_inspection, damaged]` → `clearance`; `TYPE_DISPOSAL` `[damaged, under_inspection]` → `disposed`.
   - 5.4: `TYPE_RETURN_FROM_CUSTOMER` `[sold]` → `available`.
   - **Defective returns compose two governed movements, never one custom transition:** the return restores the garment (`sold → available`) and the immediate damage report blocks it again (`available → damaged`) — two ledger rows, full audit honesty, zero new to-status mapping (`determineToStatus` needs NO changes this phase). A single `sold → damaged` return transition would hide the restore step and break the disposition vocabulary.
3. **Refund cash boundary — the Phase 6 hand-off (Phase 4's minimal-cash precedent).** Phase 5 writes ONLY `refund_disbursement` cash transactions (the type is already in the Phase 4 `cash_transactions` CHECK — no CHECK alteration). Physical-branch refunds need a branch account, so 5.4's migration widens `cash_accounts.account_type` CHECK to add `branch` and seeds one account per active branch (`firstOrCreate`, idempotent — the `BranchSeeder` pattern). Salesperson-level cash stays Phase 6 (`@deferred(Phase 6)`): WF-10's "debit salesperson's or branch cash account" is implemented as the BRANCH account debit; per-salesperson attribution arrives with Phase 6's salesperson accounts and handover flow. Account rows are locked AFTER document/garment rows (the `CourierSettlementService` global ordering); `balance_after` is computed under the lock; a hand-off guard test asserts the refund path writes ONLY `refund_disbursement` rows. Phase 6 owns handovers, closings, expenses, supplier payments, and may extend the schema — same pattern as Phase 3's `payment_methods` and Phase 4's online-channel account ownership notes.
4. **WF-11 Path B money flow — a two-legged ledger entry, no new infrastructure.** When the original branch processes the Path B refund, the branch account is debited (the refund the customer received) and the online-channel account is credited (the money the original branch sends back to the online channel) — two `refund_disbursement`/`courier`-adjacent rows sharing one reference (`reference_type = 'return'`, `reference_id = return id`), written in the same transaction under both account locks (ascending account-id order). Formal inter-branch settlement instruments (bank-deposit documents, reconciliation reports) remain Phase 6/9 (`@deferred`).
5. **COD refund timing — money must have landed before it can leave.** A COD order's refund is payable from the online channel ONLY after its COD was settled (`payment_status = cod_settled`) — before settlement the money is with the courier, and refunding would create negative cash. The rule: `ReturnService` refuses online COD refunds unless `cod_settled`; the return sits in `refund_status = approved` with the refund held until settlement lands (the online return view surfaces the blocked reason). Advance orders refund immediately (money was received at confirm/record time). Race with settlement: the refund's account debit and the settlement's credit serialize on the account row lock — contention-tested in 5.6. Decision recorded as an ADR in 5.6's commit.
6. **Exchange modeling — a return + a NEW normal sale, linked (ADR required).** WF-10's "if exchange: calculate price difference" is implemented WITHOUT a bespoke exchange engine: the return is processed normally (refund may be 0.00), and the replacement garment is sold through a NEW, ordinary POS sale; `returns.replacement_sale_invoice_id` (nullable link column, added in 5.4's migration — a docs/03-compatible extension exactly like Phase 4's forward-created payment columns) records the linkage so customer history and reporting can present the exchange as one story. The price difference is the natural net of the two immutable documents; if the replacement sale is refused or abandoned, the return stands alone (the link column stays null). POS immutability (BRD §8.5) is preserved — nothing mutates the original invoice.
7. **Approval-limit home — `system_settings`, not a policy table (ADR required).** The supervisor refund limit ("management-configured", BRD §11.3) is stored as `system_settings` key `returns.refund_approval_limit` (numeric string, admin-editable through the existing `system_settings.manage` surface and the `PrinterSettings`-style pattern), with `config('nondon.refund_approval_limit', 5000)` as the default fallback. Eligibility ALWAYS reads the invoice's `return_policy_snapshot` (the policy truth at sale time — BRD §11.1 "preserved for historical eligibility"), never current config. The full `return_policies` table + admin management UI (docs/03 §3.10 area, `config/nondon.php` docblock "planned for Phase 5") is **deferred with a trigger**: build it when management needs per-product-category or time-varying policies; until then a table with one active row would be speculative schema — the exact thing Phase 4's "the CHECK grows with the first real need — never speculatively" precedent rejects. The `config/nondon.php` docblock is corrected in 5.1's commit to point at this decision.
8. **Damaged-garment routing to Main Branch — dedicated custody movements, NOT the transfer pipeline (ADR required).** WF-12 step 3 ("create transfer request to Main Branch… dispatch… receives, status → under_inspection") is implemented as: supervisor verification completes → the garment travels under branch responsibility → **Main Branch records custody with `inspection_start` (`damaged → under_inspection`, `to_branch = Main Branch`)** when it physically receives the garment. The in-between state is honest ledger reality: the garment stays `damaged` AT the reporting branch until Main Branch confirms receipt — no invented `in_transit` state for a flow that is a supervisor's signed hand-off, not a stock-rebalancing transfer. Widening the WF-6/7 transfer pipeline to carry damaged garments is REJECTED (rationale as in decision 1); the transfer REQUEST document is likewise not used — the damage report row itself is the routing document (`damage_reports.status`: `pending → verified → inspected`, `disposition = send_to_main`). A garment physically in transit between branches without ledger custody change is the SAME accepted risk window as a supervisor walking a sold garment to a customer — bounded, human-scale, and audited at both ends.
9. **Supplier returns stay factual, not financial — no `supplier_returns` table.** WF-12's "create supplier return record" is satisfied by the damage report row itself: `disposition = return_to_supplier` + `disposition_notes` capturing supplier/reference + the `return_to_supplier` movement referencing the damage report (`reference_type = 'damage_report'`). docs/03 defines no supplier-returns table; creating one for a fact that one row already records is speculative schema (decision 7's precedent). Money settlement (credit note / replacement purchase / supplier payment linkage) is Phase 6 (`@deferred(Phase 6)`). Supplier REJECTION handling (WF-12 step 6) re-dispositions the SAME damage report (`disposition = rejected_by_supplier`), returning the garment to a blocked damaged-stock holding state pending a fresh admin decision — no new report, no new movement until the re-disposition lands.
10. **Duplicate-return prevention is per sale-line, DB-enforced.** Each sale invoice item IS one garment (no qty columns), so "the same item returned twice" is exactly "the same `sale_invoice_item_id` appearing in two return items". Backstop: **partial unique indexes** — `return_items_sale_invoice_item_unique ON (sale_invoice_item_id) WHERE sale_invoice_item_id IS NOT NULL` and the same for `online_order_item_id` — one return per sold line, table-wide, DB-enforced (the `courier_settlement_lines_order_claim_unique` precedent). Service-level guard under the lock gives the friendly error; the index is the race-proof truth. A garment-lifetime uniqueness rule is explicitly WRONG (a garment can be sold → returned → resold → returned again) — tested so a future session does not "fix" this backwards.
11. **Refund approval is a real two-phase state machine.** `refund_status`: `pending → approved → completed`, with `rejected` as the side exit — because above-limit refunds MUST be able to sit pending awaiting admin action (the BRD's escalation path), and because a rejected return must leave a durable record (why the refund was refused, by whom). Within-limit refunds MAY approve + complete in one supervisor action (one transaction, the common path — no forced double-click); above-limit refunds approve (admin) in one action and complete (staff, after the money actually moved) in another. Every transition is audited with actor + reason; the garment restore (`return_from_customer`) fires at COMPLETION (the refund done), not at initiation — a pending/rejected return never changes stock.
12. **Online return initiation reuses `return.initiate` — policy-scoped by channel, no token sprawl.** docs/05 §3.4 defines exactly one initiate token; the §4.1 matrix distinguishes physical vs online initiation BY ROLE. `ReturnPolicy` therefore exposes `initiatePhysical` (salesperson/supervisor/admin, own-branch scope) and `initiateOnline` (online_team/online_supervisor/admin, online-channel scope) behind the SAME token — the channel is a property of the workflow, not the permission. Adding `online.return.initiate` is REJECTED (token sprawl against a documented convention).
13. **Partial returns are first-class.** Any subset of a sale's items may be returned (one at a time across visits, too — a customer returning one of three garments today and another next week is legitimate and must work). The invoice remains untouched; `returns` rows accumulate per visit; the partial-unique backstops make each line un-returnable-once-refunded; the ONLINE payment status uses the pre-declared `partially_refunded` when some-but-not-all items refund. Order-level online status reaches `returned` only when every item is returned/refunded — derived, never hand-set (the 4.5 `refreshOrderStatusFromItems` derivation precedent).
14. **The refund does not restore availability twice, and the restore does not refund twice — movement/return coupling is one-directional.** `return_from_customer` is recorded by the return COMPLETION transaction only; no other flow may record it (the guard-test allow-list does not change — `ReturnService` is a caller of `record()`, not a writer). Conversely, a return's refund amounts are computed from the immutable invoice items, never from current prices. Both directions asserted by tests.

### 3.8 The `@deferred(Phase 5)` anchor inventory (verified 30 November 2026 — the gate's fact base)

Every boundary Phase 4 parked for this phase, with its code location — Session 5.0 re-verifies each and Session 5.6 consumes them:

| # | Anchor | Location |
|---|---|---|
| 1 | Cancel-after-dispatch maps advance orders to `refund_pending` — "the Phase 5 refund workflow resolves it" | `OnlineOrderService::cancelDispatchedOrder()` (mapping under lock) |
| 2 | Delivered orders are NOT cancellable — "returns are handled by the returns workflow (Phase 5)" | `OnlineOrderService` cancellation guards (named rejection messages) |
| 3 | Garments stay `sold` after cancel-after-dispatch — "the WF-10 online return path routes them back in Phase 5, @deferred" | `OnlineOrderService` docblock + audit payload (`garments_stayed_sold`) |
| 4 | Refund transitions `advance_received → refunded / partially_refunded` refused — "the Phase 5 returns workflow (not implemented yet)" | `OnlinePaymentService::throwIllegalAdvanceTransition()` |
| 5 | Payment-status transition map documents Phase 5 exits as reserved | `OnlinePaymentService` class docblock |
| 6 | `OnlineOrder::STATUS_RETURNED`, `STATUS_REFUND_PENDING`; `OnlineOrderItem::STATUS_RETURNED/REFUNDED`; `PAYMENT_STATUS_REFUNDED/PARTIALLY_REFUNDED` — declared, CHECK-constrained, unwritten | `OnlineOrder`, `OnlineOrderItem` models + migrations 000070/000071 |
| 7 | `refund_disbursement` cash ledger type reserved — "Phase 6 refund writer" | `cash_transactions` type CHECK (migration 000081) + `CashTransaction` docblock |
| 8 | `SaleService::void()` refuses — "Use the Returns module (Phase 5)" | `SaleService::void()` + `SaleInvoicePolicy::void()` |
| 9 | "Return history appears with the Returns module (Phase 5)" | `resources/views/livewire/customers/view.blade.php` |
| 10 | Returns re-linking deferred | `CustomerService` docblocks |
| 11 | Module slots commented: `ReturnsServiceProvider`, `DamagedStockServiceProvider` | `app/Providers/AppServiceProvider.php` |
| 12 | "Damaged stock is reported on floor stock (Phase 5 widens if needed)" | `InventoryMovementService::ALLOWED_FROM_STATUSES` comment |
| 13 | `return_policies` table "planned for Phase 5" (resolved by §3.7 decision 7) | `config/nondon.php` docblock |
| 14 | Dispatch UI: "final until the Phase 5 return path" | `resources/views/livewire/online/orders/view.blade.php` |
| 15 | Movement-type registration ownership for Phase 5 types | docs/16 §3 deferred-work table (row: "Register Phase 5 movement types… Owner Phase 5") |
| 16 | `OnlineOrderDispatched` event docblock — "the documented integration point for Phase 5's online return path" | `app/Modules/Online/Events/OnlineOrderDispatched.php` |
| 17 | `OnlineOrderPolicy::recordPayment` docblock — refunds "already hold their own `online.refund.approve.limited`" | `app/Modules/Online/Policies/OnlineOrderPolicy.php` |

---

## Session 5.0: Phase 5 Pre-Implementation Safety Review (GATE)

**Goal:** Convert every Phase 5 boundary Phase 4 parked (§3.8's 17 anchors) into CHECKED, EVIDENCED items; re-verify the baseline on a fresh PostgreSQL database; and decide the four design cruxes of this phase IN WRITING before any code exists. Deliverable: **`docs/20-phase-5-pre-implementation-safety-review.md`** with each item CHECKED and EVIDENCED (code reference + test name + verdict). **No Phase 5 feature code is written in this session.**

**Estimated time:** 2-3 hours

### Prerequisites
- Phases 1–4 complete; working tree clean; `main` pushed.

### Deliverables

**1. `docs/20-phase-5-pre-implementation-safety-review.md`** — for each checklist item: verdict, evidence (file + line + test), decisions recorded:

1. **All 17 `@deferred(Phase 5)` anchors verified present and accurately described** (§3.8's table re-checked against HEAD; any drift corrected in THIS document's §3.8 in the same commit).
2. **Baseline regression re-proven:** full Pest suite green on fresh PostgreSQL (expect 1177/4,528 or better); `GarmentWriterGuardTest`, `InventoryMovementValidationTest` (the R2 unknown-type rejection suite), `ProjectionConsistencyTest`, `TransferConcurrencyTest`, `OnlineOrderConcurrencyTest`, `CrossModuleContentionTest` named explicitly green; Pint clean.
3. **Movement-type governance plan confirmed** (§3.7 decision 2's per-session registration table): prove `return_from_customer`, `return_to_supplier`, `inspection_start`, `inspection_complete`, `clearance_mark`, `disposal` are currently KNOWN-but-UNGOVERNED (the R2 guard passes them by design — docs/16 §R2.2 test names this explicitly), `damage_report` is governed `[available]` only, and `determineToStatus()` already maps every Phase 5 type (no mapping changes needed). Commit: each type becomes governed in its owning session with transition tests — the ungoverned-pass extension point CLOSES for Phase 5 types as they gain workflows.
4. **The four design cruxes decided and recorded (each becomes an ADR in its implementing session's commit):**
   a. **Exchange modeling** (§3.7 decision 6): return + linked new sale; `replacement_sale_invoice_id` column; no bespoke exchange engine.
   b. **Damaged-garment routing to Main Branch** (§3.7 decision 8): dedicated custody movements (`inspection_start` on Main-Branch custody confirmation), NOT transfer-pipeline widening; the rejected alternative documented with reasons.
   c. **Refund cash boundary + Path B money flow** (§3.7 decisions 3-5): `branch` account-type widening; `refund_disbursement` writer; two-legged inter-account entry; COD-refund-after-settlement rule; salesperson cash `@deferred(Phase 6)`.
   d. **Supplier-return record modeling** (§3.7 decision 9): damage-report-row-based record; no `supplier_returns` table; money settlement `@deferred(Phase 6)`.
5. **Extension points and performance plan** (docs/16 §R5 item 5 pattern): the new read-heavy screens Phase 5 adds (return list/view, damage report list/board, disposition console) with their index plan (`idx_returns_branch_date (branch_id, created_at)`, `idx_returns_original_invoice (original_sale_invoice_id)`, `idx_return_items_garment (garment_id)`, the two partial-unique backstops, `idx_damage_reports_garment`, `idx_damage_reports_branch_status (branch_id, status)`, `idx_damage_reports_reported_at`); commitment to extending `ProjectionConsistencyTest` with return + damage cases (5.4/5.9); re-statement of the Phase 7 projection-migration hook and the R4 `requested_at` index triggers (docs/16 §3) — untouched by this phase.

**2. Verification runs (evidence recorded in docs/20):** full suite green on fresh PostgreSQL; the six named suites green; Pint clean.

**3. Roadmap update:** `docs/11-development-roadmap.md` Phase 5 gate line annotated with the docs/20 delivery.

### Acceptance criteria — Session 5.0 (COMPLETE — see docs/20)
- [x] `docs/20` exists with all five items checked, each carrying a code reference and named passing tests (all 17 anchors re-verified against HEAD `ab28652` with zero drift; the six named suites individually green; the movement-governance maps mechanically extracted).
- [x] All four design cruxes are decided in writing with the rejected alternatives documented (docs/20 §4 — exchange = return + linked new sale; damaged routing via custody movements; cash boundary = branch widening + `refund_disbursement` writer + two-legged Path B + COD-after-settlement; supplier returns factual-only on the damage report row).
- [x] Full suite green on fresh PostgreSQL (1177/4,528, exit 0, 200.58s — exact planning-baseline match) + Pint clean (322 files) — evidence quoted in docs/20 §0/§2/§6.
- [x] No feature code, no schema change, no route change in this session's diff (docs-only: docs/20 new; docs/11 gate annotation; this tracker).
- [x] Committed AND pushed (`docs(phase-5): pre-implementation safety review — anchors evidenced, design cruxes decided`).

**Gate decisions carried into implementation:** (1) Exchange = return + linked new sale (ADR in 5.4). (2) Damaged routing via custody movements, transfer pipeline untouched (ADR in 5.2). (3) Cash boundary: `branch` account widening + `refund_disbursement` writer + COD-after-settlement (ADR in 5.4/5.6). (4) Supplier returns factual-only, no new table (ADR in 5.3).

---

## Session 5.1: Returns & Damaged-Stock — Data Model, Numbering & Policy Surface

**Goal:** Create both modules' data models exactly per docs/03 §3.9 and §3.13, the two number services (advisory-lock pattern, offsets 9000005/9000006), the model layer, the policy classes (tokens wired but enforcement goes live with the flows), the domain events, and the module skeletons. Backend foundation only — **no business flows, no stock impact**.

**Estimated time:** 3-4 hours

### Prerequisites
- Session 5.0 gate passed (docs/20 delivered).

### Deliverables

**1. Migrations:**
- `returns` — exact columns per docs/03 §3.9 (`return_number` UNIQUE; `return_type` CHECK `physical_pos|online`; `original_sale_invoice_id` FK nullable; `original_online_order_id` FK nullable; `branch_id` FK NOT NULL; `processed_by` FK NOT NULL; `customer_id` FK nullable; `total_refund_amount`; `refund_method` VARCHAR(30); `refund_status` CHECK `pending|approved|rejected|completed` default `pending`; `approved_by`/`approved_at`; `return_reason`; `is_defective` boolean default false) **plus the two documented extensions**: `replacement_sale_invoice_id` FK nullable (§3.7 decision 6 — created once here to avoid a second migration touching a hot table, unused until 5.4) and `completed_at` TIMESTAMPTZ nullable (the completion timestamp the state machine needs; docs/03 omits it, `approved_at` alone cannot mark completion). Indexes: `idx_returns_branch_date (branch_id, created_at)`; `idx_returns_original_invoice (original_sale_invoice_id)`; `idx_returns_original_order (original_online_order_id)`; `idx_returns_refund_status (refund_status)`; index on `customer_id`. Timestamps per convention.
- `return_items` — exact columns per docs/03 §3.9 (`return_id` FK cascade; `garment_id` FK NOT NULL; `sale_invoice_item_id` FK nullable; `online_order_item_id` FK nullable; `refund_amount` NOT NULL; `disposition` CHECK `restock|damaged|return_to_main|return_to_supplier|clearance` default `restock`; created_at) **plus** `returned_at` TIMESTAMPTZ (when the physical garment was received back — Path B receives the garment days before the refund completes). Indexes: `return_id`; `idx_return_items_garment (garment_id)`; `idx_return_items_invoice_item (sale_invoice_item_id)`; `idx_return_items_order_item (online_order_item_id)`; **the two partial-unique duplicate backstops** `return_items_sale_invoice_item_unique ON (sale_invoice_item_id) WHERE sale_invoice_item_id IS NOT NULL` and `return_items_online_order_item_unique ON (online_order_item_id) WHERE online_order_item_id IS NOT NULL` (§3.7 decision 10 — asserted by a schema test including the WHERE clause).
- `damage_reports` — exact columns per docs/03 §3.13 (`report_number` UNIQUE; `garment_id` FK NOT NULL; `branch_id` FK NOT NULL; `reported_by` FK NOT NULL; `reported_at` default now; `damage_description` TEXT NOT NULL; `evidence_path` TEXT nullable; `verified_by`/`verified_at` nullable; `disposition` CHECK `pending|send_to_main|repair|return_to_supplier|clearance|keep_damaged|dispose|rejected_by_supplier` default `pending`; `disposition_by`/`disposition_at` nullable; `disposition_notes` TEXT nullable; `status` CHECK `pending|verified|inspected|disposed` default `pending`). Indexes: `idx_damage_reports_garment (garment_id)`; `idx_damage_reports_branch_status (branch_id, status)`; `idx_damage_reports_reported_at (reported_at)`; index on `disposition`.
- `system_settings` row convention documented for `returns.refund_approval_limit` (no migration — the table exists since Phase 2; the key is written by the admin settings surface in 5.4).

**2. Number services:** `ReturnNumberService` (`RET-YY-NNNNN`, `LOCK_OFFSET = 9000005`, `DOC_TYPE = 'return'`) and `DamageReportNumberService` (`DMG-YY-NNNNN`, `LOCK_OFFSET = 9000006`, `DOC_TYPE = 'damage_report'`) — exact copies of the `SaleNumberService` pattern (advisory xact lock per fiscal year, `document_sequences` counter, closed-FY rejection); docblocks cross-referencing the full offset registry (9000000–9000004 taken).

**3. Models:** `Return` (`App\Modules\Returns\Models\Return` — note the PHP reserved word; the class may be `SalesReturn` with table `returns` if the reserved word forces it — decision recorded in the commit, docs/03 table name is NOT negotiable), `ReturnItem`, `DamageReport` — relations, status helpers (`isPending/isApproved/isCompleted/isRejected`), `Auditable` trait (`auditPrefix = 'return'` / `'damage_report'`, `auditCategory = 'returns'` / `'damaged_stock'`); `HasBranchScope` on `Return` (branch_id). `Return` exposes `canBeApprovedBy(User)` (limit-aware, implemented fully in 5.4).

**4. Policies:** `ReturnPolicy` (`viewAny`/`view` per §3.5; `initiatePhysical`/`initiateOnline` behind `return.initiate` per §3.7 decision 12; `approveLimited`/`approveUnlimited`; placeholders enforced from 5.4/5.6) and `DamageReportPolicy` (`report`/`verify`/`dispose` behind the new `damage.*` tokens).

**5. Events:** `ReturnInitiated`, `ReturnCompleted`, `ReturnRejected`, `DamageReported`, `DamageDispositionDecided` — payload-carriers (ids + counts), dispatched AFTER commit only (ADR-021).

**6. Module skeletons:** `ReturnsServiceProvider` and `DamagedStockServiceProvider` registered (the commented slots in `AppServiceProvider` uncommented); `AuditService::inferCategory()` verified (already maps both prefixes — evidence recorded, no change expected).

**7. Routes (minimal, for tests only):** `POST /returns` (physical return initiation endpoint — full UI is 5.5) and `POST /damage-reports` (5.2) behind policies; `GET` list placeholders.

**8. Seeder corrections:** `salesperson` gains `return.initiate`; new tokens `damage.report`/`damage.verify`/`damage.disposition` created and granted per §3.5 (the grants go live as policies enforce them in 5.2+; asserting the grants here by test prevents a late surprise). `config/nondon.php` docblock corrected to reference §3.7 decision 7 (system_settings limit; return_policies table deferred with trigger).

**9. Tests (`tests/Feature/Returns/ReturnDataModelTest.php` + `tests/Feature/Damage/DamageDataModelTest.php`):**
- Schema conformance: every docs/03 column, CHECK enum, index name, and the two partial-unique WHERE clauses asserted against live PostgreSQL information_schema.
- Number generation: `RET-YY-NNNNN` / `DMG-YY-NNNNN` sequential within FY; closed FY rejected; advisory-offset registry documented (two sequential generations distinct; the parallel no-duplicate proof lives in `tests/Concurrency/` on the two-connection harness, following the 4.1/4.8 precedent).
- Zero business behavior: creating the module registers NOTHING in `inventory_movements`, `garment_current_stock`, or `cash_transactions` (the create-is-inert contract, the 4.1 precedent).
- Permission grant matrix in the seeder: salesperson holds `return.initiate`; the three damage tokens exist with the §3.5 grants; `main_branch_admin` holds everything (Permission::all()).
- Model unit tests: status helpers, scope behavior, audit prefix/category wiring, `HasBranchScope` on `Return`.
- Events: each event's payload shape; dispatch-after-commit contract asserted with a rolled-back transaction test.

### Acceptance criteria — Session 5.1 (COMPLETE — see the Progress Tracker for the commit)
- [x] `returns` / `return_items` / `damage_reports` match docs/03 §3.9/§3.13 exactly (enums, FKs, indexes, names) plus the three documented extensions (replacement link, completed_at, returned_at) — verified live in PostgreSQL, schema test committed (`ReturnDataModelTest` + `DamageDataModelTest` information_schema/pg_catalog assertions: every column type + nullability, all five CHECK enums, the seven binding index names, the FK map with delete behaviors, and — exactness both ways — `return_items` created_at ONLY, `damage_reports` reported_at ONLY).
- [x] Duplicate-return backstops are DB-enforced partial unique indexes (raw-SQL second-insert → 23505 proof for BOTH `sale_invoice_item_id` and `online_order_item_id`), garment-lifetime uniqueness explicitly absent and test-documented (the same garment returned on two separate sale lines commits cleanly — decision 10's "must not be fixed backwards" guard).
- [x] `RET-` (9000005) and `DMG-` (9000006) number services follow the advisory-lock pattern; closed FY blocks (no counter burned); parallel generation cannot duplicate (two-connection 55P03 block → committed-winner → strict counter advance, plus the offsets-independent proof — `tests/Concurrency/ReturnNumberConcurrencyTest.php`).
- [x] Policies + tokens wired; seeder corrections landed (salesperson `return.initiate`; damage tokens + the §3.5 grants — report: all five roles, verify: supervisor+admin, disposition: admin only); permission tests green for all 5 roles (admin Permission::all() asserted name-by-name; the online_team `return.initiate` deferral to 5.6 pinned by test).
- [x] Module skeletons registered (the anchor-11 AppServiceProvider slots live); audit categories verified (`return.*` → returns, `damage.*` → damaged_stock — model `auditCategory` wiring asserted AND `AuditService::inferCategory` evidence recorded, no change expected and none made); events dispatch only after commit (the ADR-021 contract test: rolled-back writes leak no state; naive in-transaction dispatch documented as the anti-pattern; the sanctioned commit-then-dispatch pattern fires exactly once with the real payload).
- [x] Full suite green on fresh PostgreSQL + Pint clean; numbers recorded: **1177/4,528 → 1236/4,929** (+59 tests, +401 assertions — `ReturnDataModelTest` 30, `DamageDataModelTest` 25, `ReturnNumberConcurrencyTest` 5; no test removed or weakened); committed AND pushed (`feat(returns): returns & damaged-stock data model + numbering foundation`).

**Plan-vs-reality notes (rule 2, recorded in the session's commit):** (1) The plan's `refund_status`/`is_defective`/`status`/`disposition` DB defaults are NOT NULL with defaults (docs/03's SQL omits the NOT NULL keywords; the session plan's "default pending" implies the machine's start state — a nullable refund_status would undermine decision 11's two-phase machine). (2) The `Return` class-name reservation was exercised: class `SalesReturn`, table `returns` (the allowed option — docs/03 table name NOT negotiable), audit prefix stays `return`. (3) The route contract for the two test-only POST endpoints is an explicit 503 + session pointer (5.4/5.2) with zero side effects — authorized callers get a named stub, unauthorized get 403 — so the policy wiring is provable now without faking a flow. (4) `viewAny` token surfaces: `ReturnPolicy` accepts any return-side token OR `online.refund.approve.limited` (online_supervisor views; online_team waits for the 5.6 grant — pinned by test); `DamageReportPolicy` accepts any `damage.*` token. (5) `config/nondon.php` gained the `refund_approval_limit` default key alongside the corrected docblock (decision 7's fallback home — read by `SalesReturn::canBeApprovedBy()`/`refundApprovalLimit()`, the pure policy-surface helper this session exposes; `SystemSetting` override behavior asserted).

---

## Session 5.2: Damaged Stock Core I — Damage Report, Immediate Sale Block, Verification & Main-Branch Routing (WF-12 steps 1-3)

**Goal:** Implement the damage-report lifecycle from floor report to Main-Branch custody: `DamageService::reportDamage()` (the IMMEDIATE sale block — the garment must be unsaleable the instant the report commits), supervisor verification, and the routing-to-Main-Branch custody hand-off. Registers the **widened `damage_report` governance** with transition tests and proves the block cannot race a POS checkout into selling a damaged garment. Backend-only.

**Estimated time:** 4-5 hours

### Prerequisites
- Session 5.1 complete (`damage_reports`, `DamageReportNumberService`, `DamageReportPolicy`, tokens granted).

### Deliverables

**1. Movement-type governance (the roadmap's mandatory rule, this session's registration):**
- `ALLOWED_FROM_STATUSES[TYPE_DAMAGE_REPORT]` widened `[STATUS_AVAILABLE]` → `[STATUS_AVAILABLE, STATUS_CLEARANCE]` (POS sells clearance stock — clearance garments are damage-reportable; reserved/sold/in-transit garments are NOT — a reserved garment belongs to a transfer, a sold garment belongs to a customer; defective SOLD garments arrive through returns in 5.4's composition).
- Transition tests: damage report on `available` → `damaged` (ledger + garment + projection three-way assert); on `clearance` → `damaged`; on `reserved`/`sold`/`in_transit`/`under_inspection`/`missing`/`frozen`/`disposed`/`returned_to_supplier` → `ValidationException` naming the status, ZERO rows written (the 3.12 rejection-test shape); unknown-type rejection unchanged (R2 regression).

**2. `DamageService` (`app/Modules/DamagedStock/Services/DamageService.php`):**
- `reportDamage(Garment $garment, User $reporter, string $description, ?string $evidencePath = null): DamageReport` — WF-12 step 1: permission `damage.report`; ONE transaction: lock garment row (`lockForUpdate`, re-verify damage-reportability AFTER the lock — the TOCTOU split), `DMG-YY-NNNNN` number, `InventoryMovementService::record(TYPE_DAMAGE_REPORT, reference_type: 'damage_report')` (available/clearance → damaged — the immediate block), damage report row created (`status = pending`, `branch_id = garment's current branch`), audit `damage.report` inside the transaction; `DamageReported` after commit.
- **The block is immediate and total:** from commit, `canBeSold()` is false (damaged is in `NON_SALEABLE_STATUSES`), POS lookup paths exclude the garment, online availability queries exclude it — asserted by direct POS-attempt test (`SaleService::complete` on the garment → `GarmentNotAvailableException` with the damaged status named).
- `verifyDamage(DamageReport $report, User $supervisor, ?string $notes): DamageReport` — WF-12 step 2: `damage.verify`; report `pending → verified`, `verified_by/verified_at` stamped; NO garment movement (verification is a fact record, not a stock event); audit `damage.verify`.
- `routeToMain(DamageReport $report, User $supervisor): DamageReport` — WF-12 step 3 per §3.7 decision 8: sets `disposition = send_to_main` (the supervisor's submission fact); NO garment movement yet (the garment stays `damaged` at the reporting branch under branch responsibility — the honest-custody model); audit `damage.route`; the Main-Branch custody confirmation lands in 5.3's `startInspection()` (which records the `inspection_start` movement with `to_branch = Main`).

**3. Permission wiring:** `damage.report` (all roles), `damage.verify` (supervisor + admin, own-branch scope) enforced via `DamageReportPolicy`; matrix tests.

**4. Concurrency tests (`tests/Concurrency/DamageReportConcurrencyTest.php`, on `ConcurrencyTestCase`):**
- **POS sale vs damage report on the same garment:** competitor holds the garment row lock (a sale completing); the damage report blocks (55P03-bounded), re-validates after the lock; exactly one winner — either the garment sold (report then REJECTED with the sold status named) or the garment damaged (sale then rejected by `canBeSold()`) — never both, never a damaged-but-sold garment, three-way consistency spot-checked after.
- **Double report race:** two concurrent `reportDamage` calls on the same garment → exactly one report; the second rejected with zero side effects (row-lock re-verification).
- **Report vs transfer reservation:** a garment reserved for a transfer cannot be damage-reported (status guard) — the transfer wins cleanly, no orphan report.

**5. Service-level tests (`tests/Feature/Damage/DamageReportTest.php`):**
- Happy path: report → garment `damaged` in ledger + garment + projection (three-way), report row correct, audit `damage.report` with category `damaged_stock`, event after commit.
- Clearance-stock damage report (the widened rule) — garment clearance → damaged; POS then rejects it.
- Immediate block: POS sale attempt, online availability query, and cross-branch browser all exclude the garment from the instant of commit.
- Verification: permission matrix (supervisor 200, salesperson 403); state guard (double-verify rejected); no movement rows created by verify (fact-vs-stock separation asserted).
- Routing: `send_to_main` recorded; garment still `damaged` at the reporting branch (custody model asserted); audit complete.
- Zero side effects on every rejection path (rolled-back report leaves no movement, no report row, no audit row — the atomicity test).
- Fiscal-year boundary: closed FY rejects the report (number generation inside the transaction consumes no serial on rejection).

### Acceptance criteria — Session 5.2 (COMPLETE — see the Progress Tracker for the commit)
- [x] `damage_report` governance widened to `[available, clearance]` with full transition tests (allowed + all rejected from-statuses, zero-side-effect assertions) — the roadmap's mandatory registration rule satisfied for this session's type (`InventoryMovementValidationTest`: the 8 rejected from-statuses + the double-report case as the 3.12 rejection shape, the available + clearance positive controls; `DamageReportTest`'s drift guard pins `DamageService::REPORTABLE_STATUSES === ALLOWED_FROM_STATUSES[TYPE_DAMAGE_REPORT]`; the R2 unknown-type rejection unchanged and green).
- [x] The sale block is immediate and proven: POS/online paths reject a damaged garment from the instant the report commits (contention-tested against a live checkout, not just sequentially — `DamageReportConcurrencyTest`: the in-flight SALE blocks the report (55P03) and wins with the report retry rejected sold-named; the in-flight REPORT blocks the POS checkout (55P03) and wins with the sale retry rejected `GarmentNotAvailableException` damaged-named; never both, never a damaged-but-sold garment; three-way spot-checks both directions; the browser/online-availability exclusions asserted at service level).
- [x] WF-12 steps 1-3 implemented: report (numbered, audited, blocked — one transaction: lock → re-verify AFTER lock → DMG number → report row → widened movement → audit; `DamageReported` after commit per ADR-021), verify (permission-scoped, fact-only — zero movement rows asserted, findings in the audit trail), route-to-main (custody model — `send_to_main` recorded, garment stays `damaged` at the reporting branch, zero movement rows, `disposition_by` untouched; ADR-023 landed per the docs/20 §4.2 binding).
- [x] Permission matrix enforced (damage.report all roles — 201-with-valid-payload per role at HTTP level; damage.verify supervisor+admin only — supervisor-own-branch 200 / admin 200 / salesperson + online roles + other-branch supervisor 403 at HTTP level, service-level mirrors for both verify and route) — 200/403 per role tested.
- [x] Full suite green on fresh PostgreSQL + Pint clean; numbers recorded: **1236/4,929 → 1278/5,249** (+42 tests, +320 assertions — `DamageReportTest` 27, `DamageReportConcurrencyTest` 4, `InventoryMovementValidationTest` +11, `ProjectionConsistencyTest` +1, `DamageDataModelTest` net 0 with one stub-contract test replaced by the real-flow test); no test weakened; ONE test deliberately replaced (the 5.1 stub-contract POST test — the stub it asserted is this session's deliverable to replace; documented below); committed AND pushed (`feat(damage): damage report core — immediate sale block, verification, main-branch routing`).

**Plan-vs-reality notes (rule 2, recorded in the session's commit):** (1) The 5.1 controller docblock promised "Session 5.2 replaces the stub body with DamageService::reportDamage()" — done as promised; the two 5.1 route tests asserting the stub contract were updated in the same commit (the all-roles test now proves policy passage via the 422-validation signal — unauthorized callers would 403 BEFORE validation — and the stub test became the real-flow 201 test; net test count unchanged on that file, +42 overall). (2) The verify findings notes have NO docs/03 §3.13 column — the plan's `?string $notes` parameter lands in the AUDIT trail (`damage.verify` reason + `new_values.verification_notes`), keeping the schema exactly per docs/03 and avoiding a speculative column; the evidence photo stays `evidence_path` (report-time, per docs/03). (3) `routeToMain` stamps ONLY `disposition = send_to_main` — `disposition_by`/`disposition_at` remain the ADMIN's decision columns (5.3); the routing actor is carried by `verified_by` (routing requires verification) + the `damage.route` audit row. (4) The two new verify/route endpoints were added as minimal gated JSON routes THIS session (the 5.1 philosophy: the policy matrix is proven end-to-end in the session that builds the action, per execution rule 8; the full UI is 5.8). (5) The clearance fixture in the docs/20 §5.2 consistency-test extension goes through the sanctioned movement path (`stock_adjustment`, the Phase 7 ungoverned type) instead of a bare garment update — a bare update manufactures ledger/reality drift that the three-way oracle correctly rejects; the simulation note documents why. (6) ADR-023 (damaged-garment routing — dedicated custody movements, not the transfer pipeline) landed in this commit per the docs/20 §4.2 binding.

---

## Session 5.3: Damaged Stock Core II — Inspection, Disposition Decisions & Supplier Returns (WF-12 steps 4-6)

**Goal:** Implement the Main-Branch inspection and the admin disposition machine: custody confirmation (`inspection_start`), the five disposition outcomes (repair / supplier return / clearance / keep damaged / dispose), supplier rejection handling, and every movement-type registration this session's workflows introduce — each with transition tests. Backend-only.

**Estimated time:** 3-4 hours

### Prerequisites
- Session 5.2 complete (reports can reach `verified` + `send_to_main`).

### Deliverables

**1. Movement-type governance (this session's registrations, rule 11):**
- `TYPE_INSPECTION_START` → `[STATUS_DAMAGED]` (custody confirmation at Main Branch: `damaged → under_inspection`, `to_branch = Main Branch`; the reporter branch's responsibility ends here).
- `TYPE_INSPECTION_COMPLETE` → `[STATUS_UNDER_INSPECTION]` (the REPAIR outcome only: `under_inspection → available`, back to sellable stock at Main Branch; every OTHER outcome has its own dedicated movement type below).
- `TYPE_RETURN_TO_SUPPLIER` → `[STATUS_DAMAGED, STATUS_UNDER_INSPECTION]` (→ `returned_to_supplier`; reference_type `damage_report`).
- `TYPE_CLEARANCE_MARK` → `[STATUS_UNDER_INSPECTION, STATUS_DAMAGED]` (→ `clearance`).
- `TYPE_DISPOSAL` → `[STATUS_DAMAGED, STATUS_UNDER_INSPECTION]` (→ `disposed`; terminal — the garment can never re-enter any workflow).
- Transition tests per type: each allowed from-status transitions with full three-way assert; every other status rejected with zero rows; `disposal` on a `disposed` garment double-rejected (terminality test).

**2. `DamageService` extensions:**
- `startInspection(DamageReport $report, User $inspector): DamageReport` — Main Branch records custody: `inspection_start` movement (`damaged → under_inspection`, `to_branch = Main`), report `verified → inspected`, `branch_id` context asserted (Main Branch only — the inspector IS the custody taker); audit `damage.inspect`.
- `decideDisposition(DamageReport $report, User $admin, string $disposition, ?string $notes): DamageReport` — WF-12 step 5, `damage.disposition`, ONE transaction per outcome (garment row locked, re-verified, movement recorded):
  - `repair` → `inspection_complete` movement → `available`; report `status = disposed` (lifecycle complete) with `disposition = repair`; the garment re-enters sellable stock at Main Branch.
  - `return_to_supplier` → `return_to_supplier` movement → `returned_to_supplier`; the supplier-return FACT recorded on the report (`disposition_notes` = supplier + reference, §3.7 decision 9); audit `damage.disposition`.
  - `clearance` → `clearance_mark` movement → `clearance`; **`is_clearance = true` written INSIDE `InventoryMovementService`** as a context-driven field of the clearance_mark movement (the guard-test allow-list constraint, §3.7 decision 8 of the ADR list — `GarmentWriterGuardTest` must stay green with NO allow-list change; the write is part of the sanctioned service, tested); the garment re-enters the sellable pool as clearance stock (`canBeSold()` true — POS sells clearance).
  - `keep_damaged` → NO movement (the garment stays `damaged`, moved to the damaged-stock holding location via the movement's `to_location_id` context when a location is designated — location assignment is part of the same audit story); report `status = disposed`.
  - `dispose` → `disposal` movement → `disposed` (terminal); report `status = disposed`.
  - Every outcome: `disposition_by/disposition_at` stamped, `disposition_notes` persisted, audit `damage.disposition` with the full decision payload; `DamageDispositionDecided` after commit.
- `recordSupplierRejection(DamageReport $report, User $admin, string $reason): DamageReport` — WF-12 step 6: only valid on `disposition = return_to_supplier` reports; sets `disposition = rejected_by_supplier` with the reason; **the garment (status `returned_to_supplier`) re-enters the blocked damaged-stock holding state via a `damage_report` movement** (`returned_to_supplier → damaged` — NOTE: this requires `damage_report`'s governance to include `STATUS_RETURNED_TO_SUPPLIER`; the widening is registered HERE with transition tests — the supplier-rejection loop is this session's workflow) and the damaged-stock location; audit `damage.rejection`; the report is re-dispositionable (a fresh admin decision on the same report — the loop closes; no new report row).
- Disposition idempotency: deciding twice rejected (state guard); a decided report cannot be re-decided except through the supplier-rejection path.

**3. Damaged-stock holding location:** verify the `damaged` stock-location type exists (Phase 1 seed); the disposition flow assigns it (`to_location_id`); no new location types.

**4. Tests (`tests/Feature/Damage/DispositionTest.php`):**
- Each disposition outcome end-to-end: custody (`inspection_start`) → decision → correct movement trail (ledger rows with from/to statuses + reference chain), garment/projection states, report status/disposition fields, audit actions with category `damaged_stock`, events after commit.
- Repair: garment sellable again at Main Branch (POS accepts it — the full block-to-repair round trip).
- Clearance: `is_clearance` true, POS sells it as clearance stock, guard test GREEN with no allow-list change.
- Supplier return: movement + report record; supplier rejection: re-disposition loop, garment blocked again in the holding area, second admin decision possible, first decision's audit retained (append-only history).
- Terminality: disposed garments cannot be reported, inspected, re-dispositioned, sold, or transferred — every path rejected with named messages.
- Permission matrix: `damage.disposition` admin-only (supervisor/online roles 403); `inspection_start` Main-Branch-only context.
- Zero side effects on every rejection; rolled-back disposition leaves no movement, no report change, no audit row.

### Acceptance criteria — Session 5.3
- [ ] All five disposition outcomes implemented and tested, each with its governed movement type and full transition coverage (`inspection_start`, `inspection_complete`, `return_to_supplier`, `clearance_mark`, `disposal` + the supplier-rejection widening of `damage_report`).
- [ ] `is_clearance` is written only inside `InventoryMovementService` — `GarmentWriterGuardTest` green with NO allow-list change (proof the convention survived the phase's most tempting bypass).
- [ ] Supplier rejection handling closes the loop on the SAME report (append-only, re-dispositionable, fully audited); terminality of `disposed` proven.
- [ ] Permission matrix enforced (disposition admin-only); zero-side-effect atomicity on all rejection paths.
- [ ] Full suite green on fresh PostgreSQL + Pint clean; numbers recorded; committed AND pushed (`feat(damage): inspection custody, admin disposition machine, supplier returns & rejection`).

---

## Session 5.4: Physical Returns Core — Eligibility, Duplicate Prevention, Approval Limits & Refund Recording (WF-10)

**Goal:** Implement `ReturnService` (WF-10 steps 1-5): original-sale lookup, eligibility enforcement (original branch + snapshot window + duplicate prevention), the approval state machine with the configurable limit, refund method recording, the minimal cash debit (`refund_disbursement` + `branch` account widening), the defective-path composition into 5.2's damage flow, exchange linkage, and the **`return_from_customer` registration**. Backend-only; UI is 5.5.

**Estimated time:** 4-5 hours

### Prerequisites
- Sessions 5.1 (data model, backstops) and 5.2 (damage flow for the defective path) complete.

### Deliverables

**1. Movement-type governance (this session's registration):**
- `TYPE_RETURN_FROM_CUSTOMER` → `[STATUS_SOLD]` → `available` (restock path; the only legal from-status — a garment being returned is with the customer, i.e. `sold`).
- Transition tests: sold → available (three-way assert); every non-sold from-status rejected with zero rows; the projection's `reservation_reference_*` cleared harmlessly (was already null — asserted, §3.7 decision 1 note).

**2. Cash boundary (§3.7 decision 3 — the Phase 6 hand-off):**
- Migration: widen `cash_accounts.account_type` CHECK to add `'branch'` (the CHECK grows with the first real need — the Phase 4 precedent verbatim); seed one `branch` account per active physical branch (`firstOrCreate`, idempotent — `BranchSeeder` pattern; the online-channel account already exists from Phase 4).
- `refund_disbursement` writer in `ReturnService`: debit the branch account under the account-row lock (locked AFTER document/garment rows — the `CourierSettlementService` global ordering), `balance_after` computed under the lock, ONE append-only ledger row per refund (reference_type `return`, reference_id → return), notes naming the return number. Digital-method refunds (bKash/Nagad/bank) ALSO debit the branch account (the money leaves the branch's custody regardless of rail) with the reference number recorded on the return row — the ledger records custody; rails are operational.
- Hand-off guard test: the return path writes ONLY `refund_disbursement` cash rows (query-level assertion — the 4.8 boundary-test pattern); salesperson-level cash is `@deferred(Phase 6)` (docblock + roadmap anchor).

**3. `ReturnService` (`app/Modules/Returns/Services/ReturnService.php`):**
- `findOriginalSale(string $lookup, Branch $branch): SaleInvoice` — WF-10 step 1: lookup by invoice number, customer phone (normalized, merged-duplicate-resolved), or garment barcode (→ invoice item → invoice); returns the completed invoice or a typed "not found/ambiguous" failure; purchase-cost data never leaves the admin boundary (the StockQueryService discipline).
- `initiatePhysicalReturn(SaleInvoice $invoice, array $garmentIds, string $reason, User $initiator): Return` — WF-10 steps 1-3: eligibility checks (ALL named specifically): invoice `canBeReturned()`; **original branch only** (`invoice->branch_id === initiating branch` — BRD §11.1); **within the snapshot window** (`completed_at + return_policy_snapshot.return_period_days` — the policy TRUTH at sale time, never current config); **duplicate prevention** (each garment's invoice item not already returned — service guard under lock + the DB backstops); garment actually on the invoice (item linkage verified). Creates the return `refund_status = pending` + items `refund_amount = final_price` each (immutable item prices — §3.7 decision 14); `total_refund_amount` recomputed server-side (client totals never trusted — the 4.8 rule); NO stock movement, NO refund yet (a pending return changes nothing — asserted); audit `return.initiate` (category `returns`); `ReturnInitiated` after commit.
- `approveReturn(Return $return, User $approver): Return` — WF-10 step 4: `refund_status pending → approved`; the limit check INSIDE the policy/service: `total_refund_amount <= limit` requires `return.approve.limited` (supervisor/admin); above requires `return.approve.unlimited` (admin) — a supervisor attempting an above-limit refund gets a NAMED escalation error ("requires Main Branch Admin approval"), never a silent 403; branch scope enforced; audit `return.approve` with actor + limit context; within-limit approve+complete may be combined by the caller (5.5's UI does) — the service keeps them separate.
- `rejectReturn(Return $return, User $approver, string $reason): Return` — `pending → rejected` (durable refusal record); audit `return.reject`.
- `completePhysicalReturn(Return $return, User $processor, string $refundMethod, ?string $reference): Return` — WF-10 step 5, the atomic core, ONE transaction: re-lock the return row + re-verify `approved`; lock garment rows ascending-id, re-verify each still `sold` (a garment somehow no longer sold — e.g. data drift — fails the WHOLE return, zero partial); per garment `record(TYPE_RETURN_FROM_CUSTOMER, reference_type: 'return')` (sold → available, restock); defective items (`disposition = damaged` per the initiator's marking): immediately compose `record(TYPE_DAMAGE_REPORT)` + `DamageReport` row auto-linked (`is_defective = true`, reason carried) — the WF-10 → WF-12 junction, two governed movements, §3.7 decision 2; refund debit per §3.7 decision 3; return `refund_status = completed`, `completed_at` stamped, refund method/reference recorded; audit `return.complete` with the full payload; `ReturnCompleted` after commit. Duplicate-completion rejected (state guard + the partial-unique backstops as race truth).
- `linkExchangeSale(Return $return, SaleInvoice $replacementInvoice): Return` — §3.7 decision 6: validates the replacement invoice is a completed POS sale at the same branch created AFTER the return, then sets `replacement_sale_invoice_id`; price difference is NOT stored (derivable from the two immutable documents); audit `return.exchange_link`; idempotent (re-link rejected).
- **A rejected or pending return never touches stock, cash, or the damage flow** — asserted.

**4. Approval limit surface:** `ReturnLimitService` (or equivalent, small): reads `returns.refund_approval_limit` from `system_settings` with `config('nondon.refund_approval_limit', 5000)` fallback; admin writes the key through the existing settings surface (a minimal admin settings section is acceptable here if the printer-settings pattern is reusable in <50 lines — otherwise CLI/seeder and the UI hook lands in 5.5); invalid/absent → config fallback (never a hard failure).

**5. Concurrency tests (`tests/Concurrency/ReturnConcurrencyTest.php`, on `ConcurrencyTestCase`):**
- **Double-return race:** two connections race the return of the same item → exactly one winner; the loser hits the partial-unique backstop (23505 → named ValidationException) with zero side effects (no second refund debit, no second restore movement — the money-integrity core of the phase). CLARIFIED DURING IMPLEMENTATION (Session 5.4, rule 2): the return items are created at INITIATION (the pending-document model, deliverable 3), so the backstop's 23505 race truth lives at the INITIATION race, while the double-COMPLETION race serializes on the return-row lock and its loser is rejected by the completed state guard — both races are proven in the same suite (no second debit, no second restore asserted in each), and completion additionally converts a raw 23505 to a named rejection as defence in depth.
- **Return vs return-of-different-items same invoice:** two items returned concurrently in two returns → both succeed (partial returns are legitimate), ledger + cash consistent.
- **Return completion vs POS sale of another garment:** normal contention — no interference, lock ordering holds (garments ascending, account last).
- **Refund debit vs another refund debit on the same branch account:** serializes on the account lock; both `balance_after` values exact; the fast-read mirror never drifts from its ledger.

**6. Service-level tests (`tests/Feature/Returns/PhysicalReturnTest.php`):**
- Happy path: initiate → approve → complete: garment back to `available` (three-way), refund debit correct (`balance_after` exact), return `completed`, audit chain (`return.initiate` → `return.approve` → `return.complete`, category `returns`), events after commit exactly once.
- Eligibility matrix: cross-branch return rejected (named); beyond the 7-day window rejected (snapshot-based — a faked current config does NOT change a past sale's window); duplicate rejected at service level AND at DB level (raw-SQL second insert → 23505); garment-not-on-invoice rejected; draft/voided invoice rejected (`canBeReturned()`).
- Partial returns: one of three items returned today, another next week — both succeed; totals per return exact.
- Defective path: return with defective marking → restore movement + damage movement + auto-linked damage report (`is_defective`), garment ends `damaged` (NOT restocked), block asserted; non-defective items in the SAME return restock normally (mixed dispositions in one return).
- Approval: within-limit supervisor approval passes; above-limit supervisor attempt → named escalation error; admin approves above-limit; reject path leaves a durable record; stock/cash untouched until completion.
- Refund methods: cash (no reference), bkash/nagad/bank (reference REQUIRED — `requires_reference` honored), card; invalid method rejected.
- Exchange: linkage validated (same branch, after the return, completed sale); unlinked return stands alone; re-link rejected.
- Zero stock impact of initiation; zero cash impact of approval; rolled-back completion leaves NOTHING (atomicity test).
- Fiscal-year: RET serials in current FY; closed FY blocks completion.

### Acceptance criteria — Session 5.4 (COMPLETE — see the Progress Tracker for the commit)
- [x] `return_from_customer` governed `[sold]` with full transition tests (the allowed from-status three-way — ledger/garment/projection with the return reference chain; EVERY other status rejected with zero rows; the projection's `reservation_reference_*` clearing asserted harmless per §3.7 decision 1 note); defective returns compose TWO governed movements (restore + damage report) — never a custom transition; the docs/20 §5.2 three-way consistency extension landed (the WF-10 lifecycle leaves browser/projection/ledger in agreement, `reconcile()` zero drift).
- [x] Eligibility is snapshot-truthful: original branch only (named, the cross-branch sale INVISIBLE to the lookup per BRD §11.1), the window from `return_policy_snapshot` (a faked current config proven unable to widen OR tighten a past sale's window — both directions tested), duplicate prevention at service level (named, the prior return cited) AND DB level (raw-SQL second insert → 23505) — both proven under concurrency (the initiation race: the loser consumes NO serial, zero documents; the completion race: the loser hits the return-row state guard with exactly ONE debit/restore standing).
- [x] Approval limits: within/above split enforced inside the service under the return-row lock; above-limit supervisors get the NAMED "requires Main Branch Admin approval" escalation (never a silent 403); admin approves above-limit; reject leaves a durable audited record + event; pending/rejected returns provably touch nothing (stock, cash, movements).
- [x] Refund cash: `branch` account widened (migration 000093, the CHECK-grows-with-first-need precedent) + seeded per active physical branch (migration + BranchSeeder both idempotent, the UNIQUE backstop proven); `refund_disbursement` debit under the account lock locked LAST (documents → garments ascending → account), `balance_after` exact under the lock, debits never refused for balance (ADR-025's documented minimal-cash posture), zero-amount refunds write NO row (the `amount <> 0` CHECK's semantics); hand-off guard test (the return path writes ONLY `refund_disbursement` rows, query-level); salesperson cash `@deferred(Phase 6)` documented in every touched docblock.
- [x] Mixed-disposition returns (restock + defective in one return) work atomically; partial returns across visits work (one of three today, another next week — totals exact per return, ledger + cash consistent).
- [x] Full suite green on fresh PostgreSQL + Pint clean; numbers recorded: **1364/5,841 → 1431/6,161** (+67 tests, +320 assertions — `PhysicalReturnTest` 62, `ReturnConcurrencyTest` 5, `ProjectionConsistencyTest` +1; the two updated 5.1 stub tests documented in the commit message per rule 7 — count unchanged, strength increased); committed AND pushed (`feat(returns): physical return core — WF-10 eligibility, approvals, refunds, defective composition`). ADR-024 + ADR-025 landed per the gate bindings; the POST /returns stub replaced with the real initiation (the 5.1 controller docblock's documented contract).

**Plan-vs-reality notes (rule 2, recorded in the session's commit):** (1) Deliverable 5's double-return race wording CLARIFIED — the return items are created at INITIATION (deliverable 3's pending-document model), so the 23505 backstop race truth lives at the initiation race while the double-completion race serializes on the return-row lock; both proven in the same suite with the no-second-debit/no-second-restore assertions each. (2) The defective composition composes INSIDE the completion transaction with the sanctioned pieces (DMG number via `DamageReportNumberService`, report row, the widened movement through `InventoryMovementService::record()`, the `damage.report` audit) rather than calling `DamageService::reportDamage()` — the nested-transaction event discipline (ADR-021): reportDamage dispatches `DamageReported` on ITS transaction's return, which inside the completion's outer transaction would fire before the OUTER commit; the composed report's equivalence with a floor report is proven by test (the 5.3 machinery verifies → routes → inspects → repairs it end-to-end). (3) `returns.refund_reference` added by migration 000093 — WF-10 step 5c's "record reference number" needs storage docs/03 §3.9 doesn't define (the documented forward-column precedent, twice-used in 5.1). (4) `linkExchangeSale` takes the linking actor as its third parameter (the plan's two-parameter shape had no authorization surface — the policy needs the actor); the crux-A "optional replacement payload" materializes as this post-completion linkage call (ADR-024 decision 2). (5) The `SalesReturn::items()` relation needed the explicit `return_id` FK (Laravel's name-based guess derives `return_item_id` from the class name — the docs/03 column is `return_id`).

---

## Session 5.5: Physical Returns — UI & Return Receipt Printing

**Goal:** Build the WF-10 user surfaces: the return-initiation widget (sale lookup by phone/invoice/barcode), item selection with defective marking, approval/rejection modals with limit-aware escalation, refund-method modal, return receipt printing (58/80mm/A4), the returns list/view, and the customer-history returns section. Exercises 5.4's services end-to-end.

**Estimated time:** 3-4 hours

### Prerequisites
- Session 5.4 complete.

### Deliverables

**1. Livewire components (`app/Modules/Returns/Http/Livewire/`):**
- `ReturnInitiate` — the lookup widget: phone / invoice number / barcode-scan input (the 3.3 barcode-lookup pattern); candidate sale display (masked to authorization scope — salesperson sees own+today, supervisor own-branch, admin all per ADR-018); item selection checkboxes with per-item defective toggle + reason; exchange flow (§3.7 decision 6): after completion, offer replacement-garment selection via `StockQueryService` and a normal POS checkout hand-off (link on return to the new sale's invoice); service errors flattened verbatim into the modal (the 4.4 error pattern).
- `ReturnList` — paginated (25/page), filters (status, branch, date — ADR-018 today-pinning for non-admins server-enforced), eager loads (no N+1 — the 4.4 list pattern), branch-scoped via `HasBranchScope`.
- `ReturnView` — full return detail: items with dispositions, approval trail, refund method/reference, cash ledger link, linked damage reports (defective items), linked exchange sale; per-state action buttons (approve/reject/complete) gated by policy.
- Nav entry (`/returns`) gated by permission; dashboard tile if the dashboard pattern supports it.

**2. Return receipt printing (WF-10 step 6):** `ReturnReceiptController` + views `resources/views/returns/receipts/{58mm,80mm,a4}.blade.php` — reusing the print layout, the receipt line-item partial pattern, and ADR-010 (no tax line); contents: return number, original invoice number, returned items with refund amounts, refund method + reference, approval stamp (approver + limit context), the return-policy footer (snapshot); print links (thermal + A4, new-tab) from the return view on completion.

**3. Customer history integration:** the reserved section in `resources/views/livewire/customers/view.blade.php` filled — completed returns for the customer (number, date, items, refund total), replacing the Phase 3 placeholder text (the last `@deferred(Phase 5)` UI anchor); purchase-cost discipline maintained (no cost data in any customer-facing or salesperson-visible surface).

**4. Admin approval-limit UI hook:** the `returns.refund_approval_limit` key editable in the existing settings surface (admin-only; audited via `system_setting.update`); invalid input rejected with a named message; fallback behavior documented on-screen.

**5. Tests (`tests/Feature/Returns/PhysicalReturnUiTest.php`):**
- Route/component authorization: all 5 roles × initiate/list/view/approve/complete (200/403 per §3.5); salesperson initiates (the grant-gap fix proven live); supervisor approves within limit; above-limit escalation error surfaces in the UI; online roles rejected from physical screens.
- Lookup flows: by phone (merged-duplicate resolved), by invoice, by barcode; not-found and ambiguous cases render named errors; cross-branch sale invisible to a scoped supervisor's lookup.
- Item selection: defective marking flows through to the auto-created damage report (visible in the return view); mixed dispositions complete atomically from the UI.
- Receipts: thermal 58/80mm + A4 render with correct fields; no tax line anywhere (ADR-010 sweep); print links only on completed returns.
- Customer history: returns appear with correct totals; no purchase-cost leakage (poisoned-value sweep — the 4.9 pattern).
- ADR-018: non-admin list pinned to today server-side (crafted filter updates ignored); single-return lookup any date.
- Audit completeness from UI-driven actions; rollback atomicity visible (failed completion leaves the UI state unchanged).

### Acceptance criteria — Session 5.5 (COMPLETE — see the Progress Tracker for the commit)
- [x] Full WF-10 flow operable end-to-end from the UI: lookup → select (defective marking) → initiate → approve (limit-aware) → complete → receipt prints (all three formats, ADR-010 clean). PhysicalReturnUiTest walks the E2E from the widget through the refund modal; the receipts render with the return number, original invoice, refund method/reference, approval stamp (approver + limit context) and the snapshot policy footer — the ADR-010 sweep asserts no tax line in any format.
- [x] Exchange linkage operable from the UI; the customer-history placeholder is REPLACED with real return history (anchor #9 closed). The return view links the replacement POS invoice (linkExchangeSale, same-branch/after-completion validations surfaced verbatim, re-link rejected by name) and the customer view shows completed returns (number, original invoice, date, branch, items, refund total) — pending/rejected returns excluded (not customer-facing history).
- [x] Permission matrix complete for every returns route (no untested route); ADR-018 enforced server-side. All 5 roles × list/initiate/show/receipt asserted; the salesperson initiation grant proven live; online roles 403 on the physical screens and find physical returns INVISIBLE on the single-document surfaces (HasBranchScope route-model binding 404, backed by the new ReturnPolicy::viewData scope); the list's non-admin today-pin ignores crafted Livewire updates while the admin queries any range and the single-return lookup is any date.
- [x] No purchase-cost/supplier leakage in any non-admin surface (poisoned sweep). The 777.77-poisoned purchase_cost never appears across the list, widget, view, receipts (all formats) and the customer view, for supervisor AND salesperson.
- [x] Full suite green on fresh PostgreSQL + Pint clean; numbers recorded; committed AND pushed (`feat(returns): physical returns UI + return receipts`). Suite **1431/6,161 → 1473/6,337** (+42 tests, +176 assertions — PhysicalReturnUiTest); Pint 360 files PASS; `route:list` verified.

**Plan-vs-reality notes (rule 2, recorded in the session's commit):** (1) The plan's lookup masking "salesperson sees own+today" predates the ADR-018 reading — a today pin on the single-record lookup would block every prior-day counter return for the exact role WF-10 names as the initiator. Implemented as **own-sales ANY-date** for the salesperson (ADR-018's transactional-search boundary, docs/10 §ADR-018 "salespersons and supervisors need to process returns for sales from prior days within the 7-day window"); the today-pinning language stays with the aggregate LIST (docs/05 §4.1 "own today-only activity"), where the crafted-update-ignored test pins it server-side. (2) The 5.1 GET /returns JSON placeholder contract is superseded by THIS session's own deliverable (the Livewire list at the same route name) — no test weakened: ReturnDataModelTest's 200/403 matrix passes unchanged against the Livewire page, and the POST /returns JSON surface (5.4's documented contract) is kept. (3) The single-document data scope (online roles must not open a physical return by URL; a supervisor must not open another branch's return) materializes as **invisibility** (404) via the SalesReturn HasBranchScope route-model binding, with ReturnPolicy::viewData added as the explicit scope for the view + receipt gates — the policy-token 403 remains the defense in depth beneath it. (4) The linked damage reports on the return view are located by the 5.4 composition's deterministic description ("Auto-created from return RET-…") — the report row IS the record (docs/20 §4.4 crux D discipline; no link table). (5) The dashboard-tile deliverable clause resolved as "the pattern does not support it": the dashboard is a status page without module-link tiles — the nav entry (viewAny-gated) is the discoverability surface, consistent with the Phase 3/4 conventions. (6) The approval-limit UI hook extends the EXISTING admin settings surface (PrinterSettings, the manage-printer-settings gate — admin-only, equivalent to system_settings.manage) rather than a new page, per deliverable 4's "existing settings surface" wording; the write goes through ReturnLimitService::setLimit (audited via system_setting.update; empty clears the override — the fallback behavior documented on-screen).

---

## Session 5.6: Online Returns Core — Two Refund Paths, Garment Routing Back, Payment-Status Exits (WF-11)

**Goal:** Implement `OnlineReturnService` (WF-11): online return receive, Path A (online cash refunds immediately, garment routes back), Path B (garment routes back first, original branch refunds, money returns to the online channel), the `OnlinePaymentService` refund transitions, the COD-refund-after-settlement rule, `refund_pending` resolution (the Phase 4 boundary), and partial-return payment-status semantics. Backend-only; UI is 5.7.

**Estimated time:** 4-5 hours

### Prerequisites
- Session 5.4 complete (return primitives, backstops, cash boundary); Phase 4's online state machines.

### Deliverables

**1. `OnlinePaymentService` refund transitions (the map stays the single authority — the service's own docblock mandate):**
- `recordRefund(OnlineOrder $order, User $actor, string $method, ?string $reference, ?string $amountReason): OnlineOrder` — implements `advance_received → refunded` and the partial variant `→ partially_refunded` (the pre-declared exits); ONLY from `advance_received` (advance orders) or `cod_settled` (COD orders, §3.7 decision 5) — every other from-state rejected with the named transition-map error (the map's refusal messages UPDATED to point at the now-implemented transitions, never deleted guards); duplicate-reference protection mirroring the advance pattern (partial-unique backstop on `(refund_method, refund_reference)` for online refunds — new columns `refund_method`, `refund_reference`, `refund_amount`, `refunded_at` added by this session's migration, created once, used here); audit `online.payment.refund`; NO new domain event (durable fact = audit row, the 4.7 pattern).
- The transition-map docblock updated in the SAME commit (the map is the authority — it must describe reality).

**2. `OnlineReturnService` (`app/Modules/Returns/Services/OnlineReturnService.php` — the WF-11 orchestrator, composing 5.4's primitives):**
- `receiveOnlineReturn(OnlineOrder $order, array $itemIds, string $reason, User $onlineStaff): Return` — WF-11 steps 1-5: order must be `delivered` or `refund_pending` (the Phase 4 cancel-after-dispatch output — anchor #1); items must be `delivered` (or `courier_dispatched` for the refund_pending case); duplicate prevention via the online-item backstops; creates the return (`return_type = online`, branch = online channel, `refund_status = pending`); NO garment movement yet (garments still `sold` until the return completes — the same pending-touches-nothing rule); audit `online_return.initiate` (category `returns`).
- `approveOnlineReturn(...)` — `online.refund.approve.limited` (online supervisor/admin) within limit, `return.approve.unlimited` (admin) above — the SAME limit surface as physical returns (BRD §11.3 "the same configurable limit").
- `completeOnlineReturnPathA(Return $return, User $processor, string $refundMethod, ?string $reference)` — Path A (§3.7 decision 4-5): ONE transaction: re-lock + re-verify; COD orders require `cod_settled` (else named rejection — money still with the courier); per item `record(TYPE_RETURN_FROM_CUSTOMER, reference_type: 'return')` (sold → available AT the online branch — the restore); refund debit from the ONLINE-CHANNEL account (it exists since Phase 4) under the account lock; `OnlinePaymentService::recordRefund(...)` (the payment-status exit THROUGH the authority); items → `refunded`; order → `returned` (derived when all items refunded, `partially_refunded` payment status when partial — §3.7 decision 13); then create the route-back transfer request online → original branch THROUGH `TransferService::createRequest` (per item — the ADR-006 per-item pattern; the garment is `available` at the online channel so the standard engine works unchanged, §3.7 decision 1); audit `online_return.complete_path_a`; the transfer flow then proceeds through the existing approve/dispatch/receive machinery (audited by transfers, mirrored to items by nothing — the return already recorded its facts; item status stays `refunded` while the garment travels).
- `completeOnlineReturnPathB(Return $return, User $processor)` — Path B: garment routing WITHOUT refund: per item restore movement (sold → available at online) + transfer request online → original branch; return stays `approved` with `refund_status` held (`refund_status = approved`, completion deferred until the original branch refunds — the two-phase state machine earning its keep); audit `online_return.route_back`.
- `processOriginalBranchRefund(Return $return, User $branchSupervisor, string $refundMethod, ?string $reference)` — Path B completion AT the original branch (the garment arrived via transfer receive): `return.approve.limited/unlimited` context; refund debit from the ORIGINAL BRANCH account (the branch's own cash boundary, §3.7 decision 3); **the money-back leg: credit the online-channel account + debit the branch account as the two-legged inter-account entry sharing the return reference** (§3.7 decision 4 — two `refund_disbursement`-type rows? NO: the refund leg is `refund_disbursement` (money to customer), the reimbursement leg is recorded as a `bank_deposit`-type pair or a single documented type — DECISION recorded in the ADR: the reimbursement uses `bank_deposit` semantics only if the money actually moved by bank; the DEFAULT is a two-row pair (`refund_disbursement` debit on branch + `advance_receipt`-style credit on online) — final type naming settled in this session's ADR with the hand-off guard test extended to assert the exact type set); online payment status → `refunded/partially_refunded` via the authority; return → `completed`; items → `refunded`; order → `returned`; audit `online_return.complete_path_b`.
- `resolveRefundPendingOrder(OnlineOrder $order, ...)` — the Phase 4 boundary (anchor #1): a `refund_pending` order (cancelled-after-dispatch, garments `sold`, money collected for advance orders) is resolved THROUGH the same return flow: receive-return (garments are at the online channel physically — or with the courier per the cancellation scenario; the return receive step records the physical fact), then Path A/B as normal; COD cancel-after-dispatch orders (status `cancelled`, garments `sold`) get the SAME garment-routing path with a zero-refund return (the money was never collected — the return exists for the garment routing + audit story, `total_refund_amount = 0`); NO new order statuses, NO direct status writes — everything through the documented services.
- Defective online returns: per-item defective marking composes the damage flow exactly like 5.4 (restore → damage_report → damage report row) at the ONLINE channel; the damaged garment then routes to Main Branch through 5.2/5.3's custody flow — WF-11 step 8 satisfied.

**3. Concurrency tests (`tests/Concurrency/OnlineReturnConcurrencyTest.php`, on `ConcurrencyTestCase`):**
- **Refund vs courier settlement race:** a COD order's refund completion racing the settlement confirm on the same order/account → the COD-settled precondition makes exactly one ordering legal; the loser gets a named rejection, zero partial money movement; account `balance_after` exact either way.
- **Double-completion race (Path A):** exactly one refund debit, one restore set, one transfer-request set (the partial-unique + state-guard + lock stack proven at online scale).
- **Path A vs Path B decision race:** two concurrent completions with different paths → exactly one wins; the other rejected cleanly (the path is decided under the return-row lock).
- **Restore vs phantom sale:** a garment restored by the return cannot be double-restored by a racing duplicate completion (garment-row lock re-verification).

**4. Service-level tests (`tests/Feature/Returns/OnlineReturnTest.php`):**
- Path A end-to-end: delivered advance order → receive → approve → complete: refund debited from online account (`balance_after` exact), payment status `refunded` VIA the authority (direct status writes asserted impossible — the service owns the map), items `refunded`, order `returned`, garments restored at online then transfer-requested back to the original branch (per-item transfers, ADR-006), full audit chain (`online_return.initiate` → `approve` → `complete_path_a`, category `returns`).
- Path B end-to-end: garment routed back (transfers approve/dispatch/receive through the STANDARD engine — garment `available` at the original branch), refund processed at the branch (branch debit + online credit pair), return completed, online payment status exits, the two-legged ledger asserted row-by-row.
- COD rules: refund before `cod_settled` rejected with the named rule; refund after settlement succeeds; cancel-after-dispatch COD order (`cancelled`, garments sold) routes garments back with a zero-refund return.
- `refund_pending` resolution: the Phase 4 advance cancel-after-dispatch order flows through receive → Path A → `refund_pending` cleared (order `returned`, payment `refunded`).
- Partial online returns: one of two items → `partially_refunded` payment status, order stays `delivered`-derived until fully returned (§3.7 decision 13's derivation asserted).
- Duplicate prevention: online-item backstop raw-SQL 23505; service guard names the prior return.
- Defective online return: damage composition at the online channel; routing to Main Branch via the custody flow.
- Permission matrix at service level (online_team initiates — the grant-gap fix; online_supervisor approves within limit; branch_supervisor processes Path B refunds; salesperson 403 everywhere).
- Fiscal-year boundary: RET serials; closed FY blocks completion.

### Acceptance criteria — Session 5.6
- [x] Both WF-11 paths implemented and tested end-to-end; garment routing reuses the UNCHANGED transfer engine (no WF-6/7 widening — ADR-020/ADR-006 alignment proven by the untouched `TransferConcurrencyTest` staying green; the route-back rides `TransferService::createRequest` system-initiated per item with `TransferRequested` re-fired after the outer commit — `OnlineReturnTest` Path A/B batteries).
- [x] Online payment refunds flow THROUGH `OnlinePaymentService` (the map updated in the same commit; direct status writes structurally impossible — the `online_orders_refund_evidence_check` proven by the raw-flip rejection test).
- [x] COD refunds gated on `cod_settled`; the refund-vs-settlement race proven exactly-one-legal-ordering on the two-connection harness (`OnlineReturnConcurrencyTest` — both orderings, `balance_after` exact either way).
- [x] `refund_pending` (the Phase 4 boundary) is resolvable through the return flow; zero-refund COD returns documented (`resolveRefundPendingOrder` + the cancelled-COD battery: no cash rows, no payment transition).
- [x] Path B inter-account money pair asserted row-by-row; hand-off guard extended to the exact sanctioned type set (`{refund_disbursement}` Path A / `{refund_disbursement, advance_receipt}` Path B — ADR-026 decision 3).
- [x] Full suite green on fresh PostgreSQL + Pint clean; numbers recorded; committed AND pushed (`feat(returns): online return core — WF-11 paths, refund transitions, COD gating`).

**Plan-vs-reality notes (rule 2, recorded in the session's commit):** (1) The plan's seeder correction list named ONLY `online_team` for the `return.initiate` grant, but the §3.5 grant table ("Initiate online return: YES / no / no / YES / YES") is authoritative — `online_supervisor` was missing from the seeder too and the grant landed for BOTH online roles (the channel scoping stays the policy's job, decision 12; the deferral-pin test replaced per rule 7). (2) The refund evidence CHECK requires the rail + timestamp but NOT the reference — CASH refunds legitimately carry none (the WF-10 step 5c "if digital" stance); the plan's "evidence triple" wording is realized as rail+timestamp with the reference mandatory at the service level for digital rails only (the 4.7 preset helper updated per rule 7 — a bare refunded flip is now structurally uncommittable, which is the CHECK working). (3) The route-back transfers cover RESTOCK items only: a defective item's garment is `damaged` the moment the damage report composes, so `TransferService::createRequest` would (correctly) refuse it — the damaged garment rides WF-12's custody flow to Main Branch (decision 8), and the plan's "per item" transfer creation reads through decision 8. (4) `recordRefund` derives BOTH the target status AND the amount server-side from the order's item facts (decision 13's derivation + the 4.8 rule — the plan's signature carried no amount parameter, which forced exactly this shape; `?string $amountReason` is realized as the audit-carried amount note). (5) The payment map gained the `partially_refunded → refunded | partially_refunded` edges — decision 13's across-visits partial returns cannot complete without them (the pre-declared map showed only the `advance_received` exits). (6) The Path B refund flips the items `refunded` BEFORE calling `recordRefund` — the authority derives its target from item facts (the evidence follows the items). (7) The full-suite regression exposed a PRE-EXISTING nondeterminism in `TransferService::receive` (the `missing_garment_ids` pin order followed the relation load order — undefined under PostgreSQL heap layouts); fixed with the documented item-id sort (the tests' "in item order" made deterministic) — a named in-session fix, no test weakened. (8) The route-back transfer-actor seeder surface (the docs/05 matrix grants the online supervisor transfer tokens the seeder has not carried) is `@deferred(5.7)` per ADR-026 decision 6 — the service-level tests drive the standard steps as admin, the UI session lands the grants with the screens that operate them. (9) The validation environment was rebuilt from scratch this session (the sandbox lost PHP/PostgreSQL): PHP 8.4.23 (static-php-cli), PostgreSQL 16.4 (theseus-rs binaries) over the preserved `~/pgdata`, Composer 2.11.3 — the fresh-migration baseline re-proven (1473/6,337) BEFORE implementation per rule 1.

---

## Session 5.7: Online Returns — UI

**Goal:** Build the WF-11 user surfaces: the online return receive/initiate flow, path determination, refund modals, the Path B original-branch refund screen, and the online order view's return surfacing. Exercises 5.6's services end-to-end.

**Estimated time:** 3-4 hours

### Prerequisites
- Session 5.6 complete.

### Deliverables

**1. Livewire components (`app/Modules/Returns/Http/Livewire/`):**
- `OnlineReturnInitiate` — order lookup (order number / customer phone / courier tracking ref — the settlement matching's lookup habits), item selection with defective marking + reason; the receive step records the physical fact BEFORE any refund decision (WF-11 step 1-2); service errors flattened verbatim.
- `OnlineReturnList` / `OnlineReturnView` — path badge (A/B), state (pending/approved/refund-held/completed), per-state actions (approve / complete Path A / route Path B / process original-branch refund), refund-held explanations surfaced in plain language ("waiting for courier settlement — money is with the courier").
- `OnlineOrderView` extension — the return story on the order: returned items, return link, refund status, garment-routing status (transfer link) — replacing the Phase 4 "final until the Phase 5 return path" placeholders (anchors #14; the cancel-after-dispatch modal's pointer text updated to the now-real flow).
- Nav entry for online roles (`/returns/online` or a scoped filter on the returns list — decision recorded).

**2. Path B original-branch screen:** the branch supervisor's Path B completion surface (the refund at the original branch after transfer receive) — branch-scoped, limit-aware, the two-legged ledger summary shown before confirmation.

**3. Tests (`tests/Feature/Returns/OnlineReturnUiTest.php`):**
- Route/component authorization: all 5 roles × initiate/receive/approve/complete-path-a/route-path-b/process-branch-refund/list/view (200/403 per §3.5 + §3.7 decision 12's policy scoping proven live — online_team CAN initiate, CANNOT approve).
- Path determination UX: insufficient-cash scenarios route to Path B (the decision helper's logic surfaced); COD-settled gating message rendered.
- Order-view integration: returned/refund states visible; the Phase 4 placeholder texts replaced; refund-held reason rendered.
- ADR-018: list pinning for non-admins; single-return lookup any date.
- Sensitive-data sweep: no purchase_cost/supplier data anywhere (poisoned sweep); customer PII scoped per role.
- Audit completeness from UI-driven actions; rollback atomicity visible in the UI state.

**Plan-vs-reality notes (rule 2, recorded in the session's commit):** (1) The 5.6 `@deferred(5.7)` transfer-actor grant landed — `online_supervisor` gains `transfer.approve`/`transfer.dispatch`/`transfer.receive` (the docs/05 §4.1 rows; `transfer.request.create` stays OFF — the route-back requests are system-created by `OnlineReturnService`, not a manual surface). Two pre-existing pins asserted the OLD reality and were updated to the stronger shape per rule 7 (no test weakened): Phase3IntegrationTest's nav matrix (the online supervisor now legitimately renders the Transfers link) and OnlineOrderTransferSyncTest's receive authorization (the online supervisor receives an online-bound transfer — and the 4.5 sync listener mirrors it, proving the sync cares about the transfer, not the actor); the shared `orpRouteAndReceive` fixture now drives the route-back as the online supervisor, so the 5.6 core tests exercise the grant live. (2) The full UI battery exposed a REAL service bug: `OnlineReturnService` re-locked `SalesReturn` UNDER the HasBranchScope global scope — the Path B branch actor (branch ≠ the return's processing branch) found the row INVISIBLE mid-transaction (`firstOrFail` throw). All four re-locks are now scope-free serialization points (the authority above them already pins the actor) — regression-tested (rule 6). (3) `ReturnPolicy::viewData` gained the Path B visibility extension (a physical branch sees online returns whose items route back to it); `OnlineReturnView` binds WITHOUT the branch global scope (the param is `{returnId}` — the Livewire public-property/mount-parameter collision avoided) and re-checks `viewData` with a 404 for unrelated branches — the no-existence-leak convention, service-level named rejections pinned at the service layer. (4) The nav decision (deliverable 1's "decision recorded"): a DEDICATED `/returns/online` list, NOT a filter on the physical list — the online list carries the path badge (derived from the durable audit record, one bounded query per page), the refund-held/routed row states, and the Path B source-branch scoping that HasBranchScope cannot express; the nav link renders for the WF-11 participants per docs/05 §4.1 (admin, the online roles, the branch supervisor); the salesperson has no nav entry while the route stays viewAny-gated (the data scope is the policy's). (5) ADR-018's discovery path for Path B: the aggregate list pins non-admins to today server-side (the 3.12.8/4.4/5.5 pattern), PLUS the return-NUMBER lookup on the same screen (single record, any date, data-scoped) — the aged routed return is discoverable by the number the route-back transfer's notes carry, without widening the window. (6) The advisory balance check (the deliverable's "insufficient-cash scenarios route to Path B") lives in the UI ONLY per ADR-025 — the service never refuses a Path A debit; the view renders the shortfall banner AND keeps the Path A button (proven), and once routed the garments are `reserved` by the route-back transfers so Path A is structurally dead — the view stops offering it (the restoration cannot repeat).

### Acceptance criteria — Session 5.7
- [x] Both WF-11 paths operable end-to-end from the UI, including the Path B original-branch completion screen.
- [x] The Phase 4 boundary placeholders are replaced with the real flow (anchors #1/#14 closed visually and functionally).
- [x] Permission matrix complete for every online-return route; ADR-018 enforced server-side.
- [x] Full suite green on fresh PostgreSQL + Pint clean; numbers recorded; committed AND pushed (`feat(returns): online returns UI — paths, refunds, order-view integration`).

---

## Session 5.8: Damaged Stock — UI (Report Flow, Inspection Board, Disposition Console)

**Goal:** Build the WF-12 user surfaces: the damage-report flow (with the returns-module defective hand-off visible), supervisor verification, the Main-Branch inspection board, the admin disposition console (including supplier rejection), and the damaged-stock browser. Exercises 5.2/5.3's services end-to-end.

**Estimated time:** 3-4 hours

### Prerequisites
- Sessions 5.3 (and 5.4/5.6 for the defective-return composition visibility) complete.

### Deliverables

**1. Livewire components (`app/Modules/DamagedStock/Http/Livewire/`):**
- `DamageReportCreate` — garment lookup (barcode/serial scan — the 1.9/3.3 pattern), description, optional evidence path; live state guard (already-damaged/sold/reserved garments rejected with named messages BEFORE submit); on garments damaged via returns, deep-links the originating return.
- `DamageReportList` / `DamageReportView` — status pipeline (pending → verified → inspected → disposed), branch/status filters (ADR-018 pinning), disposition trail, movement chain links.
- `InspectionBoard` (Main Branch) — garments in `under_inspection` custody + `send_to_main` reports awaiting confirmation; the `startInspection` action (custody confirmation); inspector attribution displayed.
- `DispositionConsole` (admin) — the five outcomes + supplier rejection, each with its confirmation modal, movement preview ("this will record: inspection complete → available"), notes field mandatory for rejection/keep/dispose; terminality warnings for disposal.
- `DamagedStockBrowser` — damaged/blocked garments by branch and holding location (the BRD §11.6 "separate damaged-stock area" made visible), read-only, purchase-cost hidden (admin sees cost via the `withPurchaseCost()` escape hatch ONLY if policy allows — mirror the garment view rules exactly).

**2. Nav entries** for the damage surfaces (report/inspect/console per role); dashboard tile if applicable.

**3. Tests (`tests/Feature/Damage/DamageUiTest.php`):**
- Route/component authorization: all 5 roles × report/verify/inspect/dispose/list/view/browser (200/403 per §3.5 — salesperson CAN report, CANNOT verify/dispose; online_team CAN report their channel's garments).
- Report flow from the UI including the return-originated damage report deep-link.
- Disposition console: each outcome's movement preview matches the actual movement recorded (preview-truth test); supplier rejection loop operable end-to-end; terminality warnings and enforced blocks.
- Inspection board: custody confirmation action; Main-Branch-only enforcement (a branch supervisor of ANOTHER branch cannot confirm).
- ADR-018: list/board pinning for non-admins.
- Sensitive-data sweep: purchase_cost absent for non-admins across ALL damage surfaces (poisoned sweep).
- Audit completeness from UI-driven actions.

### Acceptance criteria — Session 5.8
- [x] Full WF-12 flow operable from the UI: report → verify → route → custody confirm → disposition (all five outcomes + supplier rejection) — with the movement previews matching recorded reality (the DamageUiTest preview-truth block: the recorded movement type + to-status ALWAYS equals the modal's preview; repair blocked before custody with the forced stale call hitting the movement governance verbatim, zero rows).
- [x] Permission matrix complete for every damage route; ADR-018 enforced; no purchase-cost leakage (the 5-role matrix over index/create/show/board/console/browser — the console 403 for everyone but admin; the poisoned 777.77 sweep across EVERY surface for every non-admin; the admin browser the sole logged escape hatch).
- [x] Damaged-stock visibility (blocked-garment browser) operational for supervisors/admin (the damage pipeline — damaged / under_inspection / returned_to_supplier / disposed — by branch and holding location, read-only, branch-scoped).
- [x] Full suite green on fresh PostgreSQL + Pint clean; numbers recorded; committed AND pushed (`feat(damage): damaged stock UI — report, inspection board, disposition console`) — 1544/6,883 BEFORE → 1585/7,138 AFTER.

**Plan-vs-reality notes (rule 2, recorded in the session's commit):** (1) The `DamageReportView`/`{reportId}` binding follows the 5.7 recorded collision-avoidance: a manual `mount(int $reportId)` find + 404, NOT route model binding into a Livewire public property. (2) The data-scope shape the 5.1 policy deferred to "per-session in 5.8" landed as: the damage list/board show the user's REPORTING-branch documents (the online channel is a branch — its roles see their channel's reports), the show route 404s foreign branches (the no-existence-leak convention; the admin exempt), and the browser scopes by the garment's CURRENT branch (physical custody). No HasBranchScope was added to DamageReport — routing crosses branches BY DESIGN and the document ownership never moves. (3) The board is a viewAny-gated READ surface for every damage.* token holder (a routing branch watches its garments' custody journey — queue rows scoped to its own reports), while the custody ACTION is damage.disposition-only: the button hides, and a forced call is refused by the POLICY first (the named permission message), the service's Main-Branch-context rule behind it (pinned at the service layer in 5.3) — the layered defense asserted at the UI layer too. (4) The console's decision modal is ONE outcome-driven modal (wire:model.live), not five separate modals: the preview, the notes requirement and the terminality warning swap with the selected outcome — the deliverable's "each with its confirmation modal" satisfied as per-outcome confirmation states of the same modal; the preview-truth contract is what the tests pin, not the DOM shape. (5) The UI-level notes rule (mandatory for return_to_supplier/keep_damaged/dispose per the deliverable) is a UI check with the ValidationException error SHAPE (keyed arrays) so the blade flattens both sources uniformly; the service's return_to_supplier-notes rule stays the authoritative layer (pinned in 5.3) and is unreachable-but-guarded through this component (the UI check fires first — defense in depth, never a bypass). (6) The ADR-018 board pinning (the acceptance's "list/board pinning") landed on the board's OUTCOMES TRAIL (an aggregate history window — disposition_at, today for non-admins, crafted updates ignored); the custody QUEUES are state-based and dateless by nature (like the transfer receive screen) — pinning a date on a queue would hide physically-present garments; the admin may query the trail's arbitrary range. (7) The 5.2/5.3 POST endpoint surface stays (its permission matrix is pinned by the 5.2/5.3 route tests — an API surface, not dead code); only the GET index JSON placeholder was replaced by the list, and the placeholder's viewAny status-code test passed UNCHANGED (rule 7: no test weakened). (8) The dashboard tile was evaluated and skipped: the Identity dashboard is a role/branch summary with no per-module tile pattern — adding one would create a new layout convention in a UI session; the nav link + list-header surfaces carry the discoverability (recorded for 5.9's documentation closure).

---

## Session 5.9: Phase 5 Integration & Hardening

**Goal:** End-to-end integration proving the full Phase 5 vertical: WF-10 → WF-12 → WF-11 across branches and channels, the 5-role permission matrix for every Phase 5 route, the contention suite, audit completeness, sensitive-data safety, ADR-018 date rules, fiscal-year gates, performance targets, and documentation closure (roadmap status, tracker, ADR cross-refs, `@deferred` anchors for Phase 6-9). Mirrors `Phase4IntegrationTest`.

**Estimated time:** 3-4 hours

### Prerequisites
- Sessions 5.1–5.8 all complete.

### Deliverables

**1. `tests/Feature/Phase5IntegrationTest.php`** (`describe` blocks, Phase 3/4 seeding conventions):
1. **Physical return lifecycle E2E:** completed sale → lookup by each of the three methods → initiate (partial) → supervisor approve (within limit) → complete (cash refund, branch debit exact, garment restored three-way) → receipt fields asserted → customer history shows the return → second visit returns another item (cross-visit partial).
2. **Defective return E2E:** return with defective marking → restore + damage movements + auto-linked report → verify → route to main → custody confirm → EACH disposition outcome (parametrized) → post-state assertions (repair sellable at main; clearance sellable + `is_clearance`; supplier return + rejection loop; disposal terminal).
3. **Online Path A E2E:** delivered advance order → receive → approve → complete: online debit, payment exit via the authority, garment restored at online → per-item transfers → approve/dispatch/receive at the original branch (the STANDARD engine), full audit chain.
4. **Online Path B E2E:** garment routed first → branch refund → two-legged money pair row-by-row → return completed → order/payment statuses derived.
5. **COD gating E2E:** COD refund before settlement rejected; settlement lands; refund succeeds; `refund_pending` (Phase 4 cancel-after-dispatch) resolved through the flow; zero-refund COD garment routing.
6. **Cancellation/refund matrix:** every Phase 5 entry state (delivered, refund_pending, cancelled-COD) × every path — named rejections for illegal combinations.
7. **Contention suite consolidation:** `DamageReportConcurrencyTest` + `ReturnConcurrencyTest` + `OnlineReturnConcurrencyTest` all green (named, mechanically registered — the 4.9 registry pattern), plus ONE NEW cross-module case on the three-connection harness: **POS sale vs damage report vs physical return completion racing ONE garment** — exactly one winner per garment lifetime state, ledger/projection/cash consistent after.
8. **Permission matrix — all 5 roles × every Phase 5 route** (returns initiate/approve/complete/list/view; online return all actions; damage report/verify/inspect/dispose/browser): 200/403 asserted per role; branch/online scoping verified (a supervisor cannot see or process another branch's returns; online_team cannot reach physical screens).
9. **Audit completeness:** `return.initiate/approve/reject/complete`, `online_return.initiate/complete_path_a/route_back/complete_path_b`, `damage.report/verify/route/inspect/disposition/rejection`, `online.payment.refund`, plus every movement type the phase registered (`return_from_customer`, `damage_report`, `inspection_start`, `inspection_complete`, `return_to_supplier`, `clearance_mark`, `disposal`) — correct categories (`returns`, `damaged_stock`, `online`, `inventory`), actor attribution, rollback-leaves-no-audit (both a failed return completion and a rejected disposition).
10. **Sensitive data:** `purchase_cost`/supplier data absent across ALL Phase 5 screens for non-admin (returns list/view/receipts, online returns, damage surfaces, customer history); admin `withPurchaseCost()` escape hatch unaffected.
11. **ADR-018:** returns list, online return list, damage list/board date-pinning for non-admins (crafted windows ignored); single-document lookup any date.
12. **Fiscal-year boundary:** RET-/DMG- serials in current FY; closed FY blocks initiate/complete/report.
13. **Performance:** return initiation lookup < 200ms (indexed lookups — phone/invoice/barcode paths query-count bounded); return completion transaction < 500ms on seeded data; damage report < 200ms; list screens query-count bounded (no per-item N+1 — the 4.9 SELECT-flatness detector pattern); the new partial-unique indexes verified present in the schema assertion.
14. **Documentation closure:** docs/11 Phase 5 status updated; Progress Tracker finalized with commit hashes; ADR cross-refs verified (the four gate ADRs + §3.7 decisions cited from code docblocks); remaining `@deferred(Phase 6/7/9)` anchors recorded in docs/11 (salesperson cash, supplier money settlement, return_policies table trigger, reporting).

**2. `./vendor/bin/pint`** clean; full suite green on fresh PostgreSQL (final numbers in the commit message); `php artisan route:list` verified.

**3. Roadmap + tracker updates** (`docs/11` Phase 5 → implementation complete; this file's tracker; docs/16 §3 Phase 5 movement-type row marked delivered).

### Acceptance criteria — Session 5.9
- [ ] All `describe` blocks green — full lifecycles (physical, defective, Path A, Path B, COD gating, refund_pending resolution, every disposition outcome).
- [ ] 5-role permission matrix complete for every Phase 5 route (no untested route); scoping proven.
- [ ] Audit completeness incl. rollback atomicity; sensitive-data sweep clean across all screens.
- [ ] Cross-module contention case (sale vs damage vs return on one garment) green on the three-connection harness.
- [ ] Performance assertions recorded (query-count bounded, no N+1, indexed lookups).
- [ ] Docs closure: roadmap, tracker, ADR cross-refs, `@deferred` anchors all consistent.
- [ ] Full suite green on fresh PostgreSQL + Pint clean; final numbers in the commit message.
- [ ] Committed AND pushed (`test(phase-5): integration & hardening — full lifecycle, permissions, audit`).

---

## Appendix A — Reference Documents

| # | Document | Phase 5 relevance |
|---|---|---|
| 01 | Business Requirements | §11 (return eligibility, verification, approval, two-path online flow, refund methods, defective garments); §8.5 (completed-sale correction via returns only); §9.4 (returns without receipt); §14.2 (role authorities incl. refund approval limits, inspection responsibilities). |
| 02 | Architecture | Module conventions (Returns + DamagedStock as separate modules); queue driver (ADR-016) for events; webhooks explicitly future. |
| 03 | Database Design | `returns`/`return_items` §3.9; `damage_reports` §3.13; `system_settings` §3.10-area (approval-limit home); naming conventions §1.2. |
| 04 | Inventory Workflow | **WF-10 (physical return), WF-11 (online return two paths), WF-12 (defective handling)** — the phase's three workflows; §4 summary table rows (atomicity/audit/approval/concurrency expectations). |
| 05 | Security Design | §3.4 naming (`return.*`, the gap the `damage.*` tokens fill); §4.1 matrix (returns + damage rows); branch/channel scoping; sensitive-data always-hidden list. |
| 06 | Performance Strategy | §1.1 targets (lookups < 200ms, transactions < 500ms); §2.3/2.5 index + partial-index plan; §3.4 no caching of real-time stock or cash balances. |
| 07 | API Documentation | §9 returns endpoint shapes — referenced, not built (Livewire-first; sync API is Phase 8). |
| 08 | Testing Strategy | §4.2 return-processing test shapes; §8.4 acceptance criteria AC-24…AC-30 (original-branch, 7-day, duplicate, within/above limit, Path A, Path B) — each mapped to a named session test above. |
| 10 | Architecture Decisions | ADR-003 (garment identity), ADR-004 (append-only ledger + projection), **ADR-006** (transfer-based fulfillment — the Path A/B routing backbone), ADR-008 (no auto expiry — untouched), ADR-010 (no tax line — receipts), ADR-014 (single price — refund = final_price), ADR-017 (Spatie RBAC), ADR-018 (date restrictions), **ADR-020** (garment row locking — every Phase 5 transition), ADR-021 (post-commit events), docs/16 §R2/§3 (movement-type governance rule), docs/18 (the Phase 4 gate — the format template for docs/20). |
| 16 | Remediation Plan | §Session R2 (unknown-type rejection — the guard Phase 5 registrations extend), §3 deferred-work table (Phase 5 movement-type ownership row), §R5 item 5 pattern (extension points). |
| 17/18 | Phase 4 breakdown + safety review | The session-format template and the boundary contracts Phase 5 consumes (§3.8's anchor inventory). |

## Appendix B — Open Points Carried Into Implementation

1. **`Return` class naming vs the PHP reserved word:** the class may be `SalesReturn` (table stays `returns` — docs/03 is not negotiable); the decision is recorded in 5.1's commit and this document corrected in the same commit if the reserved word forces it.
2. **The reimbursement-leg ledger type for Path B (§3.7 decision 4):** the exact `cash_transactions` type naming for the online-channel credit is settled in 5.6's ADR (candidates documented there); the hand-off guard test pins the final set.
3. **Within-limit approve+complete as one supervisor action:** the UI combines them; the service keeps the states separate — if production evidence shows supervisors need single-action above-limit completion too, it is a policy change (admin CAN complete), not a code change.
4. **Zero-refund COD returns:** the garment-routing return with `total_refund_amount = 0` is a documented convenience for the cancel-after-dispatch COD case; if it proves confusing in operations, the alternative (pure garment-routing without a return row) requires reworking the audit story — decided with production evidence, not speculation.
5. **Evidence paths on damage reports:** `evidence_path` is free-text/file-reference only (no upload infrastructure in Phase 5 — storage, sizing, and PII handling are a Phase 10 hardening concern); the UI labels it as a reference field.
6. **`return_policies` table trigger (§3.7 decision 7):** build when management needs per-category or time-varying policies; the snapshot mechanism means building it later does NOT retroactively affect any historical eligibility.
7. **Projection migration hook (Phase 7):** Phase 5 adds new status-mix buckets (`damaged`, `under_inspection`, `returned_to_supplier`, `disposed`) to the R3 consistency battery; the browser/projection migration remains Phase 7's work with those buckets as additional safety-net assertions.

---

**End of Phase 5 Session Breakdown.** Implementation begins with **Session 5.0 (the gate)** once this plan is approved — and NOT before docs/20 is delivered. Each session is committed and pushed separately; the Progress Tracker at the top is updated with each commit hash; §2's execution rules apply to every session without exception.
