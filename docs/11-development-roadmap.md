# Development Roadmap
## Nondon — Multi-Branch Women's Dress Retail & Wholesale ERP

**Project:** Nondon
**Version:** 1.0
**Date:** 24 November 2026
**Status:** Design document — pending approval

---

## 1. Roadmap Overview

### 1.1 Approach

The system is developed in **phased modules**, with each phase building on the previous one. The core inventory and identity foundation is built first, followed by operational modules (purchasing, transfers, sales), then financial modules (cash, expenses, payments), then reporting and optimization.

### 1.2 Phase summary

| Phase | Duration (estimated) | Modules | Goal |
|---|---|---|---|
| Phase 0 | 1-2 weeks | Project setup | Laravel project, modules, database, auth |
| Phase 1 | 3-4 weeks | Foundation | Identity, Organization, Catalog, Inventory core |
| Phase 2 | 3-4 weeks | Purchasing & Inventory | Purchasing, goods receiving, barcode generation |
| Phase 3 | 4-5 weeks | Sales & Transfers | POS, transfers, stock visibility |
| Phase 4 | 3-4 weeks | Online Operations | Online orders, multi-branch sourcing, courier |
| Phase 5 | 3-4 weeks | Returns & Damaged Stock | Returns, exchanges, defective handling |
| Phase 6 | 3-4 weeks | Cash & Finance | Cash management, expenses, supplier payments |
| Phase 7 | 2-3 weeks | Stock Control | Stock counts, discrepancies, adjustments |
| Phase 8 | 2-3 weeks | Offline POS | Offline mode, sync, conflict resolution |
| Phase 9 | 2-3 weeks | Reporting & Notifications | Reports, dashboards, scheduled emails, alerts |
| Phase 10 | 2-3 weeks | Hardening & Deploy | Testing, security review, deployment, training |

**Total estimated duration:** 28-39 weeks (7-10 months)

### 1.3 Dependencies

```
Phase 0 (Setup)
    │
    ▼
Phase 1 (Foundation: Identity, Catalog, Inventory)
    │
    ├──► Phase 2 (Purchasing & Barcode)
    │        │
    │        ▼
    │    Phase 3 (POS & Transfers)
    │        │
    │        ├──► Phase 4 (Online Orders)
    │        │
    │        ├──► Phase 5 (Returns & Damaged)
    │        │
    │        └──► Phase 6 (Cash & Finance)
    │                │
    │                ▼
    │            Phase 7 (Stock Control)
    │                │
    │                ▼
    │            Phase 8 (Offline POS)
    │                │
    │                ▼
    │            Phase 9 (Reporting)
    │                │
    │                ▼
    │            Phase 10 (Hardening)
    │
    └──► (All phases depend on Phase 1)
```

---

## 2. Phase Details

### Phase 0: Project Setup (1-2 weeks)

**Goal:** Initialize the Laravel project with modular structure, database, and authentication.

**Tasks:**
1. Create Laravel project.
2. Configure PostgreSQL database connection.
3. Set up module directory structure (`app/Modules/`).
4. Install and configure Spatie Laravel Permission.
5. Install and configure Livewire, Tailwind CSS, Alpine.js.
6. Set up base layout, navigation, theme.
7. Configure authentication (login, logout, password reset).
8. Set up testing framework (Pest PHP).
9. Configure CI/CD pipeline (GitHub Actions).
10. Set up development environment (Docker or local).

**Deliverables:**
- Working Laravel application with login.
- Module directory structure.
- Database connection configured.
- CI pipeline running tests.

**Exit criteria:**
- User can log in and see a dashboard.
- Tests pass.
- Database migrations run cleanly.

---

### Phase 1: Foundation (3-4 weeks)

**Goal:** Build the core identity, organization, catalog, and inventory foundation.

**Modules:**
- Identity & Access
- Organization (Branches, Fiscal Years, Stock Locations)
- Catalog (Products, Sizes, Prices)
- Inventory (Garments, Movements, Current Stock Projection)
- Audit

**Tasks:**
1. **Identity:**
   - User model with branch assignment.
   - Role and permission management (5 roles).
   - Login security (lockout, attempt logging).
   - Role switching UI.
   - Session management (no auto-logout).

2. **Organization:**
   - Branch management (Main, B1, B2, B3, Online).
   - Fiscal year management (create, close, carry-forward).
   - Stock location management.

3. **Catalog:**
   - Product CRUD (admin only).
   - Product sizes management.
   - Price management (standard + minimum, effective-dated).
   - Product activation/deactivation.

4. **Inventory:**
   - Garment model (internal ID, barcode, serial, status).
   - Inventory movements table (append-only).
   - Current stock projection table.
   - Movement history query.
   - Stock availability query (single branch and cross-branch).

5. **Audit:**
   - Audit log infrastructure.
   - Audit middleware/listeners.
   - Audit log query (admin, supervisor today-only).

**Deliverables:**
- Users, roles, branches, fiscal years, products, prices can be managed.
- Garment records can be created (manually for testing).
- Movement history is tracked.
- Audit logging works for all actions.
- Stock availability can be queried across branches.

**Exit criteria:**
- All Phase 1 tests pass.
- Admin can create users, branches, products, prices.
- Inventory queries return correct results.
- Audit log captures all actions.

---

### Phase 2: Purchasing & Barcode Generation (3-4 weeks)

**Goal:** Enable purchasing, goods receiving, and garment identity generation.

**Modules:**
- Purchasing (Suppliers, Purchases, Goods Receipts)
- Barcode generation and label printing

**Tasks:**
1. **Supplier management** (admin only):
   - CRUD for suppliers.
   - Supplier outstanding balance tracking.

2. **Purchase management** (admin only):
   - Create purchase orders.
   - Add purchase items (product, size, quantity, cost).
   - Confirm purchases.
   - Purchase list and detail views.

3. **Goods receiving:**
   - Receive confirmed purchase.
   - Enter received quantity.
   - System generates garment identities (UUID, barcode, fiscal-year serial).
   - Advisory locking for serial generation.
   - Create goods receipt record.
   - Update purchase status.

4. **Barcode label printing:**
   - Label generation (Code 128 barcode).
   - Label formats: hang tags (50x30mm, 75x50mm), stickers (1"x1.5", 1"x2.625").
   - Printer support: Xprinter XP-420B, G-Printer GP-3120TUC, Rongta RP400H.
   - Print via browser (CSS print media) or ESC/POS/TSCL bridge.

**Deliverables:**
- Suppliers can be managed.
- Purchases can be created, confirmed, received.
- Garments are auto-generated with correct serial format and barcode.
- Barcode labels can be printed.
- Purchase cost is restricted to admin.

**Exit criteria:**
- Full purchasing workflow tested.
- Serial format `YY-NNNNN` generated correctly.
- Barcode labels print on supported printers.
- Purchase cost hidden from non-admin users.

---

### Phase 3: Sales (POS) & Transfers (4-5 weeks)

