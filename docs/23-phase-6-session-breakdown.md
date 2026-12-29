# Phase 6: Cash & Finance — Session Breakdown
## Nondon ERP Development Plan

**Project:** Nondon
**Version:** 1.0
**Date:** 26 December 2026
**Status:** IMPLEMENTATION COMPLETE — Sessions 6.0–6.9 all done (26 December 2026; the Progress Tracker below is the record; the phase closed at 1,923 tests / 10,919 assertions, commit `95ad1b0`)
**Phase:** 6 of 10 (Cash & Finance)
**Estimated duration:** 3-4 weeks (10 sessions)
**Depends on:** Phase 1 (Foundation) — COMPLETE, Phase 2 (Purchasing & Barcode) — COMPLETE, Phase 3 (Sales & Transfers, incl. 3.12 hardening) — COMPLETE, Phase 4 (Online Orders & Courier, incl. 4.0 gate docs/18) — COMPLETE, Phase 5 (Returns & Damaged Stock, incl. 5.0 gate docs/20 and 5.9 hardening) — COMPLETE (final suite 1,621 tests / 7,649 assertions at `6e80acc`, pushed at `779b0cc`)

---

## Progress Tracker

| Session | Status | Commit |
|---|---|---|
| 6.0 Phase 6 Pre-Implementation Safety Review (GATE) | COMPLETE | e33104f (docs/24 — gate PASS 2026-12-26) |
| 6.1 Cash & Expenses Module Skeletons — Cash Data Model, Ledger Writer & Policy Surface | COMPLETE | 2fa3519 |
| 6.2 Cash Handover Core — Initiate, Receive, Match/Mismatch, Money Movement (WF-13) | COMPLETE | be541b2 |
| 6.3 Sale-Collection Writer + Daily Cash Closing Core (WF-14) | COMPLETE | 10d18a1 |
| 6.4 Cash Discrepancy Resolution Core — Closings and Handover Mismatches (WF-15) | COMPLETE | d059cb0 |
| 6.5 Expense Core — Submission, Approval, Branch Debit, Evidence (WF-22) | COMPLETE | eddf5ed |
| 6.6 Supplier Payment Core + Supplier-Money Accrual (WF-23) | COMPLETE | 3814737 |
| 6.7 Cash UI I — Handovers, Closing, Discrepancy Queue, Accounts & Ledger Browser | COMPLETE | 275dfad |
| 6.8 UI II — Expenses, Supplier Payments, Payment-Method Admin | COMPLETE | 7839854 |
| 6.9 Phase 6 Integration & Hardening | COMPLETE | 95ad1b0 |

---

## 1. Purpose

This document splits Phase 6 (Cash & Finance) into 10 focused development sessions. Each session is a self-contained unit of work with clear deliverables, dependencies, and acceptance criteria.

**Principle: best solution, not quickest.** The same rule that governed Phases 1–5 governs Phase 6: we are building software that must stay correct for years under concurrent multi-branch use, not a demo that works once. Phase 6 touches the two surfaces where a wrong number is a wrong BUSINESS: **the append-only cash ledger** (every row is money that physically moved or was owed) and **the supplier outstanding balance** (the number the business negotiates against). It also completes a chain three phases deliberately left open: cash collected at POS has never been posted anywhere (Phase 3 parked it), refunds have debited an account that never receives (Phase 5 parked it), and supplier balances have never accrued (Phase 2 parked it). Every money-critical transaction gets its own core-service session before any UI depends on it — mirroring the Phase 2 (2.4 core → 2.5 UI), Phase 3 (3.2/3.4 core → 3.3/3.4 UI), Phase 4 (4.2 core → 4.4 UI) and Phase 5 (5.2/5.3/5.4/5.6 core → 5.5/5.7/5.8 UI) pattern.

Sessions are sequential. Each builds on the previous one. Do not start a session until the previous session is complete, tested, committed, AND pushed to GitHub (see §2 — these execution rules are non-negotiable).

**Scope boundary (what is NOT in Phase 6):**

