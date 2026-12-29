#!/usr/bin/env bash
# status.sh — read-only orientation snapshot for the Nondon ERP phase workflow.
#
# Prints: repo state · phase board · the ACTIVE phase's Progress Tracker · free
# counters (docs / ADR / migration / advisory-lock offset) · @deferred anchors ·
# what runtime evidence this environment can produce, and ends with a VERDICT
# naming the next action and the skill mode that handles it.
#
# It reads only. It never changes the repo. Run it first, every time, so that
# "where are we?" comes from the files rather than from memory.
#
# usage: status.sh [--phase N]    default: the first board row that is not DONE
set -uo pipefail

. "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/_lib.sh"
REPO="$(nondon_repo)" || exit 2
cd "$REPO" || exit 2

FORCED_PHASE=""
[ "${1:-}" = "--phase" ] && [ -n "${2:-}" ] && FORCED_PHASE="$2"

hr() { printf '\n== %s ==\n' "$1"; }
head_tail() { # long lines: show the beginning AND the end (the "next" pointer lives at the end)
  awk -v head="$1" -v tail="$2" '{ if (length($0) > head + tail + 10) print substr($0, 1, head) "  …  " substr($0, length($0) - tail); else print $0 }'
}

# ---------------------------------------------------------------- repo
hr "REPO"
printf 'path     : %s\n' "$REPO"
printf 'branch   : %s\n' "$(git rev-parse --abbrev-ref HEAD 2>/dev/null || echo '?')"
printf 'HEAD     : %s  %s\n' "$(git rev-parse --short HEAD)" "$(git log -1 --format=%s | trunc 110)"
printf 'upstream : %s\n' "$(git status -sb | head -1)"
dirty="$(git status --porcelain | wc -l | tr -d ' ')"
if [ "$dirty" = 0 ]; then printf 'tree     : clean\n'
elif [ "$(git status --porcelain | grep -vcE '^\?\? \.claude/' | tr -d ' ')" = 0 ]; then
  echo "tree     : clean for session purposes — the only untracked path is this skill's own in-repo copy (.claude/); leave it"
else
  printf 'tree     : DIRTY (%s paths) — commit or stash before a tracked session\n' "$dirty"
  git status --porcelain | head -6 | while IFS= read -r l; do printf '           %s\n' "$(printf '%s' "$l" | trunc 110)"; done
fi
printf 'vs origin/main: %s — as of the LAST FETCH (%s); a tracked session runs `git fetch` first\n' \
  "$(git rev-list --left-right --count origin/main...HEAD 2>/dev/null | awk '{ print "behind " $1 ", ahead " $2 }' || echo 'n/a (no origin/main ref — run git fetch)')" \
  "$(git log -1 --format=%cs origin/main 2>/dev/null || echo unknown)"

# ---------------------------------------------------------------- board
board() { awk '/^## ERP phase board/{f=1;next} /^## /{f=0} f' docs/CURRENT-STATUS.md; }
hr "PHASE BOARD (docs/CURRENT-STATUS.md)"
# every field is cut by the python helper (character-aware); mawk's substr is byte-based and would split → and —
board | awk -F'|' '/^\| [0-9]+ \|/ {
  s = $4; gsub(/^[ \t]+|[ \t]+$/, "", s); gsub(/[ \t]+/, " ", $3); gsub(/^[ \t]+|[ \t]+$/, "", $2);
  printf "%s|%s|%s\n", $2, $3, (s ~ /DONE/ ? "DONE" : "OPEN — " s) }' \
  | while IFS='|' read -r n sc st; do
      printf '  %s  %s  %s\n' "$n" "$(printf '%s' "$sc" | trunc 36)" "$(printf '%s' "$st" | head -1 | trunc 100)"
    done
total="$(board | awk -F'|' '/^\| [0-9]+ \|/' | wc -l | tr -d ' ')"
done_n="$(board | awk -F'|' '/^\| [0-9]+ \|/ && $4 ~ /DONE/' | wc -l | tr -d ' ')"
echo "  $done_n of $total rows DONE"

if [ -n "$FORCED_PHASE" ]; then PHASE="$FORCED_PHASE"; else
  PHASE="$(board | awk -F'|' '/^\| [0-9]+ \|/ { if ($4 !~ /DONE/) { gsub(/[ \t]/, "", $2); print $2; exit } }')"
fi

