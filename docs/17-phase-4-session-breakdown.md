# Phase 4: Online Orders & Courier — Session Breakdown
## Nondon ERP Development Plan

**Project:** Nondon
**Version:** 1.0
**Date:** 29 November 2026
**Status:** Planning complete — ready for implementation (implementation starts ONLY after Session 4.0 passes the gate)
**Phase:** 4 of 10 (Online Operations)
**Estimated duration:** 3-4 weeks (10 sessions)
**Depends on:** Phase 1 (Foundation) — COMPLETE, Phase 2 (Purchasing & Barcode) — COMPLETE, Phase 3 (Sales & Transfers, incl. 3.12 hardening) — COMPLETE, Remediation R1–R3 (docs/16) — COMPLETE (4899c88, e8318af, f4489d8), R4 — landed (5dce4cf), R5 — **this phase's Session 4.0**

---

## Progress Tracker

| Session | Status | Commit |
|---|---|---|
| 4.0 Phase 4 Pre-Implementation Safety Review (GATE) | COMPLETE | 7f92d0e (docs/18) |
| 4.1 Online Orders Data Model & Order Creation Core | COMPLETE | ea8bb05 |
| 4.2 Order Confirmation & Multi-Branch Sourcing Core (Atomic, Contention-Tested) | COMPLETE | 3b0540c |
| 4.3 Cancellation Before Dispatch & Manual Reservation Release Core | COMPLETE | 74ff685 |
| 4.4 Online Orders UI — Create, Source, Confirm, Track, Cancel | COMPLETE | 03eac75 |
| 4.5 Transfer Tracking & Online-Channel Receiving Sync | COMPLETE | 45a58d5 |
| 4.6 Courier Dispatch, Delivery Confirmation & Cancel-After-Dispatch | COMPLETE | e873caf |
| 4.7 Online Payment Tracking — Advance / COD (Idempotent Recording) | COMPLETE | 882859a |
| 4.8 Courier COD Settlement Reconciliation & Minimal Cash Posting | COMPLETE | 982d5b1 |
| 4.9 Phase 4 Integration & Hardening | COMPLETE | ef1b9ae |

---

## 1. Purpose

This document splits Phase 4 (Online Orders & Courier) into 10 focused development sessions. Each session is a self-contained unit of work with clear deliverables, dependencies, and acceptance criteria.

**Principle: best solution, not quickest.** The same rule that governed Phases 1–3 governs Phase 4: we are building software that must stay correct for years under concurrent multi-branch use, not a demo that works once. The two risk-critical transactions of this phase — **order confirmation (which creates N transfer-backed reservations across N source branches in one atomic transaction)** and **courier dispatch (which marks garments sold via the one sanctioned mutation path)** — each get their own core-service session before any UI touches them, mirroring the Phase 2 (2.4 core → 2.5 UI) and Phase 3 (3.2/3.4 core → 3.3/3.4 UI, 3.6 core → 3.7/3.8 UI) pattern.

Sessions are sequential. Each builds on the previous one. Do not start a session until the previous session is complete, tested, committed, AND pushed to GitHub (see §2 — these execution rules are non-negotiable).

**Scope boundary (what is NOT in Phase 4):**
- **Returns and refunds of delivered orders** are **Phase 5** (WF-10 online paths, WF-11/12). Phase 4 records `refund_pending` payment status and `returned` order status where the cancellation-after-dispatch flow needs them, but builds no return/garment-routing workflow.
- **Full cash management** (handovers, daily closing, expenses, supplier payments, cash discrepancy resolution) is **Phase 6**. Phase 4 creates ONLY the minimal `cash_accounts` / `cash_transactions` footprint required by WF-16 (courier settlement posts to the online-channel account) — a documented cross-module hand-off, exactly like Phase 3 owning `payment_methods` for Phase 6.
- **Payment-gateway webhooks / automated callbacks** are **future** (docs/02 §architecture explicitly lists "Courier/payment gateway webhooks (future)"). Phase 4 payments are **manually recorded** by online staff (bKash/Nagad/bank references entered by staff). The idempotency requirement is satisfied by double-submit-safe manual recording (§3.6 decision 4) plus a documented extension point; a real callback controller is NOT built now.
- **Courier APIs / courier master data** are excluded by **ADR-011** — courier name and tracking number are free-text.
- **API endpoints** (`/api/v1/...`) are not built (Livewire-first, matching Phases 1–3; the sync API belongs to Phase 8).
- **Online storefront / customer-facing website** is out of scope — orders are entered by online staff from external channels (website/Facebook/phone), per WF-8 step 1a.

---

## 2. Session Execution Rules — MANDATORY FOR EVERY SESSION (non-negotiable)

These rules exist so that no session is ever "finished" in a way that trades long-term correctness for speed. Every session, without exception, is executed according to this checklist. If a rule cannot be satisfied, the session is NOT complete.

**Before writing any code:**
1. **Verify the previous work is actually done.** The previous session's row in the Progress Tracker (top of this file) says COMPLETE with a real commit hash, that commit is **pushed to GitHub**, and `git status` is clean. Then run the full Pest suite fresh — it must be green **before** you start, so any failure you see later is yours, not inherited.
2. **Read this session's plan and its acceptance criteria completely** before implementing. Re-read the referenced ADRs and workflow sections (WF-8/WF-9/WF-16, ADR-006/008/011/020). If the plan conflicts with reality discovered in the code, fix the plan first (update this document in the same commit) — never silently improvise.
3. **Work on a clean, freshly migrated PostgreSQL test database** for every full-suite run (`php artisan migrate:fresh --env=testing --force`, PostgreSQL 16 — never SQLite, never in-memory). "Tests pass" always means *these* tests, run fresh, on PostgreSQL.

**While implementing:**
4. **Every acceptance criterion gets at least one named test** before the session can be marked complete. Write the tests into the test file named in the session plan, following the existing Pest conventions (`describe`/`it`, `beforeEach` seeders, `tests/Feature`, `tests/Concurrency`, `tests/Unit/Architecture`).
5. **Concurrency-critical writes follow ADR-020**: `SELECT … FOR UPDATE` on garment rows inside the caller's transaction, garments locked in ascending `id` order, re-validation AFTER the lock, mutation ONLY via `InventoryMovementService::record()`. Any new writer outside the allow-list must fail `GarmentWriterGuardTest` — if that test fails, the design is wrong, not the test.
6. **New failure found mid-session → regression test first**, then the fix. A bug fixed without a test proving the bug is a bug that will return.
7. **No test may be weakened, skipped, deleted, or loosened** to make the suite green. If a test is genuinely obsolete (e.g., it tests removed dead code), the commit message must document exactly what was removed and why, with the before/after test and assertion counts (see rule 12).
8. **Authorization is enforced and proven**: every new route/Livewire component is gated by a Policy + the existing permission tokens (`online.order.*`, `online.reservation.release`, `courier.settlement.reconcile` — already declared in `RolePermissionSeeder` since Phase 1), and the permission matrix (all 5 roles, 200 vs 403) is covered by tests in the same session that builds the route. `purchase_cost` and supplier data must never appear in any Phase 4 response for non-admin — verified by test.
9. **Every state-changing action is audited** (`AuditableEvent`/`AuditService`, inside the transaction — audit is atomic with the business write; rolled-back transactions leave no audit rows). Domain events fire only on success, only after commit (Phase 3 discipline, docs/14 §3.12.6).
10. **No scope creep, no silent deferral.** Anything discovered that belongs to Phase 5–9 gets an explicit `@deferred(Phase N)` note plus a roadmap anchor in `docs/11-development-roadmap.md` in the same commit — never a silent omission and never a "quick fix" implementation of another phase's scope.

**Before the session can be marked complete:**
11. **Full regression gate:** the complete Pest suite (all ~961+ tests) green on the freshly migrated PostgreSQL database, `./vendor/bin/pint` clean, `php artisan route:list` verified if routes changed.
12. **Record the numbers in the commit message**: tests and assertions before → after (e.g., `961/2,864 → 975/2,918`). If the test COUNT drops, the message must explain precisely which tests were removed and why (the R1 precedent: `-6 legacy-method tests, +4 guard tests` — dead-code tests removed, coverage provably not lost). Coverage may only move in the direction of *stronger*.
13. **Commit with a conventional message** (`feat(online): …` / `test(phase-4): …` / `docs(phase-4): …`) and **PUSH TO GITHUB in the same session**. Unpushed sessions must never accumulate; the repository on GitHub must always reflect the true state of the work.
14. **Update the Progress Tracker** (top of this file) with the commit hash, and update `docs/11-development-roadmap.md` Phase 4 status when the phase or a major milestone completes. Update/create an ADR in `docs/10` for any architectural decision made during the session (decision without ADR is a lost decision).
15. **Gate to the next session:** only when rules 1–14 all hold does the next session start. If blocked or uncertain, STOP and document the blocker in this file's session section — a blocked session honestly recorded is professional; a session faked to completion is not.

---

## 3. Session Overview

| Session | Module | Focus | Estimated time | Depends on |
|---|---|---|---|---|
| 4.0 | (gate) | Pre-Implementation Safety Review — docs/16 §R5 checklist, five items evidenced in docs/18 | 2-3 hours | Phases 1-3 + R1-R3 |
| 4.1 | Online | `online_orders` / `online_order_items` migrations, `OnlineOrderNumberService`, `OnlineOrderService::createOrder`, `OnlineOrderPolicy`, events | 3-4 hours | 4.0 |
| 4.2 | Online | Atomic confirmation + multi-branch sourcing (N transfer requests, reservation-backed), contention tests | 4-5 hours | 4.1 |
| 4.3 | Online | Cancellation before dispatch (all pre-dispatch states), manual reservation release with ownership checks | 3-4 hours | 4.2 |
| 4.4 | Online | Order-management UI: list, create (stock-aware item builder), confirm with source-branch editor, cancel, track | 4-5 hours | 4.1–4.3 |
| 4.5 | Online | Receiving sync: `TransferReceived` → item `received_at_online`, composite order status, ready-for-dispatch gate | 2-3 hours | 4.2, 3.8 |
| 4.6 | Online | Courier dispatch (WF-9 — garments sold via sanctioned path), delivery confirmation, cancel-after-dispatch, dispatch slip | 3-4 hours | 4.4, 4.5 |
| 4.7 | Online | Payment tracking: advance (full-only) / COD, idempotent manual recording, payment-status independence | 2-3 hours | 4.1 |
| 4.8 | Courier | Courier COD settlement (WF-16): line matching, discrepancy flags, minimal cash posting (Phase 6 hand-off) | 3-4 hours | 4.6, 4.7 |
| 4.9 | Integration | `Phase4IntegrationTest` — full lifecycle, 5-role permission matrix, contention suite, audit, sensitive data, performance | 3-4 hours | 4.1–4.8 |

**Total:** 10 sessions, approximately 29-38 hours of focused development (3-4 weeks per the roadmap).

### 3.1 Dependency graph

```
Phase 3 (COMPLETE — POS, transfers, reservations, customers, receiving)
    │  (SaleService/TransferService under ADR-020 locking; TransferService::
    │   createRequest/cancel as the reservation engine; customers; audit;
    │   CrossBranchStockBrowser + StockQueryService; ConcurrencyTestCase;
    │   R1 guard test; R2 unknown-type rejection; R3 three-way consistency)
    ▼
4.0 PRE-IMPLEMENTATION SAFETY REVIEW (GATE — docs/18)  ← no feature code before this passes
    │
    ▼
4.1 Online Orders Data Model & Order Creation Core ─────────────────┐
    │                                                                │
    ▼                                                                │
4.2 Confirmation & Multi-Branch Sourcing Core (atomic)               │
    │   (creates transfer_requests via TransferService —             │
    │    reservations are transfer-backed, ADR-006)                  │
    ▼                                                                │
4.3 Cancellation Before Dispatch & Manual Release Core               │
    │   (ownership-checked release; ADR-008 respected)               │
    ▼                                                                ▼
4.4 Online Orders UI  ◄──────────────────────────────── 4.7 Payment Tracking (advance/COD)
    │                                                    │
    ▼                                                    │
4.5 Transfer Tracking & Receiving Sync                   │
    │   (online channel = transient stock location)      │
    ▼                                                    │
4.6 Courier Dispatch & Delivery (WF-9)                   │
    │   (cancel-after-dispatch boundary to Phase 5)      │
    ▼                                                    ▼
4.8 Courier COD Settlement (WF-16)  ◄────────────────────┘
    │   (minimal cash posting — Phase 6 hand-off)
    ▼
4.9 Phase 4 Integration & Hardening
```

### 3.2 Why the phase is split this way

