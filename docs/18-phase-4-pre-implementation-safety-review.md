# Phase 4 — Pre-Implementation Safety Review (Session 4.0 GATE)
## Nondon ERP Development Plan

**Version:** 1.0
**Date:** 29 November 2026
**Executes:** `docs/16-phase-3-remaining-risks-remediation-plan.md` §Session R5 (the owner-mandated Phase 4 gate)
**Session:** 4.0 of `docs/17-phase-4-session-breakdown.md` — **no Phase 4 feature code exists in this diff**
**Codebase state reviewed:** `main` @ the docs-only commit preceding this review; working tree clean; zero application/schema/route changes by this session.

**GATE VERDICT: PASS — all five items CHECKED. Session 4.1 may begin.**

---

## 0. Verification Environment (honesty note)

The sandbox machine was recycled between the docs/17 commit and this review. The environment was rebuilt from the pushed repository and the baseline re-verified before any evidence was collected — so every result below comes from THIS machine, fresh:

| Step | Result |
|---|---|
| Clone from GitHub | `main = c1f505b` (docs/17 commit), clean tree |
| Runtime | PHP 8.4.23 (static build, identical version to prior environment), Composer 2.11.3 |
| Database | PostgreSQL 16.4 on 127.0.0.1:5432; `nondon_app` / `nondon_test` recreated; role `nondon_app` re-granted |
| Per-machine setup steps | `vendor:publish --tag=permission-migrations` (documented in `.gitignore` — the Spatie migration is intentionally uncommitted), `bun install && bun run build` (Vite manifest), storage framework dirs, `.env` |
| Baseline regression | **961 passed / 2,864 assertions, exit 0, 151.5s** on a fresh-migrated `nondon_test` — exact match with the pre-recycle baseline |
| Pint | 270 files PASS |

The suite is the owner's non-negotiable acceptance evidence (docs/16 §5): "tests pass" means these 961 tests, run fresh, on PostgreSQL — re-proven on the rebuilt machine before this review.

---

## 1. Checklist Item 1 — Online Order Reservation Follows the ONE Locking Convention

**Verdict: CHECKED — no new garment writer will be introduced by Phase 4; the convention is mechanically enforced.**

### 1.1 Writer inventory re-run (29 November 2026, current HEAD)

The docs/16 §R1 fact-base searches were re-executed. Every reference to garment state outside the sanctioned paths is a **READ** (filters, queries, exception payloads, comments, migration definitions); there is **no write path** outside the allow-list:

| Writer of `garments.current_status` | Verdict |
|---|---|
| `GarmentIdentityService` (creation → initial `available`) | Sanctioned (ADR-020 §5 — rows are new, no contention possible) |
| `InventoryMovementService::record()` | Sanctioned — the ONLY mutation path |
| `Garment` model | **Write-free** — zero `->update()` / `::create` / `->increment` / `->decrement` calls in the model (the R1 legacy mutators remain deleted; grep exit 1) |
| `ReceivingService` bulk update | Sanctioned — bookkeeping FK only, never touches status (guard-test allow-list annotation) |
| Everything else in `app/` (Sales, Transfers, Purchasing, Livewire components, migrations) | Reads only — verified by scan |

**Mechanical enforcement:** `tests/Unit/Architecture/GarmentWriterGuardTest.php` — source-scan guard + self-test + model-write-free assertion + allow-list discipline — **PASS** (see §6 evidence). A Phase 4 session that introduces a bypass writer FAILS the suite; the convention cannot be silently eroded.

### 1.2 The two reference implementations hold the same convention (line-level evidence)

**SaleService** (`app/Modules/Sales/Services/SaleService.php`):
- Lines 154-165 — **Pass 1:** `Garment::whereIn(...)->orderBy('id')->lockForUpdate()` — every cart garment locked in deterministic ascending-id order (deadlock freedom), inside the transaction.
- Lines 167-185 — re-verification INSIDE the lock (`canBeSold()` + branch), the post-lock re-validation ADR-020 §3 requires.
- Lines 187-199 — **Pass 2:** state mutated only via `InventoryMovementService::record()`.

