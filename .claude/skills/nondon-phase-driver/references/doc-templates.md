# Document & message templates (the verified shapes — copy, then replace every `‹…›`)

Contents: 1. breakdown doc · 2. session section · 3. gate doc · 4. ADR · 5. CURRENT-STATUS entries ·
6. roadmap annotations · 7. tracker rows · 8. commit messages · 9. execution notes

## 1. Session breakdown document

```markdown
# Phase ‹N›: ‹Name› — Session Breakdown
## Nondon ERP Development Plan

**Project:** Nondon
**Version:** 1.0
**Date:** ‹DD Month YYYY›
**Status:** ‹PLANNING AUTHORED — this breakdown (docs/NN) is complete. The pre-implementation safety review (`docs/RR`, the docs/18/20/24/26 pattern) and the baseline re-proof are **PENDING — the gate has NOT run** … | N.0 GATE PASS … | PHASE N COMPLETE — all K sessions (N.0–N.last) implemented, tested and pushed. The final session N.last commit `‹h›` (suite **A/B** on fresh PostgreSQL). Next: the Phase N+1 planning gate.›
**Phase:** ‹N› of 10 (‹Name›)
**Estimated duration:** ‹x-y weeks (K sessions)›
**Depends on:** Phases 1–‹N-1› — COMPLETE (Phase ‹N-1› closed at `‹hash›` with **A tests / B assertions**; ‹one-line state it leaves›)

---

## Progress Tracker

| Session | Status | Commit |
|---|---|---|
| ‹N›.0 Phase ‹N› Pre-Implementation Safety Review (GATE) | PENDING | — |
| ‹N›.1 ‹Data model + numbering + policies (+ the registry)› | PENDING | — |
| ‹N›.‹last› Phase ‹N› Integration & Hardening | PENDING | — |

---

## 1. Purpose
‹Phase N makes ‹business capability›… By the end of the phase a ‹role› can ‹outcome›…›
**Non-goals (explicit):** ‹what later phases own›

## 2. Session Execution Rules — MANDATORY FOR EVERY SESSION (non-negotiable)
The Phase ‹N-1› rules (docs/‹prev› §2) carry forward unchanged in spirit, with the Phase ‹N› surfaces substituted. ‹THE rules that change: …›
**Before writing any code:** 1 Verify the previous row (pushed, clean, suite green) · 2 Read this session's plan + the named docs; fix the plan first · 3 Fresh PostgreSQL, one Pest at a time
**While implementing:** 4 every criterion gets a named test · 5 ADR-020 locking · 6 regression test first · 7 never weaken a test · 8 authorization proven (five-role matrix, sensitive data) · 9 audit inside / events after · 10 no scope creep — `@deferred(Phase N)` + roadmap anchor · 11 the registry rule as it binds this phase · 12 numbers before → after (baseline at planning time: **A / B**) · 13 full regression gate · 14 conventional commit + push · 15 tracker, roadmap, ADRs — gate to the next

## 3. Session Overview
### 3.1 Dependency graph   (ASCII tree)
### 3.2 Why the phase is split this way   (a bullet per split decision)
### 3.3 What Phases 1–‹N-1› already provide — do NOT rebuild
### 3.4 Naming conventions (must follow docs/03 exactly)
### 3.5 Permission matrix expectation (docs/05 §4 + RolePermissionSeeder — enforced via Policies)
### 3.6 New permission tokens — the docs/05 amendment plan   (default: ZERO; a genuine hole = amendment + seeder + matrix tests in ONE commit)
### 3.7 Key design decisions resolved in this plan (Appendix-B style)   (numbered, with rejected alternatives)
### 3.8 The Phase ‹N› anchor inventory (verified ‹date› at HEAD `‹hash›` — the gate's fact base)
| # | Anchor | Location |
|---|---|---|
| 1 | ‹the verbatim note› | `‹file› :‹line›` |

## Session ‹N›.0: Phase ‹N› Pre-Implementation Safety Review (GATE)   → §2 below
## Session ‹N›.1 … through ‹N›.‹last›   → §2 below

## Appendix A — Reference Documents
| Document | Use |
|---|---|
## Appendix B — Open Points Carried Into Implementation
- **B.1 — ‹question the plan leaves for the implementing session›:** ‹the tentative answer›
```

## 2. Session section

