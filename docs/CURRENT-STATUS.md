# CURRENT-STATUS — session-boot source of truth

> Last verified: 2026-12-25 — **scope E executed on branch `uiux/scope-e-interactive`** (code complete, pushed via plugin, PR pending merge). Verified on that tree: structural checks vs recorded baseline + `vite build` green (CSS 62.24 kB) + compiled-CSS grep. Last verified on main: `cb8ab9d` = scope D fully merged (PRs #10 + #11). PHP runtime pending outside sandbox (iron rule 8).
> Update this file after EVERY milestone (commit, push, PR, merge).
> Boot protocol: read this file → read `CLAUDE.md` → read the ONE session section you are executing.

## ERP phase board

| Phase | Scope | Status | Evidence |
|---|---|---|---|
| 0 | Project setup | DONE | Laravel 11 + modules + Docker + CI + seeders |
| 1 | Foundation (Identity, Org, Catalog, Inventory) | DONE | 12/12 sessions; `tests/Feature/Phase1IntegrationTest.php` |
| 2 | Purchasing & Barcode | DONE | 8/8 sessions (624 tests at close) |
| 3 | POS Sales & Transfers | DONE | 10/10 + hardening milestone (docs/15, docs/16, remediation plan) |
| 4 | Online Orders & Courier | DONE | 10/10 — closed at **1,177 tests / 4,528 assertions**, Pint clean |
| 5 | Returns & Damaged Stock | **IN PROGRESS — sessions 5.0–5.8 COMPLETE, 5.9 (integration & hardening) PENDING** | tracker: docs/19; suite 1,500/6,566 at 5.6 |
| 6 | Cash & Finance | NOT STARTED | planning breakdown doc not yet written |
| 7 | Stock Control | NOT STARTED | — |
| 8 | Offline POS | NOT STARTED | hardest phase: sync engine + conflict resolution |
| 9 | Reporting & Notifications | NOT STARTED | — |
| 10 | Hardening & Deployment | NOT STARTED | — |

## UI/UX modernization milestone (docs/22)

- **Scopes A (toolchain/tokens/shell) + B (dashboard): MERGED into main via PR #7 on 2026-12-02** (merge commit `d16af59`; branch `uiux/phase-1-shell-reland` deleted post-merge). The 2026-12-02 "PR #7 never created" note in the progress doc was stale — corrected there and here on 2026-12-24.
- **Scope C (forms): DONE 2026-12-24 — code MERGED into main via PR #8 (merge commit `e784ad1`).** 29 form views adopted onto the kit (field/input/select/textarea/checkbox/radio/button/card/label/error/badge) across identity, organization, catalog, purchasing, settings, customers, transfers, returns, online orders, damage, courier. Executed verification: scripted structural checks (balanced directives, HTML balance, kit resolution, zero wire/gate regressions) + `npm ci`/`vite build` green (CSS 64.27 kB) + compiled-CSS grep — re-confirmed on the merged tree. Pending on main (iron rule 8): Pest suite, Pint, `route:list`, visual passes. The tracker-docs commits (`a55fb88`, `ebbfc58`) landed on main via docs-only PR #9 (2026-12-24, merge commit `347c65c`). Boundaries: line-item compact cell controls + list filters → D; POS checkout → Phase 5; permission-matrix toggles blocked by kit-toggle passthrough limitation (row #30); Tom Select/Flatpickr deferred.
- **Scope D (tables): DONE 2026-12-25 — code MERGED into main via PRs #10 (owner-merged mid-push, `a3dd1c6`) + #11 (`3a3a39b`).** **41 of 43 table surfaces adopted** (39 files on `x-ui.table.*`, 3 compact editable grids on the token boundary) across catalog/inventory, purchasing, customers/identity/organization, and all operations modules. Status badges unified to the single §3.1 mapping; skeleton rows on filtered lists; token pagination footers; filter cards on kit; off-brand sweep (indigo/blue/purple/teal/orange/slate/green/yellow → tokens) across all 41 files. Executed verification: scripted structural checks vs baseline `1d66cd4` (wire/gate/@error counts equal or verified deltas — baseline manifest recorded), kit/tag balance, off-brand sweep + `npm ci`/`vite build` green (CSS 62.77 kB) + compiled-CSS grep — re-run on the merged tree. Pending on main (iron rule 8): Pest suite, Pint, `route:list`, visual passes. Boundaries: permission-matrix (#30) still blocked by kit-toggle passthrough; POS (#3/#37) deferred to Phase 5; garments lookup + view/history + audit/view detail → Phase 5/E; **no column-sort affordances** (sort needs component sort state — PHP); compact cell controls preserved on editable grids.
- **Scope E (interactive): DONE 2026-12-25 on branch `uiux/scope-e-interactive` — PR pending merge.** `x-ui.confirm` adopted at 7 destructive-action sites in 6 files (suppliers edit, purchases edit ×2, fiscal-years view, branches edit, users edit, customers edit) — 3 native `onclick confirm()` + 5 `wire:confirm` replaced; hidden id-filtered `@confirm-yes.window` listeners invoke the same `$wire.<action>()` (zero PHP changes). ONE backwards-compatible kit enhancement: confirm accepts per-event `ctx.tone` (prop stays default) — one instance per page is mandatory (window-event composition constraint, same class as the toggle blocker #30); embedded `roles/assignment` keeps native `wire:confirm` for this reason. Garments lookup (#11, deferred from D) + role-switcher (#32) onto the form kit. Deliberately not adopted (no clean sites, documented in audit checklist E): tooltip (no icon-only affordances; disabled-input `title=` notices kept), slide-over (no side-panel pattern — Phase 5 consumers), toast (host layout-wired since scope A; trigger path is PHP — dormant). POS `clearCart` skipped (#3). Off-brand sweep on all 8 touched files. Verification: baseline manifest + structural checks (all deltas intentional) + build green 62.24 kB + grep 11/11. Pending: Pest, Pint, `route:list`, visual + confirm-modal browser round-trip (iron rule 8).
- Remaining: **F** (auth verification — login/passwords/role-switcher all adopted already) · **G** (responsive 1440/1280/768/390/360, no horizontal overflow) · **H** (dark mode completeness). Inventory: 92 views in `docs/uiux-modernization-audit.md`.
- **Priority lock in force:** ERP main-line (Session 5.9 onward) stays frozen until the UI/UX milestone merges and is verified on main.
- Component kit v1 + table/overlay kits already exist under `resources/views/components/ui/` — scopes D–H ADOPT them into screens; do not rebuild kit primitives. Kit enhancement needed before #30 toggles: make `x-ui.toggle` forward input attributes.

## Next actions (in order)

1. **Merge the scope E PR** (branch `uiux/scope-e-interactive` — fully pushed before the PR opened).
2. **Verify scopes C–E on main** — run `php artisan test` (fresh PostgreSQL), Pint, `route:list`, and a visual pass over the adopted forms + tables + confirm dialogs (incl. the confirm-modal browser round-trip); fill the audit doc V columns (this sandbox recorded structural + build verification only, iron rule 8). Then **UI/UX scope F** (auth verification; one scope per session; update the audit doc + this file each session).
3. **Session 5.9** — Phase 5 integration & hardening + closure: re-prove full suite on fresh PostgreSQL (baseline to beat: 1,500/6,566 at 5.6; confirm 5.7/5.8 tracker counts), Pint clean, route:list boots, annotate docs/11 + docs/19 closure.
4. **Phase 6 planning** — write the Phase 6 session-breakdown doc + pre-implementation safety-review gate (design cruxes: salesperson cash `@deferred(Phase 6)` anchors, branch account model, settlement writers) BEFORE any Phase 6 code.
5. Then Phases 7 → 8 → 9 → 10, each with its own breakdown + gate, one tracked session at a time.

## Known debt / open decisions

- `composer.lock` missing `livewire/flux` + `mallardduck/blade-lucide-icons`; inline-SVG icon component in use; lockfile regen + `<x-lucide-*>` migration deferred.
- §7.2 sidebar default collapsed state — pending owner decision (currently expanded).
- §7.4 topbar global search — slot exists, no backend wired.
- Branch cleanup verified 2026-12-25 via `git ls-remote`: `main` + `uiux/scope-d-tables` (fully merged — deletion pending owner-side one-click) + `uiux/scope-e-interactive` (scope E, PR pending). The owner deleted `uiux/scope-c-forms` and `feature/session-3.2-sales-atomic-service` — the 2026-12-24 "deletion pending" entries are resolved.
- Kit composition constraint (scope E): `x-ui.confirm` must render ONCE per page (window-event listener) — any future view that embeds a converted component needs the same one-instance check; embedded `roles/assignment` still on native `wire:confirm` for this reason. Kit enhancement still open: `x-ui.toggle` attribute passthrough (#30).
- GitHub token revocation (leak remediation) — owner-side action, cannot be verified from the sandbox.
- No tax line on invoice — pending legal review (ADR-010).
- Exact latest suite count: 5.7/5.8 tracker entries follow 5.6's 1,500/6,566 — re-prove the true baseline at the 5.9 gate.

## Session protocol (enforced — full rules in CLAUDE.md)

1. Fresh agent session per tracked session; never resume week-old conversations.
2. Read this file + the single session section from the active breakdown doc. Never load a whole breakdown doc.
3. Implement → full suite on fresh PostgreSQL → Pint → commit AND push (before/after counts in message) → update phase tracker + this file.
4. Never weaken tests, never force-push, never delete unmerged work, never merge milestone branches before the last commit is pushed.
