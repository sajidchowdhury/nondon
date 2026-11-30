# 22 — UI/UX Audit & Modernization Plan

> Status: **FOR REVIEW — no code has been modified.**
> Scope: visual + usability modernization of the Nondon ERP frontend only.
> Backend, routes, Livewire business logic, policies, permissions, database, and
> workflows are **unchanged** (see §6 Functional Integrity Contract).
> Once this document is approved, implementation proceeds phase-by-phase
> (§5), one merged phase at a time.

---

## 1. Audit Report

### 1.1 Method and evidence

Audited directly from the repository (`main` @ `3c32d4776`):

- `composer.json`, `package.json`, `vite.config.js`, `tailwind.config.js`, `postcss.config.js`
- `routes/web.php` (complete route map), `app/` module tree, `app/Shared/`
- `resources/views/layouts/{app,auth,print}.blade.php` (all three layouts)
- `resources/css/app.css`, `resources/js/app.js`, `resources/views/components/` (complete)
- Sampled Livewire views: `livewire/auth/dashboard`, `livewire/catalog/products/{list,create}`
- `docs/21-dependency-audit-notes.md` (toolchain state, Laravel 12 deferral, test volume)

Not yet sampled view-by-view: POS console, purchase/receiving flows, returns,
damage board/console, transfers, online orders, audit, identity forms. These are
audited at the start of the phase that redesigns them (§5). Print layouts are
listed but intentionally excluded from redesign scope (R-06).

### 1.2 Verified stack inventory

| Layer | Installed (verified) | Notes |
|---|---|---|
| PHP / Laravel | PHP ^8.3, Laravel `^11.31` (lock: 11.57.2) | Major upgrade to 12 deliberately deferred (docs/21) — stays deferred |
| Livewire | `^3.5` | Full-page components everywhere; `wire:navigate` already in use |
| Spatie permission | `^6.4` | Nav + data access fully policy/permission-gated |
| Tailwind CSS | `^3.4.15` (config-file based) + `@tailwindcss/forms` + autoprefixer + PostCSS | **Must move to 4.x to adopt Flux 2** (Flux is built on Tailwind 4) |
| Vite | `^6.4.6`, `laravel-vite-plugin 1.1.1` | Node 20 alpine in Docker; Vite 6 satisfies TW4 plugin |
| Alpine.js | `^3.14.7` + `@alpinejs/persist` — installed but **never manually started** | Livewire 3 bundles its own Alpine; zero `x-data` usage in any view today |
| Testing | Pest 3 (+ Laravel + Livewire plugins), ~1500 tests | View-level `assertSee` assertions exist — a regression constraint |
| Other | axios, picqer barcode generator, Pint | axios currently unused for UI features |

### 1.3 Screen inventory (from `routes/web.php`)

~78 route endpoints: **~70 interactive screens** across 13 modules + **~8 print surfaces**
(58mm/80mm/A4 receipts, dispatch notes, label sheets) served by `layouts/print.blade.php`.

| Module | Screens | Current pattern |
|---|---|---|
| Identity | Login, role switcher, password change/force, users CRUD (4), permission matrix | List + page-form pattern |
| Organization | Branches (3), fiscal years (3) | List + page-form pattern |
| Catalog | Products CRUD (4), garments (4) | List + page-form pattern |
| Inventory | Stock availability/overview/reservations/cross-branch, garment history | Browsers/boards |
| Purchasing | Suppliers CRUD (4), purchases CRUD + receive (5), goods receipts (2), labels, printer settings | List + page-form pattern |
| Sales | POS console, receipt printing | Specialized full-screen UI |
| Customers | CRUD (4) + merge tool | List + page-form pattern |
| Online | Orders (3) + dispatch slip, courier settlements (3) | List + page-form pattern |
| Returns | Physical (3 + receipt), online (3) | Lists + initiation flows |
| Damaged stock | List, report, inspection board, disposition console, blocked browser, view (6) + POST APIs | Boards/consoles |
| Transfers | List, create, view, receive, dispatch note | List + wizard-ish create |
| Audit | List, view | List + detail |
| Dashboard | 1 | Placeholder (see F-05) |

### 1.4 Findings

Severity: **[H]** high, **[M]** medium, **[L]** low.

