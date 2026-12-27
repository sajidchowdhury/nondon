# Phase 8: Offline POS — Session Breakdown
## Nondon ERP Development Plan

**Project:** Nondon
**Version:** 1.0
**Date:** 27 December 2026
**Status:** PLANNING AUTHORED — this breakdown (docs/27) is complete. The pre-implementation safety review (`docs/28`, the docs/18/20/24/26 pattern) and the baseline re-proof are **PENDING — the gate has NOT run** (authored in an environment that cannot execute the PHP suite; iron rule 8 recorded honestly). Implementation must not start until Session 8.0 passes.
**Phase:** 8 of 10 (Offline POS — the phase board's own label: *hardest phase: sync engine + conflict resolution*)
**Estimated duration:** 2-3 weeks (8 sessions)
**Depends on:** Phases 1–7 — COMPLETE (Phase 7 closed at `c9b5479` with **2,223 tests / 14,672 assertions** on fresh PostgreSQL; the movement registry the sync engine must join is live and drift-guarded)

---

## Progress Tracker

| Session | Status | Commit |
|---|---|---|
| 8.0 Phase 8 Pre-Implementation Safety Review (GATE) | PENDING | — |
| 8.1 Server Sync Foundation — API Auth Made Real, Pull/Status, the Registry Governs `sale_offline` | PENDING | — |
| 8.2 The Push Engine — Idempotent Offline-Sale Commit (WF-5 step 2) | PENDING | — |
| 8.3 Conflict Queue + Admin Resolution (WF-5 step 4) | PENDING | — |
| 8.4 Client Runtime I — Offline App Shell + the Branch Cache | PENDING | — |
| 8.5 Client Runtime II — the Offline Sale Flow (WF-4) | PENDING | — |
| 8.6 Client Runtime III — Sync UX + Cache Security | PENDING | — |
| 8.7 Phase 8 Integration & Hardening | PENDING | — |

---

## 1. Purpose

Phase 8 lets a branch keep selling when the internet is down. A POS device caches its own branch's catalog, prices, stock snapshot and customer phone index in the browser (ADR-005); an offline sale is completed entirely from that cache, queued locally under a client-generated UUID, and printed from local data (WF-4). When connectivity returns — or when a human clicks "Sync Now" — the device pushes its queue and pulls a fresh cache (WF-5): every pushed sale is re-proven server-side under the same locks as an online sale (the cached snapshot is never trusted), identical UUIDs dedupe (idempotency), garments that were sold or reserved while the branch was dark become **conflicts** — a first-class server document escalated to the Main Branch Admin, whose resolution is a separate correction transaction that never mutates either original sale. Cash recognition for offline sales posts at sync-commit through the existing post-commit listener (ADR-027), so the money chain stays closed end to end.

By the end of the phase:

- A salesperson can open the POS on a device with no connectivity, scan/find garments, check out against cached prices and cached stock, take payment, print the receipt, and have the sale queued locally — with the same-device double-sell prevented by a local offline-sold mark.
- On reconnection the queue syncs automatically (and manually); each sale returns exactly one of `committed | partial_conflict | conflict | already_synced`, and the local cache is replaced with fresh server data.
- A garment sold both offline and elsewhere before sync produces a conflict row with the full offline payload and the winning invoice reference; the admin resolves it through the queue with the WF-5 dispositions, originals intact, full audit.
- `sale_offline` — the LAST known-but-ungoverned movement type — becomes governed with the full transition battery; the registry's "exactly one ungoverned" pin becomes "zero ungoverned".
- The cache is per-device, per-branch, carries no purchase-cost or supplier data, and is cleared on logout.

**Non-goals (explicit):** offline transfers/receiving/returns/stock counts/adjustments (BRD §8.8 — online only); offline cash handover/closing (the physical money process is unaffected — only the LEDGER recognition is Phase 8's, at sync time); reporting/alerts/scheduled emails (Phase 9); deployment/hardening (Phase 10); any SPA rewrite or native app (ADR-007 stands — the offline console is a browser cache concern, not a Livewire one); no `dexie`/IndexedDB wrapper or JS framework adoption without the gate's proof of need.

---

## 2. Session Execution Rules — MANDATORY FOR EVERY SESSION (non-negotiable)

The Phase 7 rules (docs/25 §2) carry forward unchanged in spirit, with the Phase 8 surfaces substituted. THREE rules change shape:

- **Rule 11 becomes the last-registry-entry rule.** Phase 7 governed four types and widened one; Phase 8 governs the ONE remaining ungoverned type (`sale_offline`). `InventoryMovement::TYPES` stays the closed 19-type vocabulary — no type is added; only `ALLOWED_FROM_STATUSES` grows by one entry, and the drift-guard tests that pin "exactly ONE known-but-ungoverned type: sale_offline" (`MovementRegistryTest`, `InventoryMovementValidationTest`) are UPDATED to pin "zero ungoverned" with the same rigor. `GarmentWriterGuardTest`'s allow-list does NOT grow: an offline sale's garment writes go through `InventoryMovementService::record()` like every other movement.
- **Browser-only behavior gets browser evidence, never claimed green (iron rule 8, applied to JS).** IndexedDB stores, the service worker, offline detection and cache clearing CANNOT be proven by Pest. Every client-side acceptance criterion names its browser round-trip evidence (screens + the interaction exercised) AND a server-side structural guard where one is possible (a compile-and-lint pass over the JS/Blade — the 6.7 pattern; a payload-contract fixture test). A session that claims a client-side criterion "tested" without its recorded evidence is incomplete.
- **New dependencies land pinned, in one commit, with the audit note.** The sync API's auth reality (decision 12 below) requires installing `laravel/sanctum` — the exact versions go into `composer.json` + the regenerated `composer.lock` committed in the SAME session, with `docs/21-dependency-audit-notes.md` updated. New npm dependencies: NONE planned; any discovered need goes through the gate first.

**Before writing any code:**

1. **Verify the previous work is actually done.** The previous session's Progress Tracker row says COMPLETE with a real pushed commit hash and `git status` is clean. Then run the full Pest suite fresh on PostgreSQL — green BEFORE you start, and record the re-proven baseline in the session's commit.
2. **Read this session's plan and its acceptance criteria completely.** Re-read WF-4/WF-5 (docs/04), §5 of docs/02 (the offline architecture), §3 of docs/07 (the sync endpoint contracts), docs/01 §8.8 (the offline scope), docs/06 §4 (the cache budgets), ADR-005/007/018/020/021/025/027 + the ADRs this phase records, and the gate document `docs/28`. If the plan conflicts with reality discovered in the code, fix the plan first (update this document in the same commit) — never silently improvise.
3. **Work on a clean, freshly migrated PostgreSQL test database** for every full-suite run. Never SQLite. **Never run two Pest processes against `nondon_test` concurrently** (the 6.9 harness finding).

**While implementing:**

4. **Every acceptance criterion gets at least one named test** — Pest for everything server-side (`tests/Feature`, `tests/Concurrency`, `tests/Unit/Architecture`), browser evidence + structural guards for everything client-side (rule 2 above).
5. **Concurrency-critical writes follow ADR-020's discipline without exception.** The push engine locks every garment it commits `lockForUpdate()` in ascending-id order INSIDE the transaction and re-validates `available` under the lock — the cached snapshot's claim is a hypothesis, the locked row is the truth. Multi-garment offline sales lock the whole set ascending in ONE transaction.
6. **New failure found mid-session → regression test first**, then the fix.
7. **No test may be weakened, skipped, deleted, or loosened.** Updating a registry PIN (`exactly-one-ungoverned` → `zero-ungoverned`) is not a weakening — the semantic it protected (no ungoverned inventory writes) is being DELIVERED, and the replacement test must assert the stronger state with the same drift-guard shape.
8. **Authorization is enforced and proven.** Every sync route sits behind Sanctum auth + a policy/permission check; the five-role API matrix (200 vs 403 vs 422) is covered by tests in the session that builds the route. The pull payload NEVER carries purchase cost or supplier data for any role (docs/05 §4.1) — verified by test. Conflict evidence (the offline payload) is admin-readable only — verified by test.
9. **Every state-changing action is audited** inside its transaction; domain events fire after commit only (ADR-021). Pull is a read and is NOT audited (a 15-minute periodic refresh would flood the audit log — decision 14); push outcomes and conflict resolutions ARE. `AuditService::inferCategory()` maps `sync.` → sales.
10. **No scope creep, no silent deferral.** Anything discovered that belongs to Phases 9–10 gets an explicit `@deferred(Phase N)` note plus a roadmap anchor in `docs/11` in the same commit.
11. **The last-registry-entry rule (above).**
12. **Record the numbers in the commit message:** tests and assertions before → after (**baseline at planning time: 2,223 / 14,672**, the 7.9 close). Coverage may only move in the direction of *stronger*.
13. **Full regression gate:** the complete suite green on the freshly migrated PostgreSQL database, `./vendor/bin/pint --test` clean, `php artisan route:list` verified if routes changed (the sync API adds routes — record the new count), and `npm run build` green if any JS/Blade asset changed.
14. **Commit with a conventional message** (`feat(sync): …`, `feat(sales): …`, `feat(pos): …`, `test(phase-8): …`, `docs(phase-8): …`) and **PUSH TO GITHUB in the same session**.
15. **Update the Progress Tracker** with the commit hash; update `docs/11` Phase 8 status when the phase completes; create an ADR in `docs/10` for every architectural decision. **Gate to the next session:** only when all rules hold.

---

## 3. Session Overview

### 3.1 Dependency graph

```
8.0 GATE (docs/27 + docs/28 — baseline re-proof REQUIRED)
 └─► 8.1 Server sync foundation (API auth made real; pull/status; the registry governs sale_offline; docs/03 amendments)
      ├─► 8.2 The push engine (WF-5 step 2 — idempotent commit path, FY, cash recognition)
      │    └─► 8.3 Conflict queue + admin resolution (WF-5 step 4)
      └─► 8.4 Client runtime I — app shell + branch cache (consumes 8.1's pull contract)
           └─► 8.5 Client runtime II — the offline sale flow (WF-4)
                └─► 8.6 Client runtime III — sync UX + cache security (consumes 8.2 + 8.3 + 8.5)
                     └─► 8.7 Integration & hardening (consumes everything)
```

### 3.2 Why the phase is split this way

- **The server foundation is a session of its own (8.1)** because the API layer has unproven scaffolding at HEAD: `routes/api.php` references `auth:sanctum` and `AuthController` calls `$user->createToken()`, but `laravel/sanctum` is in neither `composer.json` nor `composer.lock` and the User model carries no `HasApiTokens` — the API has never executed end-to-end. Building the sync engine on an auth layer that cannot boot would invalidate every test written above it. 8.1 also delivers the pull contract the client sessions consume, and governs `sale_offline` FIRST so the push engine (8.2) lands on a governed registry, not the pass-through.
- **The push engine (8.2) is the heart** — WF-5 step 2's per-sale transaction, idempotency, FY resolution, cash recognition — and it is where every contention profile lives (push vs POS, push vs reserve, double-push). It gets its own session because its failure modes are the phase's hardest tests.
- **The conflict queue (8.3) is separate** because it is a server DOCUMENT with an admin UI and its own policy/audit surface — the documentation-first disposition pattern of Phases 3/6/7 applied to a new table. Building it inside 8.2 would blur the commit path (which must stay minimal and race-tested) with the escalation surface.
- **The client runtime is three sessions, not one (8.4/8.5/8.6)** because it is three distinct risk classes: the app shell + cache (can the page even load offline? is the cache correct and bounded?), the sale flow (does WF-4 work end to end from local data?), and sync UX + security (does the queue drain safely and does the cache die on logout?). Each has its own browser evidence set; bundling them would produce one unreviewable mega-session.
- **Integration & hardening (8.7) last** (the 6.9/7.9 pattern: the real-days E2E, the matrices, the sweeps, the budgets, the docs closure).

### 3.3 What Phases 1–7 already provide — do NOT rebuild

- **`SaleService::complete(User, Branch, payload): SaleInvoice`** (`app/Modules/Sales/Services/SaleService.php` :76) — the ONE sanctioned sale path: reservation under lock, invoice, items, payments, movements. The push engine REUSES it (its payload contract is the sync payload's server-side target); it does not grow a parallel writer.
- **The INV serial service** (advisory offset 9000001, `pg_advisory_xact_lock`) — offline invoices get their number at sync-commit from the SAME service. **No new number service and no new advisory offset this phase** — the offset registry stays 9000000–9000009 (the offline sale's identity is the client UUID, not a server number; the number is assigned exactly once, at commit).
- **The movement registry + `TYPE_SALE_OFFLINE`** — the constant has existed since Phase 1 (`InventoryMovement.php` :30), the pass-through admits it ungoverned (`InventoryMovementService.php` :26-29, :299), and the history label is pre-carried (`MovementHistoryService.php` :77 — "Sold (offline sync)"). 8.1 governs it.
- **The idempotency backstop, pre-carried since Phase 3** — `sale_invoices.is_offline_sale` (default false) + `offline_uuid` (nullable UUID) + the partial UNIQUE index `uniq_invoices_offline_uuid_notnull` (`... WHERE offline_uuid IS NOT NULL`) in migration `2025_01_01_000053` (:45-46, :63-74). The schema needs NO migration for idempotency — only the extension columns (§3.4).
- **The cash-collection listener and its named skip** — `SaleCollectionListener` :69-75 ("@deferred(Phase 8): offline-synced invoices are NOT posted here … Phase 8 owns offline cash recognition") + the `SKIPPED` result shape (`SaleCollectionResult.php` :32-33). ADR-027's one-leg-per-cash-row model is unchanged; 8.2 narrows the skip (decision 7).
- **`FiscalYearService::findContainingDate()`** (the 6.5 precedent) — the FY resolution for an offline sale's local completion time.
- **`customers.phone` UNIQUE** (BRD: single phone, no alternates) — the natural merge key for offline-created customers (docs/02 §5.2: "new customers created offline, merged on sync").
- **The `PaymentMethod.is_cash_method` read-at-handling-time rule** (ADR-027 decision 14) — the sync engine resolves payment methods the same way; the last-active-cash-method guard already exists.
- **The three-connection contention harness** (`tests/Concurrency/` — the 6.x/7.x pattern), **the integration-test pattern** (6.9/7.9: real-days lifecycle, five-role matrices, audit completeness + rollback atomicity, the sensitive sweep, ADR-018, FY gates, docs/06 budgets, the contention consolidation), **the lock discipline, the audit-inside/events-after discipline** (ADR-020/021), **the component kit + the zero-logic-screen UI pattern** (6.7/6.8/7.8), **the private-evidence pattern** (6.5).
- **The Sanctum-shaped API scaffolding** — `routes/api.php` (the v1 group with the commented sync route block :42-47 naming `SyncController::push/pull/status`), `AuthController::login/logout/me/switchRole`. 8.1 makes it REAL (decision 12) and consumes it; nothing else about it changes.

### 3.4 Naming conventions (must follow docs/03 exactly, amended in the same commits)

- **Server — the Sales module** (the pre-carried route comment names the controller path exactly):
  - `app/Modules/Sales/Http/Controllers/Api/SyncController.php` — `push` / `pull` / `status` only; zero business logic (the Livewire zero-logic rule, applied to controllers).
  - `app/Modules/Sales/Services/SyncService.php` — `push(array $sales, User $actor, Branch $branch): array` (per-sale results), `pull(Branch $branch, ?string $lastSyncAt): array`, `status(User $actor, Branch $branch): array`.
  - `app/Modules/Sales/Services/SyncConflictService.php` — `resolve(...)` and the queue queries.
  - `app/Modules/Sales/Models/OfflineSaleConflict.php`; migration `0001xx_create_offline_sale_conflicts_table.php` in the Sales module.
  - The typed `SyncException` (the 6.2 convention — every named refusal a typed shape).
- **The new table `offline_sale_conflicts`** (docs/03 amendment — a NEW section **§3.20 Offline Sync Module**, landed in 8.3's commit; the §3.10/3.14/3.15 precedent of phase-owned schema landing with its owning session): `offline_uuid` UNIQUE (FK-shaped reference to the attempted sale's UUID — NO invoice row exists when `conflict` is total; when partial, the invoice id rides `invoice_id` NULLABLE), `branch_id`, `salesperson_id`, `payload` JSONB (the full pushed sale, verbatim), `conflicts` JSONB (per-garment `{garment_id, reason, conflicting_invoice_id}` rows — reason vocabulary `already_sold | reserved | not_available | discount_below_minimum | unknown_or_inactive_payment_method | fy_closed`), `status` CHECK `open | resolved`, `resolved_by`, `resolved_at`, `resolution` CHECK `refund_offline_sale | reverse_online_sale | treat_as_discrepancy` (NULL while open), `resolution_invoice_id` (nullable FK → the correction invoice), `resolution_notes` (NOT NULL at resolution), `created_at`. NO `useCurrent()` — app-side stamps (the Phase 6 decision 13 rule).
- **`sale_invoices` extension columns** (the documented docs/03-compatible extension precedent — amended into docs/03 in 8.2's commit): `offline_completed_at` (nullable timestamp — the client's local completion time, normalized app-side) and `synced_at` (nullable timestamp — the push-commit time). `is_offline_sale` + `offline_uuid` already exist.
- **Routes:** API `POST /api/v1/sync/push`, `GET /api/v1/sync/pull`, `GET /api/v1/sync/status` — uncommented from the pre-carried block (name them `sync.push`, `sync.pull`, `sync.status`). Web: `GET /pos/offline` (`pos.offline` — the offline console app shell, an auth-guarded web route rendering the static shell). `route:list` grows by exactly four (three API + one web) — recorded.
- **Client (vanilla JS modules, NO framework — ADR-007):** `resources/js/offline/db.js` (the IndexedDB wrapper — stores `catalog`, `prices`, `stock`, `customers`, `queue`, `meta`), `cache.js` (hydrate/replace/purge + the per-device/per-branch keying), `sync.js` (push/pull/status + the online/offline event wiring), `pos.js` (the offline sale flow), `sw-register.js`; the service worker `public/sw.js` (the app-shell precache, a `CACHE_VERSION` constant bumped by the deploy); the console `resources/views/offline/pos.blade.php` (NOT Livewire — a static Blade page loading the modules) with `resources/views/offline/partials/*` as needed.
- **Audits:** `sync.push` (one row per push REQUEST — the per-sale results summary; the sale/invoice/movement rows carry their own existing audit), `sync.conflict.resolve`, `sync.push.refused` (a whole-sale named refusal that created no row). Category `sales` (`inferCategory()` extension, proven by test). `sync.pull` is NEVER audited (a read — decision 14).
- **Events (after commit):** `OfflineSaleSynced` (committed / partial_conflict), `OfflineSaleConflictFlagged`, `OfflineSaleConflictResolved` — primitive payloads, the ADR-021 discipline.

### 3.5 Permission matrix expectation (docs/05 has no API rows — 8.1 adds the API-authorization note; enforced via Policies + the branch wall)

| Action | Token | main_branch_admin | branch_supervisor | salesperson | online_team | online_supervisor |
|---|---|---|---|---|---|---|
| Device auth (`POST /api/v1/auth/login`) | — (credentials) | Yes | Yes | Yes | Yes | Yes |
| Push offline sales (`sync.push`) | `pos.sale.complete` + own assigned branch (admin: any physical branch) | Yes | Yes (own branch) | Yes (own sales, own branch) | No | No |
| Pull the branch cache (`sync.pull`) | derived: any selling role's assigned PHYSICAL branch — the payload is branch-scoped by the token, never by a client-supplied branch_id alone | Yes | Yes (own branch) | Yes (own branch) | No | No |
| Sync status (`sync.status`) | same scoping as pull; conflicts visible only per the next row | Yes | Yes (own branch) | Yes (own sales' outcomes) | No | No |
| See conflict PAYLOADS + resolve (`sync.conflict.resolve`) — **NEW** | admin only | Yes | No | No | No | No |

The online channel has no physical POS device (BRD §8.8: offline is a branch-branch feature) — `online_team`/`online_supervisor` refuse the sync endpoints with 403. The gate confirms this reading and lands it as a docs/05 §4 amendment note in 8.1 (no new tokens for push/pull — they reuse the selling authority the same way the POS screens do).

### 3.6 New permission tokens — the docs/05 amendment plan

**ONE new token:** `sync.conflict.resolve` (module `sales`) — admin-only, landing in **8.3** with the queue (docs/05 §3.5 + §4 + `RolePermissionSeeder` + the matrix test in the same commit; the §3.6 rule of docs/25). Push and pull reuse `pos.sale.complete` and the branch-scoped read scoping — NO new tokens for them. The token-hole test: no existing token expresses "escalate and decide a sync conflict" (the cash and inventory approve tokens are the wrong module — a conflict resolution is a SALES correction), and the plan amends openly rather than borrowing across modules.

### 3.7 Key design decisions resolved in this plan (Appendix-B style)

1. **The offline console is NOT Livewire.** ADR-007's consequence is made concrete: Livewire cannot run offline (every interaction is a server round-trip). The console is a static Blade app shell (`/pos/offline`) + vanilla JS modules talking to IndexedDB and the sync API; it shares the design tokens/CSS build with the rest of the app (one Vite entry graph — a new `resources/js/offline.js` entry), and its receipt prints client-side from the queued record. REJECTED: making the Livewire POS "degrade" offline (impossible without faking it — the data lives server-side); a Vue/React SPA for the console (a framework adoption the phase does not need; ADR-007 explicitly keeps the main UI Livewire); a PWA framework/library (a hand-rolled service worker is ~50 lines for one precached shell).
2. **The page must load while the server is unreachable — a minimal service worker precaches the console's app shell** (the page HTML, the offline JS graph, the CSS) at login/first online visit; the cache version constant is bumped on deploy so updates propagate. The ROADMAP DOES NOT SAY THIS — docs/11's task 1 is "IndexedDB setup" and docs/02's diagram assumes the offline mode exists client-side, but nothing in the design docs explains how the page itself is served during an outage (the Laravel server is remote). This is the phase's one genuine design-doc gap; the gate confirms the approach and anchors it in docs/02 §5 as an amendment note. REJECTED: requiring the console tab to stay open from the online period (a browser crash during an outage would kill the ability to sell — the outage's whole point); a native/desktop wrapper (out of scope); requiring a branch-local server (not in any design doc).
3. **Server-side availability is the ONLY commit authority (ADR-005 literal).** The push engine re-checks every garment `available` under `lockForUpdate()` (ascending id) before `SaleService::complete` records anything; the cached snapshot is a hypothesis. A garment `sold`/`reserved`/`frozen`/`missing` server-side becomes a per-garment conflict (`already_sold` / `reserved` / `not_available`) with the winning invoice's id where one exists. REJECTED: trusting the cache's stock snapshot for anything but UX (the client's "offline sold" mark prevents only SAME-device double-sells — it is a local convenience, never authority).
4. **One invoice per offline sale; the server assigns the number at commit.** The client generates ONLY the UUID (its identity); the INV number comes from the existing Sale serial service (offset 9000001) inside the push transaction — two devices pushing the same UUID get one invoice (the partial-unique backstop + the lock); a retry after a network drop returns `already_synced` with the original invoice id. REJECTED: client-side invoice numbers (the serial must stay a single server-side sequence — the FY ledger's integrity depends on it); a separate offline-invoice table (sale_invoices has carried the forward-compat columns since Phase 3).
5. **The FY comes from `completed_at_local`, and a closed-FY sale refuses sync.** `FiscalYearService::findContainingDate()` resolves the fiscal year of the local completion time (the business truth — a sale made June 30 is June's revenue even if synced July 2), and the invoice's FY fields are set from it; a sale whose local time falls in a CLOSED fiscal year refuses with the named `fy_closed` shape and lands in the conflict queue (a stale queue crossing an FY boundary is an operational anomaly a human must look at — it can never silently misfile revenue). REJECTED: FY by sync date (misfiles revenue across the July boundary); auto-mapping into the open FY (fraud-adjacent — the audit trail would lie).
6. **`sale_offline` becomes governed: `ALLOWED_FROM_STATUSES[sale_offline] = [available]`, to-status `sold`.** The registry rule binds (rule 11): the full transition battery (the legal from-status proven with the exact to-status + projection row; every other from-status refused with zero side effects), `determineToStatus()` gains the `sale_offline → sold` mapping, and the two "exactly ONE known-but-ungoverned" pins update to "zero ungoverned" with the same drift-guard shape. The vocabulary stays closed at 19 types. REJECTED: reusing type `sale` for synced sales (the ledger's whole point is that the movement says HOW the sale arrived — docs/03 :449 lists both; the Phase 3 migration's forward-compat comment names it).
7. **Cash recognition posts at sync-commit through the EXISTING post-commit listener — ADR-027 unchanged in mechanism.** The push transaction commits the invoice (items, payments, movements), then dispatches the same post-commit sale event; `SaleCollectionListener` posts the cash legs exactly as for an online sale (one `sale_collection` credit per cash-method payment row, on the completing user's salesperson account, `performed_at` app-side). The listener's `@deferred(Phase 8)` skip NARROWS from "skip `is_offline_sale`" to "skip `is_offline_sale` with `synced_at` NULL" — a state that is unreachable post-8.2 (the sync engine is the sole writer of offline invoices and stamps `synced_at` in its own transaction before any dispatch) and is kept as a defensive zero, proven by tests in BOTH directions (a synced offline invoice posts its cash leg; a hypothetically unsynced one never reaches the listener). REJECTED: posting cash inside the push transaction (violates ADR-021/ADR-027's events-after-commit discipline); deferring cash recognition to a manual step (the money chain — sale → collection → handover → closing — would show a phantom hole between the physical sale and the ledger).
8. **Conflicts are a first-class server document — `offline_sale_conflicts`, resolution is a separate correction transaction, originals are never mutated.** Every conflicted sale (total or partial) produces one row carrying the verbatim payload, the per-garment reasons with the winning invoice references, and the resolution surface (`refund_offline_sale | reverse_online_sale | treat_as_discrepancy` per WF-5 step 4c) — resolved by the admin with a mandatory reason, linked to both sales through `resolution_invoice_id`, append-only in spirit (the original rows and the payload are never edited; the resolution rides its own columns + its own correction invoice/movements). The dispositions map to EXISTING governed flows: `refund_offline_sale` = a reversal of the offline invoice through the return/refund path with the conflict row as its authority record (the 7-day/original-branch customer-return rules do NOT bind an admin correction — the correction is its own documented transaction class, flagged in the ADR); `treat_as_discrepancy` = documentation-first close (the documentation-first disposition pattern of Phases 3/6/7); `reverse_online_sale` = the rare branch — refund the ONLINE invoice, with the ADR-025 COD caveat recorded (a COD order's reversal interplays with `cod_settled` — if settled, the disposition refuses with a named message until the settlement is handled). REJECTED: mutating either original invoice (append-only violation); auto-resolving (the BRD's fraud rule); a `sync_queue` table server-side (the queue is CLIENT-side IndexedDB; the server's only persistence is invoices + conflicts).
9. **Partial conflicts commit per WF-5 literal — the invoice contains exactly the committed garments.** A multi-garment offline sale where some garments are available and some are not: the available ones commit (one invoice, their movements), the rest ride the conflict row (`partial_conflict` result, one conflict entry per refused garment with its reason). REJECTED: all-or-nothing refusal (WF-5 step 2b says explicitly: "If some garments conflicted: create invoice with available garments only … Return `partial_conflict`"). The receipt the customer already holds lists all garments — the conflict row records the physical/anomaly gap for the admin; this mismatch is exactly what the queue exists to resolve.
10. **Discounts and payment methods are re-validated server-side at push; violations land in the conflict queue.** The cached minimum price validated UX-side (WF-4 step 5) is re-proven at commit: `applied_discount` must satisfy standard − discount ≥ minimum per item — a violation is `discount_below_minimum` (possible cache tampering or stale prices — a human looks). Payment methods resolve at handling time (`is_cash_method`, the active-method set — ADR-027 decision 14); an unknown/inactive method is `unknown_or_inactive_payment_method`. REJECTED: accepting the client's word (the server's minimum-price guard has existed since Phase 3 and never trusted the client); hard-failing the whole push request (one bad sale must not block the queue behind it — per-sale statuses exist for exactly this).
11. **Offline-created customers merge by phone — the UNIQUE key decides.** Push resolves the customer: phone exists → reuse the profile (update the name only if the existing one is empty); phone new → create (the queued name optional per BRD §3.2). No merge table, no manual step (docs/02 §5.2: risk "Low — merged on sync"). REJECTED: blocking sync on ambiguous customers (the phone IS the identity by BRD); client-side profile edits beyond the POS's existing fields.
12. **API auth is made REAL first — the Sanctum scaffolding has never executed.** Verified at HEAD `cc8ca1a`: `AuthController::login` calls `$user->createToken('api')`, `routes/api.php` guards with `auth:sanctum`, but `laravel/sanctum` appears in NEITHER `composer.json` NOR `composer.lock`, the User model does not use `HasApiTokens`, and there is no `config/sanctum.php` or personal-access-tokens migration. 8.1 installs `laravel/sanctum` (pinned), publishes its migration, wires `HasApiTokens`, and proves login → me → logout → token-revocation end-to-end with tests BEFORE any sync route is written; `docs/21-dependency-audit-notes.md` records it in the same commit. REJECTED: hand-rolled bearer tokens (docs/07 names Sanctum; rolling our own auth for the money-adjacent API is exactly the kind of invention the project never makes); leaving the API unauthenticated and IP-scoping (the whole security design runs on per-user authority).
13. **Rate limits: 60 req/min default, 600 req/min on the sync endpoints (docs/07 :77, :824 literal)** — a `throttle:sync` alias defined in the Laravel 11 bootstrap; the auth endpoints keep their existing limits. The offline console's periodic 15-minute pull (docs/06 §4.2) fits comfortably.
14. **The pull payload is the branch cache contract — full-replace, branch-scoped, sensitive-swept.** `sync.pull?branch_id=` returns catalog (active products/sizes), prices (standard + minimum), the branch's present-garment stock snapshot (id, barcode, product, size, status — the WF-4 lookup set), and the customer phone index; the client REPLACES its cache with it (docs/02 §5.5). `branch_id` is validated against the authenticated user's assigned branch (the token never widens the scope — a mismatched branch_id is a 403, not a filter). `last_sync_at` exists in the contract but the plan ships full-replace ONLY; delta mode is an open point (B.3) decided by measured need, never speculatively. NO purchase cost, NO supplier fields, NO margin data — the sensitive sweep asserts their absence byte-for-byte (docs/05 §4.1; ADR-005's "no sensitive data in cache").
15. **Timezone and dates: the offline sale keeps TWO times; operational lists pin to today (ADR-018).** `offline_completed_at` (the client's local truth, normalized app-side) and the invoice's server `created_at` (the sync time) — the conflict review compares them explicitly (WF-5 step 4b: "which sale happened first (server timestamp vs offline sale's local timestamp)"); every audit/event stamp is app-side `now()`; the conflict queue pins non-admins to today and the history allows any date; FY resolution follows decision 5. REJECTED: trusting local clocks for anything the ledger orders (server commit order is the ledger's order — the local timestamp is evidence for the admin, never authority).
16. **Testing the offline world: the server side is Pest-proven end to end; the client side is browser-evidenced + structurally guarded.** The queued payload's SHAPE is pinned by a shared fixture (the exact JSON docs/07 §3 shows) — Pest tests push it verbatim; the client's payload builder is guarded by a structural check that the builder emits exactly the fixture's fields (the 6.7 compile-and-lint pattern, adapted). IndexedDB/service-worker/offline-detection behavior gets recorded browser round-trips (screens + interactions) per session, honestly labeled as such. REJECTED: a JS unit-test framework adoption this phase (the gate may revisit if the client logic proves knottier than the plan assumes — open point B.6); pretending the suite covers the client (iron rule 8).

### 3.8 The Phase 8 anchor inventory (verified 27 December 2026 at HEAD `cc8ca1a` — the gate's fact base)

Every boundary earlier phases parked for this phase, with its code location. Session 8.0 re-verifies each in `docs/28`; Sessions 8.1–8.7 consume them:

| # | Anchor | Location |
|---|---|---|
| 1 | The pre-carried sync route block — "Offline POS sync (Phase 8)" with `SyncController::push/pull/status` under `auth:sanctum` | `routes/api.php` :42-47 |
| 2 | The API auth scaffolding that has NEVER executed — `createToken('api')` in the login controller, `auth:sanctum` middleware, and ZERO `laravel/sanctum` entries in `composer.json`/`composer.lock`; the User model carries no `HasApiTokens`; no `config/sanctum.php`, no personal-access-tokens migration | `app/Modules/Identity/Http/Controllers/Api/AuthController.php` :33; `routes/api.php` :35; `composer.json` (require block); `composer.lock` (grep count 0); `app/Modules/Identity/Models/User.php` (imports) |
| 3 | The idempotency backstop, pre-carried — `is_offline_sale` (default false), `offline_uuid` (nullable), the partial UNIQUE index `uniq_invoices_offline_uuid_notnull … WHERE offline_uuid IS NOT NULL` | `app/Modules/Sales/Database/Migrations/2025_01_01_000053_create_sale_invoices_table.php` :11, :45-46, :63-74 |
| 4 | `TYPE_SALE_OFFLINE = 'sale_offline'` — in the closed 19-type vocabulary since Phase 1 | `app/Modules/Inventory/Models/InventoryMovement.php` :30 |
| 5 | The ungoverned pass-through naming this phase — "ungoverned: `sale_offline` (the Phase 8 offline-POS sync …)" and its runtime comment | `app/Modules/Inventory/Services/InventoryMovementService.php` :26-29, :299 |
| 6 | The registry pins that UPDATE when 8.1 governs the type — "exactly ONE known-but-ungoverned type remains: sale_offline" / "the extension point is real — after 7.1 exactly sale_offline remains" | `tests/Feature/StockCount/MovementRegistryTest.php` :26, :485; `tests/Feature/Inventory/InventoryMovementValidationTest.php` :29, :293-301 |
| 7 | The history label pre-carried — `'sale_offline' => __('Sold (offline sync)')` | `app/Modules/Inventory/Services/MovementHistoryService.php` :77 |
| 8 | The cash skip + its Phase 8 ownership — "@deferred(Phase 8): offline-synced invoices are NOT posted here … Phase 8 owns offline cash recognition"; the `SKIPPED` result shape; ADR-027's decision text naming the skip | `app/Modules/Cash/Listeners/SaleCollectionListener.php` :69-75; `app/Modules/Cash/Support/SaleCollectionResult.php` :32-33; `docs/10-architecture-decisions.md` :837 |
| 9 | docs/16 §3 R-row — "Register Phase 6/7/8 types … — Phases 7–8" (Phase 8's share: `sale_offline`; Phase 7's share delivered in 7.1) | `docs/16-phase-3-remaining-risks-remediation-plan.md` :118 |
| 10 | The offline architecture — cache strategy table (5.2), the two conflict scenarios (5.3), the LS/IDB storage split + per-device/per-branch (5.4), the sync protocol + idempotency (5.5) | `docs/02-architecture.md` :206-290 |
| 11 | The workflows this phase implements literally — WF-4 (offline sale: detect, cache-sell, UUID, queue, local receipt, offline-sold mark) and WF-5 (push/pull/conflict: idempotency check, per-garment FOR UPDATE + availability, partial_conflict, the admin's three dispositions, correction-transaction rule) | `docs/04-inventory-workflow.md` :178-211 (WF-4), :214-256 (WF-5) |
| 12 | The business rules — offline scope (sales + customer lookup ONLY), auto + manual sync, conflict escalation to the admin, per-device/per-branch cache | `docs/01-business-requirements.md` :387-403 (§8.8) |
| 13 | The API contracts — push/pull/status payloads, per-sale result statuses, `last_sync_at` delta option, 600 req/min sync rate limit | `docs/07-api-documentation.md` :16, :77, :151-258, :824 |
| 14 | The budgets — sync < 5 s per 100 sales; cache ~6 MB/branch; local searches < 50 ms; the 15-min periodic refresh; monitoring thresholds (queue depth > 50, conflicts > 5/day) | `docs/06-performance-strategy.md` :25, :270-293, :381-382 |
| 15 | The ADRs — ADR-005 (offline POS: cache, UUID idempotency, server-side availability, conflict escalation, cache security) and ADR-007's consequence line ("Offline POS is a separate concern (browser-based cache, not Livewire)") | `docs/10-architecture-decisions.md` :150-180 (ADR-005), :448, :453 (ADR-007) |
| 16 | The roadmap phase definition — tasks 1-5, deliverables, exit criteria, and the MANDATORY movement-type rule (`sale_offline` MUST be mapped with transition tests) | `docs/11-development-roadmap.md` :509-559 |
| 17 | The POS surfaces the offline mode hangs off — the console route, the receipt print routes, the Livewire POS components (the online counterparts whose UX the console mirrors) | `routes/web.php` :171-175; `app/Modules/Sales/Http/Livewire/POS/PointOfSale.php` (481 lines), `Checkout.php` (452), `PrintReceipt.php` (71) |
| 18 | The sale path the push engine reuses — `SaleService::complete(User, Branch, payload): SaleInvoice` (the ONE sanctioned writer of POS sales) | `app/Modules/Sales/Services/SaleService.php` :76 |

---

## Session 8.0: Phase 8 Pre-Implementation Safety Review (GATE)

**Goal:** Before any offline-POS code: evidence every Phase 8 anchor at HEAD, re-prove the baseline ON THE REAL ENVIRONMENT (the baseline below is the 7.9 close — it MUST be re-proven by the session that executes the gate; this document was authored where the PHP suite cannot run, and says so), extract the sync-chain fact base mechanically (the API stack's true bootability, the sale path's payload contract, the registry map, the payment-method resolution, the customer merge key), decide the design cruxes in writing with rejected alternatives, and bind the client-side evidence plan — `docs/28-phase-8-pre-implementation-safety-review.md`, the docs/18/20/24/26 pattern.

**Estimated time:** 2-3 hours

### Prerequisites
- Phase 7 closed (`c9b5479`, pushed; HEAD `cc8ca1a` at authoring time — re-verify what HEAD is).
- The real Docker environment (`setup.ps1` / `docker compose up -d app web db`) with PostgreSQL.

### Deliverables
1. `docs/28-phase-8-pre-implementation-safety-review.md` — the five checklist items: anchors verified at HEAD / baseline re-proven (exact numbers quoted from ONE uninterrupted fresh-PostgreSQL run + Pint + route:list) / the sync-chain fact base / the cruxes restated binding (§3.7's sixteen) / the extension-points plan (the ADR assignments — proposed: ADR-036 the sync commit protocol + idempotency; ADR-037 the conflict document + dispositions; ADR-038 the offline client runtime + cache security; the gate may renumber) + the GATE VERDICT.
2. `docs/11` Phase 8 annotated with the gate result; `docs/CURRENT-STATUS.md` next actions → Session 8.1.
3. `docs/02` §5 annotated with the service-worker app-shell amendment (decision 2) if the gate confirms it.

### Acceptance criteria — Session 8.0
- [ ] `docs/28` exists with all five items checked, each carrying a code reference and named evidence (the 18 anchors read verbatim at HEAD).
- [ ] The baseline re-proven on the real environment — the exact suite numbers quoted in `docs/28` §0/§2 (expected: 2,223/14,672 per the 7.9 close; ANY drift is investigated before the gate can pass).
- [ ] All sixteen design cruxes restated binding with the rejected alternatives; the three ADR assignments named.
- [ ] The API stack's bootability PROVEN (the gate's fact base includes a real `POST /api/v1/auth/login` round-trip against the local stack — it is expected to FAIL at HEAD, which is the finding 8.1 fixes; the gate records the exact failure).
- [ ] No feature code, no schema change, no route change in this session's diff.
- [ ] Committed AND pushed (`docs(phase-8): pre-implementation safety review — gate …`).

---

## Session 8.1: Server Sync Foundation — API Auth Made Real, Pull/Status, the Registry Governs `sale_offline`

**Goal:** Make the API layer real and proven: Sanctum installed and the existing auth endpoints green end to end (login → me → logout → revocation); the sync `pull` + `status` endpoints live with the branch-scoped cache contract and the sensitive sweep; `sale_offline` governed in the registry with the full transition battery (the two "exactly-one-ungoverned" pins become "zero-ungoverned"); the docs/03 + docs/05 amendments. NO push yet, NO client runtime yet.

**Estimated time:** 4-5 hours

### Prerequisites
- Session 8.0 gate PASS.

### Deliverables

**1. Sanctum made real (decision 12):** `laravel/sanctum` pinned in `composer.json`, the lock regenerated AND committed in this session, the personal-access-tokens migration published, `HasApiTokens` on the User model, `config/sanctum.php`; `docs/21-dependency-audit-notes.md` updated. The EXISTING endpoints proven by test: login issues a working token, `/auth/me` answers with the role/branch payload, logout revokes (a subsequent authorized call 401s), the lockout/attempt-tracking rules apply to API logins exactly as to web logins (the same `AuthService` path), role-switch works over the API.

**2. The registry governs `sale_offline` (rule 11 / decision 6):** `ALLOWED_FROM_STATUSES['sale_offline'] = [available]`; `determineToStatus() => sold`; the FULL transition battery (legal: available → sold with the exact movement row + projection agreement; illegal: every other from-status → the named refusal, zero side effects — the Phase 5 drift-guard pattern); `MovementRegistryTest`'s pin updated to ZERO ungoverned types (the whole-map drift guard — the map's union asserted entry by entry); `InventoryMovementValidationTest`'s extension-point notes updated; `GarmentWriterGuardTest` UNCHANGED and green.

**3. `SyncService::pull()` + the controller:** the payload per docs/07 §3 (products, prices, stock_snapshot for the branch's PRESENT garments, customers, `sync_timestamp`); `branch_id` validated against the actor's assignment (a mismatched branch is 403 — the token never widens scope; the admin may pull any PHYSICAL branch); `last_sync_at` accepted and IGNORED for now (full-replace — open point B.3, recorded in the docblock); the five-role API matrix (200 for the authorized physical-branch roles, 403 for the online channel + the mismatched branch); the sensitive sweep (no purchase cost / supplier / margin fields anywhere in the payload — byte-level assertions); the payload shape fixture committed (`tests/Fixtures/sync-pull-payload.json`) as the client contract.

**4. `sync.status()`:** the actor's queue-relevant summary — for sellers: their own recent pushes' outcomes (committed / partial_conflict / conflict / already_synced counts); for the admin: the branch's open conflict count (the queue exists from 8.3 — until then the count is structurally zero, and the endpoint's shape is final).

**5. Routes + throttling (decision 13):** the sync route block uncommented under `auth:sanctum` + `throttle:sync` (600/min; the default stays 60/min); route:list grows by exactly three API routes — recorded in the commit.

**6. Docs:** docs/03 §3.5's movement vocabulary note (sale_offline governed — one line, the registry is the authority); docs/05 §4's API-authorization note (§3.5's matrix); docs/11's anchor rows updated if the gate's re-verification found drift; `inferCategory('sync.') → sales` proven.

### Acceptance criteria — Session 8.1
- [ ] The API auth round-trip suite green (login/me/logout/revocation/lockout/role-switch) — the gate's expected-at-HEAD failure now passes.
- [ ] `sale_offline` governed: the full transition battery green; the two updated pins assert ZERO ungoverned types; `GarmentWriterGuardTest` green with its allow-list unchanged.
- [ ] `sync.pull` green against the fixture contract with the five-role matrix and the byte-level sensitive sweep.
- [ ] `sync.status` green with the role-scoped shapes.
- [ ] Sanctum pinned + lock committed + docs/21 note (one commit).
- [ ] Full suite green on fresh PostgreSQL, Pint clean, route:list recorded. Committed AND pushed.

---

## Session 8.2: The Push Engine — Idempotent Offline-Sale Commit (WF-5 step 2)

**Goal:** `SyncService::push()` — WF-5 step 2 literally: per-sale transaction, UUID idempotency, per-garment `available` re-proof under the ascending lock, the sale committed through the EXISTING `SaleService` path with `sale_offline` movements, partial conflicts per WF-5, FY from the local completion time with the closed-FY refusal, discount/payment re-validation, customer merge by phone, cash recognition at sync-commit (the listener skip narrowed — decision 7), audits inside / events after, and the contention suite. The heart of the phase.

**Estimated time:** 4-5 hours

### Prerequisites
- Session 8.1 complete.

### Deliverables

**1. `SyncService::push(array $sales, User $actor, Branch $branch): array`** — per sale, one transaction (decision 3/4/5/9/10):
- Pre-transaction validations: the payload against the docs/07 §3 shape (field-by-field rules in the controller); `offline_uuid` a valid UUID; `branch_id` matches the actor's assignment (403 on mismatch); `completed_at_local` a parsable ISO timestamp.
- Idempotency FIRST: `offline_uuid` already in `sale_invoices` → `already_synced` with the original invoice id — zero side effects (the partial-unique index is the DB-level backstop; the check is the fast path).
- THE TRANSACTION: resolve + create/merge the customer by phone (decision 11) → re-validate per-item discounts (decision 10) → resolve payment methods (decision 10) → lock the sale's garments `lockForUpdate()` ascending → re-validate `available` per garment → the available set through the EXISTING `SaleService` completion internals with `TYPE_SALE_OFFLINE` movements (the invoice carries `is_offline_sale = true`, `offline_uuid`, `offline_completed_at`, `synced_at = now()`) → if the set is empty (every garment refused) the sale is `conflict` with NO invoice; if some refused, `partial_conflict` (decision 9) → the conflict row(s) via 8.3's model (the row lands in this same transaction — a partial commit and its conflict are ONE atomic fact) → the `sync.push` audit inside → commit → `OfflineSaleSynced` / `OfflineSaleConflictFlagged` after.
- FY: `findContainingDate(completed_at_local)`; a CLOSED FY → the whole sale refuses into the conflict queue (`fy_closed`) — nothing commits (decision 5).

**2. Cash recognition (decision 7):** the listener's guard narrowed to `is_offline_sale && synced_at IS NULL` (defensive, unreachable), the post-commit dispatch wired in the push path; tests BOTH ways (a committed offline sale posts its cash legs exactly like an online one — same row shape, same account rule; the skip branch proven unreachable-but-correct).

**3. The named refusals as typed `SyncException` shapes** (the 6.2 convention): `branch_mismatch`, `invalid_payload` (with the field), `fy_closed`, `discount_below_minimum`, `unknown_or_inactive_payment_method`, per-garment `already_sold` / `reserved` / `not_available` (with the winning invoice id where one exists).

**4. Contention suite (`tests/Concurrency/SyncPushContentionTest.php`)** — the three-connection harness: push vs online POS sale of the same garment (exactly one wins; the loser's garment is a named conflict with the winner's invoice reference; zero drift); two concurrent pushes of the SAME UUID (exactly one invoice — the backstop proven under race); push vs transfer request reserving a garment mid-sale (the reserved garment conflicts — decision 3); push retry after a simulated post-commit network drop (the retry returns `already_synced`, zero duplicates).

**5. Performance (docs/06 :25):** a 100-sale queue (single-garment sales, realistic seed) pushes within the recorded budget (< 5 s target on the harness; the query-count model pinned like 7.2's — the budget test asserts QUERY COUNT deterministically + a wall-clock sanity ceiling, and the measured numbers go in the commit).

### Acceptance criteria — Session 8.2
- [ ] Every per-sale outcome exact: `committed` / `partial_conflict` / `conflict` / `already_synced`, each with its row/movement/audit/event side effects proven (and proven ABSENT where the outcome says none).
- [ ] Idempotency proven functionally AND under the unique-index backstop (double insert attempt → the index refuses; the service never reaches it).
- [ ] The ascending-lock + re-validation discipline proven (a garment sold between cache-write and push conflicts by name; the locked re-read is the authority).
- [ ] Cash legs post at sync-commit per ADR-027 (both directions of the narrowed guard tested).
- [ ] FY from `completed_at_local`; the closed-FY refusal named and queue-landing.
- [ ] The contention suite green (exactly-one-winner everywhere, zero projection/ledger drift).
- [ ] The 100-sale budget measured and recorded.
- [ ] Full suite green on fresh PostgreSQL, Pint clean. Committed AND pushed.

---

## Session 8.3: Conflict Queue + Admin Resolution (WF-5 step 4)

**Goal:** The conflict document's admin surface: `offline_sale_conflicts` per docs/03's new §3.20, the ONE new token (`sync.conflict.resolve`), the resolution dispositions mapped to governed flows with the correction transaction linked to both originals, the admin UI on the component kit, the audit trail. No client-side work.

**Estimated time:** 3-4 hours

### Prerequisites
- Session 8.2 complete.

### Deliverables

**1. Migration + model:** `offline_sale_conflicts` per §3.4 (the JSONB payload verbatim, the per-garment conflict entries, `status`, the resolution columns); **docs/03 §3.20 amended in the same commit** (the rationale in the migration docblock — the §3.10/3.14/3.15 precedent).

**2. `SyncConflictService`:** `queue(Branch $branch, ?array $filters)` (the admin's list), `resolve(OfflineSaleConflict $conflict, User $admin, string $resolution, string $notes, array $context): OfflineSaleConflict` — one transaction: the resolution vocabulary validated; the dispositions per decision 8 (`refund_offline_sale` → the offline invoice's reversal through the existing refund/reversal path with the conflict row as authority + the correction invoice linked via `resolution_invoice_id`; `reverse_online_sale` → the online invoice's refund, the ADR-025 `cod_settled` interplay checked FIRST and refused with a named message if settled; `treat_as_discrepancy` → documentation-first close, no movements); the `sync.conflict.resolve` audit inside; `OfflineSaleConflictResolved` after; the originals NEVER mutated (asserted by test).

**3. Policy + token:** `SyncConflictPolicy` (viewAny/view: admin only; resolve: admin only) + the `sync.conflict.resolve` token (§3.6) — docs/05 §3.5 + §4 + `RolePermissionSeeder` + the five-role matrix test in the same commit.

**4. The admin UI (the kit, zero logic in components):** the conflict queue (open conflicts, the payload viewer — garments, prices, payments, the local vs server times side by side per WF-5 step 4b), the three disposition actions with mandatory reasons, the resolution history view; the conflict count surfaced on the dashboard for admins; purchase-cost/supplier fields never rendered (the sensitive sweep). Routes registered centrally; route:list recorded.

**5. `sync.status` extended:** the admin's conflict count now real (8.1's structural zero replaced).

### Acceptance criteria — Session 8.3
- [ ] The conflict row is written in the SAME transaction as its partial commit (proven: a forced failure rolls back BOTH — the 6.9 rollback-atomicity pattern).
- [ ] Each disposition maps to its governed flow with the correction transaction linked to both originals; every original invoice byte-identical before/after (tested).
- [ ] The COD-settled refusal named; `treat_as_discrepancy` writes zero movements (tested).
- [ ] The five-role matrix over every new route (200 vs 403); the token lands with its seeder entry + docs/05 rows.
- [ ] Audit completeness + rollback atomicity (a forced mid-resolution failure leaves the conflict open and zero correction rows).
- [ ] Full suite green on fresh PostgreSQL, Pint clean, route:list recorded. Committed AND pushed.

---

## Session 8.4: Client Runtime I — Offline App Shell + the Branch Cache

**Goal:** The offline console EXISTS and loads without the server: the service-worker app-shell precache (decision 2), the IndexedDB stores per docs/02 §5.4, cache hydration on login and replacement on pull (8.1's contract), the per-device/per-branch keying, the online/offline detection + indicator, and the structural/browser evidence plan. NO sale flow yet.

**Estimated time:** 4-5 hours

### Deliverables

**1. The app shell:** `resources/views/offline/pos.blade.php` (static Blade, the shared token CSS, NO Livewire — decision 1), the `/pos/offline` route (auth-guarded; a role wall — selling roles of physical branches), the `resources/js/offline.js` Vite entry importing `db.js` / `cache.js` / `sync.js` / `pos.js` / `sw-register.js`; `public/sw.js` with the `CACHE_VERSION` constant precaching exactly the shell + entry assets.

**2. The stores (`db.js`):** `catalog`, `prices`, `stock`, `customers`, `queue`, `meta` — keyed per device (`device_id` in LocalStorage, generated on first run) + branch; indexes per docs/06 §4.3 (barcode, product name/code, phone); a schema-version constant with a clean upgrade path (drop-and-rehydrate is acceptable — the cache is a projection, never a source of truth).

**3. Hydration + replacement (`cache.js`):** full hydration on login (docs/06 §4.2) and replace-on-pull from `sync.pull` (8.1's fixture contract is the integration test's oracle); the 15-minute periodic refresh when online; the cache-size note (docs/06 §4.1: ~6 MB/branch is comfortable).

**4. Offline detection + indicator:** the online/offline events drive the console's mode banner (WF-4 step 1); the indicator state is honest (network events are heuristic — the sync layer treats ANY failed request as offline-for-now; recorded).

**5. Evidence (rule 2 — browser, honestly labeled):** recorded round-trips — the shell loads with the server UNREACHABLE (the SW serves it), hydration populates the stores (counted records vs the pull payload), the periodic refresh fires, the indicator flips; the compile-and-lint structural guard over the JS/Blade (the 6.7 pattern: balanced syntax, no accidental Livewire directives, the fixture contract referenced by name); `npm run build` green; the build output size recorded.

### Acceptance criteria — Session 8.4
- [ ] The console loads and renders from the SW cache with the server unreachable (browser evidence recorded; the SW precache list covers every asset the shell references — proven by a manifest check in the evidence script).
- [ ] The stores hold exactly the pull payload's data after hydration (record-count + spot-value checks in the evidence script); replacement empties-then-fills (no merge drift).
- [ ] The device/branch keying proven (a second device/branch profile never sees another's cache — evidence + the code path's key derivation).
- [ ] The structural guard + `npm run build` green; Pest suite untouched-but-green (this session's PHP diff is routes + the role wall only).
- [ ] Full suite green on fresh PostgreSQL, Pint clean, route:list recorded. Committed AND pushed.

---

## Session 8.5: Client Runtime II — the Offline Sale Flow (WF-4)

**Goal:** WF-4 literally, from the cache: scan/lookup → cart → customer select/create → discount/payment validated against cached prices → client UUID → the complete sale record queued in IndexedDB → local receipt print → the offline-sold mark → the queue's shape EXACTLY the push contract (8.2's fixtures). NO sync yet (8.6 wires it).

**Estimated time:** 4-5 hours

### Deliverables

**1. The sale flow (`pos.js`)** per WF-4 steps 2-6: barcode scan / product search against the cached indexes (< 50 ms target — docs/06 §4.3, evidenced); garment add-to-cart from the stock snapshot with the local availability check (the offline-sold mark + a `queued` marker refuse same-device double-sells — decision 3's local convenience); customer select by phone / create-local (name optional per BRD §3.2); discount entry validated against cached minimum prices (UX-side — the server re-proves at push; decision 10); multi-method payment entry; completion → the client UUID (UUIDv4) → the FULL record queued (invoice fields, items, payments, customer) per docs/07 §3's request shape — the fixture payload is the schema; the local receipt rendered from the queued record and printed (decision 1).

**2. The queue contract guard:** the payload builder emits EXACTLY the fixture's fields — a structural check script parses the builder and asserts the field set (the 6.7 pattern adapted to JS); the fixture doubles as 8.2's Pest input (the two sides literally share the contract file).

**3. The queue UX:** the pending-sales list (count + the oldest item's age), the queued record's detail view, a manual "discard queued sale" with a mandatory reason (a local-only correction — it edits ONLY the local queue, never the server; the audit trail for discarded sales is the reason string stored in the local record, honestly recorded as local-only).

**4. Evidence (browser):** a full offline sale end to end recorded — scan, cart, customer, discount, payment, queue-write, receipt print preview, the offline-sold mark refusing a re-scan; the payload emitted by the builder byte-compared against the fixture.

### Acceptance criteria — Session 8.5
- [ ] WF-4's seven steps each evidenced (the recorded round-trip names the step it proves).
- [ ] The queued payload matches the fixture contract exactly (the structural guard green; the byte-compare evidence recorded).
- [ ] Same-device double-sell prevented by the local marks (evidenced); the mark is proven to be advisory only — 8.2's server re-proof is the authority (the fixture includes a deliberately-stale snapshot case 8.2's tests already cover).
- [ ] The receipt prints from local data with the invoice-equivalent fields (the queued record carries everything the printed page shows — evidenced).
- [ ] The structural guard + `npm run build` green. Committed AND pushed.

---

## Session 8.6: Client Runtime III — Sync UX + Cache Security

**Goal:** The queue drains safely and the cache dies on logout: auto-sync on reconnection + manual "Sync Now" (WF-5 step 1), per-sale outcome rendering (committed / partial_conflict / conflict / already_synced) with the pull-replace + queue-clear after success (WF-5 step 3), the seller-visible conflict state, and the cache-security set (clear-on-logout, per-device purge, the no-sensitive-data posture).

**Estimated time:** 3-4 hours

### Deliverables

**1. The sync layer (`sync.js`)** per WF-5 steps 1-3: the reconnect trigger (online event + a post-failure retry with backoff), the manual button, push-then-pull ordering, per-sale results rendered (the seller sees THEIR outcomes; a `conflict`/`partial_conflict` sale shows the plain-language reason set — no payload details for sellers), successful sales removed from the queue ONLY after the push response confirms (a crash mid-push loses nothing — the UUID retry returns `already_synced`), the pull replaces the cache after the push settles.

**2. Cache security (ADR-005's consequences, literally):** logout clears EVERY store + the token + the device's session residue BEFORE the redirect (the server logout — already revoking the token since 8.1 — is called first; a failed server call still purges locally, honestly noted); login re-keys the cache to the logging-in user's device+branch profile (a stale foreign cache is purged, never reused); the no-sensitive-data posture asserted by the structural guard scanning the pull-contract fields (8.1's byte-level sweep is the server half; this is the client half — the console's code cannot render a cost field it never received).

**3. The seller's conflict path:** a conflicted sale surfaces a "the admin will review this" state with the local record kept (read-only) until the admin's resolution lands — the seller's screen never blocks on an unresolved conflict (sales continue; the conflict is the ADMIN's work item).

**4. Evidence (browser):** the recorded round-trips — go offline → sell → come back online → the queue drains (the network tab / request log recorded), the outcomes render, the cache is replaced; logout mid-queue (the queue AND the cache die; the token dies); re-login → fresh hydration.

### Acceptance criteria — Session 8.6
- [ ] Auto + manual sync both evidenced; push-then-pull order held (WF-5 step 2 → step 3).
- [ ] Crash-safety: a push interrupted after the server committed but before the client cleared the queue re-syncs as `already_synced` with zero duplicates (evidenced via the retry path).
- [ ] Cache security: logout purges everything (the evidence script lists the stores before/after); re-login re-keys; no sensitive field ever reached the client (the structural guard + 8.1's sweep).
- [ ] The seller's conflict state renders without blocking selling (evidenced).
- [ ] The structural guard + `npm run build` green. Committed AND pushed.

---

## Session 8.7: Phase 8 Integration & Hardening

**Goal:** End-to-end proof of the whole Phase 8 vertical: pull → offline sale (the fixture payload) → push committed → pull reflects the sale; the conflict path (offline + online sale of the same garment) escalated and resolved through every disposition; idempotent double-push; the five-role API matrices over every sync route; audit completeness with rollback atomicity; the sensitive sweep; ADR-018 + the FY gates; the docs/06 budgets; the contention consolidation; the documentation closure.

**Estimated time:** 3-4 hours

### Prerequisites
- Sessions 8.1–8.6 complete.

### Deliverables

**1. `tests/Feature/Phase8IntegrationTest.php`** (the 6.9/7.9 pattern — describe blocks, the p8 helpers):
- The lifecycle E2E: pull the cache → "go offline" (simulate) → three offline sales via the fixture payloads (a clean one, a multi-garment one, one using a fresh offline customer) → reconnect → push: `committed`, `partial_conflict` (one garment sold online meanwhile), `committed` (the customer merged by phone) → every movement row `sale_offline` / available → sold, references exact; the cash legs posted per ADR-027; the three-way projection agreement after every step; the pull now reflects the sales (the snapshots updated).
- The conflict E2E: the same garment sold online and offline → the conflict row with the winning invoice reference → the admin resolves each disposition (`refund_offline_sale` with its correction movements; `treat_as_discrepancy` with zero movements; the COD-settled refusal named) → the originals byte-identical throughout.
- The idempotency E2E: the same UUID pushed twice (and a third time after a simulated retry) → one invoice, `already_synced` after the first.
- The FY gate: a `completed_at_local` in the closed FY → `fy_closed` conflict, nothing committed.
- The five-role API matrix over every sync route + auth route (200/403/401/422 per §3.5).
- Audit completeness (every Phase 8 verb with category + actor) + a forced mid-push failure leaving ZERO invoices/movements/conflicts/audit rows.
- The sensitive sweep over every pull payload and conflict view (777.77-style cost sentinels absent).
- ADR-018 (the conflict queue's today pin; the history any date); the FY gates; ZERO unaccounted cash rows (every cash leg traces to a committed sale's payment).
- docs/06: the 100-sale push budget, the pull payload's bounded query counts, the local-search budget evidence references.

**2. `tests/Concurrency/Phase8CrossModuleContentionTest.php`** — the consolidation: push vs POS vs transfer-reserve on one garment set; double-push of one UUID; push vs stock-count freeze of the branch (a frozen garment's offline sale conflicts `not_available` — the Phase 7 vocabulary meeting Phase 8); zero drift after every interleaving.

**3. Hygiene + docs closure:** Pint clean; the full suite green on fresh PostgreSQL (final numbers in the commit); `route:list` (the API + web additions recorded); `npm run build` green; `docs/11` Phase 8 → implementation complete; this tracker; `CURRENT-STATUS` phase board 8 → DONE, next actions → the Phase 9 planning gate (the re-deferred anchors restated: bulk clearance campaigns → Phase 9/10, stock alert RULES → Phase 9, the scheduled cash report email → Phase 9); ADR-036..038 cross-referenced from their code.

### Acceptance criteria — Session 8.7
- [ ] `Phase8IntegrationTest` green with every describe block listed in the commit message.
- [ ] `Phase8CrossModuleContentionTest` green (exactly-one-winner, named refusals, zero drift).
- [ ] Full suite green on fresh PostgreSQL (final numbers quoted), Pint clean, route:list + npm build recorded.
- [ ] Docs closure complete (roadmap, tracker, the re-deferred anchors restated, the ADR cross-refs).
- [ ] Committed AND pushed (`test(phase-8): integration & hardening — …`).

---

## Appendix A — Reference Documents

| Document | Use |
|---|---|
| `docs/04-inventory-workflow.md` WF-4 / WF-5 | The workflows this phase implements literally |
| `docs/02-architecture.md` §5 | The offline architecture (cache strategy, conflicts, storage, sync protocol) |
| `docs/01-business-requirements.md` §8.8 | The offline scope + conflict + cache rules |
| `docs/07-api-documentation.md` §3 | The sync endpoint contracts (payloads, statuses, rate limits) |
| `docs/03-database-design.md` §6.3 (optimistic concurrency), :449 (the movement vocabulary), §3.20 (amended by 8.3) | The schema + the idempotency design |
| `docs/05-security-design.md` §3.5/§4 | The permission matrix (amended by 8.1's API note + 8.3's token) |
| `docs/06-performance-strategy.md` §4 | The cache budgets, refresh strategy, search targets, monitoring |
| `docs/10-architecture-decisions.md` ADR-005 / ADR-007 / ADR-018 / ADR-020 / ADR-021 / ADR-025 / ADR-027 + the new Phase 8 ADRs (036+) | The decisions this phase implements and extends |
| `docs/11-development-roadmap.md` §Phase 8 | The phase definition + the mandatory movement-type rule |
| `docs/16-phase-3-remaining-risks-remediation-plan.md` :118 | The registry-carry-forward row this phase closes |
| `docs/21-dependency-audit-notes.md` | The Sanctum dependency note (8.1) |
| `docs/25`/`docs/26` (Phase 7) | The session/gate pattern this phase follows |
| `tests/Feature/StockCount/MovementRegistryTest.php`, `tests/Feature/Inventory/InventoryMovementValidationTest.php` | The registry pins 8.1 updates |

## Appendix B — Open Points Carried Into Implementation

- **B.1 — The Sanctum token's storage on the device.** The offline queue must survive browser restarts, and so must the ability to sync on the next open → the token lands in LocalStorage (persistent). That is the XSS-sensitive choice; mitigations: zero third-party JS in the console, a strict CSP on the offline shell, and the token's scope being exactly the sync API. The gate confirms the trade-off IN WRITING (docs/05 owner review invited); sessionStorage (purged on browser close) would break the auto-sync-on-reopen case and is REJECTED unless the owner says otherwise.
- **B.2 — The payload contract's strictness.** The controller validates field-by-field, but there is no formal schema-validation layer (no JSON-Schema dependency). The fixture + field rules are the contract. If implementation discovers ambiguous-shape bugs, the fix is a stricter controller rule set FIRST (never a new dependency without the gate).
- **B.3 — Delta pull (`last_sync_at`).** The contract carries the parameter; the plan ships full-replace ONLY (a ~6 MB pull fits any branch connection — docs/06 §4.1). Delta mode is a measured-decision optimization (docs/16 R4's spirit: never speculatively); if a real deployment shows pull pain, it is a Phase 10 hardening item, anchored in the roadmap.
- **B.4 — Commit order vs local order.** When the same garment sells on two offline devices (or offline + online), the LEDGER's winner is the server commit order; the admin's WF-5 step 4b review uses the local timestamps as evidence. The conflict row records both; the plan adds no "happened-first" inference — the human decides (the fraud rule).
- **B.5 — The 15-minute periodic refresh's server load.** N devices × 4 pulls/hour of ~6 MB. docs/06's monitoring (§:381-382) watches queue depth and conflicts; add pull latency to the watch list in 8.7's docs closure; the Phase 10 capacity review owns the number.
- **B.6 — The sw.js update path.** `CACHE_VERSION` is bumped by the deploy; a stale worker serves the old shell until the next online visit re-pre caches. The honest limitation (an open tab during a deploy keeps the old shell) is recorded; a background-update check lands in 8.4's SW if it stays under ~20 lines — otherwise Phase 10.
- **B.7 — Discarded queued sales.** The local-only discard (8.5) leaves no server trace BY DESIGN (nothing was ever committed); the reason string lives in the local record only. If the owner wants a server-side discard audit, it is a small 8.6 addition — flagged for the gate, not silently dropped.