**Status: Implementation complete** (Sessions 3.1–3.11, see docs/14 — 28 integration tests, full suite green; delivers this phase's deliverables and exit criteria, including the branch-scope hardening and ADR-018 date-restriction verification).

**Hardening: COMPLETE** (Session 3.12 — see docs/14 §3.12 and docs/15). TransferService/SaleService row-lock concurrency safety proven by real PostgreSQL contention tests; movement state machine; audit completeness; five-role sensitive-data coverage; transfer-history date filters; performance optimizations. Final regression: 943 tests / 2,740 assertions, all green on PostgreSQL.

**Remaining risks: triaged** — the five documented limitations from docs/15 §F are accepted as documented limitations where safe; the subset that must be fixed before Phase 4 is scheduled as remediation sessions R1–R5 in docs/16 (garment row-locking convention enforcement, unknown-movement-type rejection, projection/ledger/browser consistency test, `requested_at` index decision record, and the Phase 4 pre-implementation safety review gate).

**Goal:** Enable physical POS sales and inter-branch transfers.

**Modules:**
- Sales (POS)
- Transfers
- Customers

**Tasks:**
1. **Customer management:**
   - Customer creation (phone mandatory, name optional).
   - Customer search by phone.
   - Duplicate detection.
   - Customer history.

2. **POS sales (online mode):**
   - POS interface (Livewire).
   - Barcode scanning and manual search.
   - Cart management (add, remove, replace items).
   - Discount application (minimum price enforcement).
   - Payment collection (multiple methods).
   - Atomic sale completion (transaction + row locking).
   - Receipt printing (thermal 58mm/80mm, A4, no tax line).
   - Completed sale correction (via returns, not cancellation).

3. **Transfers:**
   - Transfer request creation (supervisor only).
   - Implicit garment reservation on request creation.
   - Approval workflow (source supervisor/admin).
   - Dispatch (mark in-transit).
   - Receiving (confirm quantity, record discrepancies).
   - Transfer history.

4. **Stock visibility:**
   - Cross-branch stock view (read-only, no supplier/cost).
   - Reservation count display per branch.

**Deliverables:**
- POS can complete sales with barcode scan, payment, receipt.
- Transfers can be requested, approved, dispatched, received.
- Cross-branch stock is visible.
- Customers are managed with phone-based lookup.

**Exit criteria:**
- POS sale workflow tested end-to-end.
- Concurrent sale test (two users, same garment — one fails).
- Transfer lifecycle tested.
- Receipt prints without tax line.
- Cross-branch stock view works (without supplier info).

---

### Phase 4: Online Orders & Courier (3-4 weeks)

**Status: Implementation complete** (Sessions 4.0–4.9, see docs/17 — 10/10 sessions committed and pushed; delivers this phase's deliverables and exit criteria: the gate (docs/18), the WF-8→WF-9→WF-16 online vertical core + UI with ADR-021/022 decisions, the idempotent payment lifecycle, the WF-16 settlement with the minimal cash hand-off, and the Session 4.9 integration & hardening suite — full suite 1177/4,528 green on fresh PostgreSQL).

**Goal:** Enable online order management with multi-branch sourcing.

**Modules:**
- Online Orders
- Courier Reconciliation

**Session breakdown:** the full phase is split into 10 sessions (4.0–4.9) in `docs/17-phase-4-session-breakdown.md`, with mandatory per-session execution rules (§2 of that document). **Pre-implementation gate (MANDATORY, before Session 4.1 writes code):** execute the Phase 4 Pre-Implementation Safety Review (docs/16 §Session R5, executed as Session 4.0) and deliver docs/18 with all five items evidenced — **DELIVERED 29 November 2026: `docs/18-phase-4-pre-implementation-safety-review.md`, GATE VERDICT PASS (all five items checked and evidenced; decisions recorded: ADR-008 stands / no sweeper; idempotent manual payment recording + webhook contract; settlement-line index plan for Session 4.8). Session 4.1 is cleared to start.** The five items: (1) online order reservations use the ADR-020 garment row-locking convention (same primitive as SaleService/TransferService, proven by real PostgreSQL contention tests), (2) reservations are released on payment failure/expiry with ownership checks — never orphaned, (3) payment callbacks are idempotent — replaying the same callback cannot duplicate a sale or double-deduct stock, (4) any new Phase 4 movement type is registered in `InventoryMovement::TYPES` + `ALLOWED_FROM_STATUSES` with tests, (5) fast-read extension points (projection/index plans) are documented for new read-heavy screens.

**Tasks:**
1. **Online order management:**
   - Order creation (online team).
   - Order confirmation (triggers transfer requests).
   - Multi-branch sourcing (one order, multiple source branches).
   - Transfer tracking per order item.
   - Courier dispatch (free-text courier name + tracking).
   - Delivery confirmation.
   - Order cancellation (before and after dispatch).
   - Manual reservation release.

2. **Online channel stock:**
   - Online channel as transient stock location.
   - Receive transfers from physical branches.
   - Dispatch to customer.

3. **Courier COD reconciliation:**
   - Settlement entry (online supervisor).
   - Line-by-line matching.
   - Discrepancy flags (unmatched, short, excess, duplicate).
   - COD settlement recognizes revenue.

4. **Online payment tracking:**
   - Advance payment recording.
   - COD pending status.
   - Payment status separate from order status.

**Deliverables:**
- Online orders can be created, confirmed, sourced from multiple branches.
- Transfers to online channel work.
- Courier dispatch recorded (free-text).
- COD settlement reconciliation works.
- Online channel cash account tracks settlements.

**Exit criteria:**
- Pre-implementation safety review (docs/16 §R5) completed and delivered as docs/18 — all five items evidenced. **DONE (7f92d0e).**
- Online reservation contention tests green (POS sale vs online reservation; transfer vs online reservation). **DONE (3b0540c — OnlineOrderConcurrencyTest; re-proven 4.9).**
- Payment callback replay test green (identical callback fired twice → exactly one sale, one stock deduction). **DONE (882859a — sequential + real-contention replay proof; re-proven 4.9).**
- Multi-branch online order tested (2+ source branches). **DONE (3b0540c core; 4.9 E2E re-proves the 2-source-branch lifecycle end to end).**
- COD settlement reconciliation tested. **DONE (982d5b1; 4.9 re-proves settlement → cod_settled + cash credit inside the full lifecycle).**
- Order cancellation before and after dispatch tested. **DONE (74ff685 + e873caf; 4.9 cancellation matrix re-proves both boundaries).**
- Manual reservation release tested. **DONE (74ff685; 4.9 re-proves the ownership matrix).**
- Phase 4 integration & hardening complete (docs/17 §4.9). **DONE (ef1b9ae — Phase 4 IMPLEMENTATION COMPLETE, 10/10 sessions).**

**Progress (docs/17 tracker is the authoritative status):** 4.0 GATE PASS (7f92d0e, docs/18). **4.1 COMPLETE** — Online module data model (`online_orders`/`online_order_items` per docs/03 §3.8 with DB CHECK enums + docs/03-named indexes), `OnlineOrderNumberService` (advisory offset 9000003, real two-connection 55P03 contention proof), `OnlineOrderService::createOrder()` (pure document write — zero stock impact test), full-advance-only rule, customer phone resolution (existing/new/merged-duplicate), `OnlineOrderPolicy` + 5-role matrix tests, `OnlineOrderCreated` after-commit discipline, audit inside transaction. Suite 961/2,864 → 986/2,974 on fresh PostgreSQL; Pint clean. **4.2 COMPLETE** — `OnlineOrderService::confirmOrder()`: one atomic transaction creating per-item transfer requests THROUGH `TransferService::createRequest()` (ADR-006 transfer-backed reservations, ADR-020 ascending-id lock discipline with post-lock re-validation), multi-branch sourcing (one order, 2+ source branches), per-item garment overrides, stale-recommendation re-resolution, savepoint rollback proven with real partial writes, re-confirm state guard, closed-fiscal-year guard, authorization matrix, `online_order.confirm` audit inside the transaction, ADR-021 event orchestration (`TransferRequested` per item + `OnlineOrderConfirmed` after commit only). **Exit criterion delivered: real PostgreSQL contention suite green** (`tests/Concurrency/OnlineOrderConcurrencyTest.php` — POS-sale-vs-confirm 55P03 + exactly-one-winner, transfer-vs-confirm both directions, two-orders-one-garment with cross-item rollback atomicity, double-confirm order-row race, ascending lock-order proof). Decision recorded: ADR-021 (authorization delegation + post-commit event orchestration). Suite 986/2,974 → 1005/3,158 on fresh PostgreSQL; Pint clean. **4.3 COMPLETE** — the per-state cancellation matrix (`OnlineOrderService::cancelOrder()`: pending_confirmation → zero-side-effect cancel; confirmed/transfers_pending → every item's transfer cancelled through the ownership-checked engine with `reservation_release` movements; mixed dispatched-transfer orders rejected with blocking items NAMED and zero partial release; all post-dispatch states blocked with named rules; double-cancel rejected; order-row-locked state re-verification) + the ADR-008 manual reservation release (`releaseReservation()`: online supervisor/admin only, reason-required, item flagged via migration 000072, transfer row untouched, three-level ownership chain re-verified under the garment row lock) + policy/state-split TOCTOU fix (state rules enforced in the service under the lock; the policy owns token + immutable ownership only). Contention added: cancel-vs-POS-sale 55P03 with clean no-release retry, release-vs-cancellation exactly-one both directions, release-vs-in-flight-dispatch 55P03 + clean failure. Suite 1005/3,158 → 1028/3,386 on fresh PostgreSQL; Pint clean. **4.4 COMPLETE** — the WF-8 order-management UI over the 4.1–4.3 services with zero business logic in the components: `OnlineOrderList` (25/page, status/payment-status/normalized-phone filters, ADR-018 server-side today-pin for non-admins with crafted updates ignored, channel-wide visibility, withCount + eager loads with a query-count-proven bound, purchase-cost-free), `OnlineOrderCreate` (phone lookup with merged-duplicate resolution, stock-aware item builder — PriceService pre-fill + 3.3 discount-guard floor, one row per unit, live cross-branch availability, source-branch dropdown pre-filled with the recommendation and override allowed through a NEW validated per-item `source_branch_id` service input per §3.6 decision 7 — and full-advance/cod payment), `OnlineOrderView` (status timeline, independent payment badge, per-item transfer links to the existing TransferView, ADR-008 reservation-age display, confirm flow with the final per-item source-branch editor resolving explicit garment pins re-verified under lock, cancel + manual-release reason modals), 5-role route+nav+action matrix tests. Suite 1028/3,386 → 1054/3,527 on fresh PostgreSQL; Pint clean. **4.5 COMPLETE** — the transfer lifecycle mirrors INTO the order through the real post-commit Phase 3 events: thin listeners (`SyncOrderItemsOnTransferDispatched/Received`, zero business logic, catch-and-log) delegating every state rule to `OnlineOrderService` (ADR-022: one-way item transitions, the `SYNCABLE_ORDER_STATUSES` band guard so a stale or re-delivered event can never resurrect or rewind an order, re-delivery idempotency proven with audit-count stability, `resyncOrderStatus()` self-heal with the injected-failure test proving the transfer receive stays atomic); the WF-8 ready-for-dispatch gate is EXACT (`transfers_received` only when every item is `received_at_online`, arrival decided per item from the transfer item's `received` flag) and shortage-at-online (WF-7 discrepancy) blocks the gate with the derived `missing_at_online` display state (never stored), the shortage banner with its two resolution paths, and the mandated cancellation-path extension (§3.6 decision 9: `transfers_dispatched` left the hard-block list — per-item reality decides; ADR-022); TransferList cross-reference badge (4.2-populated FK, read-only relation) with 3.12.8 scope non-regression. Suite 1054/3,527 → 1072/3,619 on fresh PostgreSQL; Pint clean. **4.6 COMPLETE** — the WF-9 courier-dispatch transaction (`OnlineOrderService::dispatchToCourier()`: ONE transaction — order row locked + `transfers_received` re-verified under the lock, the payment-precondition matrix re-checked under it (unpaid-ADVANCE dispatch rejected with the named rule; COD dispatches from `cod_pending` OR `unpaid` until 4.7 starts establishing `cod_pending` at confirmation — the documented rule-2 amendment; payment status NEVER auto-derived), every garment locked ascending-id (ADR-020) + re-validated under the lock + marked sold ONLY through `InventoryMovementService::record('sale', reference_type: 'online_order')` — no new movement type (§3.6 decision 3), items → `courier_dispatched`, ADR-011 courier free-text (1-100 chars, trimmed) + `courier_dispatched_at`, `online_order.dispatch` audit inside the transaction with explicit actor attribution, `OnlineOrderDispatched` after the commit only); `markDelivered()` (courier_dispatched → delivered, items mirror, payment untouched — the 4.7 independence matrix asserted, `online_order.deliver` audit); `cancelDispatchedOrder()` — the Phase 5 boundary (§3.6 decision 6): advance ⇒ `refund_pending`, cod ⇒ `cancelled`, garments STAY sold (zero mutation/movements — WF-10 routing `@deferred(Phase 5)`), items keep `courier_dispatched`, reason mandatory, `online_order.cancel` audit, delivered orders rejected with the Phase 5 pointer; WF-9 lifecycle authorized by `online.order.dispatch` (the §3.5 row — online team/supervisor/admin); the printable dispatch slip (80mm + A4, Phase 3 print transport, view-gated, printable from the dispatch timestamp onward — reprint allowed) with the COD "Collect Tk X" line and NO tax/VAT (ADR-010) and no purchase cost; the order-view dispatch surface (dispatch modal with service-validated courier fields + verbatim named-item failures, Mark-delivered, Cancel-dispatched with reason modal, Print-slip links) rendered per the state machine. R3 battery extended with the online-dispatch case (three-way agreement + zero drift across the full WF-8→WF-9 chain); contention extended: dispatch-vs-competitor 55P03 with the named-item clean retry and zero partial dispatch state, multi-item ascending-id lock proof; `GarmentWriterGuardTest` green (no allow-list growth). Suite 1072/3,619 → 1100/3,870 on fresh PostgreSQL; Pint clean. **4.7 COMPLETE** — the payment-status lifecycle, independent of the order-status lifecycle (`OnlinePaymentService`: `recordAdvance()` — full-advance-only with NO amount parameter (rule 22; a partial record is not expressible), legal only from unpaid on advance orders at any order status, evidence triple stored (bkash/nagad/bank + reference + received-at), policy-gated by recordPayment (the §3.5 "Record advance payment" row — online team/supervisor/admin); `markCodPending()` — cod_pending established AT CONFIRMATION (Appendix B-3) inside the confirm transaction as a savepoint, COD-only + from-unpaid-only, idempotent no-op on re-runs, audited `online.payment.cod_pending` with actor attribution, rolled-back confirmations discard it (post-establishment failure injection); the transition map as the single authority with refund-family rejections carrying the @deferred(Phase 5) pointer and cod_settled terminal). **Exit criterion delivered: the callback-replay test green, both sequentially and under real contention** — identical recording fired twice → second rejected naming the status, exactly one state change, one audit row (state guard); two-connection race → in-flight recording holds the ORDER row lock, the second genuinely blocks (55P03), the committed competitor wins, the retry loses cleanly — exactly one winner/one state change/one audit row (row-lock proof). DB backstop (docs/16 §R5 item 3 — "application logic alone is not acceptable"): migration 000073 adds `online_orders_advance_payment_check` (evidence completeness — a half-written advance_received is structurally uncommittable; COD never carries advance evidence; cod_* COD-only; refund states retain evidence) + `online_orders_advance_reference_unique` (the reference IS the idempotency key — one money movement recordable exactly once across the whole table; cross-order double-application DB-rejected, the service names the duplicate order cleanly first; the Appendix B-4 webhook contract inherits it). Rule-2 amendment documented in docs/17 §4.7 (the evidence lives on the order row — the "partial unique index on the order" phrasing realized as reference uniqueness + CHECK). UI: the payment card (status/method/total, recorded evidence, the single-shot Record-advance modal with service-validated method+reference, COD "settles via the courier settlement" hint for 4.8). Pairwise independence matrix asserted both directions incl. the legacy-unpaid-COD reaching delivered with payment still unpaid. Suite 1100/3,870 → 1125/4,020 on fresh PostgreSQL; Pint clean. **4.8 COMPLETE** — the WF-16 courier COD settlement reconciliation with the minimal cash hand-off (`CourierSettlementService`: `createSettlement()` — the pure read-only classification the UI's live preview calls repeatedly: case-insensitive resolution by tracking ref then order number (ADR-011), the five match statuses (matched/unmatched/short/excess/duplicate — exact docs/03 vocabulary) over the matchable set (cod + cod_pending + courier_dispatched/delivered — WF-16's "courier has collected" precondition), header totals RECOMPUTED from the lines (forged figures ignored), `total_deductions` the derived residual, the statement net gated against Σ line nets BEFORE any write; `confirmSettlement()` — the ONE write transaction in deterministic lock order: active FY + CS-YY-NNNNN (advisory offset 9000004, the §3.4-reserved offset; closed FY rejects) → claimed orders locked ascending-id + every state rule re-verified under the lock (any violation rejects the whole settlement with zero side effects) → account row locked → header + lines persisted → each claimed order `cod_pending → cod_settled` (payment status ONLY) → ONE `courier_settlement` ledger row with `balance_after` computed under the account lock → `courier.settlement.reconcile` audit inside the transaction (full per-line payload) → `CourierSettlementReconciled` after commit). **An order settles at most once — proven at three levels**: the state guard (confirm-twice rejected), the row-locked re-verification (stale-preview race rejected cleanly), and the DB claim index `courier_settlement_lines_order_claim_unique` (partial unique — one claiming line per order across the whole table; the two-connection race test: in-flight settlement holds the ORDER row lock → 55P03 → committed winner → retry loses cleanly with zero second claim/credit/audit; account credits serialize on the account row lock — balance_after exact, the fast-read mirror never drifts from its ledger). REVENUE/CASH BOUNDARY (§3.6 decision 10) asserted: dispatch already recognized the sale — settlement moves CASH only, no garment touched, no movement written. RULE-2 AMENDMENTS recorded in docs/17 §4.8: the matchable-set reading (cod_pending is the PAYMENT status; courier_dispatched/delivered the ORDER statuses), `total_deductions` as the derived residual (no per-line deduction column in docs/03), money-based crediting (a duplicate/unmatched-only statement still credits its real net — discrepancies are FLAGS for the Phase 9 review, not a settlement veto), duplicate lines keep the order id as the investigative record. Migrations 000080-000083: the MINIMAL cash footprint (`cash_accounts` online_channel-only — salesperson surface @deferred(Phase 6); `cash_transactions` with the full docs/03 type CHECK so Phase 6 never alters a CHECK; the online-channel account seeded by BranchSeeder), `courier_settlements`/`courier_settlement_lines` with the **docs/18 §5.1 finding resolved** (`idx_settlement_lines_order` + `idx_settlement_lines_tracking_ref` + the claim index). Cash hand-off guard asserted: the settlement path writes ONLY `courier_settlement`-type transactions. Policy `courier.settlement.reconcile` (online supervisor + admin ONLY — the §3.5 row) + three Livewire screens (Create with paste-parser + live match preview + confirm; List with ADR-018 date pinning + disputed flag; View with per-line statuses + linked orders + Short/Over) + the order-view COD hint now names the claiming settlement(s) once settled (the 4.7 promised wiring). Suite 1125/4,020 → 1150/4,175 on fresh PostgreSQL; Pint clean. Next: 4.9 Phase 4 integration & hardening (`Phase4IntegrationTest` — full WF-8→WF-9→WF-16 lifecycle E2E, the 5-role permission matrix consolidated over every Phase 4 route, the cross-module three-way contention case, audit completeness, sensitive-data sweep, ADR-018 date rules, performance targets, documentation closure). **4.9 COMPLETE — PHASE 4 IMPLEMENTATION COMPLETE (10/10 sessions).** `tests/Feature/Phase4IntegrationTest.php` (26 tests): the full WF-8→WF-9→WF-16 lifecycle E2E (multi-branch COD order, 2 source branches — every status, the exact per-garment movement trail reservation→transfer_dispatch→transfer_receive→sale, and the full audit chain with the settlement's `courier_settlement` reference asserted along the way; settlement → `cod_settled` + the online cash account credited); the advance-payment lifecycle E2E (unpaid-advance dispatch blocked with the named rule → recordAdvance → REPLAY REJECTED → dispatch precondition satisfied → deliver); the cancellation matrix E2E (pending_confirmation zero-side-effect, transfers_pending with mixed approved+pending transfers fully released through the ownership-checked engine, courier_dispatched blocked with the post-dispatch pointer + `cancelDispatchedOrder`'s Phase 5 boundary, manual release with the online_team ownership refusal); the contention-suite consolidation (the named exit-criteria cases of both concurrency suites mechanically registered against silent deletion) + the deterministic cross-module three-way case (POS sale vs online confirmation vs physical transfer — exactly one winner through the real services); the consolidated 5-role permission matrix over EVERY Phase 4 route (7 routes + the JSON store endpoint, 200/403 per role) + the service action matrix (confirm/release/record-payment/dispatch/deliver/settle — policy both sides, service refusals where the token lives) + nav consolidation; audit completeness (every Phase 4 action, correct category + actor attribution, the full movement-type trail, rollback atomicity for BOTH the failed confirmation and the rejected settlement); the sensitive-data sweep (poisoned purchase cost + isolated supplier name across every non-admin-reachable screen incl. both slip formats and the settlement screens + the JSON payload keys; the admin `withPurchaseCost()` escape hatch unaffected); ADR-018 date pinning (order + settlement lists server-pinned to today for non-admins with crafted wide windows ignored; single-document lookup any date); the fiscal-year boundary (ORD-/CS- serials in the current FY prefix; closed FY blocks the serial-consuming transactions — confirm + settle; rule-2 note: dispatch/deliver are serial-free lifecycle continuations and stay available, consistent with Phase 3's transfer dispatch/receive); the docs/06 performance targets (order list < 200ms steady-state with a bounded query count on 30 seeded orders; confirm < 500ms; settlement confirm N+1 detector = SELECT-flatness across 3→6 lines, measured baseline 29 queries / 13 selects); documentation closure (ADR-006/008/011/020 cited from the Phase 4 code docblocks, mechanically asserted). `tests/Concurrency/CrossModuleContentionTest.php` (1 test, THREE connections — rule-2 note: the RefreshDatabase outer transaction hides committed fixtures from any second connection, so the REAL race lives on the ConcurrencyTestCase harness, the 4.1 precedent): POS sale vs online confirmation vs physical transfer racing ONE garment — every loser genuinely blocks (55P03 ×2 on separate connections), the committed sale wins exactly once (mirrored full write set), the retries lose cleanly with zero partial writes, ledger + projection agree, reconcile() zero drift. Suite 1150/4,175 → **1177/4,528** on fresh PostgreSQL (exit 0, 203.79s; `php -d memory_limit=512M` — runner note, the grown suite exceeds the 128M CLI default); Pint 322 files PASS; `route:list` verified (all 8 Phase 4 routes policy-gated). **Phase 4 exits with every roadmap exit criterion green — the online vertical (WF-8 create→confirm→source → WF-9 dispatch→deliver → WF-16 settle→cash) is production-ready for Phase 5 (Returns & Refunds) to build on.**

---

### Phase 5: Returns & Damaged Stock (3-4 weeks)

**Goal:** Enable customer returns, exchanges, and defective garment handling.

**Modules:**
- Returns
- Damaged Stock

**Session breakdown:** the full phase is split into 10 sessions (5.0–5.9) in `docs/19-phase-5-session-breakdown.md`, with mandatory per-session execution rules (§2 of that document). **Pre-implementation gate (MANDATORY, before Session 5.1 writes code):** execute the Phase 5 Pre-Implementation Safety Review (Session 5.0 of docs/19) and deliver docs/20 with all five items evidenced — **DELIVERED 30 November 2026: `docs/20-phase-5-pre-implementation-safety-review.md`, GATE VERDICT PASS (all five items checked and evidenced; all 17 `@deferred(Phase 5)` anchors re-verified against HEAD with zero drift; baseline re-proven 1177/4,528 on fresh PostgreSQL 16.4 + Pint 322 PASS; the six Phase 5 movement types proven known-but-ungoverned with the per-session registration plan binding; the four design cruxes decided in writing with rejected alternatives: exchange = return + linked new sale, damaged routing via custody movements not the transfer pipeline, cash boundary = `branch` account widening + `refund_disbursement` writer + two-legged Path B + COD-refund-after-settlement, supplier returns factual-only on the damage report row). Session 5.1 is cleared to start.** The five items: (1) all 17 `@deferred(Phase 5)` anchors verified present and accurately described, (2) baseline regression re-proven on a fresh PostgreSQL database — full suite + the six named suites (GarmentWriterGuardTest, InventoryMovementValidationTest, ProjectionConsistencyTest, TransferConcurrencyTest, OnlineOrderConcurrencyTest, CrossModuleContentionTest) + Pint clean, (3) movement-type governance plan confirmed — the six Phase 5 types known-but-ungoverned by design, `damage_report` governed `[available]` only, `determineToStatus()` already maps every Phase 5 type, (4) the four design cruxes decided before any code exists (each becomes an ADR in its implementing session's commit), (5) extension points and performance plan — the 7-index + two-partial-unique plan for the new screens binding on Session 5.1, consistency-test extensions bound to 5.2/5.4/5.9.

**Progress (docs/19 tracker is the authoritative status):** 5.0 GATE PASS (2f76b42, docs/20). **5.1 COMPLETE** — both Phase 5 modules' data model + numbering + policy surface: `returns`/`return_items`/`damage_reports` per docs/03 §3.9/§3.13 with DB CHECK enums, the docs/20 §5.1 binding index plan, the three documented extensions (replacement_sale_invoice_id, completed_at, returned_at), and the two duplicate-return backstops as DB-enforced partial unique indexes (raw-SQL 23505 proofs; garment-lifetime uniqueness explicitly absent and test-documented); `ReturnNumberService` (RET-YY-NNNNN, advisory offset 9000005) + `DamageReportNumberService` (DMG-YY-NNNNN, offset 9000006) with the full offset registry documented and real two-connection 55P03 contention proofs; `SalesReturn` (class-name decision: `Return` is a PHP reserved word — table stays `returns`) / `ReturnItem` / `DamageReport` models with status helpers, audit wiring (`return.*` → returns, `damage.*` → damaged_stock verified) and `HasBranchScope` on `SalesReturn`; `ReturnPolicy` (initiatePhysical/initiateOnline channel-scoped per §3.7 decision 12, approveLimited/approveUnlimited, limit-aware `canBeApprovedBy`) + `DamageReportPolicy` behind the NEW `damage.report`/`damage.verify`/`damage.disposition` tokens; seeder corrections landed (salesperson `return.initiate`; the §3.5 damage grants; admin Permission::all() asserted); module skeletons registered (the anchor-11 slots live) with the minimal policy-gated test routes (authorized callers get the explicit 503 session-pointer contract — no business flows, zero stock/ledger/cash impact asserted). Suite 1177/4,528 → 1236/4,929 on fresh PostgreSQL; Pint clean. **5.2 COMPLETE** — the WF-12 steps 1-3 core (`DamageService`): `reportDamage()` with the IMMEDIATE SALE BLOCK (one transaction: garment row lock → damage-reportability re-verified AFTER the lock → DMG-YY-NNNNN via advisory offset 9000006 → report row (branch = the garment's CURRENT branch under the lock) → the WIDENED `damage_report` movement `[available]` → `[available, clearance]` through `InventoryMovementService` — the roadmap's mandatory registration rule satisfied with the full transition battery — → audit `damage.report` inside the transaction; `DamageReported` only after commit, ADR-021); the block proven TOTAL (POS `complete()` → `GarmentNotAvailableException` damaged-named; online availability query + cross-branch browser exclude the garment; contention-tested BOTH directions on the two-connection harness — in-flight sale wins with the report retry rejected sold-named / in-flight report wins with the checkout retry rejected damaged-named, never a damaged-but-sold garment; double-report race exactly-one-winner; report-vs-transfer-reservation the transfer wins cleanly); `verifyDamage()` the supervisor's signed hand-off (fact-only — zero movement rows asserted; findings in the audit trail, docs/03 §3.13 has no notes column by design); `routeToMain()` the honest-custody model (`disposition = send_to_main` recorded, garment stays `damaged` AT the reporting branch, zero movement rows — Main Branch custody lands in 5.3's `inspection_start`; **ADR-023** landed: dedicated custody movements, NOT the transfer pipeline, per the docs/20 §4.2 crux-B binding); permission matrix per role enforced and tested at both service and HTTP level (POST /damage-reports all-roles 201; verify/route supervisor-own-branch + admin 200, others 403); the docs/20 §5.2 three-way consistency extension landed (damage_report on floor stock AND the clearance widening leave browser/projection/ledger in agreement, reconcile zero drift). Suite 1236/4,929 → 1278/5,249 on fresh PostgreSQL; Pint clean. **5.3 COMPLETE** — the WF-12 steps 4-6 disposition machine (`DamageService`): `startInspection()` (Main-Branch custody — the `inspection_start` movement `damaged → under_inspection` at Main, report `verified → inspected`, admin-only with the Main-Branch context asserted); `decideDisposition()` — all FIVE outcomes each in ONE transaction with its governed movement (repair → `inspection_complete` → available sellable at Main; supplier return → `return_to_supplier` → returned_to_supplier with the FACT on the report row per §3.7 decision 9/ADR — no supplier_returns table; clearance → `clearance_mark` → clearance with `is_clearance` written INSIDE `InventoryMovementService` — `GarmentWriterGuardTest` green with NO allow-list change; keep_damaged → NO movement, the holding-location designation in the audit story; dispose → `disposal` → disposed TERMINAL); `recordSupplierRejection()` closes the loop on the SAME report (re-dispositionable, the `damage_report` widening `returned_to_supplier → damaged`, first decision's audit retained); full transition batteries per registration + disposal terminality; disposition admin-only permission matrix; zero-side-effect atomicity on every rejection path. Suite 1278/5,249 → 1364/5,841 on fresh PostgreSQL; Pint clean. **5.4 COMPLETE** — the WF-10 physical-return core (`ReturnService`): `findOriginalSale()` (invoice/barcode/phone lookups — phone normalized + merged-duplicate-resolved via the CustomerService convention, cross-branch sales INVISIBLE per BRD §11.1, typed `OriginalSaleNotFoundException`/`AmbiguousSaleLookupException` with lightweight cost-free candidates); `initiatePhysicalReturn()` (eligibility ALL named: canBeReturned, original branch ONLY, the SNAPSHOT window — a faked current config cannot change a past sale's window, duplicates at service level AND the raw-SQL 23505 backstop, garment-on-invoice; pending document = ZERO stock/cash/movement; RET serial advisory offset 9000005 in the current FY); the two-phase approval machine (`approveReturn`/`rejectReturn` — the limit check INSIDE the service under the return-row lock, above-limit supervisors get the NAMED "requires Main Branch Admin approval" escalation, branch-scoped, zero cash/stock impact); `completePhysicalReturn()` — THE ATOMIC CORE (return-row lock + approved re-verified; closed-FY gate; garments locked ascending + still-sold re-verified — data drift fails the WHOLE return; per-garment `return_from_customer` `[sold]`→available through `InventoryMovementService` (the rule-11 registration + full transition battery + the reservation_reference clearing asserted harmless per docs/20 §5.2); the defective composition — restore THEN damage report, TWO governed movements, the auto-created DMG report carrying the return in its description + the `damage.report` audit linkage, `DamageReported`/`ReturnCompleted` after commit only; the `refund_disbursement` debit under the branch-account lock locked LAST (ADR-025: the `branch` account type widened + seeded per active physical branch, the cash hand-off guard test, zero-amount refunds write NO row); `linkExchangeSale()` per ADR-024 — validated same-branch post-return linkage, re-link rejected); `ReturnLimitService` (system_settings `returns.refund_approval_limit` with the config fallback + corrupted-value fallback + admin-only audited writes); the POST /returns stub replaced with the real initiation (the 5.1-documented contract, the two stub tests updated per rule 7 and documented in the commit message). Concurrency suite green on the two-connection harness (initiation race with the backstop truth + completion race on the return-row lock — exactly one debit/restore each; partial-vs-partial both succeed; POS-vs-return no interference; account-lock serialization with exact balance chains and zero mirror drift). ADR-024 (exchange modeling) + ADR-025 (refund cash boundary) landed per the gate bindings. Suite 1364/5,841 → 1431/6,161 on fresh PostgreSQL; Pint clean. **5.5 COMPLETE** — the WF-10 UI & return receipt printing over the 5.4 core with ZERO business logic in the components (the 4.4 pattern): `ReturnInitiate` (the lookup widget — invoice/barcode/phone with merged-duplicate resolution, candidate sale display masked to authorization scope [salesperson OWN sales any date per ADR-018's transactional-search boundary — the plan-vs-reality note recorded in the commit; the today-pin stays with the aggregate list], per-item defective marking, service errors flattened verbatim); `ReturnList` (25/page, status/branch/phone filters, ADR-018 today-pin server-enforced for non-admins with crafted Livewire updates ignored, eager loads + bounded query count, salesperson own-returns scope, online roles online-scoped); `ReturnView` (items + dispositions, approval trail, refund method/reference, the cash-ledger fact, linked damage reports located by the 5.4 composition's deterministic description, the linked exchange sale; per-state actions approve/reject/complete/link-exchange all delegating to ReturnService — the NAMED above-limit escalation surfaces verbatim, never a bare 403); `ReturnReceiptController` + 58mm/80mm/A4 views on the Phase 3 print transport (ADR-010 clean, completed-only gate, reprint allowed); `ReturnPolicy::viewData` added (admin all / online online-only / branch roles own-branch — cross-branch and online access renders the return INVISIBLE via the HasBranchScope route-model binding 404, the token 403 the defense in depth beneath); customer-history placeholder REPLACED (anchor #9 closed — `CustomerService::getReturnHistory()` + the returns section on the customer view, completed returns only, purchase-cost discipline maintained); the refund approval limit editable on the existing admin settings surface through `ReturnLimitService::setLimit` (audited, named invalid-input rejection, empty restores the config fallback documented on-screen); the 5.1 GET /returns placeholder replaced by the Livewire list (route name unchanged, the 200/403 matrix passes against the page; POST /returns JSON kept). `PhysicalReturnUiTest` 42 tests: the 5-role route/nav matrix, the viewData scope, all three lookup paths + cross-branch invisibility + the salesperson mask, initiation with the pending-touches-nothing proof, verbatim service errors, the duplicate guard, within/above-limit approvals with the escalation, reject durability, the refund modal with the requires_reference rule, defective marking → the auto-created DMG report visible, mixed dispositions atomic, rollback atomicity visible in the UI state, receipts all formats + the ADR-010 sweep + completed-only + receipt scoping, customer history replacing the placeholder, the poisoned purchase_cost sweep across every 5.5 surface, ADR-018 list pinning + admin range + single-lookup any date, UI-driven audit completeness, the settings-hook set/clear/reject + admin-only reach, exchange linkage end-to-end, and the bounded list query count. Suite 1431/6,161 → 1473/6,337 on fresh PostgreSQL; Pint 360 files PASS; route:list verified. **5.6 COMPLETE** — the WF-11 online-return core (`OnlineReturnService` composing 5.4's primitives + `OnlinePaymentService::recordRefund()`): the payment-status map's refund edges implemented THROUGH the authority with the docblock updated in the same commit (`advance_received`/`cod_settled`/`partially_refunded` → `refunded | partially_refunded`; target + amount SERVER-DERIVED from the order's item facts — decision 13's derivation, the 4.8 rule); migration 000074's refund evidence columns + the two advance-path-mirroring backstops (`online_orders_refund_evidence_check` — rail + timestamp, the reference deliberately optional for cash; `online_orders_refund_reference_unique` — one money movement refunded once table-wide; a bare refunded flip is structurally uncommittable, proven by test); `receiveOnlineReturn` (delivered / refund_pending / cancelled-COD eligibility, the 7-day delivery window, the friendly duplicate guard + the raw-SQL 23505 backstop, RET serial, pending-touches-nothing); `approveOnlineReturn` (the SAME limit surface with the online within-limit token + the NAMED escalation); `completeOnlineReturnPathA` (ONE transaction: restore → defective composition → items refunded → the online-account debit locked last → the payment exit through the authority → the order returned when every item refunded → route-back transfers per RESTOCK item through the UNCHANGED transfer engine, system-initiated, `TransferRequested` after the outer commit — defective items transfer NOTHING, WF-12 custody owns them); `completeOnlineReturnPathB` (route without refund, the return stays approved — the two-phase machine earning its keep); `processOriginalBranchRefund` (the arrival gate, the COD gate re-verified under the order lock, the two-legged inter-account entry per source-branch portion — `refund_disbursement` debit + `advance_receipt` credit sharing the return reference under ascending account-id locks — the ADR-026 naming: NOT bank_deposit, the wire-out is Phase 6's instrument); `resolveRefundPendingOrder` (anchor #1 closed: the advance `refund_pending` order refunds through the normal flow; the cancelled COD order routes garments with a ZERO-REFUND return — no cash rows, no payment transition); `ReturnPolicy::completeOnline`/`processBranchRefund` behind the existing tokens; seeder corrections per §3.5 (`return.initiate` granted to BOTH online roles — the grant table authoritative over the correction list; the deferral-pin test replaced per rule 7; the online nav/list surfaces follow the token). Concurrency suite green (`OnlineReturnConcurrencyTest` on the two-connection harness: refund-vs-courier-settlement BOTH orderings with exact `balance_after`, the double-completion race exactly-one-debit/restore, the Path A vs Path B decision race zero-money loser, the phantom-restore whole-or-nothing). ADR-026 landed per the gate bindings. In-session hardening: the regression exposed a PRE-EXISTING heap-order nondeterminism in `TransferService::receive`'s discrepancy pins — fixed with the documented item-id sort. Suite 1473/6,337 → 1500/6,566 on fresh PostgreSQL; Pint 364 files PASS; route:list verified. **5.7 COMPLETE** — the WF-11 UI (receive, path determination, refund processing) over the 5.6 services with the route-back transfer-actor seeder surface landed per ADR-026 decision 6. **5.8 COMPLETE** — the WF-12 UI (report flow, tracking list, document view, Main-Branch inspection board, disposition console, blocked-garment browser) over the 5.2/5.3 services. **5.9 COMPLETE — PHASE 5 IMPLEMENTATION COMPLETE** — the exit session: `tests/Feature/Phase5IntegrationTest.php` (35 tests / 14 describe blocks — physical return E2E with the three-way lookup + partial/cross-visit + receipt + customer history; the defective WF-10 → WF-12 composition with every disposition outcome parametrized; Path A and Path B E2E with exact money chains; COD gating (settlement-first money, refund_pending resolution, zero-refund routing); the cancellation/refund matrix; the contention registry + the cross-module exactly-one-winner case; the 5-role route matrix with branch/online scoping (no-existence-leak 404s asserted); audit completeness incl. rollback atomicity and the supplier-rejection loop; the sensitive-data sweep across every Phase 5 surface; ADR-018 list/board pinning with crafted updates ignored; RET-/DMG- fiscal-year serials + the closed-FY gates; the docs/06 performance targets (lookups < 200ms, completion < 500ms, damage report < 200ms, list query-count bound, the two partial-unique backstops asserted present); ADR-006/018/020/021/025/026 cross-ref closure) + `tests/Concurrency/Phase5CrossModuleContentionTest.php` (the REAL three-connection race: POS sale vs damage report vs return completion on ONE garment — every loser genuinely blocks 55P03, exactly one winner per garment lifetime state, ledger/projection/cash agree, reconcile zero drift). In-session debt closed: `DamageService::reportDamage` now stamps `reported_at` APP-SIDE (the useCurrent() DB default ran on the DB session clock (Etc/UTC) while the list/board today-pins compute in the app timezone (Asia/Dhaka) — during the UTC 18:00–24:00 window a just-filed report vanished from today-pinned lists; latent since 5.2, proven live 2026-12-26, now consistent with every other service timestamp). Suite 1,585/7,138 → **1,621/7,649 on fresh PostgreSQL (0 failed)**; Pint 378 files PASS; route:list boots (114 routes). **Phase 5 exit criteria met — next: Phase 6 (Cash & Finance) planning + its pre-implementation safety-review gate.**
**Tasks:**
1. **Physical returns:**
   - Return initiation (salesperson/cashier).
   - Original sale lookup (by phone, invoice, barcode).
   - Return eligibility check (7-day period, original branch only).
   - Duplicate return prevention.
   - Refund approval (within/above limit).
   - Refund processing (all methods: cash, bKash, bank, Nagad).
   - Return receipt printing.

2. **Online returns (two paths):**
   - Path A: Online channel has cash — immediate refund, transfer garment back.
   - Path B: Online channel no cash — transfer garment, original branch refunds.
   - Garment routes back to original physical branch.

3. **Exchanges:**
   - Price difference calculation.
   - Replacement garment selection.
   - Linked to original sale.

4. **Defective garment handling:**
   - Damage report (immediate sale block).
   - Supervisor verification.
   - Transfer to Main Branch for inspection.
   - Disposition decision (admin): repair, supplier return, clearance, dispose.
   - Supplier rejection handling.

**Movement-type rule (mandatory):** every movement type this phase introduces (`return_from_customer`, `return_to_supplier`, widened damage rules, clearance/disposal if landed here) MUST be registered in `InventoryMovementService::ALLOWED_FROM_STATUSES` with transition tests in the same session that implements it (docs/16 §Session R2 / §3). Unknown types are rejected outright by the R2 guard — silent acceptance is no longer possible.

**Deliverables:**
- Physical returns work with 7-day check and original-branch enforcement.
- Online returns work with both refund paths.
- Defective garments are blocked immediately and routed to Main Branch.
- Disposition decisions are recorded.

**Exit criteria:**
- Return workflow tested (within period, cross-branch rejected, duplicate prevented).
- Online return Path A and Path B tested.
- Defective garment blocking tested (immediate block on report).
- Disposition workflow tested.

---

### Phase 6: Cash & Finance (3-4 weeks)

**Goal:** Enable cash management, expenses, and supplier payments.

**Modules:**
- Cash & Payment
- Expenses
- Supplier Payments

**Tasks:**
1. **Cash accounts:**
   - Salesperson cash account (per user).
   - Branch cash account (per branch).
   - Online channel cash account.
   - Cash transaction ledger (append-only).
   - Balance queries.

2. **Cash handovers:**
   - Salesperson initiates (enters amount).
   - Supervisor confirms (enters counted amount).
   - Match/mismatch handling.
   - Dual confirmation required.

3. **Daily cash closing:**
   - Expected cash calculation.
   - Counted cash entry.
   - Discrepancy recording (supervisor records factual count).
   - Admin investigation and resolution.

4. **Payment methods:**
   - Configurable methods (cash, bKash, Nagad, bank, card).
   - Multiple methods per sale.

5. **Expense management:**
   - Expense submission (supervisor).
   - Expense approval (admin).
   - Branch cash account debit on approval.

6. **Supplier payments:**
   - Payment recording (admin).
   - Link to purchase/supplier.
   - Duplicate detection.
   - Outstanding balance update.

**Deliverables:**
- Cash accounts track balances correctly.
- Handovers require dual confirmation.
- Daily closing calculates expected cash and records discrepancies.
- Expenses can be submitted and approved.
- Supplier payments update outstanding balances.

**Exit criteria:**
- Cash handover match and mismatch tested.
- Daily closing with zero discrepancy and with discrepancy tested.
- Discrepancy resolution by admin tested.
- Expense approval flow tested.
- Supplier payment with duplicate detection tested.

**Progress (docs/23 tracker is the authoritative status):** 6.0 GATE PASS (docs/24, 2026-12-26) — the planning doc docs/23 delivered in the same commit: 10 sessions (6.0-6.9, ~37-45 hours), 18 `@deferred(Phase 6)` anchors evidenced at HEAD `779b0cc` (zero semantic drift; one comment-citation drift — "docs/03 §3.13" → §3.10 — assigned to 6.1), baseline re-proven **1,621/7,649 exact match** on fresh PostgreSQL 17.6 (PHP 8.4.23) with 13 named suites individually green, Pint 378 PASS, route:list 110 routes; the money-chain fact base mechanically extracted (live-DB CHECKs: no `salesperson` account type, no `user_id` column, all 11 ledger types already legal; `suppliers.outstanding_balance`/`purchases.total_cost`/`total_amount` proven never-written by full-scan); six design cruxes DECIDED in writing with rejected alternatives (sale-collection → salesperson account · expected-cash-from-ledger · mismatch/adjustment red line · the supplier-money loop incl. receiving-side accrual + credit notes · ONE CashLedgerService + the Courier→Cash model move · `bank_deposit` re-deferred with recorded semantics); ZERO new permission tokens (all seven pre-declared since Phase 1, bindings verified); ADR-027..030 assigned to their implementing sessions; index/performance/ADR-018 plans binding. Phase 6 implementation starts at Session 6.1. **6.1 COMPLETE (2026-12-26)** — Cash & Expenses module skeletons: `cash_accounts` widened (`user_id` nullable FK restrict + `UNIQUE(account_type, user_id)` + the CHECK widened to `('online_channel','branch','salesperson')`, the 000093 drop+re-add pattern); `cash_handovers` / `cash_closings` / `expenses` / `supplier_payments` created per docs/03 §3.10/§3.14/§3.15 EXACTLY (GENERATED discrepancy columns STORED and proven unwritable, the status/amount CHECKs raw-proven 23505/23514, the docs/24 §5.1 binding index plan including the PARTIAL `idx_supplier_payments_dup_check WHERE status='confirmed'`, zero `useCurrent()` anywhere — decision 16); the Courier→Cash model move executed per the docblock's own instruction with zero behavioral change (18 reference sites + the Blade view + CourierSettlement's same-namespace resolution updated; the no-old-namespace scan pinned in the new guard); `CashServiceProvider`/`ExpensesServiceProvider` slots LIVE (anchor 15 consumed; the SupplierPayments slot stays parked per decision 2); `CashLedgerService` the ONE sanctioned ledger writer (declared seven-type set, unknown-type refusal naming the type, zero/inactive refusal, no balance gate per ADR-025, `postPair` ascending-id locking by construction, SQLSTATE-only 23505 retry — the loose message heuristic caught live by the race harness and fixed with the regression race); `resolveSalespersonAccount` lazy provisioning (decision 8 — no bulk rows, the first-touch race proven exactly-one-winner); five policies wired into the AuthServiceProvider map (the §3.5 matrix asserted role-by-role, policy-level — routes arrive with the flow/UI sessions); ten domain events declared (primitive payloads, the CourierSettlementReconciled convention); `inferCategory()` extended (`handover.` → cash, `supplier.payment.` → purchasing BEFORE the generic prefix, `payment_method.` → catalog — decision 14's bucket resolved and documented); `bank_deposit` RE-DEFERRED with recorded semantics (docs/24 §4.6) — the OnlineReturnService docblock pointer moved to the Phase 9/10 planning surface in this commit; the stale §3.13→§3.10 cash citations corrected (the 6.0 drift item closed); ADR-025 amended (the ONE-writer + model-move + lazy-provisioning completion — why an amendment, not a new number, recorded in the ADR); no routes added (no screens exist; route:list 110 unchanged), no config keys added (speculative keys rejected). Suite **1,621/7,649 → 1,696/8,273** on fresh PostgreSQL; Pint 412 files PASS. **6.2–6.8 COMPLETE (2026-12-26 — docs/23 tracker authoritative for the per-session detail):** 6.2 (`be541b2`) WF-13 handover core (`CashHandoverService`, the counted-amount money rule, custody re-validation under the lock) — 1,733/8,455; 6.3 (`10d18a1`) ADR-027 sale-collection writer + ADR-028 WF-14 closing core (expected cash from the ledger, app-TZ day windows) — 1,780/8,726; 6.4 (`d059cb0`) ADR-029 WF-15 resolution core (documentation-first, the adjustment as an explicit admin action ONLY) — 1,803/9,175; 6.5 (`eddf5ed`) WF-22 expense core (approval = the money event, private evidence) — 1,828/9,360; 6.6 (`3814737`) ADR-030 WF-23 supplier payments + the receiving accrual (two plan corrections recorded: `total_cost` is the ordered cost; the credit-note direction) — 1,853/9,577; 6.7 (`275dfad`) Cash UI I — 11 kit screens under `/cash` — 1,878/10,103; 6.8 (`7839854`) UI II — expenses, supplier payments, payment-method admin — 1,901/10,532. **6.9 COMPLETE — PHASE 6 IMPLEMENTATION COMPLETE (2026-12-26, commit `95ad1b0`):** `tests/Feature/Phase6IntegrationTest.php` (12 describe blocks / 21 tests: the two-REAL-day cash lifecycle E2E with every ledger row exact and mirror = Σ ledger at every step; expense composition; the supplier-money E2E; the payment-method matrix; the 5-role route matrix over all 19 Phase 6 routes; audit completeness + rollback atomicity; the sensitive-data sweep; ADR-018 + the app-TZ UTC-evening window; FY gates + ZERO garment movements; docs/06 performance incl. the 1,000-row closing under 500 ms and the seven binding indexes; the contention consolidation; ADR 027–030 cross-refs) + `tests/Concurrency/Phase6CrossModuleContentionTest.php` (the real three-connection race — handover receive vs sale collection vs closing submit vs expense approve). Suite **1,901/10,532 → 1,923/10,919** on fresh PostgreSQL; Pint 472 PASS; route:list 128. Every Phase 6 exit criterion green. **The re-deferred anchors restated:** `bank_deposit` — no Phase 6 workflow moves money between branch accounts; its semantics (an admin-recorded physical transfer, one debit + one credit pair, reference = the transfer document) are recorded for the Phase 9/10 planning surface (ADR-025/026 docblocks); WF-14 step 9's scheduled daily cash report email — `@deferred(Phase 9)`, the `CashClosingSubmitted` event is the consumer hook (the Phase 9 "Daily cash report email" item above).

---

### Phase 7: Stock Control (2-3 weeks)

**Goal:** Enable physical stock counts, discrepancies, and adjustments.

**Modules:**
- Stock Count
- Damaged Stock (disposition refinement)

**Tasks:**
1. **Stock counts:**
   - Full branch count.
   - Selective count (by product/size/garment).
   - Ad hoc count.
   - Count lines (expected vs physical).
   - Discrepancy recording (mandatory reason).

2. **Stock count freeze:**
   - Full branch freeze.
   - Selective freeze.
   - Block stock-mutating operations during freeze.
   - In-progress transaction handling.

3. **Discrepancy and adjustment:**
   - Supervisor submits discrepancies.
   - Admin approves/rejects adjustments.
   - Only approved adjustments change official inventory.

4. **Missing garment handling:**
   - Missing report (from count or transfer discrepancy).
   - Recovery workflow (supervisor verifies, admin approves).
   - History preservation (original missing report linked to recovery).

5. **Misplaced/unidentified garment:**
   - Scan barcode at wrong branch.
   - Investigation status.
   - Admin approves location correction.

**Carry-forward work from Phase 3 (docs/16 §3):**
- ✅ **DELIVERED — Session 7.7 (commit `5a9066c`):** the CrossBranchStockBrowser aggregate (and `StockProjectionService::getAvailableStockForBranch`) read the `garment_current_stock` projection — the R3 consistency test was EXTENDED first (tracked statuses + frozen/missing; the count → freeze → submission → recovery → adjustment batteries asserted after every step) and a seeded parity test proves the screens render identical numbers to a direct base-table aggregation; EXPLAIN/toSql evidence recorded (docs/25 §Session 7.7).
- ✅ **DECIDED — Session 7.7 (commit `5a9066c`), NO INDEX:** the `requested_at` trigger conditions were measured at the seeded 10⁵-row volume (docs/16 §2-R4's procedure, now the permanent `RequestedAtIndexDecisionTest`): p95 6.54–9.34 ms on the EXACT TransferList shapes — ALL under the 100 ms budget, no user reports; no trigger fired and the prepared `CREATE INDEX CONCURRENTLY` DDL stays unexecuted. A future breach fails the test naming the re-evaluation procedure (docs/16 §3-R4).
- ✅ **DELIVERED — Session 7.1:** the stock-control movement types (`stock_count_freeze`, `stock_count_release`, `stock_adjustment`, `recovery`) registered in `ALLOWED_FROM_STATUSES` with the full transition battery (plus the WIDENED `missing_report` to the sellable pair + frozen — decision 11).

6. **Inventory alerts:**
   - Individual discrepancy alerts.
   - Repeated pattern alerts (same branch, same employee).
   - Configurable thresholds and recipients.

**Deliverables:**
- Stock counts can be initiated, counted, submitted, approved.
- Freeze blocks stock transactions correctly.
- Discrepancies require reasons and admin approval.
- Missing garment recovery preserves history.
- Alerts are generated for patterns.

**Exit criteria:**
- Full stock count workflow tested.
- Freeze enforcement tested (POS sale blocked during freeze).
- Discrepancy approval tested.
- Missing garment recovery tested.
- Alert pattern detection tested — **RE-SCOPED by the 7.0 gate (docs/26 §5.4): the alert RULES are Phase 9's notification surface; Phase 7's share is the per-discrepancy FACTS the count/adjustment documents carry (the `discrepancy_type` + reason on every line) — proven in 7.9.**

**Progress (docs/25 tracker is the authoritative status):** **7.0 GATE PASS (docs/26, 2026-12-27)** — the planning doc `docs/25` delivered in the same commit (10 sessions 7.0-7.9, ~37-45 hours; 18 design decisions incl. the eight cruxes; the 16-anchor inventory), the gate re-proven at HEAD `657eb25`: baseline **1,923/10,919 exact match** on fresh PostgreSQL 17.6 (PHP 8.4.23), Pint 472 PASS, route:list 128; the stock-chain fact base mechanically extracted (the live schema carries NO movement-type CHECK and NO garment-status CHECK — the vocabulary is app-enforced; the three stock-control tables do not exist yet; the governed-type map has 14 entries with the four Phase 7 types absent; `transfer_discrepancies` carries the resolution columns since Phase 3; the online supervisor LACKS the `stock_count.initiate/freeze` grants docs/05 §4 promises — the 7.1 correction); eighteen decisions DECIDED with rejected alternatives (the STATUS-based freeze with a context-driven release · the freezable/expected sets · missing-at-submit · admin-only adjustments · proposed-then-decided adjustments (the docs/03 §3.12 amendment) · history-preserving recovery/misplaced · documentation-first discrepancy resolution · CNT numbering at offset 9000009 · FOUR new tokens + the grant correction · the registry from-sets · the projection migration + the measured index decision · bulk clearance campaigns re-deferred · no new disposition). Phase 7 implementation starts at Session 7.1.

**PHASE 7 IMPLEMENTATION COMPLETE (27 December 2026, Sessions 7.0–7.9):** 7.1 the data model + CNT numbering + policies + THE REGISTRY (`65b47be`); 7.2 the snapshot + freeze (`24c5138`); 7.3 the physical count + the four derived discrepancy types (`6eac340`); 7.4 submission + the admin's per-line decisions + the movement-driven release (`ba49a45`); 7.5 the missing report + recovery (WF-20, ADR-033) (`c5182dc`); 7.6 the misplaced garment + the transfer-discrepancy disposition (WF-21, ADR-033 addendum + ADR-034) (`ec0362a`); 7.7 the projection migration + the measured requested_at NO-INDEX decision (ADR-035) (`5a9066c`); 7.8 the stock-control UI — six zero-logic surfaces + the garment hooks + the discrepancy queue + the frozen refusal on transfer-create (`c0b9d7c`); 7.9 the integration & hardening — the full lifecycle E2E, the cross-module contention suite, audit completeness with rollback atomicity, the five-role matrices, the sensitive sweep, ADR-018, the FY gates, the docs/06 budgets, the contention consolidation, the documentation closure. Final numbers in the 7.9 commit. **The re-deferred anchors, restated: bulk clearance campaigns stay deferred to the Phase 9/10 planning surface (decision 17 — `InventoryMovementService`'s clearance_mark note is the paper trail; the per-garment damaged-stock marking from Phase 5 remains the only writer); offline POS sync is Phase 8; stock alert/notification RULES are Phase 9; the scheduled cash report email is Phase 9 (the WF-14 anchor).** Next: **the Phase 8 planning gate** (offline POS sync — read `docs/01` §offline + the Phase 8 deferred anchors).

---

### Phase 8: Offline POS (2-3 weeks)

**Goal:** Enable POS operation during internet outages.

**Tasks:**
1. **Local cache:**
   - IndexedDB setup.
   - Cache product catalog, prices, stock snapshot, customer index.
   - Cache refresh on login and sync.

2. **Offline sale:**
   - Detect offline state.
   - Allow sale from cache.
   - Store sale in offline queue (with client UUID).
   - Print receipt from local data.

3. **Sync engine:**
   - Auto-sync on reconnection.
   - Manual sync button.
   - Push: send offline sales to server.
   - Pull: refresh cache with updated data.
   - Idempotent push (UUID deduplication).

**Movement-type rule (mandatory):** `sale_offline` and any other movement type introduced here MUST be mapped in `InventoryMovementService::ALLOWED_FROM_STATUSES` with transition tests (docs/16 §Session R2 / §3).

4. **Conflict resolution:**
   - Detect garment already sold (server-side check).
   - Flag conflicts for admin.
   - Admin resolution queue.
   - Resolution as correction transaction.

5. **Cache security:**
   - Clear cache on logout.
   - No sensitive data in cache.
   - Per-device, per-branch cache.

**Deliverables:**
- POS works without internet.
- Offline sales sync correctly on reconnection.
- Conflicts are detected and escalated.
- Cache is cleared on logout.

**Exit criteria:**
- Offline sale and sync tested end-to-end.
- Conflict scenario tested (offline sale + online sale of same garment).
- Idempotent push tested (same UUID pushed twice).
- Cache clearing on logout tested.

**PLANNING AUTHORED (27 December 2026):** `docs/27-phase-8-session-breakdown.md` — 8 sessions 8.0–8.7, the sixteen design decisions (with rejected alternatives), the 18-anchor inventory verified at HEAD `cc8ca1a`, the docs/03 §3.20 + docs/05 amendment plans. **The gate has NOT run:** the pre-implementation safety review (`docs/28`) and the baseline re-proof on the real environment are PENDING — this breakdown was authored in an environment that cannot execute the PHP suite (recorded honestly per the working rules), and implementation must not start until Session 8.0 passes. The breakdown surfaces ONE genuine design-doc gap for the gate to confirm: nothing in docs/02/docs/11 explains how the offline console PAGE itself loads while the server is unreachable — the proposed answer (a minimal service-worker app-shell precache) is decision 2 of docs/27 §3.7.

---

### Phase 9: Reporting & Notifications (2-3 weeks)

**Goal:** Enable role-appropriate reporting and scheduled email reports.

**Modules:**
- Reporting
- Notifications

**Tasks:**
1. **Reports:**
   - Daily cash report (per branch).
   - Daily sales report (per branch, per salesperson).
   - Stock summary report.
   - Transfer history report.
   - Returns report.
   - Damaged stock report.
   - Courier settlement report.
   - Salesperson performance (today only for non-admin).
   - Audit log report (admin: all; supervisor: own branch today).
   - Monthly ledger report (admin).

2. **Dashboards:**
   - Admin dashboard (all-branch overview).
   - Supervisor dashboard (own branch today).
   - Salesperson dashboard (own today).
   - Online supervisor dashboard (online channel today).

3. **Scheduled email reports:**
   - Configure recipient, schedule, report type.
   - Daily cash report email. **Anchor (WF-14 step 9, `@deferred(Phase 9)` recorded by Session 6.4 in `CashClosingService`'s docblock):** the `CashClosingSubmitted` domain event (closing id, branch, date, expected/counted/discrepancy) is the documented consumer hook — Phase 9's notification scheduler subscribes to it and renders the per-branch daily cash report; no scheduler or mail path exists in Phase 6.
   - Monthly ledger report email.
   - PDF/HTML email attachment.

4. **Inventory alerts:**
   - Alert configuration.
   - In-app notifications.
   - Email alerts for critical issues.

5. **Search vs. report boundary:**
   - Search endpoints (any date, single record).
   - Report endpoints (today only for non-admin).

**Deliverables:**
- All key reports generate correctly.
- Dashboards show role-appropriate data.
- Scheduled emails send at configured times.
- Alerts trigger for configured patterns.
- Search works any date; reports respect today-only restriction.

**Exit criteria:**
- Daily cash report email tested.
- Monthly ledger report tested.
- Role-based report access enforced (supervisor cannot see historical).
- Search vs. report boundary tested.
- Alert pattern detection tested.

---

### Phase 10: Hardening & Deployment (2-3 weeks)

**Goal:** Final testing, security review, deployment, and training.

**Tasks:**
1. **Testing:**
   - Complete test suite execution.
   - Concurrency tests.
   - Permission tests.
   - Acceptance criteria verification.
   - Performance testing.
   - User acceptance testing (UAT).

1b. **CI pipeline stand-up (from docs/16 §Risk 5 finding — the repository currently has no GitHub Actions workflow):**
   - GitHub Actions workflow running the three suites (Unit + Feature + Concurrency) on PostgreSQL 16.
   - The Concurrency suite is adopted verbatim — it is deterministic and CI-safe by design (ConcurrencyTestCase, bounded lock_timeout).
   - Optional decision point: an OS-level parallel-process concurrency harness is NOT mandatory (the two-connection contention pattern is accepted evidence — docs/16 §Risk 5); build one only if production incidents justify it.

1c. **Load & stress testing (mandatory pre-launch):**
   - Production-like load testing of POS sale, transfer lifecycle, and stock browsing at projected volumes.
   - Includes the `transfer_requests.requested_at` index re-check from docs/16 §Session R4 if not already triggered in Phase 7.

2. **Security review:**
   - No-auto-logout decision review.
   - Backup strategy review (weekly vs. daily).
   - Tax compliance review (no-tax invoice).
   - Penetration testing (basic).
   - Security checklist verification.

3. **Deployment:**
   - Production server setup.
   - Nginx, PHP-FPM, PostgreSQL configuration.
   - SSL certificate.
   - Backup configuration.
   - Queue worker setup.
   - Scheduler setup.

4. **Data migration (if applicable):**
   - Opening stock entry.
   - Customer data migration.
   - Product catalog migration.

5. **Training:**
   - Admin training (full system).
   - Supervisor training (branch operations).
   - Salesperson training (POS, customer, cash).
   - Online team training (online orders, courier).

6. **Go-live:**
   - Final smoke test.
   - Monitor for issues.
   - Support during first week.

**Deliverables:**
- All tests pass.
- Security review completed.
- Production environment deployed.
- Users trained.
- System goes live.

**Exit criteria:**
- All acceptance criteria met.
- Security checklist verified.
- Production deployment successful.
- Smoke test passes.
- Users trained and supported.

---

## 3. Module Development Order (Detailed)

### Priority 1 — Critical Path (must build first)
1. Identity & Access (Phase 0-1)
2. Organization (Phase 1)
3. Catalog (Phase 1)
4. Inventory core (Phase 1)
5. Audit (Phase 1)
6. Purchasing & Barcode (Phase 2)
7. Sales POS (Phase 3)
8. Transfers (Phase 3)
9. Customers (Phase 3)

### Priority 2 — Core Business Operations
10. Online Orders (Phase 4)
11. Courier Reconciliation (Phase 4)
12. Returns (Phase 5)
13. Damaged Stock (Phase 5)
14. Cash & Payment (Phase 6)
15. Expenses (Phase 6)
16. Supplier Payments (Phase 6)

### Priority 3 — Control & Optimization
17. Stock Count (Phase 7)
18. Offline POS (Phase 8)
19. Reporting (Phase 9)
20. Notifications (Phase 9)

### Priority 4 — Hardening
21. Performance optimization (Phase 10)
22. Security hardening (Phase 10)
23. Deployment (Phase 10)
24. Training (Phase 10)

---

## 4. Risk Management

### 4.1 Key risks

| Risk | Probability | Impact | Mitigation |
|---|---|---|---|
| Concurrency bugs in POS sale | Medium | High | Thorough concurrency testing; row-level locking |
| Offline sync conflicts | High | Medium | Conflict detection and admin resolution workflow |
| Serial number duplication | Low | Critical | Advisory locking; unique constraint |
| Performance degradation at scale | Medium | High | Current-stock projection; summary tables; partitioning |
| Permission bypass | Low | Critical | Server-side enforcement; policy tests; security review |
| Data loss (backup failure) | Medium | Critical | Backup testing; daily offsite recommendation |
| User adoption resistance | Medium | Medium | Training; simple UI for salesperson role |

### 4.2 Contingency plan

- If concurrency issues arise: add more tests, consider optimistic locking with retry.
- If offline sync is too complex: defer offline POS to a later release; require internet.
- If performance is an issue: add Redis cache, read replica, earlier than planned.
- If security review finds issues: address before go-live; delay go-live if necessary.

---

## 5. Milestone Summary

| Milestone | Target Week | Phase Complete |
|---|---|---|
| M1: Project setup complete | Week 2 | Phase 0 |
| M2: Foundation (users, products, inventory) working | Week 6 | Phase 1 |
| M3: Purchasing & barcode generation working | Week 10 | Phase 2 |
| M4: POS sales & transfers working | Week 15 | Phase 3 |
| M5: Online orders working | Week 19 | Phase 4 |
| M6: Returns & damaged stock working | Week 23 | Phase 5 |
| M7: Cash & finance working | Week 27 | Phase 6 |
| M8: Stock control working | Week 30 | Phase 7 |
| M9: Offline POS working | Week 33 | Phase 8 |
| M10: Reporting working | Week 36 | Phase 9 |
| M11: Go-live | Week 39 | Phase 10 |

**Note:** Duration estimates are for a small development team (1-2 developers). Adjust based on team size and experience.

---

## 6. Post-Launch Roadmap (Future Phases)

### Future Phase A: Mobile App
- Native mobile app for supervisors (dashboard, approvals).
- POS tablet optimization.

### Future Phase B: Advanced Reporting
- Custom report builder.
- Business intelligence dashboards.
- Trend analysis.

### Future Phase C: Integration
- Courier API integration (when courier is formalized).
- Payment gateway integration (bKash, Nagad APIs).
- E-commerce platform integration (Facebook, website).

### Future Phase D: Advanced Inventory
- Minimum stock thresholds and auto-replenishment alerts.
- Demand forecasting.
- Seasonal planning.

### Future Phase E: HR Module
- Attendance tracking (self check-in, GPS, biometric).
- Leave management.
- Payroll processing.
- Employee loans and advances.

### Future Phase F: Accounting
- Full double-entry accounting.
- General ledger.
- Balance sheet and profit & loss.
- Tax calculation and filing.

---

## 7. Development Conventions

### 7.1 Git workflow

- `main` branch: production-ready code.
- `develop` branch: integration branch.
- Feature branches: `feature/{module}-{description}`.
- Pull requests required for merge to `develop`.
- CI must pass before merge.

### 7.2 Code review

- All PRs reviewed by at least one other developer.
- Critical modules (Inventory, Sales, Cash) reviewed by lead developer.
- Security-sensitive changes reviewed by security-focused reviewer.

### 7.3 Testing requirements

- Every PR includes tests for new functionality.
- Tests must pass before merge.
- Coverage threshold: 80% for critical modules.
- Concurrency tests for inventory and sales modules.

### 7.4 Documentation

- Code comments for complex business logic.
- API endpoints documented (this document + OpenAPI spec in future).
- Module README files.
- Change log per release.

---

## 8. Team Requirements

### 8.1 Minimum team

| Role | Count | Responsibilities |
|---|---|---|
| Lead Developer | 1 | Architecture, critical modules, code review |
| Backend Developer | 1 | Module implementation, tests |
| Frontend/UI Developer | 1 (part-time or shared) | Livewire components, Blade views, CSS |

### 8.2 Recommended team (for faster delivery)

| Role | Count |
|---|---|
| Lead Developer / Architect | 1 |
| Backend Developers | 2 |
| Frontend Developer | 1 |
| QA / Tester | 1 (part-time) |
| DevOps (for deployment) | 1 (part-time or contracted) |

---

## 9. Success Criteria

### 9.1 Go-live criteria

- All Phase 1-10 modules implemented and tested.
- All acceptance criteria (AC-1 to AC-50) met.
- Security review completed.
- Production environment deployed and smoke-tested.
- Users trained.
- Backup tested.

### 9.2 Post-launch success metrics

- System uptime: 99%+ (excluding planned maintenance).
- POS sale completion time: < 500ms average.
- No data integrity issues (no duplicate sales, no missing garments).
- User satisfaction: salespersons find the UI simple and fast.
- Admin has all reports needed for management and tax compliance.

---

*End of Development Roadmap*
