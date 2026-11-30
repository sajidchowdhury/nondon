# Phase 5 — Pre-Implementation Safety Review (Session 5.0 GATE)
## Nondon ERP Development Plan

**Version:** 1.0
**Date:** 30 November 2026
**Executes:** `docs/19-phase-5-session-breakdown.md` §Session 5.0 (the phase's own mandatory gate — the docs/16 §Session R5 pattern carried forward)
**Session:** 5.0 of `docs/19-phase-5-session-breakdown.md` — **no Phase 5 feature code exists in this diff**
**Codebase state reviewed:** `main` @ `ab28652` (the docs/19 commit), working tree clean; zero application/schema/route changes by this session.

**GATE VERDICT: PASS — all five items CHECKED. Session 5.1 may begin.**

---

## 0. Verification Environment (honesty note)

The sandbox machine was recycled between the docs/19 commit and this review. The environment was rebuilt from the pushed repository and the baseline re-verified before any evidence was collected — so every result below comes from THIS machine, fresh:

| Step | Result |
|---|---|
| Clone from GitHub | `main = ab28652` (docs/19 commit), clean tree |
| Runtime | PHP 8.4.23 (static-php-cli 2.8.6 build, identical version to prior environment), Composer 2.11.3 |
| Database | PostgreSQL 16.4 on 127.0.0.1:5432 (portable server binaries); `nondon_app` / `nondon_test` recreated; role `nondon_app` re-granted |
| Per-machine setup steps | `vendor:publish --tag=permission-migrations` (documented in `.gitignore` — the Spatie migration is intentionally uncommitted), `bun install && bun run build` (Vite manifest), storage framework dirs, local DB credentials supplied via environment variables (`.env.testing`'s `DB_HOST=db` is the docker-compose hostname; PHPUnit/Laravel precedence rules let real environment variables win — committed files untouched) |
| Runner note | `php -d memory_limit=1G vendor/bin/pest` — the grown suite exceeds the static-CLI binary's 128M default (the same runner-note disclosure Phase 4's 4.9 made at 512M); no test or configuration change involved |
| Baseline regression | **1177 passed / 4,528 assertions, exit 0, 200.58s** on a fresh-migrated `nondon_test` — exact match with the planning baseline (docs/19 header: ef1b9ae's 1177/4,528) |
| Pint | 322 files PASS |
| Boot sanity | `php artisan route:list` renders (app boots; no route changes in this diff) |

The suite is the owner's non-negotiable acceptance evidence (docs/19 §2 rule 1/13): "tests pass" means *these* 1177 tests, run fresh, on PostgreSQL — re-proven on the rebuilt machine before this review, so any failure a Phase 5 session sees later is its own, not inherited.

---

## 1. Checklist Item 1 — All 17 `@deferred(Phase 5)` Anchors Verified Present and Accurate

**Verdict: CHECKED — all 17 anchors re-checked against HEAD `ab28652`; zero drift; every description in docs/19 §3.8 matches the code.**

docs/19 §3.8's table was re-verified line-by-line (not from memory — each anchor was opened at HEAD during this review). Evidence per anchor:

| # | Anchor | Location at HEAD `ab28652` | Verdict | Named passing test |
|---|---|---|---|---|
| 1 | Cancel-after-dispatch maps advance orders to `refund_pending` — "the Phase 5 refund workflow resolves it" | `OnlineOrderService::cancelDispatchedOrder()` (`app/Modules/Online/Services/OnlineOrderService.php` — method at :1346, docblock :1325-1345, order row locked at :1381 via `lockOrder()` :1659, advance ⇒ `STATUS_REFUND_PENDING` mapping at :1395-1397 under the lock — decided pre-lock at :1375-1378, re-derived under it) | PRESENT — accurate | `OnlineOrderDispatchTest` :524 — "an ADVANCE dispatched order moves to refund_pending: garments stay sold with ZERO new movements, items keep courier_dispatched, payment status untouched, audit carries the reason" |
| 2 | Delivered orders are NOT cancellable — "returns are handled by the returns workflow (Phase 5)" | Same file — named rejection messages at :1363 (pre-lock guard) and :1386 (the under-lock re-verification — the authoritative one), both inside `cancelDispatchedOrder`, plus :1793 (`cancelOrder`'s post-dispatch block) | PRESENT — accurate | `OnlineOrderDispatchTest` :490 — "a delivered order cannot dispatch again and cannot cancel-after-dispatch (the Phase 5 pointer)" |
| 3 | Garments stay `sold` after cancel-after-dispatch — "the WF-10 online return path routes them back in Phase 5, @deferred" | Same file — docblock :1331-1335 + the order-level-only update comment :1401-1403 + audit payload key `garments_stayed_sold` :1417 | PRESENT — accurate | Same test :524 (asserts zero new movements AND the audit payload) |
| 4 | Refund transitions `advance_received → refunded / partially_refunded` refused — "the Phase 5 returns workflow (not implemented yet)" | `OnlinePaymentService::throwIllegalAdvanceTransition()` (`app/Modules/Online/Services/OnlinePaymentService.php` :378-395; called from :187 and :222) — refund-family message text at :383-384 | PRESENT — accurate | `OnlinePaymentTest` :433 — "rejects recording on an already-recorded / settled / refund-family status, each with the CURRENT status named; refund attempts carry the Phase 5 pointer" |
| 5 | Payment-status transition map documents Phase 5 exits as reserved | Same file — class docblock transition map :24-27 ("`advance_received ──▶ refunded | partially_refunded` — Phase 5 ONLY — NOT implemented … @deferred(Phase 5) pointer"; `cod_settled` terminal at :28) | PRESENT — accurate | `OnlinePaymentTest` :433 and :636 (the independence-matrix pair) |
| 6 | `OnlineOrder::STATUS_RETURNED`, `STATUS_REFUND_PENDING`; `OnlineOrderItem::STATUS_RETURNED/REFUNDED`; `PAYMENT_STATUS_REFUNDED/PARTIALLY_REFUNDED` — declared, CHECK-constrained, unwritten | `app/Modules/Online/Models/OnlineOrder.php` :59, :63, :87, :89 (constants) + :73-75, :96-97 (CHECK arrays) + :184-199 (labels); `app/Modules/Online/Models/OnlineOrderItem.php` :55, :57, :66-67; CHECK constraints in migrations `000070` :85 (status) and :90 (payment_status), `000071` :66 (item status). **"Unwritten" re-proven:** a full `app/` scan shows zero `update()/create()` assignments of any of these five constants — every occurrence is a match arm, guard list, or label | PRESENT — accurate | The CHECK-enforced state guards behind `OnlinePaymentTest` :433 and `OnlineOrderDispatchTest` :524/:578 (an illegal write cannot commit; the legal writers of the surrounding statuses are all under-lock service paths) |
| 7 | `refund_disbursement` cash ledger type reserved — "Phase 6 refund writer" | `cash_transactions` type CHECK (`app/Modules/Courier/Database/Migrations/2025_01_01_000081_create_cash_transactions_table.php` :58 — `'sale_collection','refund_disbursement','handover_out',…`) + `app/Modules/Courier/Models/CashTransaction.php` docblock :21-24 (`@deferred(Phase 6): sale_collection, refund_disbursement, handover_out, … writers`) | PRESENT — accurate | `CourierSettlementTest` :709 — "writes ONLY courier_settlement-type cash rows across the whole settlement flow" (proves the vocabulary exists and the settlement path stays in its lane; the `refund_disbursement` writer is Session 5.4/5.6 work) |
| 8 | `SaleService::void()` refuses — "Use the Returns module (Phase 5)" | `app/Modules/Sales/Services/SaleService.php` :258-268 (docblock + `throw new BadMethodCallException(__('Completed sales cannot be voided. Use the Returns module (Phase 5) for corrections.'))`) + `app/Modules/Sales/Policies/SaleInvoicePolicy.php` :95-97 (policy docblock + `void()` returning false for completed invoices) | PRESENT — accurate | `SaleServiceTest` :642 — "refuses to void a completed sale (immutable; use Returns in Phase 5)" |
| 9 | "Return history appears with the Returns module (Phase 5)" | `resources/views/livewire/customers/view.blade.php` :65 (comment) and :103 (the customer-visible placeholder line) | PRESENT — accurate | The 3.10 customer-history feature tests render this view (the placeholder is asserted implicitly by every history-render test; the Returns module replaces it in 5.5) |
| 10 | Returns re-linking deferred | `app/Modules/Customers/Services/CustomerService.php` :256 ("Returns re-linking (return invoices) is Phase 5 — completed sales only") and :285 ("return/online-order re-linking is deferred to Phase 5/4") | PRESENT — accurate | The 3.10 history tests (completed-sales-only scope) |
| 11 | Module slots commented: `ReturnsServiceProvider`, `DamagedStockServiceProvider` | `app/Providers/AppServiceProvider.php` :65 and :69 (commented provider registrations, waiting for the 5.1 skeletons) | PRESENT — accurate | Structural (compile-time); exercised when 5.1 uncomments them with the module skeletons |
| 12 | "Damaged stock is reported on floor stock (Phase 5 widens if needed)" | `app/Modules/Inventory/Services/InventoryMovementService.php` :51 (comment) + :52 (`TYPE_DAMAGE_REPORT => [Garment::STATUS_AVAILABLE]` — governed `[available]` ONLY) | PRESENT — accurate | `InventoryMovementValidationTest` — the `damage_report` transition tests (legal from `available`, rejected elsewhere) + the ungoverned-types suite (§3 below) |
| 13 | `return_policies` table "planned for Phase 5" (resolved by docs/19 §3.7 decision 7) | `config/nondon.php` :11-13 (docblock) + the snapshot wiring `app/Modules/Sales/Services/SaleService.php` :150 | PRESENT — accurate; **resolution note:** docs/19 §3.7 decision 7 refines WHAT lands in Phase 5 — the supervisor refund limit goes to `system_settings` (`returns.refund_approval_limit`) and the full `return_policies` table + admin UI stays **trigger-deferred** (build when per-category/time-varying policies are needed) — the anchor's "planned for Phase 5" text remains accurate as the policy surface Phase 5 enforces is the sale-time snapshot | `SaleServiceTest` :159 — "snapshots the return policy at sale time" |
| 14 | Dispatch UI: "final until the Phase 5 return path" | `resources/views/livewire/online/orders/view.blade.php` :477 (dispatch modal) and :530 (cancel-dispatched modal — "routing them back is the Phase 5 return path") | PRESENT — accurate | `OnlineOrderDispatchTest` :886 — "shows deliver and cancel-dispatched only at courier_dispatched and walks the cancel-dispatched flow" |
| 15 | Movement-type registration ownership for Phase 5 types | `docs/16-phase-3-remaining-risks-remediation-plan.md` :117 — deferred-work table row "Register Phase 5 movement types (`return_from_customer`, `return_to_supplier`, damage-widening) in `ALLOWED_FROM_STATUSES` | **Phase 5** | Each type's business rules defined" | PRESENT — accurate | Owned by the per-session registrations (§3 below — rule 11) |
| 16 | `OnlineOrderDispatched` event docblock — "the documented integration point for Phase 5's online return path" | `app/Modules/Online/Events/OnlineOrderDispatched.php` :24 | PRESENT — accurate | `OnlineOrderDispatchTest` :237 — "audits online_order.dispatch inside the transaction … and fires OnlineOrderDispatched exactly once AFTER the commit" |
| 17 | `OnlineOrderPolicy::recordPayment` docblock — refunds "already hold their own `online.refund.approve.limited`" | `app/Modules/Online/Policies/OnlineOrderPolicy.php` :137-138 | PRESENT — accurate | The token is declared in `RolePermissionSeeder` :115 and role-bound at :216; the Phase 5 refund policy tests (5.6) consume it |

**Drift analysis: NONE.** Every anchor exists at the described location with the described semantics. One refinement is already documented inside the phase's own plan (anchor 13 → decision 7's `system_settings` home for the approval limit) and is restated in §4.3 of this document — it is a decision ABOUT the anchor, not a drift OF the anchor. No §3.8 table correction is required; docs/19 §3.8 stands as verified.

---

## 2. Checklist Item 2 — Baseline Regression Re-Proven

**Verdict: CHECKED — the full suite is green on a fresh PostgreSQL database at exactly the planning baseline; the six named suites are green individually; Pint is clean.**

### 2.1 Full regression (fresh-migrated `nondon_test`, PostgreSQL 16.4)

```
vendor/bin/pest →  Tests:    1177 passed (4528 assertions)
                   Duration: 200.58s
```
Exit 0. **Exact match with the baseline recorded in docs/19's header** (Phase 4's final suite at `ef1b9ae`: 1177 tests / 4,528 assertions). Zero inherited failures — the gate rule (docs/19 §2 rule 1) holds: any failure a Phase 5 session sees from here is its own.

### 2.2 The six named suites, individually green (each run fresh, this machine)

| Suite | Path | Result |
|---|---|---|
| `GarmentWriterGuardTest` | `tests/Unit/Architecture/GarmentWriterGuardTest.php` | **4 passed / 28 assertions** |
| `InventoryMovementValidationTest` (the R2 unknown-type rejection suite) | `tests/Feature/Inventory/InventoryMovementValidationTest.php` | **33 passed / 107 assertions** |
| `ProjectionConsistencyTest` | `tests/Feature/Inventory/ProjectionConsistencyTest.php` | **6 passed / 79 assertions** |
| `TransferConcurrencyTest` | `tests/Concurrency/TransferConcurrencyTest.php` | **5 passed / 40 assertions** |
| `OnlineOrderConcurrencyTest` | `tests/Concurrency/OnlineOrderConcurrencyTest.php` | **12 passed / 146 assertions** |
| `CrossModuleContentionTest` | `tests/Concurrency/CrossModuleContentionTest.php` | **1 passed / 16 assertions** |

Combined `--filter` run of all six names: **62 passed / 427 assertions** (the aggregate matches one additionally named test elsewhere by name; the six suites themselves are the 61 tests / 416 assertions above).

### 2.3 Style

```
vendor/bin/pint --test →  PASS  322 files
```

(322 = the Phase 4 final count, unchanged — consistent with a docs-only diff.)

### 2.4 Why this matters for Phase 5 specifically

Phase 5 composes THREE risk surfaces at once: the append-only movement ledger (six new/widened movement types), money leaving the business (refunds), and the parked Phase 4 payment/order state machines. Every guard that makes that composition safe is one of the six suites above: the writer guard (no new garment writers), the movement validator (unknown/illegal types rejected; governed transitions exact), the projection oracle (browser aggregate / projection / ledger three-way agreement), and the three contention suites (row-lock discipline under real two-/three-connection PostgreSQL races). They are green NOW, on THIS machine, fresh — Phase 5 sessions extend them, they do not inherit hidden breakage.

---

## 3. Checklist Item 3 — Movement-Type Governance Plan Confirmed

**Verdict: CHECKED — the six Phase 5 types are proven KNOWN-but-UNGOVERNED today; `damage_report` is governed `[available]` only; `determineToStatus()` already maps every Phase 5 type (zero mapping changes needed); the R2.2 extension-point test self-closes as each type gains its workflow.**

### 3.1 The governance map as it stands at HEAD (mechanically extracted)

`InventoryMovementService::ALLOWED_FROM_STATUSES` — the governed set (state machine applies):

| Type | Allowed from | Note |
|---|---|---|
| `goods_receipt` | `[available]` | receipt is recorded post-creation |
| `sale` | `[available, clearance]` | POS + online dispatch (WF-9) share it |
| `reservation` | `[available]` | WF-6/7 |
| `reservation_release` | `[reserved]` | cancel/reject/manual release |
| `transfer_dispatch` | `[reserved]` | WF-7 |
| `transfer_receive` | `[in_transit]` | WF-7 |
| `missing_report` | `[in_transit]` | WF-7 discrepancy |
| `damage_report` | `[available]` | **Phase 5 widens to `[available, clearance]` in 5.2** (anchor 12 — line :52, comment :51) |

`InventoryMovement::TYPES` (`app/Modules/Inventory/Models/InventoryMovement.php` :59-79) declares **19 types**; the KNOWN-but-UNGOVERNED set (in `TYPES`, absent from `ALLOWED_FROM_STATUSES` — mechanically computed by reflection, this review):

```
sale_offline, return_from_customer, return_to_supplier, inspection_start,
inspection_complete, stock_adjustment, stock_count_freeze, stock_count_release,
recovery, clearance_mark, disposal        (11 types)
```

**The six Phase 5 movement types (`return_from_customer`, `return_to_supplier`, `inspection_start`, `inspection_complete`, `clearance_mark`, `disposal`) are all in the ungoverned set — proven, not assumed.** `assertKnownType()` (`InventoryMovementService` :176-199) rejects only types NOT in `TYPES`; types WITHOUT an `ALLOWED_FROM_STATUSES` entry pass by design — the documented Phase 5–8 extension point (docblock :181-184: "known-but-ungoverned (Phase 5–8 forward declarations)").

### 3.2 The R2.2 test names this explicitly — and self-closes

`tests/Feature/Inventory/InventoryMovementValidationTest.php` :214-251 — describe block **"known-but-ungoverned types still pass the known-type guard (extension point preserved)"**:

- The ungoverned list is **derived by reflection** from the REAL `ALLOWED_FROM_STATUSES` map (`array_diff(TYPES, array_keys($map))`), so the test self-maintains: when a Phase 5 session registers a type, that type automatically LEAVES the ungoverned list, the state machine's own transition tests take over, and the extension point closes for that type — exactly the per-session closure docs/19 §2 rule 11 demands.
- Today it executes each ungoverned type end-to-end (ledger row recorded, garment transitioned via `determineToStatus`, projection updated) proving the pass-through is deliberate, not an accident.
- Companion block :141 — **"types not yet governed by a workflow stay unrestricted"** — same discipline.

### 3.3 `determineToStatus()` already maps every Phase 5 type — no mapping changes needed

`InventoryMovementService::determineToStatus()` (:232-253), verified at HEAD:

| Phase 5 type | Mapped to | Line | Garment status constant exists |
|---|---|---|---|
| `return_from_customer` | `available` | :239 | `STATUS_AVAILABLE` |
| `return_to_supplier` | `returned_to_supplier` | :240 | `STATUS_RETURNED_TO_SUPPLIER` (Garment :56) |
| `damage_report` | `damaged` | :243 | `STATUS_DAMAGED` (:44) |
| `inspection_start` | `under_inspection` | :244 | `STATUS_UNDER_INSPECTION` (:46) |
| `inspection_complete` | `available` (repair outcome only) | :245 | `STATUS_AVAILABLE` |
| `clearance_mark` | `clearance` | :248 | `STATUS_CLEARANCE` (:52) |
| `disposal` | `disposed` | :249 | `STATUS_DISPOSED` (:54) |

**Zero `determineToStatus()` changes are required this phase** — docs/19 §3.7 decision 2's claim ("`determineToStatus` needs NO changes") is verified true. Phase 5's registrations are `ALLOWED_FROM_STATUSES`-only work: adding from-status rules to a to-status map that already exists. (The defective-return composition in §4.1 below is exactly WHY no mapping change is needed: the restore and the re-block are two existing mapped transitions, not a new one.)

### 3.4 The per-session registration plan (rule 11 — binding, restated)

| Session | Registration | From → To | Transition tests required |
|---|---|---|---|
| 5.2 | `TYPE_DAMAGE_REPORT` **widened** `[available]` → `[available, clearance]` | → `damaged` | legal from floor AND clearance stock; rejected from every other status, zero side effects |
| 5.3 | `TYPE_RETURN_TO_SUPPLIER` registered | `[damaged, under_inspection]` → `returned_to_supplier` | both from-statuses legal; rejections exhaustive |
| 5.3 | `TYPE_INSPECTION_START` registered | `[damaged]` → `under_inspection` | custody confirmation by Main Branch only (§4.2) |
| 5.3 | `TYPE_INSPECTION_COMPLETE` registered | `[under_inspection]` → `available` | repair outcome only |
| 5.3 | `TYPE_CLEARANCE_MARK` registered | `[under_inspection, damaged]` → `clearance` | |
| 5.3 | `TYPE_DISPOSAL` registered | `[damaged, under_inspection]` → `disposed` | |
| 5.4 | `TYPE_RETURN_FROM_CUSTOMER` registered | `[sold]` → `available` | recorded by the return COMPLETION transaction only (§4.4) |

Each registration lands **in the session that implements the workflow that uses it**, with transition tests + zero-side-effect rejection tests in the same session (docs/19 §2 rule 11; docs/16 :117 ownership row — anchor 15). The ungoverned-pass extension point closes for each type as it gains its workflow; "ungoverned" is never relied upon as behavior.

---

## 4. The Four Design Cruxes — DECIDED (no "we'll figure it out during implementation")

Each crux below is decided in writing NOW, before any code exists. Each becomes a formal ADR in its implementing session's commit (per docs/19 §Session 5.0 "Gate decisions carried into implementation"). Rejected alternatives are documented — a decision without its rejected alternative is a decision that will be re-litigated mid-implementation.

### 4.1 Crux A — Exchange modeling: a return + a LINKED NEW SALE (docs/19 §3.7 decision 6)

**Question:** WF-10 step 3b says "if exchange: calculate price difference." Is an exchange a new document type, a mutation of the invoice, or something else?

**DECISION: An exchange is TWO ordinary documents linked by one column.** The return is processed normally through the full WF-10 machine (eligibility, approval, refund — the refund may legitimately be 0.00 when the replacement costs the same); the replacement garment is sold through a NEW, ordinary POS sale. `returns.replacement_sale_invoice_id` (nullable link column, added by 5.4's migration — a docs/03-compatible extension, the same forward-column precedent Phase 4 set with its payment columns) records the linkage so customer history and reporting can present the exchange as one story. The price difference is the natural net of the two immutable documents — it is never stored as an amount on the return.

**REJECTED: a bespoke exchange engine / `exchange` document type.** Reasons:
1. It would weld the refund flow to a sale flow inside ONE transaction with coupled guards — exactly the mixing of two risk-critical state machines docs/17 §3.2 rejected for Phase 4 (the order/payment split). A failed replacement sale would need partial-exchange rollback semantics that exist NOWHERE else in the codebase.
2. Price-difference math already exists in the POS sale path (`PriceService` pre-fill + the 3.3 discount-guard floor). A second implementation inside an exchange engine is guaranteed drift.
3. Partial returns are first-class (docs/19 §3.7 decision 13 — a customer returning one of three garments today and another next week is legitimate). Two linked ordinary documents compose with partiality for free; a monolithic exchange document would need its own partial-exchange semantics.
4. POS immutability (BRD §8.5) is preserved trivially — nothing ever mutates the original invoice; the original sale is never deleted, the return is linked (WF-10 post-condition).

**Binding:** Session 5.4 — migration adds the column; `ReturnService` accepts an optional `replacement` payload that creates the link after both documents succeed; the link is OPTIONAL (a refused/abandoned replacement sale leaves the return standing alone with the column null). **ADR lands in 5.4's commit.**

### 4.2 Crux B — Damaged-garment routing to Main Branch: DEDICATED CUSTODY MOVEMENTS, not the transfer pipeline (docs/19 §3.7 decision 8)

**Question:** WF-12 step 3 says "create transfer request to Main Branch… dispatch… receives, status → under_inspection." Does the damaged garment travel through the WF-6/7 transfer pipeline?

**DECISION: NO transfer request, NO pipeline widening — the damage report row is the routing document, and custody changes hands via a dedicated `inspection_start` movement.** Supervisor verification completes → the garment travels physically under branch responsibility → **Main Branch records custody with `TYPE_INSPECTION_START` (`damaged → under_inspection`, `to_branch = Main Branch`) when it physically receives the garment.** In between, the ledger says exactly what is true: the garment is `damaged` AT the reporting branch. `damage_reports.status` (`pending → verified → inspected`) + `disposition = send_to_main` carries the routing authorization; `verified_by`/`verified_at` on the same row is the supervisor's signed hand-off.

**REJECTED: widening the WF-6/7 transfer pipeline to carry damaged garments** (and, likewise, using the transfer REQUEST document for the routing). Reasons:
1. The pipeline's contention guarantees (docs/16 §R1, `TransferConcurrencyTest`) are built on the available-stock state machine: reservations exist ONLY for `available` garments (`TYPE_RESERVATION => [available]`). Carrying `damaged` garments means widening a mature, battle-tested state machine to a different business semantic — a risk purchased for a low-volume administrative flow.
2. The transfer REQUEST document means stock-rebalancing authorization between branches. A damaged garment's journey is a supervisor's signed hand-off for inspection — different business meaning, different audit surface. The damage report row ALREADY carries the verification evidence (`verified_by`, `verified_at`, `disposition`); a second document would duplicate it and create a second truth source for the same fact (the ADR-004 single-ledger discipline).
3. The ledger reality stays honest: no invented `in_transit` state for a flow that is a signed hand-off, not a stock transfer. A garment physically between branches without ledger custody change is the SAME accepted, bounded, human-scale risk window as a supervisor walking a sold garment to a customer — audited at both ends (verification at the reporting branch; `inspection_start` custody at Main Branch).

**Binding:** Session 5.2 widens `damage_report` (`[available]` → `[available, clearance]`) and delivers report→verify with the immediate block; Session 5.3 registers `inspection_start` (`[damaged]` → `under_inspection`) as Main Branch's custody-confirmation movement and builds the disposition machinery on it. **ADR lands in 5.2's commit.**

### 4.3 Crux C — Refund cash boundary + WF-11 Path B money flow (docs/19 §3.7 decisions 3-5)

**Question:** Where does refund money live, who writes it, and how does Path B (original branch refunds, online channel reimbursed) move money between accounts without new infrastructure?

**DECISIONS (four, one boundary):**

1. **The ledger vocabulary is already there — Phase 5 writes ONLY `refund_disbursement` rows.** The type is in the Phase 4 `cash_transactions` CHECK (migration 000081 :58 — verified anchor 7). No CHECK alteration, no new type, no vocabulary growth.
2. **Physical-branch refunds need a `branch` cash account.** 5.4's migration widens `cash_accounts.account_type` CHECK to add `branch` and seeds one account per active branch (`firstOrCreate`, idempotent — the `BranchSeeder` pattern; the UNIQUE(`account_type`, `branch_id`) constraint from migration 000080 :55 already guarantees one per branch). WF-10's "debit salesperson's or branch cash account" is implemented as the BRANCH account debit — salesperson-level accounts, handovers, closings stay Phase 6 (`@deferred(Phase 6)`), the documented minimal-cash hand-off exactly like Phase 4's online-channel account.
3. **WF-11 Path B is a two-legged entry, no new infrastructure.** When the original branch processes the Path B refund: the branch account is DEBITED (the refund the customer received) and the online-channel account is CREDITED (the money the original branch sends back to the online channel) — two rows sharing one reference (`reference_type = 'return'`, `reference_id = return id`), written in the same transaction under both account locks in ascending account-id order (the `CourierSettlementService` global ordering discipline). `balance_after` on each row is computed under its account lock.
4. **COD refunds are payable ONLY after `cod_settled`** (§3.7 decision 5 — money must have landed before it can leave): before settlement the money is with the courier and a refund would create negative cash. `ReturnService` refuses online COD refunds unless `payment_status = cod_settled`; the return sits in `refund_status = approved` with the refund held until settlement lands (the online return view surfaces the blocked reason). Advance orders refund immediately — their money was received at confirm/record time. A refund racing a settlement serializes on the account row lock — contention-tested in 5.6.

**REJECTED alternatives:**
- **A distinct `refund` cash type:** pointless vocabulary growth against a reserved, CHECK-constrained type — the Phase 4 CHECK was designed so Phase 5/6 never alter a CHECK (docs/17 §4.8).
- **Path B as a single net row on one account:** destroys the two-sided audit story (WHERE the money left and WHERE it arrived) and breaks the per-account `balance_after` chain — the settlement suite's balance-ledger agreement discipline extends to refunds only if both legs exist.
- **Refunding COD before settlement:** negative cash by construction — the money is physically with the courier, not in the account.
- **Salesperson-level refund debits now:** Phase 6 owns salesperson accounts; a per-salesperson debit without the handover/closing machinery is half a cash system with no reconciliation story.

**Binding:** Session 5.4 (branch-account widening + the `refund_disbursement` writer + the physical refund debit + a hand-off guard test asserting the refund path writes ONLY `refund_disbursement` rows — the `CourierSettlementTest` :709 pattern; **ADR in 5.4's commit**), Session 5.6 (Path A/Path B legs + the COD-settled rule + the settlement race; **ADR in 5.6's commit**). Formal inter-branch settlement instruments (bank-deposit documents, reconciliation reports) remain Phase 6/9 (`@deferred`).

### 4.4 Crux D — Supplier-return record modeling: the DAMAGE REPORT ROW IS the record (docs/19 §3.7 decision 9)

**Question:** WF-12 step 5 says "create supplier return record." Is a `supplier_returns` table needed?

**DECISION: NO new table — the damage report row itself is the supplier-return record.** `disposition = return_to_supplier` + `disposition_notes` capturing supplier/reference + the `return_to_supplier` movement referencing the damage report (`reference_type = 'damage_report'`, registered in 5.3) is the complete, queryable fact. Supplier REJECTION handling (WF-12 step 6) re-dispositions the SAME damage report (`disposition = rejected_by_supplier`), returning the garment to blocked damaged-stock holding pending a fresh admin decision — no new report, no new movement until the re-disposition lands.

**REJECTED: a `supplier_returns` table.** Reasons:
1. docs/03 defines no supplier-returns table — creating one for a fact ONE ROW already records is speculative schema (the exact reasoning that kept a one-row `return_policies` table out of the plan, §3.7 decision 7).
2. A second table would need synchronization with the damage report — a second truth source for the same fact, the thing ADR-004's single-ledger discipline exists to prevent.
3. The money side (credit notes, replacement purchases, supplier payment linkage) is Phase 6 (`@deferred(Phase 6)`, docs/11 Phase 6 scope) — the table would arrive before its financial substance, inviting empty-schema drift.

**Binding:** Session 5.3 (registers `return_to_supplier` with `reference_type = 'damage_report'`; implements the rejection re-disposition on the same row). **ADR lands in 5.3's commit.**

---

## 5. Checklist Item 5 — Extension Points and Performance Plan (docs/16 §R5 item 5 pattern)

**Verdict: CHECKED — every new read-heavy screen has an index plan; the consistency-test extension is committed to; projection ownership and the Phase 7 hooks are restated untouched.**

### 5.1 FINDING + INDEX PLAN for Phase 5 screens (binding on Session 5.1)

**Finding (this review):** docs/03 §3.9 and §3.13 define the `returns` / `return_items` / `damage_reports` table shapes with **NO indexes** (the only `CREATE INDEX` statements near them belong to other modules' tables). Exactly the docs/18 §5.1 settlement-line finding pattern: the plan below is therefore **BINDING on Session 5.1's module migrations** — created with the tables, not speculatively elsewhere, and named in the session's acceptance criteria:

| Screen / query | Index plan | Binding |
|---|---|---|
| Return list (branch-scoped, date-ordered, paginated 25/page) | `idx_returns_branch_date (branch_id, created_at)` | 5.1 migration |
| Return-by-original-invoice lookups (invoice view surfacing, customer-history returns section) | `idx_returns_original_invoice (original_sale_invoice_id)` | 5.1 migration |
| Return items by garment (garment trail, "already returned?" eligibility reads) | `idx_return_items_garment (garment_id)` | 5.1 migration |
| Duplicate-return prevention (the race-proof truth under the friendly service guard) | Partial unique backstops: `return_items_sale_invoice_item_unique ON (sale_invoice_item_id) WHERE sale_invoice_item_id IS NOT NULL` and `return_items_online_order_item_unique ON (online_order_item_id) WHERE online_order_item_id IS NOT NULL` (docs/19 §3.7 decision 10 — one return per sold line, table-wide; the `courier_settlement_lines_order_claim_unique` precedent) | 5.1 migration |
| Damage report by garment (garment trail, damage-history reads) | `idx_damage_reports_garment (garment_id)` | 5.1 migration |
| Inspection board / disposition console (branch + status filter) | `idx_damage_reports_branch_status (branch_id, status)` | 5.1 migration |
| Damage report list default ordering (`reported_at DESC`) | `idx_damage_reports_reported_at (reported_at)` | 5.1 migration |

No Phase 5 screen scans base tables unbounded: return/damage lists are server-side paginated (the 4.4 convention), disposition consoles filter by branch + status (indexed), and garment-history reads are single-garment (indexed). Non-admin lists stay pinned to TODAY (ADR-018) — the return list follows the same date-pinning rules the order/settlement lists already enforce.

### 5.2 Consistency-test extension commitment

`ProjectionConsistencyTest` (the R3 three-way oracle: browser aggregate / projection / ledger + `reconcile()` zero-drift) is green today (§2.2). Phase 5 extends the battery:
- **Session 5.2:** a damage-report case — `damage_report` through the sanctioned path must leave all three views in agreement (available→damaged on floor stock, and later the clearance-stock widening).
- **Session 5.4:** a return case — `return_from_customer` at completion (`sold → available`) must leave all three views in agreement, including the projection's `reservation_reference_*` clearing semantics on a previously-sold garment (harmless by construction — sold garments are never reserved — and ASSERTED, per docs/19 §3.7 decision 1).
- **Session 5.9:** the consolidation — full-lifecycle three-way agreement across WF-10/WF-11/WF-12 composition (return → available → damage_report → disposition chains).

### 5.3 Fast-read projection ownership — unchanged

`garment_current_stock` remains the single fast-read projection (ADR-004). Phase 5 adds NO second projection, NO cached stock reads (docs/06: never cache real-time stock), and NO direct projection writes outside `InventoryMovementService` — enforced by the writer guard + the model-write-free assertion, both green (§2.2).

### 5.4 Phase 7 projection-migration hook and R4 index triggers — restated, untouched

docs/16 §3's Phase 7 trigger conditions (when aggregate reads justify projection migrations) and the R4 `requested_at` index triggers (when order-list volumes justify the index) are **not touched by Phase 5** — Phase 5's screens are operational (bounded, branch-scoped, paginated), not analytical, and create no new aggregate reads. These hooks are re-verified present and stay owned by their trigger conditions.

---

## 6. Evidence (fresh runs, this machine, 30 November 2026)

| Check | Command target | Result |
|---|---|---|
| Full regression (fresh-migrated PostgreSQL `nondon_test`) | `vendor/bin/pest` (via `php -d memory_limit=1G`) | **1177 passed / 4,528 assertions, exit 0, 200.58s** — exact planning-baseline match |
| Named evidence suites (individually) | §2.2's six suites | **61 passed / 416 assertions** across the six; every suite individually green |
| Named evidence suites (combined filter) | `pest --filter "GarmentWriterGuardTest|InventoryMovementValidationTest|ProjectionConsistencyTest|TransferConcurrencyTest|OnlineOrderConcurrencyTest|CrossModuleContentionTest"` | **62 passed / 427 assertions** |
| Style | `vendor/bin/pint --test` | **322 files PASS** |
| Boot sanity | `php artisan route:list` | renders; no route changes in this diff |
| Anchor inventory | 17/17 re-checked against HEAD `ab28652` (§1) | zero drift |
| Movement governance | reflection extraction of `ALLOWED_FROM_STATUSES` + `determineToStatus()` (§3) | six Phase 5 types proven ungoverned; `damage_report` `[available]` only; to-status map complete |
| Diff discipline | `git status` / `git diff --stat` for this session | **docs-only** (`docs/20` new; `docs/11` gate annotation; docs/19 tracker) — no `app/`, schema, route, or test changes |

---

## 7. Gate Checklist — Final

| # | docs/19 §Session 5.0 deliverable | Verdict | Evidence anchor |
|---|---|---|---|
| 1 | All 17 `@deferred(Phase 5)` anchors verified present and accurately described | **CHECKED** | §1 — zero drift; per-anchor file+line evidence + named passing test; the one refinement (anchor 13 → decision 7) is a decision ABOUT the anchor, recorded in both plans |
| 2 | Baseline regression re-proven (fresh PostgreSQL; six named suites; Pint clean) | **CHECKED** | §2 + §6 — 1177/4,528 exact-match, 200.58s; six suites individually green; Pint 322 PASS |
| 3 | Movement-type governance plan confirmed (ungoverned-by-design proven; `damage_report` `[available]` only; `determineToStatus()` complete; per-session registration table binding) | **CHECKED** | §3 — reflection-extracted maps; R2.2's self-closing test verified; registration plan restated with transition-test requirements |
| 4 | The four design cruxes decided in writing, rejected alternatives documented | **CHECKED** | §4 — A: exchange = return + linked new sale (5.4); B: custody movements, pipeline untouched (5.2/5.3); C: cash boundary = branch widening + `refund_disbursement` writer + two-legged Path B + COD-after-settlement (5.4/5.6); D: supplier returns factual-only, no new table (5.3) |
| 5 | Extension points and performance plan for the new read-heavy screens | **CHECKED** | §5 — 7-index plan + two partial-unique backstops binding on 5.1 (docs/03 index gap found and owned); consistency-test extensions bound to 5.2/5.4/5.9; projection ownership + Phase 7 hooks untouched |

**GATE VERDICT: PASS.** Per docs/19 §Session 5.0 and §2 rule 15, Session 5.1 (Returns & Damaged-Stock Data Model, Numbering & Policy Surface) may now begin.

**Gate decisions carried into implementation:** (1) Exchange = return + linked new sale, `replacement_sale_invoice_id`, no bespoke engine (ADR in 5.4). (2) Damaged routing via custody movements — transfer pipeline untouched (ADR in 5.2). (3) Cash boundary: `branch` account widening + `refund_disbursement` writer + two-legged Path B + COD-refund-after-settlement; salesperson cash `@deferred(Phase 6)` (ADR in 5.4/5.6). (4) Supplier returns factual-only on the damage report row, no `supplier_returns` table (ADR in 5.3).

---

## 8. Traceability

| Source | Consumed by |
|---|---|
| docs/19 §Session 5.0 deliverables 1-5 | This document's §1-§5 |
| docs/19 §3.8 (the 17-anchor inventory) | §1 (re-verified; zero drift) |
| docs/19 §3.7 decisions 1, 2, 6, 8, 9, 10, 13, 14 | §3.3, §4.1, §4.2, §4.4, §5.1, §5.2 |
| docs/19 §3.7 decisions 3, 4, 5 | §4.3 |
| docs/19 §2 rules 1, 11, 13, 15 (execution rules) | §0, §3.4, §2, §7 |
| docs/16 §R2.2 (the ungoverned-pass extension point) | §3.2 |
| docs/16 §3 (R4 index triggers, Phase 7 hooks; :117 Phase 5 registration ownership) | §3.4, §5.4 |
| docs/03 §3.9 / §3.13 (table shapes; index gap) | §5.1 |
| docs/04 WF-10 / WF-11 / WF-12 | §4.1, §4.2, §4.3, §4.4 |
| docs/05 §3.4 / §4.1 + `RolePermissionSeeder` :76-78, :115 (permission surface) | §1 anchor 17; §7 (the tokens Phase 5 policies consume are pre-declared) |
| docs/11 §Phase 5 (the movement-type rule + gate) | This document + the docs/11 annotation in the same commit |
| docs/18 (the Phase 4 gate — the pattern this document follows) | Throughout |
