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
| 1 | **Login** `auth/login` | Old-style form: `indigo-500` focus rings (off-brand), hand-rolled inputs/errors; sits in new auth layout | Tokenize inputs → `x-ui.input`/`field`/`error`; brand focus ring; wire:submit loading state | **Partial** (layout new, form old) | Render + submit visual check | Focus ring still indigo |
| 2 | **Dashboard** `auth/dashboard` | Welcome card + 3 session cards, old `shadow` cards, `indigo-600` "switch role" link; no KPI/chart, no empty/loading states | Rebuild with `x-ui.card` + `x-ui.kpi`; role-scoped quick actions; empty state; **no fabricated metrics** — only existing data (active role, branch, session info) | **Not started** | Visual check all 5 roles; empty-DB state | Indigo link; no states |
| 3 | **POS** `sales/pos/point-of-sale` + `checkout` | Old alert boxes (`green-50`/`red-50`), hand-rolled scan input, dense table; old cards | Tokenize alerts, scan field → kit; cart table → `x-ui.table` family; confirm dialogs via kit; keep barcode-scan JS wiring untouched | **Not started** | Scan/checkout flow visual check; POS is cashier-critical — regression risk highest | 0 of ~4 views adopted |
| 4 | **Products list** `catalog/products/list` | Consistent hand-rolled: emerald header button, filter card (search/category/status), table + pagination | Filter card → kit inputs/selects; table → `x-ui.table.*`; header button → `x-ui.button`; empty/loading states | **Not started** | Filters still trigger Livewire correctly after swap | — |
| 5 | **Product create/edit** `catalog/products/create\|edit` | Hand-rolled form fields, inline validation errors | Kit form primitives; sticky action bar; keep validation + size-matrix logic untouched | **Not started** | Form submit round-trip | — |
| 6 | **Product view** `catalog/products/view` (embeds prices manager) | Old detail cards; embedded PriceManager Livewire styled independently | Detail layout with kit cards; price manager table → kit | **Not started** | Embedded component renders inside | — |
| 7 | **Stock availability** `inventory/stock/availability` | Hand-rolled filter + table | Table kit + badges; loading skeleton | **Not started** | — | — |
| 8 | **Stock overview** `inventory/stock/overview` | Same pattern as #7 | Same as #7 | **Not started** | — | — |
| 9 | **Customers list** `customers/list` | Hand-rolled filter/search + table | Table kit + status badges | **Not started** | — | — |
| 10 | **Customer create/edit/view** | Hand-rolled forms + detail cards | Form kit; view → detail cards | **Not started** | — | — |
| 11 | **Garments list + lookup** `inventory/garments/list\|lookup` | Hand-rolled tables w/ scan-lookup field | Table kit; lookup field → kit; keep scan JS | **Not started** | Lookup interaction check | — |

## P1 — Regular operations screens

| # | Screen (view) | CC | RI | IS | V | RM |
|---|---|---|---|---|---|---|
| 12 | **Purchases list** `purchasing/purchases/list` | Hand-rolled filter + table + status badges (inconsistent badge colors) | Table kit; unified status badge palette (`success/warning/danger/info` tokens) | **Not started** | — | — |
| 13 | **Purchase create/edit** | Long hand-rolled form; line-item add/remove | Form kit; line-item styling; keep calculation logic untouched | **Not started** | Line add/remove regression | Business math must not change |
| 14 | **Purchase view + Receive goods** `purchasing/purchases/view`, `receiving/form` | Detail cards + receive form hand-rolled | Detail kit; receive form kit; keep WF-2 step gates | **Not started** | — | — |
| 15 | **Suppliers CRUD** `purchasing/suppliers/*` (4 views) | Standard hand-rolled list/forms | List → table kit; forms → form kit | **Not started** | — | — |
| 16 | **Goods receipts** `purchasing/receiving/list\|view` | Hand-rolled table + detail | Table + detail kit | **Not started** | — | — |
| 17 | **Transfers** `transfers/list\|create\|view\|receive` (4 views) | Hand-rolled tables/forms; dispatch-note is print (out of scope) | Table + form kit; keep WF-3 state machine untouched | **Not started** | — | — |
| 18 | **Returns** `returns/list\|initiate\|view` | Hand-rolled | Table + form kit | **Not started** | — | — |
| 19 | **Online returns** `returns/online/*` (3 views) | Hand-rolled | Same as #18; keep branch-scope visibility logic untouched | **Not started** | — | — |
| 20 | **Online orders** `online/orders/list\|create\|view` (3 views) | Hand-rolled | Table + form kit; dispatch-slip is print (out of scope) | **Not started** | — | — |
| 21 | **Users CRUD** `identity/users/*` (4 views) | Hand-rolled; role chips ad-hoc | Table + form kit; chips → `x-ui.role-chip` | **Not started** | — | — |
| 22 | **Garment view/history** `inventory/garments/view\|history` | Hand-rolled detail + history table | Detail cards + table kit | **Not started** | — | — |
| 23 | **Reservation board** `inventory/stock/reservation-board` | Hand-rolled board | Table kit + badges | **Not started** | — | — |
| 24 | **Cross-branch browser** `inventory/stock/cross-branch-browser` | Hand-rolled | Table kit | **Not started** | — | — |

