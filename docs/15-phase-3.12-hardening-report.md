# Phase 3.12 — Production Hardening Report
## Nondon ERP Development Plan

**Version:** 1.0
**Date:** 29 November 2026
**Session:** 3.12 (Production Hardening, Concurrency Safety & Audit Completion)
**Trigger:** Professional audit of Sessions 3.8–3.11 found production risks that must be eliminated before Phase 4 (Online Orders) builds on the transfer/reservation subsystem.
**Baseline before 3.12:** 902 tests / 2,468 assertions / Pint 264 files.
**Result after 3.12:** 943 tests / 2,740 assertions / Pint 267 files — all green on a clean migrated PostgreSQL database.

---

## A. Executive Summary

### What was wrong
1. **TransferService had no row-level locking.** SaleService locked garments with `SELECT … FOR UPDATE` and re-verified inside the lock; TransferService validated availability OUTSIDE the transaction and never locked. A concurrent POS sale and a transfer request could both read the same available garment and the second writer would blindly overwrite the first (`reserved` over `sold` or vice versa). Two concurrent transfer requests could also double-reserve one garment.
2. **The Session 3.11 "concurrency" test was sequential replay** — cashier A committed fully before cashier B attempted. It proved stale-status rejection, not contention.
3. **Test T4 (receiving a non-dispatched transfer) was dead** — its `try/catch(Exception)` swallowed PHPUnit's own `fail()` and passed even with the guard removed.
4. **Receiving semantics gaps:** excess-only final status never asserted; quantity-mode "first N by serial" never verified WHICH garments; mixed shortage+excess was recorded as ONE ambiguity-typed row (type=shortage with both id arrays filled) and never tested.
5. **Audit gaps:** `transfer.cancel` never audited-asserted; `customer.update` never exercised; per-movement-type audits not verified; `customer.merge` audit recorded the ambient session user instead of the acting admin; no proof that rolled-back transactions leave no audit rows.
6. **SaleCompleted event** was dispatched by production code but never tested (success payload, exactly-once, failure paths).
7. **Sensitive-data tests** covered 3 of 5 roles with an unlinked (unleakable) supplier fixture and no admin-positive `withPurchaseCost()` case.
8. **Transfer-history deliverable from the 3.8 plan was never built** (TransferList had only status/direction filters).
9. **InventoryMovementService accepted any transition on any state** — e.g. a sale movement on a reserved garment would silently corrupt the ledger/projection.
10. **Performance:** projection updated via 3 redundant `fresh()` SELECTs per garment movement; ReservationBoard rendered a `Branch::find()` per branch group (N+1); CrossBranchStockBrowser loaded the full unbounded aggregate into memory.
11. **Latent admin bug (found by the new tests):** the TransferList branch scope `(from_branch_id = 0 OR to_branch_id = 0)` applied to the admin too — the admin transfer list was ALWAYS empty.
12. **`route:list` broken:** the `App\Http\Controllers\Controller` base class was missing (removed in the Phase 0 modular refactor, still referenced by Identity's AuthController).

### What was fixed
All of the above — see §B. No schema changes were required.

### What remains unresolved
Nothing critical. Documented, deliberate limitations: §F.

### Is Phase 4 safe to begin?
**READY WITH DOCUMENTED LIMITATIONS** — no unresolved critical risks. The reservation primitive (the foundation Phase 4 online orders will reserve against) is now row-lock safe and proven by real PostgreSQL contention tests.

---

## B. Issue-by-Issue Results

| # | Original issue | Root cause | Files modified | Solution | Tests added | Verification |
|---|---|---|---|---|---|---|
| 1 | TransferService no locks; lost-update race between sale and transfer; double reservation | Availability validated outside the transaction; no `lockForUpdate`; no reservation-ownership check | `app/Modules/Transfers/Services/TransferService.php` (rewritten), `app/Modules/Sales/Services/SaleService.php` | Lock hierarchy: request row → garment rows in ascending id order; re-validate AFTER lock; ownership via `garment_current_stock.reservation_reference_*`; audit events inside transaction; domain events after commit; SaleService moved to a single deterministic `whereIn … order by id asc for update` pass | `tests/Concurrency/TransferConcurrencyTest.php` (5 tests) + strengthened `SaleServiceTest` lock test | Real PostgreSQL 55P03 contention tests green |
| 2 | Sequential test labelled "concurrent" | No competing transaction ever held a lock | `tests/Concurrency/TransferConcurrencyTest.php` (new), `tests/ConcurrencyTestCase.php` (new), `tests/Pest.php`, `phpunit.xml` | Two independent connections; competitor holds `FOR UPDATE` on connection B; service on connection A fails with SQLSTATE 55P03 (`lock_timeout`); after commit/rollback the retry proves committed-state invariants. Dedicated `ConcurrencyTestCase` without RefreshDatabase (its outer transaction hides committed rows from connection B); afterEach rolls back leaked alt transactions and truncates with a bounded `lock_timeout` so a failure can never hang the suite | Sale-vs-transfer, transfer-vs-transfer (both directions), cancel-vs-reserve, lock-ordering shape | 5/5 green; no sequential replay labelled concurrent |
| 3 | Dead test T4 | `catch (Exception)` caught `AssertionFailedError` from `fail()` | `tests/Feature/Transfers/TransferReceivingTest.php` | Asserts the mount error bag; force-feeds `confirmReceipt` (service re-locks + re-validates → refusal); asserts zero mutations | rewritten in place (now strictly stronger) | 17/17 file green |
| 4a | Excess-only final status unasserted | Missing test | `tests/Feature/Transfers/TransferReceivingTest.php` | New test: excess-only → `partially_received`, one excess row, only dispatched garments moved | 1 | Green |
| 4b | Quantity-mode serial order unverified | Missing test | same | Controlled serials (`26-00001…00004` shuffled vs id order); asserts the EXACT received garment ids in serial order + per-garment movements (transfer_receive vs missing_report) | 1 | Green |
| 4c | Mixed shortage+excess ambiguity | Single row typed `shortage` carrying both id arrays | `app/Modules/Transfers/Services/TransferService.php`, receiving test | receive() now records TWO rows for the mixed case (one shortage with missing ids, one excess with excess ids; disjoint; shared reason) — single-type behaviour unchanged (backward compatible; no historical mixed rows existed) | 1 (mixed) + shortage/excess coverage retained | Green |
| 5 | Audit gaps | `transfer.cancel`/`customer.update` unexercised; merge event lacked actor | `tests/Feature/Phase3IntegrationTest.php` (audit block rewritten), `tests/Feature/Customers/CustomerHistoryMergeTest.php`, `app/Modules/Customers/Services/CustomerService.php` | Full audit block: exercises customer.update (Auditable trait) + transfer.cancel; per-movement-type audit assertions (6 types); actor attribution; before/after values; no-duplicate; rolled-back-transaction-atomicity tests (3 failure paths, zero audit rows). Merge event now passes `user_id => $actor->id`; payload (moved_invoice_ids/count, duplicate, primary) pinned | 2 new integration tests + payload test | 7/7 audit + 20/20 customer tests green |
| 6 | SaleCompleted untested | Missing tests | `tests/Feature/Sales/SaleServiceTest.php` | Exactly-once dispatch carrying the COMPLETED invoice; below-minimum / unavailable-garment / short-payment paths dispatch nothing (Phase 6 cash-ledger safety) | 4 | 36/36 green |
| 7 | Sensitive-data tests partial | 3/5 roles; unlinked supplier; no admin-positive | `tests/Feature/Inventory/CrossBranchStockTest.php` | Real supplier→purchase→garment chain; all 5 roles assert no cost/supplier/supplier-id in HTML; query-level guard (aggregate SQL never selects cost/supplier); admin-positive `withPurchaseCost()` garment view + `sensitive_data.view` audit; non-admin model-level hidden check | 3 (replaced/extended 1) | 25/25 green |
| 8 | Transfer-history deliverable never built | 3.8 plan text vs acceptance-checklist mismatch | `app/Modules/Transfers/Http/Livewire/Transfers/TransferList.php`, `resources/views/livewire/transfers/list.blade.php`, `tests/Feature/Transfers/TransferUiTest.php` | Date-from/date-to filters on requested_at; non-admins PINNED to today server-side (ADR-018 — crafted updates ignored; inputs disabled + hint); admin any range; fixed latent admin branch-scope bug (admin list was always empty); direction filter only for branch-scoped users | 3 | 30/30 green |
| 9 | Movement state machine absent | `record()` never validated from-status | `app/Modules/Inventory/Services/InventoryMovementService.php`, `tests/Feature/Inventory/InventoryMovementValidationTest.php` (new), fixtures fixed in `MovementLedgerTest.php` + `StockVisibilityTest.php` | `ALLOWED_FROM_STATUSES` map for every implemented workflow type; illegal transitions rejected BEFORE any write (no movement/garment/projection/audit); unmapped types (Phases 5–8) unrestricted by design; 3 test fixtures corrected to walk legal WF-7 prefixes (fixtures were unrealistic, tests unchanged in intent) | 18 | Green |
| 10 | Performance | Redundant queries | `InventoryMovementService.php`, `ReservationBoard.php` + blade, `CrossBranchStockBrowser.php` + blade, `CrossBranchStockTest.php` | Projection uses in-memory state (no 3× `fresh()`); ReservationBoard branch headers in ONE batched query; browser server-side paginated (25/page, SQL HAVING narrowing) with `aggregateRows()` kept unbounded for programmatic consumers | 2 query-count/pagination tests | 25/25 green |
| 11 | Admin transfer list always empty (latent) | Branch scope applied to admin (`from=0 OR to=0`) | `TransferList.php` | Scope skipped for admin; direction filter only for branch-scoped users | covered by 3.12.8 tests | Green |
| 12 | `route:list` broken | Missing base Controller class | `app/Http/Controllers/Controller.php` (restored) | Standard Laravel 11 base controller restored | — | `route:list` clean; Phase 3 routes verified |

---

## C. Test Results

| Gate | Result |
|---|---|
| Full suite (clean `migrate:fresh` on nondon_test, PostgreSQL) | **943 passed, 0 failed, 0 skipped — 2,740 assertions — 149.9s** |
| Delta vs 3.11 baseline | +41 tests, +272 assertions |
| Concurrency suite (real PostgreSQL, dedicated testsuite) | 5 tests / 40 assertions — all green (SQLSTATE 55P03 verified) |
| Pint | 267 files PASS (0 style errors) |
| `php artisan route:list` | Clean; `stock/cross-branch`, `customers/merge`, `transfers/{transfer}/receive`, `transfers` verified |
| Migrations | `migrate:fresh` clean; NO schema changes made in 3.12 |

---

## D. Database and Architecture Changes

- **New migrations: none.** No schema changes were needed.
- **Changed services:** `TransferService` (locking, post-commit domain events, two-row mixed discrepancy), `SaleService` (deterministic two-pass locking), `InventoryMovementService` (state machine + projection without `fresh()`), `CustomerService` (merge audit actor).
- **Changed Livewire components:** `TransferList` (+date history, admin scope fix), `ReservationBoard` (+batched branches), `CrossBranchStockBrowser` (+pagination).
- **Changed events: none structurally** — `customer.merge` AuditableEvent now carries `user_id`.
- **Architectural decisions:**
  1. Lock hierarchy is `transfer_requests row → garment rows (ascending id)` everywhere; SaleService uses the same garment ordering — sale-vs-transfer deadlocks are structurally impossible.
  2. AuditableEvents stay INSIDE the business transaction (audit atomicity); domain events (`TransferRequested/Dispatched/Received`) fire AFTER commit (Laravel 11 convention).
  3. Real concurrency tests use a dedicated `ConcurrencyTestCase` + `tests/Concurrency` testsuite — RefreshDatabase is incompatible with multi-connection contention testing by design.
  4. Mixed shortage+excess receiving records TWO discrepancy rows (unambiguous disposition semantics for Phase 7).
  5. Movement state machine lives as a constant map in `InventoryMovementService` — the extension point for Phases 5–8 workflow types.

---

## E. GitHub Delivery

| Item | Value |
|---|---|
| Branch | `main` (no force-push) |
| Commits | See the 3.12 commit series (grouped per the suggested structure: fix/test/feat/docs) |
| Push confirmation | Pushed to `origin/main` (see push output in the delivery transcript) |
| Files changed summary | 1 service rewrite + 2 service updates + 3 Livewire components + 3 blades + 1 restored class + 12 test files (3 new) + 2 docs updated + 1 report added |

---

## F. Remaining Risks (explicit)

> **Triage note (29 Nov 2026):** the five items below were reviewed by the project owner and accepted as documented limitations where safe. The remediation plan — what is fixed now (sessions R1–R4), what is deferred with owner phases and trigger conditions, and the mandatory Phase 4 pre-implementation safety review (session R5) — lives in **`docs/16-phase-3-remaining-risks-remediation-plan.md`**, with roadmap anchors in `docs/11-development-roadmap.md`.

1. **In-lock re-validation for `createRequest` is defensive depth**: the deterministic tests prove (a) the service truly blocks on row locks (55P03), and (b) committed-state changes always reject. The narrow in-lock re-check itself only fires when state changes between the fast pre-check and the lock — inherently racy to pin deterministically; the combined guarantees are proven instead.
2. **CrossBranchStockBrowser aggregates on `garments`** rather than the `garment_current_stock` projection (the plan's letter). Functionally verified; now paginated. Consider migrating the aggregate onto the projection in Phase 7 (stock control) when counts semantics are revisited.
3. **`transfer_requests.requested_at` has no dedicated index.** Date-range filtering scans the table. Fine at Phase 3 volumes; revisit if transfer volume grows beyond ~10⁵ rows.
4. **Unmapped movement types remain unrestricted** by deliberate design until their owning phases (5–8) define their rules.
5. **Parallel-process concurrency** (real OS-level parallelism, e.g. two PHP processes) is not exercised in CI; the two-connection contention pattern used here is the deterministic, CI-safe equivalent (real row locks, real PostgreSQL semantics — no simulation of outcomes).

---

## G. Phase 4 Readiness Decision

**READY WITH DOCUMENTED LIMITATIONS.**

The single most important acceptance criterion — *two simultaneous operations cannot sell and reserve the same garment* — is now enforced by the same row-lock primitive in both SaleService and TransferService and PROVEN by real PostgreSQL contention tests. Phase 4 online orders, which will reserve garments for order fulfilment against the same primitive, can build on this safely. All documented limitations (§F) are non-critical and carry forward as noted extension points.