**TransferService** (`app/Modules/Transfers/Services/TransferService.php`) — **the service Phase 4's confirmation will call:**
- Lines 96-125 — `createRequest()` runs in `DB::transaction`, calls `lockGarmentsByIds()` then re-verifies availability + branch INSIDE the lock before reserving.
- Lines 590-614 — the concurrency primitives: `lockRequest()` (`lockForUpdate` on the transfer row, line 592) and `lockGarmentsByIds()` (`orderBy('id')->lockForUpdate()`, lines 613-614).
- Lines 143-152 — reservation via `record(TYPE_RESERVATION, reference_type: 'transfer_request')`.

**Phase 4 design consumes these, it does not duplicate them:** per docs/17 §3.6 decision 1, `OnlineOrderService::confirm()` (Session 4.2) creates its per-item transfer requests THROUGH `TransferService::createRequest()` inside one outer transaction, and courier dispatch (Session 4.6) marks garments sold through `record('sale')` — i.e., **Phase 4 adds zero new writers**. This is exactly the state the guard test + ADR-020 protect.

### 1.3 Contention evidence that the primitive works

`tests/Concurrency/TransferConcurrencyTest.php` — real two-connection PostgreSQL row-lock contention (no simulation): sale-vs-transfer, transfer-vs-transfer, cancel-vs-reserve, lock-ordering discipline — **PASS** (§6). Session 4.2 must extend this harness with online-order cases (POS-sale-vs-confirm, transfer-vs-confirm, confirm-vs-confirm) — already an explicit acceptance criterion of docs/17 Session 4.2 and a Phase 4 exit criterion in docs/11.

---

## 2. Checklist Item 2 — Reservation Release on Failure/Expiry, With Ownership Checks

**Verdict: CHECKED — every release path is ownership-checked; the ADR-008-vs-sweeper decision is recorded (§2.3).**

### 2.1 The ownership check exists and is enforced at every release point

`TransferService` (all inside `DB::transaction`, under garment row locks):

| Path | Ownership verification | Evidence |
|---|---|---|
| `cancel()` (pending/approved → release all reservations) | Actor must be requester or admin (line 526); state guard `canCancel()` (line 533); **per-garment `isReservedForRequest($garment, $request->id)`** before releasing (lines 546-547) — the release movement only fires if the reservation belongs to THIS request | Lines 523-576; release via `record(TYPE_RESERVATION_RELEASE, reference: transfer_request)` lines 548-557 |
| `reject()` (approved-request rejection → release) | Same `isReservedForRequest` pattern | Line 247 region |
| `dispatch()` | Re-verifies every garment is STILL reserved **for this request** before dispatching (lines 316-317) — a stale reservation cannot be dispatched | Lines 300-364 |
| Cancel-vs-reserve race | Proven by real contention: the competitor's new reservation and the cancellation cannot both win | `TransferConcurrencyTest` — cancellation versus new reservation — PASS |

Consequence for Phase 4: `OnlineOrderService::cancelOrder()` (Session 4.3) and manual release (permission `online.reservation.release`) are REQUIRED by docs/17 to route through these ownership-checked paths — releasing another operation's reservation is structurally impossible, and 4.3's acceptance criteria include the negative test proving it.

### 2.2 Release on payment failure — Phase 4 mapping

Phase 4 has no automated gateway (docs/02 §webhooks — future), so there is no "payment failed" webhook that must trigger release. The release triggers are: **order cancellation** (all pre-dispatch states, Session 4.3), **manual release** (supervisor/admin, reason-required), and **transfer lifecycle** (already proven above). Reservations therefore cannot be orphaned by a payment flow that does not exist yet; when the webhook phase arrives, its controller must call the same ownership-checked release — this requirement is recorded here and referenced from docs/17 Appendix B-4.

### 2.3 DECISION RECORD — ADR-008 vs. the sweeper question (docs/16 §R5 item 2 required this in writing)

**Question:** docs/16 §R5 asks for "a scheduled sweeper (or explicit TTL) decision … reservations must never be orphaned forever". ADR-008 says NO automatic reservation expiry — manual release only. These must be reconciled explicitly.