# ---------------------------------------------------------------- active phase
hr "ACTIVE PHASE ${PHASE:-—}"
if [ -z "$PHASE" ]; then
  echo "Every board row reads DONE — nothing left to drive. Confirm with the user."; exit 0
fi
BREAKDOWN="$(ls docs/*-phase-"${PHASE}"-session-breakdown.md 2>/dev/null | head -1)"
GATE_DOC="$(ls docs/*-phase-"${PHASE}"-pre-implementation-safety-review.md 2>/dev/null | head -1)"
if [ -n "$BREAKDOWN" ]; then
  printf 'breakdown : %s (%s) — read it through section.sh, never whole\n' "$BREAKDOWN" "$(wc -c < "$BREAKDOWN" | awk '{ printf "%.0f KB", $1 / 1024 }')"
  printf 'status   : %s\n' "$(grep -m1 '^\*\*Status:\*\*' "$BREAKDOWN" | trunc 230)"
else
  echo "breakdown : NONE — the phase is unplanned"
fi
if [ -n "$GATE_DOC" ]; then
  printf 'gate doc : %s — %s\n' "$GATE_DOC" "$(grep -m1 'GATE VERDICT' "$GATE_DOC" | trunc 150)"
else
  echo "gate doc : none"
fi

NEXT=""
if [ -n "$BREAKDOWN" ]; then
  tracker_rows() { awk '/^## Progress Tracker/{f=1;next} /^## /{f=0} f && /^\|/' "$BREAKDOWN"; }
  echo
  echo "Progress Tracker:"
  tracker_rows | grep -v '^|---' | while IFS= read -r r; do printf '  %s\n' "$(printf '%s' "$r" | trunc 150)"; done
  rows_total="$(tracker_rows | grep -cE '^\| [0-9]+\.[0-9]+ ' | tr -d ' ')"
  rows_done="$(tracker_rows | grep -E '^\| [0-9]+\.[0-9]+ ' | grep -c '| COMPLETE |' | tr -d ' ')"
  echo "  rows: $rows_done of $rows_total COMPLETE"
  NEXT="$(awk '/^## Progress Tracker/{f=1;next} /^## /{f=0} f && /^\| [0-9]+\.[0-9]+ / {
    id=$2; sub(/ .*/, "", id); s=$3; gsub(/^[ \t]+|[ \t]+$/, "", s); if (s !~ /^COMPLETE/) { print id; exit } }' "$BREAKDOWN")"
fi

# ---------------------------------------------------------------- counters
hr "FREE COUNTERS (verify by grep before using one)"
last_doc="$(ls docs | grep -oE '^[0-9]+' | sort -n | tail -1)"
next_doc="$(awk -v n="$last_doc" 'BEGIN { printf "%02d", n + 1 }')"
printf 'docs       : last docs/%s → next free docs/%s' "$last_doc" "$next_doc"
if [ -n "$BREAKDOWN" ]; then
  reserved="$(grep -oE "docs/[0-9]+-phase-${PHASE}-pre-implementation-safety-review" "$BREAKDOWN" | sort -u | tr '\n' ' ')"
  [ -n "$reserved" ] && printf '   (the breakdown already names the gate doc: %s — use that name)' "$reserved"
fi
echo
printf 'ADRs       : last recorded in docs/10: %s · highest mentioned anywhere in docs/: %s (a gap = ADRs the plan RESERVED — keep those numbers)\n' \
  "$(grep -oE '^## ADR-[0-9]+' docs/10-architecture-decisions.md | sort -t- -k2 -n | tail -1 | sed 's/^## //')" \
  "$(grep -rhoE 'ADR-[0-9]{3}' docs | sort -t- -k2 -n | tail -1)"
last_mig="$(ls app/Modules/*/Database/Migrations/*.php | sed 's|.*/||' | grep -oE '_[0-9]{6}_' | tr -d _ | sort -n | tail -1)"
printf 'migrations : last %s → next %s (app/Modules/<Module>/Database/Migrations/2025_01_01_NNNNNN_*.php)\n' "$last_mig" "$(awk -v n="$last_mig" 'BEGIN { printf "%06d", n + 1 }')"
offsets="$(grep -rhoE '90000[0-9]{2}' app/Modules/*/Services/*NumberService.php app/Modules/Organization/Services/FiscalYearService.php 2>/dev/null | sort -n | uniq | tr '\n' ' ')"
printf 'advisory   : pg_advisory lock offsets in use: %s→ next %s (one per number service — never count()+1)\n' "$offsets" "$(echo "$offsets" | tr ' ' '\n' | grep -E '[0-9]' | sort -n | tail -1 | awk '{ printf "%07d", $1 + 1 }')"
printf 'movements  : %s TYPE_* constants in InventoryMovement (TYPES stays a closed vocabulary)\n' "$(grep -cE "const TYPE_[A-Z_]+ = '" app/Modules/Inventory/Models/InventoryMovement.php)"

