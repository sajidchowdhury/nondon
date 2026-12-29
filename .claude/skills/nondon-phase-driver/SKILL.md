---
name: nondon-phase-driver
description: >-
  Drives the Nondon ERP (Laravel modular-monolith retail/wholesale ERP at
  github.com/sajidchowdhury/nondon) through its repeated phase workflow: check which
  phases are done and which session is next (docs/CURRENT-STATUS.md phase board +
  the breakdown's Progress Tracker), plan the next phase (session breakdown +
  pre-implementation safety-review gate), execute ONE tracked session (implement →
  test → Pint → commit → push → tracker/CURRENT-STATUS update), and close a phase.
  Use this whenever the user mentions nondon, a phase ("phase 8", "phase 9"), a
  session ("session 8.1", "the gate", "7.0"), CURRENT-STATUS, the phase board, a
  session breakdown, a safety review or gate, ADRs, or asks to continue, plan,
  resume, check status, or push work on this repo. Use it whenever the conversation
  is about the nondon repo or this project's copy of it — even if the user only
  says "continue the project", "what's next", "start the next session", or "where are we".
---

# Nondon phase driver

Nondon is a 10-phase ERP built one **tracked session** at a time. Every phase has a
session-breakdown document whose *Progress Tracker* table is the authority for what
is done; `docs/CURRENT-STATUS.md` has the phase board. The work the user repeats
is: *see where we are → plan the next phase → do one session → push → repeat.*
This skill makes that loop mechanical and honest.

## 0. Orient — every invocation, before anything else

1. Run `scripts/status.sh`. It prints the repo state, the phase board, the active
   phase's tracker, free counters, and a **VERDICT** naming the next action and mode.
   Everything below keys off that verdict — not off memory of an earlier session.