**Decision: ADR-008 STANDS. No sweeper, no TTL, in Phase 4.**
- Rationale: ADR-008's business rationale (expiry duration depends on customer commitment; auto-release breaks customer promises) is the owner's explicit clarification and has not changed. The orphan risk docs/16 worried about is a *crashed payment flow* risk — and Phase 4 has no automated payment flow to crash (§2.2). The realistic orphan source is human forgetfulness.
- Mitigations chosen (in scope): (a) reservation counts are already visible per branch (`ReservationBoard`, Phase 1/3); (b) **reservation-age visibility** — Session 4.4 surfaces "reserved for Xh" on order items with live reservations (docs/17 §3.6 decision 2), making stale reservations visible before they become a problem; (c) manual release is permissioned, reason-required, and audited (Session 4.3).
- Re-visit trigger: if production evidence shows forgotten reservations causing stock blockage, the sweeper idea returns as a **decision with an ADR amendment** — not a silent code addition. Until then, a sweeper is REJECTED.

---

## 3. Checklist Item 3 — Payment "Callback" Idempotency

**Verdict: CHECKED — the manual-recording design is double-submit-safe by state machine + row lock + DB backstop; the replay test is a named Phase 4.7 acceptance criterion; the webhook extension point is recorded (§3.2).**

### 3.1 The Phase 4 reality and the design that satisfies the requirement

The docs/11 exit criterion ("payment callback replay test green — identical callback fired twice → exactly one sale, one stock deduction") was written against a possible automated gateway. The authoritative design docs say Phase 4 has NO gateway integration:

- docs/02 (Architecture): "Courier/payment gateway webhooks (**future**)".
- docs/01 rule 22: full advance only, no partial advances — payments are staff-recorded events.
- WF-8/WF-9/WF-16: payments tracked as order-level status (`unpaid → advance_received`, `cod_pending → cod_settled`), settled manually against courier statements (ADR-011).

Therefore the idempotency requirement is delivered as **idempotent manual recording** — and importantly, a payment recording is a **status write on the order row, NOT a stock operation**: no sale and no stock deduction can ever be duplicated by a payment replay, because the only stock-deducting operation is courier dispatch (Session 4.6), which is guarded by its own state machine (`transfers_received` → `courier_dispatched`, one-way, lock-protected).

**The design (docs/17 §3.6 decision 4, binding on Session 4.7):**
1. `OnlinePaymentService::recordAdvance()` takes `lockForUpdate()` on the order row — concurrent double-clicks serialize.
2. State machine: recording only legal from `unpaid`; a second recording is rejected naming the current status — zero side effects.
3. **DB backstop** (docs/16 §R5 explicitly requires more than application logic): a partial unique index enforces one advance record per order, so even a bug-raced write cannot produce two payments.
4. Every payment event audited with actor + reference; a replay leaves exactly ONE state change and ONE audit row.
5. **The named test** (4.7 acceptance criteria): "identical recording fired twice → second rejected, exactly one state change, one audit row" — the direct analogue of the callback-replay test, plus a two-connection race variant proving exactly-one-winner.

### 3.2 EXTENSION POINT RECORD — future gateway webhooks (docs/16 §R5 / docs/17 Appendix B-4)

When a gateway is introduced (post-Phase 4), its callback controller MUST: (a) route through `OnlinePaymentService` behind the same state machine; (b) carry a gateway-reference **idempotency key** with a unique index (gateway transaction id) so gateway retries are no-ops; (c) never deduct stock directly — stock changes only via the dispatch state machine. The 4.7 service structure is built to accept this without rework. Recorded here so the future session inherits a written contract, not folklore.

---

## 4. Checklist Item 4 — No Unknown Movement Types Enter in Phase 4

**Verdict: CHECKED — R2's rejection guard is green; Phase 4 introduces ZERO new movement types; every type Phase 4 uses is already registered and state-machine-mapped.**

### 4.1 The guard