**F-01 [H] No application shell — flat top navbar with ~20 inline links.**
`layouts/app.blade.php` renders a horizontal `md:flex` link row. Consequences:
unordered information architecture, oversized navigation (violates the design
brief), and — critically — the links are `hidden md:flex`, so **mobile users have
no navigation at all** (no hamburger, no drawer). Role badge + logout survive,
but the app is effectively un-navigable on phones.

**F-02 [H] Component library is effectively zero.** Exactly one Blade component
exists (`components/nav-link.blade.php`). Every input, label, error, button,
table cell, badge, card, and page header is hand-copied utility strings across
~70 views. A single input carries the same ~10-class string pasted dozens of
times. This is the root cause of every inconsistency below and the biggest
maintainability risk.

**F-03 [M] Color system drift.** Brand palette is `nondon` (emerald ramp) in
`tailwind.config.js`, with a comment explicitly avoiding indigo/blue. But live
markup uses **indigo** (role badge in navbar, role-switch links, Edit action
links) and plain `gray` neutrals. Two accents + inconsistent neutrals = no
hierarchy.

**F-04 [M] Tables lack professional data-grid features.** Current pattern
(sampled `products/list`): search + two filter selects, no column sorting, no
row-action menu (raw inline links, mixed emerald/indigo), no bulk actions, no
loading state (only per-button `wire:loading` on forms), pagination via default
`->links()` views (unstyled vs. shell), no mobile card fallback (table just
scrolls horizontally). Empty states are a single gray sentence.

**F-05 [H] Dashboard is placeholder, not a dashboard.** Three session cards
(role, branch, status) + literal "Phase 0: Project Setup — Complete" text. Zero
business KPIs despite rich underlying data (sales, stock, transfers, returns,
damage, online orders, goods receipts).

**F-06 [M] Forms are hand-rolled and inconsistent in capability.** Page-level
forms with `wire:submit`, inline `@error` — good bones — but no searchable
selects (`datalist` misuse in product create), no date pickers, no grouped
fieldsets, no slide-over pattern, no confirmation dialogs on destructive
actions, no toasts (inline flash divs only), label/asterisk/hint styling varies
per view.

**F-07 [M] Dark mode configured but inconsistent and untogglable.**
`darkMode: 'class'` set; every view carries hand-paired `dark:` classes, but no
toggle exists and correctness of all pairs is unverified. Also unusable as
written for a cohesive dark theme.

**F-08 [M] Hidden coupling: logout is `wire:click="logout"` on the layout.**
Every full-page component must therefore implement a `logout()` method for the
navbar button to work. A named `POST /logout` route already exists. This is a
design smell the shell redesign will remove (UI-layer only change; endpoint
already in backend).

**F-09 [L] Breadcrumbs, page metadata, global search, notifications, user menu
absent.** Topbar right side = role badge + text + logout link. No dropdown user
menu, no branch context indicator beyond dashboard card, no breadcrumb trail.

**F-10 [L] Accessibility gaps.** No skip-to-content link; icon-only actions
depend on text links today (low risk) but future icon buttons need `aria-label`s;
focus visibility relies on browser defaults; contrast of `text-indigo-600` links
and amber-on-gray badges unverified. Typography has no enforced scale (sizes
chosen ad hoc per view).

**F-11 [L] Utility-level risks if Tailwind 4 is adopted.** TW4 renames default
scale steps (`shadow` → `shadow-sm`+`shadow-xs`, `rounded` → `rounded-sm`+
`rounded-xs`, ring default 3px → 1px) and changes default `border` color from
`gray-200` to `currentColor`. Raw utility markup in ~70 views will silently
shift unless a compatibility layer is shipped first (§3.4 mitigations).

**F-12 [L] Performance posture is good but monitorable.** Vite 6 build, 61
modules, no charts/JS bloat, `wire:navigate` SPA mode. Adding ApexCharts and
searchable selects must not regress this: lazy-load chart bundles on the
dashboard only, and destroy chart instances on navigation.

---

## 2. Technology Evaluation & Recommendation

### 2.1 Compatibility matrix

