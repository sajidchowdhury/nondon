# nondon-phase-driver — usage guide

A skill for maintaining the **Nondon ERP** (Laravel modular monolith, `github.com/sajidchowdhury/nondon`)
through the loop you repeat: **see where we are → plan the next phase → do one session → push.**
It reads the project's own files for the truth (`docs/CURRENT-STATUS.md` phase board, the breakdown's
Progress Tracker, git history), follows the project's own conventions (CLAUDE.md iron rules, the
docs/12–27 breakdown/gate pattern, the two-commit protocol), and refuses to claim anything it did
not prove.

## What it does

| You say | The skill does |
|---|---|
| "check nondon status" / "where are we on nondon" / "what's next" | Prints the phase board, the active phase's tracker, the exact next session, what runtime evidence this environment can produce, and the options. Read-only. |
| "plan phase 9" / "create the breakdown for the next phase" (or it is simply the next action) | Authors `docs/<NN>-phase-<N>-session-breakdown.md` on the project's skeleton (purpose + non-goals, carried-forward execution rules, overview with numbered decisions + rejected alternatives, the `@deferred(Phase N)` anchor inventory verified at HEAD, Session N.0 GATE … Session N.last Integration, appendices). If a real PHP + PostgreSQL runtime is available it also runs the gate (re-proves the baseline) and writes the gate doc with PASS; otherwise it marks the gate PENDING, honestly, the way `docs/27` did. |
| "run session 8.1" / "start the next nondon session" / "continue" | Pre-flight (tracker says it is this session, clean tree, baseline re-proven) → implements exactly that section → every acceptance criterion gets a named test → full suite + Pint + route:list → commit 1 (`feat(...)`) → commit 2 recording the real hash in the tracker + CURRENT-STATUS → push → proof. |
| "close phase 8" | The integration session's docs closure: roadmap → IMPLEMENTATION COMPLETE, board → DONE, next actions → next planning gate. |

## Install

The skill is a folder: `SKILL.md` (the instructions), `references/` (5 focused docs), `scripts/` (5
tools). Put it where your agent discovers project skills:

- **z.ai chat**: `skills/nondon-phase-driver/` under the project directory — it is then listed in new
  sessions as `/nondon-phase-driver`. This copy is installed for this project already.
- **Claude Code / Claude Desktop**: `.claude/skills/nondon-phase-driver/` inside the repo — discovered
  automatically. The repo working tree holds the canonical copy at that path (uncommitted — commit it
  with `git add .claude/skills && git commit -m "docs(skill): nondon phase driver"` so it travels with
  the project).
- **Other machines / agents**: copy the whole folder; scripts locate the repo by walking up from the
  script, from the PWD, `$NONDON_REPO`, or `./nondon`.

Needs: `bash`, `git`, `python3`. For real evidence also PHP 8.3+ with PostgreSQL (your Docker stack,
or `references/runtime-bootstrap.md` builds a userspace one in a sandbox).

## Using it

Just talk to the agent; the skill triggers on "nondon", a phase, a session, CURRENT-STATUS, "the gate",
"breakdown", "continue the project", "what's next"…

```
check the nondon project status and tell me what's next          # status
plan phase 9 for nondon                                         # plan
run session 8.1 on nondon                                       # execute one tracked session
run the phase 8 gate                                            # the safety review
```

You can also invoke it explicitly: `/nondon-phase-driver run the next session`.

What you get back every time: the **VERDICT** (done phases / active phase / tracker / next action),
the **evidence** exactly as produced (a `Tests:` line with the run count and duration, or a plain
**NOT RUN** with what was and was not checked), and the **links** to what changed (commit hashes,
the docs touched). The skill ends a session with `origin/main == HEAD` or tells you the push failed.

## What "green" means where

| Environment | Evidence the skill will produce |
|---|---|
| Your machine, Docker (`docker compose up -d app web db`) | the full suite through `docker compose exec -T app php artisan test`, Pint, route:list, `npm run build` — the real numbers, one Pest at a time |
| A sandbox with PHP + PostgreSQL (userspace runtime) | the same through `php -d memory_limit=1G vendor/bin/pest` (`evidence.sh` loads `$HOME/.nondon-runtime.env`) |
| A sandbox without PHP (like the one this skill was built in) | **NOT RUN** — static checks + a real `npm run build` only. Work is *authored* on a feature branch + PR, the tracker says `AUTHORED (NOT RUN)`, and CURRENT-STATUS carries your owner-side protocol (pull → migrate → `--filter=` → ONE full suite → browser checklist). The gate cannot pass here. |

## Rules it enforces (so you do not have to)

One session per conversation; reads ONE session section, never a whole breakdown (57–145 KB) · never
claims green without a `Tests:` line it produced (CLAUDE.md iron rule 8) · never weakens or deletes
a test · never force-pushes or deletes unmerged work · never runs two Pest processes at once · never
commits `.env`/`APP_KEY` · `count()+1` serials, SQLite in tests, duplicate advisory offsets or migration
numbers are hard failures · tracker rows must point at real, pushed commits and COMPLETE sessions must
have every acceptance box ticked (`docs_lint.py`) · pushes only when the user's workflow asks, and
proves the push.

## Scripts (all safe to run by hand)

```
bash scripts/status.sh                               # orientation + VERDICT   (--phase N for another phase)
bash scripts/section.sh docs/27-phase-8-session-breakdown.md 8.1     # ONE session section
bash scripts/evidence.sh [--filter=Suite | --all]    # suite / Pint / routes / build — or NOT RUN (exit 3)
python3 -I scripts/static_checks.py [--all]           # no-PHP checks on staged/changed files; --all = balance of every view + PHP file
python3 -I scripts/docs_lint.py [--phase N | --all]  # do the trackers tell the truth about git? (default: the active phase)
```

## Keeping the skill accurate

Edit the folder in the repo, then re-copy to the project `skills/` directory (z.ai picks the new
version up in the next session). Update `references/status-and-routing.md` §6 when counters move
(ADR numbers, docs numbers, advisory offsets — `status.sh` prints the live ones). If the project
changes its doc pattern, change `references/doc-templates.md` first; the skill follows the templates.

## Troubleshooting

- **"nondon repo not found"** → `cd` into the repo or `export NONDON_REPO=/path/to/nondon`.
- **Skill did not trigger** → name the project ("nondon") or the session id; or `/nondon-phase-driver`.
- **`evidence.sh` exits 4** → another Pest process is live; wait for its `Tests:` line.
- **`evidence.sh` exits 3** → no PHP runner; see the table above (or build one: `references/runtime-bootstrap.md`).
- **`status.sh` says DIRTY with `?? .claude/`** → that is this skill's own in-repo copy, uncommitted; commit it when you like.
- **`docs_lint.py --all` shows 4 FAIL** → known legacy drift in closed phases (hash-less 1.12/3.12 rows; unticked 5.3/5.9 boxes); the active phase lints clean.
- **docs_lint FAIL "commit … does not exist"** → the hash in a tracker row is wrong or the commit is
  not in this clone; fix the row, never the lint.
