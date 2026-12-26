# Phase 6 — Pre-Implementation Safety Review (Session 6.0 GATE)
## Nondon ERP Development Plan

**Version:** 1.0
**Date:** 26 December 2026
**Executes:** `docs/23-phase-6-session-breakdown.md` §Session 6.0 (the phase's own mandatory gate — the docs/18 / docs/20 pattern carried forward)
**Session:** 6.0 of `docs/23-phase-6-session-breakdown.md` — **no Phase 6 feature code exists in this diff**
**Codebase state reviewed:** `main` @ `779b0cc` (the Phase 5 closure commit), working tree clean; zero application/schema/route changes by this session.

**GATE VERDICT: PASS — all five items CHECKED. Session 6.1 may begin.**

---

## 0. Verification Environment (honesty note)

The sandbox machine was recycled between the Phase 5 closure push and this review; the portable runtime binaries survived under `/home/z/runtime` and the repository checkout is the working tree at HEAD `779b0cc`. Every result below comes from THIS machine, THIS session, on a freshly migrated database:

| Step | Result |
|---|---|
| Codebase state | `main = 779b0cc` (Phase 5 closure), `git status` clean; the two Phase 5 session commits (`6e80acc`, `779b0cc`) verified pushed to `origin/main` before any evidence was collected |
| Runtime | PHP 8.4.23 (static-php-cli build, `/home/z/runtime/php/php`), PostgreSQL 17.6.0 (portable server binaries, `/home/z/runtime/pg`) — the identical toolchain that produced the 5.9 baseline |
| Database | `nondon_test` on 127.0.0.1:5433, `migrate:fresh --env=testing --force` re-ran the full 94-migration set clean (including the now-committed `2026_12_26_000001_create_spatie_permission_tables` — the `vendor:publish` per-machine step docs/20 §0 needed is GONE since `b04e88f`) |
| Per-machine env note (honesty) | The recycled machine lost the previous session's `APP_KEY` environment variable: the FIRST full-suite run failed 586 tests with `MissingAppKeyException` (session/auth surfaces could not encrypt). A key was generated and supplied via the RUN-TIME ENVIRONMENT ONLY — never written to any committed file (`php artisan key:generate --show` → exported as `APP_KEY` per the docs/20 §0 "real environment variables win" discipline; the committed `.env.testing` keeps `APP_KEY=` empty). The re-run below is the clean baseline, not a mask: 585 of the 586 failures were the single missing-key cause; the suite was re-proven green end-to-end |
| Runner note | `php -d memory_limit=1G vendor/bin/pest` — the same runner-note disclosure docs/20 §0 made; no test or configuration change involved |
| Baseline regression | **1621 passed / 7649 assertions, 339.14s, exit 0** on the fresh-migrated `nondon_test` — EXACT match with the baseline recorded in `docs/CURRENT-STATUS.md` (5.9 at `6e80acc`: 1,621/7,649) |
| Pint | 378 files PASS (the Phase 5 final count, unchanged — consistent with a docs-only diff) |
| Boot sanity | `php artisan route:list` renders — **Showing [110] routes** (the honest measured value at HEAD; `CURRENT-STATUS.md`'s 5.9 line said "114 routes" — the boot fact stands either way; 110 is the mechanically counted figure this environment produces and docs/23's sessions treat 110 as the pre-Phase 6 route count) |

The suite is the owner's non-negotiable acceptance evidence (docs/23 §2 rules 1/13): "tests pass" means *these* 1,621 tests, run fresh, on PostgreSQL — re-proven before this review, so any failure a Phase 6 session sees later is its own.

---

## 1. Checklist Item 1 — All 18 `@deferred(Phase 6)` Anchors Verified Present and Accurate

**Verdict: CHECKED — all 18 anchors re-checked against HEAD `779b0cc`; zero semantic drift; every description in docs/23 §3.8 matches the code. One comment-level citation drift found (anchor 1/2's "docs/03 §3.13" → the section is §3.10 today); the correction is assigned to 6.1's commit (comment-only, no behavior).**

Each anchor below was opened at HEAD during this review (not from memory):

| # | Anchor | Verified at HEAD `779b0cc` | Verdict | Named passing evidence |
|---|---|---|---|---|
| 1 | `cash_accounts` minimal WF-16 footprint; `user_id` + UNIQUE(account_type, user_id) absent; `salesperson` type out of the CHECK "until the first Phase 5/6 account kind lands" | Migration `000080` docblocks :7-25/:20-23/:39-41 read verbatim; **the LIVE migrated database proves it** (§3.1 below: CHECK = `('online_channel','branch')`, columns = id/account_type/branch_id/current_balance/is_active/timestamps, the only UNIQUE = `cash_accounts_type_branch_unique`) | PRESENT — accurate | `CourierSettlementTest` :709 — the settlement hand-off guard (writes ONLY `courier_settlement` rows); the fresh migration itself (this session's §0 table) |
| 2 | `cash_transactions` minimal footprint; full 11-type CHECK pre-carried so "Phase 6 never alters a CHECK to add its types"; `@deferred(Phase 6)` writer list in the docblock | Migration `000081` docblocks :18-28/:26 read verbatim; **live-DB extraction** (§3.1): `cash_transactions_type_check` = all 11 docs/03 types; `cash_transactions_amount_check` = `amount <> 0` | PRESENT — accurate | `CourierSettlementTest` :709 + the 5.4 refund guard (the two live writers each stay in their lane) |
| 3 | `CashAccount` docblock — the `@deferred(Phase 6)` module-ownership note + "this class moves with its table" | `app/Modules/Courier/Models/CashAccount.php` :33-40 read verbatim | PRESENT — accurate | Structural (compile-time); consumed by 6.1's model move |
| 4 | `CashTransaction` docblock — "@deferred(Phase 6): sale_collection, handover_out, handover_in, expense, bank_deposit, adjustment, opening_balance, supplier_payment, advance_receipt writers" | `app/Modules/Courier/Models/CashTransaction.php` :36 read verbatim (the writer registry this phase implements) | PRESENT — accurate | The same two guard tests; the registry is consumed session-by-session (rule 11's cash analogue) |
| 5 | Branch-account widening — mirrors "may sit BELOW zero until Phase 6's sale_collection / handover writers record the cash"; salesperson accounts/handovers/closings stay Phase 6; `'salesperson'` out of the CHECK | Migration `000093` :17-19/:47-49/:51-53 read verbatim; the CHECK live-DB state matches (no `salesperson`) | PRESENT — accurate | The 5.4/5.6 refund-cash suites (green in §2.2's full suite; the negative-mirror behavior asserted there) |
| 6 | `ReturnService` refund debit — "debits never refused for balance (the minimal-cash mirror may sit below zero until Phase 6's sale_collection writer)" | `app/Modules/Returns/Services/ReturnService.php` :1005-1030 read verbatim (the branch-account lock AFTER document rows, `balance_after` under the lock) | PRESENT — accurate | The ReturnService refund-cash tests (the hand-off boundary) |
| 7 | `OnlineReturnService` Path B — "`bank_deposit` is deliberately NOT used — its physical-wire semantics belong to Phase 6's inter-branch settlement instruments (@deferred(Phase 6))" | `app/Modules/Returns/Services/OnlineReturnService.php` :1277-1279 read verbatim | PRESENT — accurate; **the crux-f decision re-deference (§4.6) resolves this anchor's Phase 6 expectation explicitly** — the docblock pointer updates in 6.1 | The 5.6 two-leg pair tests (ADR-026: `advance_receipt` credit, NOT `bank_deposit`) |
| 8 | `SaleCompleted` docblock — "Phase 6 (Cash): will add a listener that posts a sale_collection row to the salesperson's cash account for cash payments"; "No listeners are registered in Phase 3" | `app/Modules/Sales/Events/SaleCompleted.php` :17-18, :22-23 read verbatim | PRESENT — accurate | The SaleServiceTest dispatch test (event fired exactly once, after commit) |
| 9 | `SaleService` dispatch — "Dispatch the SaleCompleted domain event (Phase 6 Cash will listen)" | `app/Modules/Sales/Services/SaleService.php` :250 read verbatim (`event(new SaleCompleted($invoice->fresh()))` after the transaction's audit block) | PRESENT — accurate | Same dispatch test |
| 10 | `sale_payments` migration — "The Phase 6 Cash module will add a listener on SaleCompleted that posts a cash-transaction row for cash payments to the salesperson's cash account" | `app/Modules/Sales/Database/Migrations/2025_01_01_000055_create_sale_payments_table.php` :15 read verbatim | PRESENT — accurate | The multiple-payment-per-sale tests (the rows the 6.3 listener will iterate) |
| 11 | `PaymentMethod` model — "Phase 6 (Cash) will own any admin management UI and the cash-account ledger that posts against these methods" | `app/Modules/Sales/Models/PaymentMethod.php` :16 read verbatim | PRESENT — accurate | The method-validation tests (POS reads the list) |
| 12 | `payment_methods` migration — `is_cash_method` "so the Phase 6 cash-closing calculation can sum only cash payments… created here because POS needs the method list immediately" | `app/Modules/Sales/Database/Migrations/2025_01_01_000052_create_payment_methods_table.php` :16-22 read verbatim | PRESENT — accurate | `PaymentMethodsSeeder` + the POS method tests (5 methods seeded with `is_cash_method` on cash only) |
| 13 | `suppliers.outstanding_balance` — "read-only in Phase 2; it is mutated only in Phase 6 (Supplier Payments module) when payments are confirmed" | `app/Modules/Purchasing/Database/Migrations/2025_01_01_000023_create_suppliers_table.php` :22-23 read verbatim; **the never-written scan (§3.2) proves the read-only state** | PRESENT — accurate | The SupplierServiceTest deactivation guard (refuses at non-zero — dormant until this phase makes the balance live) |
| 14 | `returns` migration — "@deferred(Phase 6) salesperson-level refund debits (handover/closing machinery) — refunds carry branch_id + processed_by attribution only" | `app/Modules/Returns/Database/Migrations/2025_01_01_000090_create_returns_table.php` :27-28 read verbatim | PRESENT — accurate | The 5.4 refund tests (branch-account attribution) |
| 15 | Provider slots commented: `CashServiceProvider` (:69), `ExpensesServiceProvider` (:70) | `app/Providers/AppServiceProvider.php` :69-70 read verbatim | PRESENT — accurate | Structural; uncommented in 6.1 with the skeletons |
| 16 | `CourierSettlementService` — "every other cash type is Phase 6 territory (@deferred)"; `CourierSettlementReconciled` — "the documented integration point for Phase 6's cash reporting… and the Phase 9 end-of-day review" | `app/Modules/Courier/Services/CourierSettlementService.php` :147 (the hand-off guard note) + `app/Modules/Courier/Events/CourierSettlementReconciled.php` :22-26 read verbatim | PRESENT — accurate | `CourierSettlementTest` :709 (the type-set guard) + `CourierSettlementConcurrencyTest` |
| 17 | `SupplierService::getOutstandingBalance()` "read-only in Phase 2" + the deactivation guard waiting for a live balance | `app/Modules/Purchasing/Services/SupplierService.php` :113-117 (the read) + :93 (the refusal) read verbatim | PRESENT — accurate | The deactivation-guard tests |
| 18 | docs/16 §3 row — "Register Phase 6/7/8 types (`stock_adjustment`, `stock_count_freeze/release`, …) — Phases 6–8" | `docs/16-phase-3-remaining-risks-remediation-plan.md` :118 read verbatim | PRESENT — accurate; **Phase 6's share is NONE by design** (the money-only phase registers no garment movement types — docs/23 §2 rule 11; the row's Phase 6 share resolves as "no-op, documented") | `GarmentWriterGuardTest` (4/28 — the allow-list unchanged) + `InventoryMovementValidationTest` (the unknown-type rejection suite) |

**Drift analysis: ZERO semantic drift.** One comment-level citation drift (anchors 1-2 cite "docs/03 §3.13" for the cash surface; the section is §3.10 in the current docs/03 — a renumbering that happened after Phase 4 wrote those docblocks). Correction assigned to 6.1's commit (docblock text only). No docs/23 §3.8 table correction required; the table stands as verified.

---

## 2. Checklist Item 2 — Baseline Regression Re-Proven

**Verdict: CHECKED — the full suite is green on a fresh PostgreSQL database at exactly the planning baseline; the named suites are green individually; Pint is clean; `route:list` boots.**

### 2.1 Full regression (fresh-migrated `nondon_test`, PostgreSQL 17.6)

```
vendor/bin/pest →  Tests:    1621 passed (7649 assertions)
                   Duration: 339.14s
```
Exit 0. **Exact match with the baseline in `docs/CURRENT-STATUS.md`** (5.9 at `6e80acc`: 1,621 tests / 7,649 assertions). Zero inherited failures — the gate rule (docs/23 §2 rule 1) holds: any failure a Phase 6 session sees from here is its own.

### 2.2 The named suites, individually green (each run fresh, this machine)

| Suite | Path | Result |
|---|---|---|
| `GarmentWriterGuardTest` | `tests/Unit/Architecture/GarmentWriterGuardTest.php` | **4 passed / 28 assertions** |
| `InventoryMovementValidationTest` (the R2 unknown-type rejection suite) | `tests/Feature/Inventory/InventoryMovementValidationTest.php` | **36 passed / 136 assertions** |
| `ProjectionConsistencyTest` | `tests/Feature/Inventory/ProjectionConsistencyTest.php` | **8 passed / 110 assertions** |
| `TransferConcurrencyTest` | `tests/Concurrency/TransferConcurrencyTest.php` | **5 passed / 40 assertions** |
| `OnlineOrderConcurrencyTest` | `tests/Concurrency/OnlineOrderConcurrencyTest.php` | **12 passed / 146 assertions** |
| `CrossModuleContentionTest` | `tests/Concurrency/CrossModuleContentionTest.php` | **1 passed / 16 assertions** |
| `Phase5CrossModuleContentionTest` | `tests/Concurrency/Phase5CrossModuleContentionTest.php` | **1 passed / 16 assertions** |
| `ReturnConcurrencyTest` | `tests/Concurrency/ReturnConcurrencyTest.php` | **5 passed / 41 assertions** |
| `ReturnNumberConcurrencyTest` | `tests/Concurrency/ReturnNumberConcurrencyTest.php` | **5 passed / 15 assertions** |
| `DamageReportConcurrencyTest` | `tests/Concurrency/DamageReportConcurrencyTest.php` | **4 passed / 39 assertions** |
| `OnlineReturnConcurrencyTest` | `tests/Concurrency/OnlineReturnConcurrencyTest.php` | **5 passed / 46 assertions** |
| `CourierSettlementConcurrencyTest` | `tests/Concurrency/CourierSettlementConcurrencyTest.php` | **2 passed / 17 assertions** |
| `OnlineOrderNumberConcurrencyTest` | `tests/Concurrency/OnlineOrderNumberConcurrencyTest.php` | **2 passed / 7 assertions** |

(Growth vs the docs/20 gate's numbers — `InventoryMovementValidationTest` 33→36, `ProjectionConsistencyTest` 6→8 — is Phase 5's own registered work, not drift.)

### 2.3 Style

```
vendor/bin/pint --test →  PASS  378 files
```

### 2.4 Why this matters for Phase 6 specifically

Phase 6 composes money flows onto a ledger that Phases 4-5 deliberately grew MINIMAL: five new writer types across four services plus one listener, all converging on shared account rows under concurrent use. Every guard that makes that composition safe is one of the suites above: the writer guard (no new garment writers — the money-only phase rule), the movement validator (Phase 6 touches none of it, proven live), the projection oracle (unchanged by money), and the six contention suites (the account-row lock discipline under real PostgreSQL races). They are green NOW, on THIS machine, fresh — Phase 6 sessions extend them, they do not inherit hidden breakage.

---

## 3. Checklist Item 3 — The Money-Chain Fact Base Mechanically Extracted and Pinned

**Verdict: CHECKED — every money-chain fact extracted from the LIVE migrated database and the HEAD code, not from docs or memory.**

### 3.1 The live-DB cash schema at HEAD (extracted via `pg_get_constraintdef` on the fresh-migrated `nondon_test`)

```
cash_accounts_type_check      CHECK (((account_type)::text = ANY ((ARRAY['online_channel', 'branch'])::text[])))
cash_accounts_type_branch_unique   UNIQUE (account_type, branch_id)
cash_accounts columns:        id, account_type, branch_id, current_balance, is_active, created_at, updated_at
                              — NO user_id column (the 6.1 widening adds it)

cash_transactions_type_check  CHECK (transaction_type = ANY (ARRAY['sale_collection', 'refund_disbursement', 'handover_out',
                                        'handover_in', 'expense', 'bank_deposit', 'adjustment', 'opening_balance',
                                        'courier_settlement', 'supplier_payment', 'advance_receipt']))
cash_transactions_amount_check CHECK (amount <> 0)
```

**Facts pinned:** the `salesperson` account type does NOT exist (6.1 widens); `user_id` does NOT exist (6.1 adds); every ledger TYPE Phase 6 needs is ALREADY legal (no CHECK alteration ever); the two UNIQUE constraints match docs/23 §3.7 decision 8's widening plan.

### 3.2 The never-written money columns (full `app/` scan at HEAD)

```
suppliers.outstanding_balance: exactly ONE write-site — SupplierService.php:45 ('outstanding_balance' => 0, the creation default).
  ZERO update/increment/decrement sites anywhere in app/. The deactivation guard (Supplier.php:185, != 0 refuses) has guarded a constant 0 since Phase 2.
purchases.total_cost:   ZERO write-sites anywhere in app/ (model casts/fillable only). **ERRATUM (Session 6.6, 2026-12-26):** this fact was WRONG — `PurchasingService::createPurchase()` / `updatePurchase()` write `total_cost` at create/edit as the ORDERED cost (Σ ordered × unit_cost), pinned by `PurchaseFoundationTest` (5,000 / 6,000). The scan matched attribute assignments only, missing the `create([...])` array. Consequence recorded in docs/23 §6.6 execution note 1 + ADR-030: the accrual does NOT touch `total_cost`; the received cost is derived (`Purchase::accruedCost()`).
purchases.total_amount: ZERO write-sites on Purchasing (all matches are READS of sale_invoices/online_orders — different tables).
```

The Phase 6 accrual decision (docs/23 §3.7 decision 10) is therefore building on a genuinely dormant chain — nothing to migrate, everything to write for the first time, with the Phase 2 suite green-unchanged as the regression proof.

### 3.3 The two live ledger writers + their guard tests (the pattern Phase 6 extends)

| Writer | Type set | Lock discipline | Guard test |
|---|---|---|---|
| `CourierSettlementService` (Phase 4) | `courier_settlement` credit ONLY | Account row under `lockForUpdate`, `balance_after` under the lock, ledger row + mirror atomic | `CourierSettlementTest` :709 (query-level type-set guard) + `CourierSettlementConcurrencyTest` |
| `ReturnService` / `OnlineReturnService` (Phase 5) | `refund_disbursement` debits + the Path B `advance_receipt` credit (ADR-025/026) | Account rows locked AFTER document/garment rows, ascending account-id order for the two-leg Path B entry | The 5.4/5.6 refund-cash + hand-off guard tests |

Both stay UNCHANGED in Phase 6 (docs/23 §3.7 decision 3 — consolidation explicitly out of scope); `CashLedgerService` joins them as the third sanctioned writer, never a rewriter of the two.

### 3.4 The seeder's cash token bindings (extracted from `RolePermissionSeeder` at HEAD)

| Token | Seeder line | Role bindings |
|---|---|---|
| `cash.handover.initiate` | :88 | main_branch_admin (via `Permission::all()`), branch_supervisor (:173), salesperson (:198) |
| `cash.handover.receive` | :89 | admin, branch_supervisor (:173), online_supervisor (:275) |
| `cash.closing.submit` | :90 | admin, branch_supervisor (:173), online_supervisor (:275) |
| `cash.discrepancy.resolve` | :91 | admin only (via `Permission::all()`; no role array contains it) |
| `supplier.payment.record` | :111 | admin only (module `purchasing`) |
| `expense.submit` | :114 | admin, branch_supervisor (:181), online_supervisor (:277) |
| `expense.approve` | :115 | admin only |

**Exactly docs/23 §3.5's matrix. ZERO new tokens needed** (§3.6) — verified, not assumed.

### 3.5 The unit-cost flow (the accrual's number source)

`purchase_items.unit_cost` is NOT NULL (migration 000025 :34) → `ReceivingService` :140 passes `(float) $item->unit_cost` into `GarmentIdentityService` → every garment's `purchase_cost` (:76-84 of the identity service). The per-unit money exists end-to-end; the accrual's `Σ(received_qty × unit_cost)` composes two existing facts — no new data entry, no schema change to Phase 2 tables.

---

## 4. The Design Cruxes — DECIDED (no "we'll figure it out during implementation")

Each crux below is decided IN WRITING now, will be recorded as an ADR in its implementing session's commit, and carries its rejected alternative. The full detail lives in docs/23 §3.7 (decisions 1-16); this section is the gate's binding restatement.

### 4.1 Crux A — The sale-collection path: cash → the SALESPERSON account (docs/23 §3.7 decisions 1+4; ADR in 6.3)

The `SaleCompleted` listener posts one `sale_collection` credit per cash-method `sale_payments` row to the completing user's salesperson account. Non-cash methods never post. The branch account is funded BY handovers — which retroactively explains the documented Phase 5 state (branch mirrors below zero until this writer exists). REJECTED: crediting the branch directly (breaks WF-13's salesperson-balance premise and the two-leg handover honesty); crediting inside the sale transaction (violates ADR-021's post-commit event discipline — the listener is failure-safe and idempotent by design). The COD boundary stands: online orders never reach this listener; COD is recognized only at courier settlement.

### 4.2 Crux B — Expected closing cash from the LEDGER (docs/23 §3.7 decision 5; ADR in 6.3)

`expected = opening + Σ handover_in − Σ |refund_disbursement| − Σ |expense|` on the branch account over the app-TZ day window; opening = previous closing's counted cash. The WF-14 narrative formula is mapped (its "collections" term is realized THROUGH `handover_in`; the "handovers" term is the salesperson-side outflow, surfaced as an informational line, never double-counted). Day boundaries computed app-side (the 5.9 `reported_at` lesson applied to money). The online-channel closing runs the same formula on the online_channel account. REJECTED: computing expected from `is_cash_method` sums over sales (would miss handover timing, double-count with the salesperson drawer, and re-derive history). Open point docs/23 Appendix B.1 flags the interpretation honestly — the branch-level reading matches docs/03's `UNIQUE(branch_id, closing_date)` schema.

### 4.3 Crux C — Mismatch money handling + the `adjustment` red line (docs/23 §3.7 decisions 6-7; ADR in 6.2/6.4)

Handover mismatch moves the COUNTED amount; the discrepancy residue stays on the salesperson account as honest ledger reality until WF-15 resolves it. Resolution is documentation-first; the `adjustment` ledger type exists ONLY as an explicit, reasoned, admin action inside a resolution transaction; no automatic deduction path exists anywhere (WF-15 step 5 is a policy red line — tested structurally: no code path writes `adjustment` outside the two resolution methods). Handover initiate is the system's ONE balance-gated debit (custody, not settlement); re-validated under the lock at receive time.

### 4.4 Crux D — The supplier-money loop (docs/23 §3.7 decisions 10-11; ADR in 6.6)

Receiving accrues (`total_cost += Σ received × unit_cost`; `outstanding_balance += same`, under the supplier lock, inside the existing transaction). Payment confirm decrements (outstanding −= amount; ONE `supplier_payment` debit on the MAIN branch account). Reversal is an append-only counter-row + outstanding restore; the original row's status → `reversed`, never deleted. Credit notes = negative-amount payments linked to a `damage_report` (no cash row, direction-exact math) — the Phase 5 hand-off (docs/19 §3.7 decision 9) closed without a speculative `credit_notes` table. Duplicate detection FLAGS (needs-review badge), never blocks. REJECTED: payment-only decrement from a never-accrued zero (negative balances on every payment — falsifies the money picture); a hard duplicate block (legitimate same-day installments exist). Phase 2's receiving suite must stay green UNCHANGED — the non-negotiable regression proof.

### 4.5 Crux E — ONE ledger writer + the model move (docs/23 §3.7 decisions 2-3, 8; ADR in 6.1)

`CashLedgerService` is the only new mutator of `cash_accounts.current_balance`/`cash_transactions` (the money twin of `InventoryMovementService::record()`), with the R2-guard philosophy applied to types, ascending account-id `postPair()` ordering, app-side `performed_at`, and the structural writer-scan test. `CashAccount`/`CashTransaction` move `Courier → Cash/Models` per their own docblock's instruction (zero behavioral change, full suite green as proof). Supplier payments live in Purchasing (the token's own module; the two parked provider slots match exactly two new modules). Salesperson accounts: lazy `firstOrCreate` + unique-violation retry, no bulk seeding.

### 4.6 Crux F — `bank_deposit` re-deferred with recorded semantics; `advance_receipt` has no new writer (docs/23 §3.7 decisions 12-13)

No Phase 6 workflow moves money between branch accounts; ADR-026's two-legged entry already records inter-account custody honestly. `bank_deposit`'s semantics are RECORDED (an admin-recorded physical inter-account transfer — one debit + one credit pair) and the `@deferred` pointer moves from "Phase 6" to the Phase 9/10 planning surface IN 6.1's commit (docblock + roadmap) — the anchor is re-deferred with a paper trail, never silently dropped. `advance_receipt` is already consumed by the Path B leg; no new writer exists or is needed. Neither type gets a Phase 6 writer; the gate records both facts so no session "fixes" them.

---

## 5. Checklist Item 5 — Extension Points and Performance Plan (the docs/20 §5 pattern)

**Verdict: CHECKED — the plan below is binding on the sessions that build each surface.**

### 5.1 Index plan (binding on 6.1's migrations)

| Surface | Index | Session |
|---|---|---|
| Pending-handover queue | `idx_cash_handovers_branch_status (branch_id, status, created_at)` | 6.1 |
| Closing history + same-day backstop | `UNIQUE(branch_id, closing_date)` + `idx_cash_closings_status (status, submitted_at)` | 6.1 |
| Expense lists + approval queue | `idx_expenses_branch_date (branch_id, expense_date)` (docs/03 §3.14 — BINDING) + `idx_expenses_status (status, submitted_at)` | 6.1 |
| Supplier payment history + duplicate lookup | `idx_supplier_payments_supplier_date (supplier_id, payment_date)` + partial `(supplier_id, amount, payment_date) WHERE status='confirmed'` + `idx_supplier_payments_status` | 6.1 |
| Account ledger browser | rides the EXISTING `idx_cash_tx_account (cash_account_id, performed_at)` — no new index | — |

### 5.2 Performance commitments (the docs/06 budgets, tested in 6.9)

Balance/queue lookups < 200ms; closing computation < 500ms on a 1,000-row ledger day; bounded list query counts (no N+1 on the ledger browser — eager-load or chunk); the partial-unique backstops present before the flows that rely on them. The mirror IS the projection for cash — `ProjectionConsistencyTest` gains no cash cases because no browser aggregate mirrors the ledger beyond `current_balance` itself (the writer guards prove mirror/ledger atomicity; 6.9's three-way agreement test proves it end-to-end).

### 5.3 ADR-018 + timezone discipline (binding on every Phase 6 surface)

Operational lists (pending handovers, today's closings, resolution queue, approval queues) pin "today" in app time; transactional searches (ledger browser, expense history, payment history) allow any date. Every application-stamped timestamp is stamped APP-SIDE `now()` — `useCurrent()` is forbidden in Phase 6 migrations and services (§3.7 decision 16; the 5.9 lesson). Verified by the 6.3 UTC-evening test case and the 6.9 suite.

### 5.4 Phase 7+ hooks — restated, untouched

The Phase 7 projection-migration hook (docs/20 §5.4) and the R4 `requested_at` index triggers (docs/16 §3) are untouched by Phase 6 (no garment tables change). docs/16's Phase 6/7/8 movement-type row resolves for Phase 6 as "no-op — money-only phase, zero movement types" (anchor 18). The `@deferred(Phase 9)` anchors this phase ADDS: the scheduled daily cash report email (6.4) and the `bank_deposit` instrument (6.1).

---

## 6. Evidence (fresh runs, this machine, 26 December 2026)

| Command (env: `DB_*` pointing at 127.0.0.1:5433, `APP_KEY` via env) | Result |
|---|---|
| `php artisan migrate:fresh --env=testing --force` | 94 migrations, all DONE, exit 0 |
| `php -d memory_limit=1G vendor/bin/pest` | **1621 passed (7649 assertions), 339.14s** — first run without `APP_KEY` failed 586 (`MissingAppKeyException`; disclosed in §0) |
| `php -d memory_limit=1G vendor/bin/pest <each named suite>` | The 13 suites of §2.2, individually green |
| `php vendor/bin/pint --test` | PASS 378 files |
| `php artisan route:list` | Showing [110] routes |
| `pg_get_constraintdef` extractions | §3.1 verbatim |
| `git status` / `git log origin/main..HEAD` | clean tree; main == origin/main == `779b0cc` before this session's docs commit |

---

## 7. Gate Checklist — Final

- [x] **Item 1** — All 18 anchors verified present and accurate at HEAD `779b0cc` (§1); zero semantic drift; one comment-citation drift assigned to 6.1.
- [x] **Item 2** — Baseline re-proven: 1,621/7,649 exact match, 13 named suites individually green, Pint 378 PASS, route:list boots (§2).
- [x] **Item 3** — Money-chain fact base mechanically extracted: live-DB CHECKs, the never-written scan, the two live writers' guards, the seeder bindings, the unit-cost flow (§3).
- [x] **Item 4** — Six design cruxes DECIDED in writing with rejected alternatives (§4): sale-collection path · expected-cash-from-ledger · mismatch/adjustment red line · the supplier-money loop · one ledger writer + model move · the two re-deferences.
- [x] **Item 5** — Index plan + performance + ADR-018/timezone discipline binding on the implementing sessions (§5).
- [x] **No feature code, no schema change, no route change in this session's diff** (docs-only: docs/23 new, docs/24 new, docs/11 gate annotation, docs/23 tracker row, CURRENT-STATUS next-actions).
- [x] **Committed AND pushed** (`docs(phase-6): session breakdown + pre-implementation safety review — gate PASS, anchors evidenced, cruxes decided`).

**GATE VERDICT: PASS. Session 6.1 (Cash & Expenses module skeletons — data model, ledger writer, policy surface) may begin.**

**Gate decisions carried into implementation:** (1) ADR-027 in 6.3 (sale collection → salesperson account, post-commit + idempotent). (2) ADR-028 in 6.3 (expected cash from the ledger, app-TZ windows). (3) ADR-029 in 6.4 (resolution-first + adjustment-as-admin-action). (4) ADR-030 in 6.6 (the supplier-money loop: accrual + decrement + reversal + credit note). (5) ADR in 6.1 (the one ledger writer + model move + lazy provisioning). (6) The two re-deferences documented in 6.1's commit (docblock + roadmap pointers).

---

## 8. Traceability

| Gate item | Source claim | Verified by |
|---|---|---|
| §1 anchors 1-18 | docs/23 §3.8 | File-by-file reads at HEAD + live-DB constraint extraction (§3.1) |
| §2 baseline | docs/CURRENT-STATUS 5.9 line + docs/23 header | The fresh runs of §6 |
| §3 fact base | docs/23 §3.3/§3.4/§3.6 | The mechanical scans of §3 |
| §4 cruxes | docs/23 §3.7 decisions 1-16 | Decisions restated binding; ADR assignments named |
| §5 plan | docs/23 §6.0 item 5 | The index/performance tables above |
| Session plan | docs/23 (this commit) | The breakdown doc's 10 sessions with acceptance criteria |