| Candidate | Verdict | Evidence |
|---|---|---|
| **Flux UI 2 (free, `livewire/flux`)** | **Adopt** | Livewire 3 ✓, Laravel 11 ✓. Built on Tailwind 4 → forces the TW3→4 upgrade (managed, see 2.2). Free tier covers base primitives (button, input, select, textarea, checkbox, radio, toggle, field/label/error, heading/text, card, badge, avatar, dropdown, modal, drawer, tooltip, callout, separator, icon). Exact component set re-verified at Phase 1 install. |
| Flux Pro | **Not required** | Paid license. Gaps in free tier are filled by our own Blade kit (2.3) — which ERP tables need anyway. Decision reversible if a Pro license is ever purchased. |
| **Tailwind CSS 4** | **Adopt (upgrade from 3.4)** | Required by Flux. Vite 6 ✓ (`@tailwindcss/vite`), Node 20 ✓ (Docker), `@tailwindcss/forms` and `postcss.config.js` retired. Migration via compatibility layer (§3.4) so the ~70 existing views keep rendering before their phase rebuilds them. |
| **Alpine.js** | **Adopt (already present)** | Livewire 3 ships Alpine; we keep the existing rule: **never start a second Alpine instance** (documented regression in `app.js`). Components use `x-data` freely from now on. |
| **Lucide Icons** | **Adopt** | `mallardduck/blade-lucide-icons` (composer, Blade `<x-lucide-*>`), zero build config; also aliased into Flux's icon system. Replaces mixed/no iconography. Exact package/version pinned at Phase 1. |
| **ApexCharts** | **Adopt** | npm `apexcharts`; one thin Blade wrapper (`x-chart`) + lazy import. No Livewire-specific package exists; a 50-line wrapper is the standard pattern. Re-init on `wire:navigated`, destroy on navigate-away. |
| Searchable selects | **Tom Select** | npm `tom-select`; lightweight, keyboard accessible, no jQuery. Init via Alpine `x-init` on `[data-searchable]` selects. |
| Date pickers | **Flatpickr** | npm `flatpickr`; lightweight; wires into Livewire via input events. (Flux Pro's date-picker is out of scope per 2.1.) |
| **Inter typography** | **Adopt** | `@fontsource-variable/inter` (self-hosted via npm — no CDN dependency, ERP-friendly), wired as Tailwind `--font-sans`. |
| Choices.js, Pickr, Chart.js, DOM autoprefixer alternatives | Rejected | Duplicate capability of the above; avoid dependency bloat per audit brief. |

**Net new dependencies (all pinned at Phase 1):** composer `livewire/flux` +
`mallardduck/blade-lucide-icons`; npm `tailwindcss@^4`, `@tailwindcss/vite`,
`livewire-flux` (Flux npm assets), `@fontsource-variable/inter`, `apexcharts`,
`tom-select`, `flatpickr`. **Removed:** `@tailwindcss/forms`, `autoprefixer`,
`postcss` (as config), `tailwind.config.js`. No duplicate capabilities added.

### 2.2 Tailwind 3 → 4 migration mechanics (Phase 1 detail)

1. `vite.config.js`: add `@tailwindcss/vite` plugin; keep `laravel-vite-plugin` as-is.
2. Delete `postcss.config.js`, `tailwind.config.js`, `@tailwindcss/forms`.
3. `resources/css/app.css`: `@import "tailwindcss";` + `@source` directives
   (Blade views + `app/Modules/**/*.php` + `app/Livewire` are outside TW4's
   default detection), `@custom-variant dark` for class-mode dark, `@theme`
   tokens (§3.1), `@utility scrollbar-thin` (migrated from current CSS).
4. **Compatibility layer** (prevents F-11 regressions across un-migrated views):
   - base rule restoring `border` default to gray-200;
   - `@utility` aliases for v3 shadow/rounded defaults where needed;
   - a `.input`/`.btn` component-class shim replicating today's hand-rolled
     styles so existing pages render unchanged until their phase swaps to Flux.
5. Verification: `npm run build` must transform with 0 errors; spot-check login,
   dashboard, products list, POS before any phase merge.

### 2.3 Free-Flux gaps → custom kit (built once, reused everywhere)

| Gap in Flux free | Our replacement (Blade, in `resources/views/components/`) |
|---|---|
| Data tables (sorting, bulk, row menus) | `<x-table>` kit: `<x-table.wrapper|table|th|td|badge|row-actions|empty|pagination>` |
| Toast notifications | `<x-toast>` + Alpine listener for Livewire `dispatch` events |
| Combobox / searchable select | `<x-searchable-select>` (Tom Select) |
| Date picker | `<x-date-picker>` (Flatpickr) |
| KPI cards, charts, page headers, filter bars, confirmation modal, slide-over | `<x-kpi>`, `<x-chart>`, `<x-page-header>`, `<x-filter-bar>`, `<x-confirm>`, `<x-slide-over>` |

### 2.4 Typography & fonts decision

Inter Variable, self-hosted. Numeric columns (`tabular-nums`) for all money/qty
columns in tables. Type scale in §3.1 enforced via components only.

---

## 3. Design System Specification

### 3.1 Design tokens (Tailwind 4 `@theme`)

| Token | Value | Usage |
|---|---|---|
| `--color-brand-*` | emerald ramp (current `nondon` palette) | Primary actions, active nav, focus rings |
| `--color-brand-600` | `#16a34a` | Primary buttons, links |
| Neutral | Tailwind gray ramp (unchanged) | Text, borders, surfaces — semantic aliases below |
| `--color-surface` | white / gray-900 dark | Cards, tables |
| `--color-border` | gray-200 / gray-700 | All borders (restores TW3 default in TW4) |
| Success / Warning / Danger / Info | emerald / amber / red / gray | Badges, callouts, toasts — no indigo/blue anywhere |
| `--font-sans` | Inter Variable, system fallbacks | Everything |
| Type scale | 12 / 13 / 14 (base) / 16 / 18 / 20 / 24 / 30 px | caption / small / body / emphasized / h4 / h3 / h2 / h1 |
| Spacing | 4px base scale; page gutter `p-4` mobile → `p-6 lg:p-8`; card `p-5`; section gap `gap-6` | Enforced via components |
| Radius | `rounded-md` controls, `rounded-lg` cards/modals, `rounded-full` badges/avatars | — |
| Shadows | `shadow-xs` cards (border-first), `shadow-lg` overlays | Flat, modern SaaS look |

**Status badge mapping (single source of truth for every module):**

| State | Variant |
|---|---|
| draft, inactive, archived | gray |
| pending, awaiting, in_progress, held, refund_held | amber |
| completed, approved, active, received, dispatched, paid | emerald |
| rejected, cancelled, blocked, failed, overdue | red |
| info-neutral states (e.g., low stock attention) | gray + amber dot |

### 3.2 Component inventory (Phase 1 deliverable set)

- **Layout:** sidebar shell, sidebar group/item, mobile drawer, topbar,
  breadcrumb, user menu, notification placeholder, branch/role context chip,
  flash/toast host, dark-mode toggle, footer (unchanged content).
- **Primitives:** button (primary/secondary/ghost/danger/icon × sm/md, loading
  + disabled states), input, select, textarea, checkbox, radio, toggle, label,
  error, field wrapper, card, badge (state variants), icon aliasing to Lucide.
- **Data:** table kit (§2.3), filter bar, pagination, empty state, loading
  skeleton rows, KPI card, chart wrapper.
- **Overlays:** confirmation modal, slide-over panel (right), toast, tooltip.
- **Forms:** searchable select, date picker, fieldset/section, read-only display
  field for view pages.

### 3.3 Application shell & information architecture

Replace the flat navbar (F-01) with a **collapsible sidebar + slim topbar**.
Every item keeps its **exact existing `@can` / `hasRole` gate** — the permission
logic is copied verbatim from `app.blade.php`, never weakened. Sidebar state
persisted via Alpine (`$persist`, package already installed).

```
OVERVIEW        Dashboard                        (auth — all)
SALES           POS                              (create SaleInvoice)
                Online Orders                    (viewAny OnlineOrder)
                Courier Settlements              (viewAny CourierSettlement)
RETURNS         Returns                          (viewAny SalesReturn)
                Online Returns                   (main_branch_admin | online | branch_supervisor)
CATALOG & STOCK Products                          (viewAny Product)
                Garments                         (viewAny Garment)
                Stock Availability / Overview / Reservations / All-Branch Stock
PURCHASING      Suppliers / Purchases / Goods Receipts (view-goods-receipts)
                Print Labels (print-labels)      
OPERATIONS      Transfers                        (viewAny TransferRequest)
                Damage Reports                   (viewAny DamageReport)
PEOPLE          Customers                        (create Customer)
                Users                            (viewAny User)
ORGANIZATION    Branches / Fiscal Years          (viewAny respective)
SYSTEM          Roles & Permissions              (assignRoles)
                Audit Log                        (main_branch_admin | branch_supervisor | online_supervisor)
                Printer Settings                 (manage-printer-settings)
```

**Topbar:** mobile menu button, breadcrumbs, (future) global search slot, dark
mode toggle, notification bell placeholder, branch/role chip, user dropdown
(profile, password change, switch role, logout via `POST /logout` — removes the
F-08 coupling). **Footer** unchanged, `mt-auto` sticky-bottom behavior kept.

### 3.4 Compatibility guarantees during migration

- The compat layer (§2.2.4) ships **inside Phase 1**, before any page is
  redesigned, so un-migrated pages render identically under TW4.
- Each phase leaves the app fully working: no phase straddles a broken state.
- Login and POS are verified after every phase (highest-risk surfaces).

---

## 4. Functional Integrity Contract (never changed)

1. **Routes & URLs** — every `routes/web.php` name and path preserved.
2. **Livewire components & properties** — no class renamed, no public property
   or action signature changed; views may reference them identically.
3. **Authorization** — every `@can`/`can()`/`hasRole`/policy check carried over
   verbatim into new markup. UI hides are additive to, never substitutes for,
   server-side policy enforcement.
4. **Validations & error payloads** — same rules; same `@error` bindings.
5. **Data & migrations** — zero schema changes; no new tables/columns for UI.
6. **Workflows** — WF-* flows (purchases, receiving, transfers, returns,
   damage, online orders, courier settlement) keep their steps, states, and
   confirmations.
7. **Print surfaces** — `layouts/print.blade.php` and the 8 print views are
   excluded from redesign; only token-level CSS variables may be introduced if
   explicitly tested per paper size.
8. **Tests** — Pest suite green after every phase. Where a redesign intentionally
   changes asserted strings/classes, tests are updated **in the same PR** with
   rationale in the commit body.
9. **Laravel major version** — stays on 11.x (docs/21 deferral stands).

---

## 5. Phased Implementation Plan

Each phase = one branch + one PR + full test run + manual browser verification
(desktop + mobile widths). Session estimates assume the project's established
"session breakdown" cadence.

### Phase 1 — Toolchain, design tokens, application shell  (est. 3–4 sessions)

| Deliverable | Detail |
|---|---|
| TW3 → TW4 | §2.2 mechanics + compat layer; delete config/postcss artifacts |
| Flux 2 install | `livewire/flux`, `php artisan flux:install`, npm assets, smoke test components |
| Lucide + Inter | blade-lucide-icons package; Inter via fontsource; type scale applied to shell |
| Design tokens | `@theme` block, status-badge variants, button/input primitives |
| New app shell | Sidebar (§3.3) with exact permission gates, topbar, breadcrumbs, user menu, mobile drawer, dark-mode toggle, toast host; `POST /logout` switch (F-08 fix) |
| Auth layout | Login page redesigned on same tokens (keep logic untouched) |
| Component kit v1 | §3.2 primitives + overlays (confirm modal, slide-over, toast) |

**Acceptance:** all ~70 existing screens render correctly under TW4 compat
layer; sidebar navigation matches old `@can` visibility per role (spot-check
all 5 roles); login/POS smoke-tested; Pest suite green; `npm run build` clean.

### Phase 2 — Dashboard  (est. 1–2 sessions)

| Deliverable | Detail |
|---|---|
| KPI cards | Business data only, permission-scoped: today's sales (POS), low/out-of-stock counts, pending transfers (in/out), goods receipts awaiting, online orders awaiting fulfillment, returns pending / refund-held, damage reports pending inspection/disposition |
| ApexCharts | Sales trend (branch-scoped), orders-by-status distribution — lazy-loaded, `wire:navigated`-safe |
| Role-aware layout | KPI grid composed per role/permissions (salesperson ≠ admin ≠ supervisor) |
| Alerts & quick actions | Overdue actions list (policy-filtered), quick links (new sale, new transfer, report damage…) gated by permissions |
| Remove | "Phase 0" placeholder text (F-05) |

**Acceptance:** every figure traceable to an existing model/query and policy;
zero decorative stats; charts destroy/re-init on `wire:navigate` without leaks.

### Phase 3 — Tables, filters, listing pages  (est. 3–4 sessions)

| Deliverable | Detail |
|---|---|
| Table kit | `<x-table>` family: consistent header, hover, sticky header on scroll, status badges (§3.1 mapping), row-action dropdowns, bulk-action bar where the component already supports multi-select |
| Sorting | Column sort via existing query scopes only (no backend contract change) |
| Filter bar | `<x-filter-bar>` standardization of existing search/filter properties |
| Pagination | Published custom Tailwind pagination views matching the shell |
| States | Loading skeletons (`wire:loading`), empty states with next-action CTA |
| Responsive | Card-list fallback on mobile for dense tables |
| Sweep order | Products, garments, stock browsers → suppliers, purchases, goods receipts → customers, users, branches, fiscal years → orders, settlements, returns, damage, transfers, audit |

**Acceptance:** no table without search+pagination+empty/loading states; all
badges use the single state mapping; mobile spot-checks per module; suite green.

### Phase 4 — Forms & CRUD interfaces  (est. 3–4 sessions)

| Deliverable | Detail |
|---|---|
| Form kit | `<x-field>`, grouped fieldsets, consistent dims/labels/hints, disabled states, sticky footer action bar on long forms |
| Searchable selects | Tom Select on FK pickers (product, supplier, customer, branch, user) |
| Date pickers | Flatpickr on fiscal year and date-filter fields |
| Validation UX | Uniform error presentation; submit loading states; keyboard accessibility |
| Slide-overs | Right-side panels where they fit (e.g., quick create from list pages); page-forms retained for complex CRUD (no forced drawers) |
| Confirmations | `wire:confirm` / `<x-confirm>` on destructive or irreversible actions (merge customer, delete, post operations) |
| Sweep order | Identity → Organization → Catalog → Purchasing → Customers → Online/Returns/Damage/Transfers create flows |

**Acceptance:** every form passes keyboard-only run; validation errors visible
without scroll-jump; searchable selects on all long FK lists; suite green.

### Phase 5 — Detail pages, boards, POS & workflows  (est. 2–3 sessions)

| Deliverable | Detail |
|---|---|
| Detail/view pages | Consistent info architecture: header w/ status badge + primary actions, definition-list sections, related-entity tables |
| Boards/consoles | Inspection board, disposition console, reservation board — card-grid polish, drag-free (no behavior change), clear state affordances |
| POS console | Full-screen variant of shell (minimal chrome), large touch targets, numeric pad, receipt print flow untouched; dedicated audit first |
| Multi-step flows | Purchase receive, transfer receive, return initiation — stepped headers, per-step confirmations |
| Online/merge tools | Customer merge wizard, online order detail, courier settlement reconciliation views |

**Acceptance:** each WF-* walkthrough executed end-to-end by at least one of its
roles; print previews unaffected; suite green.

### Phase 6 — Responsive & accessibility hardening  (est. 1–2 sessions)

| Deliverable | Detail |
|---|---|
| Responsive sweep | 375 / 768 / 1024 / 1440 widths per module; touch targets ≥44px; table card fallbacks verified |
| A11y | Skip-to-content, `aria-current` on nav, labeled icon buttons, focus-visible rings everywhere, contrast fixes (drop indigo remnants — F-03), form label associations |
| Dark mode audit | Toggle verified; every migrated page checked in dark; non-migrated legacy `dark:` pairs spot-fixed |
| Performance | Chart lazy-load verified, no CLS on image/badge loads, bundle size report vs. baseline |

**Acceptance:** a11y checklist (labels/focus/contrast/keyboard) signed off;
Lighthouse smoke on dashboard + products list; no horizontal page scroll at
375px anywhere.

### Phase 7 — Regression, docs & delivery  (est. 1–2 sessions)

| Deliverable | Detail |
|---|---|
| Full Pest run | Complete suite incl. Livewire feature tests; failures triaged and fixed or justified |
| Manual regression script | Per-role checklist (5 roles) across §1.3 screen inventory |
| Cross-browser | Chromium + Firefox (+ WebKit if available) smoke |
| Production build | `npm run build` + asset serving verified in production-like mode |
| Docs | `docs/23-uiux-design-system.md` (tokens + component usage) and `docs/24-uiux-phase-log.md` (per-phase decisions, deviations, test updates) |
| Cleanup | Compat layer removal where all consumers migrated; dead utility classes swept |

**Total estimate: ~14–21 sessions.** Phases land sequentially; each is releasable.

---

## 6. Risk Register

| ID | Risk | Likelihood | Mitigation |
|---|---|---|---|
| R-01 | TW4 default renames shift existing pages (F-11) | High | Phase-1 compat layer + grep sweep (`shadow`, `rounded`, `ring`, `outline-none`, border colors) before leaving Phase 1 |
| R-02 | `@tailwindcss/forms` removal alters raw inputs on un-migrated pages | Medium | `.input` shim class replicating current look; removed again in Phase 7 after full migration |
| R-03 | Pest view assertions (`assertSee` labels/classes) break | High | Keep translated strings identical; run suite per phase; update tests only with rationale in same PR |
| R-04 | Logout switch (wire:click → POST route) overlooked in a component | Low | Route + button live in one layout file; grep for `logout` in components after swap |
| R-05 | Flux free component gaps discovered mid-phase | Medium | Gap-fill kit specified up front (§2.3); nothing blocks on Pro |
| R-06 | Print layouts regress | Low | Print files excluded from all phases; only token import tested per paper size in Phase 5 |
| R-07 | POS regression | Medium | POS audited and rebuilt inside Phase 5 only; smoke test after every other phase |
| R-08 | ApexCharts leaks under `wire:navigate` | Medium | Single wrapper owning init/destroy; lifecycle verified in Phase 2 acceptance |
| R-09 | Alpine double-instance regression (documented in `app.js`) | High | Rule enforced: never `Alpine.start()`; all interactions via Livewire-bundled Alpine |
| R-10 | Docker Node version mismatch for TW4 | Low | Verified: node:20-alpine satisfies TW4 engines; Dockerfile npm step re-run at Phase 1 |
| R-11 | Laravel 12 security advisories linger | Accepted | Already deferred in docs/21; unchanged by UI project; revisit after UI phases |

---

## 7. Open Questions (answer before Phase 1)

1. **Dark mode** — ship the toggle in Phase 1, or design light-only first and
   enable the toggle in Phase 6? (Recommended: toggle from Phase 1; dark pairs
   get audited per-phase as pages are rebuilt.)
2. **Sidebar collapse default** — collapsed (icon rail) on desktop, or expanded?
3. **Bulk actions** — confirm which list pages genuinely need them (recommend:
   users, products, transfers, damage inspection) so Phase 3 scopes precisely.
4. **Global search** — include the topbar search slot shell-only in Phase 1 and
   wire it to real entities (products, customers, orders) in a later phase?
5. **Flux Pro** — final confirmation that the free tier is the target (custom
   kit fills gaps per §2.3).
6. **Branch language** — all UI copy is currently English `__()` keys; keep as-is.

---

## 8. Delivery workflow (per phase)

1. Branch: `uiux/phase-N-<slug>` from `main`.
2. Conventional commits (`feat(uiux): ...`, `refactor(uiux): ...`), small and
   scoped; no backend file edits except the layout-adjacent changes listed per
   phase and the Phase-1 toolchain files.
3. `php artisan test` (full suite) + `npm run build` green before PR.
4. PR description: phase acceptance checklist (§5) ticked, screenshots
   (desktop + mobile) per redesigned surface, any test updates justified.
5. Merge via existing PR flow; tag the docs phase-log (docs/24) entry.
6. No force-pushes to `main`; phases merge in order, one at a time.

---

*Prepared as docs/22 per the docs numbering convention. No application code was
modified in this change — this file is the sole addition. Implementation begins
only after this plan is reviewed and approved.*
