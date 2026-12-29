# Planning a phase — the session breakdown and the gate

Contents: 1. when + what done means · 2. inputs · 3. the breakdown skeleton · 4. writing the sessions ·
5. §2 rules · 6. §3.7 decisions + tokens · 7. §3.8 anchor inventory · 8. the gate (Session N.0) ·
9. planning commits + trackers · 10. verify

## 1. When planning happens, and what "done" means

Planning fires when the board's first open row has no `docs/*-phase-N-session-breakdown.md`
(`status.sh` → `PLAN Phase N`). Deliverables: the breakdown document, and — only if a real PHP +
PostgreSQL runtime can re-prove the baseline — the gate document with a PASS verdict. Phases 6 and 7
planned and gated in one docs-only commit; Phase 8 authored the breakdown where no PHP existed and
left the gate PENDING, saying so in its header. Either is honest; claiming a gate without a run is not.

## 2. Inputs — gather cheaply, never by loading a 47–80 KB doc

| Need | Source | How |
|---|---|---|
| Phase scope, tasks, deliverables, exit criteria | `docs/11-development-roadmap.md` | `awk '/^### Phase N: /{f=1;next} /^### /{f=0} f' docs/11…` (lines are long; `cut -c1-300`) |
| What earlier phases parked for N | code + tests | `grep -rn "@deferred(Phase N\b" app tests database config resources routes` (status.sh prints them) |
| Roadmap anchors + carry-forward rows | `docs/11` phase block | grep `Anchor (`, `carry-forward`, `@deferred`, `→ Phase N` inside the block |
| Re-deferred anchors from the previous close | previous breakdown's last session + roadmap `PHASE N-1 IMPLEMENTATION COMPLETE` line | grep `re-deferred`, `→ Phase N` |
| Workflows to implement literally | `docs/04-inventory-workflow.md` (WF-1..27) | `grep -n '^## WF-\|^### WF-'` then read the relevant ones |
| Schema, constraints, indexes | `docs/03-database-design.md` §3.x | heading grep, read the sections the phase touches |
| Permission matrix / tokens | `docs/05-security-design.md` §4 + `database/seeders/RolePermissionSeeder.php` | compare doc vs seeder; drift becomes a decision, fixed in N.1 with matrix tests |
| ADRs the phase extends | `docs/10` Summary table | cite by number; read the full ADR only when a crux depends on it |
| Performance budgets | `docs/06-performance-strategy.md` | the budget table for the surfaces the phase adds |
| API contracts / acceptance list | `docs/07`, `docs/08` | relevant sections only |
| Code reality | `app/Modules/*`, `InventoryMovement::TYPES`, `InventoryMovementService::ALLOWED_FROM_STATUSES`, `routes/*.php` | file reads at HEAD for the anchor locations (never from memory) |
| Previous phase's open points | previous breakdown Appendix B + §3.7 | read `section.sh <bd> appendices` |
| Debt the phase may close | `docs/CURRENT-STATUS.md` `## Known debt` | status.sh / grep |

## 3. The breakdown document — skeleton (the docs/23/25/27 shape)

`docs/<next>-phase-<N>-session-breakdown.md`; copy the header + tracker from
`doc-templates.md` §1. Every section below is required unless marked optional:

1. **Header** — Project, Version 1.0, Date, **Status** (honest: `PLANNING AUTHORED — … the gate
   PENDING / has NOT run …` until a gate passes; `PHASE N COMPLETE — …` at the close), Phase `N of 10
   (Name)`, Estimated duration, `Depends on: Phases 1–N-1 — COMPLETE (Phase N-1 closed at \`hash\`
   with X tests / Y assertions …)`.
2. **Progress Tracker** — one row per session incl. `N.0 … (GATE)`, all `PENDING | —`.
3. **§1 Purpose** — what the phase makes possible, written as outcomes ("A supervisor can…"), plus
   **Non-goals (explicit)** naming what goes to later phases. The non-goals line is where scope
   creep gets its official answer.
4. **§2 Session Execution Rules** — the previous phase's §2 carried forward "unchanged in spirit,
   with the Phase N surfaces substituted", then an explicit list of the rules that change shape
   (Phase 7: the registry rule binds; Phase 8: the last-registry-entry rule, browser evidence for
   browser-only behavior, pinned dependencies). Start from `section.sh <prev bd> rules` and edit —
   do not re-invent the 15 rules. Pin the planning-time baseline numbers in rule 12.
