# Architecture Decision Records
## Nondon — Multi-Branch Women's Dress Retail & Wholesale ERP

**Project:** Nondon
**Version:** 1.0
**Date:** 24 November 2026
**Status:** Design document — pending approval

---

## 1. Purpose

This document records the key architectural decisions made during the design of the Nondon ERP system. Each Architecture Decision Record (ADR) captures the context, decision, rationale, and consequences of a significant choice.

ADR format:
- **ID:** ADR-NNN
- **Title:** Brief description
- **Status:** Proposed / Accepted / Superseded
- **Date:** When decided
- **Context:** Why this decision was needed
- **Decision:** What was decided
- **Rationale:** Why this option was chosen
- **Consequences:** Impact of the decision

---

## ADR-001: Laravel Modular Monolith Architecture

**Status:** Accepted
**Date:** November 2026

### Context
The system is a multi-branch retail ERP with complex business logic (purchasing, inventory, sales, transfers, returns, cash management, reporting). The business operates 3-5 branches initially with 1-10 concurrent users, but must scale to 100+ branches and millions of transactions.

Options considered:
1. Microservices architecture.
2. Single monolithic Laravel application (no internal structure).
3. Laravel modular monolith with internal module boundaries.

### Decision
Adopt **Laravel modular monolith** architecture. A single deployable Laravel application with clear internal module boundaries (Identity, Catalog, Purchasing, Inventory, Sales, Transfers, Returns, Cash, etc.).

### Rationale
- Microservices add operational complexity (deployment, monitoring, distributed transactions) not justified at 1-10 concurrent users.
- A plain monolith without module boundaries leads to tangled code as the business logic grows.
- A modular monolith provides domain separation, testability, and clear ownership while remaining a single deployable unit.
- If a module later requires independent scaling (e.g., reporting), it can be extracted to a service without redesigning the core.
- The team is likely small initially; a modular monolith is easier to develop and maintain than distributed services.

### Consequences
- Single deployment artifact.
- Shared database (PostgreSQL) — no distributed transaction complexity.
- Module boundaries must be enforced by convention (service interfaces, not direct cross-module model access).
- Future extraction to microservices is possible but requires refactoring module communication.

---

## ADR-002: PostgreSQL as Primary Database

**Status:** Accepted
**Date:** November 2026

### Context
The system requires a relational database with strong consistency, transactional integrity, row-level locking, partitioning, and constraints for financial and inventory data.

Options considered:
1. MySQL 8.0+.
2. PostgreSQL 15+.
3. SQLite (for development only).

### Decision
Use **PostgreSQL 15+** as the primary database for both development and production.

### Rationale
- Superior concurrency handling with MVCC.
- Better partitioning support (declarative partitioning, partition pruning).
- Stronger constraint enforcement (CHECK constraints, exclusion constraints).
- JSONB support for flexible configuration data.
- Better performance for complex queries and aggregations.
- Generated columns support (for discrepancy calculations).
- Array types (for missing_garment_ids in transfer discrepancies).
- Client preference (specified in BRD).
- Open source, no licensing cost.

### Consequences
- All migrations must be PostgreSQL-compatible (no MySQL-specific syntax).
- Development environment must use PostgreSQL (not SQLite) for integration tests to match production.
- Backup tooling uses pg_dump.

---

## ADR-003: Garment-Level Inventory Tracking with Permanent Barcode + Fiscal-Year Serial

**Status:** Accepted
**Date:** November 2026

### Context
The client's business requires tracking every physical garment individually. Garments receive a fiscal-year serial (e.g., 25-00001) that restarts each July. Unsold stock carries forward to the next fiscal year with its original identity.

### Decision
Implement **three-tier garment identity**:
1. **Internal garment ID** (UUID) — immutable, globally unique, never reused.
2. **Permanent barcode** — system-generated, globally unique, never reused, independent of fiscal year.
3. **Fiscal-year serial** — format `YY-NNNNN` (e.g., 25-00001), global sequence per fiscal year, restarts each July.

### Rationale
- The fiscal-year serial provides human-readable tracking and indicates approximate receipt volume.
- The permanent barcode ensures uniqueness across fiscal years (since serials repeat).
- The internal UUID provides a stable system identifier for relationships and references.
- Global sequence per fiscal year (not per-product) matches the client's numbering convention.
- The serial format `YY-NNNNN` allows up to 99,999 garments per fiscal year (extendable to 6 digits if needed).

### Consequences
- Unique constraint on `(fiscal_year_id, fiscal_year_serial)`.
- Unique constraint on `barcode`.
- Serial generation requires advisory locking to prevent duplicates under concurrent receipt.
- Carry-forward to new fiscal year does NOT change garment identity.
- Barcode labels must be printed at goods receipt and physically attached.

---

## ADR-004: Append-Only Inventory Movement Ledger with Current-Stock Projection

**Status:** Accepted
**Date:** November 2026

### Context
Inventory movements grow to millions of rows over years. Routine stock queries (POS lookup, availability checks) must be fast (< 200ms). Scanning the full movement ledger for every query is not viable.

### Decision
Implement **dual-layer inventory data model**:
1. **`inventory_movements` table** — append-only ledger. Every stock change creates a new row. Never UPDATE or DELETE.
2. **`garment_current_stock` table** — denormalized projection. One row per garment with current status, branch, and location.

### Rationale
- Append-only ledger provides complete audit trail and history.
- Projection table enables fast queries without scanning the ledger.
- Projection is maintained transactionally alongside the ledger (same DB transaction).
- Periodic reconciliation job verifies projection against the ledger and flags drift.
- Corrects through new movement records, never overwrites.

### Consequences
- Every stock-changing service method must update both tables in one transaction.
- Reconciliation job must run periodically to detect drift.
- Additional storage for the projection table (one row per garment).
- Report queries use summary tables, not the raw ledger.

---

## ADR-005: Offline POS with Local Cache and Sync-Based Conflict Resolution

**Status:** Accepted
**Date:** November 2026

### Context
Branches may experience internet outages. POS must continue operating during outages. The system cannot require constant internet for sales.

### Decision
Implement **offline POS mode**:
- POS devices use browser IndexedDB/LocalStorage to cache product catalog, prices, stock snapshot, and customer phone index.
- Offline sales are stored locally with a client-generated UUID.
- On reconnection, sales are pushed to the server via sync API.
- Server processes each sale with garment availability check (server-side, not trusted from client).
- Conflicts (garment already sold) are flagged for admin resolution.
- Sync is idempotent (UUID deduplication).

### Rationale
- Offline mode ensures business continuity during internet outages.
- Client UUID ensures idempotency (no duplicate sales on retry).
- Server-side availability check prevents trusting stale client data.
- Conflict detection ensures data integrity; admin resolves conflicts case-by-case.

### Consequences
- Offline mode supports sales and customer lookup only (no transfers, returns, or adjustments offline).
- Stock snapshot may be stale; conflicts are possible and must be resolved.
- Browser storage limits (~50MB) are sufficient for per-branch cache.
- Cache must be cleared on logout for security.
- No sensitive data (purchase cost, supplier info) in local cache.

---

## ADR-006: Transfer-Based Online Order Fulfillment (No Reservation-at-Source)

**Status:** Accepted
**Date:** November 2026

### Context
Online orders need garments from physical branches. The original design considered reserving garments at the source branch and dispatching directly to the courier. The client clarified that the online channel receives garments via transfer, then dispatches to the customer.

### Decision
Online orders use **transfer-based fulfillment**:
1. Online staff confirms order.
2. System creates transfer request(s) from source branch(es) to the online channel.
3. Transfer request implicitly reserves garments at the source branch.
4. Source branch approves and dispatches.
5. Online channel receives garments.
6. Online staff dispatches to customer via courier.

### Rationale
- The online channel acts as a transient stock-holding branch-equivalent.
- Transfer-based flow is consistent with the physical branch transfer workflow.
- The online channel has its own cash account and stock location.
- Simplifies the model: online is "just another branch" for stock and cash purposes.
- Returns route back through the online channel to the original physical branch.

### Consequences
- Online channel has a stock location (transient).
- Multi-branch sourcing creates multiple transfer requests per order.
- Order status is composite (all items must be received before courier dispatch).
- Returns involve transferring garments back to the original physical branch.

---

## ADR-007: Five-Role RBAC with Role Switching

**Status:** Accepted
**Date:** November 2026

### Context
The system needs role-based access control with clear permission boundaries. Originally 8 roles were proposed. The client simplified to 5 roles and specified that all roles can sell (supervision is an additional layer, not a replacement).

### Decision
Implement **5 roles**:
1. Main Branch Admin
2. Branch Supervisor
3. Salesperson
4. Online Sales Team
5. Online Sales Supervisor

Multi-role employees **switch between roles** in the UI. The active role determines the permission scope.

### Rationale
- Eliminated Cashier (merged into Salesperson — same person does both).
- Eliminated Stock Manager (merged into Supervisor).
- Eliminated Inspection Staff (branch-level by Supervisor, supplier-return by Admin).
- All roles can sell — supervision/admin is an additional permission set, not a separate non-selling role.
- Role switching (not union) ensures the user operates in a clear scope at any time.

### Consequences
- UI needs a role-switcher component.
- Authorization checks use the active role, not the union of assigned roles.
- Branch scope and sensitive-data restrictions always apply regardless of active role.
- Simpler permission matrix and UI.

---

## ADR-008: No Automatic Reservation Expiry — Manual Release Only

**Status:** Accepted
**Date:** November 2026

### Context
Online order reservations were originally designed with automatic expiry durations. The client clarified that expiry is a manual decision based on customer commitment, not a fixed time window.

### Decision
**No automatic reservation expiry.** Reservations are released:
- When the transfer is received at the online channel (garment moves to online stock).
- When the transfer/order is cancelled.
- Manually by authorized staff (Online Supervisor, Main Admin).

The system displays current reservation counts per branch for management visibility.

### Rationale
- Expiry duration depends on the commitment made to each customer (variable).
- Automatic expiry could release a garment that a customer is expecting, causing service failures.
- Manual release gives staff control over customer commitments.
- Reservation count display provides visibility without automatic action.

### Consequences
- No scheduled job to auto-release reservations.
- Staff must actively manage reservations.
- Reservation count view is needed in the UI.
- Risk of forgotten reservations (mitigated by count display and supervisor oversight).

---

## ADR-009: Manual Cash Discrepancy Resolution by Admin Only

**Status:** Accepted
**Date:** November 2026

### Context
Cash discrepancies occur at daily closing (counted vs expected). The original design had supervisors investigate and propose findings. The client clarified that supervisors only record the factual count and difference; admin handles all investigation and resolution.

### Decision
**Supervisor records factual count/difference; admin investigates and resolves.**
- Supervisor performs daily closing, enters counted cash.
- System records the difference (generated column).
- Supervisor's responsibility ends at recording.
- Admin investigates all discrepancies and records resolution.
- No automatic salary deduction.

### Rationale
- Separation of duties: supervisor reports, admin resolves.
- Prevents supervisor from covering up their own discrepancies.
- Admin has full visibility and authority for investigation.
- No automatic salary deduction protects employee rights (findings may be counting errors, not theft).

### Consequences
- Admin must review discrepancies daily.
- Discrepancy queue is part of admin dashboard.
- Original records are immutable; resolution is a separate audit entry.

---

## ADR-010: No Tax Line on Invoice (Pending Legal Review)

**Status:** Accepted (pending legal/compliance review)
**Date:** November 2026

### Context
The client requested no tax/VAT line on customer-facing invoices. This may conflict with Bangladesh VAT law requirements.

### Decision
**No tax/VAT line on customer-facing invoice.** Subject to legal/compliance review before go-live.

### Rationale
- Client business decision.
- Simplifies invoice format.
- Client is responsible for tax compliance.

### Consequences
- Invoice template does not include tax breakdown.
- Legal review must confirm compliance with Bangladesh VAT and SD Act 2012.
- If non-compliant, invoice template must be updated before go-live.
- Does not affect internal financial tracking (which records all transactions regardless).

---

## ADR-011: Courier as Free-Text Notes (No Master Data or API Integration)

**Status:** Accepted
**Date:** November 2026

### Context
The system needs to track courier information for online orders. Originally, courier companies were to be pre-configured master data with potential API integration. The client decided not to formalize couriers initially.

### Decision
**Courier name and tracking number are free-text notes on the order.** No courier master data, no API integration in the initial release.

### Rationale
- Courier selection is flexible and may change frequently.
- No dependency on specific courier APIs.
- Simpler data model.
- COD reconciliation is done manually by the Online Supervisor against order records.

### Consequences
- No courier master table.
- `courier_name` and `courier_tracking_number` are free-text fields on `online_orders`.
- COD reconciliation matches by order ID or tracking text, not by courier reference.
- Future courier API integration would require adding a courier master table.

---

## ADR-012: Weekly On-Server Backup (with Daily Offsite Recommended)

**Status:** Accepted (with recommendation for review)
**Date:** November 2026

### Context
The system needs backup and disaster recovery. The client specified weekly backup stored on the server.

### Decision
**Weekly automatic backup stored on the server.** Recommendation: daily backup with offsite copy for retail business continuity.

### Rationale
- Client decision: weekly on-server backup.
- Recommendation: daily offsite backup for a retail business with daily cash transactions (up to 6 days data loss risk with weekly on-server backup).
- PostgreSQL WAL archiving recommended for point-in-time recovery.

### Consequences
- Weekly `pg_dump` backup to server storage.
- 4-week retention (4 backup files).
- Risk: up to 6 days data loss if server fails mid-week.
- Risk: backup lost if server fails (no offsite copy initially).
- Recommendation flagged for security review and client reconsideration.

---

## ADR-013: No Auto-Logout (Pending Security Review)

**Status:** Accepted (pending security review)
**Date:** November 2026

### Context
The client requested no automatic inactivity logout. Employees remain logged in until manual logout. This creates a risk on shared POS devices.

### Decision
**No automatic inactivity logout.** Subject to security review, especially for shared devices.

### Rationale
- Client decision: employees should not be logged out during active work.
- POS workflow may have gaps between sales; auto-logout would be disruptive.
- Manual logout is the user's responsibility.

### Consequences
- Session persists until manual logout.
- Risk on shared devices: User A walks away, User B uses the system under A's identity.
- Mitigation recommendations:
  - Step-up authentication for sensitive operations (cash handover, closing, returns).
  - Prominent "switch user" button.
  - Physical device assignment to individuals.
- Must be reviewed before go-live, especially for branches with shared POS devices.

---

## ADR-014: Single Selling Price for Retail and Wholesale (No Tiered Pricing)

**Status:** Accepted
**Date:** November 2026

### Context
The system supports both retail and wholesale sales. Originally, separate wholesale pricing or quantity-based tiers were considered.

### Decision
**Single standard selling price for both retail and wholesale.** Sale type (retail/wholesale) is recorded for reporting but does not affect pricing. No tiered or quantity-based pricing.

### Rationale
- Simplifies pricing management.
- Client's current business model uses the same price for both channels.
- Wholesale vs retail distinction is for reporting only.
- Can be extended in the future if the business needs separate pricing.

### Consequences
- One standard price and one minimum price per product (or product-size).
- No wholesale price list or quantity tiers.
- Sale type is a tag on the invoice, not a pricing determinant.
- Future extension would require adding a wholesale price field or price list.

---

## ADR-015: Blade + Livewire Frontend (Not SPA)

**Status:** Accepted
**Date:** November 2026

### Context
The system needs a responsive, interactive UI for POS, inventory management, and reporting. Options considered: Single Page Application (Vue/React), server-rendered Blade + Livewire, or Inertia.js with Vue.

### Decision
Use **Blade + Livewire** for the frontend. Server-rendered with Livewire for interactivity. Tailwind CSS for styling. Alpine.js for lightweight client-side interactions.

### Rationale
- Livewire provides reactive UI without a separate JavaScript SPA.
- Server-rendered pages are simpler to develop and maintain for a small team.
- No need for a separate API-first architecture for the internal UI.
- Tailwind CSS provides utility-first styling with small production footprint.
- Offline POS uses a dedicated sync API; the main UI does not need to work offline.
- Faster development cycle than a full SPA.

### Consequences
- All UI interactions go through Livewire (server round-trip for most actions).
- Offline POS is a separate concern (browser-based cache, not Livewire).
- No separate frontend build pipeline for a SPA.
- Future mobile app would use the REST API.

---

## ADR-016: Database Queue Driver Initially (Redis Later)

**Status:** Accepted
**Date:** November 2026

### Context
The system needs background job processing for scheduled reports, summary table updates, alert detection, and email sending. Redis is the recommended queue driver for Laravel but adds an infrastructure dependency.

### Decision
Use **database queue driver initially.** Switch to Redis when queue volume grows or multiple workers are needed.

### Rationale
- Reduces infrastructure dependencies on day one (no Redis server required).
- Database queue is sufficient for the initial 1-10 concurrent users.
- Migration to Redis is a configuration change, not a code change.
- Redis can be introduced when queue depth becomes a bottleneck.