2. Read `CLAUDE.md` (short: it says HOW to work; `docs/CURRENT-STATUS.md` says WHERE). Its
   pointer table is partly stale: it calls CURRENT-STATUS "small — always read" (the file is
   ~77 KB), lists Cash/StockControl as not started (Phases 0–7 are done), says UI/UX scope E
   awaits merge (it merged as PR #12), and its breakdown list stops at docs/23 (25 and 27 exist).
   Trust the board and the tracker, not that table.
3. Read ONE session section with `scripts/section.sh <breakdown.md> <N.M>` (repo-relative
   or absolute path; `section.sh <N.M>` alone picks the active phase's breakdown).
   The breakdown docs are 57–145 KB and `CURRENT-STATUS.md` is ~77 KB. Loading one
   whole costs context, breaks the cache prefix the project relies on, and buries the
   one section that matters. Slice, never load.
4. Scripts live next to this file; run them as `bash scripts/status.sh` (and
   `python3 -I scripts/static_checks.py`). They locate the repo themselves
   (`$NONDON_REPO`, upward from the script, upward from the PWD, a `nondon/` child).
   An untracked `.claude/skills/` in the repo is this skill's own in-repo copy — not a
   session's change; leave it, and commit it only when the user asks.
5. The `vs origin/main` line is as of the LAST fetch; `status.sh` never fetches. The
   pre-flight of a tracked session does (`git fetch` → `0 0`).

## 1. Route on the verdict

| VERDICT says | State | Mode | Read |
|---|---|---|---|
| `PLAN Phase N` | the board's first open row has no breakdown doc | **plan** | `references/phase-planning.md` |
| `Session N.0 — the GATE` | breakdown authored, gate not passed | **execute** the gate | `references/session-execution.md` §0 (the pre-flight stop rule) + `references/phase-planning.md` §8 (what the gate is) |
| `Session N.M` | gate passed, sessions remain | **execute** one session | `references/session-execution.md` |
| `CLOSE Phase N` | every tracker row COMPLETE, board row still open | **execute** the closure | `references/session-execution.md` §7 |
| user asks "where are we / what's next" | any | **status** | `references/status-and-routing.md` |

If the user names a session that is not the tracker's next one, do not start it:
sessions run in order (each one proves the previous is pushed and green first).
Report the mismatch and what the tracker says.

## 2. Status mode

Answer in the user's language with the phase board (N of 11 rows DONE — phases 0–10),
the active phase and its tracker (rows done), the verdict, and — when the user will act
on it — what the next session needs (runtime, decisions) and the **proof gap**: what landed on
`main` after the last tracker-proven green run (unproven code is the reason a gate
re-proves the baseline). Quote numbers exactly as the files have them; `status.sh`
already sliced them for you. When you offer "bootstrap a runtime here", say what it
costs up front: network downloads of a static PHP build, composer.phar and PostgreSQL
binaries, and ~8–9 minutes per full suite run. Template in
`references/status-and-routing.md` §4.

## 3. Plan mode

Author `docs/<next>-phase-<N>-session-breakdown.md` on the verified skeleton
(§1 Purpose + non-goals, §2 execution rules carried forward, §3 overview incl. the
numbered design decisions with rejected alternatives and the `@deferred(Phase N)`
anchor inventory verified at HEAD, then `Session N.0` GATE through
`Session N.<last>` Integration & Hardening, Appendices A/B). Inputs, sizing rules and
the gate's five checklist items are in `references/phase-planning.md`; copy-paste
skeletons in `references/doc-templates.md`.

Two different situations, do not fuse them:

- **Planning** (no breakdown exists): author the breakdown. The gate (Session N.0)
  can PASS only on a real PHP + PostgreSQL runtime that re-proves the baseline
  (`evidence.sh`); without one, the breakdown's header and tracker say the gate is
  PENDING — exactly how Phase 8's `docs/27` did it — and planning ends there.
- **Running the gate** (the breakdown exists, the tracker's next row is N.0): "run
  the gate" means RUN it. With no runtime: run nothing, write nothing, change
  nothing — report why (iron rule 8) and offer the three options: bootstrap a
  runtime here (`references/runtime-bootstrap.md`: network downloads + ~8–9 min per
  full run), run it on the owner's Docker stack, or a PENDING-verdict `docs/NN`
  only if the user asks for that document by name. The cruxes the gate restates live
  in the breakdown's §3.7/§3.8 until the gate doc exists.

## 4. Execute mode (one session, or the gate)

The whole protocol is in `references/session-execution.md`; the shape:

1. **Pre-flight** — `status.sh` names this session · on `main`, clean tree, fetched
   and level with `origin/main` (if `git fetch` cannot run — offline sandbox, no
   credentials — say "as of the last fetch on <date>" and claim nothing about sync)
   · read ONLY its section (+ the gate doc's §4 cruxes)
   · `evidence.sh` full suite + Pint as the pre-session baseline. Any drift from
   the recorded baseline → stop and report; do not "fix" unrelated failures
   silently (a stale runtime looked exactly like 260 failures once).
2. **Implement** — every acceptance criterion gets a named test; locks in ascending
   id order inside the transaction (ADR-020); serials via advisory-lock offsets,
   never `count()+1`; a new movement type arrives with its full transition battery
   and a non-growing writer-guard allow-list; audit inside, events after commit
   (ADR-021); Policy + five-role matrix for every new route in the same session;
   `@deferred(Phase N)` + roadmap anchor for anything out of scope; an ADR for every
   architectural decision, in the same feature commit.
3. **Verify** — `evidence.sh --filter=<Suite>` while implementing; at the end
   `evidence.sh --all` (ONE uninterrupted full run + Pint + route:list + vite build).
   Then `static_checks.py` (no PHP needed).
4. **Commit 1** — `feat(<scope>): session N.M — <title>` (or `test(phase-N):` for
   the integration session) with before → after test AND assertion counts in the
   message (rule 12).
5. **Commit 2** — `docs(phase-N): session N.M complete — record the N.M commit hash
   (<hash>) in the tracker, the acceptance criteria and the status header;
   CURRENT-STATUS → N.M COMPLETE (A/B), next N.(M+1)`. It records the REAL hash of
   commit 1 in the tracker row, ticks only the acceptance boxes that are proven,
   adds `### Execution notes`, updates the `Last verified` entry (newest on top),
   the phase-board evidence cell and the Next-actions item. `docs_lint.py` on the
   active phase (its default) or `--phase N` → 0 FAIL. (`--all` also surfaces legacy
   drift in CLOSED phases — four known items: the hash-less 1.12/3.12 rows and the
   unticked 5.3/5.9 boxes — report those, never rewrite a closed phase's docs.)
6. **Push both** and prove it: `git fetch` then `origin/main` == `HEAD`. If the push
   fails, say "committed, NOT pushed" and give the command — never "pushed".

## 5. Evidence honesty outranks speed (CLAUDE.md iron rule 8)

The only "green" is a `Tests: X passed (Y assertions)` line that a run produced in
this session on fresh PostgreSQL. `evidence.sh` prints NOT RUN and exits 3 when no
PHP runner exists — treat that as the end of the claim, not a detail:

- Sandbox without PHP: a session may be *authored* — `static_checks.py` + a real
  `npm run build` + Blade/PHP balance are the evidence; it ships on a **feature
  branch + PR**, never straight to `main`; the tracker row reads
  `AUTHORED (NOT RUN)` with the hash, never `COMPLETE`; every number is labelled
  *expected*; CURRENT-STATUS carries the owner-side protocol (pull → migrate →
  `--filter=` → ONE full suite → browser checklist). The POS pass that was authored
  without a browser and reverted the same day is the standing lesson: no markup
  rewrites of the most-used pages from a sandbox.
- Suite ran: write the numbers exactly as printed, with run count and duration when
  the convention asks ("ONE uninterrupted run, 507.23s").
- Never write an expected count as a result, never round a duration, never say
  "Pint clean" without the `INF` line, never tick a box you did not see proven.

## 6. Hard stops (never, in any environment)

Weaken, skip or delete a test (a superseded behavior gets a replacement with a
rationale) · force-push · delete unmerged work · run two Pest processes at once ·
commit an `.env` or `APP_KEY` · SQLite in tests · commit a half-session to `main` ·
open a milestone PR before the last commit is pushed · edit `CLAUDE.md` mid-session
(it is the cache prefix) · load a whole breakdown doc.

When a session must stop before the evidence ladder passes: do not commit to `main`.
Leave the work on `wip/session-N.M` (pushed), note it in CURRENT-STATUS "Next
actions" in the next docs commit, and report exactly what is and is not done.

## 7. Reference map

| Need | Read |
|---|---|
| status.sh output anatomy, state machine, CURRENT-STATUS/tracker anatomy, counters | `references/status-and-routing.md` |
| planning a phase, the gate, the breakdown skeleton, inputs, sizing | `references/phase-planning.md` |
| executing a session end to end, test batteries, phase close, no-PHP branch | `references/session-execution.md` |
| copy-paste doc / commit / status templates | `references/doc-templates.md` |
| building a PHP + PostgreSQL runtime in a sandbox so the gate can run | `references/runtime-bootstrap.md` |

Commands: `status.sh [--phase N]` · `section.sh <bd> <N.M|rules|overview|appendices|--list>` ·
`evidence.sh [--filter=X | --all]` · `python3 -I static_checks.py [--range A..B | --files … | --global]` ·
`python3 -I docs_lint.py [--phase N | --all]`.
