# Executing one tracked session (or the gate, or the close)

Contents: 0. pre-flight · 1. implement · 2. test batteries · 3. verify · 4. commit 1 · 5. commit 2 ·
6. push · 7. phase close · 8. the no-PHP sandbox branch · 9. stopping mid-session

One agent session = one tracked session (CLAUDE.md iron rule 1). The session's section in the
breakdown is the contract; everything else here is how to honor it.

## 0. Pre-flight — stop on any red

1. `status.sh` → the VERDICT names THIS session. If the user asked for another session than the
   tracker's next, stop and show the tracker (sessions run in order).
2. Git: on `main`, clean tree, `git fetch` → `origin/main...HEAD` is `0 0`. Behind → `git pull --ff-only`
   (say so). Dirty → report whose changes; never stash or delete them silently. If `git fetch`
   fails (offline sandbox, no credentials): write "as of the last fetch on <date of origin/main>"
   and claim nothing about being in sync; a push will fail too, so plan for "committed, NOT pushed".
   An untracked `.claude/skills/` is this skill's in-repo copy, not a session's change.
3. Read: `CLAUDE.md` → `section.sh <breakdown> N.M` (ONE section) → the cruxes the session must
   honor: the gate doc's §4 when it exists (`awk '/^## 4\. /{f=1;next} /^## 5\. /{f=0} f' docs/<gate>`);
   when the session IS the gate (no gate doc yet), the breakdown's §3.7 decisions + §3.8 anchors →
   only the doc slices the deliverables name (WF-xx, docs/03 §, the ADRs) — by heading, not whole files.
4. Baseline: `evidence.sh` (full suite + Pint). The numbers must EXACTLY match the recorded close
   (tracker / `Last verified`). Any drift — fewer tests, failures, a different count — STOP and
   report "baseline drift" with both numbers. Do not fix unrelated failures silently: 260 failures
   once meant a stale runtime on the owner's Docker, not a bug; the remedy there was the owner's
   (`composer install`, `optimize:clear`), and it is recorded, not patched around.
5. One Pest process at a time (evidence.sh refuses a second — their `migrate:fresh` races).
   No PHP runner here → go to §8 instead of step 4.

## 1. Implement — the rules that hold in every session, and why

- **Locks before writes (ADR-020).** Every garment a flow mutates is `lockForUpdate()`-ed in
  ascending id order INSIDE the transaction, before `InventoryMovementService::record()`, and
  re-validated under the lock; multi-garment flows lock the whole set in ONE transaction. The
  alternative — filtering first, locking later — is how negative stock happens. A real race ends
  in 55P03 (retry only where the precedent does, SQLSTATE-only) or in a NAMED refusal.
- **Serials** come from `pg_advisory_xact_lock(offset + fiscal_year_id)`; `count()+1` is a FAIL
  in `static_checks.py`. Fiscal year Jul 1 – Jun 30, `YY-NNNNN` restarts each July; documents
  are "now" documents; a closed FY refuses.
- **Movement registry.** A session that governs a type registers it in
  `InventoryMovementService::ALLOWED_FROM_STATUSES` with the FULL transition battery — every legal
  from-status proven, every illegal one refused with zero side effects — and corrects
  `determineToStatus()` where the target is context-driven. `InventoryMovement::TYPES` stays closed;
  the writer-guard allow-lists in `tests/Unit/Architecture/` must not grow (a direct write is
  wrong, not the guard).
- **Audit inside, events after (ADR-021).** The audit row is written in the transaction;
  `dispatch()` runs after commit. Extend `AuditService::inferCategory()` for new prefixes and
  prove it. A forced mid-transaction failure must leave zero movement / audit / serial rows.
- **Authorization is proven, not assumed.** A Policy per model and Livewire component, tokens from
  the seeder, the five-role matrix (200 vs 403) and the branch/channel walls tested in the SAME
  session as the route. Purchase cost and supplier data never render for non-admins (docs/05
  §4.1) — tested with a poisoned value (the 777.77 precedent). Evidence files on the PRIVATE disk.
- **Refusals have names.** Typed domain exceptions / `ValidationException` keys /
  `AuthorizationException`; the UI renders the service's error bag verbatim — never a generic
  "something went wrong".
- **Dates (ADR-018).** Aggregates and operational lists pin "today" SERVER-side for non-admins (a
  crafted range is ignored); transactional search allows any date; timestamps app-side `now()`.