### Consequences
- Jobs stored in the database (slightly slower than Redis).
- Single worker process initially (Supervisor).
- When switching to Redis: update `.env` `QUEUE_CONNECTION=redis`, install Redis, restart workers.

---

## ADR-017: Spatie Laravel Permission for RBAC

**Status:** Accepted
**Date:** November 2026

### Context
The system needs role-based access control with roles, permissions, and the ability to customize per-user permission overrides.

### Decision
Use **Spatie Laravel Permission** package for role and permission management, extended with custom logic for branch scoping and role switching.

### Rationale
- Well-maintained, widely-used package in the Laravel ecosystem.
- Provides roles, permissions, and role-permission assignment out of the box.
- Supports direct user-permission grants (for custom overrides).
- We extend it with:
  - Branch scoping (global scope on branch-sensitive models).
  - Active role concept (for multi-role users with role switching).
  - Sensitive data restrictions (independent of role permissions).

### Consequences
- Roles and permissions stored in dedicated tables (managed by the package).
- Custom middleware for active role enforcement.
- Custom global scope for branch filtering.
- Custom logic for sensitive column hiding.

---

## ADR-018: Search vs. Report Boundary for Date Restrictions

**Status:** Accepted
**Date:** November 2026

### Context
Non-admin roles are restricted to "today only" for aggregate reports. However, they need to look up historical transactions for operational purposes (e.g., verifying an original sale for a return processed days later).

### Decision
Implement a clear **search vs. report boundary**:
- **Transactional search** (single-record lookup by name, phone, invoice number, barcode, or serial): allowed any date for all roles.
- **Aggregate/date-wise reports** (daily totals, cashbook, salesperson performance, customer lists): today-only for non-admin roles.

### Rationale
- Salespersons and supervisors need to process returns for sales from prior days (within the 7-day return window).
- Searching for a specific customer or invoice is operational, not analytical.
- Aggregate reports reveal business performance patterns, which are restricted.
- The boundary is clear: single-record lookup = any date; aggregate analysis = today only.

### Consequences
- Search endpoints accept any date but return single records (or limited results).
- Report endpoints enforce today-only for non-admin roles.
- UI clearly separates search (always available) from reports (restricted).
- Audit logs track all searches (for visibility into who looked up what).

## ADR-019: Barcode Generation Library — picqer/php-barcode-generator

**Status:** Accepted
**Date:** November 2026

### Context
Phase 2 requires rendering Code 128 barcode images for garment labels (WF-2). The system generates barcodes during goods receiving (`NND-{serial}`, e.g. `NND-25-00001`) and must print them as physical labels on thermal printers (Xprinter XP-420B, G-Printer GP-3120TUC, Rongta RP400H) via the browser print dialog. A PHP library is needed to render the barcode symbol itself; the print transport (browser CSS `@page` directives) is a separate decision implemented in Session 2.7.

### Decision
Use `picqer/php-barcode-generator` (Composer package `picqer/php-barcode-generator`, MIT/LGPL-3.0) for Code 128 barcode rendering. Labels render as **base64-encoded SVG** — not PNG — and are embedded inline via `data:image/svg+xml;base64,` URIs. Quiet zones of 10 modules (Code 128 minimum: 10x the narrowest bar) are injected on both sides of every symbol.

*Note: the Phase 2 session plan referred to this library as "picqer/php-barcode"; the correct Composer package name is `picqer/php-barcode-generator`. Decision recorded as ADR-019 because ADR-018 (Search vs. Report Boundary) was already assigned.*

### Rationale
- Lightweight, no bloated dependencies; purpose-built for 1D barcodes including Code 128 with automatic code-set switching.
- SVG output is vector: labels scale crisply to any thermal-printer DPI through the browser print dialog without pixelation, and rendering requires no GD image extension on the server.
- Deterministic output (no timestamps/ids in the SVG) makes rendering testable.
- The library's `Barcode`/`BarcodeBar` value objects let us inject quiet-zone bars cleanly, satisfying scanner boundary requirements.

### Consequences
- `LabelPrintingService` wraps the library; symbology is configurable via `barcode.barcode_symbology` (default CODE128) but only Code 128 is implemented in Phase 2.
- Barcode images live only in generated HTML/print output — nothing is stored on disk, keeping the system stateless for labels.
- If a future printer requires raster output (ESC/POS direct transport), a PNG renderer from the same library can be added behind the same service interface.

---

## ADR-020: Garment Row Locking Convention — Single Sanctioned Mutation Path

**Status:** Accepted
**Date:** November 2026
**Session:** Remediation R1 (docs/16) — triggered by the Phase 3.12 hardening and the project owner's requirement that *SaleService and TransferService follow one garment row-locking convention and no writer can bypass it*.

### Context

A garment's state (`garments.current_status`, `current_branch_id`, `current_location_id`, and the mirrored `garment_current_stock` projection row) is contended by multiple concurrent writers: POS sales (SaleService), inter-branch transfer reservations/dispatches/receiving (TransferService), and — from Phase 4 — online order reservations. Phase 3.12 proved the core primitive with real PostgreSQL contention tests: `SELECT … FOR UPDATE` row locks + in-lock re-validation, with multi-garment sets locked in ascending id order to make deadlocks structurally impossible.

That primitive was, however, only a convention in two services. The `Garment` model still exposed seven public mutators inherited from Phase 1 (`reserve()`, `releaseReservation()`, `markSold()`, `markDamaged()`, `markMissing()`, `markInTransit()`, `relocate()`), each of which updated the status and projection directly — no movement ledger row, no audit entry, and no lock. They had zero callers (the real workflows all go through the services), but every future session — including Phase 4's online reservations — was one careless `$garment->reserve(...)` away from silently corrupting the ledger and dodging every lock.

### Decision

1. **Single sanctioned mutation path.** Garment state is mutated EXCLUSIVELY by `InventoryMovementService::record()`, which atomically writes the append-only movement ledger, updates the garment, syncs the projection, and emits the audit event — all inside the CALLER's transaction. Creation of new garments (`GarmentIdentityService`, initial `available` state) is the only unlocked write, because the rows do not exist yet and cannot be contended.
2. **Caller locking obligation.** Every caller of `record()` MUST, inside its own DB transaction, first acquire `SELECT … FOR UPDATE` on every garment row it is about to mutate, and MUST lock multi-garment sets in ascending `garments.id` order. `record()` itself never locks — it runs inside the caller's lock. This is already the implemented behaviour of `SaleService` and `TransferService` (Session 3.12.1); this ADR makes it binding rather than incidental.
3. **In-lock re-validation.** Availability/saleability checks MUST be repeated AFTER the lock is acquired, against the locked (committed) row — a pre-check outside the transaction is an optimization for clear error messages, never authoritative.
4. **No bypass methods.** The legacy model mutators are deleted (not deprecated — deprecation keeps the trap armed). The `Garment` model exposes state READS and query scopes only. A mechanical guard test (`tests/Unit/Architecture/GarmentWriterGuardTest.php`) fails the suite if any code outside the allow-list (`InventoryMovementService`, `GarmentIdentityService`, `StockProjectionService` for projection-only utilities) attempts a garment-state write, or if the `Garment` model ever regains a status mutator.
5. **Reservation ownership.** Reservation identity is carried by `garment_current_stock.reservation_reference_type/id` — a workflow may only dispatch/release/fulfil a reservation that ITS OWN reference still holds. Phase 4 online orders participate on exactly these terms.

### Rationale

- Row locks are the only mechanism PostgreSQL offers that serializes concurrent writers on the SAME row; optimistic retries would explode the POS code paths.
- A convention enforced only by review discipline erodes across sessions; a failing test cannot be argued with.
- Ascending-id lock ordering removes the sale-vs-transfer deadlock class entirely (proven by the 3.12 concurrency suite).
- Deleting dead-but-dangerous code is cheaper and safer than fencing it.

### Consequences

- Phase 4 (online orders) and Phases 5–8 must route every garment-state change through `record()` under the caller-lock rule; the guard test makes this the path of least resistance.
- Projection-only writers outside the movement path (`StockProjectionService`, used for rebuild/repair utilities) remain allow-listed but cannot change garment state; the R3 projection/ledger/browser consistency test (docs/16) detects projection drift.
- The guard test's allow-list is deliberate friction: adding a new garment-state writer REQUIRES updating the allow-list, which makes the decision visible in review.

---

## ADR-021: Online Order Confirmation — Orchestrated Transfer Creation (Authorization Delegation + Post-Commit Event Orchestration)

**Status:** Accepted
**Date:** November 2026
**Session:** Phase 4.2 (docs/17) — online order confirmation & multi-branch sourcing core.

### Context

WF-8 step 3 (order confirmation) is the riskiest transaction of Phase 4: for an N-item order it must reserve up to N garments across up to N source branches, atomically, while POS sales and physical transfers race for the same garments. Phase 3 already owns the reservation engine — `TransferService::createRequest()` — with its ADR-020 lock hierarchy, post-lock re-validation, `transfer_request`-referenced reservations (ADR-006) and inside-the-transaction audit. The docs/17 §3.6 decision 1 therefore mandates confirmation to create its transfer requests THROUGH the engine, inside ONE outer transaction (the engine's own `DB::transaction` becomes a savepoint), never beside it.

Two integration frictions surfaced the moment that mandate met the Phase 1 permission model:

1. **Authorization.** Online staff (`online_team`, `online_supervisor`) hold `online.order.confirm` but deliberately NO `transfer.request.create` permission, and they are assigned to the online channel branch — not to the physical branches they source from (docs/17 §3.5 gives them `inventory.view.all_branches` for sourcing). The engine's policy check (`create` on `TransferRequestPolicy` + source-branch scope) would therefore reject every confirmation for exactly the staff who are supposed to perform it. Granting them `transfer.request.create` instead would widen the attack surface: they could create arbitrary physical-branch transfers through the generic transfer UI — a right the permission matrix never intended them to have.
2. **Domain-event discipline.** The engine fires `TransferRequested` after its own transaction block. Standalone, that is the commit boundary — correct (docs/14 §3.12.6). Nested inside the confirmation's outer transaction, that boundary is a SAVEPOINT release: the event would dispatch listeners against uncommitted state, and an outer rollback (a later item failing) would leave listeners having observed transfers that never existed. Making the event implement `ShouldDispatchAfterCommit` was considered and rejected: under the test suite's RefreshDatabase transactions the deferred dispatch never fires, silently breaking existing `assertDispatched` semantics rather than strengthening them.

### Decision

1. **Authorization delegation.** `TransferService::createRequest()` gains an explicit `systemInitiated` parameter (default `false`). When `true`, the engine skips its policy/branch-scope check — the orchestrating flow has already authorized the COMPOSITE business action at its own level (`OnlineOrderService::confirmOrder` enforces `OnlineOrderPolicy::confirm` = `online.order.confirm`). Validation, locking and audit inside the engine are NEVER skipped. The flag is documented as reserved for orchestrated flows; today exactly one caller uses it.
2. **Post-commit event orchestration.** `createRequest()` gains an explicit `fireDomainEvent` parameter (default `true`). The orchestrator passes `false`, collects the created requests, and after its OUTER commit re-fires one `TransferRequested` per request, followed by the new `OnlineOrderConfirmed` event. Domain events therefore always observe committed state, and a rolled-back confirmation dispatches nothing — proven by tests (savepoint rollback test asserts zero `TransferRequested`/`OnlineOrderConfirmed` dispatches plus zero audit rows).
3. **Confirm-side lock discipline (extends ADR-020).** `confirmOrder()` first pre-selects garment/branch per item on committed data (fast-fail with per-item product/size messages), then — inside its one transaction — locks the ORDER row and re-verifies `pending_confirmation` (the double-confirm serialization point), and finally locks its garments ONE per item in ASCENDING garment-id order (regardless of item order), re-validating availability + branch under each lock before reserving through the engine. Ascending order across the whole multi-item confirmation is what keeps confirmations deadlock-free against SaleService/TransferService writers, which use the same ordering.
4. **Availability is never trusted from a read.** The creation-time `source_branch_id` recommendation is a UI aid only; confirmation re-resolves live reality (lowest branch id with stock, highest garment id within it) and overwrites the stored recommendation with the branch actually sourced. Override (`garment_id` pin) is validated for product/size membership pre-transaction; its availability verdict happens under the row lock like every other path.
5. **Reverse linkage.** Each confirmation-created transfer request stores `transfer_requests.online_order_id` (FK landed in Session 4.1) alongside the item's forward `online_order_items.transfer_request_id` link, so Session 4.5's sync listeners can resolve the order FROM a transfer without a table scan.

### Rationale

- Delegating authorization at the composite-action level preserves least privilege exactly: online staff can reserve garments ONLY by confirming an order, with the order's own state machine and audit trail around the act.
- Explicit caller-controlled event firing keeps Phase 3 semantics byte-for-byte unchanged for every existing caller (defaults), avoids framework afterCommit semantics that the test transaction layer cannot observe, and makes the orchestrator's commit boundary — the only boundary listeners care about — the one that fires events.
- Savepoint semantics give the outer transaction true all-or-nothing behavior for free: the engine's partial writes (transfer row, items, reservation movements, engine audit) roll back with the outer transaction, proven with a REAL mid-transaction failure after a full reservation (mocked number-service failure convention from Session 4.1) and under genuine two-connection contention.

### Consequences

- Future orchestrators that nest `createRequest()` inside their own transaction MUST follow the same two-parameter contract (`systemInitiated` only with their own authorization proof, `fireDomainEvent = false` + post-commit re-fire); the engine docblocks carry the contract.
- Phase 3 callers are untouched: all existing tests pass with the defaults, and the standalone path still fires `TransferRequested` exactly after its own commit.
- The confirm-side lock order (order row → garments ascending) is a strict superset of the ADR-020 hierarchy; no other writer locks an order row then garments in descending order, so the deadlock-free property holds compositionally.
- The `confirmed` order status is an in-transaction transient only (written under the lock, superseded by `transfers_pending` in the same transaction); observers always see `transfers_pending` after a successful confirm — the enum value remains reserved for future flows.

---

## ADR-022: Transfer→Order Status Sync — Event-Driven One-Way Mirror, Band-Gated, with the Shortage Cancellation Path

**Status:** Accepted
**Date:** November 2026
**Session:** Phase 4.5 (docs/17) — transfer tracking & online-channel receiving sync.

### Context

Session 4.2 confirmed orders into per-item transfer requests (ADR-021) but left the item/order statuses at `transfer_requested`/`transfers_pending`: the WF-8 gate could not advance, because nothing linked the transfer lifecycle back to the order. The Phase 3 events `TransferDispatched`/`TransferReceived` already fire AFTER their transactions commit, so the missing piece was a mirror: on each event, move the linked items' statuses and the composite order status — without ever letting a mirror write become an unsanctioned status writer, and without breaking the Session 4.3 cancellation matrix.

Four design tensions had to be resolved before any listener could exist:

1. **Who owns the rules.** Listeners that contain state logic become a second write path that no guard test can reason about. Every rule must live in `OnlineOrderService`, with the listeners thin (catch-and-log, the audit-listener convention) so a failed sync can never corrupt a committed transfer operation.
2. **What the mirror may touch.** A naive "sync the order" listener could resurrect a cancelled order or advance one that is already with the courier. The mirror needs an explicit BAND (`transfers_pending`/`transfers_dispatched`) beyond which it is a no-op, one-way item transitions (only FROM the lower status), and a composite re-derivation that never moves the order backward or out of the band.
3. **Shortage at online receiving (WF-7).** A discrepancy receive leaves the missing garment's item at `transfer_dispatched` forever — under the Session 4.3 matrix that would pin the order at `transfers_dispatched` permanently, with "cancel" rejected by the very state the shortage produced. docs/17 §3.6 decision 9 names "cancel the order" as the documented resolution path, which REQUIRES the state alone to stop hard-blocking: per-item reality (a genuinely in-transit or received garment) must decide, named-item messages unchanged.
4. **Audit and event surface.** Each trigger is already audited authoritatively by the transfer module (`transfer.dispatch`/`transfer.receive`), and every order-status change the mirror makes emits the model trait's `online_order.update` audit row inside the sync's own transaction — a dedicated `online_order.transfer_sync` action would triple-log one business fact. Likewise, `transfers_received` is fully derivable from item states; a new domain event would be redundant surface.

### Decision

1. **Event-driven thin listeners, one service.** `SyncOrderItemsOnTransferDispatched`/`SyncOrderItemsOnTransferReceived` (registered synchronously in `OnlineServiceProvider`) delegate every state rule to `OnlineOrderService::syncFromTransferDispatch/syncFromTransferReceived`, swallow exceptions into a logged error, and observe only committed state (the events fire post-commit). No new domain event is introduced for the `transfers_received` gate (decision recorded; the status is derivable).
2. **The sync band.** `SYNCABLE_ORDER_STATUSES` = `transfers_pending`, `transfers_dispatched`. Under the locked order row, a mirror for any other status (cancelled, received, courier-handled) is a no-op — a stale or re-delivered event can never resurrect or rewind an order. Item transitions are one-way (only FROM the lower status), so re-delivered events are proven no-ops by test.
3. **The exact gate.** The order reaches `transfers_received` exactly when EVERY item is `received_at_online` (or a beyond state). Arrival is decided PER ITEM from the transfer item's `received` flag — the authoritative arrival record — so a WF-7 discrepancy receive updates nothing for its missing garment: the item keeps `transfer_dispatched`, the gate can never fire for the shorted order, and the view derives a `missing_at_online` display state (never stored — the docs/03 enum is untouched).
4. **Shortage cancellation path (extends the 4.3 matrix).** `transfers_dispatched` joins `CANCELLABLE_ORDER_STATUSES`; the state alone no longer hard-blocks. `blockingItemsForCancellation()` remains the authority: a genuinely dispatched/received item still blocks with the named-item message, while a discrepancy-transfer item whose garment is BOTH not-arrived AND physically `missing` (the sanctioned WF-7 flag) is exempted — it contributes nothing to release and keeps its trail under the cancelled order. A discrepancy whose garment is not missing is treated as a data anomaly and still blocks defensively.
5. **Self-heal instead of retries.** `resyncOrderStatus(order)` re-derives item statuses FROM THE LIVE TRANSFER STATES and re-fires the composite gate — idempotent, one-way, band-guarded. A listener failure (logged) self-heals through this method; no queue, no retry infrastructure, because the transfer operation itself is durable and remains the derivation source.
6. **Audit folding.** No new `online_order.transfer_sync` audit action: the triggering operation is audited by the transfer module, and the order-status change emits `online_order.update` automatically (previous/new values) inside the sync transaction — one business fact, its authoritative logs.

### Rationale

- Centralizing the rules in `OnlineOrderService` keeps every status write inside the reviewed, guard-tested service layer ("no manual status writes outside services" — docs/17 §4.5); the listeners contain zero business logic and cannot corrupt a committed operation (catch-and-log proven by injected-failure test).
- The band + one-way + under-lock design makes the mirror monotone and idempotent under re-delivery — the cheapest correct answer to at-least-once event semantics, with no infrastructure.
- The per-item authority for cancellation matches the phase's philosophy (the 4.3 named-item matrix) and converts the shortage dead-end into the documented resolution path instead of a permanently stuck order.
- Deriving `missing_at_online` in the view (not storing it) honors docs/03's stable enums and keeps one source of truth (the transfer item's `received` flag).