## P2 — Occasional / admin screens

| # | Screen (view) | CC | RI | IS | V | RM |
|---|---|---|---|---|---|---|
| 25 | **Audit list/view** `audit/list\|view` | Hand-rolled table + detail | Table kit + JSON pretty view styling | **Not started** | — | — |
| 26 | **Branches** `organization/branches/*` (3 views) | Hand-rolled | List + form kit | **Not started** | — | — |
| 27 | **Fiscal years** `organization/fiscal-years/*` (3 views) | Hand-rolled | List + form kit | **Not started** | — | — |
| 28 | **Courier settlements** `courier/settlements/*` (3 views) | Hand-rolled | List + form kit; policy-gated surface unchanged | **Not started** | — | — |
| 29 | **Damage flows** `damage/*` (6 views: list/create/view/board/console/browser) | Hand-rolled; densest module | Table + form + console kit; keep WF-12 gates | **Not started** | — | — |
| 30 | **Permission matrix** `identity/roles/permission-matrix` | Hand-rolled matrix grid | Matrix styling on tokens; toggles → `x-ui.toggle`; read-only semantics preserved | **Not started** | — | — |
| 31 | **Role assignment / override** (embedded) `identity/roles/assignment\|override` | Embedded hand-rolled | Form kit | **Not started** | — | — |
| 32 | **Role switcher** `auth/role-switcher` | Hand-rolled cards | Card kit | **Not started** | — | — |
| 33 | **Password change / force-change** `identity/password/*` | Hand-rolled forms; force-change is a hard gate | Form kit; keep redirect logic | **Not started** | — | — |
| 34 | **Labels print** `purchasing/labels/print` | Form hand-rolled | Form kit; print-sheet out of scope | **Not started** | — | — |
| 35 | **Printer settings** `settings/printer` | Hand-rolled form | Form kit | **Not started** | — | — |
| 36 | **Prices manager** (embedded) `catalog/prices/manager` | Embedded hand-rolled | Table kit | **Not started** | — | — |
| 37 | **POS checkout / print-receipt** `sales/pos/checkout\|print-receipt` | checkout hand-rolled; print-receipt semi-print | checkout → kit; print-receipt print surface minimal touch | **Not started** | — | — |

## Off-brand class debt (indigo / blue / inconsistent greens)

| Location | Issue |
|---|---|
| `auth/login` | `indigo-500` focus rings |
| `auth/dashboard` | `indigo-600` "switch role" link |
| 6 further files containing `indigo-*` | token sweep needed (grep `indigo-` on adoption of each) |

## Cross-cutting scope checklist (from plan docs/22 + MISSION)

- **A Shell** — implemented (step 2), integration verification pending. §7.2 default-collapsed decision pending.
- **B Dashboard** — not started; use only real, existing data.
- **C Forms** — kit built; adoption 0 screens.
- **D Tables** — kit built; adoption 0 of 43 table screens.
- **E Interactive** — kit built (confirm/slide-over/tooltip/toast); adoption 0 screens.
- **F Auth pages** — layout done; login/role-switcher/password forms still old-style.
- **G Responsive 1440/1280/768/390/360** — not verified (no browser tooling in sandbox); markup uses sm:/md:/lg: prefixes; formal verification must be recorded as pending or done outside sandbox.
- **H Dark mode** — 76/92 files carry `dark:`; completeness pass pending (focus on inputs/modals/dropdowns/alerts/tables).

---

## Verification discipline note

The sandbox has **no PHP, Composer, or browser-automation tooling**. Therefore:
- `php artisan test` cannot run here — recorded as "pending (outside sandbox)", never claimed passing.
- `vite build` CAN run via npm/bun — every commit's compiled output is grep-verified before push.
- Visual/interaction verification runs after merge on a real environment; this audit's Verification column will be updated then.
