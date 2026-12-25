# UI/UX Modernization — Screen Audit

> **Companion of** `docs/uiux-modernization-progress.md`.
> Source of truth: `routes/web.php` + `resources/views/livewire/**` (92 blade files inventoried on branch `uiux/phase-1-shell-reland` @ `683b2c8`).
>
> **Status vocabulary** (strict — a screen is only "Done" after its row's Verification column actually ran; CSS tokens landing does NOT complete a screen):
> - **Not started** — no modernization applied to this screen yet
> - **Partial** — benefits from tokens/shell/components but screen itself untouched
> - **Adopted** — screen uses the new `x-ui.*` kit / patterns
> - **Done** — adopted AND verification column executed
>
> Frequency priorities: **P0** daily core · **P1** regular operations · **P2** occasional/admin · **PRINT** print transport (out of UI scope — layout untouched by design).

---

## Baseline findings (2026-12-02, branch tip `683b2c8`)

| Finding | Count | Implication |
|---|---|---|
| Livewire view files (excl. ui kit) | 92 | audit surface |
| Screens with `<table>` | 43 | scope D table standardization is the largest block |
| Screens with `wire:loading` states | 39 | loading baseline exists; needs consistent pattern |
| Screens with `dark:` classes | 76 | dark mode present but **completeness unverified** |
| Screens still containing `indigo-*` | 8 | brand inconsistency (brand = emerald ramp) |
| Screens using new `x-ui.*` components | **0** | kit exists (steps 3–4) but **zero adoption** |
| Hand-rolled "old style" button/card patterns | 70 | scope C/D adoption needed per screen |

> **2026-12-24 (scope C session):** the "0 adoption" figure above is the 2026-12-02 baseline. Scope C adopted the kit into **29 form views** in one pass (identity, organization, catalog, purchasing, settings, customers, transfers, returns, online orders, damage, courier); per-row IS/V columns below now reflect it.
> **2026-12-25 (scope D session):** scope D adopted the table kit into **41 of the 43 table surfaces** (PR #10 + #11, all on main); per-row IS/V columns now reflect it. Not adopted: `permission-matrix` (#30, kit-toggle blocker) and POS (`#3`, deferred to Phase 5).

Legend for the tables below: **CC** = Current condition, **RI** = Required improvements, **IS** = Implementation status, **V** = Verification, **RM** = Remaining issues.

---

## Shared infrastructure (not a screen, gates every screen)

| Item | CC | RI | IS | V | RM |
|---|---|---|---|---|---|
| App shell `layouts/app.blade.php` | Rewritten step 2 `cd230bb`: F-01 pre-paint theme bootstrap, collapsible sidebar + `$persist`, rail mode, sticky topbar, 9 groups / 23 verbatim permission gates, F-08 POST logout | — | **Implemented** (step 2) | Not run — no PHP/browser in sandbox; needs login-flow visual pass per 5 roles | §7.2 default-collapsed decision pending |
| Auth layout `layouts/auth.blade.php` | Rewritten step 3 `08e413e`, same tokens, logic untouched | — | **Implemented** (step 3) | Not run — needs login render check | — |
| Component kit v1 (button/input/card/badge/field/error/label) | Built step 3 | — | **Built, 0 adopted** | Compile grep passed at step 3 | Adoption per screen below |
| Overlay/data kit (table/confirm/slide-over/tooltip/KPI/toast/skeleton) | Built step 4 | — | **Built, 0 adopted** | Compile grep passed at step 4 | Adoption per screen below |
| Design tokens + v4 compat `app.css` | Step 1 `cf150e1`, merged to main | — | **Done** | Build green 63.82 kB + grep | — |
| Print layouts (`layouts/print`, receipts 58/80mm/A4, slips) | Untouched by design | none | **Out of scope** | n/a | Keep page-for-print CSS stable |

---

## P0 — Daily core screens

| # | Screen (view) | CC | RI | IS | V | RM |
|---|---|---|---|---|---|---|
| 1 | **Login** `auth/login` | Old-style form: `indigo-500` focus rings (off-brand), hand-rolled inputs/errors; sits in new auth layout | Tokenize inputs → `x-ui.input`/`field`/`error`; brand focus ring; wire:submit loading state | **Adopted** (`674551e`, scope A–B reland) | Pending — render + submit visual check outside sandbox | — |
| 2 | **Dashboard** `auth/dashboard` | Welcome card + 3 session cards, old `shadow` cards, `indigo-600` "switch role" link; no KPI/chart, no empty/loading states | Rebuild with `x-ui.card` + `x-ui.kpi`; role-scoped quick actions; empty state; **no fabricated metrics** — only existing data (active role, branch, session info) | **Adopted** (`0d92a39`, scope B) | Pending — visual check all 5 roles outside sandbox | — |
| 3 | **POS** `sales/pos/point-of-sale` + `checkout` | Old alert boxes (`green-50`/`red-50`), hand-rolled scan input, dense table; old cards | Tokenize alerts, scan field → kit; cart table → `x-ui.table` family; confirm dialogs via kit; keep barcode-scan JS wiring untouched | **Not started (D boundary: deferred to Phase 5)** — POS is cashier-critical, out of D's sweep order | Scan/checkout flow visual check; POS is cashier-critical — regression risk highest | 0 of ~4 views adopted |
| 4 | **Products list** `catalog/products/list` | Consistent hand-rolled: emerald header button, filter card (search/category/status), table + pagination | Filter card → kit inputs/selects; table → `x-ui.table.*`; header button → `x-ui.button`; empty/loading states | **Adopted (scope D 2026-12-25)** — filter card on card/filter-bar/field, table + badges + skeleton rows + token pagination; indigo Edit link → brand | Pending — filter round-trip + visual (structural + build green; PHP runtime outside sandbox) | — |
| 5 | **Product create/edit** `catalog/products/create\|edit` | Hand-rolled form fields, inline validation errors | Kit form primitives; sticky action bar; keep validation + size-matrix logic untouched | **Adopted (scope C 2026-12-24)** — fields/labels/errors on kit; datalist + size chips logic untouched | Pending — form submit round-trip (structural + build green; PHP runtime outside sandbox) | — |
| 6 | **Product view** `catalog/products/view` (embeds prices manager) | Old detail cards; embedded PriceManager Livewire styled independently | Detail layout with kit cards; price manager table → kit | **Adopted (prices manager, scope D)** — price-history table on kit + set-price form fields/errors on kit (`@error` preserved via `x-ui.error`); view detail cards pending (Phase 5) | Pending — embedded component renders inside (structural + build green) | view page untouched (Phase 5 detail) |
| 7 | **Stock availability** `inventory/stock/availability` | Hand-rolled filter + table | Table kit + badges; loading skeleton | **Adopted (scope D)** — filter card on kit, table + §3.1 badges + skeleton rows + token pagination; product-gated size select preserved | Pending — visual | — |
| 8 | **Stock overview** `inventory/stock/overview` | Same pattern as #7 | Same as #7 | **Adopted (scope D)** — branch count cards on kit card, reservation summary on amber tokens, stock-by-product table on kit | Pending — visual | — |
| 9 | **Customers list** `customers/list` | Hand-rolled filter/search + table | Table kit + status badges | **Adopted (scope D)** — filter card + WF-25 duplicates banner on amber tokens + table + type/status badges (Online=emerald dot, Walk-in=gray) + skeleton | Pending — visual | — |
| 10 | **Customer create/edit/view** | Hand-rolled forms + detail cards | Form kit; view → detail cards | **Adopted (forms scope C; view tables scope D)** — purchase + return history tables on kit; customer info card + status badges on kit | Pending — form submit round-trip + visual | view detail cards on kit; no further table work |
| 11 | **Garments list + lookup** `inventory/garments/list\|lookup` | Hand-rolled tables w/ scan-lookup field | Table kit; lookup field → kit; keep scan JS | **Adopted (list, scope D)** — table + §3.1 status badges (damaged/missing=red) + skeleton; lookup is a scan-field screen (no table) — untouched, pending | Lookup interaction check | lookup field → kit deferred (E or Phase 5) |

## P1 — Regular operations screens

| # | Screen (view) | CC | RI | IS | V | RM |
|---|---|---|---|---|---|---|
| 12 | **Purchases list** `purchasing/purchases/list` | Hand-rolled filter + table + status badges (inconsistent badge colors) | Table kit; unified status badge palette (`success/warning/danger/info` tokens) | **Adopted (scope D)** — filter card on kit, table + badges unified to §3.1 (draft=gray, confirmed/partial=amber, received=emerald, cancelled=red), admin-gated cost column + `hasRole` colspan verbatim | Pending — visual | — |
| 13 | **Purchase create/edit** | Long hand-rolled form; line-item add/remove | Form kit; line-item styling; keep calculation logic untouched | **Adopted (forms scope C; grids scope D)** — line-item grids tokenized on the compact boundary (kit tokens on the table surface, cell controls stay compact); status badges on kit; confirm button brand / cancel red | Pending — line add/remove regression | business math untouched |
| 14 | **Purchase view + Receive goods** `purchasing/purchases/view`, `receiving/form` | Detail cards + receive form hand-rolled | Detail kit; receive form kit; keep WF-2 step gates | **Adopted (D)** — purchase view line-items + goods-receipts tables on kit (`tfoot` + View All preserved), status badges on kit; receiving/form receive-quantities table on kit with `@disabled` row opacity + per-row `@error` verbatim | Pending | WF-2 step gates + `canBeReceived()` disables preserved |
| 15 | **Suppliers CRUD** `purchasing/suppliers/*` (4 views) | Standard hand-rolled list/forms | List → table kit; forms → form kit | **Adopted (forms scope C; list scope D)** — list table + badges + skeleton on kit | Pending | status card + action buttons preserved |
| 16 | **Goods receipts** `purchasing/receiving/list\|view` | Hand-rolled table + detail | Table + detail kit | **Adopted (scope D)** — list table + search card + skeleton on kit; view identity table on kit (admin cost column verbatim) | Pending | — |
| 17 | **Transfers** `transfers/list\|create\|view\|receive` (4 views) | Hand-rolled tables/forms; dispatch-note is print (out of scope) | Table + form kit; keep WF-3 state machine untouched | **Adopted (list/view/receive scope D; create scope C)** — list table + ADR-018-locked date filters + online-order chip on amber tokens; view items table + action buttons; receive dispatched-items table + received-row highlight | Pending — scan/quantity mode round-trip | WF-3 untouched; mode radios on kit radio |
| 18 | **Returns** `returns/list\|initiate\|view` | Hand-rolled | Table + form kit | **Adopted (list/view scope D; initiate forms C + tables D)** — list table + refund-state badges on kit; view returned-items + linked-damage tables + per-state action buttons + 3 modals on tokens; initiate candidate/item tables on kit | Pending | selected/defective checkbox bindings preserved |
| 19 | **Online returns** `returns/online/*` (3 views) | Hand-rolled | Same as #18; keep branch-scope visibility logic untouched | **Adopted (list/view scope D; initiate C+D)** — list table + Path/State badges + number-lookup card on kit; view 4 tables (items/routing/damage/cash-ledger) + Path A/B actions + 3 modals + two-legged ledger on kit | Pending | WF-11 gates + eligibility banner untouched |
| 20 | **Online orders** `online/orders/list\|create\|view` (3 views) | Hand-rolled | Table + form kit; dispatch-slip is print (out of scope) | **Adopted (list/view scope D; create scope C)** — list table + in-flight badges (stages share amber, detail in label) + ADR-018 date filters; view items + linked-returns tables, timeline dots, 5 modals + lifecycle buttons on tokens | Pending | per-row `wire:change` + conditional disabled select preserved |
| 21 | **Users CRUD** `identity/users/*` (4 views) | Hand-rolled; role chips ad-hoc | Table + form kit; chips → `x-ui.role-chip` | **Adopted (forms scope C; list/view scope D)** — list table + role/status badges on kit + skeleton; view profile/status cards on kit + login-activity table on kit | Pending | status-panel action buttons kept hand-rolled (no kit warning variant); embedded components untouched |
| 22 | **Garment view/history** `inventory/garments/view\|history` | Hand-rolled detail + history table | Detail cards + table kit | **Not started** | — | — |
| 23 | **Reservation board** `inventory/stock/reservation-board` | Hand-rolled board | Table kit + badges | **Adopted (scope D)** — per-branch tables on kit with title bar, reservation-ref chips on amber badges, source filter on kit select | Pending | manual-release semantics untouched |
| 24 | **Cross-branch browser** `inventory/stock/cross-branch-browser` | Hand-rolled | Table kit | **Adopted (scope D)** — filter card on kit, aggregate table with numeric count columns on kit, card-based empty state | Pending | — |

## P2 — Occasional / admin screens

| # | Screen (view) | CC | RI | IS | V | RM |
|---|---|---|---|---|---|---|
| 25 | **Audit list/view** `audit/list\|view` | Hand-rolled table + detail | Table kit + JSON pretty view styling | **Adopted (list, scope D)** — admin filter card (incl. date range) + table + category badges on kit; audit/view detail pending (Phase 5) | Pending | — |
| 26 | **Branches** `organization/branches/*` (3 views) | Hand-rolled | List + form kit | **Adopted (forms scope C; list scope D)** — list table + type badges (online channel=emerald dot) + skeleton on kit | Pending | stock-location sub-form adopted; `@can('manageStockLocations')` verbatim |
| 27 | **Fiscal years** `organization/fiscal-years/*` (3 views) | Hand-rolled | List + form kit | **Adopted (create scope C; list scope D)** — list table on kit, active-FY banner on brand tokens, inactive=amber (pending-activation) documented | Pending | Flatpickr date-picker JS deferred (documented) |
| 28 | **Courier settlements** `courier/settlements/*` (3 views) | Hand-rolled | List + form kit; policy-gated surface unchanged | **Adopted (list/view/create scope D; form fields scope C)** — list table + settlement badges on kit; view lines table + match badges + short/over amounts; create statement-line grid on compact boundary + match-preview table on kit | Pending | WF-16 untouched; statement-line cell controls stay compact |
| 29 | **Damage flows** `damage/*` (6 views: list/create/view/board/console/browser) | Hand-rolled; densest module | Table + form + console kit; keep WF-12 gates | **Adopted (list/view/board/console/browser scope D; create forms scope C)** — list table + WF-12 status badges; view movement-chain table + pipeline steps on brand; board 3 tables; browser table + blocked-status badges; console decision-queue table + modals on tokens | Pending | WF-12 gates + movement preview untouched |
| 30 | **Permission matrix** `identity/roles/permission-matrix` | Hand-rolled matrix grid | Matrix styling on tokens; toggles → `x-ui.toggle`; read-only semantics preserved | **Not started (C and D both skipped deliberately)** | — | kit toggle puts attributes on the label wrapper, not the input — adopting it would break `wire:model`; needs kit enhancement first (documented; scope D confirmed the blocker stands) |
| 31 | **Role assignment / override** (embedded) `identity/roles/assignment\|override` | Embedded hand-rolled | Form kit | **Adopted (scope C)** — select/radio/input/button/error on kit; Active chip → badge | Pending | grant/revoke semantic kept via dynamic button variant (`primary`/`danger`) |
| 32 | **Role switcher** `auth/role-switcher` | Hand-rolled cards | Card kit | **Not started** | — | — |
| 33 | **Password change / force-change** `identity/password/*` | Hand-rolled forms; force-change is a hard gate | Form kit; keep redirect logic | **Adopted (scope C)** — both forms on kit; hard-gate redirect + logout POST untouched | Pending | requirements info box kept (no kit alert primitive) |
| 34 | **Labels print** `purchasing/labels/print` | Form hand-rolled | Form kit; print-sheet out of scope | **Adopted (form, scope C)** — radios/selects/inputs/checkbox on kit; inline preview untouched | Pending | print sheet + `printSheetUrl()` untouched; narrow inputs use `w-40!` to beat `.input w-full` |
| 35 | **Printer settings** `settings/printer` | Hand-rolled form | Form kit | **Adopted (scope C)** | Pending | refund-approval-limit custom hints preserved verbatim |
| 36 | **Prices manager** (embedded) `catalog/prices/manager` | Embedded hand-rolled | Table kit | **Adopted (scope D)** — history table on kit with numeric money columns; set-price form on kit (`@error` → `x-ui.error`) | Pending — embedded render check | — |
| 37 | **POS checkout / print-receipt** `sales/pos/checkout\|print-receipt` | checkout hand-rolled; print-receipt semi-print | checkout → kit; print-receipt print surface minimal touch | **Not started (D boundary: deferred to Phase 5)** | — | — |

## Off-brand class debt (indigo / blue / inconsistent greens)

| Location | Issue | Status |
|---|---|---|
| `auth/login` | `indigo-500` focus rings | **Fixed** (scope A–B, `674551e` — brand focus ring) |
| `auth/dashboard` | `indigo-600` "switch role" link | **Fixed** (scope B, `0d92a39`) |
| All 41 scope-D table files | indigo/blue/purple/teal/orange/slate/green/yellow hand-rolled chips, links, buttons, banners | **Swept in scope D (2026-12-25)** → brand/amber/emerald/red/gray kit variants; zero off-brand leftovers in the 41 files (verified by sweep) |
| Pre-existing detail/form views outside D's charter (e.g. `suppliers/view`, `users/edit`, `password/*`, `garments/view\|history`, `products/view`, `roles/override`, `printer`) | residual `emerald-*` focus rings + green accents | Deferred — picked up by scopes E–H or the Phase 5 detail pass (audit rows #5/#10/#21/#22/#26/#33/#35) |

## Cross-cutting scope checklist (from plan docs/22 + MISSION)

- **A Shell** — implemented (step 2), integration verification pending. §7.2 default-collapsed decision pending.
- **B Dashboard** — DONE (`0d92a39`, scope A–B reland); loading states n/a — no async data on this screen.
- **C Forms** — **DONE 2026-12-24**: 29 form views adopted (field/input/select/textarea/checkbox/radio/button/card/label/error/badge). Scope boundaries: line-item compact cell controls + all list filters stay with D; POS checkout with Phase 5; permission-matrix toggles blocked by kit-toggle passthrough limitation (documented in row #30); Tom Select / Flatpickr JS deferred (needs npm deps + runtime verification).
- **D Tables** — **DONE 2026-12-25**: 41 of 43 table surfaces adopted (PR #10 + #11 merged). 39 files on `x-ui.table.table/wrapper/th/td/row-actions/empty`, 3 compact editable grids on the token boundary (purchases create/edit, settlements create); badges unified to the single §3.1 mapping (in-flight=amber, completed=emerald, problem=red, closed-off=gray; online order in-flight stages share amber with stage detail in the label — documented); skeleton rows on filtered lists; token pagination footers; off-brand sweep across all 41 files. NOT adopted: permission-matrix (#30, kit-toggle blocker) and POS (#3/#37, Phase 5). No column-sort affordances added — sort needs Livewire component sort state (PHP), out of Blade-only scope (documented).
- **E Interactive** — kit built (confirm/slide-over/tooltip/toast); adoption 0 screens.
- **F Auth pages** — layout done; login adopted (`674551e`) + password change/force-change adopted (scope C 2026-12-24); role-switcher cards pending (B/E).
- **G Responsive 1440/1280/768/390/360** — not verified (no browser tooling in sandbox); markup uses sm:/md:/lg: prefixes; formal verification must be recorded as pending or done outside sandbox.
- **H Dark mode** — 76/92 files carry `dark:`; completeness pass pending (focus on inputs/modals/dropdowns/alerts/tables).

---

## Verification discipline note

The sandbox has **no PHP, Composer, or browser-automation tooling**. Therefore:
- `php artisan test` cannot run here — recorded as "pending (outside sandbox)", never claimed passing.
- `vite build` CAN run via npm/bun — every commit's compiled output is grep-verified before push.
- Visual/interaction verification runs after merge on a real environment; this audit's Verification column will be updated then.

**Scope C verification actually executed (2026-12-24):** (1) scripted structural checks over all 29 changed files — balanced Blade directives, HTML tag balance, kit-component resolution, zero wire-directive regressions (`wire:model/submit/click/key/loading/target/keydown/change/input/navigate/confirm` counts equal or verified), zero gate regressions (`@can`/`hasRole`/`@unless`/`@switch`); (2) `npm ci` + `vite build` green (CSS 64.27 kB) with compiled-output grep for every newly relied-upon utility (`.input` shim, `accent-brand-600`, `w-40!`, `max-w-2xl!`, card tokens). **Not executed:** Pest suite, Pint, `route:list`, visual passes — pending outside sandbox per iron rule 8.

**Scope D verification actually executed (2026-12-25, re-run on the merged tree `3a3a39b`):** (1) scripted structural checks over all 41 changed files vs the pre-scope-D baseline `1d66cd4` — wire/@error counts equal or +1 where skeleton rows add `wire:loading.remove.delay` (additive), gates equal or intentional `@switch`→`@php match` conversions listed per file, Blade/HTML/kit tag balance, kit-component resolution, off-brand class sweep (zero leftovers in the 41 files); directive-count deltas verified against a recorded per-file baseline manifest (e.g. online orders view wire=61 err=3 preserved exactly); (2) `npm ci` + `vite build` green on the merged tree (CSS 62.77 kB — smaller than scope C's 64.27 kB as hand-rolled color variants dropped) with compiled-CSS grep for every newly relied-upon utility (`tabular-nums`, important-suffix variants `text-red-600!`/`text-brand-700!`/`text-gray-900!`, `dark:bg-amber-950/50`, `dark:hover:bg-gray-800/60`, `divide-border`, `ring-brand-100`, `animate-pulse`, `scrollbar-thin`, `max-w-xs`). **Not executed:** Pest suite, Pint, `route:list`, visual passes — pending outside sandbox per iron rule 8.
