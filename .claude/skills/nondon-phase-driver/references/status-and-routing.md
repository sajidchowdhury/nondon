# Status & routing — reading the project's state from its files

Contents: 1. status.sh output · 2. state machine · 3. anatomy of the three sources of truth ·
4. reporting status · 5. git hygiene · 6. counters, registries and conventions

## 1. `status.sh` — what each block means

| Block | What it tells you | What to do with it |
|---|---|---|
| REPO | branch, HEAD, upstream sync, dirty tree | A tracked session needs `main`, clean, level with `origin/main`. Dirty → ask whose changes they are; never stash someone's work silently. |
| PHASE BOARD | every row of `## ERP phase board` with DONE / OPEN + status head | `N of 11 rows DONE` — the first OPEN row is the active phase. |
| ACTIVE PHASE | breakdown path + size, its header `**Status:**`, gate doc + verdict, the Progress Tracker rows, `rows: X of Y COMPLETE` | The first non-COMPLETE row is the next session. Read it through `section.sh`. |
| FREE COUNTERS | next docs number (and the gate-doc name the breakdown already reserved), last ADR in docs/10 and highest ADR mentioned anywhere (a gap = numbers the plan RESERVED), next module migration number, advisory-lock offsets, movement-type count | Use these for new docs/ADRs/migrations/offsets — but grep once before use; the counters are a snapshot. |
| @deferred anchors | code sites tagged `@deferred(Phase N)` for the active phase | The fact base a plan or gate must evidence; a session that CONSUMES an anchor removes or rewrites it and adds the roadmap touch in the same commit. |
| RUNTIME | which binaries exist; whether a PHP runner is available | `NO PHP RUNNER` → iron rule 8 binds: nothing may be claimed green (SKILL.md §5). |
| PROOF GAP | the newest COMPLETE tracker hash that is an ancestor of HEAD (= the last proven green, with its suite count), how many first-parent + code/test/dependency commits landed after it | Anything after `last proven green` is **unproven on main** — the gate's baseline re-proof (and any session's pre-flight) must cover it. Say so in status reports. |
| CURRENT-STATUS heads | newest `Last verified` entry + next-action items (head … tail) | The human-curated pointer; long items usually carry their "next" at the END (not every entry does — the feature-branch entries end with the owner-side protocol instead). |
| VERDICT | the routed next action + mode | Follow SKILL.md §1. |

`status.sh --phase N` re-runs the phase blocks for another phase (e.g. a closed one).

## 2. State machine

```
board row N not DONE
 ├─ no breakdown doc ................ PLAN        → author docs/<next>-phase-N-session-breakdown.md
 ├─ tracker N.0 (gate) not COMPLETE . EXECUTE-GATE → needs PHP+PostgreSQL; else PENDING (breakdown header says so)
 ├─ tracker has open rows ............ EXECUTE     → the first non-COMPLETE row
 └─ all rows COMPLETE, board open .... CLOSE      → roadmap "IMPLEMENTATION COMPLETE", board → DONE, next → planning gate N+1
```

Rules that follow from the state, not from preference:
- Sessions run in order. A session starts only when the previous row says
  COMPLETE with a real, pushed hash and the tree is clean (breakdown §2 rule 1).
- A phase is "done" only when the board row says DONE — the tracker being complete
  without the board update means the closure docs commit is still owed.
- Statuses you may write in a tracker: `PENDING`, `IN PROGRESS`,
  `AUTHORED (NOT RUN)` (code shipped without a suite run — feature branch + PR),
  `COMPLETE` (suite green, committed, pushed). Nothing else.

## 3. Anatomy of the sources of truth

### `docs/CURRENT-STATUS.md` (~77 KB — never Read whole; let status.sh slice it)