- **Why a gate session (4.0) comes first:** docs/16 §R5 makes the Pre-Implementation Safety Review a mandatory owner requirement. The five documented limitations of Phase 3 must be re-verified against the NEW architecture before any Phase 4 code exists — reservations, payment recording, and dispatch all touch the locking convention (ADR-020). Cost: 2-3 hours. Cost of skipping it: a silently compounded limitation discovered in production.
- **Why confirmation is its own session (4.2):** WF-8 step 3 is the riskiest transaction in Phase 4 — for an N-item order it creates up to N transfer requests and reserves up to N garments across up to N source branches, atomically, while POS sales and other transfers concurrently race for the same garments. This is exactly the class of transaction that Session 3.12 proved must be built core-first and contention-tested before any UI depends on it.
- **Why cancellation is separate from confirmation (4.3):** cancellation is the *release* half of the reservation story and has its own failure modes (partial cancellation after some transfers approved/dispatched, ownership checks on release, ADR-008's manual-only rule). Mixing it into 4.2 would hide a second risk-critical state machine inside an already-large session.
- **Why payments (4.7) and settlement (4.8) are separate:** payment recording is order-lifecycle-adjacent but has an independent state machine (`payment_status` must evolve independently of `status` — an explicit roadmap requirement), and WF-16 settlement is its own workflow with its own discrepancy semantics. Merging them would couple two audit/authorization surfaces that Phase 6 will build on separately.
- **Why UI (4.4) comes before dispatch (4.6):** the dispatch session needs a functioning order view to dispatch FROM, and 4.4's confirm/cancel UI exercises 4.2/4.3's services end-to-end early, exposing integration friction while the change surface is still small.

### 3.3 What Phases 1–3 (and remediation) already provide — do NOT rebuild

| Component | Location | Relevance to Phase 4 |
|---|---|---|
| `TransferService` | `app/Modules/Transfers/Services/TransferService.php` | **The reservation engine.** `createRequest()` (reserve), `approve/reject/cancel` (release), `dispatch`, `receive`, `markMissing` — all under the ADR-020 lock hierarchy with post-lock re-validation (3.12.1). Phase 4 MUST create its transfer requests THROUGH this service, not beside it. |
| `TransferNumberService` | `app/Modules/Transfers/Services/TransferNumberService.php` | Advisory-lock number generation pattern (`pg_advisory_xact_lock(9000002 + fy.id)`). `OnlineOrderNumberService` (4.1) copies this pattern with **LOCK_OFFSET 9000003**. |
| `SaleService` | `app/Modules/Sales/Services/SaleService.php` | Reference implementation of deterministic two-pass garment locking (lock all in ascending id, then write). |
| `InventoryMovementService` | `app/Modules/Inventory/Services/InventoryMovementService.php` | The ONE sanctioned garment-state mutation path (ADR-020) with R2's unknown-type rejection. Courier dispatch (4.6) marks garments `sold` through `record('sale', reference: online_order)` — **no new movement type is needed in Phase 4** (§3.6 decision 3). |
| `GarmentWriterGuardTest` | `tests/Unit/Architecture/GarmentWriterGuardTest.php` | Mechanical proof that no writer bypasses the locking convention. Must stay green through every Phase 4 session (rule 5). |
| `ConcurrencyTestCase` | `tests/ConcurrencyTestCase.php` (see `tests/Concurrency/TransferConcurrencyTest.php`) | Two-connection real row-lock contention harness (bounded `lock_timeout`, table truncation between tests). Session 4.2 adds `OnlineOrderConcurrencyTest.php` on this harness. (Path correction: earlier revisions said `tests/Concerns/` — the file has always lived at `tests/ConcurrencyTestCase.php`; verified 4.1.) |
| `Customer` module | `app/Modules/Customers/` | Customer lookup/creation by phone (mandatory in online orders, WF-8 1d) — reuse `CustomerService::findOrCreateByPhone`; merged duplicates already excluded. |
| `StockQueryService` / `CrossBranchStockBrowser` | `app/Modules/Inventory/` | Source-branch recommendation and the staff override picker consume these read-only services (purchase-cost-safe since 3.12.7). |
| `Branch` model | `app/Modules/Organization/Models/Branch.php` | `type = 'online'`, `isOnlineChannel()` — the online channel branch already exists in `BranchSeeder`. |
| Permissions | `database/seeders/RolePermissionSeeder.php` | Already declared since Phase 1 — `online.order.create/confirm/cancel/dispatch`, `online.refund.approve.limited`, `online.reservation.release` (online supervisor + admin), `courier.settlement.reconcile` (online supervisor + admin). Phase 4 only enforces them via Policies. |
| `AuditService` | `app/Modules/Audit/Services/AuditService.php` | Category inference — extend `inferCategory()` for `online.` and `courier.` prefixes in 4.1 (verify mapping; failures never block business ops). |
| Print infrastructure | `resources/views/layouts/print.blade.php`, Phase 2/3 `@page` pattern | Courier dispatch slip (4.6) reuses the browser-print transport; ADR-010 no-tax-line rules apply to the slip's amounts as to receipts. |
| Projection consistency test | `tests/Feature/Inventory/ProjectionConsistencyTest.php` | R3's three-way consistency battery — extended in 4.6/4.9 with an online-dispatch case (guard rails must cover the new sale path). |
| `ProjectionBoard`/`ReservationBoard` | `app/Modules/Inventory/Http/Livewire/Stock/ReservationBoard.php` | Reservation board is forward-compatible with `reservation_reference_type = 'online_order'`… **correction:** Phase 4 reservations are transfer-backed (`transfer_request` reference), because online fulfillment is transfer-based (ADR-006). The board needs no change; 4.4's UI surfaces order↔transfer linkage instead. |

**Phase 4 gaps to fill (nothing here exists yet):**
- No `app/Modules/Online/` module (models, `OnlineOrderService`, `OnlinePaymentService`, policies, events, Livewire components).
- No `app/Modules/Courier/` module (`CourierSettlementService`, policy).
- No `online_orders` / `online_order_items` / `courier_settlements` / `courier_settlement_lines` tables; no minimal `cash_accounts` / `cash_transactions` footprint (docs/03 §3.11/§3.13).
- No online-order/courier nav links, Blade views, or routes (`AuditService::inferCategory()` DOES already map `online.`/`courier.` — verified at 4.1; the earlier "not yet mapped" note was stale. `OnlineOrderNumberService` uses the free `9000003` offset as planned).

### 3.4 Naming conventions (must follow doc 03 exactly)

- `online_orders` / `online_order_items` (not `orders` / `order_items`).
- `courier_settlements` / `courier_settlement_lines`.
- Order numbers `ORD-YY-NNNNN` (fiscal-year serial, `document_sequences` + advisory lock offset 9000003); settlement numbers `CS-YY-NNNNN` (offset 9000004 — recorded in ADR form in 4.8's commit if extended).
- Order status enum exactly: `pending_confirmation`, `confirmed`, `transfers_pending`, `transfers_dispatched`, `transfers_received`, `courier_dispatched`, `delivered`, `returned`, `cancelled`, `refund_pending`.
- Payment status enum exactly: `unpaid`, `advance_received`, `cod_pending`, `cod_settled`, `refunded`, `partially_refunded`; payment method enum exactly: `advance`, `cod`.
- Item status enum exactly: `pending`, `transfer_requested`, `transfer_dispatched`, `received_at_online`, `courier_dispatched`, `delivered`, `returned`, `refunded`.
- Settlement line match statuses exactly: `matched`, `unmatched`, `short`, `excess`, `duplicate`.
- **Reservations stay transfer-backed** (ADR-006): `garment_current_stock.reservation_reference_type` remains `transfer_request` in Phase 4 — the order-level linkage is `online_order_items.transfer_request_id`. There is NO `reservation_reference_type = 'online_order'` row in this phase.

### 3.5 Permission matrix expectation (from RolePermissionSeeder, enforced via Policies)

| Action | online_team | online_supervisor | main_branch_admin | branch_supervisor | salesperson |
|---|---|---|---|---|---|
| Create order (`online.order.create`) | YES | YES | YES | no | no |
| Confirm order (`online.order.confirm`) | YES | YES | YES | no | no |
| Cancel order (`online.order.cancel`) | YES (own, pre-confirm) | YES | YES | no | no |
| Dispatch to courier (`online.order.dispatch`) | YES | YES | YES | no | no |
| Release reservation (`online.reservation.release`) | no | YES | YES | no | no |
| Record advance payment | YES | YES | YES | no | no |
| Courier settlement (`courier.settlement.reconcile`) | no | YES | YES | no | no |
| View orders / stock browser | YES (online-scoped) | YES (online-scoped) | YES (all) | read stock only | read stock only |

Branch scope: online team/supervisor operate on the online channel branch; admin all. The exact matrix is asserted per-route in 4.4/4.6/4.7/4.8 and consolidated in 4.9 (mirrors Phase 3's 3.11 pattern).

### 3.6 Key design decisions resolved in this plan (Appendix-B style)

1. **Confirmation reserves via transfer requests, not directly (ADR-006 reaffirmed).** `OnlineOrderService::confirm()` calls `TransferService::createRequest()` per item inside ONE outer transaction. Reservations are therefore always `transfer_request`-referenced, ReservationBoard/consistency tests stay valid, and release always flows through ownership-checked paths. The outer transaction wraps the per-item calls; TransferService's own transactions become savepoints — verified in 4.2 tests (partial failure → NOTHING persisted, no orphan reservations).
2. **ADR-008 (no automatic reservation expiry) vs. the sweeper question — resolved:** Phase 4 keeps **manual release only** (ADR-008 stands). The orphan-reservation risk docs/16 §R5 flagged is addressed by (a) reservation counts on the ReservationBoard (exists), (b) a **reservation-age column surfaced in the online order view and reservation board** (read-only display: "reserved for X hours"), and (c) the explicit decision that a scheduled sweeper is REJECTED unless production evidence later shows forgotten reservations (decision recorded in docs/18 at the gate). No TTL is implemented.
3. **No new movement types in Phase 4.** Confirm → `reservation` (via TransferService); cancel → `reservation_release`; courier dispatch → `sale` with `reference_type = 'online_order'`; receiving → `transfer_receive`. All are existing, state-machine-mapped types. docs/16 §R5 item 4 is therefore satisfied by *proving no new type is introduced* + the R2 unknown-type guard staying green. If a session discovers it needs a type, it must register it in `InventoryMovement::TYPES` + `ALLOWED_FROM_STATUSES` with tests **in that session** and update this line.
4. **Payment "callback idempotency" in a manual-recording world.** Phase 4 has no gateway webhooks (docs/02: future). The idempotency equivalent: `OnlinePaymentService::recordAdvance()` guards on the order row (`lockForUpdate`) + the `payment_status` state machine — a second recording attempt for an order already `advance_received` is rejected with zero side effects, and a DB CHECK/unique guard backs the state. Every payment event is audit-logged. The **extension point** for future webhooks (idempotency key on a gateway reference, replay-safe) is documented in docs/18 and in 4.7's code docblock — the roadmap exit criterion "payment callback replay test green" is delivered as the *double-submit replay test* (identical recording fired twice → exactly one payment state change, one stock/ledger-neutral operation).
5. **Cash-account boundary (Phase 6 hand-off).** WF-16 requires crediting the online-channel cash account. Phase 4 creates the minimal `cash_accounts` + `cash_transactions` tables per docs/03 §3.13 (seeds the online-channel account), posts ONLY `courier_settlement` transactions, and documents the hand-off (Phase 6 owns handovers, closing, expenses, and may extend the schema — same pattern as Phase 3's `payment_methods` ownership note, docs/14 Appendix B-5).
6. **Cancel-after-dispatch boundary (Phase 5 hand-off).** Cancelling a `courier_dispatched` (not yet delivered) order: garments are already `sold` via movement `sale` — Phase 4 records order `cancelled`/`refund_pending` + audit + keeps garment state untouched, flagged `@deferred(Phase 5)` for the WF-10 online return path to route garments back. Cancelling BEFORE dispatch releases reservations normally (4.3). Cancelling a `delivered` order is NOT an operation (returns workflow, Phase 5).
7. **`online_order_items.source_branch_id NOT NULL`** (docs/03): source branch is set at CREATION time with the system-recommended branch (from `StockQueryService` availability, first branch with stock, deterministic order), staff may override pre-confirmation; confirmation re-validates availability per item regardless of the stored recommendation (the recommendation is a UI aid, never trusted at write time).
8. **One item = one garment unit.** docs/03 defines no quantity column on `online_order_items`; WF-8 1c says "one per garment". Two units of the same product/size = two item rows. Confirmed in 4.1 tests.
9. **Missing/discrepancy at online receiving** (WF-7 shortage on an online-bound transfer): the item stays `transfer_dispatched`, the order cannot reach `transfers_received`, the discrepancy surfaces in the order view; resolution options in Phase 4 are the existing ones — cancel the order (4.3) or the supervisor requests a replacement transfer manually (no auto re-sourcing — decision recorded, avoids silent scope growth into automatic re-sourcing logic).
10. **COD revenue recognition boundary:** the sale (garment + `sale` movement + order total) is recognized at dispatch (WF-9); settlement (WF-16) recognizes **CASH** (courier → online account), not revenue accrual. Financial reporting consumes both in Phase 9. Documented to prevent a Phase 4 session from "fixing" double-counting that isn't there.

---

## Session 4.0: Phase 4 Pre-Implementation Safety Review (GATE)

**Goal:** Execute the docs/16 §Session R5 checklist against the current codebase and deliver `docs/18-phase-4-pre-implementation-safety-review.md` with all five items CHECKED and EVIDENCED (code reference + test name for each). **No Phase 4 feature code is written in this session.** This is the owner-mandated gate: the five Phase 3 documented limitations must be re-proven safe for the new architecture before any online-orders code exists.

**Estimated time:** 2-3 hours

### Prerequisites
- Phases 1–3 complete; remediation R1 (4899c88), R2 (e8318af), R3 (f4489d8) committed and pushed; full suite green (961 tests / 2,864 assertions at planning time).

### Deliverables

**1. `docs/18-phase-4-pre-implementation-safety-review.md`** — for each checklist item: verdict, evidence (file + line + test), and any decision recorded:

1. **One locking convention, no bypass.** Re-run the writer inventory (docs/16 §R1 fact-base searches) on the current HEAD — `GarmentWriterGuardTest` green proves the model stays write-free; verify `SaleService`, `TransferService` both lock ascending-id + re-validate post-lock; confirm the online confirmation design (4.2) uses `TransferService::createRequest()` and dispatch (4.6) uses `record()` — i.e., NO new garment writer will be introduced by Phase 4. Evidence: guard test + ADR-020.
2. **Release on failure/expiry with ownership checks.** Map every Phase 4 release path (cancel per state, manual release) to the ownership check (`reservation_reference_*` verified against the acting reference — the 3.12.1 pattern); record the ADR-008-vs-sweeper decision (§3.6 decision 2) with the reservation-age visibility commitment.
3. **Payment idempotency.** Record the manual-recording design (§3.6 decision 4): state-machine + row-lock + audit-backed double-submit safety, replay test committed in 4.7, webhook extension point documented.
4. **No unknown movement types.** Prove R2's guard is green and enumerate the movement types Phase 4 will use (`reservation`, `reservation_release`, `transfer_dispatch`, `transfer_receive`, `sale`) — all already registered and mapped; commit that any discovered need registers types in-session (§3.6 decision 3).
5. **Extension points preserved.** List the new read-heavy screens Phase 4 will add (order list/detail, settlement list) with their projection/index plan (indexes from docs/03: `idx_online_orders_status`, `idx_online_orders_customer`; settlement lines by tracking ref); commit to extending `ProjectionConsistencyTest` with the online-dispatch case (4.6/4.9); re-state the Phase 7 projection-migration hook from docs/16 §3.

**2. Verification runs (evidence recorded in docs/18):**
- Full Pest suite green on fresh PostgreSQL (expect 961/2,864 or better).
- `GarmentWriterGuardTest`, `TransferConcurrencyTest`, `InventoryMovementValidationTest`, `ProjectionConsistencyTest` named explicitly green.
- `./vendor/bin/pint` clean.

**3. Roadmap update:** `docs/11-development-roadmap.md` Phase 4 gate line annotated with the docs/18 delivery.

### Acceptance criteria — Session 4.0 (COMPLETE — see docs/18)
- [x] `docs/18` exists with all five R5 items checked, each carrying a code reference and a named passing test.
- [x] The ADR-008-vs-sweeper and payment-idempotency decisions are recorded in writing (docs/18 §2.3 and §3), referenced from docs/16 §R5 (§5.1 status) and this document's §3.6.
- [x] Full suite green on fresh PostgreSQL (961/2,864, exit 0, 151.5s) + Pint clean (270 files) — evidence quoted in docs/18 §6.
- [x] No feature code, no schema change, no route change in this session's diff (docs-only — docs/18 new; docs/11 gate annotation; docs/16 §5.1 status; this tracker).
- [x] Committed AND pushed (`docs(phase-4): pre-implementation safety review — five gate items evidenced`).

**Gate decisions carried into implementation:** (1) ADR-008 stands — no sweeper/TTL; reservation-age visibility is the mitigation (Session 4.4). (2) Payment idempotency = state machine + row lock + DB backstop + audit; replay test named in Session 4.7; webhook contract recorded for the future. (3) Session 4.8 must add `courier_settlement_lines` indexes (`online_order_id`, `courier_tracking_ref`) in its own migration (docs/18 §5.1 finding). Session 4.5's sync listener must be idempotent with a `resyncOrderStatus()` self-heal path (docs/17 §4.5).

---

## Session 4.1: Online Orders — Data Model & Order Creation Core

**Goal:** Create the Online module data model (`online_orders`, `online_order_items` per docs/03 §3.8), the `OnlineOrderNumberService` (advisory-lock pattern, offset 9000003), `OnlineOrderService::createOrder()` (WF-8 step 1: order placement with system-recommended source branch per item), `OnlineOrderPolicy`, the `OnlineOrderCreated` event, and audit category mapping. Backend-only; confirmation/cancellation come in 4.2/4.3 — creation here must NOT reserve anything.

**Estimated time:** 3-4 hours

### Prerequisites
- Session 4.0 gate passed (docs/18 delivered).

### Deliverables

**1. Migrations:**
- `online_orders` — exact columns per docs/03 §3.8 (status/payment_status CHECK enums, `payment_method` CHECK, `advance_amount`, `total_amount`, courier free-text columns, `cancellation_reason`); indexes `idx_online_orders_status`, `idx_online_orders_customer`; add `advance_payment_method`, `advance_payment_reference`, `advance_received_at` (nullable — the 4.7 recording columns, created once here to avoid a second migration touching a hot table; unused until 4.7), plus `order_number VARCHAR(50) UNIQUE`.
- `online_order_items` — per docs/03 §3.8 (`garment_id` nullable until confirmation, `source_branch_id` NOT NULL — recommendation stored at creation, §3.6 decision 7; `transfer_request_id` nullable; item status CHECK enum). Index on `(online_order_id)`; index on `transfer_request_id` for the 4.5 sync lookup.
- Fiscal-year `document_sequences` row type for `ORD-` (reuse the Phase 3 pattern — verify how `document_sequences` is keyed; follow `SaleNumberService`/`TransferNumberService` exactly).

**2. Models:** `OnlineOrder` (relations: items, customer, staff; `isPendingConfirmation()`, status helpers; `Auditable` trait), `OnlineOrderItem`.

**3. `OnlineOrderNumberService`** (`app/Modules/Online/Services/OnlineOrderNumberService.php`): `LOCK_OFFSET = 9000003`, `ORD-YY-NNNNN`, transaction-safe, docblock cross-referencing 9000000/9000001/9000002 ownership.

**4. `OnlineOrderService::createOrder(array $data, User $staff): OnlineOrder`:**
- Validates: customer phone mandatory (`CustomerService::findOrCreateByPhone`), name/address recorded (WF-8 1d), ≥1 item, each item has `product_id`/`product_size_id`/`final_price` > 0; `payment_method` ∈ {advance, cod}; **full advance only** (no partial advances — business rule 22, docs/01): `payment_method = advance` ⇒ `advance_amount = total_amount`.
- For each item: system-recommended `source_branch_id` via `StockQueryService` (first branch with available stock, deterministic branch-id order; recommendation only — never trusted at write time).
- Creates the order `pending_confirmation` + items `pending` in ONE transaction; audit `online_order.create` inside the transaction; `OnlineOrderCreated` dispatched after commit.
- **No reservation, no stock mutation, no transfer request** — creation is a pure document write; availability is re-checked at confirmation (4.2). This is what makes between-create-and-confirm races safe.

**5. `OnlineOrderPolicy`** (`app/Modules/Online/Policies/OnlineOrderPolicy.php`): `create` (online.order.create; online team/supervisor/admin), `view` (online team/supervisor online-scoped, admin all), placeholders for `confirm`/`cancel`/`dispatch` (enforced from 4.2 onward).

**6. Events:** `OnlineOrderCreated` (carries order id + item count); `AuditService::inferCategory()` extended: `online.` → `online` (verify the mapping mechanism first; audit never blocks).

**7. Routes (minimal):** `GET /online/orders` (list placeholder) + `POST /online/orders` (creation endpoint for tests; full UI is 4.4).

**8. Tests (`tests/Feature/Online/OnlineOrderCreationTest.php`):**
- Valid creation: order `pending_confirmation`, items `pending`, order number matches `ORD-YY-NNNNN` for the current fiscal year, source-branch recommendations stored.
- Full-advance rule: `advance` with `advance_amount < total_amount` rejected with a specific message; `cod` sets no advance.
- Customer mandatory: creation without phone rejected; phone finds existing customer; new phone creates customer; merged-duplicate phone resolves to primary (3.10 guarantee reused).
- Zero stock impact: after creation, garment statuses unchanged, NO `inventory_movements` rows, NO `garment_current_stock` reservation changes, NO transfer requests (the create-then-confirm race safety contract).
- Recommendation correctness: garment available only at B2 ⇒ recommendation B2; available nowhere ⇒ recommendation still recorded (branch with zero availability) and confirmation will fail later — creation does NOT hard-fail on zero availability (documented: orders may be created before stock arrives; confirmation enforces reality).
- Authorization: online_team/supervisor/admin 200; branch_supervisor/salesperson 403.
- Audit `online_order.create` exists with correct category; event dispatched exactly once after commit; rolled-back creation leaves no audit row.
- Number generation: two sequential creations get distinct numbers; the advisory-lock docblock claim verified by parallel-creation test (two connections → no duplicate number, both committed).

### Acceptance criteria — Session 4.1 (COMPLETE — ea8bb05)
- [x] `online_orders` / `online_order_items` match docs/03 §3.8 exactly (enums, indexes, names) plus the three forward-created payment columns (documented). Verified live in PostgreSQL: 3 order CHECKs + 1 item CHECK, `idx_online_orders_status` / `idx_online_orders_customer`, item indexes on `online_order_id` + `transfer_request_id` (the docs/18 §5.1 binding), unique `order_number`.
- [x] Order creation is a pure document write — provably zero stock/ledger/reservation impact (test: `zero stock impact (create-then-confirm race safety)`).
- [x] Full-advance-only rule enforced (test); customer phone mandatory; merged duplicates resolved (tests).
- [x] `ORD-YY-NNNNN` via advisory-lock offset 9000003; parallel creation cannot duplicate (tests). **Home correction:** the two-connection contention proof lives in `tests/Concurrency/OnlineOrderNumberConcurrencyTest.php`, not inside the Feature file — RefreshDatabase's outer transaction hides committed fixtures from a second PDO session (the same constraint Phase 3 documented for INV numbers; SaleServiceTest :825). The lock genuinely blocks: held `pg_advisory_xact_lock(9000003+fy)` on a second connection → generation on the first fails with SQLSTATE 55P03, counter untouched.
- [x] Policy + permission enforced for create/view across all 5 roles (tests, both routes).
- [x] Audit inside transaction; `OnlineOrderCreated` exactly once, after commit (tests; rolled-back creation leaves no order, no audit row, no orphan customer — verified by a mid-transaction failure test).
- [x] Full suite green on fresh PostgreSQL + Pint clean; numbers recorded in commit message: **961/2,864 → 986/2,974** (+23 Feature tests in `OnlineOrderCreationTest`, +2 Concurrency tests, +110 assertions; no test removed or weakened).
- [x] Committed AND pushed (`feat(online): online orders data model + order creation core`, ea8bb05).

**Plan-vs-reality corrections landed in this session's commit (rule 2):** (1) `AuditService::inferCategory()` already mapped `online.`/`courier.` — §3.3's "not yet mapped" gap line was stale; the model's explicit `auditCategory` is the mechanism, `inferCategory` the safety net (both verified). (2) `ConcurrencyTestCase` path corrected to `tests/ConcurrencyTestCase.php` (§3.3). (3) `transfer_requests.online_order_id` column already existed (Phase 3 forward-compat); its FK added by 4.1's migration per the Phase 3 docblock plan — §4.5 deliverable 3 corrected. (4) The advisory-lock parallel test moved to `tests/Concurrency/` (infrastructure constraint above).

---

## Session 4.2: Online Orders — Confirmation & Multi-Branch Sourcing Core (Atomic, Contention-Tested)

**Goal:** Implement `OnlineOrderService::confirmOrder()` (WF-8 steps 2-3) — the risk-critical transaction: for each item, re-validate live availability, resolve the final source branch, create the transfer request THROUGH `TransferService::createRequest()` (which reserves under ADR-020 locking), and move the order to `transfers_pending` — all inside ONE atomic transaction, with real PostgreSQL contention tests proving POS sales and other transfers cannot race a confirmation into a corrupt state. Multi-branch sourcing (2+ source branches for one order) is the tested norm, not the exception. Backend-only.

**Estimated time:** 4-5 hours

### Prerequisites
- Session 4.1 complete; `TransferService::createRequest()` (3.6 + 3.12.1) in place.

### Deliverables

**1. `OnlineOrderService::confirmOrder(OnlineOrder $order, User $staff): OnlineOrder`:**
- Preconditions: order `pending_confirmation`; every item `pending`; staff has `online.order.confirm` (policy `confirm`).
- ONE outer `DB::transaction`; inside it, per item:
  - Re-validate availability: the garment (selected per item — see below) is `available` at the chosen source branch, verified AFTER `lockForUpdate` (inherited from `TransferService::createRequest`).
  - Garment selection: items may or may not carry a specific `garment_id`. Strategy: **auto-select the highest-id available garment** of the product/size at the source branch (deterministic, lock-friendly), overridable per item via input; the selection happens inside the transaction so the row lock protects it.
  - Call `TransferService::createRequest(...)` from source branch → online channel branch for the item; store `online_order_items.transfer_request_id`, set item `transfer_requested`.
  - Any failure (unavailable garment, transfer validation error) → exception ⇒ whole transaction rolls back (savepoint semantics of nested transactions verified by test).
- Order → `transfers_pending` (only after ALL items succeeded); audit `online_order.confirm` inside the transaction; `OnlineOrderConfirmed` after commit.
- Transfer-vs-item consistency: item status mirrors the transfer's state (`transfer_requested`).
- Guard: an order whose items reference a product/size with NO available garment anywhere fails with a per-item message naming product/size (WF-8 stock-verification failure) — zero partial writes.
- **Re-confirm idempotency:** confirming an already-`transfers_pending` order is rejected (state guard) — no duplicate transfer requests, ever.

**2. Contention tests (`tests/Concurrency/OnlineOrderConcurrencyTest.php`, on `ConcurrencyTestCase`):** these are the roadmap exit criteria "online reservation contention tests green":
- **POS sale vs online confirmation:** competitor connection holds `SELECT … FOR UPDATE` on the only available garment; `confirmOrder` blocks, fails on `lock_timeout`/re-validation with the specific garment named; garment ends sold exactly once (either the sale won or the confirmation won — never both, never neither-with-partial-writes); ledger + projection agree afterwards (three-way consistency spot-check).
- **Transfer vs online confirmation:** a physical-branch transfer request reserving the same garment races the confirmation; exactly one winner; loser gets a clean per-item failure; no orphan reservation references.
- **Two online orders, one garment:** two confirmations race; exactly one order claims the garment; the other fails with the garment named and rolls back fully (its OTHER items' transfer requests must NOT survive — atomicity across items proven).
- **Double-confirm race:** two concurrent `confirmOrder` calls on the same order → exactly one set of transfer requests exists afterwards.
- Lock-ordering proof: multi-item confirmation locks garments in ascending id order (mirrors `TransferConcurrencyTest`'s lock-discipline test).

**3. Service-level tests (`tests/Feature/Online/OnlineOrderConfirmationTest.php`):**
- Single-source confirmation: 2 items from one branch → 1 transfer request per item (per-item transfers, ADR-006), both items `transfer_requested`, order `transfers_pending`.
- **Multi-branch confirmation: 3 items across 2 branches → 3 transfer requests, correct per-item `source_branch_id`** (the roadmap's multi-branch deliverable — the 2+ branch case is required).
- Stale recommendation: recommendation says B1, garment moved to B2 before confirm ⇒ confirmation uses live reality (re-validation), recommendation ignored.
- Garment became sold before confirm ⇒ per-item failure message; order stays `pending_confirmation`; zero transfer requests; zero movements (atomic rollback proven: order/items/audit all absent-or-unchanged).
- Confirmation is audited (`online_order.confirm`, category `online`); `OnlineOrderConfirmed` exactly once after commit.
- Authorization: confirm without permission 403; confirm by wrong-branch-scoped role 403.
- Reservation linkage: after confirmation, `garment_current_stock.reservation_reference_type = 'transfer_request'` and ReservationBoard shows the counts (transfer-backed, §3.4).
- Fiscal-year boundary: confirmation in a closed fiscal year rejected.

### Acceptance criteria — Session 4.2
- [x] Confirmation is ONE atomic transaction: partial failure leaves zero transfer requests, zero reservations, zero movements, unchanged order (proven by rollback test). — `OnlineOrderConfirmationTest` ("rolls back the WHOLE confirmation… savepoint semantics": real partial write destroyed) + `OnlineOrderConcurrencyTest` ("two online orders, one garment": cross-item rollback atomicity).
- [x] Multi-branch sourcing works: one order, 2+ source branches, per-item transfer requests (tested). — "sources ONE order across multiple branches: three items, two branches, three per-item transfer requests".
- [x] Real PostgreSQL contention: POS-vs-confirm, transfer-vs-confirm, confirm-vs-confirm all proven exactly-one-winner on the two-connection harness (no simulation). — `tests/Concurrency/OnlineOrderConcurrencyTest.php` (5 tests, 55P03-bounded blocking + committed-state rejections; the roadmap exit criterion).
- [x] Garments locked ascending-id; re-validation after lock; all reservations transfer-backed (ADR-006/020 evidence). — lock-discipline DB::listen proof (ascending regardless of item order); projection `reservation_reference_type = 'transfer_request'` + ledger assertions; `GarmentWriterGuardTest` stays green (zero new writers).
- [x] Double-confirm impossible (state guard + race test); closed fiscal year blocks confirmation. — order-row race test (55P03 on the order row) + sequential re-confirm rejection; closed-FY rejection test.
- [x] Audit + event discipline (inside transaction / after commit) proven. — `online_order.confirm` audit asserted (category online, actor, prev/new values, rolled back on failure); `TransferRequested` per item + `OnlineOrderConfirmed` exactly once, never dispatched on failure (ADR-021 orchestration).
- [x] Authorization enforced (test). — online team/supervisor/admin allowed; branch supervisor/salesperson `AuthorizationException` with zero side effects.
- [x] Full suite green on fresh PostgreSQL + Pint clean; numbers recorded. — 986/2,974 → **1005/3,158** (+19 tests / +184 assertions, none removed), Pint clean.
- [x] Committed AND pushed (`feat(online): atomic multi-branch sourcing confirmation w/ contention tests`). — 3b0540c.

**Session notes (recorded per rule 15):**
- Decision **ADR-021** (`docs/10`): confirmation orchestrates the engine — `createRequest(..., systemInitiated, fireDomainEvent)` with defaults preserving Phase 3 byte-for-byte; `ShouldDispatchAfterCommit` on `TransferRequested` was considered and REJECTED (RefreshDatabase's per-test transaction never observes the deferred dispatch — it would silently invert existing `assertDispatched` semantics instead of strengthening them).
- The `confirmed` order status is an in-transaction transient (written under the order-row lock, superseded by `transfers_pending` in the same transaction) — observers only ever see `transfers_pending`.
- Observation for future hardening (not phase scope): `TransferConcurrencyTest::expectLockTimeout` would fatal on its own failure path (`$this` inside a plain function — unreachable while tests pass). The new `ooExpectLockTimeout` harness helper takes the test case explicitly. Left untouched (no scope creep).

---

## Session 4.3: Online Orders — Cancellation Before Dispatch & Manual Reservation Release Core

**Goal:** Implement `OnlineOrderService::cancelOrder()` for every pre-dispatch state (`pending_confirmation`, `confirmed`, `transfers_pending`, `transfers_dispatched`) with the correct release semantics per state, plus `releaseReservation()` (the `online.reservation.release` manual path) — ownership-checked, ADR-008-compliant (manual only), fully tested. Backend-only.

**Estimated time:** 3-4 hours

### Prerequisites
- Session 4.2 complete (confirmed orders have live transfer-backed reservations).

### Deliverables

**1. `OnlineOrderService::cancelOrder(OnlineOrder $order, User $actor, string $reason): OnlineOrder`** — per-state semantics (this matrix IS the deliverable):
- `pending_confirmation`: order → `cancelled`; items → (no transfer exists) `cancelled`-analog = items deleted? **No** — items remain with status `pending` on a cancelled order (history preserved; enum has no item-level cancelled, so cancelled-before-confirm keeps items `pending` under a cancelled order — documented decision; alternative rejected: mutating docs/03's enum requires an ADR). Cancellation reason mandatory.
- `confirmed` (transfers requested but not approved): order → `cancelled`; for each item with a `transfer_request_id`: `TransferService::cancel()` (releases the reservation with ownership checks — 3.12.1's cancel-vs-reserve guarantees reused); item stays `transfer_requested` under the cancelled order (transfer rows keep history; documented).
- `transfers_pending` (some approved): cancellable only for items whose transfers are still `pending`; approved-but-not-dispatched transfers are cancelled too (TransferService allows cancel pre-dispatch — verify and reuse); already-`dispatched` items BLOCK cancellation with a named-item message → the order-level path for mixed states is: reject with the blocking item list (staff must wait for receipt then handle via 4.6/Phase 5; documented decision, avoids half-dispatched limbo).
- `transfers_dispatched`: blocked (garments in transit — cancellation after receipt is 4.6's post-dispatch path; message names the rule).
- Every successful cancellation: ONE transaction, audit `online_order.cancel` (with reason), `OnlineOrderCancelled` after commit, reservation releases produce `reservation_release` movements (via TransferService).
- Cancellation is idempotent-safe: cancelling a `cancelled` order rejected by state guard.

**2. `OnlineOrderService::releaseReservation(...)` / dedicated release action (permission `online.reservation.release` — online supervisor + admin ONLY):**
- Releases the reservation of ONE item's transfer request via the ownership-checked path (only the owning order/transfer may release — the `reservation_reference_*` verification pattern from 3.12.1; releasing someone else's reservation is impossible and tested). The "item flagged" deliverable is implemented as explicit, queryable flag columns on `online_order_items` (migration `2025_01_01_000072`: `reservation_released_at` / `reservation_released_by` / `reservation_release_reason`) — written EXCLUSIVELY by the manual-release path; order cancellation does not set them (the transfer-lifecycle release keeps its own trail). The item status and docs/03's enum stay untouched.
- Records WHO released and WHY (mandatory reason) — audit `online.reservation.release` with actor attribution (the 3.12.5 explicit-actor pattern).
- Order stays in its status with the item flagged; a fully-released confirmed order is effectively stuck → releasing items from a `transfers_pending` order forces the supervisor to then cancel the order or create a replacement transfer (documented workflow; no silent auto-cancellation).
- **ADR-008 note:** this is the ONLY non-transfer-lifecycle release path; it is manual, permissioned, reason-required — no TTL, no sweeper (decision 2 in §3.6; docs/18 evidence).

**3. Policy:** `cancel` (online.order.cancel — online team may cancel own pre-confirmation orders; supervisor/admin any; the "own" scoping rule: online_team may cancel orders they created while `pending_confirmation` — enforced and tested), `releaseReservation` (`online.reservation.release`).

**4. Tests (`tests/Feature/Online/OnlineOrderCancellationTest.php`):**
- Cancel `pending_confirmation`: order cancelled, reason stored, zero side effects on stock/ledger (no reservations existed).
- Cancel `confirmed`: all item reservations released — garments `available` again, `reservation_release` movements exist, ReservationBoard counts drop, order `cancelled`.
- Cancel `transfers_pending` with one approved transfer: approved transfer cancelled + released; order cancelled; mixed-state partial results asserted precisely.
- Cancel with a `dispatched` item: rejected, blocking item named, NOTHING changed (no partial release).
- Cancel `courier_dispatched`: rejected with pointer to 4.6 semantics; cancel `delivered`: rejected (returns are Phase 5).
- Double-cancel rejected; cancel is audited with actor + reason; event after commit.
- Manual release: supervisor releases one item's reservation (garment available again, movement exists); online_team attempts release → 403 (permission matrix); releasing a reservation owned by a PHYSICAL branch's transfer (not this order) is impossible — ownership check proven negative test.
- Reason mandatory for both cancel and release (validation tests).
- Concurrency spot-check (`OnlineOrderConcurrencyTest` addition): cancel racing a POS sale of the same (still-available-after-release) garment → no corruption; the manual release racing the transfer lifecycle → exactly-one outcome, clean failure for the loser. **Plan amendment (rule 2, recorded at implementation):** the original wording said "release racing transfer **approval**" — reality check against the code shows `TransferService::approve()` takes NO garment locks and performs NO reservation writes (it only flips the request row), so no exactly-one race can exist against approval itself. The delivered pair is (a) release-vs-order-cancellation (both are release paths — exactly one `reservation_release` per garment, the loser fails cleanly on the projection ownership check) and (b) release-vs-in-flight-dispatch (the approval's continuation, which DOES hold garment row locks and re-verifies reservations all-or-nothing — genuine 55P03 block + clean rejection). The approval-only interleave is safe by construction and covered by the dispatch case.

### Acceptance criteria — Session 4.3
- [x] Per-state cancellation matrix implemented exactly as specified (incl. blocked states with named-item messages) and fully tested. — `OnlineOrderCancellationTest` (19 tests): pending_confirmation zero-side-effect cancel (items stay `pending`), transfers_pending full release (garments `available`, `reservation_release` movements, ReservationBoard counts drop, items keep `transfer_requested`), mixed approved-transfer cancel (approved cancelled + released too), dispatched-item BLOCK with the blocking item + transfer NAMED and NOTHING changed (asserted field-by-field), transfers_dispatched/transfers_received/courier_dispatched/delivered blocked with their named rules, double-cancel rejected with the original reason preserved.
- [x] All releases flow through ownership-checked paths; a release of another operation's reservation is impossible (negative test). — order cancellation routes every release THROUGH `TransferService::cancel` (per-garment projection-reference re-verification, 3.12.1 pattern); the negative test tampers an item's linkage to a PHYSICAL branch's transfer and the release refuses ("does not belong to order") with the foreign reservation untouched; the manual release additionally re-verifies the garment→transfer projection reference UNDER the garment row lock.
- [x] Manual release is permissioned (`online.reservation.release`), reason-required, actor-attributed, audited. — policy gate (online supervisor + admin ONLY; online_team/branch supervisor/salesperson `AuthorizationException`), blank-reason rejection with zero side effects, `online.reservation.release` audit asserted (category online, explicit user_id — 3.12.5, reason, garment barcode, transfer reference), item flag columns written by the manual path ONLY.
- [x] ADR-008 respected: no TTL/sweeper; release is manual only. — no scheduled/automatic release path exists in the diff; the only release triggers remain the transfer lifecycle (cancel/reject), order cancellation (via the lifecycle), and the manual action.
- [x] Atomicity: failed cancellations leave zero partial releases (test). — real mid-transaction failure injection (second item's release explodes after the first item ran the FULL real cancel path): both transfers survive un-cancelled, both garments still reserved, projection references intact, order unchanged, zero `online_order.cancel`/`transfer.cancel` audit rows, no event.
- [x] Full suite green on fresh PostgreSQL + Pint clean; numbers recorded. — 1005/3,158 → **1028/3,386** (+23 tests / +228 assertions, none removed), 167.46s on fresh-migrated PostgreSQL 16; Pint clean (288 files); `GarmentWriterGuardTest` green (zero new garment writers).
- [x] Committed AND pushed (`feat(online): cancellation & manual reservation release with ownership checks`). — 74ff685.

**Session notes (recorded per rule 15):**
- **ADR-008 boundary held:** the manual release is the ONLY non-transfer-lifecycle release path. It releases the garment through `InventoryMovementService::record()` WITHOUT mutating the transfer request row (the transfer keeps its lifecycle status; a later dispatch fails safely on the per-garment re-verify). The "item flagged" deliverable is implemented as migration `2025_01_01_000072` (`reservation_released_at` / `reservation_released_by` / `reservation_release_reason` on `online_order_items`) — written exclusively by the manual path; order cancellation does not set them (plan amendment recorded in §4.3 deliverable 2, same commit as the code per rule 2).
- **Policy/state split (TOCTOU fix):** the 4.1-written `cancel` policy checked `$order->isPendingConfirmation()` on the CALLER's instance — a stale in-memory status could decide a state rule (an online_team member passing a stale `pending_confirmation` instance could cancel a concurrently-confirmed order). The policy now owns ONLY the token + the own-order ownership scope (both immutable/race-safe); the online_team pre-confirmation scope is enforced by the service UNDER the order row lock — the authoritative, race-free point (negative-tested: online_team + own confirmed order → named-rule rejection, zero side effects).
- **Plan amendment (§4.3 test bullet, rule 2):** the original "release racing transfer approval" spot-check has no exactly-one race to prove — `TransferService::approve()` takes no garment locks and writes no reservation state (verified from source). The delivered pair: release-vs-order-cancellation (exactly ONE `reservation_release` per garment; the loser fails cleanly on the projection ownership check) and release-vs-in-flight-dispatch (genuine 55P03 block + clean rejection). Recorded in §4.3 deliverable 4.
- `TransferService::cancel()` gained the documented `systemInitiated` parameter (mirrors `createRequest`'s contract; defaults preserve Phase 3 behavior byte-for-byte — only the requester-or-admin actor check is skipped for orchestrated flows; state guards, locking and ownership re-verification never skipped).
- The audit for both actions uses the 3.12.5 EXPLICIT-actor pattern (`user_id` on the event) — attributable even from non-authenticated contexts; `auditCustomAction`'s session fallback would have recorded user 0 for service-level calls.

---

## Session 4.4: Online Orders — UI (Create, Source, Confirm, Track, Cancel)

**Goal:** Build the order-management Livewire UI on top of 4.1–4.3's services: order list (scoped, paginated), creation form with stock-aware item builder and per-item source-branch recommendation/override, confirmation flow with a final source-branch editor, cancel with reason, and the order detail view with the status timeline and per-item transfer links. Reuses Customers lookup and the read-only stock services; no new stock behavior.

**Estimated time:** 4-5 hours

### Prerequisites
- Sessions 4.1–4.3 complete (all order services exist).

### Deliverables

**1. `OnlineOrderList`** (`app/Modules/Online/Http/Livewire/Orders/OnlineOrderList.php` + view):
- Server-side pagination (25/page — Phase 3 standard); filters: status, payment_status, date-from/date-to (ADR-018: non-admins pinned to TODAY server-side, crafted updates ignored — reuse the 3.12.8 pattern), customer phone search.
- Row: order number, customer phone/name, item count, total, status badge, payment badge, age.
- Admin sees all; online team/supervisor see online-channel-scoped data (no branch pivot needed — orders are channel documents).
- Performance: query-count bound (no N+1 on items/customer — eager-loaded); list < 200ms on seeded data (assert via query-count test, mirroring 3.9's approach).

**2. `OnlineOrderCreate`** (`app/Modules/Online/Http/Livewire/Orders/OnlineOrderCreate.php` + view):
- Customer section: phone lookup (`CustomerService`), existing-customer card or new-customer form (phone mandatory; name/address).
- Item builder: product/size pickers (Catalog), per-item `final_price` (PriceService current price pre-filled, minimum enforced — reuse the 3.3 discount-guard pattern), quantity as repeat-item-rows (§3.6 decision 8 — one row per unit), live availability per product/size across branches via `StockQueryService` (read-only, purchase-cost-safe), per-item source-branch dropdown pre-filled with the system recommendation, override allowed.
- Payment section: method `advance` (full amount shown, non-editable) or `cod`.
- Submit → `OnlineOrderService::createOrder()`; specific error surface per item; success → redirect to order view.
- No sensitive data (`purchase_cost`, supplier) in any response — verified by test for all roles.

**3. `OnlineOrderView`** (`app/Modules/Online/Http/Livewire/Orders/OnlineOrderView.php` + view):
- Status timeline (`pending_confirmation` → … → `delivered`) with timestamps; payment status badge independent of order status (the 4.7 matrix visible).
- Items table: product/size, source branch, transfer link (routes to the existing TransferView — no rebuild), item status, price.
- Actions by state + permission: Confirm (→ confirm flow), Cancel (reason modal), Release reservation (supervisor/admin, reason modal), Record payment (4.7 wires the form here), Dispatch to courier (4.6 wires here) — action buttons rendered per state machine, disabled/hidden otherwise.
- Reservation-age display: items with live reservations show "reserved for Xh" (§3.6 decision 2 visibility commitment).

**4. Confirm flow** (inside `OnlineOrderView` or a dedicated modal): final per-item source-branch editor (pre-filled from creation), live re-check notice ("availability is re-verified at confirm — conflicts will name the item"), confirm → service; per-item failure display names product/size exactly (4.2 messages).

**5. Nav + routes:** "Online Orders" nav group for online_team/online_supervisor/admin (role-visibility test); `GET /online/orders`, `GET /online/orders/create`, `GET /online/orders/{order}`, POST endpoints policy-gated.

**6. Tests (`tests/Feature/Online/OnlineOrderUiTest.php`):**
- List: scoped visibility per role; filters work; ADR-018 today-pin for non-admin (crafted date input ignored server-side); pagination; no N+1 (query-count assertion).
- Create: happy path through the UI; per-item validation errors render; full-advance enforcement visible server-side; purchase_cost absent for all roles.
- Confirm via UI: success path updates the view; conflict path names the item; double-confirm blocked in UI + service.
- Cancel via UI: reason modal enforced; blocked-state message rendered.
- Release via UI: supervisor/admin only; reason enforced; online_team 403.
- Permission matrix: each route × 5 roles → 200/403 asserted.
- Nav visibility per role.

### Acceptance criteria — Session 4.4
- [x] All five roles see exactly the permitted UI (nav + routes + actions, matrix-tested). — `OnlineOrderUiTest` (26 tests): route matrix (list/create/show × 5 roles → 200 for online_team/online_supervisor/main_branch_admin, 403 for branch_supervisor/salesperson via the component-level `authorize`), nav link rendered only for the three permitted roles (absent from the branch-role dashboard HTML), action-level scoping (confirm/cancel render per state+policy; the release action is hidden for online_team and a forced call is denied with the ADR-008 permission message plus the service-boundary `AuthorizationException`).
- [x] Creation/confirmation/cancellation/release UIs are thin over the 4.1–4.3 services — NO business logic in components (reviewable: state machines live in services only). — every action delegates to `OnlineOrderService::createOrder/confirmOrder/cancelOrder/releaseReservation`; the component's own pre-checks are presentation guards only (the below-minimum price floor, the "select a branch" check, the modal open/close state); the services re-validate everything server-side (negative-proven: the crafted-override test passes a stock-less/unknown/online-channel branch straight to the service and is rejected there).
- [x] Per-item conflict messages name product/size; blocked-state cancellations explain why. — the two-rows-one-garment confirm test renders the service's named-item failure verbatim in the modal ("Item 2 (:product)…"); the dispatched-transfer cancel test renders the 4.3 blocked-state explanation ("in transit") and nothing changes.
- [x] ADR-018 date pinning server-side for non-admins; list paginated, no N+1, purchase-cost-free for non-admins (tests). — online_team/online_supervisor mounts are pinned to TODAY and crafted `dateFrom`/`dateTo` Livewire updates are ignored server-side (backdated order stays hidden); 25/page pagination asserted at 26 orders (page 2 = the oldest); the list renders with a bounded query count (<60 with 25 orders — withCount + eager loads, the 3.9 pattern); `purchase_cost` never appears in any role's create-form/availability HTML (distinctive 777.77 cost asserted absent for all three permitted roles).
- [x] Reservation-age visibility implemented (ADR-008 mitigations, docs/18 §2). — items with a live reservation render "Reserved for :h h" (hours since the backing transfer's `requested_at`); released items carry the "Reservation released" marker; both asserted including the backdated 5h case.
- [x] Full suite green on fresh PostgreSQL + Pint clean; numbers recorded. — 1028/3,386 → **1054/3,527** (+26 tests / +141 assertions, none removed), 171.44s on fresh-migrated PostgreSQL 16 (`migrate:fresh` + full suite re-run); Pint clean on all touched files.
- [x] Committed AND pushed (`feat(online): order management UI — create, source, confirm, track, cancel`). — 03eac75.

**Session notes (recorded per rule 15):**
- **The source-branch override is a validated, persisted service input — not a UI cosmetic (§3.6 decision 7, "staff may override pre-confirmation").** `OnlineOrderService::createOrder` gained an OPTIONAL per-item `source_branch_id`: validated in the SERVICE (branch exists, is not the online-channel branch, holds live available stock of the product/size — a named-item `ValidationException` otherwise) and stored as the item's recommendation in place of the computed one. The creation form pre-fills the dropdown from the same read-only `StockQueryService` rule and passes the choice through; when NO branch has stock the form omits the branch and the documented 4.1 placeholder rule applies (creation still never hard-fails on zero availability). Backward compatible: no override key ⇒ byte-for-byte 4.1 behavior (all 4.1/4.2 tests untouched and green). An override to a branch without stock is rejected at creation time with the item NAMED — the staff member picked a specific shelf; storing a dead recommendation silently would be worse.
- **The confirm editor resolves EXPLICIT garment pins for every item** (docs/17 §4.2's documented per-item override mechanism): the highest-id available garment at the EDITOR-selected branch, distinct across items (the service's own in-branch auto-selection rule), so what the user sees in the dropdown is exactly what gets reserved. The stored recommendation pre-fills the editor when it still holds stock; otherwise the lowest branch id with stock (the service's deterministic rule). The authoritative availability verdict remains the under-lock re-validation in `confirmOrder()` — the "availability is re-verified at confirm — conflicts will name the item" notice is rendered above the editor.
- **Plan amendment (§4.4 deliverable 1, rule 2):** "Admin sees all; online team/supervisor see online-channel-scoped data" — implemented as one channel-wide scope for ALL three permitted roles: orders are channel documents (§4.4 deliverable 1, same bullet: "no branch pivot needed — orders are channel documents"), so there is nothing to narrow below the channel; the distinct admin scope is the ARBITRARY DATE RANGE (ADR-018), which is the only axis a non-admin could otherwise widen.
- **Plan amendment (§4.4 deliverable 3, rule 2):** the cancel/release action buttons render per the state machine where a state column exists in the data (pending_confirmation/transfers_pending for cancel; live-reservation items for release); the courier-dispatch and record-payment actions are deliberately ABSENT — Session 4.6/4.7 wire their forms here (the deliverable text names them as 4.6/4.7 wiring, not 4.4 surface).
- **Livewire 3 mechanics:** components are referenced by class name directly in `routes/web.php` (the project-wide convention — no alias registration); the 4.1 list placeholder (`OnlineOrderController::index` + its self-contained view) is superseded by the `OnlineOrderList` full-page component and REMOVED; the 4.1 JSON `store` endpoint stays for non-Livewire clients. Status/payment-status display labels live on the `OnlineOrder` model (`statusLabels()`/`paymentStatusLabels()`) — the app has no translation files (the `__('literal')` convention), so the canonical wording sits next to the state machine it names instead of being duplicated per view.
- **The transfer link in the items table routes to the existing `TransferView` with no rebuild** — and it is reachable by the order-viewing roles: `TransferRequestPolicy::view` allows involved-branch users, and the order's transfers run FROM a physical branch TO the online channel, whose branch is the assigned branch of online_team/online_supervisor (admins see all).
- **Cancellation blocked-state demo in tests pre-dates 4.5's status sync:** the test dispatches the item's transfer via `TransferService` (approve → dispatch) while the ORDER row stays `transfers_pending` — `blockingItemsForCancellation()` reads the live TRANSFER state, so the block + named-item message work today and will keep working after 4.5 syncs the order status.

---

## Session 4.5: Online Orders — Transfer Tracking & Online-Channel Receiving Sync

**Goal:** Close the loop between the transfer subsystem and the order: on `TransferDispatched`/`TransferReceived`, sync `online_order_items.status`; when ALL items are `received_at_online`, move the order to `transfers_received` (the ready-for-dispatch gate); surface per-item transfer state in the order view; handle the shortage-at-online case explicitly. Mostly event-listener + service work; small view additions.

**Estimated time:** 2-3 hours

### Prerequisites
- Session 4.2 complete (item→transfer linkage exists); Session 3.8 (TransferService::receive with discrepancies) complete.

### Deliverables

**1. Sync listeners** (`app/Modules/Online/Listeners/`): `SyncOrderItemsOnTransferDispatched`, `SyncOrderItemsOnTransferReceived` (subscribe to the existing Phase 3 events; idempotent — re-delivery of the same event must not double-transition an item; status guards make transitions one-way).
- Dispatch: items with that `transfer_request_id` → `transfer_dispatched`; if ALL items dispatched → order `transfers_dispatched`.
- Receive: items → `received_at_online`; if ALL items received → order `transfers_received` (the WF-8 step 5 gate); audit `online_order.transfer_sync` (or fold into existing audits — decision documented in-session); NO new domain event needed for the gate (order status is derivable) — keep the event surface minimal (decision recorded).
- **Shortage handling:** a received-with-discrepancy transfer (missing garment, WF-7) leaves that item `transfer_dispatched` — the order CANNOT reach `transfers_received`; the item is flagged `missing_at_online` display state (derived, not stored — no enum change); the order view shows the resolution options (cancel order — 4.3; or supervisor creates a replacement transfer request manually — §3.6 decision 9). Tested: shortage order never becomes dispatchable.

**2. Order-view integration:** per-item transfer status live-updates (link + badge); order-level gate display ("Ready for courier dispatch" only when `transfers_received`); discrepancy banner for shortage-flagged items with the two resolution paths.

**3. TransferList cross-reference:** an online-bound transfer (`to_branch = online channel`) shows the linked order number once `online_order_id` is populated. **Path correction (4.1):** the nullable `transfer_requests.online_order_id` column was ALREADY created in Phase 3's `transfer_requests` migration as a forward-compat column, and its FK (→ `online_orders`) was added by Session 4.1's migration — exactly as that migration's docblock planned ("the FK will be added when online_orders is created"). 4.2 sets the value on confirmation; nothing to add here.

**4. Tests (`tests/Feature/Online/OnlineOrderTransferSyncTest.php`):**
- Full happy path: confirm → (transfers approved+dispatched via TransferService) → items/order mirror each transition automatically (no manual status writes anywhere).
- Partial dispatch (one of three transfers dispatched): item states mixed, order `transfers_pending` (gate correct).
- All received → order `transfers_received` exactly once; re-fired event is a no-op (idempotency test).
- Shortage at online receiving: item flagged, order stuck below gate, banner data present; cancel path still available (4.3 service).
- Event-listener failure does not corrupt: listener exceptions are caught/logged (audit-listener convention) — the transfer receive itself remains atomic; a failed sync is retried on next event/self-heals via a `resyncOrderStatus()` service method (idempotent, tested).
- `transfer_requests.online_order_id` FK populated on confirmation (4.2 sets it — small backfill in this session if 4.2 deferred it) and displayed in TransferList for admin.

### Acceptance criteria — Session 4.5
- [x] Item/order status syncs are event-driven, idempotent, one-way-guarded (tests incl. re-delivery). — `OnlineOrderTransferSyncTest` (18 tests): the REAL `TransferDispatched`/`TransferReceived` events (fired post-commit by `TransferService`) drive `OnlineOrderService::syncFromTransferDispatch/syncFromTransferReceived` under the locked order row; re-delivered dispatch/receive events are no-ops with the `online_order.update` audit count UNCHANGED (the agreeing mirror writes nothing); non-online transfers (`online_order_id` null) sync nothing (the listener resolves no order); cancelled orders are never resurrected by stale events (the `SYNCABLE_ORDER_STATUSES` band guard).
- [x] The ready-for-dispatch gate is exact: only when EVERY item is `received_at_online`. — the full happy path (confirm → approve → dispatch × 3 → receive × 3) lands `transfers_received` with exactly one `online_order.update` audit row per composite move (pending→dispatched, dispatched→received); a partially received order (one of two) stays `transfers_dispatched` and the gate fires only when the sibling arrives; a partially DISPATCHED order (one of three) stays `transfers_pending`.
- [x] Shortage-at-online blocks the gate with visible resolution paths (tested). — a WF-7 discrepancy receive (expected garment absent from the received set) flags the garment `missing` through the sanctioned movement path, leaves its item `transfer_dispatched`, and the order NEVER reaches `transfers_received`; the view renders the shortage banner naming the missing garment + transfer, the derived `missing_at_online` badge, the two resolution paths (cancel / supervisor-created replacement transfer — nothing re-sourced automatically) and NO gate banner; a pure-shortage order CANCELS (§3.6 decision 9 — the 4.3 service with the shortage exception), a genuinely received item still blocks (named), an anomaly discrepancy (garment not missing) still blocks defensively; the gate banner renders exactly at `transfers_received` and never before.
- [x] No manual status writes outside services; listener failures self-heal via `resyncOrderStatus()` (tested). — the listeners contain zero state rules (catch-and-log, the audit-listener convention); the injected-failure test throws inside `syncFromTransferReceived`: the transfer receive itself stays ATOMIC (the transfer lands `received`, the garment lands at the online branch), the failure is logged (`Log::shouldHaveReceived('error')`), the mirror drifts, and one `resyncOrderStatus()` call heals it to the committed truth — with a second resync a proven no-op (audit count stable); resync is band-guarded (a cancelled order is never moved).
- [x] TransferList shows the online-order linkage without regressing 3.12.8 scope behavior. — the online-bound transfer row renders the linked order number as a badge linking to the order view (exactly once — regular transfers render no badge; `TransferRequest::onlineOrder` relation added, the 4.2-populated FK read-only); the 3.12.8 branch scope is non-regressed: a B2 supervisor sees neither the B1→online transfer nor the order, a B1 supervisor sees both (today-pin and ADR-018 untouched).
- [x] Full suite green on fresh PostgreSQL + Pint clean; numbers recorded. — 1054/3,527 → **1072/3,619** (+18 tests / +92 assertions, none removed), 181.06s on fresh-migrated PostgreSQL 16 (`migrate:fresh` + full suite re-run); Pint clean on all touched files. Three 4.3/4.4 tests updated to the documented 4.5 matrix (each annotated in place — NO test removed, no assertion weakened): the blocked-state matrix drops the `transfers_dispatched` STATE-level row (per-item reality decides since this session — the in-transit item block is still proven by the named-item matrix test), the in-transit release rejection now hits the guard's FIRST branch ("no live reservation to release (item status: transfer_dispatched)") because the sync marks the item before the guard runs, and the UI blocked-cancel test expects `transfers_dispatched` (its own comment pre-announced the 4.5 sync).
- [x] Committed AND pushed (`feat(online): transfer tracking + receiving sync & ready-for-dispatch gate`). — 45a58d5.

**Session notes (recorded per rule 15):**
- **Decision record ADR-022 (docs/10)** — the sync is an event-driven one-way mirror, band-gated, with the shortage cancellation path: thin listeners (zero business logic), every rule in `OnlineOrderService`, `SYNCABLE_ORDER_STATUSES` = transfers_pending/transfers_dispatched (a stale or re-delivered event can never resurrect or rewind an order), arrival decided PER ITEM from the transfer item's `received` flag, `resyncOrderStatus()` as the self-heal (no retry infrastructure — the transfer operation is durable and remains the derivation source).
- **Audit decision (deliverable 1 offered two options — DECIDED: fold, no new action):** the triggering operation is already audited authoritatively by the transfer module (`transfer.dispatch`/`transfer.receive` with counts and final status), and every order-status change emits the model trait's `online_order.update` audit row inside the sync's own transaction — a dedicated `online_order.transfer_sync` action would triple-log one business fact. Item transitions are derivable from the same facts (items are the order's children).
- **Event-surface decision (deliverable 1):** NO new domain event for the `transfers_received` gate — the order status is derivable from item states, which the mirror maintains; the event surface stays exactly as Phase 3 left it (`TransferRequested`/`TransferDispatched`/`TransferReceived`).
- **`missing_at_online` is a DERIVED display state, never stored** (deliverable 1's "no enum change" honored): the view derives it from item status `transfer_dispatched` + the backing transfer settled `discrepancy` + the transfer item's `received` flag false for that garment (eager-loaded, no per-item query); docs/03's item enum is untouched.
- **TransferList cross-reference (deliverable 3):** `transfer_requests.online_order_id` needed NO migration work — the FK was added by Session 4.1's migration exactly as its docblock planned; this session added the read-only `TransferRequest::onlineOrder` relation and the list badge. 4.2 already sets the value on confirmation (asserted again in the linkage test).
- **Receiving authorization reality (asserted, not changed):** `online_team`/`online_supervisor` do NOT hold `transfer.receive` in the Phase 1 permission matrix — online-bound receives are performed by the main-branch admin (or a to-branch user holding the token). The sync works for whoever legally receives; the test documents the reality rather than widening permissions. If the owner wants online staff to receive their own channel's deliveries, that is a permission-matrix change for a future session (roadmap anchor below) — NOT improvised here.
- **The cancellation-matrix extension is mandated by the deliverable, not improvised:** docs/17 §3.6 decision 9 names "cancel the order" as the shortage-order resolution path — that is only real if a `transfers_dispatched` order with nothing genuinely in flight is cancellable, so the state left the hard-block list and `blockingItemsForCancellation()` became the sole authority (named-item messages unchanged; the anomaly case still blocks). Recorded in ADR-022 with the defensive-anomaly rationale.
- **`@deferred`:** none — no Phase 5-9 scope was touched. The online-staff-receives question above is a permission-matrix candidate recorded here and in the session notes only; if the owner approves it, it lands with Session 4.6's courier work where the dispatch permission question will surface anyway.

---

## Session 4.6: Online Orders — Courier Dispatch, Delivery Confirmation & Cancel-After-Dispatch

**Goal:** Implement WF-9: the courier-dispatch transaction (garments at the online channel become `sold` via `InventoryMovementService::record('sale', reference_type: 'online_order')` under ADR-020 locking — the ONE sanctioned path), delivery confirmation, the printable dispatch slip, and cancellation of a dispatched-but-undelivered order (the Phase 5 boundary). Includes extending the R3 consistency battery with the online-dispatch case.

**Estimated time:** 3-4 hours

### Prerequisites
- Sessions 4.4, 4.5 complete (orders can reach `transfers_received`; UI hosts the actions).

### Deliverables

**1. `OnlineOrderService::dispatchToCourier(OnlineOrder $order, User $staff, string $courierName, string $trackingNumber): OnlineOrder`** (WF-9):
- Preconditions: order `transfers_received`; payment status ∈ {advance_received, cod_pending, unpaid→blocked? — WF-9 precondition says advance_received or cod_pending; an unpaid order must NOT dispatch: enforce payment_method recorded ⇒ payment status matches (advance ⇒ advance_received; cod ⇒ cod_pending); unpaid advance-order dispatch rejected with a named rule (decision documented — protects the COD-reconciliation invariant)}.
  **Implementation decision (Session 4.6, rule 2 amendment):** the unpaid-ADVANCE rejection is enforced exactly as specified (the named rule; advance dispatches only from `advance_received`). The "cod ⇒ cod_pending" half is satisfied from Session 4.7 onward (markCodPending is established at CONFIRMATION — §4.7 + Appendix B-3), but 4.6 must not gate dispatch on a status 4.7 has not started maintaining — so a COD order also dispatches from `unpaid` (the normal COD flow: the courier collects the money at the door). Dispatch never auto-derives payment status (WF-9: payment status "remains") — the independence matrix is asserted by test. Documented in the service docblock (Session 4.6 section) and proven by two named tests (unpaid-COD dispatch keeps `unpaid`; cod_pending dispatch keeps `cod_pending`).
- ONE transaction; per item garment (all currently `available` at the online channel): `lockForUpdate` ascending-id, re-validate, `record('sale', context: reference_type 'online_order', reference_id order id)` → garment `sold`; item → `courier_dispatched`.
- Order → `courier_dispatched`; `courier_name`/`courier_tracking_number` (free-text, ADR-011) + `courier_dispatched_at` stored; audit `online_order.dispatch` inside transaction; `OnlineOrderDispatched` after commit.
- **Movement-type proof (§3.6 decision 3):** the state machine already maps `sale` from `available`; NO new type; `InventoryMovementValidationTest`-style assertions here prove the online dispatch writes a standard `sale` movement with `reference_type='online_order'` and that the R2 unknown-type guard stays intact.
- Free-text length limits + trim validation (courier name/tracking, 100 chars per docs/03).

**2. `markDelivered(OnlineOrder $order, User $staff): OnlineOrder`:** `courier_dispatched` → `delivered`, `delivered_at`; COD orders stay `cod_pending` (settlement is WF-16/4.8); advance orders stay `advance_received`; audit `online_order.deliver`. Payment and order status independence is asserted here (the 4.7 matrix contract).

**3. Cancel-after-dispatch (`cancelDispatchedOrder`):** `courier_dispatched` (NOT delivered) → order `refund_pending` (or `cancelled` per payment method: advance ⇒ `refund_pending`; the exact mapping documented), payment_status → `refunded`/`partially_refunded` is Phase 5's job — Phase 4 records only the order-level transition + audit + `@deferred(Phase 5)` for garment routing (WF-10 online path). Garments stay `sold` (no movement). Delivered orders: NOT cancellable (returns, Phase 5). All tested.

**4. Dispatch slip (`resources/views/online/dispatch-slip/`):** printable slip per order (80mm + A4, Phase 3 print transport): order number, customer name/phone/address, item list (product/size/barcode), total, COD amount when COD ("Collect Tk X"), courier + tracking, signature line. **No tax/VAT line** (ADR-010 — same test assertion as 3.5); no purchase_cost. Reprint allowed.

**5. UI wiring:** Dispatch action on the order view (visible at `transfers_received`); courier fields validated; Mark-delivered action; Cancel-dispatched action with confirmation modal; Print-slip button.

**6. Consistency + feature tests:**
- `tests/Feature/Online/OnlineOrderDispatchTest.php`: happy dispatch — garments `sold`, `sale` movements with `reference_type='online_order'`, projection/ledger agree; unpaid-advance dispatch blocked; COD dispatch keeps `cod_pending`; delivery transition + independence matrix; slip renders (all formats, no VAT strings, no cost); permission matrix (online_team/supervisor/admin 200; others 403); double-dispatch blocked; dispatching an order with a garment no longer `available` at online channel (raced) → named-item failure, atomic rollback, zero sold garments.
- `tests/Feature/Inventory/ProjectionConsistencyTest.php` extension: the battery adds an online-order dispatch case — after dispatch, the three-way agreement (browser / projection / ledger) still holds exactly (the new sale path cannot drift the projection).
- `tests/Concurrency/OnlineOrderConcurrencyTest.php` addition: dispatch racing a (theoretical) competing write on the same garment → lock discipline holds; ascending-id proof for multi-item dispatch.

### Acceptance criteria — Session 4.6
- [x] Dispatch marks garments sold ONLY via `record()` under the ADR-020 convention — `GarmentWriterGuardTest` stays green (no allow-list growth) — order row locked + re-verified inside ONE transaction, garments locked ascending-id, post-lock re-validation (e873caf; `OnlineOrderDispatchTest`, `GarmentWriterGuardTest` in the 1100-test run).
- [x] No new movement type introduced; `sale` movement carries `reference_type='online_order'` (tested); R2 guard untouched (`InventoryMovement::TYPE_SALE` from `available` — the same mapping POS uses; asserted per garment in the happy-path test).
- [x] Unpaid orders cannot dispatch (rule tested); payment/order status independence asserted — unpaid-ADVANCE rejected with the named rule (zero side effects proven); unpaid-COD dispatches (the rule-2 amendment above) and NEVER auto-derives payment status (cod `unpaid` stays `unpaid`, `cod_pending` stays `cod_pending`; advance `advance_received` stays through dispatch AND delivery).
- [x] Cancel-after-dispatch boundary: order-level only, Phase 5 deferral documented, zero garment mutation (test) — advance ⇒ `refund_pending`, cod ⇒ `cancelled`; garments stay sold with zero new movements; items keep `courier_dispatched`; delivered orders rejected with the Phase 5 pointer.
- [x] Dispatch slip: both formats, no tax line, no cost (ADR-010 tests) — COD slip carries the "Collect Tk X" line + courier/tracking/signature; reprint allowed; blocked pre-dispatch (redirect).
- [x] R3 consistency battery extended and green with the online-dispatch case — the full WF-8→WF-9 chain inside `ProjectionConsistencyTest`: three-way agreement exact, `reconcile()` zero drift, sold garments leave the tracked buckets.
- [x] Atomicity + contention: raced dispatch fails cleanly, ascending-id locks (tests) — competitor holds the garment row lock → dispatch genuinely blocks (55P03) → committed competitor wins → retry fails with the NAMED item and zero partial dispatch state; multi-item dispatch locks ascending regardless of item order.
- [x] Full suite green on fresh PostgreSQL + Pint clean; numbers recorded — **1072/3,619 → 1100/3,870, exit 0, 180.8s** on fresh-migrated `nondon_test` (PostgreSQL 16.4); Pint 299 files PASS; `route:list` verified (slip route registered).
- [x] Committed AND pushed (`feat(online): courier dispatch, delivery confirmation & cancel-after-dispatch`).

**Session notes (4.6):** (1) The dispatch payment precondition landed with a rule-2 amendment (documented at the deliverable above + the service docblock): unpaid-ADVANCE rejected exactly as specified; COD dispatches from `unpaid` until 4.7 starts establishing `cod_pending` at confirmation — dispatching an unpaid COD order IS the normal COD flow, and payment status is never auto-derived (two named tests). (2) WF-9 lifecycle authorization: dispatch/deliver/cancel-after-dispatch all gated by `online.order.dispatch` via the policy's dispatch() (the §3.5 matrix row "Dispatch to courier": online_team/supervisor/admin); the pre-dispatch cancel stays under `online.order.cancel` — documented on the policy. (3) Delivery mirrors items courier_dispatched → delivered (the docs/03 item lifecycle); cancel-after-dispatch deliberately leaves items at `courier_dispatched` (no enum extension without an ADR — the §4.3 precedent). (4) markDelivered/cancelDispatchedOrder fire no domain events — the plan names only `OnlineOrderDispatched`; both are audited with explicit actor attribution. (5) The slip gate is the dispatch TIMESTAMP (not a status list): every post-dispatch state (incl. cancel-after-dispatch outcomes) keeps its slip for reference; pre-dispatch cancellations never gained courier fields and redirect. (6) ADR-020/ADR-006/ADR-011/ADR-010 all cited from code docblocks; no ADR needed — no architectural decision beyond the documented precondition amendment. Next session: 4.7 (payment tracking — the replay criterion).

---

## Session 4.7: Online Payments — Advance / COD Tracking (Idempotent Manual Recording)

**Goal:** Implement the payment-status lifecycle independent of the order-status lifecycle (an explicit roadmap task): record advance payments (full-advance only, bKash/Nagad/bank reference), auto-establish `cod_pending` on COD orders, guard every transition's direction, and make manual recording double-submit-safe (the Phase 4 equivalent of callback idempotency — docs/18 item 3). Wire the recording UI into the order view.

**Estimated time:** 2-3 hours

### Prerequisites
- Session 4.1 (columns created); docs/18 item 3 decisions.

### Deliverables

**1. `OnlinePaymentService`** (`app/Modules/Online/Services/OnlinePaymentService.php`):
- `recordAdvance(OnlineOrder $order, User $actor, string $method, string $reference): OnlineOrder` — only from `unpaid`; only for `payment_method = 'advance'`; **full amount recorded automatically** (`advance_amount` already = total, rule 22); stores `advance_payment_method/reference/advance_received_at`; `payment_status → advance_received`.
  - **Idempotency/double-submit safety:** takes `lockForUpdate` on the order row; a second recording (same or different reference) is rejected by the state guard with zero side effects; PLUS a partial unique index on the order (one advance record per order — DB-level backstop; the state guard alone is application logic, and docs/16 §R5 item 3 explicitly requires more than that). Test fires the identical recording twice → exactly one state change, one audit row (the replay test — roadmap exit criterion, adapted to manual recording per docs/18).
  - **Implementation decision (Session 4.7, rule 2 amendment):** the evidence columns live ON the order row (docs/03 §3.8 — created in 4.1's migration), so "one advance record per order" is structural (one row, one evidence set) — the plan's "partial unique index on the order" phrasing assumed a separate payments table. The binding requirement from docs/16 §R5 item 3 ("unique constraint or idempotency key on the callback reference — application logic alone is not acceptable") is delivered by migration 000073 as (a) the **reference partial unique index** `online_orders_advance_reference_unique` on `(advance_payment_method, advance_payment_reference)` — one money movement recordable exactly once across the WHOLE table; the same-order replay is caught by the row-locked state guard first (clean ValidationException), the cross-order double-application (invisible to any per-order guard) by the index alone — and (b) the **evidence-completeness CHECK** `online_orders_advance_payment_check`: `advance_received` is only committable on an advance order WITH the complete evidence triple, a COD order can never carry advance evidence, `cod_pending`/`cod_settled` are COD-only. Phase 5 refund states RETAIN the evidence (the historical payment record) — the constraint is deliberately one-directional and never demands `advance_received` when evidence exists. The future gateway webhook (Appendix B-4) inherits the reference-index guarantee for gateway transaction references. Documented on the service docblock + migration docblock; proven by three named tests (half-written write rejected by the CHECK, cross-order bypass rejected by the index, service names the duplicate order cleanly).
- `markCodPending(OnlineOrder $order): OnlineOrder` — set at confirmation for `payment_method = 'cod'` (or lazily at dispatch — decision: at CONFIRM, so dispatch's payment precondition in 4.6 is checkable early; documented).
- Transition map (the only legal paths): `unpaid → advance_received` (advance); `cod_pending → cod_settled` (4.8 settlement); `advance_received → refunded/partially_refunded` (Phase 5 — NOT implemented, guard rejects attempts, `@deferred(Phase 5)`); `cod_settled` terminal. Illegal transitions rejected with the current status named. Payment status NEVER auto-derives from order status; order status never derives from payment status except the two documented gates (dispatch precondition 4.6; delivery independence).
- Audit `online.payment.record` with actor + reference (PII-safe: reference stored, not logged in full if gateway-sensitive — record as-is, it is staff-entered).

**2. UI:** payment card on `OnlineOrderView`: advance orders — "Record advance payment" (method dropdown bKash/Nagad/bank, reference input) visible to online_team/supervisor/admin when `unpaid`; after recording, shows method/reference/timestamp; COD orders — "COD pending — settles via courier settlement" hint (4.8 wires settlement visibility).

**3. Tests (`tests/Feature/Online/OnlinePaymentTest.php`):**
- Advance happy path: unpaid → advance_received; method/reference/timestamp persisted; audit row with actor.
- **Replay/double-submit: identical recording twice → second rejected, exactly one state change, one audit row (roadmap exit criterion).**
- Partial advance rejected (amount fixed to total — rule 22); advance recording on a COD order rejected; recording on an already-`advance_received` order rejected (named status).
- Transition map: every illegal transition attempt rejected (matrix test); `refunded` transitions blocked with the Phase 5 pointer.
- Independence matrix: order status changes (confirm/dispatch/deliver) do NOT touch payment status and vice versa — asserted pairwise.
- Permission: online_team/supervisor/admin 200; supervisor/salesperson 403.
- Concurrency: two simultaneous `recordAdvance` on separate connections → exactly one wins (row-lock proof on `ConcurrencyTestCase`).

### Acceptance criteria — Session 4.7
- [x] Payment lifecycle independent of order lifecycle (matrix-tested both directions) — dispatch/deliver never touch payment status (cod_pending and advance_received ride through unchanged; the legacy-unpaid COD reaches delivered with payment still unpaid); recording never moves the order status (pending_confirmation AND transfers_pending both asserted); confirmation touches payment only through the DOCUMENTED cod_pending establishment (COD orders — Appendix B-3) and never touches advance orders (`OnlinePaymentTest` independence describe + the 4.6 dispatch tests).
- [x] Full-advance-only enforced; COD auto-pending at confirmation — no amount parameter exists on recordAdvance (a partial record is not expressible); advance_amount asserted unchanged == total; confirmOrder establishes cod_pending for COD orders inside the confirm transaction (audited, savepoint — rolled-back confirmations discard it, proven by post-establishment failure injection).
- [x] Idempotent recording: state guard + row lock + DB backstop; identical replay → one effect (test = the Phase 4 "callback replay" criterion) — the replay test asserts the second recording rejected naming the status, exactly one state change, one audit row; the two-connection race (Test G) proves the serialization is a REAL row lock: in-flight recording holds the lock → 55P03 → committed competitor wins → retry loses cleanly; migration 000073's reference partial unique index + evidence CHECK proven by raw-SQL tests (half-written write 23514; cross-order double-application 23505; the service names the duplicate order cleanly before the index has to fire).
- [x] Illegal transitions rejected with named status; Phase 5 refund transitions guarded, not implemented (`@deferred`) — the transition-map matrix: recording from advance_received/refunded/partially_refunded rejected with the current status named (refund-family rejections carry the Phase 5 pointer); markCodPending COD-only + from-unpaid-only (cod_settled rejected by name).
- [x] Permission matrix enforced (test) — online_team / online_supervisor / main_branch_admin record (service + UI); branch_supervisor / salesperson AuthorizationException with zero side effects (the §3.5 "Record advance payment" row; token choice documented on the policy: online.order.confirm — every online.order.* token carries the identical role set).
- [x] Full suite green on fresh PostgreSQL + Pint clean; numbers recorded — **1100/3,870 → 1125/4,020, exit 0, 186.6s** on fresh-migrated `nondon_test` (PostgreSQL 16); Pint 302 files PASS; routes unchanged (no route:list delta).
- [x] Committed AND pushed (`feat(online): advance/COD payment tracking with idempotent recording`).

**Session notes (4.7):** (1) DB-backstop realization (rule-2 amendment, documented at the deliverable above in the feature commit): the evidence columns live on the order row, so the plan's "partial unique index on the order" was realized as the reference-idempotency-key index + the evidence-completeness CHECK — the binding docs/16 §R5 item 3 wording ("unique constraint or idempotency key on the callback reference") delivered literally; the Appendix B-4 webhook contract inherits the index for gateway references. (2) markCodPending runs inside confirmOrder's transaction as a SAVEPOINT and re-assigns the returned instance — confirmOrder returns the settled cod_pending state (the service's settled-state contract); its audit (online.payment.cod_pending) is a separate, deliberately distinct row from online_order.confirm — the payment trail must be independently readable (the lifecycles are independent). (3) markCodPending has NO policy gate and NO route: it is a lifecycle establishment (the confirming actor's authorization happened at the confirm level — the ADR-021 composite-action pattern), idempotent for self-heal re-runs. (4) The 4.6 fixtures upgraded, not weakened: the four advance pre-sets became the REAL recordAdvance path (advancePaidOrder) and the unpaid-COD dispatch test's premise became the documented legacy-row simulation (preset + justification comment) — the no-auto-derivation invariant each test protects is unchanged; test COUNT rose (+25, none removed). (5) recordAdvance's reference is validated (mandatory, ≤100, method ∈ bkash/nagad/bank, trimmed/lowercased) and pre-checked cross-order BEFORE the lock for a clean named rejection — the index remains the raced-window backstop. (6) The REPLAY test + Test G together are the roadmap's "payment callback replay test green" exit criterion — adapted to manual recording per docs/18 §3.1 and asserted BOTH sequentially (state guard) and under true two-connection contention (row lock). No ADR needed: no architectural decision beyond the documented rule-2 realization of the already-decided gate design (docs/18 §3.1). Next session: 4.8 (courier COD settlement reconciliation — WF-16 + minimal cash posting, the Phase 6 hand-off boundary; must add the courier_settlement_lines indexes per the docs/18 §5.1 finding).

---

## Session 4.8: Courier — COD Settlement Reconciliation (WF-16) & Minimal Cash Posting

**Goal:** Implement the courier settlement workflow: settlement entry with line-by-line matching against online orders (matched/unmatched/short/excess/duplicate), the confirm transaction (matched orders → `cod_settled`, online cash account credited, `courier_settlement` cash transaction), unmatched/disputed lines preserved, and the minimal cash-account footprint documented as the Phase 6 hand-off. Online supervisor + admin only.

**Estimated time:** 3-4 hours

### Prerequisites
- Sessions 4.6–4.7 complete (dispatched COD orders exist to settle).

### Deliverables

**1. Migrations:** `courier_settlements` / `courier_settlement_lines` per docs/03 §3.11 exactly (enums, FKs); `settlement_number` via a `CourierSettlementNumberService` (`CS-YY-NNNNN`, advisory offset 9000004 — recorded in the commit + §3.4 note). **Minimal cash footprint (§3.6 decision 5):** `cash_accounts` + `cash_transactions` per docs/03 §3.13 — created here with ONLY the columns WF-16 needs; seed the online-channel `cash_accounts` row (type online) in `BranchSeeder`-adjacent seeding; `@deferred(Phase 6)` docblocks on the unused cash surface; hand-off note in docs/11 Phase 6 verified/updated.
  - **Landed (Session 4.8):** migrations 000080 (`cash_accounts`, minimal — the `user_id`/salesperson-account surface deliberately absent until Phase 6 needs it), 000081 (`cash_transactions`, the full docs/03 type CHECK vocabulary so Phase 6 never alters a CHECK), 000082 (`courier_settlements`), 000083 (`courier_settlement_lines` with the **docs/18 §5.1 finding resolved**: `idx_settlement_lines_order` + `idx_settlement_lines_tracking_ref` PLUS the race backstop `courier_settlement_lines_order_claim_unique` — the partial unique claim index, one claiming line per order across the whole table). The online-channel account is seeded by `BranchSeeder` (`firstOrCreate`, idempotent).

**2. `CourierSettlementService`** (`app/Modules/Courier/Services/CourierSettlementService.php`):
- `createSettlement(array $header, array $lines, User $supervisor): CourierSettlement` — header (date, totals, notes); line matching per WF-16 step 3: match by tracking ref **or order number** (ADR-011: text matching, not courier reference) against orders in `cod_pending`/`courier_dispatched`/`delivered` with `payment_method = 'cod'`; classify each line: `matched` (order found, cod_collected == order total), `short` (< total), `excess` (> total), `unmatched` (no order), `duplicate` (order already in a PRIOR settlement — checked inside the transaction, the race-safe way: claim per order with a partial unique index on `courier_settlement_lines.online_order_id WHERE match_status IN ('matched','short','excess')` — one settlement claim per order, DB-backed).
- `confirmSettlement(CourierSettlement $s, User $supervisor): CourierSettlement` — ONE transaction: persist settlement + lines; for each matched (and short — decision: `short` STILL settles the collected amount and flags the shortfall; order → `cod_settled` with the shortfall recorded on the line for investigation; excess likewise; the invariant "an order settles at most once" holds regardless) → order `payment_status = cod_settled`; credit online cash account `net_amount_received`; `cash_transactions` row (type `courier_settlement`); audit `courier.settlement.reconcile` with full payload (settlement number, per-line statuses, credited amount); `CourierSettlementReconciled` after commit. Unmatched lines persist with `online_order_id NULL` for investigation (admin end-of-day visibility is Phase 9 reporting — `@deferred`).
- Totals integrity: header totals are RECOMPUTED from lines server-side (client-supplied totals never trusted) — mismatch with `net_amount_received` validation per WF-16 (net = collected − charges − fees − deductions).
  - **Implementation decisions (Session 4.8, rule 2 amendments — same commit):** (a) the matchable set "orders in `cod_pending`/`courier_dispatched`/`delivered` with `payment_method = 'cod'`" is implemented as `payment_method='cod'` AND `payment_status='cod_pending'` AND `status IN (courier_dispatched, delivered)` — `cod_pending` is the PAYMENT status (COD orders carry it from confirmation through delivery since 4.7), while `courier_dispatched`/`delivered` are the ORDER statuses: together this is exactly WF-16's precondition "the courier has collected the COD"; a COD order still `transfers_pending` has NOT been collected and is not settleable. A reference that resolves to a REAL order the settlement cannot claim (advance order, not-yet-dispatched COD, cancelled, refund_pending) classifies `unmatched` with the order id dropped (the claim columns are for claimable orders; the reference text stays for investigation). (b) `total_deductions` is the DERIVED balancing residual `Σ collected − Σ charges − Σ fees − Σ line nets` — docs/03 §3.11 defines no per-line deduction column, so per-line deductions are captured by the residual; the statement net must reconcile with the sum of the line nets BEFORE anything is written (named rejection with both figures). (c) **Money-based crediting:** a settlement is NOT required to contain claiming lines — a statement whose lines are all `duplicate`/`unmatched` is still a real statement of remitted money; `net_amount_received` credits (the money physically landed) while the non-claiming lines carry the investigation flags (Appendix B-2 — discrepancy FLAGS, not a settlement veto; the Phase 9 end-of-day review resolves them). Rejecting such statements would force supervisors to hand-edit a courier statement — the opposite of reconciliation. (d) The `duplicate` classification keeps the order id on the line (the investigative record of the double claim) — allowed by the claim index, which restricts uniqueness to the claiming statuses.
- Idempotency: confirming twice rejected (state guard); the unique claim index makes double-settlement of one order impossible even under concurrent confirmations (concurrency test on `ConcurrencyTestCase`).

**3. `CourierSettlementPolicy`** (`courier.settlement.reconcile` — online supervisor + admin ONLY, per seeder).

**4. UI:** `CourierSettlementCreate` (header form + paste/enter lines, live match-status preview, confirm with discrepancy summary), `CourierSettlementList`/`View` (lines with statuses, linked orders, totals; disputed flag). Nav entry for online_supervisor/admin.

**5. Tests (`tests/Feature/Courier/CourierSettlementTest.php`):**
- Happy settlement: 3 matched lines → orders `cod_settled`, cash account credited net, `cash_transactions` row correct, audit payload complete.
- Every match status produced and asserted: matched / unmatched (no order) / short (collected < total → settles + shortfall flagged) / excess / duplicate (second settlement attempt on the same order → `duplicate`, DB index blocks the claim).
- Totals recomputed server-side (forged header totals ignored); net validation (mismatch rejected).
- Idempotent confirm (second confirm rejected); concurrent confirm on the same order across connections → exactly one claim (race test).
- Revenue/cash boundary: dispatch recognized the sale (4.6); settlement moves CASH only — no second `sale` movement, no garment change (assertion).
- Permission matrix: online_supervisor/admin 200; online_team/branch_supervisor/salesperson 403.
- Fiscal-year: settlement number uses current FY; closed FY rejects.
- Cash hand-off guard: settlement path touches ONLY `courier_settlement`-type transactions (a query-level assertion that no other cash types were written — Phase 6 boundary respected).

### Acceptance criteria — Session 4.8
- [x] WF-16 line matching with all five statuses implemented and tested (incl. duplicate claim under concurrency) — `CourierSettlementTest` match-status describe: matched (by tracking ref AND by order number, case-insensitive), unmatched (unknown ref — line persists with NULL order id, never lost; AND the rule-2 amendment: refs resolving to unclaimable orders — not-yet-dispatched COD, advance order — drop the order id), short (collected < total → still settles, the shortfall is the line-level investigative record), excess (settles, surplus flagged), duplicate (a PRIOR settlement keeps the order id on the duplicate line; two lines of ONE input; the raw-SQL bypass write hits the claim index → 23505) — and the duplicate claim under real contention is `CourierSettlementConcurrencyTest` Test A.
- [x] Settlement confirm is atomic; orders settle at most once (state guard + DB unique claim — both tested) — `createSettlement` writes NOTHING (asserted: zero rows before confirm); `confirmSettlement` is ONE transaction (header + lines + order flips + cash credit + audit — a mid-flight failure leaves nothing); confirm-twice rejected by the state guard naming the settlement (exactly-once, zero second credit/audit); claimed orders locked ascending-id with EVERY state rule re-verified under the lock (a stale preview rejects the whole settlement with zero side effects); `courier_settlement_lines_order_claim_unique` (partial unique, claiming statuses only) is the DB backstop — proven directly by a raw-SQL 23505 AND by the two-connection race (in-flight settlement holds the ORDER row lock → 55P03 → committed winner → retry loses cleanly: exactly one claim, one credit, one audit row).
- [x] Online cash account credited; `courier_settlement` cash transaction written; cash surface otherwise untouched (Phase 6 boundary assertion) — the account row is locked, `current_balance` incremented by the net with `balance_after` computed under the lock; ONE `courier_settlement`-type ledger row per settlement (amount +net, reference → the settlement, explicit performer); the hand-off guard test asserts NO cash transaction of ANY other type exists after the whole flow (rejected statements leave zero rows); Test B proves concurrent credits serialize on the account row lock — balance_after exact, the fast-read mirror never drifts from its ledger.
- [x] Shortfall/excess preserved for investigation; unmatched lines never lost — short/excess lines persist with the collected amount + the linked order (the View screen's Short/Over column derives the discrepancy); unmatched lines persist with `online_order_id` NULL + the reference text; duplicate lines keep the order id; the List's disputed flag + the View's investigation count surface them (admin end-of-day consolidated report is Phase 9 — `@deferred(Phase 9)`).
- [x] Permission matrix (online supervisor + admin only) tested — service level: online_supervisor/main_branch_admin granted, online_team/branch_supervisor/salesperson AuthorizationException with zero side effects; route level: list/create 200 vs 403 per role; the settlement VIEW 403s a refused role (no data leak) and 200s the admin.
- [x] `CS-YY-NNNNN` advisory-lock numbering; closed FY blocked — `CourierSettlementNumberService` (offset 9000004, the §3.4-reserved offset) with sequential serials asserted (…00001 → …00002 from the active FY's prefix); closing the FY rejects the confirm with zero writes (number generation is inside the transaction — a rejected confirm consumes no serial).
- [x] Full suite green on fresh PostgreSQL + Pint clean; numbers recorded — **1125/4,020 → 1150/4,175, exit 0, 194.99s** on fresh-migrated `nondon_test` (PostgreSQL 16); Pint 320 files PASS; routes verified (`courier.settlements.*` registered, policy-gated).
- [x] Committed AND pushed (`feat(courier): COD settlement reconciliation with minimal cash posting`).

**Session notes (4.8):** (1) Rule-2 amendments recorded in the deliverables above (same commit): the matchable set (cod_pending is the PAYMENT status; courier_dispatched/delivered the ORDER statuses — WF-16's "courier has collected" precondition; refs resolving to unclaimable orders classify unmatched with the order id dropped), `total_deductions` as the derived residual (docs/03 §3.11 has no per-line deduction column), money-based crediting (a settlement need not contain claiming lines — a duplicate/unmatched-only statement still credits its real net: discrepancies are FLAGS for the Phase 9 review, not a settlement veto; rejecting such statements would force supervisors to hand-edit a courier statement), duplicate lines keep the order id as the investigative record. (2) The docs/18 §5.1 finding is RESOLVED: the two settlement-matching indexes (`idx_settlement_lines_order`, `idx_settlement_lines_tracking_ref`) landed in migration 000083 with the schema — PLUS the claim index `courier_settlement_lines_order_claim_unique` (the §4.8 deliverable 2's race-safe claim), asserted by a schema test (names + the partial WHERE clause). (3) The minimal cash surface is deliberately minimal: `cash_accounts` accepts ONLY 'online_channel' until Phase 6 adds its account kinds (the CHECK grows with the first real need — never speculatively); `cash_transactions` carries the FULL docs/03 type CHECK vocabulary so Phase 6 never alters a CHECK; the BranchSeeder seeds the online-channel account (firstOrCreate, idempotent across re-seeds). (4) The settlement's idempotency split mirrors 4.7's: the policy owns the token (courier.settlement.reconcile), the service owns the state machine re-verified under the locks (the 4.3 TOCTOU split); the confirm-twice guard keys on the persisted settlement (createSettlement is PURE — a settlement exists only after its one confirm). (5) The race tests follow the established two-connection harness shape (in-flight competitor holds the lock → 55P03 → committed winner → clean retry) for BOTH the order-row claim race AND the account-credit serialization — the in-flight sims mirror the real transaction's writes (flip + claiming line + ledger + balance + audit), so the exactly-once assertions stay honest. (6) No ADR needed: the settlement is composed of already-decided patterns (ADR-020 lock discipline, ADR-021 authorization delegation, the §3.6 decision 5 cash boundary, §3.6 decision 10 revenue/cash split); the rule-2 amendments above are plan-reality reconciliations, not architecture changes. Next session: 4.9 (Phase 4 integration & hardening — the final session).

---

## Session 4.9: Phase 4 Integration & Hardening

**Goal:** End-to-end integration proving the full Phase 4 vertical: WF-8 → WF-9 → WF-16 across multiple source branches, the 5-role permission matrix for every Phase 4 route, the contention suite, audit completeness, sensitive-data safety, ADR-018 date rules, performance targets, and documentation closure (roadmap status, tracker, ADR cross-refs). Mirrors `Phase3IntegrationTest`.

**Estimated time:** 3-4 hours

### Prerequisites
- Sessions 4.1–4.8 all complete.

### Deliverables

**1. `tests/Feature/Phase4IntegrationTest.php`** (`describe` blocks, Phase 3 seeding conventions):
1. **Full WF-8 lifecycle E2E:** create (recommended branches) → confirm (2+ source branches, N transfer requests) → per-branch approve/dispatch → online receive (items sync) → gate opens → dispatch to courier (COD order) → deliver → settlement (matched) → `cod_settled` + cash credited. Every movement, audit, and status asserted along the way.
2. **Advance-payment lifecycle E2E:** create advance order → record advance (replay-proof) → confirm → dispatch (precondition satisfied) → deliver.
3. **Cancellation matrix E2E:** cancel at each pre-dispatch state incl. mixed `transfers_pending`; blocked at `courier_dispatched` with the Phase 5 pointer; manual release path with ownership negative-test.
4. **Contention suite consolidation:** assert `OnlineOrderConcurrencyTest` + `TransferConcurrencyTest` all green (named), plus one NEW cross-module case: POS sale vs online confirmation vs physical transfer all racing ONE garment on three connections — exactly one winner, ledger/projection consistent after.
5. **Permission matrix — all 5 roles × every Phase 4 route** (create/confirm/cancel/dispatch/deliver/release/payment/settlement/list/view): 200/403 asserted per role; online team scoping verified (cannot see/settle what they must not).
6. **Audit completeness:** `online_order.create/confirm/cancel/dispatch/deliver`, `online.payment.record`, `online.reservation.release`, `courier.settlement.reconcile`, plus every movement type used — correct categories (`online`, `courier`, `inventory`, `transfers`), actor attribution, rollback-leaves-no-audit.
7. **Sensitive data:** `purchase_cost`/supplier absent across ALL Phase 4 views/responses for non-admin (incl. dispatch slip + settlement screens); admin-positive `withPurchaseCost()` unaffected.
8. **ADR-018:** online order list + settlement list date pinning for non-admins; single-order lookup any date.
9. **Fiscal-year boundary:** ORD-/CS- serials in current FY; closed FY blocks confirm/dispatch/settle.
10. **Performance:** order list < 200ms (query-count bound), order confirm transaction < 500ms on seeded data (doc 06 targets), settlement confirm query-count bounded (no per-line N+1).
11. **Documentation closure:** docs/11 Phase 4 status updated; Progress Tracker finalized with commit hashes; ADR cross-refs verified (ADR-006/008/011/020 all cited from code docblocks).

**2. `./vendor/bin/pint`** clean; full suite green on fresh PostgreSQL (record the final counts in the commit message); `php artisan route:list` verified.

**3. Roadmap + tracker updates** (`docs/11` Phase 4 → implementation complete; this file's tracker; docs/16 R5 marked delivered via docs/18 + 4.0).

### Acceptance criteria — Session 4.9
- [x] All `describe` blocks green — full lifecycle, both payment paths, cancellation matrix, cross-module three-way contention.
- [x] 5-role permission matrix complete for every Phase 4 route (no untested route).
- [x] Audit completeness incl. rollback atomicity; sensitive-data sweep clean across all screens.
- [x] Performance assertions recorded (query-count bounded, no N+1).
- [x] Docs closure: roadmap, tracker, ADR cross-refs all consistent.
- [x] Full suite green on fresh PostgreSQL + Pint clean; final numbers in the commit message.
- [x] Committed AND pushed (`test(phase-4): integration & hardening — full lifecycle, permissions, audit`).

**Session notes (4.9):** (1) Rule-2 amendment — the REAL three-connection contention race lives in `tests/Concurrency/CrossModuleContentionTest.php` (POS sale vs online confirmation vs physical transfer, three PDO sessions, mirrored full sale write set, 55P03 ×2 + exactly-one-winner + zero-drift): the RefreshDatabase outer transaction hides committed fixtures from any second connection, so genuine multi-connection contention can only run on the ConcurrencyTestCase harness — the same constraint that moved 4.1's number-generation race there (§4.1). The Feature file carries the deterministic exactly-one-winner case through the REAL services plus the mechanical registry assertion that both named contention suites keep their exit-criteria cases. (2) Rule-2 amendment — the fiscal-year gate binds the SERIAL-CONSUMING transactions (confirm — TR serials; settlement confirm — CS serial); dispatch/deliver are serial-free lifecycle continuations and are NOT FY-gated, consistent with Phase 3's transfer dispatch/receive. §4.9 deliverable 9's "closed FY blocks … dispatch" is corrected by this note (same commit). (3) The performance N+1 detector measures SELECT-flatness (the claimed orders lock in ONE batched `whereIn` at any line count — a per-line read N+1 would add ≥1 select per extra line); measured baseline recorded in the test: 3-line settlement confirm = 29 queries / 13 selects. Wall-clock bounds (list < 200ms steady-state after a warm-up render, confirm < 500ms) carry the docs/06 targets on seeded data. (4) The suite run uses `php -d memory_limit=512M` (the grown suite exceeds the 128M CLI default in this environment — a runner configuration note, not a code change). (5) The sensitive-data sweep covers every Phase 4 screen reachable by non-admins (online team: order list/create/view/slip ×2 formats + the JSON store payload keys; online supervisor: additionally all three settlement screens) with a poisoned cost value and an isolated supplier name; the admin `withPurchaseCost()` escape hatch is asserted unaffected (plain serialization still hides the cost). (6) Audit completeness asserts the full action set with categories and actor attribution (the model-trait audits attribute the AUTH user — the test acts as the actor; the action audits carry explicit payloads), every movement type Phase 4 uses in exact order (reservation → transfer_dispatch → transfer_receive → sale), and rollback atomicity for BOTH the failed confirmation (POS-vanished garment) and the rejected settlement (confirm-twice guard). Next phase: Phase 5 (Returns & Refunds) per docs/11.

---

## Appendix A — Reference Documents

| # | Document | Phase 4 relevance |
|---|---|---|
| 01 | Business Requirements | Online order rules (full advance only — rule 22; customer phone mandatory; online team/supervisor authorities §roles table). |
| 02 | Architecture | Module conventions; webhooks explicitly future; queue driver (ADR-016) for listeners. |
| 03 | Database Design | `online_orders`/`online_order_items` §3.8; `courier_settlements`/`courier_settlement_lines` §3.11; `cash_accounts`/`cash_transactions` §3.13; `transfer_requests.online_order_id` note §3.7. |
| 04 | Inventory Workflow | WF-8 (multi-branch sourcing), WF-9 (courier dispatch + delivery), WF-7 (receiving — shortage at online channel), WF-16 (COD settlement). |
| 05 | Security Design | Permission tokens `online.*`/`courier.*`; permission matrix; branch/channel scoping; sensitive-data always-hidden list. |
| 06 | Performance Strategy | Targets for new screens (< 200ms lists, < 500ms transactions); index plan (`idx_online_orders_status/customer`); no caching of real-time stock. |
| 07 | API Documentation | Contract shapes for future API — referenced, not built (Livewire-first). |
| 08 | Testing Strategy | Pest conventions; concurrency pattern; acceptance criteria method. |
| 10 | Architecture Decisions | **ADR-006** (transfer-based fulfillment), **ADR-008** (no auto expiry — manual release), **ADR-011** (courier free-text), **ADR-016** (queue driver), **ADR-017/007** (RBAC + branch scope), **ADR-018** (date restrictions), **ADR-020** (garment row-locking convention), docs/16 §R5 (the gate), docs/18 (the gate's evidence). |
| 16 | Remediation Plan | R5 checklist = Session 4.0; deferred-work anchors this phase must respect (projection migration = Phase 7; movement-type registration rule; CI = Phase 10). |

## Appendix B — Open Points Carried Into Implementation

1. **Item status on cancelled-before-confirm orders:** items stay `pending` under a cancelled order (docs/03 item enum has no `cancelled` value; changing the enum would need an ADR — avoided deliberately; the ORDER status carries the cancellation).
2. **`short`/`excess` settlement semantics:** collected amount settles, order becomes `cod_settled`, discrepancy lives on the settlement line for investigation — chosen over blocking settlement on mismatch (WF-16 requires the discrepancy FLAGS, not a settlement veto; admin reviews via reporting in Phase 9).
3. **COD pending timing:** set at confirmation (not dispatch) so the dispatch precondition (4.6) is checkable early and the payment lifecycle starts as early as the data allows.
4. **Future webhook extension point:** when a gateway is introduced, `OnlinePaymentService` gains a `handleGatewayCallback(reference, idempotencyKey)` behind the same state machine + a gateway-reference unique index — the 4.7 structure is built to accept this without rework (docblock in 4.7 points here).
5. **`online_order_items.source_branch_id` NOT NULL** is satisfied by storing the system recommendation at creation; the write-time truth is re-validated at confirmation (recommendation ≠ commitment).

---

**End of Phase 4 Session Breakdown.** Implementation begins with **Session 4.0 (the gate)** once this plan is approved — and NOT before docs/18 is delivered. Each session is committed and pushed separately; the Progress Tracker at the top is updated with each commit hash; §2's execution rules apply to every session without exception.