- **UI sessions.** Zero business logic in components; the `x-ui.*` kit + token classes (the only
  color families: brand, gray, red, amber, emerald); responsive 360–1920 with zero overflow
  (probe at 390/743/1280/1920); dark-mode safe; `x-ui.confirm` instead of `wire:confirm`/`onclick`
  (one confirm per page — the window-event constraint); static routes inside a group BEFORE
  `{param}` wildcards (the `transfers/discrepancies` 500 lesson); a structural-guard test (kit
  resolution, directive balance, off-brand, compile + lint); browser evidence under
  `storage/app/public/scope-*/` via a `scripts/seed_*_evidence.php` + `*_evidence.sh` pair.
- **No scope creep, no silent deferral.** Anything that belongs to a later phase gets an
  `@deferred(Phase N)` note at the site AND a roadmap anchor in the same commit (`static_checks.py`
  warns when docs/11 is untouched).
- **ADRs land with the feature.** Every architectural decision gets its ADR
  (Context / Decision / Rejected alternatives / Consequences + the Summary row) in the feature
  commit; cite it from code. "A decision without an ADR is a lost decision."
- **Never weaken a test.** Updating a PIN while preserving its semantic (e.g. the registry's
  "exactly one ungoverned type" → "zero ungoverned") is not a weakening; say so in the execution
  notes. Deleting, skipping, loosening, or replacing without a documented rationale is.
- **New failure found mid-session** → regression test first, then the fix.

## 2. Test batteries by session type

| Session type | The suite must prove |
|---|---|
| Data model (N.1) | migrations apply on fresh PostgreSQL; constraints proven by raw SQL (23514 / 23505); number service format + FY restart + closed-FY refusal + concurrency; policies + five-role matrix; registry battery + writer guard; typed events; `route:list` boots |
| Service | the full loop end to end with every row exact; each named refusal; role matrix; audit completeness + rollback atomicity; events after commit; FY gates; REAL races on `ConcurrencyTestCase` (two/three connections, exactly one winner, 55P03 or the named refusal, zero projection drift) |
| UI | five-role route matrices + walls; the verbatim refusal copy rendered; ADR-018 pin; sensitive sweep (cost absent); structural guard; responsive probe; evidence dir; `npm run build` |
| Integration (N.last) | lifecycle E2E with every movement row exact + the three-way projection agreement after every step; selective paths; the five-role matrix over EVERY phase route; audit completeness + rollback; sensitive sweep; ADR-018; FY gates; docs/06 budgets; contention consolidation; ADR cross-refs — plus `Phase{N}CrossModuleContentionTest` and the docs closure |

Pest habits the repo learned: `toContain()` takes no message (a second argument is a NEEDLE);
`assertSee(..., escape: false)` cannot match apostrophed copy (needles apostrophe-free);
`assertSet` reads the snapshot; `auth()->login()` writes a `user.update` audit row — capture a
refused-action baseline AFTER login.

## 3. Verify — the evidence ladder

- While implementing: `evidence.sh --filter=<Suite>` per suite (targeted; never two at once).
- At the end: `evidence.sh --all` → the EVIDENCE block. Write before → after exactly (tests AND
  assertions; "ONE uninterrupted run, 507.23s"; Pint file count; route count before → after).
  The delta should be the tests you wrote; anything else moved — explain.
- `python3 -I static_checks.py` (staged) → 0 FAIL; every WARN fixed or answered in the commit.
- Assets changed → the `--all` run built them; a stale build is the classic "page looks broken".

## 4. Commit 1 — the work

`git add` the explicit paths. Message forms (CLAUDE.md rule 12 — numbers in the message):

```
feat(<scope>): session N.M — <title>: <the deliverables, comma-separated>
test(phase-N): integration & hardening — full lifecycle, permissions, audit
```
`<scope>` from the module (`stock`, `inventory`, `sales`, `cash`, `purchasing`, `pos`, `sync`,
`transfers`, `catalog`…). Subject ≤ ~72 chars where possible; the body carries the numbers
(`Suite A/B → C/D on fresh PostgreSQL, ONE run, ###.##s · Pint N files clean · route:list X → Y`)
and anything a reviewer must know (a deliberate expectation change, a plan correction).

## 5. Commit 2 — the record (the hash of commit 1 is only known now)

```
docs(phase-N): session N.M complete — record the N.M commit hash (<h>) in the tracker, the
acceptance criteria and the status header; CURRENT-STATUS → N.M COMPLETE (A/B), next N.(M+1);
the execution notes recorded (<the 3–6 findings, comma-separated>)
```