`InventoryMovementService::record()` — `assertKnownType()` is the FIRST check (line 111), before the state-machine guard; an unknown type throws `InvalidArgumentException` (lines 190-193) writing NOTHING (no ledger row, no garment change, no projection write, no audit). Named tests: `InventoryMovementValidationTest` — unknown-type rejection with zero writes; ungoverned-set derived from the real map via reflection; extension point proven still open — **PASS** (§6).

### 4.2 The complete Phase 4 movement-type inventory (all five, all pre-registered)

| Phase 4 operation | Movement type | Registered | `ALLOWED_FROM_STATUSES` mapping | Evidence |
|---|---|---|---|---|
| Order confirmation (via `TransferService::createRequest`) | `reservation` | `InventoryMovement.php` line 63 | `[available]` (line 41) | Used by WF-6 today |
| Transfer lifecycle (approve/dispatch/receive) | `transfer_dispatch` / `transfer_receive` | lines 61-62 | `[reserved]` (45) / `[in_transit]` (48) | Used by WF-7 today |
| Cancellation / manual release | `reservation_release` | line 64 | `[reserved]` (42) | Used by cancel/reject today |
| Courier dispatch to customer (WF-9) | `sale` (reference_type `online_order`) | line 65 | `[available, clearance]` (38) | Same mapping POS uses — garment is `available` at the online channel when dispatched |

**No new type is needed in Phase 4** — docs/17 §3.6 decision 3 makes this binding: if a session discovers a type it believes it needs, it must register it in `InventoryMovement::TYPES` + map it in `ALLOWED_FROM_STATUSES` **with tests, in that session**, and update docs/17 §3.6 decision 3. Unknown types remain structurally rejected by the R2 guard regardless.

---

## 5. Checklist Item 5 — Extension Points Preserved (Projection / Index Plans for New Screens)

**Verdict: CHECKED — every new read-heavy screen has an index plan; the R3 consistency test extension is committed to; the Phase 7 projection-migration hook is restated.**

### 5.1 Index plan for Phase 4 screens (from docs/03 — verified against §3.8/§3.11)

| Screen / query | Index plan | Status |
|---|---|---|
| Online order list (status filter, pagination) | `idx_online_orders_status` (docs/03 §3.8 line 633) | Defined — created in Session 4.1 migration |
| Order-by-customer lookups (history, order list filter) | `idx_online_orders_customer` (§3.8 line 634) | Defined — 4.1 |
| Order-number uniqueness + lookup | `order_number VARCHAR(50) UNIQUE` (§3.8 line 610) | Defined — 4.1 |
| Item sync lookup (transfer → order item, Session 4.5 listener) | index on `online_order_items.transfer_request_id` | **Binding on 4.1** (docs/17 §4.1 deliverable) — docs/03 omits it; added in the module migration, not speculatively elsewhere |
| Settlement matching by tracking ref / order number | **FINDING (new, this review):** docs/03 §3.11 defines NO index on `courier_settlement_lines.courier_tracking_ref` or `online_order_id`. Settlement matching (WF-16 step 3b) is by tracking text or order number | **Decision: Session 4.8 adds `online_order_id` (FK lookup) and `courier_tracking_ref` indexes in its own migration** — in-session scope, recorded here so it is not forgotten. No speculative index before the table exists. |
| Non-admin order/settlement lists pinned to TODAY (ADR-018) | Date-range scans stay small; no `created_at` index now (same R4 logic — no speculative index; revisit under docs/11 Phase 7 trigger conditions if volumes justify) | Accepted |

No Phase 4 screen scans base tables unbounded: order list is server-side paginated 25/page (docs/17 §4.4, with a no-N+1 query-count test); settlement lines are per-settlement (bounded); the cross-branch availability reads reuse `StockQueryService` (purchase-cost-safe, index-backed).

### 5.2 Consistency-test extension commitment