```markdown
## Session ‹N›.‹M›: ‹Title› (‹WF-xx›)

**Goal:** ‹2–5 lines of business outcome›
**Estimated time:** ‹3-4 hours›

### Prerequisites
- Session ‹N›.‹M-1› complete.

### Deliverables
**1. `‹Module›Service::‹method›(‹signature›): ‹return›`** — ‹rules; the named refusals; the audit verb + category inside; the event after›
**2. …**
**3. Tests:** ‹the full loop; each refusal; the role matrix; the races›

### Acceptance criteria — Session ‹N›.‹M›
- [ ] ‹each checkable thing›
- [ ] Audit inside / events after. Full suite green on fresh PostgreSQL (‹A/B›), Pint clean. Committed AND pushed (`‹message form›`).

### Execution notes — Session ‹N›.‹M› (what the implementation taught)   ← added by the implementing session
- ‹finding› …
- **Numbers:** suite **A/B → C/D** on fresh PostgreSQL (ONE uninterrupted run, ‹s›s); Pint ‹n› files clean; route:list ‹x› (→ ‹y›). New suites: ‹Suite› ‹n› …
```
Gate session deliverables: `docs/RR` with the five items; `docs/11` Phase N annotated;
`CURRENT-STATUS` next actions → Session N.1. Integration session deliverables:
`tests/Feature/Phase‹N›IntegrationTest.php`, `tests/Concurrency/Phase‹N›CrossModuleContentionTest.php`,
"Hygiene + docs closure".

## 3. Gate document

```markdown
# Phase ‹N› — Pre-Implementation Safety Review (Session ‹N›.0 GATE)
## Nondon ERP Development Plan

**Project:** Nondon · **Version:** 1.0 · **Date:** ‹DD Month YYYY› · **Status:** ‹GATE PASS / GATE PENDING› · **Phase:** ‹N› of 10

## 0. Verification Environment (honesty note)
| Step | Result |
|---|---|
| Codebase state | `main = ‹hash›`, `git status` clean; closure commit `‹h›` verified pushed |
| Runtime | ‹PHP x.y (build), PostgreSQL x.y› — or: NOT AVAILABLE in this environment |
| Database | `nondon_test` on 127.0.0.1:5433, `migrate:fresh --env=testing --force` re-ran the full ‹n›-migration set clean |
| Per-machine env note (honesty) | `APP_KEY` is supplied via the RUN-TIME ENVIRONMENT ONLY — never written to any committed file |
| Runner note | `php -d memory_limit=1G vendor/bin/pest` |
| Baseline regression | **A passed / B assertions, ‹s›s, exit 0** — EXACT match with `docs/CURRENT-STATUS.md` |
| Pint | ‹n› files PASS |
| Boot sanity | `php artisan route:list` renders — Showing [‹r›] routes |

## 1. Checklist Item 1 — All ‹K› Phase ‹N› Anchors Verified Present and Accurate
## 2. Checklist Item 2 — Baseline Regression Re-Proven   (2.1 full · 2.2 the named suites · 2.3 style · 2.4 why it matters)
## 3. Checklist Item 3 — The ‹domain› Fact Base Mechanically Extracted and Pinned   (3.1 live schema · 3.2 registry map · 3.3 writer guard + oracle · 3.4 token grants · 3.5 number services · 3.6 read paths)
## 4. The Design Cruxes — DECIDED   (4.1 Crux A … with ADR assignments per session)
## 5. Checklist Item 5 — Extension Points and Performance Plan   (5.1 index plan · 5.2 performance commitments · 5.3 ADR-018 + timezone · 5.4 Phase N+1 hooks)
## 6. Evidence (fresh runs, this machine, ‹date›)
## 7. Gate Checklist — Final
- [x] **Item 1** — … - [x] **Item 5** — …
- [x] **No feature code, no schema change, no route change in this session's diff**
- [x] **Committed AND pushed** (`‹message›` — `‹hash›`)
**GATE VERDICT: PASS. Session ‹N›.1 (‹title›) may begin.**
**Gate decisions carried into implementation:** ADR-‹a› in ‹session› …
## 8. Traceability
| Gate item | Source claim | Verified by |
|---|---|---|
```
PENDING variant (no runtime — only if the user asked for the doc): §2 "NOT RE-PROVEN — this environment
cannot execute the suite; expected A/B per `‹hash›`", §3 "pending a live database", verdict
`GATE VERDICT: PENDING — the baseline must be re-proven on the real environment`, tracker row `PENDING`.

## 4. ADR (`docs/10-architecture-decisions.md`, append + Summary row)

```markdown
## ADR-‹NNN›: ‹Title — the decision in one sentence›
**Status:** Accepted · **Date:** ‹Month YYYY› · **Session:** Phase ‹N.M› (docs/‹bd› §Session ‹N.M›). ‹what it executes›
### Context — ‹the forces›
### Decision — numbered bold points
### Rejected alternatives — bullets with WHY rejected
### Consequences
```

## 5. CURRENT-STATUS entries