| Section (top → bottom) | Shape | How to edit |
|---|---|---|
| `> Last verified: …` entries | one blockquote paragraph per milestone, NEWEST FIRST, blank line between; each starts `> Last verified: YYYY-MM-DD — **TITLE (commit `hash`, pushed): …**` and ends with a bold **NEXT:** pointer | Prepend a new entry at line 1 followed by a blank line. Do not rewrite old entries (they are history). |
| `> Update this file after EVERY milestone…` / `> Boot protocol…` | two standing instruction lines | leave as is |
| `## ERP phase board` | table `Phase | Scope | Status | Evidence`; evidence cell lists sessions newest-first with hash + suite counts | Update the active row's Status + Evidence after every session; `DONE` only at the close |
| `## UI/UX modernization milestone (docs/22)` | milestone bullets | touch only when a UI/UX scope moves |
| `## Next actions (in order)` | numbered items; done parts struck through `~~…~~`, the live pointer bold `**Next: …**` | Strike the finished part of the relevant item, append the new bold Next pointer |
| `## Known debt / open decisions` | bullets; closed ones struck through with `CLOSED <date> — <commit>` | add/open/close debt items here, never silently fix |
| `## Session protocol (enforced…)` | four standing rules | leave as is |

### The breakdown document's Progress Tracker

```
| Session | Status | Commit |
|---|---|---|
| 7.0 Phase 7 Pre-Implementation Safety Review (GATE) | COMPLETE | d441e85 |
| 7.1 Stock-Control Data Model, Numbering, Policies + the Movement Registry | COMPLETE | 65b47be |
| 8.1 Server Sync Foundation — … | PENDING | — |
```
The commit cell may carry a note after the hash (`7f92d0e (docs/18)`). The row order is the
execution order. Each row has a matching `## Session N.M:` section with
`### Prerequisites`, `### Deliverables`, `### Acceptance criteria — Session N.M`
(checkboxes), and — once implemented — `### Execution notes — Session N.M (…)`.

### `docs/11-development-roadmap.md` phase block
`### Phase N: Name (x-y weeks)` → Goal, Modules, Tasks, Deliverables, Exit criteria,
then a **Progress (docs/NN tracker is the authoritative status):** line that
accumulates: `**PLANNING AUTHORED (date):** …`, `**N.0 GATE PASS (docs/NN, date)** — …`,
`**PHASE N IMPLEMENTATION COMPLETE (date, Sessions N.0–N.k):** …` with the
re-deferred anchors restated. Lines are very long; grep the bold markers, don't read the block whole.

## 4. Reporting status to the user

Lead with the verdict, then the evidence, in the user's language:

```
**Nondon — where we are**
- Phase board: 8 of 11 rows DONE (Phases 0–7). Active: Phase 8 — Offline POS (8 sessions 8.0–8.7).
- Tracker (docs/27): 0 of 8 COMPLETE. Next: Session 8.0 — the GATE (pre-implementation safety review, docs/28).
- Gate state: NOT run — the breakdown was authored where the PHP suite cannot run; baseline expected 2,223/14,672 (7.9 close at c9b5479) must be re-proven before the gate can pass.
- This environment: no PHP/PostgreSQL → I cannot produce suite evidence here (iron rule 8).
- Proof gap: last proven green <hash> (<date>, A/B); since then <n> code/test/dependency commits on main are UNPROVEN by any recorded suite run — the gate's baseline re-proof covers them.
- Last milestone on record: <newest `Last verified` title + date>.
Options: (1) run the gate on a machine with Docker (`docker compose up -d app web db`) or let me bootstrap a runtime here (references/runtime-bootstrap.md); (2) do a small authored feature on a branch + PR with NOT-RUN disclosure; (3) plan something docs-only.
```

Numbers must be quoted exactly as the files hold them. If the tracker and the board
disagree (docs_lint.py will say so), report the disagreement — never pick a side silently.

## 5. Git hygiene before a tracked session

- `git fetch origin` then `git rev-list --left-right --count origin/main...HEAD` → `0 0`.
  Behind → `git pull --ff-only` and say so. Ahead → something is unpushed: find out what first.
- On `main` for main-line sessions, docs commits and planning. Feature work without suite evidence → `feature/<slug>` (never main). Phase closures and gates → `main`.
- `git status --porcelain` empty. Untracked junk from an earlier session → report, don't delete.
- Push proof after every push: `git fetch` and the count is `0 0` again.
- The owner merges PRs; milestone PRs open only after the last commit is pushed (iron rule 9).