`tests/Feature/Inventory/ProjectionConsistencyTest.php` (R3's three-way oracle: browser aggregate / projection / ledger + `reconcile()` zero-drift) is **PASS today** (§6). Session 4.6 adds an online-dispatch case to the battery (garments sold via `record('sale', reference 'online_order')` must leave the three-way agreement exactly intact), and Session 4.9 asserts it stays green alongside the full suite. The guards-never-half-write property is thereby extended to the new sale path **before** Phase 7's projection migration of the browser (docs/16 §3 row 1; the migration itself stays a Phase 7 deliverable with R3 as its safety net).

### 5.3 Fast-read projection ownership

`garment_current_stock` remains the single fast-read projection (ADR-004). Phase 4 adds NO second projection, NO cached stock reads (docs/06: never cache real-time stock), and NO direct writes to the projection outside `InventoryMovementService` (enforced by the guard test + the R1 model-write-free state). Reservation display continues through the projection's reservation columns — which Phase 4 leaves `transfer_request`-referenced (docs/17 §3.4; ADR-006), so the existing board and consistency tests remain exactly valid.

---

## 6. Evidence (fresh runs, this machine, 29 November 2026)

| Check | Command target | Result |
|---|---|---|
| Named evidence tests | `GarmentWriterGuardTest` + `TransferConcurrencyTest` + `InventoryMovementValidationTest` + `ProjectionConsistencyTest` | **47 passed / 246 assertions** |
| Full regression (fresh-migrated PostgreSQL `nondon_test`) | `vendor/bin/pest` | **961 passed / 2,864 assertions, exit 0, 151.5s** |
| Style | `vendor/bin/pint --test` | **270 files PASS** |
| Writer inventory scan | `rg current_status` + model write-call grep | Zero write paths outside sanctioned set (§1.1) |
| Diff discipline | `git status` / `git diff --stat` for this session | **docs-only** (`docs/18` new; `docs/11`, `docs/16`, `docs/17` tracker/status annotations) — no app/, schema, route, or test changes |

---

## 7. Gate Checklist — Final

| # | docs/16 §R5 item | Verdict | Evidence anchor |
|---|---|---|---|
| 1 | Online order reservations use the ADR-020 convention (same primitive as SaleService/TransferService, contention-proven) | **CHECKED** | §1 — writer inventory re-run clean; both services verified at line level; guard test green; Phase 4 consumes (not duplicates) the primitive |
| 2 | Reservations released on failure/expiry with ownership checks — never orphaned; sweeper decision recorded | **CHECKED** | §2 — ownership check at every release point (lines cited); DECISION: ADR-008 stands, sweeper rejected, age-visibility mitigation |
| 3 | Payment callbacks idempotent — replay cannot duplicate sale/stock deduction | **CHECKED** | §3 — manual-recording design (state machine + row lock + DB backstop + audit); replay test named in 4.7; webhook contract recorded; payment replay is stock-neutral by construction |
| 4 | Any new Phase 4 movement type registered in `TYPES` + `ALLOWED_FROM_STATUSES` with tests | **CHECKED** | §4 — zero new types needed; all five used types pre-registered and mapped; R2 guard green |
| 5 | Fast-read extension points documented for new read-heavy screens | **CHECKED** | §5 — per-screen index plan; settlement-line index decision; consistency-test extension committed to (4.6/4.9); projection ownership unchanged |

**GATE VERDICT: PASS.** Per docs/11 §Phase 4 and docs/17 §2 rule 15, Session 4.1 (Online Orders Data Model & Order Creation Core) may now begin. The two DECISION RECORDS above (§2.3 sweeper, §3.2 webhook contract) and one implementation finding (§5.1 settlement-line indexes → Session 4.8) are binding inputs to their sessions.

---

## 8. Traceability

| Source | Consumed by |
|---|---|
| docs/16 §Session R5 checklist (5 items) | This document's §1-§5 |
| docs/17 §3.6 decision 1 (consume TransferService/record) | §1 |
| docs/17 §3.6 decision 2 (ADR-008 stands, age visibility) | §2.3 |
| docs/17 §3.6 decision 3 (no new movement types) | §4 |
| docs/17 §3.6 decision 4 (idempotent manual recording) | §3.1 |
| docs/11 §Phase 4 gate line | This document + the docs/11 annotation in the same commit |
| docs/15 §F / docs/16 §5.1 (the five documented limitations) | Re-verified not compounded: R1 guard green (§1), R2 guard green (§4), R3 consistency green (§5.2) |