In the same commit:
1. Tracker row → `| N.M <title> | COMPLETE | <h> |`.
2. Acceptance boxes → `- [x]`, only the ones you watched pass.
3. `### Execution notes — Session N.M (what the implementation taught)` — plan vs. reality, the
   findings, the numbers before → after, the new suites with their test counts. Precedent: every
   session from 7.2 onward has one.
4. `docs/11` when a carry-forward row was delivered or an anchor was re-deferred; `docs/06` when a
   budget was measured; `docs/05`/`docs/03` when amended (those belong with the feature commit).
5. `docs/CURRENT-STATUS.md`: prepend the `> Last verified:` entry (`**SESSION N.M COMPLETE
   (commit \`<h>\`, pushed): <title> — suite A/B on fresh PostgreSQL (ONE uninterrupted run, …);
   Pint N clean; route:list … ** Delivered: … **NEXT: Session N.(M+1) — …**`), update the board
   row's evidence cell (`N.M at \`<h>\` (A/B): …`), and the Next-actions item (strike the done
   session, bold the new Next).
6. `docs/client/*.md` when user-facing behavior changed — corrected in the same docs commit.
7. `python3 -I docs_lint.py` → 0 FAIL BEFORE committing (it checks the hash exists and is an
   ancestor, the boxes, the order, the board agreement).

## 6. Push and prove it

`git push origin main` (both commits) → `git fetch` → `git rev-list --left-right --count
origin/main...HEAD` is `0 0`. Only then write "pushed". If the push fails (credentials, rejected
non-fast-forward) → stop, report "committed locally, NOT pushed" with the exact commands; never
force-push; never delete unmerged work.

## 7. Phase close — the integration session's extra closure

After `test(phase-N): integration & hardening` lands and is pushed, the docs commit:

```
docs(phase-N): PHASE N COMPLETE — record the N.<last> commit hash (<h>) in the tracker, the
status header (PHASE N COMPLETE, all K sessions pushed) and the acceptance criteria; the
execution notes recorded (…); docs/11 Phase N → IMPLEMENTATION COMPLETE with the exit criteria
met and the re-deferred anchors restated (… → Phase N+1/…); docs/06 gains the Phase N
measured-budget table (…); CURRENT-STATUS → phase board N → DONE, next actions → the Phase N+1
planning gate
```
Also: the breakdown header → `PHASE N COMPLETE — all K sessions (N.0–N.last) implemented, tested and
pushed. … Next: the Phase N+1 planning gate.`; the board row → `**PHASE N DONE** (N.0–N.last) —
the Phase N+1 planning gate NEXT`; the Next-actions list → a new item "Phase N+1 planning".
The next VERDICT will then be `PLAN Phase N+1`.

## 8. The no-PHP sandbox branch — authored, NOT run

When `evidence.sh` says NOT RUN (exit 3) a session can be *authored*, never *completed*:

- **Branch**: `feature/<slug>`, never `main`. One feature per branch, kept small.
- **Evidence you may claim**: `static_checks.py` clean; a real `npm run build`; Blade directive +
  PHP delimiter balance; and nothing else. Say exactly that.
- **Commit body**: "Sandbox-authored, NO PHP runtime — static checks + a real `npm run build` ARE
  the evidence; suite NOT run here (iron rule 8). Expected +N tests — pin the real number on the
  first run." Every count in docs is labelled *expected*.
- **Tracker / CURRENT-STATUS**: if the work maps to a tracked session, the row becomes
  `AUTHORED (NOT RUN) | <h>` — never `COMPLETE`; prepend a `Last verified` entry titled
  `<FEATURE> AUTHORED (branch …) — … NO suite run …` ending with the owner-side protocol:
  `git pull` → `docker compose run --rm app php artisan migrate` (if a migration) →
  `--filter=<Suite>` then ONE full suite → the browser checklist.
- **PR** after the last commit is pushed (iron rule 9), through the GitHub connector if available,
  otherwise give the user the compare URL to open it. The owner merges.
- **Forbidden**: pushing to `main`; a green claim; markup rewrites of the most-used pages without
  a browser (the POS pass was reverted within hours); multi-session scope; new permission tokens
  without the owner's matrix review.

## 9. If you must stop mid-session

Never commit a half-session to `main`. Put the work on `wip/session-N.M`, push it, and in the
next docs commit note in CURRENT-STATUS "Next actions" exactly what is done, what is unverified and
where the branch is. Report the same to the user. Resume by reading that note, not memory.