- **Offline cash operations** are Phase 8. Every Phase 6 flow assumes online mode, exactly like returns did in Phase 5; offline handovers/closings/expenses do not exist until the sync layer exists.
- **Reporting, dashboards, cash-flow analytics, the end-of-day consolidated cashbook REVIEW report, and the scheduled daily cash report EMAIL (WF-14 step 9)** are Phase 9. Phase 6 screens are operational; the closing submit fires the existing pattern only (the email trigger gets an explicit `@deferred(Phase 9)` anchor in 6.4's commit).
- **Stock counts, adjustments, and garment-level discrepancy handling** are Phase 7. Phase 6's `adjustment` cash type adjusts CASH ACCOUNTS only (discrepancy resolution), never garments — Phase 6 introduces **zero new garment movement types** and the `GarmentWriterGuardTest` allow-list does not change.
- **Payment-gateway integrations, automated bank feeds, reconciliation imports** remain future (docs/02). Every cash movement is manually recorded by staff with double-submit-safe service guards, the same discipline Phases 4–5 used for payments and refunds.
- **Salary deductions / payroll linkage for cash shortages** are explicitly OUT (WF-15 step 5 — "no automatic salary deduction", policy). The system records facts; it never acts on them financially.
- **Full double-entry accounting, chart of accounts, profit & loss** are out (BRD §21: "not intended to be a full double-entry accounting system in the initial release"). The cash ledger is a single-entry custody ledger per account — the BRD's own boundary.
- **API endpoints** (`/api/v1/cash/...` in docs/07 §10 are referenced, not built — Livewire-first, matching Phases 1–5; the sync API belongs to Phase 8).
- **Inter-branch funding / `bank_deposit` writer** — re-deferred with a written decision (§3.7 decision 12): no Phase 6 workflow (WF-13/14/15/22/23) requires it, the Path B two-legged entry already keeps inter-account custody honest (ADR-026), and docs/03 defines no bank-deposit document. The anchor is NOT silently dropped; it moves to the Phase 9/10 planning surface with its semantics recorded.
- **HR/attendance, employee performance** (BRD §20) — never in Phase 6's scope.

---

## 2. Session Execution Rules — MANDATORY FOR EVERY SESSION (non-negotiable)

These rules exist so that no session is ever "finished" in a way that trades long-term correctness for speed. Every session, without exception, is executed according to this checklist. If a rule cannot be satisfied, the session is NOT complete. They are the Phase 5 rules (docs/19 §2) carried forward unchanged, with the Phase 6 module names substituted.

**Before writing any code:**

1. **Verify the previous work is actually done.** The previous session's row in the Progress Tracker (top of this file) says COMPLETE with a real commit hash, that commit is **pushed to GitHub**, and `git status` is clean. Then run the full Pest suite fresh — it must be green **before** you start, so any failure you see later is yours, not inherited.
2. **Read this session's plan and its acceptance criteria completely** before implementing. Re-read the referenced workflows and ADRs (WF-13/WF-14/WF-15/WF-22/WF-23, docs/03 §3.10/§3.14/§3.15/§8.2, ADR-020/021/025/026 + the ADRs this phase records, docs/16 §3, and the gate document docs/24). If the plan conflicts with reality discovered in the code, fix the plan first (update this document in the same commit) — never silently improvise.
3. **Work on a clean, freshly migrated PostgreSQL test database** for every full-suite run (`php artisan migrate:fresh --env=testing --force`, PostgreSQL — never SQLite, never in-memory). "Tests pass" always means *these* tests, run fresh, on PostgreSQL.

**While implementing:**

4. **Every acceptance criterion gets at least one named test** before the session can be marked complete. Write the tests into the test file named in the session plan, following the existing Pest conventions (`describe`/`it`, `beforeEach` seeders, `tests/Feature`, `tests/Concurrency`, `tests/Unit/Architecture`).
5. **Concurrency-critical writes follow ADR-020's discipline extended to accounts** (the `CourierSettlementService` global ordering, in force since Phase 4 and reused by 5.4/5.6): account rows are locked `lockForUpdate()` AFTER document rows and always in ascending account-`id` order when two or more accounts move in one transaction; `balance_after` is computed UNDER the lock; the ledger row and the balance mirror commit in ONE transaction (they can never drift). Number generation uses `pg_advisory_xact_lock` with the registered offsets (§3.4) — never `count()+1`.
6. **New failure found mid-session → regression test first**, then the fix. A bug fixed without a test proving the bug is a bug that will return.
7. **No test may be weakened, skipped, deleted, or loosened** to make the suite green. If a test is genuinely obsolete, the commit message must document exactly what was removed and why, with the before/after test and assertion counts (rule 12).
8. **Authorization is enforced and proven**: every new route/Livewire component is gated by a Policy + the permission tokens (`cash.handover.initiate`, `cash.handover.receive`, `cash.closing.submit`, `cash.discrepancy.resolve`, `expense.submit`, `expense.approve`, `supplier.payment.record` — all pre-declared in `RolePermissionSeeder` since Phase 1; §3.6), and the permission matrix (all 5 roles, 200 vs 403) is covered by tests in the same session that builds the route. Supplier data and purchase costs must never appear in any Phase 6 response for non-admin beyond what docs/05 §4.1 already grants — verified by test. Expense evidence files are never publicly reachable — verified by test.
9. **Every state-changing action is audited** (`AuditableEvent`/`AuditService`, inside the transaction — audit is atomic with the business write; rolled-back transactions leave no audit rows). Domain events fire only on success, only after commit (ADR-021 discipline). `AuditService::inferCategory()` must map the new action prefixes (`cash.`, `expense.`, `supplier.payment.`) to their categories — the mapping is extended in 6.1 and proven by test.
10. **No scope creep, no silent deferral.** Anything discovered that belongs to Phase 7–9 gets an explicit `@deferred(Phase N)` note plus a roadmap anchor in `docs/11-development-roadmap.md` in the same commit — never a silent omission and never a "quick fix" implementation of another phase's scope.
11. **The movement-type rule does not bind this phase — the ledger-type rule does.** Phase 6 introduces ZERO garment movement types (money-only phase; `InventoryMovementService::ALLOWED_FROM_STATUSES` and `determineToStatus()` are untouched, and `GarmentWriterGuardTest` stays at its current count). What Phase 6 governs instead is the cash ledger: every new `cash_transactions` writer (types `sale_collection`, `handover_out`, `handover_in`, `expense`, `adjustment`, `opening_balance`, `supplier_payment`) must write through the ONE sanctioned ledger service (§3.7 decision 3), and each session's guard test asserts the exact type set its flow writes — the `CourierSettlementTest` :709 / 5.4 refund-guard pattern extended to every new writer. A flow that needs a type outside its declared set fails its own test — the design is wrong, not the test.
12. **Record the numbers in the commit message**: tests and assertions before → after (baseline at planning time: **1,621 / 7,649**). If the test COUNT drops, the message must explain precisely which tests were removed and why. Coverage may only move in the direction of *stronger*.
13. **Full regression gate:** the complete Pest suite green on the freshly migrated PostgreSQL database, `./vendor/bin/pint` clean, `php artisan route:list` verified if routes changed — before the session can be marked complete.
14. **Commit with a conventional message** (`feat(cash): …` / `feat(expenses): …` / `feat(purchasing): …` / `test(phase-6): …` / `docs(phase-6): …`) and **PUSH TO GITHUB in the same session**. Unpushed sessions must never accumulate; the repository on GitHub must always reflect the true state of the work.
15. **Update the Progress Tracker** (top of this file) with the commit hash, and update `docs/11-development-roadmap.md` Phase 6 status when the phase or a major milestone completes. Update/create an ADR in `docs/10` for any architectural decision made during the session (decision without ADR is a lost decision). **Gate to the next session:** only when all rules hold does the next session start. If blocked or uncertain, STOP and document the blocker in this file's session section — a blocked session honestly recorded is professional; a session faked to completion is not.

---

## 3. Session Overview

| Session | Module | Focus | Estimated time | Depends on |
|---|---|---|---|---|
| 6.0 | (gate) | Pre-Implementation Safety Review — `@deferred(Phase 6)` anchor inventory evidenced, baseline re-verified, the Phase 6 design cruxes decided in writing → docs/24 | 2-3 hours | Phase 5 complete |
| 6.1 | Cash + Expenses | `cash_accounts` widening (`salesperson` CHECK + `user_id` + UNIQUE), module skeletons (provider slots live), `CashAccount`/`CashTransaction` model move Courier→Cash, `CashLedgerService` (the ONE sanctioned writer for all seven remaining types), policies, events, audit-category mapping — NO business flows | 3-4 hours | 6.0 |
| 6.2 | Cash | WF-13 core: `cash_handovers` migration (GENERATED discrepancy column), `CashHandoverService` (initiate → receive/match/mismatch → money movement salesperson↔branch), balance validation under lock, two-leg ledger entries, contention suite | 4-5 hours | 6.1 |
| 6.3 | Cash + Sales | The `SaleCompleted` listener (cash-method payments → salesperson account, per `sale_payments` row, online-mode only) + WF-14 core: `cash_closings` migration, expected-cash-from-ledger calculation, supervisor submit, unique(branch,date) backstop; contention suite | 4-5 hours | 6.2 |
| 6.4 | Cash | WF-15 core: admin resolution of closing discrepancies AND handover mismatches, the `adjustment` writer semantics (explicit admin action only), investigation queue, resolution audit; `@deferred(Phase 9)` for the scheduled cash-report email | 3-4 hours | 6.3 |
| 6.5 | Expenses | WF-22 core: `expenses` migration, `ExpenseNumberService` (EXP, offset 9000007), `ExpenseService` (submit → approve [branch debit under lock] / reject), evidence upload (private disk), approved-expense immutability | 4-5 hours | 6.1 |
| 6.6 | Purchasing | WF-23 core + the accrual: `supplier_payments` migration, `SupplierPaymentNumberService` (SPAY, offset 9000008), `SupplierPaymentService` (draft → confirm [main-branch debit + outstanding decrement] → reversal [counter-row + outstanding restore]), duplicate detection (flag, not block), credit-note (negative payment) for supplier returns, the receiving-side outstanding accrual (the Phase 2 flow extension) | 5-6 hours | 6.5 |
| 6.7 | Cash | WF-13/14/15 UI: handover initiate + receive screens, closing screen (expected breakdown + counted entry), discrepancy resolution queue, accounts browser + per-account ledger view (opening-balance admin action) | 4-5 hours | 6.4 |
| 6.8 | Expenses + Purchasing + Sales | WF-22/23 UI + payment-method admin: expense list/form/approval queue, supplier payment list/form/confirm + duplicate warnings + supplier outstanding display, payment-method management (deactivate/reactivate, reference flags) | 4-5 hours | 6.6 |
| 6.9 | Integration | `Phase6IntegrationTest` — the full cash vertical (sale → handover → closing → discrepancy → resolution; expense → approval → closing; payment → confirm → outstanding), 5-role permission matrix, contention consolidation, audit, sensitive data, ADR-018 day-boundary rules, fiscal-year gates, performance, documentation closure | 3-4 hours | 6.1–6.8 |

**Total:** 10 sessions, approximately 37-45 hours of focused development (3-4 weeks per the roadmap).

### 3.1 Dependency graph

```
Phase 5 (COMPLETE — returns, damaged stock, minimal cash footprint)
    │  (branch accounts EXIST + refund_disbursement writer LIVE;
    │   salesperson type/user_id ABSENT by design; sale_collection
    │   writer PARKED; suppliers.outstanding_balance never written;
    │   CashAccount/CashTransaction models live in Courier, waiting)
    ▼
6.0 PRE-IMPLEMENTATION SAFETY REVIEW (GATE — docs/24)  ← no feature code before this passes
    │  (design cruxes decided: sale-collection path, expected-cash
    │   source, mismatch money handling, supplier-money accrual,
    │   bank_deposit re-deference, ledger-writer consolidation)
    ▼
6.1 CASH + EXPENSES DATA MODEL (accounts widening, skeletons,
    │  model move, ledger writer, policies)
    │
    ├──────────────────────────────┐
    ▼                              │
6.2 Handover Core (WF-13)          │
    │  (cash_handovers; two-leg    │
    │   salesperson↔branch entries │
    │   under ascending locks)     │
    ▼                              │
6.3 Sale-Collection Writer +       │
    │  Closing Core (WF-14)        │
    │  (SaleCompleted listener;    │
    │   expected-from-ledger)      │
    ▼                              ▼
6.4 Discrepancy Resolution (WF-15) 6.5 Expense Core (WF-22)
    │  (closings + mismatches;      │  (EXP numbering; approval =
    │   adjustment writer)          │   branch debit; evidence)
    ▼                              ▼
6.6 Supplier Payment Core + ACCRUAL (WF-23)
    │  (SPAY numbering; draft→confirm→reversal; duplicate detection;
    │   credit notes; outstanding accrual at receiving)
    ▼
6.7 Cash UI I (handovers, closing, resolution queue, ledger browser)
    │
    ▼
6.8 UI II (expenses, supplier payments, payment-method admin)
    │
    ▼
6.9 Phase 6 Integration & Hardening
```

### 3.2 Why the phase is split this way

- **Why a gate session (6.0) comes first.** Four phases parked nine explicit boundaries for Phase 6 (the `salesperson` account type, the `user_id` column, the `sale_collection` listener slot, the entire handover/closing/expense/supplier-payment schema, the outstanding-balance writers, the payment-method admin, the model-ownership move, the audit categories, the two `@deferred` money-semantics notes in the return services). A gate that inventories every anchor with code evidence — and decides the design cruxes BEFORE any code exists — is what kept Phases 4 and 5 honest (docs/18, docs/20), and it is cheap (2-3 hours) against the cost of a silently compounded wrong decision inside a ledger that real people's cash accountability depends on.
- **Why the ledger writer comes before ANY flow (6.1).** Five of the remaining eight ledger types will be written by four different services (handover, closing/adjustment, expense, supplier payment) plus one listener (sale collection). If each grows its own account-lock/balance-update boilerplate, the drift risk multiplies by five. One `CashLedgerService` — the only code in the codebase that mutates `cash_accounts.current_balance` — carries the lock ordering, the `balance_after` computation and the guard assertions once; the flows call it. This is the `InventoryMovementService::record()` lesson applied to money.
- **Why handover core (6.2) precedes the sale-collection writer (6.3).** The handover is the workflow that gives the salesperson account its PURPOSE (money sits on the salesperson account only until it is handed over); the closing (6.3/6.4) aggregates both. Building collection first would mean testing credits with no consumer; building handover first proves the two-leg account movement pattern every later flow reuses. 6.3 then closes the loop Phase 3 opened: cash sales finally post somewhere, and the branch-account mirror stops being structurally negative.
- **Why discrepancy resolution (6.4) is its own session.** WF-15 is where the system's relationship with human honesty is defined: facts are recorded, never auto-corrected, and the `adjustment` type exists ONLY as an explicit admin action. Mixing that policy decision into the closing session would bury it; it deserves its own tests (resolution never overwrites; adjustment rows always carry reason + reference; no salary-deduction path exists to accidentally build).
- **Why expenses (6.5) and supplier payments (6.6) are separate.** They share no tables and no state machines, but both need the FY-scoped number services and both debit the branch under lock — sequencing them keeps each session's guard tests focused, and 6.6's accrual crux (the Phase 2 receiving extension) is the single most cross-cutting change of the phase; it should not share a session with anything.
- **Why UI comes in two sessions after all cores.** Phase 5 proved the pattern (5.5/5.7/5.8 after the cores): UI sessions adopt the Blade component kit (docs/22 scopes A–D conventions), stay responsive + dark-mode safe, and carry the ADR-018 today-only pins — none of which belong inside a core transaction session. 6.7 covers the Cash module screens; 6.8 covers expenses, supplier payments and the payment-method admin (three modules' surfaces, one session, because each is a small CRUD-plus-action surface once its core exists).
- **Why 6.9 exists.** Phase 5's 5.9 earned its keep twice (the `reported_at` TZ-skew fix + the three-connection contention proof). Phase 6's 6.9 does the same for money: the full sale→handover→closing→resolution lifecycle, the 5-role matrix over every new route, the contention consolidation (collection vs handover vs closing on one account), audit completeness, sensitive-data sweeps, and the docs closure that turns the phase board.

### 3.3 What Phases 1–5 (and remediation) already provide — do NOT rebuild

- **Cash account + ledger tables EXIST** (migrations 000080/000081, Phase 4): `cash_accounts` (CHECK currently `online_channel` + `branch`, UNIQUE(account_type, branch_id), `current_balance` mirror) and `cash_transactions` (the FULL docs/03 type CHECK — `'sale_collection','refund_disbursement','handover_out','handover_in','expense','bank_deposit','adjustment','opening_balance','courier_settlement','supplier_payment','advance_receipt'` — plus `amount <> 0`; signed amounts; `balance_after`; polymorphic reference; `idx_cash_tx_account`). Phase 6 NEVER alters the transaction-type CHECK — every type it needs is already legal.
- **Two sanctioned writers are LIVE**: `CourierSettlementService` (credit `courier_settlement`, the global lock-ordering reference) and `ReturnService`/`OnlineReturnService` (debit `refund_disbursement` + the Path B `advance_receipt` credit, ADR-025/026). Their lock discipline, guard tests and docblocks are the pattern Phase 6 extends — never rewritten.
- **Branch + online-channel accounts are seeded** (000093 `firstOrCreate` per active physical branch; BranchSeeder for the online channel; both idempotent on fresh installs). Salesperson accounts are Phase 6's (§3.7 decision 8).
- **Permission tokens are pre-declared since Phase 1** (`RolePermissionSeeder` :88-91, :111, :114-115): the four `cash.*`, two `expense.*`, and `supplier.payment.record` (module `purchasing`) tokens exist with their role bindings — supervisor holds initiate/receive/closing/submit-expense, salesperson holds initiate, online supervisor holds receive/closing/submit-expense, admin holds everything.
- **`payment_methods` table + seeder are LIVE** (Phase 3): `is_cash_method` flags exist, POS reads the list, `sale_payments` rows reference methods by name. Phase 6 builds the admin UI and the collection listener on top — the table needs no migration.
- **The suppliers domain is LIVE** (Phase 2): `suppliers.outstanding_balance` exists with the deactivation guard (`SupplierService` :93 refuses when non-zero — it has been waiting for this phase to make it meaningful), supplier data is admin-only via the `$hidden` + `withSensitiveInfo()` pattern, `purchase_items.unit_cost` is NOT NULL and flows into every garment's `purchase_cost` at receiving (`ReceivingService` :140 → `GarmentIdentityService`). What does NOT exist yet: the accrual writers (§3.7 decision 10).
- **`SaleCompleted` is dispatched after every POS commit** (Phase 3, `SaleService` :250) with the listener slot documented in its docblock (:17-18) — the event exists precisely so Phase 6 could subscribe without touching `SaleService`.
- **The audit infrastructure** (`AuditableEvent`, `AuditService::inferCategory()`), the advisory-lock number-service pattern (six services live, offsets 9000000-9000006 registered), the policy+matrix testing conventions, the Blade component kit (docs/22), the ADR-018 today-pin rules and the app-timezone day-boundary discipline (5.9's `reported_at` lesson) — all carried forward, not rebuilt.
- **Phase 5's refund cash boundary** (ADR-025): branch accounts may sit below zero; debits are never refused for balance; the refund path writes ONLY `refund_disbursement` rows (guard-tested). Phase 6's closing math is built to work with negative mirrors (§3.7 decision 5).

### 3.4 Naming conventions (must follow docs/03 exactly)

- Tables: `cash_handovers`, `cash_closings`, `expenses`, `supplier_payments` — names and columns exactly per docs/03 §3.10/§3.14/§3.15 (including the two GENERATED columns: `cash_handovers.discrepancy_amount = salesperson_entered_amount - supervisor_entered_amount`, `cash_closings.discrepancy = counted_cash - expected_closing_cash` — both `GENERATED ALWAYS AS … STORED`).
- Number formats: `EXP-{YY}-{NNNNN}` (offset **9000007**, `ExpenseNumberService`) and `SPAY-{YY}-{NNNNN}` (offset **9000008**, `SupplierPaymentNumberService`) — the `ReturnNumberService` pattern verbatim, FY-scoped serials restarting each July. **The advisory-offset registry** (the full list, maintained in each number service's docblock): 9000000 FY · 9000001 Sale · 9000002 Transfer · 9000003 OnlineOrder · 9000004 CourierSettlement · 9000005 RET · 9000006 DMG · **9000007 EXP · 9000008 SPAY (new in 6.5/6.6)**. Never reuse an offset; never `count()+1`.
- Ledger references: `reference_type` values `'cash_handover'`, `'cash_closing'` (never written — closings write no ledger row), `'expense'`, `'supplier_payment'`, `'sale_invoice'` (the collection listener), `'damage_report'` (credit notes) — matching the existing `'courier_settlement'` / `'return'` conventions. No new `cash_transactions` type is invented, ever; the docs/03 §3.10 CHECK is the closed vocabulary (§3.7 decision 12 governs the one type we do NOT write).
- Audits: `handover.initiate`, `handover.complete`, `handover.mismatch`, `handover.mismatch.resolve`, `cash.closing.submit`, `cash.discrepancy.resolve`, `expense.submit`, `expense.approve`, `expense.reject`, `supplier.payment.record`, `supplier.payment.confirm`, `supplier.payment.reverse`, `payment_method.update` — verbs per the workflow docs; categories `cash` / `expenses` / `purchasing` via the extended `inferCategory()` map (6.1).
- Module paths: `app/Modules/Cash/`, `app/Modules/Expenses/` (providers uncommented in 6.1); supplier payments live in `app/Modules/Purchasing/` (§3.7 decision 2). Livewire views under `resources/views/livewire/cash/`, `expenses/`; supplier payments under `resources/views/livewire/purchasing/`.

### 3.5 Permission matrix expectation (from docs/05 §3.5/§4.1 + RolePermissionSeeder — enforced via Policies)

| Action | Token | main_branch_admin | branch_supervisor | salesperson | online_team | online_supervisor |
|---|---|---|---|---|---|---|
| Initiate cash handover | `cash.handover.initiate` | Yes | Yes | Yes | No | No |
| Receive/confirm handover | `cash.handover.receive` | Yes | Yes | No | No | Yes |
| Submit daily closing | `cash.closing.submit` | Yes | Yes | No | No | Yes |
| Resolve discrepancy | `cash.discrepancy.resolve` | Yes | No | No | No | No |
| Submit expense | `expense.submit` | Yes | Yes | No | No | Yes |
| Approve expense | `expense.approve` | Yes | No | No | No | No |
| Record/confirm supplier payment | `supplier.payment.record` | Yes | No | No | No | No |
| Manage payment methods | (admin surfaces; gated via `system_settings.manage` semantics — see §3.6) | Yes | No | No | No | No |

Read scoping (no new tokens — §3.6): a salesperson sees ONLY their own account balance (the handover-initiate surface); a supervisor sees their branch's accounts + ledger; the online supervisor sees the online-channel account; the admin sees everything. Supplier outstanding balances and any purchase-cost data remain admin-only per docs/05 §4.1 ("purchase cost, supplier info, profit — always hidden for non-admin"). Expense evidence is visible to the submitter (own), the approver (admin), and supervisors of the same branch for their branch's rows — never the public disk.

### 3.6 New permission tokens — naming and registration plan

**ZERO new permission tokens.** Every Phase 6 action maps to a token pre-declared in `RolePermissionSeeder` since Phase 1 (the Phase 4 gate verified this fact base; docs/24 re-verifies it). The rationale is the Phase 5 decision-12 precedent (no token sprawl against a documented convention):

- The seven action tokens cover every state change (the matrix above).
- Read surfaces derive their visibility from action authority through POLICY SCOPING, not new tokens: the accounts/ledger browser is gated by `cash.closing.submit` OR `cash.handover.receive` (supervisor+ surfaces) with branch scoping; the salesperson's balance appears on the handover-initiate surface they already own; the discrepancy queue is `cash.discrepancy.resolve` (admin); supplier outstanding display rides `supplier.payment.record` (+ `supplier.manage` for the supplier screens that already exist).
- Payment-method management is an admin settings surface: it gates on the existing admin-only `system_settings.manage` semantics (a PaymentMethod is configuration, not a cash movement) — decided here so 6.8 does not invent a token. The decision is recorded as §3.7 decision 14 and re-verified at the gate.
- If implementation discovers a genuine hole (e.g., a screen the matrix cannot express), the fix is a docs/05 §3.5 token-list amendment + seeder update + matrix tests in the SAME commit, documented in the session section — never an implicit gate.

### 3.7 Key design decisions resolved in this plan (Appendix-B style)

1. **The sale-collection path: cash collected at POS credits the SALESPERSON's account, not the branch (ADR required).** WF-13's entire premise — "salesperson has collected cash during the day… system shows salesperson's current cash balance… handover debits salesperson, credits branch" — is only coherent if collections land on the per-user account first. The 6.3 listener therefore posts ONE `sale_collection` credit per cash-method `sale_payments` row (reference `sale_invoice`) to the completing user's salesperson account, inside the `SaleCompleted` handling. Non-cash methods NEVER write rows (bKash/Nagad/bank/card are not drawer cash); partial payments post only their cash leg; fully non-cash sales post nothing. Sales by supervisors/admins credit THEIR salesperson accounts (all five roles sell — BRD §4; every selling user is provisionable). Online orders never reach this listener (they are `online_orders`, not `sale_invoices` — COD is recognized only at courier settlement, the WF-16/Phase 4 boundary that stands untouched). This decision RETROACTIVELY EXPLAINS the Phase 5 documented state: branch mirrors "may sit below zero until Phase 6's sale_collection / handover writers record the cash a branch physically holds" (migration 000093's docblock) — the branch account is funded BY handovers, not by sales. The alternative (crediting the branch directly, handover as a no-op confirmation) is REJECTED: it would make WF-13's salesperson balance a fiction and break the handover's two-leg ledger honesty.
2. **Supplier payments live in the Purchasing module — no third module skeleton.** The roadmap lists three module names (Cash & Payment, Expenses, Supplier Payments), but the pre-declared token already carries `module = 'purchasing'`, the supplier domain (models, policies, services, screens) has lived in Purchasing since Phase 2, and the `AppServiceProvider` slots parked exactly TWO providers (`CashServiceProvider` :69, `ExpensesServiceProvider` :70). The third "module" of the roadmap is therefore a SERVICE + screens inside Purchasing (`SupplierPaymentService` alongside `SupplierService`), not a new skeleton — the docs/03 §3.15 section title stays satisfied by the table + service. Creating a third module would relocate supplier code for no behavioral gain (rejected: churn without benefit).
3. **ONE sanctioned ledger writer: `CashLedgerService` (ADR required — the money twin of `InventoryMovementService::record()`).** From 6.1 onward, the ONLY code that mutates `cash_accounts.current_balance` or inserts `cash_transactions` rows is `CashLedgerService` (plus the two Phase 4/5 writers, which keep their proven implementations — consolidating them is explicitly NOT this phase's job; their guard tests pin their behavior). `CashLedgerService::post()` takes (account, type, signed amount, reference, actor, notes), runs inside the CALLER's transaction, locks the account row, verifies `is_active`, computes `balance_after` under the lock, inserts the ledger row, updates the mirror, and refuses unknown types outright (the R2-guard philosophy applied to money). Multi-account flows (handover, Path B-style pairs) lock accounts in ascending `id` order AFTER document rows (the `CourierSettlementService` global ordering). Each flow's guard test asserts the EXACT type set it writes (rule 11). Debits are NEVER refused for balance (the ADR-025 rule) — EXCEPT the handover initiate (§3.7 decision 6), which is a physical-custody action, not a settlement.
4. **The `SaleCompleted` listener composes with the existing event discipline — the sale's own transaction is never touched.** The listener runs AFTER commit (ADR-021): the cash posting is its own transaction keyed to the immutable invoice, idempotent per invoice (an invoice's cash rows are unique by `(reference_type='sale_invoice', reference_id, performed re-run guard)` — a re-fired event posts nothing twice, the `OnlinePaymentService` re-record-guard pattern), and failure-safe (if the posting fails, the SALE stands — the invoice is immutable; the posting is retried by the same manual re-trigger the online payment flows use; a missing cash row surfaces on the account ledger reconciliation). This is the documented trade-off of post-commit listeners (the Phase 4 decision record, docs/17 §4.2) applied to money: the ledger row may momentarily lag the sale, but it can never block or roll back one.
5. **Expected closing cash is computed from the LEDGER, per branch account (ADR required — the WF-14 formula is narrative, the ledger is truth).** docs/04 WF-14 and docs/03 §8.2 state the formula narratively ("Opening + Cash Sales Collections − Cash Refunds − Approved Cash Expenses − Cash Handovers to supervisor"). The implementation: for the branch's cash account, `expected_closing_cash = opening_cash + Σ handover_in credits − Σ |refund_disbursement| debits − Σ |expense| debits` over the closing day's ledger window [day 00:00, day 24:00) in app time (Asia/Dhaka — the 5.9 `reported_at` lesson: day boundaries computed app-side, never DB-session-side); `opening_cash` = the chronologically previous closing's `counted_cash` for the same branch (none → 0). The narrative formula's "Cash Sales Collections" term is REALIZED as the `handover_in` credit (collections enter the branch drawer THROUGH handovers — decision 1); "Cash Handovers (to supervisor)" reads as the salesperson's drawer outflow, which the branch-side closing does not double-count. The closing screen surfaces the salesperson-side truth as an informational line (Σ salesperson-account balances for the branch's users = "cash not yet handed over") — visible, never part of `expected_closing_cash`. The online-channel closing works identically on the online_channel account (`courier_settlement` credits − refund debits), satisfying WF-14's "or Online Supervisor for online channel". `closing_date` uniqueness is DB-enforced: `UNIQUE(branch_id, closing_date)` per docs/03 (the duplicate-backstop index pattern).
6. **Handover money handling: mismatch moves the COUNTED amount; the residual stays on the salesperson account; balance is validated at initiate and re-validated under the lock.** WF-13 step 4d ("System still moves the supervisor_entered_amount to branch cash") is implemented literally: the complete transaction debits the salesperson account and credits the branch account by `supervisor_entered_amount` (two `CashLedgerService` posts, `handover_out` / `handover_in`, shared reference `cash_handover`, ascending account-id locks). The salesperson's account retains `discrepancy_amount` as the honest ledger residue of the un-reconciled claim — WF-15's resolution (6.4) disposes of it. The initiate REFUSES amounts exceeding the salesperson's current balance (you cannot hand over cash you do not hold — the one balance-gated debit in the system, because this is a custody action, not a settlement); the complete transaction RE-validates under the account lock (the contention-safe truth). Both amounts, both timestamps and both actors are stored per docs/03; nothing is ever overwritten.
7. **Discrepancy resolution is documentation-first; the `adjustment` writer exists ONLY as an explicit admin action (ADR required).** WF-15 records findings, decisions and notes; `cash_closings.status → resolved` / `cash_handovers.status → resolved` with `investigated_by`/`resolved_by`/`resolution_notes`; the ORIGINAL records are never mutated beyond their resolution fields (WF-15 post-condition "original records are never overwritten"). When — and only when — the admin's decision requires a ledger correction (e.g., accepting a shortage so the salesperson account stops claiming money that does not exist), the admin action writes an `adjustment` row via `CashLedgerService` with the resolution as its reference and a mandatory reason; there is NO automatic deduction path of any kind (WF-15 step 5 is a POLICY RED LINE: the system records facts; it never acts on them financially without a human, audited decision). Adjustment rows are tested to be impossible outside the resolution flow's explicit action.
8. **Salesperson accounts are lazily provisioned, race-safe, and never bulk-seeded (docs/03-compatible).** The 6.1 migration adds `user_id` (nullable FK) + `UNIQUE(account_type, user_id)` + widens the CHECK to `('online_channel','branch','salesperson')` — the CHECK grows with the first real need, exactly the 000093 precedent. Accounts are created `firstOrCreate`-style at first touch (the handover initiate, the collection listener, the admin browser) with the unique-violation-retry pattern (two concurrent first-touches: one inserts, the loser re-fetches — the `CustomerService` merged-duplicate precedent). No provisioning migration for existing users: an account row for a user who will never hold cash is speculative data, and lazy creation keeps fresh-install seeders untouched. Account deletion is impossible (FK-restricted ledger rows); deactivation (`is_active = false`) is the admin off-switch, refusing… nothing — an inactive account refuses NEW postings (initiate/listener both check), matching the branch-account behavior 5.4 established.
9. **Expenses: approval is the money event; approved rows are immutable; evidence is private (WF-22 literal).** Submit creates a `pending` row (no cash). Approve — one transaction: status → `approved`, `approved_by/at`, ONE `expense` debit on the branch account via `CashLedgerService` (reference `expense`), audit inside. Reject records reason, moves no money. Approved/rejected rows cannot be edited or deleted (WF-22 step 8: service guards + no update routes); only a fresh expense corrects reality (with a note referencing the mistaken row — documentation, not mutation). Evidence uploads to the PRIVATE disk (`storage/app/private/expenses/…`, never `public`), path on the row, download through an authorized controller route (submitter own / approver / same-branch supervisor) — tested unreachable publicly (the 5.9 sensitive-data sweep pattern).
10. **Supplier money accrual: receiving credits the outstanding, payments debit it — the loop closes in 6.6 (ADR required — the phase's biggest cross-cutting change).** Today `suppliers.outstanding_balance` is never written and `purchases.total_amount`/`total_cost` are never computed (Phase 2 kept them read-only by documented design; the migration docblock assigned the writers to Phase 6). The design: (a) AT RECEIVE-CONFIRM, inside the existing receiving transaction, `purchases.total_cost += Σ(received_qty × unit_cost)` (incremental per receive, excess-acceptance lines included) and `suppliers.outstanding_balance += the same amount`, under the supplier row lock (locked AFTER the purchase/receipt document rows, ascending order with any other account-like rows); (b) AT PAYMENT CONFIRM, `outstanding_balance -= amount` (never below… no floor check — a negative balance means the supplier owes US, which a credit note produces deliberately; accidental negatives are caught by the duplicate-detection flag and admin review), ONE `supplier_payment` debit on the MAIN branch cash account (payments are made by the Main Branch Admin — the physical money leaves Main Branch), reference `supplier_payment`; (c) AT REVERSAL, the append-only counter-row (a `supplier_payment` CREDIT, reference → the reversed payment) restores the outstanding and the ledger — the original row's status → `reversed`, never deleted (WF-23 step 9 "corrections require reversal transactions"). The alternative (payment-only decrementing from a never-accrued zero) is REJECTED: it would produce negative balances on every payment and falsify the money picture; the accrual is what makes the Phase 2 deactivation guard (`outstanding_balance != 0` refuses) finally meaningful.
11. **Supplier-return settlement is a CREDIT NOTE implemented as a negative-amount payment — no `credit_notes` table (docs/03 has none; speculative schema rejected, the docs/19 decision-9 precedent).** The Phase 5 hand-off ("money settlement for returned goods is Phase 6", docs/19 §3.7 decision 9) lands as: the supplier-payment form accepts a negative amount linked to a `damage_report` reference (the garments the supplier took back × their `purchase_cost`), status flows draft → confirmed like any payment; confirm reduces `outstanding_balance` by `|amount|` and writes NO cash row (no money physically moves — the `amount <> 0` cash CHECK is untouched because no row is written; the ledger records money that MOVED, the Phase 4 rule). Replacement-in-kind settlements (the supplier ships fresh garments instead of crediting money) are a NEW PURCHASE (the Phase 2 flow) — nothing new to build. The negative amount is CHECK-constrained to be non-zero; a positive-or-negative-but-not-zero amount pattern mirrors the cash ledger.
12. **`bank_deposit` is NOT written in Phase 6 — re-deferred with recorded semantics (the anchor is not silently dropped).** The `OnlineReturnService` docblock reserves `bank_deposit`'s "physical-wire semantics" for Phase 6's inter-branch settlement instruments. The gate decides: no Phase 6 workflow (WF-13/14/15/22/23) moves money between branch accounts; the Path B reimbursement is already a complete two-legged custody entry at refund time (ADR-026 — the instant electronic settlement IS the wire); a funding-transfer workflow would be new scope with no BRD section. The anchor therefore MOVES: semantics recorded here (a `bank_deposit` row = an admin-recorded physical money transfer between two cash accounts, one debit + one credit pair, reference = the transfer document — to be built only when a workflow demands it), the `@deferred` note in the service docblock is updated to point at Phase 9/10 planning instead of Phase 6, and the roadmap anchor moves with it. Honest deferral with a paper trail — never a silent drop.
13. **The `advance_receipt` type gets NO new writer — Phase 5 already used it (ADR-026's Path B leg).** Online advance receipts (Phase 4's `OnlinePaymentService::recordPayment`) deliberately do NOT post cash rows — online advances are recognized at courier settlement, the Phase 4 boundary that stands. The type's remaining vocabulary slot is already consumed by the Path B reimbursement credit. Nothing to build; the gate records the fact so no session "fixes" it.
14. **Payment-method management: deactivate-only, admin-gated, is_cash_method changes apply forward-only.** The admin UI (6.8) may edit `display_name`, `requires_reference`, `is_cash_method`, `sort_order`, and toggle `is_active`; methods referenced by historical `sale_payments` can never be DELETED (soft-deactivate only — the string reference stays resolvable; the `suppliers` soft-deactivation precedent). `is_cash_method` changes are forward-only by construction: the collection listener reads the flag at sale time, so history is never re-derived (the ledger written at sale time IS the history — the ADR-018 "transactional truth" philosophy). A method cannot be deactivated while it is the last active cash method if physical branches are active (a POS with no way to record cash is a broken POS — the guard is a validation rule with a named message). Audit: `payment_method.update` with before/after values.
15. **Fiscal-year gates: EXP and SPAY numbering are FY-scoped; cash flows otherwise carry no FY columns.** The EXP/SPAY serials derive from the CURRENT fiscal year exactly like sale/return numbers — numbering against a closed FY is structurally impossible (the number service resolves the FY by `expense_date`/`payment_date`, and a closed-FY date is refused with the named message, the sales precedent). `cash_handovers` and `cash_closings` have no FY columns in docs/03 and get none (speculative columns rejected); their day-based uniqueness and ledger windows carry the integrity instead. No garment movement is written anywhere in Phase 6, so the closed-FY movement gates are untouched — proven by the 6.9 integration test (a full cash lifecycle leaves zero `inventory_movements` rows).
16. **Every cash screen obeys ADR-018 + the 5.9 timezone lesson.** Operational lists (pending handovers, today's closings, the resolution queue) pin "today" in app time (Asia/Dhaka); transactional searches (ledger browser, expense history) allow any date. Timestamps the application stamps (`performed_at` equivalents, `submitted_at`, `confirmed_at`) are stamped APP-SIDE `now()` — the `useCurrent()` DB-clock default is what bit Phase 5 (UTC 18:00-24:00 vanish window); 6.1's ledger service stamps `performed_at` app-side, and 6.2-6.6 migrations use `->timestamp()` columns written by services, never `useCurrent()`. This is a binding convention for every Phase 6 migration and service, verified at the gate and in 6.9.

**OWNER AMENDMENTS (2026-12-29, after Phase 7 — the full record is ADR-036 in docs/10):**

- **Decision 9 is SUPERSEDED: an expense is recorded AND paid in ONE step.** The owner: "i made an expense but its gone to pending stage, why? no need to change status here just direct." `ExpenseService::submit()` writes the row `approved` and ONE `expense` debit in the same transaction (approved_by/at = the booker and the moment of booking; the `expense.submit` audit entry carries the money facts). `approve()` / `reject()` remain for rows that were already `pending` when the decision landed — nothing creates a pending row any more.
- **WHO PAYS (new — `expenses.paid_from`, migration 000106):** the booker's own salesperson account when it holds enough (`'till'`, refused by name when it does not — the custody gate of decision 6; a salesperson account can never go below zero through an expense), otherwise the branch closing account (`'drawer'`, not balance-gated — ADR-025; the closing formula sees it — ADR-028). The booker may choose; the default is automatic. The reason: even an approved expense used to leave the drawer, never the cash of the person who paid — the booker's "cash in hand" never dropped.
- **Decisions 5 and 6 STAND; their screens changed.** The closing formula is untouched. The "Close the day" screen shows step 1 (who still holds cash — `CashQueryService::cashHolders()`; what waits for the user's count) above the figure, and explains a difference before it is saved; the hand-over form pre-fills the whole cash in hand, and the addressed counter confirms from the list through the SAME `receive()`. A till-paid expense never touches the drawer: the box is simply lower at the next hand-over, and the informational residue line stays true.

### 3.8 The `@deferred(Phase 6)` anchor inventory (verified 26 December 2026 at HEAD `779b0cc` — the gate's fact base)

Every boundary earlier phases parked for this phase, with its code location. Session 6.0 re-verifies each; Sessions 6.1-6.8 consume them:

| # | Anchor | Location |
|---|---|---|
| 1 | `cash_accounts` created MINIMAL for WF-16 — "salesperson accounts, handovers, daily closings, expenses, supplier payments, discrepancy resolution is PHASE 6"; `user_id` + UNIQUE(account_type, user_id) deliberately absent; `salesperson`/`branch` types "added to the CHECK when the first Phase 5/6 account kind lands (never before)" | `app/Modules/Courier/Database/Migrations/2025_01_01_000080_create_cash_accounts_table.php` :7-25, :20-23, :39-41 |
| 2 | `cash_transactions` created as the minimal footprint — "@deferred(Phase 6) handovers / closings / expenses / supplier payments / bank deposits write through their own Phase 6 services — this table is their ledger, not their workflow"; the FULL type CHECK pre-carried so "Phase 6 never alters a CHECK to add its types" | `app/Modules/Courier/Database/Migrations/2025_01_01_000081_create_cash_transactions_table.php` :18-28, :26, :56-61 |
| 3 | `CashAccount` model docblock — "@deferred(Phase 6): salesperson account types, handovers, closings, expenses, supplier payments, discrepancy resolution — Phase 6 owns the full cash module (the commented CashServiceProvider slot in AppServiceProvider is its registration point). If Phase 6 moves these models to a Cash module, this class moves with its table" | `app/Modules/Courier/Models/CashAccount.php` :33-40 |
| 4 | `CashTransaction` model docblock — "@deferred(Phase 6): sale_collection, handover_out, handover_in, expense, bank_deposit, adjustment, opening_balance, supplier_payment, advance_receipt writers" (the writer registry this phase implements) | `app/Modules/Courier/Models/CashTransaction.php` :36 |
| 5 | Phase 5 refund boundary — branch mirrors "may sit BELOW zero until Phase 6's sale_collection / handover writers record the cash a branch physically holds"; "salesperson-level accounts, handovers and closings stay Phase 6 (@deferred(Phase 6))"; "'salesperson' stays OUT of the CHECK until Phase 6's handover workflow needs it" | `app/Modules/Returns/Database/Migrations/2025_01_01_000093_branch_refund_cash_boundary.php` :17-19, :47-49, :51-53 — **CONSUMED 6.1–6.4:** the `sale_collection` writer (6.3) + the handover writers (6.2) record the cash a branch physically holds; the salesperson accounts, handovers, closings (6.1–6.3) and their discrepancy resolutions (6.4) are live |
| 6 | `ReturnService` refund debit — "debits never refused for balance (the minimal-cash mirror may sit below zero until Phase 6's sale_collection writer)" | `app/Modules/Returns/Services/ReturnService.php` :1005-1011 |
| 7 | `OnlineReturnService` Path B — "`bank_deposit` is deliberately NOT used — its physical-wire semantics belong to Phase 6's inter-branch settlement instruments (@deferred(Phase 6))" | `app/Modules/Returns/Services/OnlineReturnService.php` :1277-1279 |
| 8 | `SaleCompleted` listener slot — "Phase 6 (Cash): will add a listener that posts a sale_collection row to the salesperson's cash account for cash payments"; "No listeners are registered in Phase 3; the event exists so future phases can subscribe without touching SaleService" | `app/Modules/Sales/Events/SaleCompleted.php` :17-18, :22-23 — **CONSUMED 6.3:** `SaleCollectionListener` registered in `CashServiceProvider`; the docblock now names it |
| 9 | `SaleService` dispatch — "Dispatch the SaleCompleted domain event (Phase 6 Cash will listen)" | `app/Modules/Sales/Services/SaleService.php` :250 — **CONSUMED + CORRECTED 6.3:** the dispatch sat INSIDE the transaction (the gate read it as "after the transaction's audit block"); 6.3 moved it AFTER `DB::transaction()` (now :261) — the ADR-021 placement the plan and the event's docblock required (ADR-027) |
| 10 | `sale_payments` migration — "The Phase 6 Cash module will add a listener on SaleCompleted that posts a cash-transaction row for cash payments to the salesperson's cash account" | `app/Modules/Sales/Database/Migrations/2025_01_01_000055_create_sale_payments_table.php` :15 — **CONSUMED 6.3:** the listener iterates these rows; the docblock names it |
| 11 | `PaymentMethod` model — "Phase 3 reads this list; Phase 6 (Cash) will own any admin management UI and the cash-account ledger that posts against these methods" | `app/Modules/Sales/Models/PaymentMethod.php` :16 |
| 12 | `payment_methods` migration — "the Phase 6 cash-closing calculation can sum only cash payments… (Phase 6) but created here because POS needs the method list immediately" | `app/Modules/Sales/Database/Migrations/2025_01_01_000052_create_payment_methods_table.php` :16-20 |
| 13 | `suppliers.outstanding_balance` — "read-only in Phase 2; it is mutated only in Phase 6 (Supplier Payments module) when payments are confirmed" | `app/Modules/Purchasing/Database/Migrations/2025_01_01_000023_create_suppliers_table.php` :23 |
| 14 | `returns` migration — "@deferred(Phase 6) salesperson-level refund debits (handover/closing…)" — the WF-10 "debit salesperson's or branch cash account" choice recorded (branch won; salesperson attribution arrives with this phase) | `app/Modules/Returns/Database/Migrations/2025_01_01_000090_create_returns_table.php` :27 |
| 15 | Provider slots commented: `CashServiceProvider` (:69), `ExpensesServiceProvider` (:70) | `app/Providers/AppServiceProvider.php` :69-70 |
| 16 | `CourierSettlementService` — the settlement path "writes ONLY this type — every other cash type is Phase 6 territory (@deferred)"; `CourierSettlementReconciled` — "the integration point for the Phase 6 cash reporting and Phase 9 end-of-day review" | `app/Modules/Courier/Services/CourierSettlementService.php` :147; `app/Modules/Courier/Events/CourierSettlementReconciled.php` :24 |
| 17 | Phase 2 supplier read-only surface — `SupplierService::getOutstandingBalance()` "read-only in Phase 2" + the deactivation guard waiting for a live balance | `app/Modules/Purchasing/Services/SupplierService.php` :113-117, :93 |
| 18 | docs/16 §3 deferred-work row — "Register Phase 6/7/8 types (`stock_adjustment`, `stock_count_freeze/release`, …) — Phases 6–8" (Phase 6's share: NONE — the money-only phase registers no garment movement types; decision §3.7 rule on movement types) | `docs/16-phase-3-remaining-risks-remediation-plan.md` :118 |

---

## Session 6.0: Phase 6 Pre-Implementation Safety Review (GATE)

**Goal:** Convert every Phase 6 boundary earlier phases parked (§3.8's 18 anchors) into CHECKED, EVIDENCED items; re-verify the baseline on a fresh PostgreSQL database; and decide the design cruxes of this phase IN WRITING before any code exists. Deliverable: **`docs/24-phase-6-pre-implementation-safety-review.md`** with each item CHECKED and EVIDENCED (code reference + test name + verdict). **No Phase 6 feature code is written in this session.**

**Estimated time:** 2-3 hours

### Prerequisites
- Phases 1–5 complete; working tree clean; `main` pushed.

### Deliverables

**1. `docs/24-phase-6-pre-implementation-safety-review.md`** — for each checklist item: verdict, evidence (file + line + test), decisions recorded:

1. **All 18 `@deferred(Phase 6)` anchors verified present and accurately described** (§3.8's table re-checked against HEAD; any drift corrected in THIS document's §3.8 in the same commit). Includes the comment-drift check: the 000080/000081 docblocks cite "docs/03 §3.13" for the cash surface — the section is §3.10 in the current docs/03; the correction is assigned to 6.1's commit (comment-only).
2. **Baseline regression re-proven:** full Pest suite green on fresh PostgreSQL (expect 1,621/7,649 or better); the named guard suites individually green (`GarmentWriterGuardTest`, `InventoryMovementValidationTest`, `ProjectionConsistencyTest`, `TransferConcurrencyTest`, `OnlineOrderConcurrencyTest`, `CrossModuleContentionTest`, and the Phase 5 concurrency suites — `ReturnConcurrencyTest`, `ReturnNumberConcurrencyTest`, `DamageReportConcurrencyTest`, `OnlineReturnConcurrencyTest`, `Phase5CrossModuleContentionTest`); Pint clean; `route:list` boots.
3. **The money-chain fact base mechanically extracted and pinned:** `cash_accounts` CHECK contents at HEAD (`online_channel`, `branch` — no `salesperson`), the `cash_transactions` type CHECK (all 11 types legal), the two live writers' guard tests named, `suppliers.outstanding_balance`/`purchases.total_amount`/`total_cost` proven unwritten (a full app/ scan), `purchase_items.unit_cost → garments.purchase_cost` flow evidenced (`ReceivingService` :140), the seeder's cash token bindings extracted per role.
4. **The design cruxes decided and recorded (each becomes an ADR in its implementing session's commit):**
   a. **The sale-collection path** (§3.7 decision 1): cash → salesperson account; non-cash methods never post; the branch is funded by handovers.
   b. **Expected-closing-cash source** (§3.7 decision 5): ledger-derived per branch account; the WF-14 narrative formula mapped; the salesperson residue surfaced as an informational line; app-timezone day windows.
   c. **Mismatch money handling + adjustment semantics** (§3.7 decisions 6-7): counted amount moves; residue stays; adjustment is an explicit admin action only; no automatic deduction path exists.
   d. **Supplier-money accrual** (§3.7 decision 10): receiving credits outstanding + `total_cost`; payment confirm debits (main-branch cash row + outstanding decrement); reversal = append-only counter-row; credit note = negative payment (decision 11); duplicate detection flags, never blocks.
   e. **Ledger-writer consolidation** (§3.7 decision 3): one `CashLedgerService`, model move per the CashAccount docblock's own instruction, Phase 4/5 writers left intact.
   f. **Re-deference of `bank_deposit`** (§3.7 decision 12) and the **no-new-writer fact for `advance_receipt`** (§3.7 decision 13) — both recorded with rationale.
5. **Performance and index plan** (the docs/20 §5 pattern): the new read-heavy surfaces (resolution queue, ledger browser, expense lists, supplier payment history) with their index plan — `idx_cash_handovers_branch_status (branch_id, status, created_at)`, `idx_cash_closings_branch_date` covered by the UNIQUE(branch_id, closing_date), `idx_expenses_branch_date (branch_id, expense_date)` (docs/03 §3.14 — binding), `idx_expenses_status (status, submitted_at)` for the approval queue, `idx_supplier_payments_supplier_date (supplier_id, payment_date)` + the duplicate-detection lookup `(supplier_id, amount, payment_date) WHERE status = 'confirmed'` partial index, `idx_supplier_payments_status`; the ledger browser rides the existing `idx_cash_tx_account`; commitment that `ProjectionConsistencyTest` gains cash cases only if a projection ever mirrors cash (it does not today — the mirror IS `current_balance`, tested by the writer guards); re-statement of ADR-018 day-boundary rules and the app-side timestamp discipline (§3.7 decision 16).

**2. Verification runs (evidence recorded in docs/24):** full suite green on fresh PostgreSQL; the eight named suites green; Pint clean; `route:list` boots.

**3. Roadmap update:** `docs/11-development-roadmap.md` Phase 6 section annotated with the docs/24 delivery (the docs/18/20 pattern).

### Acceptance criteria — Session 6.0

_Boxes ticked retroactively at the 6.9 phase close (26 December 2026): the earlier sessions recorded completion through the Progress Tracker, their commits and CURRENT-STATUS; every item's evidence lives there — 6.0: `e33104f` (docs/24, all five items + 18 anchors), 6.1: `2fa3519`, 6.2: `be541b2`._
- [x] `docs/24` exists with all five items checked, each carrying a code reference and named passing tests (all 18 anchors re-verified against HEAD with zero uncorrected drift).
- [x] All design cruxes are decided in writing with the rejected alternatives documented.
- [x] Full suite green on fresh PostgreSQL (1,621/7,649 baseline or better) + Pint clean — evidence quoted in docs/24.
- [x] No feature code, no schema change, no route change in this session's diff (docs-only: docs/24 new; docs/11 gate annotation; this tracker).
- [x] Committed AND pushed (`docs(phase-6): pre-implementation safety review — anchors evidenced, design cruxes decided`).

**Session 6.1 execution notes — plan-vs-reality, recorded in the session commit (rule 2, never silent):**

1. **The 6.1 ADR amends ADR-025 instead of opening a new number.** docs/23 pre-assigns ADR-027..030 to sessions 6.3/6.3/6.4/6.6 with content-specific pins (§6.3/§6.4/§6.6), and the phase adds "new ADR-027..030" (§5's reference table) — four numbers for five ADR-required decisions. The one-writer decision lands FIRST and completes ADR-025's own "Phase 6 Hand-off" subject, so it is recorded as ADR-025's Session 6.1 completion section; the later pins stay untouched.
2. **`post()`'s reference parameter is nullable** — the plan's signature line said `int $referenceId`, but the `opening_balance` row kind is reference-less by definition (the docs/03 §3.10 schema has nullable reference columns); every flow-scoped type passes its document. The relaxation is the minimal one that keeps the service total.
3. **The four document models (`CashHandover`, `CashClosing`, `Expense`, `SupplierPayment`) landed IN 6.1**, with their same-commit migrations — the data-model session's surface (the 5.1 precedent); the events are declared with PRIMITIVE payloads (ids/amounts — the `CourierSettlementReconciled` convention) so listeners never trigger lazy loads, and the policy matrix is asserted at the POLICY level (Session 6.1 adds no routes — the 200/403 route matrices arrive with the flow/UI sessions, rule 8).
4. **The 23505 retry is classified by SQLSTATE only.** The race harness caught the plan-implied message-substring heuristic misreading the 55P03 lock_timeout (whose text contains the unique-index name "…_unique") as a benign duplicate — the service re-fetched inside its own aborted transaction (25P02). The regression-proof race is `CashLedgerConcurrencyTest` race B; the fix (SQLSTATE-only) is in the same commit (rule 6).
5. **No config keys added** (deliverable 5: "only if needed" — nothing needed; the scheduled cash-report email is Phase 9).

**Gate decisions carried into implementation:** (1) Sale collection → salesperson account (ADR in 6.3). (2) Expected cash from the ledger (ADR in 6.3). (3) Mismatch = counted moves + adjustment-as-admin-action (ADR in 6.2/6.4). (4) Supplier accrual at receiving + payment decrement + reversal counter-row + credit notes (ADR in 6.6). (5) One ledger writer + model move (ADR in 6.1). (6) `bank_deposit` re-deferred with semantics (docblock + roadmap update in 6.1).

---

## Session 6.1: Cash & Expenses Module Skeletons — Cash Data Model, Ledger Writer & Policy Surface

**Goal:** Create both new modules' skeletons (provider slots live), widen the cash-account surface per docs/03 §3.10 (`salesperson` type + `user_id` + UNIQUE), move the two cash models to the Cash module per their own docblock's instruction, build `CashLedgerService` (the ONE sanctioned writer for the seven remaining ledger types), the policies, the events, and the audit-category mapping. Backend foundation only — **no business flows, no UI**.

**Estimated time:** 3-4 hours

### Prerequisites
- Session 6.0 gate passed (docs/24 delivered).

### Deliverables

**1. Migrations:**
- `cash_accounts` widening: ADD `user_id` (nullable, FK → `users.id`, restrictOnDelete), ADD `UNIQUE(account_type, user_id)` (Postgres NULL semantics make this safe alongside the existing branch unique), WIDEN the CHECK to `('online_channel','branch','salesperson')` (drop + re-add, the 000093 pattern). Docblock: the first-real-need rule (the 000080 promise, kept), the lazy-provisioning decision (§3.7 decision 8), the model-move note.
- `cash_handovers` per docs/03 §3.10 EXACTLY (from/to users, branch, both entered amounts, status CHECK `pending/matched/mismatched/resolved`, GENERATED `discrepancy_amount` STORED, both confirmation timestamps, resolution fields) + `idx_cash_handovers_branch_status`. No number column (docs/03 defines none; speculative columns rejected).
- `cash_closings` per docs/03 §3.10 EXACTLY (branch, closing_date, opening/expected/counted, GENERATED `discrepancy` STORED, submitter, investigation/resolution fields, status CHECK `submitted/investigating/resolved`) + `UNIQUE(branch_id, closing_date)` (the duplicate backstop) + `idx_cash_closings_status (status, submitted_at)` for the admin queue.
- `expenses` per docs/03 §3.14 EXACTLY (expense_number UNIQUE, branch, category, amount, expense_date, description, evidence_path, submitter, approve/reject fields, status CHECK `pending/approved/rejected`) + `idx_expenses_branch_date` (docs/03-named) + `idx_expenses_status (status, submitted_at)`.
- `supplier_payments` per docs/03 §3.15 EXACTLY (payment_number UNIQUE, supplier, nullable purchase, amount, payment_method, reference_number, payment_date, recorder, confirmer fields, status CHECK `draft/confirmed/reversed`, notes) + the amount CHECK (`amount <> 0` — negative = credit note, §3.7 decision 11) + `idx_supplier_payments_supplier_date (supplier_id, payment_date)` + the partial `idx_supplier_payments_dup_check ON (supplier_id, amount, payment_date) WHERE status = 'confirmed'` + `idx_supplier_payments_status`.
- NO `useCurrent()` on any application-stamped timestamp (§3.7 decision 16); all timestamps written by services.

**2. Module skeletons:** `app/Modules/Cash/CashServiceProvider` + `app/Modules/Expenses/ExpensesServiceProvider` (slots :69-70 uncommented), `loadMigrationsFrom` wired, routes registered centrally in `routes/web.php` (the project convention). **Model move:** `CashAccount` + `CashTransaction` relocated `Courier/Models → Cash/Models` (namespace `App\Modules\Cash\Models\*`), ALL references updated (`CourierSettlementService`, `ReturnService`, `OnlineReturnService`, any tests) — zero behavioral change, the docblock's own instruction; the move is one commit-scoped refactor with the full suite green proving it. Docblock corrections: the stale "docs/03 §3.13" citations → §3.10 (the 6.0 drift item); `CashTransaction`'s `@deferred(Phase 6)` writer list updated to point at `CashLedgerService`; `CashServiceProvider` owns the model registrations.

**3. `CashLedgerService`** — the ONE sanctioned writer for `sale_collection`, `handover_out`, `handover_in`, `expense`, `adjustment`, `opening_balance`, `supplier_payment`:
- `post(CashAccount $account, string $type, float $amount, string $referenceType, int $referenceId, User $actor, ?string $notes = null): CashTransaction` — runs inside the caller's transaction; re-fetches + locks the account row (`lockForUpdate`); refuses inactive accounts; validates the type against the service's own DECLARED set (the R2-guard philosophy: unknown type → exception naming the type); refuses zero amounts (the CHECK's mirror); computes `balance_after` under the lock; inserts the ledger row (app-side `performed_at`); updates the mirror.
- `postPair()` for two-account moves: ascending account-id lock order AFTER document rows (the `CourierSettlementService` global ordering — the handover will use it in 6.2; the ordering constraint is enforced by construction here).
- `resolveSalespersonAccount(User $user)`: lazy `firstOrCreate` + unique-violation retry (§3.7 decision 8).
- Unit + feature tests: type-set enforcement, lock discipline (a real two-connection race proving serialization), balance-mirror/ledger atomicity, inactive refusal, zero refusal.

**4. Policies + events + audit mapping:** `CashAccountPolicy`, `CashHandoverPolicy`, `CashClosingPolicy`, `ExpensePolicy`, `SupplierPaymentPolicy` (tokens wired per §3.5; enforcement goes live with the flows); domain events `CashHandoverInitiated/Completed/MismatchResolved`, `CashClosingSubmitted/DiscrepancyResolved`, `ExpenseSubmitted/Approved/Rejected`, `SupplierPaymentConfirmed/Reversed` — declared in 6.1, dispatched after commit by their flows (ADR-021); `AuditService::inferCategory()` extended (`cash.` → `cash`, `expense.` → `expenses`, `supplier.payment.` → `purchasing`, `payment_method.` → `catalog`/settings bucket — verified by test).

**5. Config:** `config/nondon.php` gains `cash.closing.report_recipients_note` docblock placeholder ONLY if needed — otherwise nothing (the scheduled email is Phase 9; no config for it now — speculative keys rejected).

### Acceptance criteria — Session 6.1

_Boxes ticked retroactively at the 6.9 phase close (26 December 2026): the earlier sessions recorded completion through the Progress Tracker, their commits and CURRENT-STATUS; every item's evidence lives there — 6.0: `e33104f` (docs/24, all five items + 18 anchors), 6.1: `2fa3519`, 6.2: `be541b2`._
- [x] Migrations match docs/03 §3.10/§3.14/§3.15 column-for-column (a schema diff test asserts the GENERATED columns and CHECKs exist — the `sqlite`-free PostgreSQL-native assertions).
- [x] `CashLedgerService` is the only new `cash_transactions`/`current_balance` mutator — proven by a structural test scanning for direct writes outside the sanctioned services (the GarmentWriterGuard pattern applied to cash).
- [x] Model move complete with zero behavioral change (full suite green; no `App\Modules\Courier\Models\CashAccount` references remain).
- [x] Policies return correct 200/403 per the §3.5 matrix (5 roles, every method).
- [x] Audit categories land correctly (the mapping test).
- [x] Full suite green on fresh PostgreSQL (counts in commit message), Pint clean, `route:list` boots. Committed AND pushed.

---

## Session 6.2: Cash Handover Core — Initiate, Receive, Match/Mismatch, Money Movement (WF-13)

**Goal:** Implement WF-13 end-to-end as a service: salesperson initiates (balance shown, amount validated), supervisor receives and counts, match or mismatch handling with the literal money rule (§3.7 decision 6), dual confirmation, full audit. **No UI** — 6.7 builds it.

**Estimated time:** 4-5 hours

### Prerequisites
- Session 6.1 complete (accounts, ledger service, policies).

### Deliverables

**1. `CashHandoverService`:**
- `initiate(User $salesperson, User $receivingSupervisor, float $amount, ?string $notes)` — Session 6.2 correction per §2 rule 2 (plan-vs-schema conflict fixed HERE, in the session's commit): the row's `to_user_id` is NOT NULL (docs/03 §3.10) and the honest-record rule forbids overwriting it, so the ADDRESSED RECEIVER is part of the initiation — the plan's supervisor-less signature could not satisfy the schema honestly. The rule still holds: resolves the salesperson account (lazy provisioning), validates `amount > 0` and `amount <= current balance` (the custody rule — the ONE balance-gated debit in the system, §3.7 decision 6), refuses a self-addressed or cross-branch receiver, creates the row (`pending`, `salesperson_entered_amount`, `supervisor_entered_amount = 0` — the documented pending placeholder), audit `handover.initiate` inside the transaction, event `CashHandoverInitiated` after commit.
- `receive(CashHandover $handover, User $supervisor, float $countedAmount, ?string $note)`: state guard (pending only; the ACTING supervisor must BE the row's addressed `to_user` — written once at initiate, never overwritten; the supervisor is same-branch per policy; the receiving supervisor cannot be the initiating salesperson — the dual-confirmation rule), sets `supervisor_entered_amount` + `supervisor_confirmed_at`; match → `matched`, mismatch → `mismatched` (+ note); THEN the money movement in the SAME transaction: `CashLedgerService::postPair()` — `handover_out` debit on the salesperson account / `handover_in` credit on the branch account, both by the COUNTED amount, reference `cash_handover`, ascending account-id locks after the handover row; the balance re-validation under the lock (a concurrent handover/sale may have changed the balance since initiate — refuse with a named message if the counted amount now exceeds it); audit `handover.complete` or `handover.mismatch` inside; events after commit — `CashHandoverCompleted` fires on BOTH receive paths (matched and mismatched: both move money by the counted amount; the 6.1 declaration's "per matched handover" wording is amended in the event's docblock, same commit). Mismatch residue stays on the salesperson account (decision 6) — asserted by test.
- Resolution fields stay untouched until 6.4's `resolveMismatch`.
- Idempotency/state-machine tests: double-receive refused (named state), receive-after-resolve refused, self-confirmation refused.

**2. Contention suite (`tests/Concurrency/CashHandoverConcurrencyTest.php`)** — real two-connection PostgreSQL races: two concurrent receives of one handover (exactly-one-winner, 55P03/row-lock serialization); handover-complete vs sale-collection on the SAME salesperson account (both serialize on the account row; the mirror never drifts from the ledger); handover vs handover on one account (balance validation under lock — the over-handover loser refuses with the named message).

**3. Guard test:** the handover flow writes ONLY `handover_out` + `handover_in` rows (rule 11's type-set assertion, the CourierSettlementTest :709 pattern).

**4. Salesperson balance display support:** `CashQueryService::salespersonBalance(User)` + `branchAccountsSummary(Branch)` — the read surface 6.3's closing and 6.7's screens consume (scoped queries per §3.5; no sensitive cross-branch leakage — tested).

### Acceptance criteria — Session 6.2

_Boxes ticked retroactively at the 6.9 phase close (26 December 2026): the earlier sessions recorded completion through the Progress Tracker, their commits and CURRENT-STATUS; every item's evidence lives there — 6.0: `e33104f` (docs/24, all five items + 18 anchors), 6.1: `2fa3519`, 6.2: `be541b2`._
- [x] WF-13 steps 1-4 implemented literally: initiate shows balance and validates; receive compares; match moves money; mismatch moves the COUNTED amount and flags (the residue asserted).
- [x] Every acceptance-named behavior has a test: initiate-over-balance refusal, concurrent over-handover refusal under lock, two-leg ledger exactness (types + amounts + references + balance_after), mismatch residue, dual-confirmation guard (self-receive refused), state-machine guards.
- [x] Contention suite green (real 55P03 races, exactly-one-winner, mirror/ledger agreement).
- [x] Audit rows: `handover.initiate`/`complete`/`mismatch` inside transactions; events after commit (tested with the dispatched-event pattern).
- [x] Full suite green on fresh PostgreSQL, Pint clean. Committed AND pushed.

---

## Session 6.3: Sale-Collection Writer + Daily Cash Closing Core (WF-14)

**Goal:** Close the loop Phase 3 opened — cash sales post to the salesperson's account (the `SaleCompleted` listener, §3.7 decision 1) — and implement WF-14's core: the daily closing with expected cash computed from the ledger (§3.7 decision 5), supervisor submission, the discrepancy GENERATED column, and the branch/date uniqueness backstop. **No UI** — 6.7 builds it.

**Estimated time:** 4-5 hours

### Prerequisites
- Session 6.2 complete.

### Deliverables

**1. `SaleCollectionListener`** (subscribes to `SaleCompleted`, registered by `CashServiceProvider` — `app/Modules/Cash/Listeners/SaleCollectionListener.php`):
- Posts ONE `sale_collection` credit per cash-method `sale_payments` row (the invoice's payments eager-loaded; `is_cash_method` read at handling time — forward-only semantics, §3.7 decision 14) to the completing user's salesperson account (lazy provisioning), reference `sale_invoice`, app-side `performed_at`, notes naming the method and the payment row.
- Runs in its OWN transaction AFTER the sale commit (ADR-021 + §3.7 decision 4): the sale is immutable and never rolls back for a cash-posting failure; idempotency guard — the INVOICE row locks first, then the re-record guard (a re-fired or concurrent double dispatch for an invoice that already has collection rows posts nothing).
- Fully non-cash sale → zero rows AND no account provisioned (tested); partial cash+bKash → exactly the cash leg (tested); salesperson account inactive → the posting is refused, logged with the named reason, reported through `SaleCollectionResult::REFUSED`, zero rows — the SALE stands; the missing row is what the reconciliation surfaces, and a re-trigger after reactivation posts it (tested — the named failure mode, NOT a silent skip, never an exception into the POS flow).
- Zero garment/movement impact (the money-only phase rule — asserted: no `inventory_movements` rows, no garment status change; the branch drawer is never credited by a sale).
- **ADR-027** recorded in the commit: the sale-collection path (decision 1 + 4).

**2. `CashClosingService`** (`app/Modules/Cash/Services/CashClosingService.php`, WF-14 steps 1-8):
- `computeExpected(Branch $branch, string $closingDate)`: the ledger-derived formula (§3.7 decision 5) — opening = the chronologically previous closing's `counted_cash` (none → 0); window = [day 00:00, day 24:00) app-TZ; `expected = opening + Σ credits − Σ |debits|` over EVERY ledger row on the closing account in the window (no type filter — the plan's named terms `handover_in` / `refund_disbursement` / `expense` are today's rows; see execution note 2), returned with the per-term breakdown for 6.7; the informational salesperson-residue line (`Σ salesperson balances` for the branch's users) returned alongside, never mixed into `expected`. Online channel: its `online_channel` account (`courier_settlement` + `advance_receipt` credits − refund debits).
- `submit(Branch $branch, User $supervisor, string $closingDate, float $countedCash, ?string $notes)`: authority (token + same-branch; the admin any branch), validation (real, non-future date; non-negative count; existing + active closing account); computes expected UNDER the closing-account lock (a concurrent handover/expense cannot skew the window mid-computation), inserts the closing row (`submitted`, GENERATED discrepancy) inside a savepoint, audit `cash.closing.submit` inside, event `CashClosingSubmitted` after commit; the UNIQUE(branch_id, closing_date) backstop (23505 → the named refusal naming the backstop) + the friendly same-day-duplicate state guard (the double-submit-safe pattern).
- Closings are immutable post-submit: no update path exists (tested — WF-14 post-condition).
- **ADR-028** recorded in the commit: expected-cash-from-ledger (decision 5) including the WF-14 formula mapping and the timezone discipline.

**3. Contention suite (`tests/Concurrency/CashClosingConcurrencyTest.php`)**: closing-submit vs handover-complete racing on one branch (the submit's window computation is stable under concurrent postings — the expected number matches the ledger afterward); closing-submit vs closing-submit same branch+date (exactly-one-winner via the unique backstop). Plus `tests/Concurrency/SaleCollectionConcurrencyTest.php` (double dispatch on one invoice; the real listener vs a handover receive on one account).

**4. Guard test:** the closing flow writes NO ledger rows of any type (closings observe, they never move money — the resolution session's adjustment is the ONLY exception, owned by 6.4).

**Session 6.3 execution notes — plan-vs-reality, recorded in the session commit (rule 2, never silent):**

1. **The dispatch timing was corrected in `SaleService`.** The plan required the listener to run AFTER the sale's commit, but `SaleService::complete()` dispatched `SaleCompleted` INSIDE its transaction (a latent ADR-021 mismatch since Phase 3, harmless only while no listener existed; the event's own docblock already claimed "after a POS sale commits"). 6.3 moves the dispatch after the transaction (the §3.8 anchor 9 location is now `SaleService.php` :261); a structural test pins the position AND the `$invoice = DB::transaction(` capture — a `return DB::transaction(` left in place made the dispatch unreachable dead code, caught live by the end-to-end test in this session.
2. **The expected-cash formula reads EVERY ledger row on the account in the window (no type filter).** Decision 5's named terms (`handover_in`, `refund_disbursement`, `expense`) are the rows that exist today; the 6.4/6.6/6.7 writers (`adjustment`, `supplier_payment`, `opening_balance`) are real physical movements for the drawer and are counted by construction — a type filter would misstate the drawer the day such a writer lands. The online-channel formula is completed the same way: `advance_receipt` credits (ADR-026's Path B reimbursement) are money INTO the channel's custody, so the "courier_settlement credits" read counts them too. Proven by tests seeding those types.
3. **The listener reports through `SaleCollectionResult` and logs a refusal** instead of throwing into the POS request — the sale already committed; the named refusal is logged (invoice, legs, reason) and the missing row surfaces on the reconciliation; the manual re-trigger posts after the admin reactivates the account (decision 4's "retried by the same manual re-trigger").
4. **The 23505 conversion runs inside a savepoint** so the enclosing transaction stays usable for the winner lookup (PostgreSQL aborts a transaction after a failed INSERT). The backstop race is proven with a SEPARATE PHP process (`tests/Concurrency/Fixtures/closing_backstop_child.php`, its own PDO sessions) — a forked child shares libpq sockets and its exit's Terminate kills the parent's connections.
5. **Submit-time validations added:** a FUTURE closing date (application time) is refused by name; an INACTIVE or missing closing account is refused (a deactivated drawer is not closed); the same-branch rule for non-admins with the admin's any-branch reach (§3.5: "the admin sees everything"). Offline-synced invoices are skipped by the listener (`@deferred(Phase 8)` — the overview table's "online-mode only").
6. No config keys, no new permission tokens, no routes (no screens yet — 6.7).

### Acceptance criteria — Session 6.3
- [x] The `SaleCompleted` listener posts exact cash legs (all partial/zero/non-cash cases named tests), idempotent on re-dispatch, post-commit only.
- [x] Expected-cash computation proven against a hand-seeded ledger (each formula term individually — handover_in, refund, expense; the salesperson residue surfaced but excluded).
- [x] Day-boundary math in app-TZ (the UTC-evening test case: a sale and a closing straddling the 18:00 UTC window — the 5.9 lesson applied to money).
- [x] Double-submit-safe (same-day duplicate refused with the named message; the DB backstop proven by race).
- [x] Contention suite green; guard test proves zero ledger writes from closings.
- [x] Full suite green on fresh PostgreSQL (1,780 passed / 8,726 assertions — up from 1,733 / 8,455: +47 tests, +271 assertions, zero failures), Pint clean. Committed AND pushed.

---

## Session 6.4: Cash Discrepancy Resolution Core — Closings and Handover Mismatches (WF-15)

**Goal:** Implement WF-15 as the system's honesty boundary: admin investigates and resolves closing discrepancies and handover mismatches; facts are recorded, originals are never overwritten, and the `adjustment` ledger type exists ONLY as an explicit admin action inside a resolution. **No UI** — 6.7 builds the queue.

**Estimated time:** 3-4 hours

### Prerequisites
- Session 6.3 complete.

### Deliverables

**1. `CashDiscrepancyService`** (`app/Modules/Cash/Services/CashDiscrepancyService.php`):
- `resolveClosing(CashClosing $closing, User $admin, string $decision, string $notes, ?array $adjustments = null)`: state guard (`submitted`/`investigating` only, re-verified under the document row lock), sets `investigated_by`/`resolution_notes`/`resolved_at`, status → `resolved`; when the decision requires a ledger correction, the EXPLICIT adjustment spec (`account`, `amount` signed, `reason` — all three mandatory, validated before any write) writes ONE `adjustment` row per spec via `CashLedgerService` (reference `cash_closing`, the admin's actor + mandatory reason) in the SAME transaction — audit `cash.discrepancy.resolve` inside (payload: decision, notes, the immutable facts, every adjustment line), event `CashClosingDiscrepancyResolved` after commit (carries `adjustmentPosted`).
- `resolveMismatch(CashHandover $handover, User $admin, string $decision, string $notes, ?array $adjustments = null)`: same shape for the handover residue (`mismatched` only; `status → resolved`, `resolved_by/at`, `resolution_notes`); the typical adjustment debits the salesperson account's mismatch residue (the shortage acceptance, §3.7 decision 7) — every adjustment is per-account, explicit, and reasoned; the service infers NOTHING from the decision.
- The decision vocabulary is CLOSED per document kind (WF-15 step 3's examples): closings — `counting_error` / `shortage_accepted` / `excess_identified` / `further_action_required`; handovers — `counting_error` / `shortage_accepted` / `recovered` / `further_action_required`; an unknown decision is refused with the list named; findings/notes are mandatory.
- The policy-red-line tests: no code path writes an `adjustment` row outside `resolveClosing`/`resolveMismatch` (the structural guard scan extended — `CashWriterGuardTest`'s adjustment allow-list); no salary-deduction/effect exists anywhere (WF-15 step 5 — a word scan + the policy-documentation test); resolution NEVER mutates `counted_cash`/`expected_closing_cash`/`opening_cash`/`discrepancy`/`salesperson_entered_amount`/`supervisor_entered_amount` or either confirmation timestamp (the immutability assertions).
- **ADR-029** recorded in the commit: resolution-is-documentation-first + adjustment-as-explicit-admin-action (decisions 6-7).

**2. Read support for the queue** (`CashQueryService`): `pendingResolutions(limit)` (closings with `discrepancy <> 0` in status submitted/investigating + mismatches open, oldest first, relations eager-loaded — admin-only BY THE POLICY, the queries refuse nothing) and the per-day ledger replay `dayLedger(CashAccount|Branch, date)` the admin investigation view uses — the SAME application-time window as the closing formula (`dayWindow()` is the one definition; the replay's net IS the closing's net movement) — bounded queries (the docs/06 discipline).

**3. `@deferred(Phase 9)` anchor added in this commit:** WF-14 step 9's "scheduled daily cash report email" — the `CashClosingService` docblock + the docs/11 Phase 9 anchor (rule 10).

**Session 6.4 execution notes — plan-vs-reality, recorded in the session commit (rule 2, never silent):**

1. **WF-15 step 4 names `cash_closings.resolved_by`; docs/03 §3.10 defines no such column.** The authority table's `investigated_by` IS the resolver (the plan's own deliverable text already said so); the audit `cash.discrepancy.resolve` carries the actor explicitly for both document kinds. No schema change.
2. **The decision vocabulary is a closed set per document kind, and the service infers NO adjustment from a decision** (the red line made structural): a counting error does not auto-credit, a shortage does not auto-debit — the admin specifies every correction (account, signed amount, reason). The typical shapes (counting error → re-aligning credit; shortage → residue debit; handover counting error → +residue branch / −residue salesperson) are documented in the service docblock and proven by tests, never automated.
3. **An adjustment's `performed_at` is the REAL correction time** (app-side `now()`): it lands in the CURRENT day's window and realigns the expected cash of the closing computed after it (ADR-028's opening carries the previous counted truth forward) — the forward realignment is proven. Back-dating corrections is not a feature (the ledger is append-only; a wrong adjustment is corrected by a new explicit one).
4. **`investigating` is accepted as a from-state** (reachable by 6.7's queue investigation action); 6.4 adds no "start investigation" method (scope — the plan lists resolve + read support only).
5. **A small 6.3 refactor:** `CashQueryService::dayWindow()` is now the ONE day-window definition and `closingAccountFor()` the ONE resolution of "the closing account" — `CashClosingService` delegates to both, so the investigation replay and the expected-cash computation can never disagree about a boundary or an account.
6. **The concurrency proofs use the real flows on the alt connection:** the residue debit vs an in-flight sale-collection posting on the same salesperson account (55P03, whole-resolution rollback, retry chaining off the fresh balance); two resolutions of one closing (document-lock serialization + the state guard's exactly-one-winner).
7. No config keys, no new permission tokens, no routes (no screens yet — 6.7).

### Acceptance criteria — Session 6.4
- [x] Both resolution paths implemented with full state guards; originals proven immutable; resolution fields set by the actor.
- [x] Adjustments: only via explicit admin action, always reasoned, always referenced, exact type `adjustment`, balance/mirror exactness under lock (race-tested with a concurrent posting on the same account).
- [x] The structural guard proves no other `adjustment` writer exists.
- [x] Zero-difference closings resolve without any ledger row (tested — most resolutions are pure documentation).
- [x] Audit inside transactions, events after commit (tested).
- [x] The Phase 9 email anchor recorded (docblock + roadmap).
- [x] Full suite green on fresh PostgreSQL (1,803 passed / 9,175 assertions — up from 1,780 / 8,726: +23 tests, +449 assertions, zero failures), Pint clean. Committed AND pushed.

---

## Session 6.5: Expense Core — Submission, Approval, Branch Debit, Evidence (WF-22)

**Goal:** Implement WF-22 as a service: supervisor submits (own branch), admin approves (branch debit under lock) or rejects (reason), evidence uploads privately, approved rows become immutable, `EXP` numbering lands (offset 9000007). **No UI** — 6.8 builds it.

**Estimated time:** 4-5 hours

### Prerequisites
- Session 6.1 complete (skeletons, ledger service). Independent of 6.2-6.4's code but sequenced after them to keep guard-test scope focused.

### Deliverables

**1. Migration** (already landed in 6.1 — this session consumes it).

**2. `ExpenseNumberService`** — offset **9000007**, `EXP-{YY}-{NNNNN}` per FY (the `ReturnNumberService` pattern verbatim; the registry docblock updated to list 9000007; FY resolved by `expense_date` — a closed-FY date refused with the named message).

**3. `ExpenseService`:**
- `submit(User $supervisor, Branch $branch, string $category, float $amount, string $expenseDate, ?string $description, ?UploadedFile $evidence)`: own-branch scope (policy), `amount > 0` validation, evidence → PRIVATE disk (`storage/app/private/expenses/{FY}/{branch}/…`), row `pending`, audit `expense.submit` inside, event `ExpenseSubmitted` after commit.
- `approve(Expense $expense, User $admin, ?string $note)`: state guard (pending only), ONE transaction — status → `approved`, `approved_by/at`, `CashLedgerService::post()` `expense` DEBIT on the branch account (reference `expense`, reference_id the expense id, app-side `performed_at`), audit `expense.approve` inside, event `ExpenseApproved` after commit. The debit is NOT balance-gated (the ADR-025 rule — an approved expense is a settlement fact; the branch mirror may go below zero, documented + tested).
- `reject(Expense $expense, User $admin, string $reason)`: status → `rejected` + `rejected_by/at` + `rejection_reason`; no cash; audit `expense.reject` inside.
- Immutability: approved/rejected rows have NO edit/delete path (service guards + no routes; tested) — WF-22 step 8. A mistaken approval is corrected by a NEW expense referencing the old one in its description (documentation, never mutation).
- Guard test: the expense flow writes ONLY `expense`-type rows (rule 11).

**4. Evidence safety tests:** the private path is not web-reachable (no storage:link symlink, the 5.9 sensitive-data sweep pattern); download authorization (submitter own / approver / same-branch supervisor; other roles 403); upload size/type validation (config-bounded, named messages).

**5. Contention:** expense-approve vs closing-submit on one branch (window stability — the expense debit either lands inside the closing's computed window or after it; both outcomes leave expected/counted coherent — asserted in the 6.3 contention style, extended here).

**Session 6.5 execution notes — plan-vs-reality, recorded in the session commit (rule 2, never silent):**

1. **The expense debit lands on the branch's CLOSING account** (`CashQueryService::closingAccountFor` — the 6.4 one definition): the 'branch' drawer for a physical branch, the 'online_channel' account for the online channel. The plan's "branch cash account" wording is completed for the online channel — an online-channel expense is paid from the channel's account, and the ADR-028 closing formula (every row on the closing account counts) sees every expense (the `expenses` term is now live — proven in the approve-vs-closing race).
2. **Evidence lives on the `local` disk (root storage/app/private — the plan's path verbatim) under expenses/{FY prefix}/{branch code}/**, stored BEFORE the booking transaction and deleted again if the booking fails (no orphan file, no row pointing at nothing — tested with a simulated numberer failure). The validation is config-bounded (`nondon.expenses.evidence_max_kb` = 5120, `nondon.expenses.evidence_allowed_extensions` = jpg/jpeg/png/webp/pdf) and matched against the CONTENT-guessed extension, never the client name; each refusal is named.
3. **Laravel 11's `serve => true` on the local disk registers `/storage/{path}` (`FilesystemServiceProvider::serveFiles`)** — on a PRIVATE disk it honours only SIGNED relative URLs: an unsigned request is refused (403 outside production, 404 in it) and the app never issues a signed URL for evidence. The ONLY way in is the authorized `ExpenseEvidenceController` (`ExpensePolicy::view`); the test proves the unsigned direct request never reaches the file (and that the public disk never holds a copy).
4. **The closed-FY refusal fires BEFORE anything is stored or written** (`ExpenseNumberService::assertOpen()`, shared with the generator — one named message); a FUTURE expense date is refused by name; the fiscal year is resolved by the expense's BUSINESS date through the new `FiscalYearService::findContainingDate()` (the active year wins when it contains the date; ranges overlap only in test setups) — reusable by 6.6's `payment_date` resolution.
5. **The session's ONLY route is the evidence download** (`GET /expenses/{expense}/evidence`, auth + `ExpensePolicy::view`) — rule 8's five-role matrix pinned: submitter own / same-branch supervisor / admin 200; other-branch supervisor / salesperson / online team / an online supervisor on a physical branch 403; an online supervisor on their OWN channel's expense 200. No-evidence and missing-file are 404.
6. **The approval is NOT balance-gated** (ADR-025 — the branch mirror may go below zero, tested); **immutability** is structural: the service exposes exactly submit / approve / reject, the policy has no update/delete, no edit/delete route exists (tested); a fresh expense corrects a mistake.
7. No ADR this session (docs/23 pre-assigns ADR-030 to 6.6; decision 9 is already decided — the two refinements above live here and in the service docblocks).

### Acceptance criteria — Session 6.5
- [x] WF-22 steps 1-8 literal: submission fields + evidence, approval = status + branch debit in one transaction, rejection = reason + no cash, immutability proven.
- [x] EXP numbering FY-scoped with the closed-FY refusal (named message + test).
- [x] Evidence: private storage, authorized download only (all five roles tested).
- [x] Guard test proves the exact type set; contention test green.
- [x] Audit inside transactions; events after commit (tested).
- [x] Full suite green on fresh PostgreSQL (1,828 passed / 9,360 assertions — up from 1,803 / 9,175: +25 tests, +185 assertions, zero failures), Pint clean. Committed AND pushed.

---

## Session 6.6: Supplier Payment Core + Supplier-Money Accrual (WF-23)

**Goal:** Close the supplier-money loop (§3.7 decision 10): the outstanding balance finally accrues at receiving, payments debit it under lock with a main-branch cash row, reversals are append-only counter-rows, duplicates are flagged (never blocked), credit notes settle supplier returns (the Phase 5 hand-off), and `SPAY` numbering lands (offset 9000008). **No UI** — 6.8 builds it. This is the phase's biggest cross-cutting change: it extends the Phase 2 receiving flow with its OWN regression tests proving zero impact on the existing receiving guarantees.

**Estimated time:** 5-6 hours

### Prerequisites
- Session 6.5 complete.

### Deliverables

**1. `SupplierPaymentNumberService`** — offset **9000008**, `SPAY-{YY}-{NNNNN}` per FY (payment_date-resolved; closed-FY refused; the registry docblock updated).

**2. `SupplierPaymentService`** (Purchasing module, §3.7 decision 2):
- `record(User $admin, Supplier $supplier, ?Purchase $purchase, float $amount, string $paymentMethod, string $paymentDate, ?string $referenceNumber, ?string $notes)`: admin-only (policy), amount non-zero, method validated against `payment_methods`, row `draft`; duplicate detection (WF-23 step 8): an existing CONFIRMED payment with the same `(supplier, amount, payment_date)` sets the row's needs-review flag (a `needs_review` boolean — a docs/03-compatible extension column, the `refund_reference` precedent) + returns the warning; NOT a hard block (two legitimate same-day installments must work — tested both ways). Audit `supplier.payment.record` inside.
- `confirm(SupplierPayment $payment, User $admin)`: state guard (draft only), ONE transaction — status → `confirmed`, `confirmed_by/at`, `suppliers.outstanding_balance -= amount` under the supplier row lock (locked AFTER the payment row), `CashLedgerService::post()` `supplier_payment` DEBIT on the MAIN branch cash account (reference `supplier_payment`) — POSITIVE amounts only (a credit note confirms differently, below); audit `supplier.payment.confirm` inside; event `SupplierPaymentConfirmed` after commit. Re-confirm refused (named state).
- A credit note (negative amount) confirms through the SAME `confirm()`: the same transaction shape MINUS the cash row (no money moves, §3.7 decision 11) MINUS the main-branch debit; `outstanding_balance -= |amount|` — the SAME direction as a payment, a supplier return settles what we owe and may push the balance negative (execution note 2 corrects the deliverable's "increases" sign slip); the `damage_report_id` linkage is optional (nullable FK) and exists only on credit notes; the audit payload names the credit-note semantics. **ADR-030** recorded: the supplier-money model (accrual + decrement + reversal + credit note, decisions 10-11, both corrections).
- `reverse(SupplierPayment $payment, User $admin, string $reason)`: state guard (confirmed only), ONE transaction — an append-only COUNTER-ROW (positive → credit / negative → debit, same magnitude, reference → the original payment) via `CashLedgerService` (the cash leg of a positive payment reverses with an opposite `supplier_payment` row — the ledger stays append-only, WF-23 step 9); `outstanding_balance` restored (the counter effect under the same supplier lock); original status → `reversed` (+ `reversal_reason` column — docs/03-compatible extension); audit `supplier.payment.reverse` inside; event after commit. The original row is never edited or deleted (tested).
- Confirmed payments cannot be edited/deleted (tested).

**3. The receiving accrual (the Phase 2 extension — `ReceivingService`):**
- Inside the EXISTING receive-confirm transaction: `suppliers.outstanding_balance += Σ(received_qty × unit_cost)` for the lines received in THIS receipt (incremental — partial receives accumulate) under the supplier row lock (AFTER the garments and the receipt — the global ordering; the supplier lock joins the existing lock set without changing garment/advisory ordering). **`purchases.total_cost` is NOT touched** — see execution note 1: it is the ORDERED cost the Phase 2 service already writes; the received cost is derived (`Purchase::accruedCost()`).
- `purchases.total_amount` stays UNWRITTEN (the one writer it could have is speculative until a workflow distinguishes it from `total_cost` — the docblock records this decision; docs/03's column remains for the future, the docs/19 decision-7 speculative-schema rule).
- **Regression proof (non-negotiable):** the full Phase 2 receiving suite green UNCHANGED (every existing test passes without modification); NEW tests assert the accrual (single receive, partial multi-receive accumulation, excess acceptance, zero-cost edge — `unit_cost` is NOT NULL so zero-cost is a data choice, tested for arithmetic honesty); the money-only rule asserted (no garment-status or movement changes beyond the existing `goods_receipt`).
- `SupplierService::getOutstandingBalance()` keeps its signature (the read side just starts showing real numbers); the deactivation guard (`outstanding_balance != 0` refuses) gains its first meaningful test (a supplier with an accrued balance cannot be deactivated — the guard that waited three phases).

**4. Guard tests:** the payment flow writes ONLY `supplier_payment` rows; the accrual writes NO cash rows (goods in ≠ cash out — the WF-23 docblock's own boundary; the cash row fires only at payment confirm).

**5. Contention suite (`tests/Concurrency/SupplierPaymentConcurrencyTest.php`)**: two concurrent confirms of one payment (exactly-one-winner); confirm vs receive accrual racing on one supplier (outstanding ends exact — both effects serialize on the supplier row lock); confirm vs reversal (state-guard loser refuses).

**Session 6.6 execution notes — plan-vs-reality, recorded in the session commit (rule 2, never silent):**

1. **`purchases.total_cost` is NOT touched by the accrual — the plan's (and the gate's) premise was wrong.** `PurchasingService::createPurchase()` / `updatePurchase()` have written `total_cost` at create/edit since Phase 2 as the ORDERED cost (Σ ordered × unit_cost), pinned by `PurchaseFoundationTest` (5,000 / 6,000). docs/24's fact base said "ZERO write-sites" (an erratum is now recorded there). Adding received cost on top would have corrupted the Phase 2 semantics and failed the unchanged-suite proof. The received cost is DERIVED (`Purchase::accruedCost()` — Σ received × unit_cost over the items, never serialized); `total_amount` stays unwritten as planned. Decision 10(a)'s wording is corrected accordingly (ADR-030 §2).
2. **The credit-note direction was a sign slip in the deliverable text.** "`outstanding_balance -= amount` (a negative amount INCREASES the owed balance)" contradicts decisions 10b/11 ("a credit note produces a negative balance deliberately" / "confirm reduces outstanding by |amount|"): a supplier return settles what we owe — confirm subtracts |amount| for BOTH kinds, and a reversal ADDS |amount| back for both kinds. Implemented the correct direction; direction-exact by tests incl. a credit pushing the balance negative (the supplier owes us) — ADR-030 §4.
3. **No excess-acceptance path exists in Phase 2** (the receiving service refuses over-receipts outright — no admin acceptance flow), so the accrual test covers single, partial-accumulating, multi-line and zero-cost receipts; whatever lines a receipt books accrue by construction. No new excess path was built (scope).
4. **Three docs/03-compatible extension columns landed (migration 000099)**: `needs_review` (the duplicate flag), `reversal_reason` (WF-23 step 9), and `damage_report_id` (the credit-note linkage — the plan said "reference must be a damage_report"; the payment document had no column to carry it; nullable FK, restrictOnDelete). `SupplierPaymentReversed::counterRowId` became nullable (a credit note's reversal has no cash row).
5. **The rail is validated against the POS `payment_methods` catalog** (name, active flag, `requires_reference`) rather than a new vocabulary — the existing catalog is the rails truth (decision 14's forward-only flag is untouched).
6. **The deactivation guard's first meaningful test**: an accrued supplier cannot be deactivated (the Phase 2 guard, three phases waiting); a payment settling the balance to zero makes it deactivatable again.
7. The accrual joins the receive transaction's EXISTING lock set as its last lock (after garments and the receipt) — no garment/advisory ordering changed; the Phase 2 purchasing suites + guards ran green UNCHANGED (276 tests) before the new tests were added.

### Acceptance criteria — Session 6.6
- [x] Full WF-23 literal: record → confirm (outstanding decrement + main-branch debit) → reversal (counter-row + restore); duplicates FLAGGED not blocked (both directions tested); confirmed immutability.
- [x] Credit notes: negative amounts, damage-report linkage, NO cash row, direction-exact outstanding math (the deliverable's sign slip corrected — execution note 2).
- [x] The accrual: receiving credits outstanding incrementally (single / partial / multi-line / zero-cost; no excess path exists in Phase 2 — execution note 3); `total_cost` stays the ORDERED cost (execution note 1); Phase 2 suite green UNCHANGED; money-only rule asserted.
- [x] SPAY numbering FY-scoped with closed-FY refusal.
- [x] Contention suite green (supplier-lock serialization proven: confirm vs receive accrual; two confirms; confirm vs reversal).
- [x] Audit inside transactions; events after commit (tested).
- [x] Full suite green on fresh PostgreSQL (1,853 passed / 9,577 assertions — up from 1,828 / 9,360: +25 tests, +217 assertions, zero failures; the Phase 2 purchasing suites green UNCHANGED), Pint clean. Committed AND pushed.

---

## Session 6.7: Cash UI I — Handovers, Closing, Discrepancy Queue, Accounts & Ledger Browser

**Goal:** Build the Cash module's operational surfaces on the Blade component kit (docs/22 conventions — kit components, token classes, responsive, dark-mode safe, ADR-018 pins): handover initiate + receive, the daily closing screen with the expected-cash breakdown, the admin discrepancy-resolution queue, and the accounts/ledger browser including the opening-balance admin action.

**Estimated time:** 4-5 hours

### Prerequisites
- Sessions 6.2-6.4 complete.

### Deliverables

**1. Handover surfaces:**
- "New Cash Handover" (salesperson): current balance prominently (the WF-13 step 1c display), amount entry + confirm, own pending handovers list (today-pinned). The kit form components; `x-ui.confirm` for the submit (the scope-E pattern).
- "Receive Handover" (supervisor): pending queue (own branch, today-pinned), counted-amount entry, match/mismatch outcome display, the residue note on mismatches (the salesperson's account keeps the difference — visible copy, no jargon).
- Cross-visibility rule tested: a salesperson sees ONLY their own rows; the supervisor sees their branch's; a 403 wall between branches.

**2. Daily closing screen (supervisor):** the expected-cash breakdown (opening + handover_in − refunds − expenses, each term a line, the ledger window named), the salesperson-residue informational line, counted-amount entry, submit with double-submit protection (same-day duplicate → the friendly named error), the branch's closing history (immutable display; resolved rows show resolution notes).

**3. Discrepancy resolution queue (admin):** all-branch pending list (closings with discrepancy + open mismatches), the investigation view (the day's ledger replay — `CashQueryService::dayLedger`), the resolution form (decision + notes + optional explicit adjustment per account with reason), ADR-018: the queue is today-pinned operational; the ledger replay allows any date (transactional search).

**4. Accounts & ledger browser (supervisor+):** branch accounts summary (balances + last activity), per-account ledger view (paginated, `idx_cash_tx_account` order, running-balance display), the admin-only `opening_balance` action (set/adjust a branch's starting cash — reason mandatory, the ledger row is the record; the speculative-seeding alternative rejected in 6.1). Salesperson accounts appear for their branch (the supervisor sees the residue line's composition).

**5. Kit + hygiene:** every surface on `x-ui.*` components (form/input/select/table/badge/card per docs/22 scope C/D conventions), token-only colors (the off-brand sweep), skeleton rows on filtered lists, today-pins per ADR-018, responsive at the five user-pinned widths (the scope-G probe pattern), dark-mode safe (the scope-H token architecture). `npm run build` green; compiled-CSS grep; no wire/gate regressions vs the baseline manifest.

**Session 6.7 execution notes — plan-vs-reality, recorded in the session commit (rule 2, never silent):**

1. **Eleven routes, eleven components, zero business logic** (`/cash/handovers`, `/cash/closings`, `/cash/discrepancies`, `/cash/accounts` — central registration, the project convention): Handover List / Create / View, Closing List / Create / View, Discrepancy Queue / Closing Resolve / Handover Resolve, Account Browser / Ledger View. Every write goes through the 6.2–6.4 services (+ the new opening-balance writer below); every typed refusal renders verbatim from the exception types.
2. **The policy surface was tightened by the UI session that first operates the flows (the 5.7 precedent):** `CashHandoverPolicy` gained `viewAny` (initiate / receive / resolve holders) and `view` (participants, same-branch supervisor+, admin — the cross-visibility wall); `CashClosingPolicy::view` now BRANCH-scopes non-admins (the 6.1 token-only rule would have shown another branch's closing — the plan's "403 wall between branches" required it); `CashAccountPolicy::view` scopes SALESPEPERSON accounts by the owner USER's branch (the accounts carry none — decision 8), read through a direct query because a partial eager-load (`user:id,username,full_name`) nulls the relation's branch — caught live by the route test; `CashAccountPolicy::openingBalance` (admin only) gates the opening-balance action. `viewAny` stays token-based everywhere; the components scope the DATA.
3. **The opening-balance action** (`CashAccountService::postOpeningBalance()`): the FIRST and ONLY `opening_balance` writer — signed (positive credits / negative debits), the ONE reference-less row kind, reason mandatory, audit `cash.account.opening_balance` INSIDE the transaction (a verb added to the §3.4 list by this session; category `cash` via the existing prefix map).
4. **Three Blade authoring findings, now pinned by a compile-and-lint structural test** (every cash view is compiled through `BladeCompiler` and the PHP is linted — a guard the earlier UI scopes did not have): (a) `__()` strings containing parentheses inside a component ATTRIBUTE break Blade's attribute compiler (`''.e(__('Note (optional)` — the closing paren and brace are swallowed); (b) an apostrophe escape inside an `@js(__('…'))` confirm message breaks the compiled PHP; (c) `'` and `&` inside attribute-string labels double-escape (`&#039;`, `&amp;` — seen live on the queue's residue header and the sidebar item). The rule adopted: bound `:label="__(…)"` attributes for anything but plain words; no apostrophes inside confirm messages.
5. **ADR-018 as implemented:** the handover LIST pins non-admins to today (an operational queue; crafted ranges ignored server-side); the closing HISTORY and the ledger replay are transactional searches (any date, branch-scoped); the admin-only discrepancy queue lists every OPEN item (the admin is the one role the rule never pins, and an open item from an earlier day is still open work).
6. **The responsive probe found one real defect:** the closing-resolution ledger table overflowed the page at 1280 (554 px) — fixed with the kit table WRAPPER (horizontal scroll inside the card), `min-w-0` on the grid children and an `xl` breakpoint for the three-column resolve layout. Re-probed: ZERO overflow on every admin / supervisor / salesperson screen at 360, 390, 768, 1024, 1280 and 1920 (50+ probes). Two label-escaping defects fixed (note 4c).
7. **The sidebar gains a "Cash" group** (four `@can`-gated items): the layout's gate count moves 35 → 43 — an intentional, documented delta (the file is outside the scope-F manifest; every other existing view is untouched).
8. **Evidence** (the scope-G/H pattern): `storage/app/public/scope-cash1/` — 17 screenshots (light + dark at 1280 across the three roles' surfaces; 390 + 1920 for the handover screens), produced by the committed `scripts/seed_cash_ui_evidence.php` (known users + a realistic cash state through the REAL services) and `scripts/cash_ui_evidence.sh` against `php -S` on the seeded app database. `npm run build` green (CSS 60.02 kB).

### Acceptance criteria — Session 6.7
- [x] All four surfaces live, routed, policy-gated (the 5-role route matrix tested: 200/403 per §3.5 — 8 route-matrix tests + the cross-visibility wall on documents).
- [x] Every service rule surfaced honestly (balance display, counted-amount movement, residue note, expected breakdown, immutability, resolution copy — the Livewire flow tests assert the copy and the service outcomes).
- [x] Kit adoption + token sweep + responsive probe + dark-mode pass (evidence in `storage/app/public/scope-cash1/`; 241 kit tags, 0 off-brand colors, 0 native onclick, 0 wire:confirm; zero overflow at six widths).
- [x] Structural checks (balanced directives, kit resolution, every view compiled + linted; the layout's gate delta +4 documented) + `npm run build` green.
- [x] Full suite green on fresh PostgreSQL (1,878 passed / 10,103 assertions — up from 1,853 / 9,577: +25 tests, zero failures), Pint 458 PASS, `route:list` 122 (+11 cash routes + 1 evidence seeder script). Committed AND pushed.

---

## Session 6.8: UI II — Expenses, Supplier Payments, Payment-Method Admin

**Goal:** Build the remaining Phase 6 surfaces: the expense submit/approve screens (Expenses module), the supplier-payment record/confirm screens + the supplier outstanding display (Purchasing), and the payment-method management screen (admin settings semantics, §3.7 decision 14). Same kit conventions as 6.7.

**Estimated time:** 4-5 hours

### Prerequisites
- Sessions 6.5-6.6 complete.

### Deliverables

**1. Expense surfaces (WF-22 UI):**
- "New Expense" (supervisor): category, amount, date (Flatpickr-free — the kit date input), description, evidence upload (progress + size feedback), own-branch pending list (today-pinned).
- Approval queue (admin): all-branch pending expenses, the evidence viewer (authorized download), approve/reject modals (reason mandatory on reject — `x-ui.confirm` tone).
- The expense's cash row surfaced on its detail view (amount, account, balance_after — the money trail visible, the 5.5 receipt-printing philosophy: documents tell the whole story).

**2. Supplier payment surfaces (WF-23 UI):**
- Supplier view extension: the outstanding balance + payment history (admin-only — the docs/05 §4.1 supplier-info wall re-tested for the new surface).
- "New Supplier Payment" (admin): supplier picker, outstanding display, optional purchase link (the purchase picker shows received purchases with `total_cost` — the accrual's number visible), amount/method/reference/date, the duplicate warning banner when the detection fires (needs-review rows carry the badge until confirmed), draft → confirm flow (confirm is the money event — `x-ui.confirm` + the main-branch debit preview).
- Credit-note form (negative amount, damage-report linkage) — the supplier-return settlement surface (the Phase 5 hand-off closed); direction copy exact ("reduces what we owe" for positives, "reverses the owed balance" for credit notes).
- Reversal flow: reason mandatory, the counter-row preview shown before confirm.

**3. Payment-method admin (decision 14):** list + edit form (display_name, requires_reference, is_cash_method, sort_order, active toggle), the last-active-cash-method guard (named message), delete impossible (deactivate only — the UI never offers deletion; tested), audit `payment_method.update` with before/after values. POS reads the same list — a deactivated method vanishes from POS on next load (tested end-to-end).

**4. Kit + hygiene:** identical conventions to 6.7 (kit components, tokens, responsive probe, dark mode, ADR-018 pins, structural checks, build green). Evidence in `storage/app/public/scope-cash2/`.

**Session 6.8 execution notes — plan-vs-reality, recorded in the session commit (rule 2, never silent):**

1. **Six routes, five new components, two extended surfaces — zero business logic:** `/expenses` (list / create / view), `/suppliers/{supplier}/payments/new` (+ `?credit=1`), `/supplier-payments/{payment}`, `/settings/payment-methods`; the Phase 2 `SupplierView` gained the supplier-MONEY section (the live outstanding, the payment history with the duplicate flags and the credit-note badge, the received purchases with ordered vs accrued cost — the Phase 2 "Purchase History" placeholder replaced) and the two new-form buttons; the nav gains "Expenses" (Cash group) and "Payment Methods" (System group).
2. **Policies:** `PaymentMethodPolicy` (manage / viewAny / update — the admin-only `system_settings.manage` semantics, the printer-settings precedent; registered in the policy map). The supplier surfaces stay admin-only through the EXISTING `SupplierPolicy::view` + `SupplierPaymentPolicy` — the docs/05 §4.1 wall holds by construction; the 403 body leaks no supplier field (tested with a poisoned supplier name and the outstanding figure).
3. **`PaymentMethodService::update()`** (Sales module — the catalog's own): the editable set is `display_name / requires_reference / is_cash_method / sort_order / is_active`; `name` is IMMUTABLE (`sale_payments` references it by string); the LAST-CASH-METHOD GUARD refuses both deactivating the last active cash method AND stripping its cash flag — the refused FIELD is named; DEACTIVATE-ONLY (no delete path on the component, the service or the view — structural); the `payment_method.update` audit carries before/after of the CHANGED fields only (a no-change save writes an audit row with null values). POS END-TO-END: a deactivated method is refused by `SaleService` by name and returns on reactivation (tested).
4. **The credit-note form defaults to the reference-less cash rail** — a credit note moves no cash, and a bank rail would demand a slip number that does not exist for a goods return; the admin types the magnitude, the sign is the instrument's (decision 11). The credit-note copy is direction-exact on both the form and the payment page ("reduces what we owe", "reverses the owed balance").
5. **The payment page loads the supplier WITHOUT a column list** — the outstanding (hidden by default, revealed for the admin in render) must be present for the debit/reversal preview; a partial eager-load (`supplier:id,name,code`) nulled it — the 6.7 partial-eager-load lesson recurred and was caught by the component test.
6. **The 6.5 immutability test's route-surface expectation was UPDATED, not weakened:** the expense routes are now exactly the four GET screens (list / new / show / evidence) and still no edit or delete route — approve/reject are Livewire actions behind the policy on the show screen.
7. **A cosmetic correction spanning five exception classes:** the typed messages printed the actor as `user #N ()` — the User model has no `name` attribute; every `$actor->name` became `full_name ?? username` (Cash, Expenses, Purchasing exceptions + the new service).
8. **Evidence** (the scope-G/H pattern, continuing 6.7): `storage/app/public/scope-cash2/` — 20 screenshots (light + dark at 1280 across the admin's expense / supplier / payment / payment-method screens and the supervisor's expense screens; 390 for the supervisor's list + create), ZERO overflow on all ten screens at 360 / 390 / 768 / 1024 / 1280 / 1920, produced by the committed `scripts/seed_cash_ui_evidence_2.php` + `scripts/cash_ui_evidence_2.sh`. The inline `@error` styling inside checkbox component tags was removed (the checkboxes stopped rendering under it — the error text renders below the row instead). `npm run build` green.

### Acceptance criteria — Session 6.8
- [x] All three surface groups live, routed, policy-gated (5-role matrices per §3.5 — supplier surfaces 403 for every non-admin, incl. the online supervisor).
- [x] The duplicate-warning banner, credit-note copy, reversal preview, and last-cash-method guard all have named tests + UI states.
- [x] Sensitive-data sweep: supplier contact/cost fields absent from non-admin responses (the 5.9 pattern re-run over the new surfaces — poisoned name + outstanding, every non-admin role, every new route).
- [x] Kit adoption + token sweep + responsive + dark-mode evidence; structural checks (kit resolution, balanced directives, every view compiled + linted); build green.
- [x] Full suite green on fresh PostgreSQL (1,901 passed / 10,532 assertions — up from 1,878 / 10,103: +23 tests, +429 assertions, zero failures), Pint 470 PASS, `route:list` 128 (+6). Committed AND pushed.

---

## Session 6.9: Phase 6 Integration & Hardening

**Goal:** End-to-end integration proving the full Phase 6 vertical: sale → collection → handover → closing → discrepancy → resolution across branches and the online channel; expense → approval → closing; payment → confirm → outstanding → reversal; the 5-role permission matrix for every Phase 6 route; the contention consolidation; audit completeness; sensitive-data safety; ADR-018 day rules; fiscal-year gates; performance targets; and documentation closure (roadmap status, tracker, ADR cross-refs, `@deferred` anchors for Phases 7-9). Mirrors `Phase5IntegrationTest`.

**Estimated time:** 3-4 hours

### Prerequisites
- Sessions 6.1-6.8 complete.

### Deliverables

**1. `tests/Feature/Phase6IntegrationTest.php`** (`describe` blocks, the established seeding conventions):
- The full cash lifecycle E2E: a POS cash sale → the salesperson account credited → handover initiated → received matched → branch credited → closing submitted (expected math exact) → a second day with a mismatched handover + an expense → closing with discrepancy → admin resolution with an explicit adjustment → every ledger row's type/amount/reference/balance_after exact; the mirror = Σ ledger rows at every step (the three-way agreement).
- Expense composition: submit → approve (branch debit) → the next closing's expected reflects it; rejection leaves zero cash trail.
- Supplier money E2E: purchase received (accrual) → partial payment (outstanding decrement + main-branch debit) → duplicate attempt flagged → credit note on a supplier-returned damage report (outstanding direction exact, no cash) → reversal (counter-row + restore) → supplier deactivation guard fires on the live balance.
- Payment-method matrix: cash/bKash split sales (exact legs), a deactivated method's forward-only behavior, the last-cash-method guard.
- 5-role route matrix + scoping (every Phase 6 route, 200 vs 403, branch/channel walls).
- Audit completeness (every action's row inside its transaction; rollback atomicity proven with a forced failure) + sensitive-data sweep (supplier/cost fields, evidence URLs, cross-branch balances).
- ADR-018 list/board pinning + the app-TZ day-window suite (the UTC-evening money cases).
- Fiscal-year gates (closed-FY EXP/SPAY refusals; zero movement rows across the whole cash vertical).
- docs/06 performance: lookups < 200ms (balance/queue), closing computation < 500ms on a 1,000-row ledger day, list query-count bounds, index backstops present (the 5.9 pattern).
- ADR cross-ref closure (027-030 cited from their implementing sessions).

**2. `tests/Concurrency/Phase6CrossModuleContentionTest.php`** — the REAL multi-connection race: sale-collection vs handover-complete vs closing-submit vs expense-approve converging on ONE branch's account set; every loser genuinely blocks (55P03) or refuses with a named message; exactly-one-winner per handover; the mirror/ledger agree after every interleaving; zero drift.

**3. Hygiene:** `./vendor/bin/pint` clean; full suite green on fresh PostgreSQL (final numbers in the commit message); `php artisan route:list` verified.

**4. Roadmap + tracker + docs closure** (`docs/11` Phase 6 → implementation complete; this file's tracker; docs/16 §3 Phase 6 rows marked delivered; the `bank_deposit` re-deference + Phase 9 email anchor restated in the roadmap; `CURRENT-STATUS.md` phase board 6 → DONE, next actions → Phase 7 planning gate).

**Session 6.9 execution notes — recorded in the session commit (rule 2):**

1. **The lifecycle E2E runs across TWO REAL DAYS via `Carbon::setTestNow()`** — every `performed_at` / `submitted_at` is stamped app-side by the services (decision 16), so time travel produces genuine day windows and the closing's opening/previous-closing logic is exercised for real (no back-dated inserts in the lifecycle test; the 1,000-row performance fixture is the one honest exception, built with explicit app-time stamps).
2. **The three-connection race proves the ADR-027 promise literally:** the POS sale COMMITS while the collection listener's posting blocks on the salesperson account (55P03) — the ledger momentarily lags the sale with zero partial credit, exactly as decided; the manual re-trigger posts once the receive releases the lock; the closing submit and the expense approve block on the branch account and land on their retries; mirror == Σ ledger on both accounts; exactly one pair of legs.
3. **The phase exit criteria, proven:** the 5-role matrix over all 19 Phase 6 routes (incl. the evidence download and the payment-method screen); 13 audit actions with category + actor attribution and rollback atomicity (a refused closing / approval / reversal writes no audit row); the sensitive-data sweep (a poisoned supplier name + contact, the 777.77 cost, the private evidence path, cross-branch balances — nothing reaches a non-admin Phase 6 screen); ADR-018 (the handover list's server-side today pin; the closing history + the ledger replay as transactional searches; the UTC-evening window through the REAL services with the DB session in UTC); the FY gates (closed-FY EXP/SPAY refusals); ZERO garment movements across the whole vertical; docs/06 performance (balance + queue lookups < 200 ms, the 1,000-row closing computation + submit < 500 ms each, both lists < 40 queries, the seven binding indexes present); the contention consolidation (eight Phase 6 race suites registered, each on the real harness with the 55P03 proof); ADR-027..030 cited from the implementing code + present in the ADR summary.
4. **Two harness findings, recorded honestly:** (a) the integration test's FIRST full run collided with the still-running baseline suite on the SAME `nondon_test` database — two Pest processes racing `migrate:fresh` produced 30 spurious failures in the baseline log; a harness mistake, not a product defect. The rule, now in `CURRENT-STATUS` known debt: never run two Pest processes against `nondon_test` concurrently. (b) Pest's `toContain()` is variadic — a second argument is a NEEDLE, never a message; seven message-carrying `toContain` slips across the 6.x test files were corrected to `toBeTrue(str_contains(…))` / `in_array` (the 6.3 session caught the same trap in its own tests).
5. **No product code changed in 6.9** beyond Pint formatting of the new tests — the phase closes on the 6.1–6.8 implementation exactly as the per-session suites left it.
6. **Docs closure:** `docs/11` Phase 6 → implementation complete with the 6.2–6.9 summary + the two re-deferred anchors restated (`bank_deposit`, the Phase 9 cash-report email); `docs/16 §3` type-registration row — Phase 6's share NONE by design, proven; `CURRENT-STATUS` phase board 6 → DONE, next actions → the Phase 7 planning gate.

### Acceptance criteria — Session 6.9
- [x] `Phase6IntegrationTest` green with every describe block listed in the commit message (12 describe blocks / 21 tests).
- [x] `Phase6CrossModuleContentionTest` green (the real three-connection race, the exactly-one-winner proof, zero drift).
- [x] Full suite green on fresh PostgreSQL (1,923 passed / 10,919 assertions — up from 1,901 / 10,532: +22 tests, zero failures), Pint 472 PASS, `route:list` 128.
- [x] Docs closure complete (roadmap, tracker, ADRs cross-referenced, anchors re-deferred explicitly).
- [x] Committed AND pushed (`test(phase-6): integration & hardening — full lifecycle, permissions, audit` — `95ad1b0`).

---

## Appendix A — Reference Documents

| Document | Used for |
|---|---|
| `docs/01-business-requirements.md` §4 (roles), §11-13 (cash/close/expense rules), §19 (supplier payments), §21 (finance boundary) | The workflow rules Phase 6 implements |
| `docs/03-database-design.md` §3.10 (cash), §3.14 (expenses), §3.15 (supplier payments), §8.2 (cash reconciliation) | The schema and the reconciliation formula |
| `docs/04-inventory-workflow.md` WF-13/WF-14/WF-15/WF-22/WF-23 | The five workflows, step by step |
| `docs/05-security-design.md` §3.5/§4.1 | Tokens + the role matrix Phase 6 enforces |
| `docs/06-performance-strategy.md` | Query budgets for the new screens |
| `docs/07-api-documentation.md` §10 | The referenced (not built) cash endpoints |
| `docs/10-architecture-decisions.md` ADR-020/021/025/026 + new ADR-027..030 | The lock/event/cash-boundary decisions this phase extends |
| `docs/11-development-roadmap.md` §Phase 6 | The phase contract + exit criteria |
| `docs/16-phase-3-remaining-risks-remediation-plan.md` §3 | The deferred-work rows Phase 6 owns |
| `docs/18` / `docs/20` | The gate pattern Session 6.0 follows |
| `docs/17` §3.6/§4.8 + `docs/19` §3.7 decisions 3-5 | The minimal-cash hand-offs this phase consumes |
| `docs/22-uiux-audit-and-modernization-plan.md` + the kit | The UI conventions 6.7/6.8 adopt |

## Appendix B — Open Points Carried Into Implementation

1. **The WF-14 formula mapping** (§3.7 decision 5) reinterprets the narrative "− Cash Handovers (to supervisor)" term as the salesperson-side outflow; the branch-side closing derives everything from the ledger. If the owner reads the workflow differently (e.g., closings intended per-SALESPERSON), the gate session must re-decide before 6.3 — the docs/03 `UNIQUE(branch_id, closing_date)` schema supports the branch-level reading, which is what this plan assumes and states explicitly.
2. **`purchases.total_amount` stays unwritten** (§3.7 decision 10) — if the owner wants invoice-level purchase totals (transport, discounts) distinct from supplier-owed cost, the writer lands in a future session with its own ADR; nothing in Phase 6 blocks it.
3. **The scheduled daily cash report email** (WF-14 step 9) is Phase 9 — the 6.4 anchor records the trigger point (closing submit).
4. **`bank_deposit`** re-deferred to Phase 9/10 planning with recorded semantics (§3.7 decision 12) — the `OnlineReturnService` docblock pointer updates in 6.1 so no session after Phase 6 expects it from this phase.
5. **Offline cash operations** (handovers/closings taken offline, synced later) are Phase 8 — every Phase 6 flow assumes online mode and says so in its service docblock.
6. **Expense categories** are free-text per docs/03 (`VARCHAR(100)`) — if the owner wants a fixed category list with reporting integrity, that is a Phase 9 reporting-driven amendment; Phase 6 validates presence only (the docs/03-compatible minimal reading).