## 6. Counters, registries and conventions

**Document numbers** (two digits, `docs/NN-slug.md`; next free is printed by status.sh):
01 BRD · 02 architecture · 03 database · 04 workflows WF-1..27 · 05 security/RBAC · 06 performance
· 07 API · 08 testing · 09 deployment · 10 ADRs · 11 roadmap · 12/13/14 Phase 1/2/3 breakdowns
· 15 Phase 3.12 hardening report · 16 Phase 3 remediation plan · 17 Phase 4 breakdown · 18 Phase 4 gate
· 19 Phase 5 breakdown · 20 Phase 5 gate · 21 dependency audit notes · 22 UI/UX plan
· 23 Phase 6 breakdown · 24 Phase 6 gate · 25 Phase 7 breakdown · 26 Phase 7 gate · 27 Phase 8 breakdown
· 28 Phase 8 gate (RESERVED by docs/27, not yet written) · 29 POS UX pass (reverted) · 30 boutique POS layout.
Also un-numbered: `CURRENT-STATUS.md`, `uiux-modernization-{audit,progress}.md`, `client/` (owner-facing pack).
New non-phase docs take the next free number; a phase's gate takes the number its breakdown reserved.

**ADR numbering** — `docs/10-architecture-decisions.md`, `## ADR-NNN: Title`, plus a row in the
`## Summary of ADRs` table. Recorded through ADR-035; ADR-036..038 are RESERVED by the Phase 8 plan.
Always `grep -rhoE 'ADR-[0-9]{3}' docs | sort -u` before assigning.

**Module migrations** — `app/Modules/<Module>/Database/Migrations/2025_01_01_NNNNNN_snake_name.php`;
highest is 000104 → next 000105. A new migration must sort after every existing one. Never commit
`database/migrations/*create_permission_tables.php` (published per machine, gitignored).
Timestamps are stamped app-side `now()`; no `useCurrent()`/DB clock (ADR-018 timezone discipline).

**Advisory-lock offsets** (serials are allocated under `pg_advisory_xact_lock(offset + fiscal_year_id)`,
never `count()+1`): 9000000 garment FY serial · 9000001 Sale INV · 9000002 Transfer TR · 9000003 OnlineOrder ORD
· 9000004 CourierSettlement CS · 9000005 Return RET · 9000006 DamageReport DMG · 9000007 Expense EXP
· 9000008 SupplierPayment SPAY · 9000009 StockCount CNT → next 9000010. One service per offset.

**Movement vocabulary** — `InventoryMovement::TYPES` is a closed set (20 types). A phase that governs a
type registers it in `InventoryMovementService::ALLOWED_FROM_STATUSES` with the full transition battery
in the session that introduces it; the writer-guard tests in `tests/Unit/Architecture/`
(Garment / Cash / StockControl) pin who may write — their allow-lists must not grow silently.

**Modules** (16): Identity, Organization, Audit, Catalog, Inventory, Purchasing, Sales, Transfers, Online,
Courier, Customers, Returns, DamagedStock, Cash, Expenses, StockCount. Reporting / Notifications belong
to Phase 9. Anatomy: `Database/Migrations` · `Models` · `Services` · `Policies` · `Events` · `Exceptions`
· `Support` · `Http/Livewire` (+ `Http/Controllers/Api`, `Http/Middleware` where present).

**Tests** — `tests/Feature/<Module>/` suites · `tests/Feature/Phase{N}IntegrationTest.php` (one per phase,
the N.9-style close) · `tests/Concurrency/` real multi-connection races (`ConcurrencyTestCase`, never
wrapped in an outer transaction; `Phase{N}CrossModuleContentionTest.php`) · `tests/Unit/Architecture/`
writer guards. Five roles: `main_branch_admin`, `branch_supervisor`, `salesperson`, `online_team`,
`online_supervisor` — all can sell.

**UI evidence** — browser screenshots live under `storage/app/public/scope-*/` (gitignored storage) with a
seeder + runner script in `scripts/` (`seed_*_evidence.php`, `*_evidence.sh`); they are evidence, not
something to commit unless the precedent did (the scripts were committed, the screenshots were not).