5. **§3.1 Dependency graph** — ASCII tree of sessions; **§3.2 why the phase is split this way**
   (one bullet per split decision); **§3.3 what Phases 1–N-1 already provide — do NOT rebuild**
   (services, tables, tokens that exist); **§3.4 naming conventions** (numbers, prefixes, offsets,
   exact to docs/03 — amendments named); **§3.5 permission matrix expectation** (roles × surfaces,
   200/403); **§3.6 new permission tokens** — default ZERO; a genuine matrix hole is amended
   openly: docs/05 token-list amendment + seeder update + matrix tests in ONE commit;
   **§3.7 key design decisions** (numbered, with rejected alternatives — the gate restates them
   binding and assigns ADRs); **§3.8 the anchor inventory** (table, verified at HEAD).
6. **`## Session N.0: Phase N Pre-Implementation Safety Review (GATE)`** then each session section.
7. **Appendix A — Reference Documents** (doc → use) and **Appendix B — Open Points Carried Into
   Implementation** (B.1, B.2 … each a question the plan leaves for the session that can answer it).

## 4. Writing the sessions

**Canonical shape** (8–12 sessions, 2–4 hours each, every one independently committable):
`N.0 GATE` → `N.1` data model + numbering + policies + tokens (+ registry entries when the phase
governs movement types) → `N.2…N.k` **service sessions split at natural transactions** (each with
its own service, exceptions, events, audit verbs, feature tests + real concurrency tests) →
`N.k+1…N.m` **UI sessions after every service exists** (zero business logic in components) →
`N.last` **Integration & Hardening** (`tests/Feature/Phase{N}IntegrationTest.php` +
`tests/Concurrency/Phase{N}CrossModuleContentionTest.php` + the docs closure). A risky read-path
migration gets an isolated session of its own (7.7's precedent). Client-driven features ride
feature branches outside the tracked sessions and are recorded in CURRENT-STATUS, never as a session.

**Each session section** (template in doc-templates §2):
- **Goal** — the business outcome in 2–5 lines.
- **Estimated time.**
- **Prerequisites** — the previous session complete (+ the docs to re-read: WF-xx, docs/03 §, ADRs).
- **Deliverables** — numbered, concrete: class/method signatures where decided, the named refusals
  (error keys), the audit verb(s) + category, the domain event(s), the migration, the route names,
  and **the tests** (the full loop, each refusal, the role matrix, the races). A deliverable that
  cannot be checked by a test or a doc artifact is not a deliverable.
- **Acceptance criteria — Session N.M** — checkboxes, one checkable thing each; the last two are
  always "Full suite green on fresh PostgreSQL (numbers), Pint clean" (numbers filled at the time)
  and "Committed AND pushed (`<message form>`)".
- **Execution notes — Session N.M** — added by the session that implements it (what reality taught:
  the plan vs. what landed, Pest/Livewire findings, the numbers before → after).

## 5. §2 rules — carry forward, then name the changes

The 15 rules are stable across phases: verify the previous row is pushed + suite green before
starting · read the plan and fix the plan first if reality disagrees · fresh PostgreSQL, one Pest at
a time · every criterion gets a named test · ADR-020 locking · regression test first for a new
failure · never weaken a test (a registry PIN updated with its semantic preserved is not a
weakening) · authorization proven with the five-role matrix · audit inside / events after ·
`@deferred(Phase N)` + roadmap anchor for anything out of scope · the registry rule (as it applies
to this phase) · numbers before → after in the commit message · full regression gate · conventional
commit + push in the same session · tracker, roadmap and ADRs updated, then gate to the next.
When you carry them, replace every phase-specific surface (WF numbers, docs sections, the sensitive
data a screen must not show, the "today only" pins) — a rule that still names the previous phase's
tables is a bug in the plan.

## 6. §3.7 decisions and the token policy

Write 15–20 numbered decisions. Each: a bold sentence, the mechanism, and *why the obvious
alternative was rejected* — the gate restates them binding, so a vague decision becomes a vague
session. Assign ADR numbers to the sessions that will record them (status.sh shows the highest
number already mentioned anywhere in docs/ — take the next; Phase 8 reserved ADR-036..038).

Tokens: add none unless the existing matrix provably cannot express a surface. Every new token
needs the docs/05 amendment, the seeder line and the matrix tests in the same commit as the route.

## 7. §3.8 anchor inventory — the gate's fact base

`| # | Anchor (the verbatim note) | Location |` — every boundary earlier phases parked for
this phase, each **read at HEAD** (file:line), the HEAD hash in the heading. Sources: the
`@deferred(Phase N)` sites, roadmap `Anchor (…)` notes, "Phase N" mentions in code docblocks, the
docs/16 rows, the previous breakdown's carried points. Session N.0 re-verifies each; the sessions
consume them and the anchors disappear as they are delivered.

## 8. The gate — Session N.0 (pre-implementation safety review)

`docs/<reserved>-phase-N-pre-implementation-safety-review.md`, the five checklist items + the
honesty note (full template in doc-templates §3):

| § | Item | PASS requires |
|---|---|---|
| 0 | Verification environment table | HEAD, clean, pushed; runtime versions; `migrate:fresh` count; `APP_KEY` from the run-time env only; runner note (`memory_limit=1G`) |
| 1 | All anchors verified present and accurate | each read verbatim at HEAD with a code reference; drift documented and assigned to a session |
| 2 | Baseline re-proven | **ONE uninterrupted full run on fresh PostgreSQL**, numbers EXACT match with the recorded close (investigate ANY drift first); named suites the phase extends; Pint count; `route:list` boots |
| 3 | Fact base mechanically extracted | live schema (`pg_constraint`/`information_schema`/`pg_indexes`), reflection dump of the registry, seeded token grants, writer allow-lists, number-service registry, read paths |
| 4 | Design cruxes DECIDED | §3.7 decisions restated binding, with rejected alternatives and ADR assignments per session |
| 5 | Extension points + performance plan | index plan binding on N.1, docs/06 commitments tested in named sessions, ADR-018 + timezone discipline, Phase N+1 hooks untouched |
| 6–8 | Evidence · Gate checklist · Traceability | docs-only diff; committed AND pushed; `GATE VERDICT: PASS. Session N.1 may begin.` |

`evidence.sh --all` produces the §0/§2/§6 numbers in the exact form the docs quote. The gate needs
a PHP + PostgreSQL runtime (`runtime-bootstrap.md` builds one in a sandbox; it costs network
downloads and ~8–9 minutes per full run). Without a runtime the gate does not RUN: stop, explain,
offer the options (bootstrap here / the owner's Docker / a PENDING-verdict `docs/NN`). Write the
PENDING-verdict document only when the user asks for that document explicitly — §2/§3 marked
"NOT RE-PROVEN / pending", the tracker row left `PENDING`, the verdict never PASS. Remember the
proof gap: the recorded baseline is from before every sandbox-authored merge on `main`, so the first
real run at HEAD will likely drift — that drift gets investigated, not waved through.

## 9. Planning commits and the trackers

Breakdown only (no runtime): `docs(phase-N): session breakdown authored — docs/NN (K sessions
N.0–N.k, D design decisions, A anchors); the gate NOT claimed — docs/<reserved> + baseline
re-proof pending`. Breakdown + PASS gate: `docs(phase-N): session breakdown + pre-implementation
safety review — gate PASS, anchors evidenced, cruxes decided`, then a second docs commit recording
that hash: `docs(phase-N): record the N.0 gate commit hash (<h>) in the tracker, the gate checklist
and the status header`. Docs-only commits go to `main`.

Update in the same commit: the breakdown header Status; the tracker; `docs/11` phase block —
`**PLANNING AUTHORED (date):** …` and `**N.0 GATE PASS (docs/NN, date)** — …` when it passed;
`docs/CURRENT-STATUS.md` — the board row (`PLANNING — docs/NN authored (date); the gate (docs/<r> +
baseline re-proof) NOT yet run — N.0 NEXT`), the Next-actions item, and a prepended `Last verified`
entry that states plainly whether a suite was run (the Phase 8 entry: "the gate has NOT run … NO suite
run is claimed and NO gate is claimed (iron rule 8)").

## 10. Verify before pushing the planning

`python3 -I scripts/docs_lint.py` → 0 FAIL (the tracker rows are PENDING, hashes reserved, ADR cites
reported as INFO). `static_checks.py` → nothing but INFO for a docs-only diff. The breakdown must
pass `section.sh <bd> --list` (every session has a section and byte sizes in the 2–10 KB range — a
30 KB session section is two sessions). Then push and prove it (`origin/main` == `HEAD`).