# ---------------------------------------------------------------- deferred anchors
hr "@deferred(Phase ${PHASE}) ANCHORS — the fact base a plan or gate must evidence"
code_n="$(grep -rnE "@deferred\(Phase ${PHASE}\b[^)]*\)" app tests database config resources routes 2>/dev/null | wc -l | tr -d ' ')"
echo "code sites: $code_n · docs/11 mentions: $(grep -cE "@deferred\(Phase ${PHASE}\b" docs/11-development-roadmap.md)"
if [ -n "$BREAKDOWN" ]; then
  inv="$(awk '/^### 3\.8 /{f=1;next} /^##/{f=0} f && /^\| [0-9]+ \|/' "$BREAKDOWN" | wc -l | tr -d ' ')"
  echo "breakdown §3.8 inventory: $inv anchors — it counts MORE than the code sites on purpose: the rest are roadmap 'Anchor (…)' notes,"
  echo "                           pre-carried schema columns, and 'Phase N' docblocks. The gate evidences every §3.8 row; code sites alone are not the list."
fi
grep -rnE "@deferred\(Phase ${PHASE}\b[^)]*\)" app tests database config resources routes 2>/dev/null \
  | sed -E 's/^([^:]+:[0-9]+):[[:space:]]*/\1  /' | head -24 | while IFS= read -r l; do printf '  %s\n' "$(printf '%s' "$l" | trunc 170)"; done

# ---------------------------------------------------------------- proven vs unproven on main
hr "PROOF GAP — what landed on main after the last tracker-proven green run"
last_green="$(grep -hE '^\| [0-9]+\.[0-9]+ .*\| COMPLETE +\|' docs/*-session-breakdown.md 2>/dev/null \
  | grep -oE '\| +[0-9a-f]{7,40}' | tr -d '| ' | while read -r h; do
      git merge-base --is-ancestor "$h" HEAD 2>/dev/null && echo "$(git log -1 --format=%ct "$h" 2>/dev/null) $h"
    done | sort -n | tail -1 | cut -d' ' -f2)"