```markdown
> Last verified: ‹YYYY-MM-DD› — **SESSION ‹N.M› COMPLETE (commit `‹h›`, pushed): ‹Title› — suite ‹A/B› on fresh PostgreSQL (ONE uninterrupted run, ‹s›s; pre-session baseline re-proven ‹A0/B0›); Pint ‹n› clean; route:list ‹x› (→ ‹y›); npm run build green.** Delivered: ‹…›. Tests: ‹suites + counts›. ‹A/B› → ‹C/D›. **NEXT: Session ‹N.M+1› — ‹title› (docs/‹bd› §Session ‹N.M+1›): ‹one line›.**
```
Sandbox-authored variant: `**‹FEATURE› AUTHORED (branch `feature/‹slug›`) — sandbox-authored, NO PHP runtime — static checks + a real `npm run build` ARE the evidence; suite NOT run here (iron rule 8); expected +‹n› tests — pin the real number.** … **NEXT (owner-side): pull → migrate → `--filter=‹Suite›` then ONE full suite → browser checklist.**`
Board row at the close: `| ‹N› | ‹Scope› | **PHASE ‹N› DONE** (‹N›.0–‹N›.‹last›) — the Phase ‹N+1› planning gate NEXT | ‹N›.‹last› at `‹h›` (A/B): …; ‹N›.‹M› at `‹h›` (…): … |`
Next-actions item: `‹k›. ~~**Session ‹N.M›**~~ DONE ‹date› — commit `‹h›` (A/B): ‹one line›. **Next: Session ‹N.M+1› — ‹title›** (docs/‹bd› §Session ‹N.M+1›): ‹deliverables summary›`

## 6. Roadmap annotations (`docs/11`, inside `### Phase ‹N›:`)

`**Progress (docs/‹bd› tracker is the authoritative status):**`
`**PLANNING AUTHORED (‹date›):** `docs/‹bd›` — ‹K› sessions ‹N›.0–‹N›.‹last›, the ‹D› design decisions (with rejected alternatives), the ‹A›-anchor inventory verified at HEAD `‹hash›` … **The gate has NOT run:** …`
`**‹N›.0 GATE PASS (docs/‹rr›, ‹date›)** — the planning doc `docs/‹bd›` …, the gate re-proven at HEAD `‹hash›`: baseline **A/B exact match** on fresh PostgreSQL, Pint ‹n› PASS, route:list ‹r›`
`**PHASE ‹N› IMPLEMENTATION COMPLETE (‹date›, Sessions ‹N›.0–‹N›.‹last›):** ‹N›.1 … (`‹h›`); …; the re-deferred anchors restated (‹x› → Phase ‹y›)`

## 7. Tracker rows

`| ‹N›.‹M› ‹title› | PENDING | — |` · `| … | IN PROGRESS | — |` ·
`| … | AUTHORED (NOT RUN) | ‹h› |` · `| … | COMPLETE | ‹h› |` (optionally `‹h› (docs/‹rr› — gate PASS ‹date›)` for the gate row).

## 8. Commit messages

```
docs(phase-N): session breakdown authored — docs/NN (K sessions N.0-N.last, D decisions, A anchors); the gate NOT claimed — docs/RR + baseline re-proof pending
docs(phase-N): session breakdown + pre-implementation safety review — gate PASS, anchors evidenced, cruxes decided
docs(phase-N): record the N.0 gate commit hash (h) in the tracker, the gate checklist and the status header
feat(<scope>): session N.M — <title>: <key deliverables>
test(phase-N): integration & hardening — full lifecycle, permissions, audit
docs(phase-N): session N.M complete — record the N.M commit hash (h) in the tracker, the acceptance criteria and the status header; CURRENT-STATUS → N.M COMPLETE (A/B), next N.M+1; the execution notes recorded (...)
docs(phase-N): PHASE N COMPLETE — record the N.last commit hash (h) in the tracker, the status header (PHASE N COMPLETE, all K sessions pushed) and the acceptance criteria; …; docs/11 Phase N → IMPLEMENTATION COMPLETE …; CURRENT-STATUS → phase board N → DONE, next actions → the Phase N+1 planning gate
feat(<scope>): <client feature> — <summary>            (body: "Sandbox-authored, NO PHP runtime — static checks + a real npm run build ARE the evidence; suite NOT run here (iron rule 8).")
revert(<scope>): restore <page> to its pre-‹x› state (<h>) — <reason>   (docs record a REVERTED banner)
```
Body of a feature commit: `Suite A/B → C/D on fresh PostgreSQL, ONE run, ‹s›s · Pint ‹n› files clean · route:list x → y` plus the ADR numbers recorded and any deliberate expectation change.

## 9. Execution notes — what goes in

Plan vs. reality (what landed differently and why) · Pest/Livewire findings worth remembering ·
a defect found and fixed in-session · the refusals the registry forced · the numbers block
(`**Numbers:** suite A/B → C/D …; Pint …; route:list …; New suites: …`).