### Consequences

- The dispatch/receive flows of Phase 3 are untouched: for non-online transfers (`online_order_id` null) the listeners resolve no order and no-op silently — proven by test.
- Session 4.6 (courier dispatch) builds directly on the gate: `transfers_received` is its ready-for-dispatch input, and the item band it advances (`courier_dispatched`) is already respected as "beyond" by the mirror.
- The manual-release guard message for a dispatched item now comes from the guard's first branch ("no live reservation to release (item status: transfer_dispatched)") instead of the projection-ownership branch — same protection, clearer message; the 4.3 test documents the change.
- A cancelled order whose stale events are replayed stays cancelled (band test); `resyncOrderStatus` is safe to run ad-hoc.

---

## ADR-023: Damaged-Garment Routing to Main Branch — Dedicated Custody Movements, Not the Transfer Pipeline

**Status:** Accepted
**Date:** November 2026
**Session:** Phase 5.2 (docs/19) — damaged stock core I. Decided in writing at the Phase 5 gate (docs/20 §4.2, crux B); the ADR lands in this session's commit per that binding.

### Context

WF-12 step 3 (docs/04) says "create transfer request to Main Branch… dispatch… receives, status → under_inspection" — read literally, a damaged garment travels through the WF-6/7 transfer pipeline. That pipeline is the system's most contention-hardened machinery (docs/16 §R1, `TransferConcurrencyTest`): its guarantees are built on the available-stock state machine (reservations exist ONLY for `available` garments, `TYPE_RESERVATION => [available]`), and its REQUEST document means stock-rebalancing authorization between branches. A damaged garment is neither: it is `damaged` (non-reservable by construction) on a supervisor's signed hand-off for inspection — different business semantics, different custody model, different audit surface.

Session 5.2 builds the damage-report lifecycle (report → verify → route) and had to fix the routing mechanics BEFORE 5.3's inspection machinery could stand on them.

### Decision

1. **NO transfer request, NO pipeline widening — the damage report row IS the routing document.** `damage_reports.status` (`pending → verified → inspected`) + `disposition = send_to_main` carry the routing authorization; `verified_by`/`verified_at` on the same row is the supervisor's signed hand-off. A second document (a transfer request) would duplicate that evidence and create a second truth source for the same fact — the thing ADR-004's single-ledger discipline exists to prevent.
2. **Custody changes hands via the dedicated `TYPE_INSPECTION_START` movement** (`damaged → under_inspection`, `to_branch = Main Branch`), recorded when Main Branch PHYSICALLY RECEIVES the garment (Session 5.3's `startInspection()`). In between, the ledger says exactly what is true: the garment is `damaged` AT the reporting branch — the honest-custody model. No invented `in_transit` state for a flow that is a signed hand-off, not a stock transfer; a garment physically between branches without ledger custody change is the SAME accepted, bounded, human-scale risk window as a supervisor walking a sold garment to a customer, audited at both ends.
3. **The immediate sale block is the report's first job (WF-12 step 1).** `DamageService::reportDamage()` records the widened `damage_report` movement (`available|clearance → damaged`) inside ONE transaction with the report row — from commit, `canBeSold()` is false and every POS/online lookup path excludes the garment. Clearance stock is deliberately damage-reportable (POS sells clearance); reserved/sold/in-transit garments are not (a reserved garment belongs to a transfer, a sold garment belongs to a customer; defective SOLD garments arrive through 5.4's two-movement composition — `return_from_customer` restores, then the damage report blocks again).
4. **The `routeToMain()` submission records a FACT, not a movement.** `disposition = send_to_main` is the supervisor's submission fact; `disposition_by`/`disposition_at` stay untouched by routing (those columns are the ADMIN's disposition decision, WF-12 steps 4-6) — the routing actor is carried by `verified_by` (routing requires verification) plus the `damage.route` audit row.
5. **The report row is lock-guarded like a garment row.** verify/route lock `damage_reports` with SELECT ... FOR UPDATE and re-verify the state guards AFTER the lock (double-verify/double-route serialize on the row) — the same TOCTOU split discipline ADR-020 mandates for garments, applied to the routing document.

### Rejected alternatives

- **Widening the WF-6/7 transfer pipeline to carry `damaged` garments:** the pipeline's contention guarantees (docs/16 §R1) are built on the available-stock state machine; widening it to a different business semantic risks a mature, battle-tested machine for a low-volume administrative flow (docs/19 §3.7 decision 1's rationale, applied again).
- **Using the transfer REQUEST document for routing:** a request means stock-rebalancing authorization; a damaged garment's journey is a supervisor's signed hand-off — and the request row would duplicate evidence the report row already carries.
- **An invented `damaged_in_transit` garment status:** a second truth source for "where is this garment" (the ledger already answers it) and vocabulary growth against the docs/03 status enum.

### Consequences

- Session 5.3 registers `TYPE_INSPECTION_START` (`[damaged]` → `under_inspection`) as Main Branch's custody-confirmation movement and builds the disposition machinery on it; `TYPE_RETURN_TO_SUPPLIER`/`TYPE_CLEARANCE_MARK`/`TYPE_DISPOSAL` register in the same session with the same transition-test discipline.
- The transfer pipeline is untouched — `GarmentWriterGuardTest` stays green with NO allow-list change; the damage module's garment writes go through `InventoryMovementService::record()` like every other sanctioned caller.
- The Main-Branch inspection board (5.8) reads `disposition = send_to_main AND status = verified` as the "awaiting Main-Branch custody" queue — the routing document query, not a transfer query.
- The projection's three-way consistency battery (docs/20 §5.2) extends to the damage path in this session's commit — the damage movement cannot drift the projection.

---

## ADR-024: Exchange Modeling — a Return Plus a Linked New Sale

**Status:** Accepted
**Date:** November 2026
**Session:** Phase 5.4 (docs/19) — physical returns core. Decided in writing at the Phase 5 gate (docs/20 §4.1, crux A); the ADR lands in this session's commit per that binding.

### Context

WF-10 step 3b (docs/04) says "if exchange: calculate price difference" — read literally, an exchange could be a bespoke document type with its own price-difference engine, or a mutation of the original invoice. Phase 5's most tempting bypass lives here: welding the refund flow to a sale flow inside ONE transaction with coupled guards.

Session 5.4 delivers the WF-10 core and had to fix the exchange mechanics BEFORE the 5.5 UI could offer the exchange flow on top of it.

### Decision