if [ -n "$last_green" ]; then
  numbers="$(grep -oE "\`${last_green}\`[^\n(]{0,24}\([0-9,]+/[0-9,]+\)" docs/CURRENT-STATUS.md | head -1 | grep -oE '\([0-9,]+/[0-9,]+\)')"
  code_n="$(git rev-list --count --no-merges "${last_green}..HEAD" -- app routes resources database config tests composer.json composer.lock package.json package-lock.json vite.config.js docker Dockerfile docker-compose.yml 2>/dev/null)"
  total_n="$(git rev-list --count --first-parent "${last_green}..HEAD" 2>/dev/null)"
  echo "last proven green : $last_green $(git log -1 --format='(%cs)' "$last_green") ${numbers:-(suite count not found in CURRENT-STATUS)}"
  echo "since, on main    : $total_n first-parent commits · $code_n code/test/dependency commits — UNPROVEN by any recorded suite run"
  echo "                    (the gate's baseline re-proof must cover THESE; sandbox-authored merges are how a stale baseline hides a fatal error)"
  git log --first-parent --format='  %h %cs %s' "${last_green}..HEAD" | head -14 | while IFS= read -r l; do printf '%s\n' "$(printf '%s' "$l" | trunc 118)"; done
else
  echo "no COMPLETE tracker hash found in docs/*-session-breakdown.md — cannot compute the proof gap"
fi

# ---------------------------------------------------------------- runtime
hr "RUNTIME — what evidence this environment can produce"
for b in php composer docker psql node npm python3; do
  if has "$b"; then printf '  %-9s present\n' "$b"; else printf '  %-9s MISSING\n' "$b"; fi
done
docker_app=no
if has docker && docker compose ps --status running 2>/dev/null | grep -q app; then docker_app=yes; fi
vendor=no; [ -d vendor ] && vendor=yes
printf '  docker compose "app" running: %s · vendor/ present: %s\n' "$docker_app" "$vendor"
RUNTIME=none
if [ "$docker_app" = yes ] || { has php && [ "$vendor" = yes ]; }; then RUNTIME=php; fi
if [ "$RUNTIME" = php ]; then
  echo "  → PHP runner available (run evidence.sh — it proves database reachability by running)"
else
  echo "  → NO PHP RUNNER. The suite cannot run here. Iron rule 8 binds every claim:"
  echo "    say NOT RUN, label expected numbers as expected, never write 'green' without a Tests: line you produced."
fi

# ---------------------------------------------------------------- status heads
hr "CURRENT-STATUS — newest entry + next-action items (head … tail)"
grep -m1 '^> Last verified:' docs/CURRENT-STATUS.md | head_tail 200 240 | sed 's/^/  /'
awk '/^## Next actions/{f=1;next} /^## /{f=0} f && /^[0-9]+\. /' docs/CURRENT-STATUS.md \
  | head -12 | while IFS= read -r l; do printf '  %s\n' "$(printf '%s' "$l" | head_tail 110 200)"; done

# ---------------------------------------------------------------- verdict
hr "VERDICT"
scope="$(board | awk -F'|' -v p="$PHASE" '$2 + 0 == p { s = $3; gsub(/^[ \t]+|[ \t]+$/, "", s); print s }')"
echo "done: $done_n/$total phases · active: Phase $PHASE — $scope"
if [ -z "$BREAKDOWN" ]; then
  echo "NEXT  : PLAN Phase $PHASE — author docs/${next_doc}-phase-${PHASE}-session-breakdown.md"
  echo "MODE  : plan (references/phase-planning.md). The gate doc follows only once the"
  echo "        baseline can be re-proven on a real PHP + PostgreSQL runtime (here: $RUNTIME)."
elif [ -z "$NEXT" ]; then
  echo "NEXT  : CLOSE Phase $PHASE — every tracker row is COMPLETE, the board row is still open"
  echo "MODE  : execute-close — finish the docs closure: roadmap → IMPLEMENTATION COMPLETE,"
  echo "        board row → DONE, next actions → the next planning gate"
  echo "RUN  : docs_lint.py --phase $PHASE   (tells you exactly which closure pieces are missing)"
else
  if [ "$NEXT" = "${PHASE}.0" ]; then
    echo "NEXT  : Session $NEXT — the GATE ($( [ -n "$GATE_DOC" ] && echo "$GATE_DOC exists — read its verdict" || echo "no gate doc yet"))"
    echo "MODE  : execute-gate — re-proves the baseline on fresh PostgreSQL, evidences every anchor,"
    echo "        writes the gate doc. Runtime here: $RUNTIME → $( [ "$RUNTIME" = php ] && echo "can run" || echo "the gate CANNOT pass in this environment (iron rule 8)" )"
    [ "${code_n:-0}" -gt 0 ] && echo "PROOF  : $code_n code/test/dependency commits on main since the last proven green ($last_green) — the baseline at HEAD is UNPROVEN; the gate run is what proves it"
  else
    echo "NEXT  : Session $NEXT of Phase $PHASE — ONE tracked session"
    echo "MODE  : execute — read ONLY its section:"
    echo "        section.sh $BREAKDOWN $NEXT"
    if [ "$RUNTIME" = none ]; then
      echo "NOTE  : no PHP runner here → author on a feature branch + PR with a NOT-RUN disclosure;"
      echo "        tracker status 'AUTHORED (NOT RUN)', never COMPLETE (references/session-execution.md)"
    fi
  fi
fi
if [ -n "$GATE_DOC" ]; then
  echo "BOOT  : CLAUDE.md → the ONE section above → the gate doc's §4 cruxes ($(basename "$GATE_DOC"))"
elif [ "${NEXT:-}" = "${PHASE}.0" ]; then
  echo "BOOT  : CLAUDE.md → the ONE section above (the gate session) → the breakdown's §3.7 decisions + §3.8 anchors"
  echo "        (the cruxes the gate restates live in the BREAKDOWN until the gate doc exists)"
else
  echo "BOOT  : CLAUDE.md → the ONE section above → the breakdown's §3.7 decisions (no gate doc for this phase yet)"
fi