1. **An exchange is TWO ordinary documents linked by one column.** The return is processed normally through the full WF-10 machine (eligibility, approval, refund — the refund may legitimately be 0.00 when the replacement costs the same); the replacement garment is sold through a NEW, ordinary POS sale. `returns.replacement_sale_invoice_id` (nullable link column — shipped with the 5.1 migration, consumed by 5.4's `ReturnService::linkExchangeSale()`) records the linkage. The price difference is the natural net of the two immutable documents; it is NEVER stored as an amount on the return.
2. **The link is OPTIONAL and post-hoc.** `linkExchangeSale()` validates the replacement invoice is a completed POS sale at the SAME branch created AFTER the return completed, then sets the column; a refused/abandoned replacement sale leaves the return standing alone with the column null. Re-linking is rejected — one link per return (the plan's idempotency requirement). Within the UI (5.5), the optional replacement payload materializes as this post-completion linkage call: the link is created only after BOTH documents succeed — the crux's binding wording, realized without any cross-flow transaction.
3. **The linkage is one-directional and immutable once set.** The original invoice is never touched (BRD §8.5 POS immutability); the return document carries the link; no exchange-specific amount, status, or workflow exists anywhere in the schema.

### Rejected alternatives

- **A bespoke exchange engine / `exchange` document type:** it would weld the refund flow to a sale flow inside ONE transaction with coupled guards — exactly the mixing of two risk-critical state machines Phase 4 rejected (docs/17 §3.2, the order/payment split). A failed replacement sale would need partial-exchange rollback semantics that exist NOWHERE else in the codebase.
- **A second price-difference implementation inside an exchange engine:** the math already exists in the POS sale path (`PriceService` pre-fill + the 3.3 discount-guard floor) — a second implementation is guaranteed drift.
- **Storing a `price_difference` column:** derivable from the two immutable documents at read time; a stored copy is a second truth for a computable fact (ADR-004 discipline).

### Consequences

- Customer history and reporting present the exchange as one story by joining the linked documents (5.5's UI, Phase 9 reporting) — no exchange-specific queries beyond the one join.
- Partial returns compose with exchanges for free: each document is ordinary and partiality lives in the return items, not in an exchange semantics layer.
- A 0.00 refund (same-price exchange) completes with NO cash ledger row — the `cash_transactions.amount <> 0` CHECK records only money that MOVED; the restore movement still happens (tested).

---

## ADR-025: Refund Cash Boundary — the Branch Account and the refund_disbursement Writer (Phase 6 Hand-off)

**Status:** Accepted
**Date:** November 2026
**Session:** Phase 5.4 (docs/19) — physical returns core. Decided in writing at the Phase 5 gate (docs/20 §4.3, crux C); the ADR lands in this session's commit per that binding.

### Context

WF-10 step 5b (docs/04) says "If cash: debit salesperson's or branch cash account" — but full cash management (salesperson accounts, handovers, daily closings, expenses) is Phase 6, and Phase 4 deliberately shipped the MINIMAL cash surface (docs/17 §3.6 decision 5): one `online_channel` account, one ledger writer (`CourierSettlementService`), the `refund_disbursement` type RESERVED in the `cash_transactions` CHECK vocabulary. Phase 5 had to decide where refund money lives and who writes it, without building half of Phase 6.

### Decision

1. **Phase 5 writes ONLY `refund_disbursement` cash rows.** The type is in the Phase 4 CHECK (migration 000081) — no CHECK alteration on the LEDGER, no new type, no vocabulary growth. The hand-off boundary is asserted by a query-level guard test (the `CourierSettlementTest` pattern): after return flows, `cash_transactions` contains ONLY `refund_disbursement` rows.
2. **Physical-branch refunds debit a `branch` cash account.** The 5.4 migration widens `cash_accounts.account_type` CHECK to add `branch` (the CHECK grows with the first real need — the Phase 4 precedent verbatim) and seeds one account per active physical branch (`firstOrCreate`, idempotent; `BranchSeeder` carries the same creation). The UNIQUE(`account_type`, `branch_id`) constraint guarantees one per branch. Digital-method refunds (bKash/Nagad/bank) debit the SAME branch account — the money leaves the branch's custody regardless of rail; rails are operational, the ledger records custody. The digital reference number is recorded on the return row (`returns.refund_reference`, the 5.4 migration's documented docs/03-compatible extension — WF-10 step 5c).
3. **The debit follows the global lock ordering.** The branch-account row is locked AFTER the document and garment rows (the `CourierSettlementService` ordering: documents → garments ascending → account last), `balance_after` is computed under the lock, and the fast-read mirror is updated atomically with its ledger row — the balance and its ledger row cannot drift. Debits are NEVER refused for balance: the mirror may sit below zero until Phase 6's `sale_collection`/handover writers record the cash a branch physically holds (the documented minimal-cash posture — the alternative, refusing debits, would block every refund until Phase 6 ships).
4. **Salesperson-level cash stays Phase 6.** WF-10's "salesperson's OR branch cash account" is implemented as the BRANCH account debit; per-salesperson attribution arrives with Phase 6's salesperson accounts and handover flow (`@deferred(Phase 6)` in every touched docblock — the documented hand-off, exactly like Phase 4 owning the online-channel account).
5. **A zero-amount refund writes NO cash row.** The `amount <> 0` CHECK is the design speaking: the ledger records money that MOVED. A same-price exchange completes normally with the restore movement intact and no ledger row (tested).
6. **WF-11 Path B (online returns) will reuse this writer in Session 5.6** as a two-legged entry (branch debit + online-channel credit, shared reference) — decided at the gate; the 5.4 writer is its first leg's implementation pattern.

### Rejected alternatives

- **A distinct `refund` cash type:** pointless vocabulary growth against a reserved, CHECK-constrained type — the Phase 4 CHECK was designed so Phase 5/6 never alter it.
- **Refusing debits below zero:** negative by construction until Phase 6 records sale collections — every refund would block; the mirror's semantics (fast-read of RECORDED flows, not of physical drawers) make below-zero honest, not broken.
- **Salesperson-level refund debits now:** per-salesperson debit without the handover/closing machinery is half a cash system with no reconciliation story — Phase 6 owns it.

### Consequences

- Phase 6 will find: the `branch` account type live with seeded accounts, exactly one refund writer (`ReturnService`), the hand-off guard test it can extend, and a mirror that may hold negative balances until its own writers land — all documented in the touched docblocks.
- The convergence of the two minimal-cash phases (Phase 4's credit writer, Phase 5's debit writer) under one lock-ordering discipline means the Phase 6 cash module inherits a single, proven concurrency pattern instead of reconciling two.

### Session 6.1 completion (26 December 2026) — the ONE ledger writer, the model move, and lazy provisioning

This section records the ADR required by docs/23 §Session 6.1 (the gate's decision 5, docs/24 §4.5 crux E — "ADR in 6.1"). It EXTENDS ADR-025 rather than opening a new number: docs/23 pre-assigns ADR-027..030 to the later Phase 6 sessions (sale collection, expected-cash, resolution, supplier money), and this writer decision is ADR-025's own Phase 6 hand-off coming due. WHY AMENDED HERE: docs/23 line 619's "new ADR-027..030" pins exactly four new numbers for five ADR-required decisions; the one-writer decision predates them all and lands first, so it amends the cash-boundary ADR it completes — recorded openly, never silently renumbered.

**Decided (with tests proving each):**

1. **`CashLedgerService` is the ONE sanctioned ledger writer for the seven remaining types** (`sale_collection`, `handover_out`, `handover_in`, `expense`, `adjustment`, `opening_balance`, `supplier_payment`). The R2-guard philosophy applied to money: unknown types are refused with the exception NAMING them; the Phase 4/5 writer types are refused HERE (they belong to their own proven writers, kept intact per docs/23 §3.7 decision 3 — consolidation is explicitly NOT this phase's job); `bank_deposit` is NOT declared (re-deferred, docs/24 §4.6). Structural enforcement: `CashWriterGuardTest` (the GarmentWriterGuard pattern — allow-list, line-scanned write patterns, self-test, cash-adjacent-only vacuous-exemption check so other guards' markers are never policed here).
2. **The lock discipline is enforced BY CONSTRUCTION.** `post()` re-fetches + locks the account row and computes `balance_after` UNDER the lock; `postPair()` locks BOTH rows in ascending account-id order regardless of argument order (deadlock-free by construction — proven by the opposite-argument-order race in `CashLedgerConcurrencyTest`), and the "AFTER document rows" half remains the caller's documented duty.
3. **The model move executed per the docblock's own instruction.** `CashAccount`/`CashTransaction` relocated `Courier/Models → Cash/Models` with ZERO behavioral change (the full suite green is the proof; the no-old-namespace scan is pinned in the guard). Four new document models landed with their own same-commit migrations (`CashHandover`, `CashClosing`, `Expense`, `SupplierPayment`) — the docs/03-defined documents themselves, not speculative schema; the flow sessions (6.2+) own services only.
4. **Salesperson accounts are lazily provisioned, race-safe (docs/23 §3.7 decision 8).** `resolveSalespersonAccount()` is firstOrCreate with a retry classified BY SQLSTATE ONLY — a message-substring heuristic was caught live by the concurrency harness (the 55P03 lock_timeout text contains the unique-index name "…_unique"; a substring match misread a real serialization failure as a benign duplicate and re-fetched inside its own aborted transaction — the regression-proof race is `CashLedgerConcurrencyTest` race B).
5. **The reference parameter is nullable for exactly ONE row kind** (the reference-less `opening_balance`); every flow-scoped type passes its document per docs/23 §3.4's ledger-reference vocabulary — the minimal relaxation of the plan's `int $referenceId` signature, documented here and in the service docblock.
6. **Debits remain never-refused-for-balance (the ADR-025 rule) inside the writer** — the ONE custody exception (the handover initiate's balance gate) belongs to 6.2's service, not to the ledger writer.

**Rejected alternatives:** renumbering ADR-027..030 to free 027 for this session (would contradict three explicit content pins in docs/23 and one in docs/24 — churn against documented decisions); a message-substring 23505 classification (misreads any error whose text mentions the index name — caught live); accepting a degenerate `postPair()` of one account twice (the ascending-id discipline is undefined for a one-element cycle).

---

## ADR-026: Online Returns (WF-11) — the Two Refund Paths, the COD-Settlement Gate, and the Inter-Account Reimbursement Pair

**Status:** Accepted
**Date:** November 2026
**Session:** Phase 5.6 (docs/19) — online returns core. Decided in writing at the Phase 5 gate (docs/19 §3.7 decisions 1, 4, 5; docs/20 §4.3 crux C's two-legged binding); the final leg-type naming and the COD-timing rule land here per that binding.

### Context

WF-11 (docs/04) routes returned garments back to their original physical branches and refunds the customer from one of two places — the online channel (Path A) or the original branch (Path B) — with the money the branch pays out eventually returning to the online channel. Phase 4 parked three boundaries this session had to close: the payment-status exits (`refunded` / `partially_refunded` were pre-declared, unwritable), the `refund_pending` cancel-after-dispatch output, and the COD money that sits with the courier until WF-16 settles it. The gate decided the shape (transfer-engine reuse, the two-legged entry, COD timing) but explicitly deferred three namings to this session's ADR: the reimbursement leg's ledger TYPE, the COD-gate's exact enforcement point, and the payment-status map's exact edges.

### Decision

1. **Garment routing reuses the transfer engine UNCHANGED (decision 1 reaffirmed in code).** The garment is restored `sold → available` AT the online channel by `return_from_customer` (the same governed movement physical returns use — no new type), then routed back as NORMAL transfers through `TransferService::createRequest → approve → dispatch → receive`, per item (ADR-006's per-item pattern, `systemInitiated = true`, `TransferRequested` re-fired after the OUTER commit per ADR-021). The WF-6/7 pipeline carries `available` garments only — widening it is REJECTED (decision 1's rationale: the pipeline's contention guarantees are built on the available-stock machine). **DEFECTIVE items transfer NOTHING**: their garment is `damaged` the moment the damage report composes (restore → damage_report, the WF-11 → WF-12 junction, two governed movements), and Main-Branch custody travels the damage flow (verify → routeToMain → inspection), never the transfer pipeline (decision 8).
2. **COD refunds are gated on `cod_settled` — money must have landed before it can leave (decision 5).** A COD order's refund is payable ONLY after its settlement (WF-16): before settlement the money is with the courier and refunding would spend money that never landed. Enforcement is TWO-layered: (a) the payment-status map structurally omits `cod_pending` from the legal from-states (`OnlinePaymentService::recordRefund` rejects with the named courier pointer), and (b) each completion attempt re-verifies the gate under the ORDER row lock before any garment moves (the return stays `approved` with the refund HELD — the 5.7 view surfaces the blocked reason). The refund-vs-settlement race serializes on the order row (the settlement's own serialization point) — contention-proven on the two-connection harness for BOTH orderings (settlement-commits-first → the debit chains off the settled balance, `balance_after` exact; abandoned-settlement race → the loser is named and leaves zero partial money movement). Zero-refund COD returns (the cancelled-after-dispatch routing case) move no money and trip no gate — the gate guards REFUNDS, not garment routing.
3. **The Path B reimbursement leg is an `advance_receipt` CREDIT on the online-channel account.** The two-legged inter-account entry (decision 4) writes exactly TWO cash rows per source-branch portion, sharing one reference (`reference_type = 'return'`, `reference_id` the return id), under ALL involved account locks in ascending account-id order: (1) `refund_disbursement` DEBIT on the branch account (the refund the customer received at the branch), (2) `advance_receipt` CREDIT on the online-channel account (the reimbursement — the online channel made whole). `advance_receipt` is chosen over `bank_deposit` because `bank_deposit`'s semantics (money into a BANK, a debit-side physical wire) belong to Phase 6's formal inter-branch settlement instruments (`@deferred(Phase 6)` — the branch's wire-OUT is that instrument's fact, not this ledger's); the online channel "receives" the reimbursement the same way it received an advance — a credit into its custody. The hand-off guard test asserts the EXACT sanctioned type set per path: `{refund_disbursement}` for Path A, `{refund_disbursement, advance_receipt}` for Path B (ADR-025's guard extended, decision 4's "final type naming settled in this session's ADR").
4. **Multi-source Path B refunds generalize per portion; non-admins process single-source only.** A return whose items originate from multiple source branches writes one debit+credit PAIR PER SOURCE BRANCH (all rows sharing the return reference) — the arithmetically honest generalization of decision 4's pair. Authority: a non-admin processor must belong to the (single) source branch; a multi-source refund requires the Main Branch Admin (named rejection otherwise — the plan's "THE original branch" singular is the common single-source case). The completion is limit-aware at the branch (the plan's "return.approve.limited/unlimited context"): within-limit under `return.approve.limited`, above-limit requires `return.approve.unlimited` with the named escalation — the same limit surface as the approval itself.
5. **The payment-status map's refund edges (the docblock IS the authority, updated in the same commit).** `advance_received → refunded | partially_refunded` (advance orders); `cod_settled → refunded | partially_refunded` (COD, after settlement); `partially_refunded → refunded | partially_refunded` (the across-visits partial returns decision 13 needs). The TARGET is DERIVED from the order's item statuses (every item `refunded` → refunded; else partially_refunded) — never hand-set by a caller; the refund AMOUNT is derived too (the cumulative sum of refunded items' immutable `final_price` — the 4.8 rule). The evidence columns (`refund_method` / `refund_reference` / `refund_amount` / `refunded_at`, migration 000074) carry the LATEST refund's rail facts beside the cumulative amount — the append-only per-refund history lives in `returns` + `cash_transactions` + the audit trail. Backstops mirror the advance path: the evidence CHECK (a refund status is only committable with its rail + timestamp — the reference deliberately NOT required: CASH refunds carry none, the WF-10 step 5c stance) and the partial-unique `(refund_method, refund_reference)` index (one money movement refunded once, table-wide).
6. **The route-back transfer-actor surface is `@deferred(5.7)`.** The route-back requests are created system-initiated inside the completion transaction; their approve/dispatch/receive steps ride the standard machinery. The docs/05 matrix grants the online supervisor transfer tokens the seeder has not carried; the grant correction lands with the UI session that first operates the flow (today an admin can drive every step — the seeder corrections this session landed are ONLY the return-side grants, per docs/19 §3.5 corrections 1-2 + the §3.5 grant table: `return.initiate` now granted to BOTH online roles, the channel scoping staying the policy's job per decision 12).

### Rejected alternatives

- **Widening the transfer pipeline to carry sold/damaged garments:** rejected (decision 1 — the contention guarantees are built on the available-stock machine; the low-volume administrative flow does not justify the risk).
- **`bank_deposit` as the reimbursement leg:** its debit-side, physical-wire semantics describe the branch's Phase 6 settlement instrument, not the online channel's custody credit; using it would double-record the wire in Phase 6 or force a custom type now.
- **Refunding COD from `cod_pending`:** spending settlement money before it lands creates negative cash on money that may never arrive (courier losses, refused parcels); the held-approved state costs nothing (the garment routing proceeds independently).
- **A separate online-payments table:** docs/03 §3.8's evidence-on-the-order modeling is the advance path's precedent verbatim; a second surface for refunds would split the payment story.

### Consequences

- Phase 6 inherits: the two-legged inter-account pattern proven at online scale (per-portion, ascending account-id locks), a `refund_pending`/`cancelled` order resolution story that runs entirely through documented services, and the `advance_receipt` writer as the second sanctioned credit type — its handover/closing machinery can build on both without CHECK growth.
- The online return view (5.7) can surface every intermediate state honestly: held refunds name the courier, Path B returns carry `approved` + the route-back transfer links, partial returns show the cumulative refunded amount.
- The two-connection harness now covers the payment-vs-settlement contention class — the pattern 5.9's cross-module battery can reuse for POS vs damage vs return.

---

## ADR-027: Sale Collection — the SaleCompleted Listener, the Salesperson-Account Credit, and the Post-Commit Money Rule (Phase 6)

**Status:** Accepted
**Date:** December 2026
**Session:** Phase 6.3 (docs/23) — decided in writing at the Phase 6 gate (docs/24 §4.2 crux A, §3.7 decisions 1 + 4); landed in this session's commit per that binding.

### Context

Phase 3 opened a loop: POS sales take cash, but no cash ledger existed (the 000093 hand-off: branch mirrors "may sit below zero until Phase 6's sale_collection / handover writers record the cash a branch physically holds"). The gate decided that cash collected at POS credits the SALESPERSON's account, not the branch — WF-13's entire premise is coherent only if collections land on the per-user account first (decision 1) — and that the listener runs after the sale's commit in its own transaction, idempotent and failure-safe (decision 4). `SaleCompleted` had existed since Phase 3 with a slot for this listener (docs/23 §3.8 anchor 8), dispatched by `SaleService` — but INSIDE the sale's transaction: a latent ADR-021 mismatch that was harmless only while no listener existed.

### Decision

1. **ONE `sale_collection` credit per cash-method `sale_payments` row, on the COMPLETING USER's salesperson account** (reference `sale_invoice`, actor the completing user, `performed_at` stamped app-side by the ledger writer). Cash is `PaymentMethod.is_cash_method`, read at handling time (forward-only — decision 14), never the method NAME; a soft-deactivated method's row still resolves and still decides. Non-cash rails never post; a partial cash + bKash sale posts exactly its cash leg; a fully non-cash sale posts nothing AND provisions no account (decision 8: a touch that posts nothing is not a touch). Supervisor/admin sales credit THEIR accounts (every selling user is provisionable — BRD §4). Offline-synced invoices are skipped (`@deferred(Phase 8)` — the offline sync engine owns when offline cash is recognized). Online orders never reach the listener (they are `online_orders`; COD is recognized at courier settlement — the Phase 4 boundary that stands).
2. **The dispatch moved AFTER the sale's transaction.** `SaleService::complete()` now captures `$invoice = DB::transaction(...)` and dispatches once it returns — the ADR-021 placement the event's own docblock had always claimed. A structural test pins the position and the capture (a `return DB::transaction(` would make everything after it unreachable dead code — a bug this session introduced live and caught with its own end-to-end test).
3. **The listener opens its OWN transaction and never throws a ledger refusal into the POS flow.** The SALE stands (committed, immutable); a refusal — an INACTIVE salesperson account (the admin off-switch), or any typed `CashLedgerException` — rolls the listener's transaction back to zero rows, is logged with the invoice, the legs and the named reason (never silent), and is REPORTED through `SaleCollectionResult` (POSTED / ALREADY_RECORDED / NO_CASH / REFUSED / SKIPPED). The missing cash row is what the account-ledger reconciliation and the handover balance surface; a manual re-trigger of the event after the admin reactivates the account posts it (tested).
4. **Idempotent per invoice under REAL contention.** The INVOICE row locks FOR UPDATE first (the `OnlinePaymentService` re-record-guard pattern: lock the document, re-verify INSIDE the lock), then the guard checks for existing `sale_collection` rows on the `sale_invoice` reference; a re-fired event or a concurrent double dispatch posts nothing twice — proven on the two-connection harness (`SaleCollectionConcurrencyTest` race A).
5. **Money-only.** Zero garment movement, zero garment status change, the branch drawer NEVER credited by a sale (funded BY handovers — decision 1); the flow introduces exactly the `sale_collection` type (rule 11's type-set guard).
6. Registered in `CashServiceProvider::boot()` by the module provider convention (the Online/Transfers pattern); `SaleService` imports nothing from the Cash module.

### Rejected alternatives

- **Crediting the branch account directly:** the gate's rejection — it makes WF-13's salesperson balance a fiction and breaks the two-leg handover honesty.
- **Leaving the dispatch inside the sale transaction:** violates ADR-021 — a listener failure would roll a committed sale back, and the listener's writes would ride inside the sale's transaction.
- **`ShouldDispatchAfterCommit` on the event:** defers the listeners to the outermost commit — under RefreshDatabase that is the test's own outer transaction, so the ledger rows would be unobservable to tests; the explicit after-transaction dispatch is deterministic in production and in tests alike.
- **Throwing the refusal into the POS request** (the sale already committed; the cashier would see an error for a saved sale) **or silently skipping it** (the plan's named red line).
- **A `sale_payment_id` column on the ledger for per-row uniqueness:** schema growth docs/03 does not define; all legs post in ONE transaction on ONE account (partial failure is impossible by construction), so the invoice-level guard is sufficient.

### Consequences

- WF-13's salesperson balance is real: cash in hand appears on the account the moment a sale commits; the handover custody rule and the closing's informational residue line read true numbers.
- Phase 9's reporting listener can subscribe to the same after-commit event without touching `SaleService`.
- The ledger may momentarily lag the sale (post-commit); the reconciliation surfaces a missing row, and the re-trigger repairs it.

---

## ADR-028: Expected Closing Cash from the Ledger — the WF-14 Formula Mapping, the Day Window in Application Time, and the Double-Submit Backstop

**Status:** Accepted
**Date:** December 2026
**Session:** Phase 6.3 (docs/23) — decided at the Phase 6 gate (docs/24, §3.7 decision 5); landed here with the formula mapping and the timezone discipline the gate bound.

### Context

WF-14's formula is narrative (docs/04 and docs/03 §8.2: "Opening + Cash Sales Collections − Cash Refunds − Approved Cash Expenses − Cash Handovers to supervisor"). The gate decided the ledger is truth: expected cash is derived from the closing account's ledger rows, the opening is the previous closing's counted cash, the window is the Dhaka day, and the salesperson residue is informational only.

### Decision

1. **`CashClosingService::computeExpected(branch, closingDate)` returns a per-term breakdown**: `opening_cash` = the chronologically previous closing's `counted_cash` for the same branch (none → 0) — the counted truth carried forward, never the fast-read mirror; `credits`/`debits` grouped by ledger type inside the window; `handover_in`, `refunds` (`|refund_disbursement|`), `expenses` (`|expense|`) and `courier_settlement` as the named lines the 6.7 screen renders; `net_movements`; `expected_closing_cash = opening_cash + Σ credits − Σ debits`; `salesperson_residue` (Σ the branch's users' salesperson-account balances, via `CashQueryService`) returned ALONGSIDE — never mixed into expected.
2. **The window is EVERY row on the account**: `[day 00:00, day 24:00)` in APPLICATION time (`config('app.timezone')` = Asia/Dhaka — the 5.9 lesson: boundaries are Carbon objects computed app-side and bound as app-time strings against the app-side `performed_at` stamps; never `DATE(performed_at)` in the DB session clock, which runs UTC while "today" is Dhaka). Every ledger row inside the window counts, with NO type filter: the narrative formula's named terms are today's rows (`handover_in` IS the "Cash Sales Collections" term — collections enter the branch drawer THROUGH handovers, decision 1; `refund_disbursement` and `expense` are the debits), and every later writer (`adjustment` 6.4, `opening_balance` 6.7, `supplier_payment` 6.6) is counted by construction — a closing that ignored a type would misstate the drawer the day that type's writer landed. Proven: a `supplier_payment` and an `adjustment` row in the window move expected by exactly their amounts.
3. **The online channel closes on its `online_channel` account identically** — the channel's credit vocabulary is {`courier_settlement`, `advance_receipt`} (ADR-026's Path B reimbursement IS money into the channel's custody — the plan's "courier_settlement credits" read is completed here, recorded in docs/23's 6.3 execution notes) minus its `refund_disbursement` debits (Path A). No salesperson residue on the channel.
4. **`submit()` computes UNDER the closing account lock** (decision 5: a concurrent handover/expense cannot skew the window mid-computation). There is no document row to lock first — the closing IS the document being created — so the account row is the single serialization point for every ledger writer on that drawer. One transaction: lock account → friendly same-day guard → compute → insert → audit.
5. **Double-submit safety is TWO-LAYERED.** The friendly guard refuses a committed duplicate by name with zero writes; the DB backstop `UNIQUE(branch_id, closing_date)` catches a concurrent double-submit the guard never saw — its 23505 is converted to the SAME named refusal, naming the BACKSTOP as the layer that caught it. The insert runs in its own SAVEPOINT so the 23505 never poisons the enclosing transaction (the winner lookup needs a live transaction); the SQLSTATE is the only classifier (the 6.1 rule — a 55P03 lock timeout is rethrown, never read as a duplicate). Proven by a real race: a separate PHP process reaches the INSERT against an uncommitted competitor, waits on the reserved index entry, and takes the 23505.
6. **Closings are immutable post-submit and write NO ledger row.** The three money facts are written ONCE; `discrepancy` is `GENERATED ALWAYS AS (counted − expected) STORED`; later ledger movements never re-derive the snapshot (the service exposes exactly `computeExpected` + `submit`); `REFERENCE_TYPE_CASH_CLOSING` is reserved and never written (6.4's explicit admin adjustment is the phase's only exception). Audit `cash.closing.submit` INSIDE the transaction (the full breakdown: terms, window + timezone, residue, previous closing, account); `CashClosingSubmitted` AFTER the commit.
7. **Authority and validation (the §3.5 matrix row).** The `cash.closing.submit` token is required; a NON-admin must be assigned to the branch being closed (the admin may close any branch — "sees everything"); the closing account must exist and be active (a deactivated drawer is not closed); a malformed/overflow closing date, a FUTURE day (application time) and a negative count are refused by name; an EMPTY drawer (0.00) is a legitimate count.

### Rejected alternatives

- **A per-type formula (counting only handover_in/refund/expense):** misstates expected the moment another writer lands; the no-type-filter rule is what keeps the formula total.
- **Omitting the online channel's `advance_receipt` credits:** a Path B day would show a false discrepancy.
- **Reading `opening_cash` from `current_balance`:** the mirror is a fast-read of RECORDED flows, not of the physical drawer; the previous COUNTED truth is the only honest opening.
- **DB-side day boundaries (`DATE(performed_at)` / the session timezone):** the 5.9 vanish-window bug applied to money — the Dhaka 00:10 row is UTC 18:10 of the previous UTC date.
- **Catching the 23505 inside the outer transaction without a savepoint:** PostgreSQL aborts the transaction after the failed INSERT; the winner lookup would itself fail (25P02).
- **A `cash_closing` ledger row to "record" the closing:** closings observe; they never move money.

### Consequences

- 6.4 resolves discrepancies against a stored, immutable, ledger-explained expected; 6.7 renders the breakdown term by term.
- Every future cash writer on a closing account is automatically inside the formula — a writer's session needs no closing change and must never add a type filter.
- The two-connection harness now covers the submit-vs-handover and double-submit classes; the backstop race needs a separate PHP process (a fork shares libpq sockets and its exit kills the parent's sessions).

---

## ADR-029: Cash Discrepancy Resolution — Documentation-First, the Adjustment as an Explicit Admin Action, and the No-Automatic-Deduction Red Line (WF-15)

**Status:** Accepted
**Date:** December 2026
**Session:** Phase 6.4 (docs/23) — decided at the Phase 6 gate (docs/24 §4.3 crux C, §3.7 decision 7); landed here with WF-15's vocabulary and the structural enforcement the gate bound. Extends ADR-009 (manual, admin-only resolution; no automatic salary deduction).

### Context

WF-13 (6.2) leaves a mismatch's residue on the salesperson account as honest ledger reality; WF-14 (6.3) leaves a closing's `counted − expected` as a GENERATED fact. WF-15 is where a human disposes of both: the Main Branch Admin investigates, records findings and a decision, and only — when the decision requires a ledger correction — moves money. The gate's red line (WF-15 step 5): the system records facts; it never acts on them financially without a human, audited decision — no automatic deduction path of any kind.

### Decision

1. **Resolution is documentation-first.** `CashDiscrepancyService::resolveClosing()` / `resolveMismatch()` write ONLY the resolution fields — `status → resolved`, the admin (closings: `investigated_by` — docs/03 §3.10 defines no `resolved_by` on cash_closings; handovers: `resolved_by`), `resolution_notes`, `resolved_at` — inside ONE transaction under the document row lock, with the state re-verified under it (exactly one resolution per document). The original records are NEVER mutated: opening / expected / counted / GENERATED discrepancy (closings) and both entered amounts + both confirmation timestamps (handovers) are untouched; the resolution is a SEPARATE audit entry (`cash.discrepancy.resolve`, inside the transaction) and the domain events (`CashClosingDiscrepancyResolved` / `CashHandoverMismatchResolved`) fire after the commit.
2. **The decision vocabulary is CLOSED per document kind** (WF-15 step 3's examples as constants): closings — `counting_error`, `shortage_accepted`, `excess_identified`, `further_action_required`; handovers — `counting_error`, `shortage_accepted`, `recovered`, `further_action_required`. An unknown decision is refused with the allowed list named; findings/notes are mandatory.
3. **The `adjustment` ledger type exists ONLY as an explicit admin action inside these two methods.** Every adjustment names an existing account, a signed non-zero amount and a REASON (each refusal named); the service infers NOTHING from the decision — a counting error does not auto-credit, a shortage does not auto-debit; the admin specifies every correction. The typical shapes are documented, not automated: a closing's counting error → a re-aligning adjustment on the branch account by −discrepancy; a handover's shortage → a debit of the salesperson account's residue (the account stops claiming money that does not exist); a handover's counting error → +residue on the branch drawer and −residue on the salesperson account. Adjustments post through the ONE ledger writer (reference `cash_closing` / `cash_handover`, actor the admin, `balance_after` under the account lock — documents lock first, accounts last). An adjustment's `performed_at` is the REAL correction time: it lands in the current day's window and realigns the expected cash of the closing computed after it (ADR-028's opening carries the previous counted truth forward); back-dating corrections is not a feature — the ledger is append-only, a wrong adjustment is corrected by a new explicit one.
4. **Structural enforcement.** `CashWriterGuardTest` proves the `adjustment` type has exactly ONE writer site (CashDiscrepancyService, through CashLedgerService) — any other file in app/ that even names the type fails the suite — and that no salary deduction or financial effect exists anywhere (the WORD is a smell outside the policy's documentation site; the writer owns exactly one ledger-post site). `CashHandoverService::receive()` refuses a resolved handover (6.2's guard meets 6.4's terminal outcome).
5. **Read support for the queue.** `CashQueryService::pendingResolutions()` (non-zero closings in submitted/investigating + mismatched handovers, oldest first, relations loaded, bounded) and `dayLedger(account|branch, date)` — the per-day replay on the SAME application-time window the closing formula uses (`dayWindow()` is the single definition; the replay's net IS the closing's net movement). Admin-only visibility is the POLICY's job (`cash.discrepancy.resolve`, ADR-009), the queries refuse nothing (the 6.2 stance).
6. **`@deferred(Phase 9)`:** WF-14 step 9's scheduled daily cash report email — the `CashClosingSubmitted` event is the documented consumer hook; the anchor is recorded in `CashClosingService`'s docblock and docs/11 Phase 9.

### Rejected alternatives

- **Deriving the adjustment from the decision** ("counting error ⇒ credit −discrepancy"): the exact automatic path WF-15 step 5 forbids — the admin must name the account, the amount and the reason.
- **Adding `resolved_by` to cash_closings:** docs/03 §3.10 defines no such column; the investigator IS the resolver and the audit carries the actor for both documents — schema growth against the authority table was rejected.
- **Resolving a pending/matched handover:** no residue exists to resolve; the state machine is `mismatched → resolved` only.
- **A per-type replay window or a separate "investigation" table:** the replay shares the closing's one window (they can never disagree); the investigation IS the resolution document's notes + the audit entry.

### Consequences

- Phase 6's money chain is complete for closings and handovers: a discrepancy or residue is either documented or corrected — never silently absorbed, never automatically deducted.
- 6.7 renders the queue (`pendingResolutions`) and the investigation replay (`dayLedger`) with the breakdown from ADR-028; 6.9's integration test can drive a full discrepancy lifecycle.
- Any future cash writer must stay outside the `adjustment` vocabulary unless it is an explicit admin action added to the resolution methods (the allow-list forces the decision into review).

---

## ADR-030: The Supplier-Money Model — Accrual at Receiving, Settlement at Payment Confirm, Append-Only Reversal, Credit Notes as Negative Payments (WF-23)

**Status:** Accepted
**Date:** December 2026
**Session:** Phase 6.6 (docs/23) — decided at the Phase 6 gate (docs/24 §4.7 crux D, §3.7 decisions 10-11); landed here with two corrections the implementation discovered in the plan, recorded below and in docs/23's 6.6 execution notes. Extends ADR-025/026's ledger discipline to the purchasing side.

### Context

Since Phase 2, `suppliers.outstanding_balance` has been read-only and never written, and the Phase 2 deactivation guard (`outstanding_balance != 0` refuses) has waited for a real balance. The gate decided the loop (decision 10): receiving ACCRUES what we owe, a confirmed payment SETTLES it with a main-branch cash row, reversals are append-only counter-rows, duplicates are flagged not blocked; a supplier-return settlement is a CREDIT NOTE implemented as a negative-amount payment with no cash row (decision 11 — no speculative `credit_notes` table). The Phase 5 hand-off (damaged goods taken back by the supplier) closes here.

### Decision

1. **The accrual lives inside the EXISTING receive-confirm transaction** (`ReceivingService::receiveGoods`): Σ received_qty × unit_cost of the lines the receipt books is added to `suppliers.outstanding_balance` under the SUPPLIER row lock, taken AFTER the garments and the receipt (the global ordering — the supplier row is the money row the payment writers lock too). Partial receives accumulate incrementally; a zero-cost line accrues nothing. NO cash row is written — goods in ≠ cash out; the cash row fires only at payment confirm. The receipt-level `purchase.receive` audit carries the accrual (cost, supplier, outstanding before/after).
2. **`purchases.total_cost` is NOT touched by the accrual — the plan's premise was wrong.** `PurchasingService` has written `total_cost` at create/edit since Phase 2 as the ORDERED cost (Σ ordered × unit_cost), pinned by the Phase 2 tests (docs/24's fact base said "ZERO write-sites" — an erratum is recorded there). Adding received cost on top would have corrupted it. The ordered-cost semantics stand; the RECEIVED cost is DERIVED (`Purchase::accruedCost()` — Σ received × unit_cost over the items, never stored twice, never serialized: sensitive like `total_cost`). `purchases.total_amount` stays unwritten (no workflow distinguishes it yet).
3. **Confirm settles what we owe by |amount| and, for a POSITIVE payment, writes ONE `supplier_payment` DEBIT on the MAIN branch cash account** (the admin pays from Main Branch — the physical money leaves there) through the ONE ledger writer; not balance-gated (ADR-025); the outstanding has NO floor check — paying more than owed leaves a negative balance (the supplier owes us), caught by admin review rather than blocked. Lock order: the PAYMENT row first with the state re-verified under it (exactly one confirm), then the SUPPLIER row, then the account inside the writer.
4. **A credit note (negative amount) is a payment document in the same SPAY series**: it may link the `damage_report` it settles (a nullable FK — docs/03-compatible extension, migration 000099); confirm subtracts |amount| from what we owe — the SAME direction as a payment, because a supplier return settles what we owe too — and writes NO cash row. When the credit exceeds the balance the balance goes negative (decision 10b, deliberately). **The plan's "outstanding −= amount → increases" was a sign slip** against decisions 10b/11: corrected; direction-exact by test.
5. **A reversal is the append-only counter-row (WF-23 step 9).** For a payment: an opposite `supplier_payment` ledger row (a credit of the same magnitude) referencing the original, the outstanding restored (+|amount| — the opposite of the confirm's settlement, for both kinds), the original row's status → `reversed` with `reversal_reason` (its amount, method, date, reference and links never touched). For a credit note: no cash leg to reverse — the outstanding reduction is simply undone. A reversed payment is terminal; a draft cannot be reversed; a reason is mandatory. `SupplierPaymentReversed::counterRowId` became nullable for the credit-note case.
6. **Duplicate detection FLAGS, never blocks (WF-23 step 8):** at record time a CONFIRMED payment with the same (supplier, amount, payment_date) sets the new row's `needs_review` flag and is returned alongside — two legitimate same-day installments must work; a mere draft is not a settled money movement and does not flag.
7. **Record is create-inert and validated:** the rail is validated against the POS `payment_methods` catalog (name, active flag, `requires_reference`), the amount is non-zero (the DB CHECK's mirror; the sign decides the kind), the payment date is a real, non-future day whose fiscal year must exist and be open (SPAY numbering is FY-scoped by `payment_date`, closed FY refused before any write), a linked purchase must belong to the supplier, the damage-report linkage is the credit note's only. Drafts move no money and do not change the outstanding.
8. **Structural facts:** the three extension columns (`needs_review`, `reversal_reason`, `damage_report_id`) are the documented docs/03-compatible additions (the `refund_reference` precedent); the service exposes exactly record / confirm / reverse (no edit or delete path); the flow writes ONLY `supplier_payment` ledger rows (the type-set guard); every action audits INSIDE its transaction (`supplier.payment.record/confirm/reverse`, category `purchasing`) and dispatches its event AFTER the commit.

### Rejected alternatives

- **`purchases.total_cost += received cost` (the plan's literal):** double-counts against the Phase 2 ordered-cost semantics the tests pin; the received cost is derived instead.
- **A stored received-cost column:** speculative schema for a value two item-columns already determine.
- **Payment-only decrements from a never-accrued zero (the Phase 2 status quo continued):** negative balances on every payment — the money picture falsified (the gate's rejection).
- **A hard duplicate block:** legitimate same-day installments exist; the flag + the admin's confirm is the honest control.
- **A `credit_notes` table:** speculative schema; the negative payment IS the instrument (decision 11).
- **`outstanding −= amount` for credit notes (the plan's sign):** increases what we owe when the supplier takes goods back — the opposite of the business fact.

### Consequences

- The Phase 2 deactivation guard is finally meaningful: a supplier with an accrued balance cannot be deactivated until a payment (or a reversal/credit sequence) settles it to zero — tested.
- `SupplierService::getOutstandingBalance()` keeps its signature and starts showing the truth; the 6.8 payment screen can show the live balance and the flagged duplicates.
- Two writers share the supplier row (receive accrual, payment confirm/reverse) — every future writer on `outstanding_balance` must take the supplier lock after its document rows and go through the documented flows; the two-connection races pin the serialization.
- The Phase 2 receiving suite is green UNCHANGED — the accrual added a lock and an increment inside the existing transaction without touching any Phase 2 assertion.

---

## ADR-031: The Stock-Control Garment Model — Status-Based Freeze, Context-Driven Release, the Governed Registry From-Sets, and the One-Open-Count Branch Lock (WF-17/WF-18)

**Status:** Accepted
**Date:** December 2026
**Session:** Decided at the Phase 7 gate (docs/26 §4.1 crux A, §4.2 crux B; docs/25 §3.7 decisions 1-2, 11) and assigned to Session 7.1 — the registry half landed in 7.1 (`65b47be`) but the ADR was not recorded there; it is recorded here with Session 7.2's initiate decisions (the branch lock, the freeze-set semantics, the ledger-carried reason). Extends ADR-020's single-mutation-path discipline and ADR-004's ledger.

### Context

Phase 7 makes branch stock countable: a supervisor freezes the sellable stock, staff scan the floor, discrepancies are reasoned and the admin corrects inventory ONLY through approved adjustments. Four garment movement types had existed in the vocabulary since Phase 1 without a governing from-set (`stock_count_freeze`, `stock_count_release`, `stock_adjustment`, `recovery`), and `missing_report` was governed for the transfer-shortage path only. The garment model already had the `frozen` status, its non-saleable membership and the POS's refusal copy — but nothing wrote it. The design questions: what a freeze IS, which garments a count expects versus freezes, how the release knows its target, how two supervisors cannot count one branch at once, and where the WF-18 "freeze reason" lives.

### Decision

1. **The freeze is STATUS-based; the release is CONTEXT-driven.** A freeze writes one `stock_count_freeze` movement per freezable garment (`available|clearance → frozen`) through `InventoryMovementService::record()`; the snapshot and the freeze are ONE transaction (lock ascending → lines from the locked truth → freeze movements → CNT number → commit). A POS sale racing the freeze loses cleanly (55P03 → the named frozen copy) or wins before the lock (then the garment is `sold`, re-read as such under FOR UPDATE — no line, not frozen). The release (7.4) writes `stock_count_release` movements whose target is context-driven (`$context['to_status']`), validated to the sellable pair only — a release restores a garment to exactly where the freeze found it.
2. **Two sets, deliberately different.** The EXPECTED set is every PRESENT garment at the branch (`available, clearance, reserved, damaged, under_inspection, returned_to_supplier`; `in_transit` is at no branch, `sold` belongs to a customer, `missing` is already flagged, `frozen` belongs to another open count, `disposed` is gone). The FREEZABLE set is the sellable pair only — a reserved garment belongs to its transfer, a damaged one to the damage flow; they get lines and no freeze movement (WF-18's "in-progress transactions complete or are abandoned" is honored by never touching them). Garments that become present during a freeze surface as `unexpected` lines — the count's own safety net. The freeze SCOPE follows WF-18 step 2: `selective` freezes the in-scope set (requires a selective scope — refused by name otherwise), `full_branch` freezes every sellable at the branch even on a selective scope (the lines cover the subset; the 7.4 release is driven from the count's freeze movements, so a frozen garment without a line releases correctly).
3. **The registry from-sets (7.1):** `stock_count_freeze => [available, clearance]`, `stock_count_release => [frozen]`, `stock_adjustment => [available, clearance, missing, damaged]` (to_status from context, validated by the flow), `recovery => [missing]`, and `missing_report` WIDENED to `[in_transit, available, clearance, frozen]`. `GarmentWriterGuardTest`'s allow-list is unchanged — every garment write goes through `record()`; the type vocabulary stays the closed 19 (`assertKnownType` remains the gate; no DB CHECK on the 10⁶-row ledger).
4. **One OPEN count per branch, serialized on the BRANCH row.** The guard (`planned|in_progress|counted|submitted` occupies the branch; `approved|rejected` free it) runs twice per initiate: a fail-fast pre-transaction check and the authoritative re-check under a `SELECT … FOR NO KEY UPDATE` on the branch row, taken FIRST in the transaction — before any garment lock. Two concurrent initiates serialize there; the loser finds the winner's committed count and refuses by name (its number). FOR NO KEY UPDATE rather than FOR UPDATE: every sale, receipt and transfer at the branch inserts FK rows that take `FOR KEY SHARE` on the branch row — the guard must serialize initiates, not block the branch's trade for the length of the snapshot. No other flow locks a branch row then a garment row, so the branch→garments order introduces no deadlock edge against ADR-020's ascending-garment discipline.
5. **The initiate's cost model is pinned, not just timed.** The 1,000-garment snapshot + freeze issues exactly five queries per frozen garment (movement insert, garment update, its `garment.update` audit, the projection upsert, the `inventory.movement` audit) plus a constant — asserted by the budget test, so a per-garment re-read breaks the suite deterministically. The wall time is recorded (docs/06's 3 s target; the sandbox harness measures ~3.4 s at ~0.4 ms per query — the number is in the commit message). The projection sync became ONE upsert (`INSERT … ON CONFLICT (garment_id) DO UPDATE`) instead of a SELECT + UPDATE — one fewer query on every movement in the system, end state identical.
6. **The freeze reason lives on the ledger and the audit, not a new column.** docs/03 §3.12 gives `stock_counts` no notes column; the initiate's notes are the freeze movements' `notes` (WF-18 step 3's "freeze record: initiator, scope, start time, reason") and the `stock_count.initiate` audit's reason — the document's freeze record is the count row plus its freeze movements.
7. **The frozen refusal copy is named on EVERY path (decision 16).** One helper (`FrozenGarmentRefusal`) is consulted first wherever a service refuses a garment on its status — transfer request (both passes), transfer dispatch, online confirmation (pre-selection and under-lock), online creation's source-branch check, courier dispatch, physical and online returns; `GarmentNotAvailableException`'s default message names the freeze and the POS checkout shows it. WF-18's "blocked with message" holds everywhere, tested per path.

### Rejected alternatives

- **A `stock_freezes` table or a `frozen_at` flag:** docs/03 has neither; the `frozen` status is already refused by `canBeSold()`, by `reservation => [available]`, and by the POS copy since Phase 3 — every sale/transfer/online path would need a new guard branch.
- **Freezing every present garment:** breaks in-flight transfers and the damage flow's custody.
- **Excluding reserved garments from the expected set:** the counter would find a garment the count pretends does not exist.
- **A hard-coded release target (`available`):** a clearance garment would come back as full-price stock.
- **A DB CHECK on `inventory_movements.movement_type`:** a 10⁶-row rewrite for zero gain — the service refuses unknown types before any write.
- **Serializing the open-count guard on an advisory lock:** a second lock namespace for what the branch row already provides; the branch lock also makes the guard's critical section cover the snapshot's start.
- **A `notes` column on `stock_counts` (schema growth):** the ledger and the audit are the record.
- **Refusing `full_branch` freeze on a selective scope:** WF-18 names both freeze scopes as independent choices; the release is driven from the ledger, so the combination is safe.

### Consequences

- Phase 7's count flows (7.3 count, 7.4 submit/adjust/release) build on a snapshot that is provably the locked truth and a freeze that is provably the sellable subset; every contention case has a two-connection test.
- The projection upsert is a system-wide one-query saving per movement; the three-way consistency battery is unchanged and green.
- The 7.4 release must iterate the count's `stock_count_freeze` movements (reference `stock_count` + the id), not the count lines, to release garments frozen by a full-branch freeze on a selective scope.
- Any future writer of `stock_counts` must respect the branch lock discipline (branch row first) or re-derive the one-open-count guarantee; the concurrency test pins it.
- ADR-032 (7.4 — adjustments as the admin's explicit per-line decisions), ADR-033 (7.5/7.6 — history-preserving recovery and the misplaced-garment model) and ADR-034 (7.6 — documentation-first discrepancy resolution) remain the gate's planned records.

### Addendum — Session 7.3: the count sheet's discrepancy semantics (WF-17 steps 3-4)

Recorded with the implementation (docs/25 §Session 7.3 execution notes); it refines this ADR's garment model with the rules the count sheet applies — the two rule-2 corrections are named.

8. **A scan writes the SHEET, never the garment.** `recordFinding` locks the COUNT row first, re-verifies `in_progress`, then the garment row (the physical side is read from a locked truth); an expected garment's line is updated in place (a re-scan is idempotent — `UNIQUE(stock_count_id, garment_id)` is the structural backstop), a garment without a line gets ONE `unexpected` line. A scan arriving after the completion is refused by status. The scan's `discrepancy_type` is a live PREVIEW; the completion re-derives every line ONCE from the final state and writes the counts — the preview is never the record.
9. **The derivation and its precedence — two rule-2 corrections to the plan.** (a) STATUS BEFORE LOCATION: `unexpected → wrong_status → wrong_location → none`. The plan's literal rule compared the garment's branch pointer first; under it the plan's own `wrong_status` case (a reserved garment dispatched mid-count — the dispatch moves both the status and the branch pointer) would have derived `wrong_location`; the system-side status fact is the stronger one and names the admin's correction, while the stated physical location stays on the line. (b) THE COUNT'S OWN FREEZE IS NOT A STATUS DISCREPANCY: the snapshot records the pre-freeze status (the one the release restores) and the freeze then sets the garment `frozen` — a counter finding it frozen is the normal case, not a `wrong_status` for every frozen garment. `wrong_location` remains: the stated physical location ≠ the expected one, or the ledger branch pointer ≠ the expected branch.
10. **Three lookup keys, two named refusals.** A scan resolves the barcode (the indexed unique path — the docs/06 budget, EXPLAIN-proven), a numeric garment id, or the fiscal-year serial — unique PER FISCAL YEAR, so a serial carried by more than one year is `ambiguous_lookup` and nothing matches is `garment_not_found`; both refuse before any lock or write.

---

## ADR-032: Stock Adjustments — the Admin's Explicit Per-Line Decisions, the Missing Flag at Submission, and the Movement-Driven Release (WF-17 steps 5-6, WF-18 step 5, WF-19)

**Status:** Accepted
**Date:** December 2026
**Session:** Phase 7.4 (docs/25 §Session 7.4; the Phase 7 gate's planned record — docs/26 §6 "ADR-032 in 7.4"). Decided at the gate (docs/25 §3.7 decisions 3, 4, 5, 8) and landed here with three implementation refinements recorded below. Extends ADR-031's garment model.

### Context

A count proves what is on the shelf; what the ledger says may differ. Phase 7's motto is that official inventory changes ONLY through the Main Branch Admin's approved adjustments (the BRD's fraud rule), through `InventoryMovementService::record()` and never a direct write (ADR-020). Three questions were open at the gate: WHEN a garment the counter could not find becomes `missing` in the ledger (at completion, at submission, or at approval); HOW the admin's decision is recorded when docs/03's `approved_by NOT NULL` could not express a pending row (amended in 7.1); and WHAT the freeze release restores. Phase 7.4 implements the answers.

### Decision

1. **The missing flag is applied at SUBMISSION (docs/25 §3.7 decision 3).** `StockCountService::submit()` requires a non-blank reason per discrepancy line (WF-17 step 5b — the refusal names the count, the number undecided and the first line/garment), then locks the missing lines' garments ascending and records ONE `missing_report` movement each (`available|clearance|frozen → missing`, reference `stock_count`) INSIDE the submission transaction — the status tells the truth the moment the supervisor attests it. A `missing` line whose garment left the registry's from-set between the count and the submission (sold under a `none`-freeze count) refuses the whole submission by name: nothing written. Per-line evidence is optional and lives on the private disk (the 6.5 pattern). `GarmentReportedMissing` per applied line and `StockCountSubmitted` dispatch after the commit.
2. **A count's discrepancy line is decided ONCE, by the admin, atomically.** `StockAdjustmentService::decide()` (authority `inventory.adjust.approve` — the admin ONLY; the count must be `submitted`) creates exactly ONE `stock_adjustments` row per line (`uq_stock_adjustments_line_decided`, created as `approved` or `rejected`): an approval writes the row AND the governed movement under the garment lock in one transaction; a rejection records the mandatory reason and leaves the garment, its projection and the ledger untouched (WF-19 step 4). A decided line is immutable — a second decision is refused by name; two concurrent decisions on one line serialize on the count row and the retry finds the row.
3. **Decision 4's mapping, with the registry as the authority under the lock.** `missing → write_off` (`stock_adjustment` → disposed) `| restore` (`recovery`: missing → available at the branch where it was found; the row's `missing_movement_id` points at the original missing report — decision 6); `unexpected → status_change | location_change | write_off`; `wrong_location → location_change`; `wrong_status → status_change`. The `status_change` targets are what a count correction can mean — available, clearance, damaged, under_inspection, missing, returned_to_supplier — never reserved/in_transit/sold/frozen (other flows own them) and never disposed (that is a write_off). A garment outside the type's from-set is refused BY NAME (the canonical case: a reserved garment dispatched mid-count is `in_transit` — the transfer must settle before any correction); the registry's own check under the lock is the last word on a race.
4. **Finalize: every line decided before approval; the missing flags survive a rejection; the release is driven by the FREEZE MOVEMENTS.** `submitted → approved` requires a decision row for every discrepancy line (named refusal otherwise); `→ rejected` requires the admin's reason and KEEPS the missing flags — the supervisor attested facts, the admin rejects the count's handling. On BOTH decisions the WF-18 release runs: the count's `stock_count_freeze` movements drive it (never the lines — a full-branch freeze on a selective scope froze garments without lines), every garment still `frozen` gets ONE `stock_count_release` movement to the freeze's `from_status` (available|clearance — the pre-freeze status; a clearance garment returns as clearance), a garment that went missing at submission is not released. `freeze_released_at` stamped; `StockCountDecided` after.
5. **A cancellation is a `rejected` count with a mandatory reason** (docs/03's six-word vocabulary has no "cancelled"): the initiator (or the admin) may cancel `planned|in_progress|counted`; the freeze releases the same way; the lines are retained as history; a submitted count is the admin's rejection, not a cancellation.
6. **The writers are structurally pinned.** `StockControlWriterGuardTest` (the CashWriterGuard pattern on the movement ledger): the five Phase 7 movement types are named only by `InventoryMovementService` (the registry), `StockCountService` (freeze, release, missing reports), `StockAdjustmentService` (adjustments, recoveries), `TransferService` (Phase 3's WF-7 shortage) and the history screen's display-label map; a new writer must join the allow-list, forcing the decision into review.

### Implementation refinements (recorded in docs/25's execution notes)

- **`decide()` takes the count LINE.** The plan sketched a `StockAdjustment|StockCountLine` union; the two paths have different state guards (a submitted count's line vs a PROPOSED pending out-of-count report), so the out-of-count pending reports (WF-20 recovery, WF-21 misplaced) are decided by Sessions 7.5/7.6 on this service's shared shape — each path's guards stay legible.
- **`undecidedLines()` carries its context.** One exception shape serves both gates — "without a reason" at submission, "without a decision" at approval — naming the count, the number and the first line/garment.
- **The release-vs-sale race is decided by the committed STATUS, not by a lock.** A POS sale on a frozen garment is refused before any lock is attempted (the pre-lock read sees `frozen`), so the release can never contend with a sale on the same garment; the two-connection test proves the refusal-before and the success-after instead, plus the second-finalize race on the count row.

### Rejected alternatives

- **Flagging missing at completion (WF-17's "system calculates")**: a careless counter's miss would mark a present garment missing before the supervisor reviewed it.
- **Flagging only at admin approval**: the POS would accept a barcode for a garment the count already proved absent — the phantom-stock problem.
- **Supervisor-side or automatic adjustments**: the BRD's fraud rule — only the Main Branch Admin approves; "stock count does not automatically change balances".
- **A second decision / a soft decision per line**: a decided row is immutable; a mistake is corrected by a NEW adjustment.
- **A release driven from the lines**: garments frozen by a full-branch freeze on a selective scope have no line and would stay frozen forever.
- **A `cancelled` status**: docs/03's six-word vocabulary stays exact; `rejected` with the initiator's reason is the honest representation.
- **`missing` excluded from `status_change` targets**: the admin may decide a found garment is in fact gone — flagged, findable again through WF-20.

### Consequences

- The ledger never shows a garment sellable after the count proved it absent; it never changes a count-discrepant garment without the admin's reasoned decision; both rows of a recovery (the missing report and the recovery) stay forever.
- The 7.5/7.6 out-of-count reports reuse the shape (pending → decided) on the same service; the recovery's `missing_movement_id` discipline is already proven here.
- The 7.8 UI renders three screens from these services: the supervisor's reasoned submission, the admin's per-line decision queue, the whole-count decision with the release.
- Any future writer of the five Phase 7 movement types must join the guard's allow-list; any future release path must keep reading the freeze movements.

---

## ADR-033: The Recovery Model — the Supervisor's Verified Report as a PENDING Restore Adjustment, the Missing Report Linked Forever, and the Write-Off as the Missing Garment's Other Exit (WF-20)

**Status:** Accepted
**Date:** December 2026
**Session:** Phase 7.5 (docs/25 §Session 7.5; the Phase 7 gate's planned record — docs/26 §6 "ADR-033 in 7.5/7.6"; the misplaced-garment half of the pair lands with Session 7.6's addendum). Decided at the gate (docs/25 §3.7 decisions 5/6) and landed here with the implementation refinements. Extends ADR-032's decision machinery and ADR-004's append-only ledger.

### Context

A `missing` garment (a count's submission, or a WF-7 transfer shortage — both wrote a `missing_report` movement) is physically found: a staff member scans the barcode, a supervisor verifies identity and condition, and the ledger must be told — without ever erasing the fact that the garment was once missing. docs/03's `stock_adjustments` could not express a report that exists before the admin decides it (7.1 amended `approved_by` to nullable and added the `status`/`missing_movement_id` columns, decision 5); the recovery's movement type (`recovery`, from-set `[missing]`) has existed since Phase 1. The questions: what shape the report takes, who may file it, what links it to the original missing report, and what the missing garment's other exit is.

### Decision

1. **The report IS a PENDING `restore` adjustment — the proposed-then-decided model (decision 5).** `GarmentRecoveryService::report()` creates ONE out-of-count `stock_adjustments` row: `adjustment_type = restore`, `from_status = missing`, `to_status = available`, `status = pending`, `submitted_by/at` = the verifying supervisor, `missing_movement_id` = the garment's LATEST `missing_report` movement — looked up ONCE under the garment lock and stored on the row (decision 6: the ledger shows both rows forever; nothing deleted or overwritten). The garment must be `missing` (the named refusal — a recovery starts from a ledger missing report); a report on a garment without a missing_report movement is refused.
2. **The verifier stands where the garment was found.** Authority: `garment.recovery.submit` (supervisor+ own branch, the online supervisor the channel, the admin anywhere) AND the found branch is where the reporter stands — `foundAtBranchId` defaults to the reporter's own branch; a foreign branch is refused by name. The recorded branch (where the garment went missing) may be anywhere — it is `from_branch_id` on the row.
3. **One pending report per garment** — `uq_stock_adjustments_one_pending_report` is the structural backstop; `report()` locks the garment row first (two concurrent reports serialize; the loser finds the committed pending row and is refused by name — the two-connection test). The explanation is mandatory (WF-20 step 3d — the verification IS the report); evidence is optional on the private disk (the shared `EvidenceStore`, deleted on failure).
4. **The decision is the shared decidePending path (ADR-032's machinery).** approve → the `recovery` movement (`missing → available`, to_branch = where it was found) under the garment lock, the row `approved`, `GarmentRecovered` after; reject → the mandatory reason, the row `rejected`, the garment STAYS missing, nothing applied. The registry is the authority under the lock — a garment that left `missing` between the report and the decision (written off, for instance) refuses the recovery by name. The audit verb is the WF-20 one (`garment.recover`, category `inventory`): `decision = reported` on the report half, `approved | rejected` on the decision half; `GarmentRecoveryReported` (Session 7.5's tenth event — the plan named it; 7.1 declared nine) and `StockAdjustmentDecided` fire after the commit.
5. **The missing garment's OTHER exit is the write-off.** `StockAdjustmentService::writeOffMissing()` — the admin declares an out-of-count missing garment gone for good: ONE `stock_adjustment` movement `missing → disposed`, the row `approved` with the mandatory reason, in one transaction under the garment lock. The history is complete (the missing report, the adjustment, the disposal — nothing erased). From a count line the write_off rides `decide()` (7.4); a PENDING recovery report is decided first (decided rows are immutable; the write-off is its own decision). The registry remains the authority: a sold garment is not the admin's to dispose.
6. **`decide()` delegates — one decision code path for every adjustment.** `GarmentRecoveryService::decide()` calls `StockAdjustmentService::decidePending()` (ADR-032's refinement: the line path and the pending path are separate methods with their own state guards, sharing the movement mapping, the registry check and the audit/event discipline). The misplaced-garment flow (WF-21, Session 7.6) reuses the same pending path for its `location_change` reports — its addendum completes this ADR.

### Implementation refinements (recorded in docs/25's execution notes)

- **`GarmentRecoveryReported` is the tenth domain event.** 7.1 declared nine; the recovery's report half needed its own post-commit event (the plan named it) — mirroring GarmentReportedMissing/GarmentRecovered.
- **`EvidenceStore`** — the private-disk uploader extracted from StockCountService (7.4) into a shared support class so the recovery reports (7.5) and the later flows use ONE set of bounds and refusals; a random suffix prevents same-second overwrites (a refused duplicate's evidence must not clobber the winner's file).
- **The guard allow-list grew by one READER**: `GarmentRecoveryService` reads the garment's missing_report movement to link it; every garment write still goes through the shared decidePending (StockControlWriterGuardTest pins it).

### Rejected alternatives

- **A `recovery_reports` table**: speculative schema — the recovery IS an approved restore adjustment (decision 5).
- **A `found` status**: the garment is `available` where it is — the recovery movement says so.
- **Flipping or deleting the original missing report**: the append-only violation; both rows stay forever.
- **Staff-level recovery (a scan restores)**: "restored only after admin approval" is WF-20's post-condition — a scan merely finds; the supervisor verifies; the admin decides.
- **Auto-rejecting a pending recovery when the admin writes the garment off**: two honest rows — the rejected report (with its reason) and the write-off (with its own) — beat one silent overwrite.
- **Re-deriving the missing report at decision time**: the link is stored on the row at report time; a later missing report (another loss) must not hijack the recovery's history.

### Consequences

- The garment lifecycle's last open loop is closed end to end and proven: shortage → missing → verified report → admin approval → available at the found branch, with both ledger rows and the linking adjustment retained.
- Session 7.6's misplaced flow lands on the same pending path (`location_change`), completing this ADR; the `uq_stock_adjustments_one_pending_report` backstop covers both report kinds.
- The 7.8 UI renders the supervisor's recovery report and the admin's pending-report queue from these services; the scan entry (a missing garment's barcode) is the GarmentLookup path.

### The misplaced-garment addendum (Session 7.6 — the decision-7 half of the pair)

WF-21's misplaced report is the MIRROR IMAGE of the recovery: the recovery starts from a garment already `missing` (the ledger wrote the missing report) and restores it; the misplaced report starts from a garment physically found where the ledger says it is NOT (the recorded branch differs from the reporter's branch) and WRITES the missing report itself.

1. **The report is ONE transaction with three ordered writes**: the PENDING `location_change` adjustment first (from_branch = the recorded branch, to_branch = the found branch — where the reporter stands), the `missing_report` movement second (`available|clearance → missing` AT THE RECORDED BRANCH — the branch never moves on the report; the notes name the found branch; the movement's reference is `stock_adjustment` + the row), and the row's `missing_movement_id` set third — decision 6's link shape, BORN in the transaction rather than looked up (the recovery looks up an existing missing report; the misplaced report creates its own). The garment is `missing` at the recorded branch the moment the report lands — the WF-21 principle that the same garment must never appear available at two branches, proven on the row, the garment and the projection.
2. **The row's from_status = to_status = the pre-report sellable status.** A `location_change` approves NO status change: the report's `missing` is the investigation state, not a business status, and the approval restores EXACTLY the status the report found — a `clearance` garment comes back clearance, never silently upgraded (the pricing category is the garment's own, set by its clearance_mark movement). The approval's movement is `missing → to_status` at the found branch (`record()` captures the actual from under the lock).
3. **The status vocabulary is the misplaced flow's OWN**: `available|clearance` only. A misplaced `reserved`/`in_transit` garment belongs to its transfer (WF-7's shortage path already writes the missing report at receive), a `damaged`/`under_inspection` one to the damage flow (WF-12), a `frozen` one to the count that froze it (WF-18), a `missing` one to the recovery flow (WF-20) — refused BY NAME with the pointer to the owning flow (`garment_not_misplaceable`); a garment recorded at the reporter's own branch refuses with `garment_not_misplaced` (a garment at its home branch is not misplaced).
4. **The one-pending mirror runs BEFORE the status check.** The garment the report made missing is missing BECAUSE of the pending row — for a second report the truthful refusal is the one-pending one, not the status pointer to the recovery flow. The order is deliberate and pinned by test; the `uq_stock_adjustments_one_pending_report` backstop covers both report kinds (a recovery and a misplaced report cannot co-exist pending on one garment).
5. **The decision rides the shared decidePending** — the location_change mapping (the `stock_adjustment` movement, the WF-19 verbs, category `stock_count`) was pre-built in 7.5; 7.6 proved it through the shared path: approve → the correction TO the found branch (+ the location the row carries); reject → the garment STAYS missing at the recorded branch (the physical handling is offline). The registry remains the authority at decision time — a garment that left `missing` (written off, for instance) between report and decision refuses the correction by name.
6. **Authority `garment.missing.report` — ALL FIVE roles** (docs/25 §3.5): any staff member who scans a barcode at a branch that is not the garment's recorded branch reports it; the found branch is where the REPORTER stands (own branch; the admin names it with `foundAtBranchId` — the 7.5 parameter shape; a branchless reporter refuses by name).

---

## ADR-034: The Transfer-Discrepancy Disposition — Documentation-First Resolution on the Pre-Carried Surface (WF-7 step 2e, WF-21; decision 8)

**Status:** Accepted
**Date:** December 2026
**Session:** Phase 7.6 (docs/25 §Session 7.6 deliverable 3; docs/26 §4.7 crux G). Decided at the gate (docs/25 §3.7 decision 8) and landed here with the implementation refinements. Completes the Phase 3 hand-off anchor the roadmap re-deferred twice (docs/11, docs/16).

### Context

Phase 3's WF-7 receive already records `transfer_discrepancies` rows — shortage (expected-but-not-received), excess (received-but-not-expected), wrong_item — with `missing_garment_ids` / `excess_garment_ids` JSON lists, the `status` default `open`, and the pre-carried resolution columns (`investigated_by`, `resolved_by`, `resolution_notes`). The roadmap deferred the INVESTIGATION and the DISPOSITION twice; the garments themselves were never left ambiguous: the shortage garments went `missing` at receive (the Phase 3 `missing_report` movements — the same writer 7.5's recovery starts from), and the excess garments were received `available` where they physically are. The questions: what the disposition DOES, what surface it writes, and who may write it.

### Decision

1. **The disposition is DOCUMENTATION-FIRST — it moves nothing.** `TransferDiscrepancyService::resolve()` records the admin's DECISION ABOUT THE DOCUMENT; the STOCK actions are the admin's per-garment adjustments (7.4's count-line decisions, 7.5's recovery/write-off, 7.6's misplaced corrections), linked from the resolution notes by their adjustment ids. The ORIGINAL `missing_garment_ids` / `excess_garment_ids` are written once at receive and NEVER mutated — read for the audit's record, never rewritten; the garments' own states already reflect the facts. A resolution that silently restored or disposed garments would be a second, hidden adjustment path — the one thing decisions 4/5 exist to prevent.
2. **The state machine is strict and once-only**: `open → investigating` (supervisor+ of the RECEIVING branch — the policy is 7.1's `TransferDiscrepancyPolicy`, tested there) with `investigated_by/at` stamped; `investigating|open → resolved` (the Main Branch Admin ONLY — the disposition authority) with `resolved_by/at`, and a resolve from `open` is allowed (the admin may skip the investigation ceremony). A resolved row is closed history — the second resolution refuses by name (the append-only documentation discipline; the first decision stands).
3. **The decision is a VOCABULARY, not prose**: `found_here` | `found_elsewhere` | `written_off` | `no_action` (the model's DECISION_* constants; the CHECK constraint in migration 000103 is the structural backstop — an unknown word is a raw 23514, proven in test). The notes are mandatory on BOTH halves — the investigation IS notes, and the resolution notes carry the per-garment pointers; nothing is closed silently.
4. **The schema grew by exactly the workflow's named columns** (crux G: "no new columns beyond the decision/notes"): migration 000103 adds `investigated_at`, `resolved_at`, `resolution_decision` — the WHO columns Phase 3 pre-carried now have their WHEN, and the decision has its word. No DB-clock defaults (decision 13/16). The INVESTIGATE notes live on the audit trail only (there is no investigation-notes column — the append-only audit IS the documentation-first record; the row carries the stamp, the audit carries the story).
5. **The audit verbs ride the EXISTING transfers category** (`transfer.discrepancy.investigate` / `.resolve` — the 7.1 prefix map places the disposition prefix BEFORE the generic `transfer.` prefix, pinned by StockCountAuditMappingTest); `TransferDiscrepancyResolved` (7.1's declared payload — primitive ids + the decision) fires AFTER the resolve commits only (ADR-021). Refusal types follow the module: `ValidationException` with named keys for the state machine / vocabulary / blank notes (the 7.8 queue renders inline), `AuthorizationException` for the policy.

### Implementation refinements (recorded in docs/25's execution notes)

- **The resolve audit's `from_status` is captured from the row read under the lock** — never from the passed-in model, which may be stale by the time the transaction opens.
- **The fixtures drive the REAL WF-7 receive flow** (the shortage and the excess through `TransferService::receive()` — the Phase 3 writer), exactly as the recovery test drives its shortage; the resolution proves the lists byte-for-byte immutable while a write-off adjustment runs between the receive and the resolve (the composition the documentation-first principle exists for).

### Rejected alternatives

- **Automatic dispositions** (resolve restores the shortage garments, disposes the written-off ones): the second adjustment path; the garments' flows (WF-19/WF-20/WF-21) own every stock action.
- **New columns beyond the decision/notes** (an investigation-notes column, per-garment disposition pointers as FKs): the schema surface is the workflow's named columns; the audit trail carries the story.
- **Mutating the lists on resolution** (e.g. clearing `missing_garment_ids` once found): the lists are the RECEIVE-TIME facts; the resolution is a DECISION ABOUT THEM — rewriting either side erases the other.
- **Supervisor-level resolution**: the disposition IS the admin's authority (the same hands that decide the adjustments the notes point at).
- **Re-resolving a resolved row** (a "better" decision later): closed history; a fresh, honest document beats an overwritten one.

### Consequences

- The Phase 3 hand-off anchor is closed: WF-7's receive-time rows flow open → investigating → resolved with the vocabulary, the stamps, the once-only guard and the audits — and the stock truth lives where it always has, on the garments' ledger rows and the admin's adjustments.
- The 7.8 discrepancy queue renders from `TransferDiscrepancyService`'s named refusals and the policy surface (7.1's); no new tokens were needed.

---

## ADR-035: The Projection Read Migration and the Measured Index Refusal — the Browser Reads the Fast-Read Mirror, the Stock-Control States Become Visible, and the `requested_at` Decision Is Made on Numbers (docs/16 R3/R4)

**Status:** Accepted
**Date:** December 2026
**Session:** Phase 7.7 (docs/25 §Session 7.7). Executes the two carry-forward rows docs/16 deferred to Phase 7 (the R3 migration with its consistency test as the safety net; the R4 decision record whose trigger conditions were to be measured) and closes the docs/11 Phase 7 carry-forward block.

### Context

The system has had TWO read paths for stock since Phase 1: the `garment_current_stock` projection (the fast-read mirror `InventoryMovementService::record()` maintains transactionally, ADR-004) and the `garments` base table. The Phase 3 stock browser aggregated on the BASE table while the projection sat under-used — docs/15 §F risk 2, mitigated immediately by the R3 three-way consistency test (projection vs ledger vs browser) and deferred to Phase 7 with the consistency test named as the migration's safety net. In the same window, `transfer_requests.requested_at` carried no index; docs/16 §2-R4 recorded the trigger conditions and the prepared DDL and deferred the MEASUREMENT. Phase 7's stock-control flows (7.2–7.6) made garments `frozen` and `missing` as first-class operational states — states the browser (the screen every role watches) did not display.

### Decision

1. **The browser's aggregate reads the PROJECTION; the base table is joined for identity, never for state.** `CrossBranchStockBrowser::aggregateQueryBuilder()` drives from `garment_current_stock as gcs` — every status predicate (the five FILTER clauses and the `whereIn`) and the branch filter ride `gcs.current_status` / `gcs.current_branch_id` (served by `idx_gcs_status_branch`); `garments` is joined ONLY for the product/size grouping keys, and products/sizes/branches only for display names. `StockProjectionService::getAvailableStockForBranch()` makes its WHERE decisions against `gcs` and hydrates full `Garment` models (`select('garments.*')`): the per-garment list keeps its base-table RELATIONS (product, size, fiscal year — the projection carries no product/size/fiscal data) while its state filter rides the mirror. Zero DDL — the migration is a JOIN-SHAPE change. The ledger remains the ground truth; the projection is verified against it by the battery after every operation.
2. **The migration is gated by the EXTENDED battery, executed in the same session — test first, migration second, both committed together.** The tracked statuses gained `frozen` and `missing`; three new stock-control batteries drive the REAL 7.2–7.6 flows (freeze → release, missing-from-submission → write-off/recovery, the WF-19 location/status corrections) with three-way agreement asserted after EVERY step, and a seeded PARITY test proves the projection-driven browser renders identical numbers to a direct base-table aggregation bucket-for-bucket (including the sizeless LEFT JOIN rows) — the "identical numbers before/after" criterion made mechanical, since "before" is recomputed in-test as the 3.9-era base-table oracle.
3. **The stock-control states are VISIBLE states.** The browser's tracked set grows from the operational trio to five: `available`, `reserved`, `in_transit`, `frozen`, `missing` — new Frozen/Missing columns, new status-filter views, and the old battery's expectation UPDATED deliberately (the in-transit loss once vanished from the board; now it sits visible in its missing bucket). A missing garment the stock screen cannot see was exactly the blind spot WF-20 exists to close; the screen the supervisor watches must show the states the phase created. Clearance, damaged, disposed, sold, returned_to_supplier remain OUT of the browser's buckets — the sellable/blocked operational view keeps its 3.9 semantics; the stock-control documents (the count sheet, the lookup) own those states' detail surfaces (7.8).
4. **The R4 decision is NO INDEX — decided on measured numbers, pinned by a permanent test.** `RequestedAtIndexDecisionTest` seeds 10⁵ transfer_requests in one `generate_series` fixture (a year-long `requested_at` spread, the operational status mix) and runs the EXACT TransferList shapes (count + page, admin date-range and branch-scoped) 21 repetitions each: p95 6.94 / 9.34 / 6.57 / 6.54 ms, buffers 1,539–2,044 hit / 0 read — ALL under the 100 ms budget, no user reports. **No trigger fires → the prepared `CREATE INDEX CONCURRENTLY` DDL stays UNEXECUTED.** The test pins the decision from BOTH sides — the four Phase 3 indexes exist and nothing indexes `requested_at`, AND every p95 < 100 ms; a future breach FAILS with a message naming the re-evaluation procedure (docs/16 §3-R4) and the prepared DDL, so the decision cannot rot silently and cannot be flipped casually.
5. **Measurement evidence is recorded where it can be re-derived**: the migrated-query EXPLAIN numbers are dumped by the evidence test (toSql assertions pin the predicates on `gcs` — the structural half the planner output cannot prove at small volumes), the R4 p95/buffer numbers are dumped by the decision test and quoted in docs/16 §3-R4 + docs/11 §Phase 7. The honesty rule from §2-R4 stands: the 10⁵ volume is the FIXTURE's, production is nowhere near it — the volume trigger remains unmet in production terms, which makes the no-index refusal stronger, not weaker.

### Rejected alternatives

- **Keeping the browser on the base table** (the projection is "just a mirror, why migrate"): the base-table read re-derives state the ledger already maintains twice; the whole point of the projection is the fast-read surface, and every session the read paths drift from it is a session the mirror can silently rot.
- **Migrating the OTHER per-garment reads too** (`StockQueryService`, search, summaries) beyond the two named surfaces: docs/16 §3-R3 names exactly the browser aggregate and `getAvailableStockForBranch`; a wider sweep is scope creep the consistency battery does not yet fence.
- **Adding the `requested_at` index anyway** ("it's only one index, it might help someday"): write amplification on every transfer insert/update for a measured 6.5–9.3 ms read that is already 10× under budget — the exact speculative move §1's scope guard rejected.
- **Adding the composite `(from_branch_id, requested_at)` instead**: the branch-scoped queries measure FASTER than the admin's unbounded one (6.54 vs 9.34 ms); there is no evidence the combined filter dominates.
- **Making the parity test compare against hardcoded numbers**: the base-table recomputation IS the "before" — hardcoded fixtures would drift the first time a factory or seeder changes and prove nothing.

### Consequences

- Every stock screen that renders `aggregateRows()` (and every programmatic consumer the 3.9 lifecycle/performance tests represent) now reads state from the mirror — the ledger's `missing → available` story is visible on the board the moment a recovery approves.
- The docs/11 Phase 7 carry-forward block is fully closed (R3 migration ✅, R4 decision ✅, 7.1 registry ✅); docs/16 §3's Phase 7 rows are both DELIVERED.
- 7.8's UI sessions render from the migrated browser — the count sheet and the lookup inherit the five-bucket vocabulary without new read paths.

---

## Summary of ADRs


| ADR | Title | Status |
|---|---|---|
| ADR-001 | Laravel Modular Monolith Architecture | Accepted |
| ADR-002 | PostgreSQL as Primary Database | Accepted |
| ADR-003 | Garment-Level Inventory with Permanent Barcode + Fiscal-Year Serial | Accepted |
| ADR-004 | Append-Only Movement Ledger with Current-Stock Projection | Accepted |
| ADR-005 | Offline POS with Local Cache and Sync-Based Conflict Resolution | Accepted |
| ADR-006 | Transfer-Based Online Order Fulfillment | Accepted |
| ADR-007 | Five-Role RBAC with Role Switching | Accepted |
| ADR-008 | No Automatic Reservation Expiry — Manual Release Only | Accepted |
| ADR-009 | Manual Cash Discrepancy Resolution by Admin Only | Accepted |
| ADR-010 | No Tax Line on Invoice (Pending Legal Review) | Accepted (pending review) |
| ADR-011 | Courier as Free-Text Notes | Accepted |
| ADR-012 | Weekly On-Server Backup (Daily Offsite Recommended) | Accepted (with recommendation) |
| ADR-013 | No Auto-Logout (Pending Security Review) | Accepted (pending review) |
| ADR-014 | Single Selling Price for Retail and Wholesale | Accepted |
| ADR-015 | Blade + Livewire Frontend | Accepted |
| ADR-016 | Database Queue Driver Initially | Accepted |
| ADR-017 | Spatie Laravel Permission for RBAC | Accepted |
| ADR-018 | Search vs. Report Boundary for Date Restrictions | Accepted |
| ADR-019 | Barcode Generation Library — picqer/php-barcode-generator | Accepted |
| ADR-020 | Garment Row Locking Convention — Single Sanctioned Mutation Path | Accepted |
| ADR-021 | Online Order Confirmation — Orchestrated Transfer Creation | Accepted |
| ADR-022 | Transfer→Order Status Sync — Event-Driven One-Way Mirror, Band-Gated | Accepted |
| ADR-023 | Damaged-Garment Routing to Main Branch — Dedicated Custody Movements, Not the Transfer Pipeline | Accepted |
| ADR-024 | Exchange Modeling — a Return Plus a Linked New Sale | Accepted |
| ADR-025 | Refund Cash Boundary — the Branch Account and the refund_disbursement Writer (Phase 6 Hand-off) | Accepted |
| ADR-026 | Online Returns (WF-11) — the Two Refund Paths, the COD-Settlement Gate, and the Inter-Account Reimbursement Pair | Accepted |
| ADR-027 | Sale Collection — the SaleCompleted Listener, the Salesperson-Account Credit, and the Post-Commit Money Rule (Phase 6) | Accepted |
| ADR-028 | Expected Closing Cash from the Ledger — the WF-14 Formula Mapping, the Day Window in Application Time, and the Double-Submit Backstop | Accepted |
| ADR-029 | Cash Discrepancy Resolution — Documentation-First, the Adjustment as an Explicit Admin Action, and the No-Automatic-Deduction Red Line (WF-15) | Accepted |
| ADR-030 | The Supplier-Money Model — Accrual at Receiving, Settlement at Payment Confirm, Append-Only Reversal, Credit Notes as Negative Payments (WF-23) | Accepted |
| ADR-031 | The Stock-Control Garment Model — Status-Based Freeze, Context-Driven Release, the Governed Registry From-Sets, and the One-Open-Count Branch Lock (WF-17/WF-18) | Accepted |
| ADR-032 | Stock Adjustments — the Admin's Explicit Per-Line Decisions, the Missing Flag at Submission, and the Movement-Driven Release (WF-17 steps 5-6, WF-18 step 5, WF-19) | Accepted |
| ADR-033 | The Recovery Model — the Supervisor's Verified Report as a PENDING Restore Adjustment, the Missing Report Linked Forever, and the Write-Off as the Missing Garment's Other Exit (WF-20; the 7.6 addendum completes the misplaced half) | Accepted |
| ADR-034 | The Transfer-Discrepancy Disposition — Documentation-First Resolution on the Pre-Carried Surface (WF-7 step 2e, WF-21) | Accepted |
| ADR-035 | The Projection Read Migration and the Measured Index Refusal — the Browser Reads the Fast-Read Mirror, the Stock-Control States Become Visible, and the `requested_at` Decision Is Made on Numbers (docs/16 R3/R4) | Accepted |

---

*End of Architecture Decision Records*

## ADR-036: Expenses Are Paid When Recorded — and a Day's Cash Closes in Two Typed Numbers (WF-22 decision 9 superseded; the WF-13/WF-14 screens)

**Status:** Accepted (the owner's decision)
**Date:** December 2026
**Session:** Post-Phase 7 owner pass (2026-12-29, branch `feat/expense-paid-now-and-one-cash-flow`)

### Context

The owner, testing in Docker: (1) "i made an expense but its gone to pending stage, why? no need to change status here just direct"; (2) "after sale i can see 120 on cash in balance even after i make an expense of 10 taka"; (3) "cash handover and daily closing seem confusing, which one user need to do first? after handover the money why will he put different amount during closing ... ex: he handover 3000 tk and left in cash 1000 more but he gave 500 as closing. then data will be mismatch".

Behind (2) sat a second cause besides the pending stage: even an APPROVED expense debited the branch drawer (decision 9 and the 6.5 closing-account rule), never the cash of the person who paid — so the booker's "cash in hand" never moved.

### Decision

1. **Recording IS paying.** `ExpenseService::submit()` writes the row `approved` (approved_by/at = the booker and the moment) and ONE `expense` debit in the SAME transaction through `CashLedgerService::post()`; the `expense.submit` audit entry carries the money facts (paying account, debit id, balance after); `ExpenseSubmitted` + `ExpenseApproved` dispatch after commit. No code path creates a pending row.
2. **The settle path stays for pre-decision rows.** `approve()` / `reject()` are unchanged; the list and the detail screen offer them only for rows still `pending`.
3. **WHO PAYS — `expenses.paid_from` (migration 000106).** `'till'`: the booker's own salesperson account — refused BY NAME when it holds less than the amount, the balance read UNDER the account lock (a salesperson account can never go below zero through an expense). `'drawer'`: the branch closing account — not balance-gated (ADR-025), read by the closing formula (ADR-028). NULL / automatic: the till when the booker holds enough, the drawer otherwise. NULL on a row = a pre-decision row (all of those were paid from the drawer).
4. **Exactly ONE debit per expense** — the invariant the suite and the closing replay read. An expense is never split across the box and the drawer; the booker names the box.
5. **The closing formula (decision 5) and the hand-over money rule (decision 6) are untouched.** A till-paid expense never touches the drawer; the box is simply lower at the next hand-over, and the informational residue line stays true.
6. **The screens say the order.** "Hand over cash": the amount pre-filled with the whole cash box, the two steps written once, the addressed counter counts from the list ("Waiting for you to count") through the SAME `receive()`. "Close the day": step 1 = who still holds cash by name (`CashQueryService::cashHolders()`) + what waits for the user's count; step 2 = "Should be in the drawer" with each ledger term in plain words; live hints (short / more than it should) explain the owner's case BEFORE a closing is saved.
7. **The any-colleague counter can FIND the handover.** The list's data scope for a user without `cash.handover.receive` is own rows ∪ rows addressed to them (the PR #31 decision made any active colleague a possible counter; until now only a token holder could see the queue).

### Rejected alternatives

- **Keeping the approval step behind a per-role auto-approve switch**: a configuration knob for a rule the owner stated outright — two behaviours to test and to explain.
- **Splitting an expense across the box and the drawer**: breaks the one-debit invariant; the booker chooses the box instead.
- **Always paying from the booker's box, allowing it below zero**: a negative personal box is the confusion the owner reported, moved one screen over.
- **Mixing the staff residue into `expected_closing_cash`** (decision 5's informational line): the drawer count is the truth being verified; a box that is not in the drawer must not make a correct count look wrong.
- **A "count everything in the branch" closing mode**: two meanings of one screen — the confusion itself.
- **Pre-filling the counter's box with the entered amount**: the count is typed by the person who counted.

### Consequences

- The booker's balance is honest at once (120 → 110); the branch total does not depend on where the ledger says the money sat.
- Separation of duties on expenses (ADR-009's approve-by-admin) is relaxed at the owner's instruction. What remains: immutability (decision 9's rule — a wrong expense is corrected by a new expense, never an edit), the audit trail naming the paying box, and the admin's discrepancy resolution.
- The approve / reject suites keep every assertion on pre-decision rows (`expPending`, `euiPending`, `expcPendingExpense`, `p6LegacyPendingExpense` write the old shape); the booking path gained the "who pays" suite and two real-PostgreSQL races — a booking vs the closing submit, and a till-paid booking reading the box under its lock.
- Suite on a freshly created PostgreSQL: 2,377 passed / 0 failed (15,654 assertions); proven in a real browser (sale → expense → the balance drops; hand-over → the colleague counts from the list → "Close the day" with difference 0.00; a seller still holding cash is named in step 1 and the hint explains the mismatch before it is saved).

## ADR-037: Production-Ready by Construction — a Fresh Clone Boots, Debug Mode Is Opt-In, the Audit IP Cannot Be Forged, and URLs Belong to APP_URL

**Status:** Accepted (the owner's request)
**Date:** 30 December 2026
**Session:** Production-readiness pass (2026-12-29/30, branch `chore/production-readiness`)

### Context

The owner: "check the full project and if there any laravel error finding mode … remove this, we are going to upload the software into vps … make sure all good to go to production phase then give me instruction to upload in the vps." The audit found no debug package installed — the exposure was configuration, and four defects that the Docker development flow had been hiding: `.env.example` shipped `APP_DEBUG=true` / `APP_ENV=local` / `LOG_LEVEL=debug` (copied verbatim by composer's `post-root-package-install` and by `docker/init.sh`); `storage/` was not tracked in git at all (a `.gitignore` negation under an excluded directory — git cannot re-include it), so a fresh `git clone` had no `storage/` and crashed on the first request; `php artisan storage:link` was never run anywhere, so every product photo (`Product::imageUrl()` → `/storage/…`) was a 404; and `trustProxies(at: '*')` was hard-coded in `bootstrap/app.php`, so any client could forge the IP written to `audit_logs` and `login_attempts` with an `X-Forwarded-For` header. Two more surfaced during the rehearsal: the first admin's password was a public constant on a public server, and Laravel 11's URL generator derives every URL from the REQUEST's root (`UrlGenerator::formatRoot` → `$request->root()`), so a forged `Host:` header would be echoed into generated links.

### Decision

1. **Production is the default; debug is opt-in.** `.env.example` carries `APP_ENV=production`, `APP_DEBUG=false`, daily logs, secure cookies, `MAIL_MAILER=log`. `docker/init.sh` flips the four development keys EXPLICITLY after copying it (the Docker stack is the development stack); `deploy/deploy.sh` refuses to run while `APP_DEBUG=true`.
2. **The empty storage skeleton is part of the repository** (eight `.gitkeep` files; `.gitignore` re-includes directories before their contents). `ProductionReadinessTest` pins it with `git ls-files`, so the negation can never silently regress.
3. **`storage:link` is a deploy step**, in `deploy/deploy.sh` (idempotent) and in `docker/init.sh`; permissions are settled group-writable with the setgid bit for the deploying user and `www-data`.
4. **Trusted proxies are configuration, not code.** `config/trustedproxy.php` (`TRUSTED_PROXIES`, empty by default) is read at REQUEST time by the framework's always-on `TrustProxies` middleware — the only safe place, because `bootstrap/app.php`'s `withMiddleware` callback runs before config is loaded and `env()` is dead under `config:cache`.
5. **The first admin never needs a public password.** `NONDON_ADMIN_PASSWORD` (config `nondon.seed_admin_password`) is used by the seeder when set; `deploy.sh --seed` runs the seeders BEFORE the caches are built and empties the line itself, so the password never reaches `bootstrap/cache/config.php` or outlives the deploy. Seeders are not run on later releases (they would re-create seed data an admin removed).
6. **Generated URLs are pinned to `APP_URL`** (`AppServiceProvider`: `URL::forceRootUrl` + `forceScheme` when https). On the real server (port 443) nothing changes for the user; behind a mis-reporting proxy or a forged Host header everything does.
7. **Static files are files.** `favicon.ico/.svg` and `robots.txt` live in `public/` (nginx serves them — before, every new tab cost a full Laravel 404 render); all three layouts declare the icon and `noindex`.
8. **The server stack is nginx → PHP-FPM → PostgreSQL on the host, with `deploy/deploy.sh` as the only release path.** Docker stays the development stack and is labelled so; its Postgres port binds to loopback only. No queue worker and no scheduler cron exist because the app has no queued jobs and no scheduled tasks.
9. **OPcache and the framework caches are the performance plan.** Measured on the identical stack: 15 ms login page with both, 21 ms with OPcache only, 121 ms with neither.

### Rejected alternatives

- **A production Docker Compose**: another moving body (image builds on a small VPS, volume ownership, a TCP hop between nginx and PHP) for no measurable gain on one server, and untestable for the owner at the moment of deploy. The Docker dev stack stays for development.
- **`CACHE_STORE`/`SESSION_DRIVER` on Redis**: another service to install, secure and back up for a few milliseconds a request at this scale.
- **A Content-Security-Policy header**: Livewire and Alpine evaluate expressions at runtime; a policy strict enough to matter breaks every form. Laravel's signed CSRF tokens are the protection.
- **`validate_timestamps=0`** (zero stat calls): fastest, but a hand-edited hotfix would not take effect until an FPM reload — confusing for a small team; `revalidate_freq=60` self-heals within a minute and `deploy.sh` reloads FPM on every release anyway.

### Consequences

- A fresh clone on a bare server boots; `deploy/deploy.sh --assets --seed` on an empty database is the whole first release (≈15 s in the rehearsal).
- In production a real exception shows the client only `500 — SERVER ERROR`; the full trace is in the daily-rotated `storage/logs/laravel-*.log`.
- `tests/Feature/Production/ProductionReadinessTest.php` (19 tests) pins every item above; the full suite on the final tree is recorded in `docs/CURRENT-STATUS.md`.
- Known and left alone: `/expenses/create` and `/cash/handovers/create` fall into a show route with a non-numeric id and end in a 500 (the entry routes are `/expenses/new` and `/cash/handovers/new`; nothing links to the broken form) — a 404 would be tidier, another pass; `phpunit.xml` still carries two harmless `TELESCOPE_ENABLED`/`PULSE_ENABLED=false` lines.
