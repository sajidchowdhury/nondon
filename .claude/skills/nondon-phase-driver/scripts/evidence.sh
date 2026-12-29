#!/usr/bin/env bash
# evidence.sh — the evidence ladder. Runs the Pest suite / Pint / route:list /
# vite build through whatever runner this environment has, and prints the exact
# commands plus their summary lines as a paste-ready EVIDENCE block.
#
# The point is honesty, not convenience. CLAUDE.md iron rule 8: "never claim green
# without evidence". When no PHP runner exists this script prints a NOT RUN
# block and exits 3 — so a session in a sandbox without PHP cannot accidentally
# end up claiming a suite result it never produced.
#
# usage:
#   evidence.sh                    full suite + Pint (the baseline / end-of-session run)
#   evidence.sh --filter=Name       one named suite while implementing (repeatable)
#   evidence.sh --full | --pint | --routes | --build | --all
#
# exit: 0 all requested checks green · 1 a check failed · 3 no PHP runner (NOT RUN)
#       4 refused — another Pest process is live (never two against nondon_test)
set -uo pipefail

. "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/_lib.sh"
REPO="$(nondon_repo)" || exit 2
cd "$REPO" || exit 2

# Optional run-time environment (DB_HOST/DB_PORT/APP_KEY for a userspace runtime) — kept OUTSIDE the
# repo on purpose: APP_KEY and DB credentials never enter a committed file. See references/runtime-bootstrap.md.
RUNTIME_ENV="${NONDON_RUNTIME_ENV:-$HOME/.nondon-runtime.env}"
[ -f "$RUNTIME_ENV" ] && . "$RUNTIME_ENV" && echo "runtime env loaded from $RUNTIME_ENV"

FILTER=""; do_full=0; do_pint=0; do_routes=0; do_build=0
for arg in "$@"; do
  case "$arg" in
    --filter=*) FILTER="${arg#--filter=}";;
    --full) do_full=1;;
    --pint) do_pint=1;;
    --routes) do_routes=1;;
    --build) do_build=1;;
    --all) do_full=1; do_pint=1; do_routes=1; do_build=1;;
    -h|--help) sed -n '/^# usage:/,/^set -/p' "$0" | sed 's/^# \{0,1\}//' | sed '$d'; exit 0;;
    *) echo "unknown option: $arg" >&2; exit 2;;
  esac
done
if [ $do_full$do_pint$do_routes$do_build = "0000" ] && [ -z "$FILTER" ]; then do_full=1; do_pint=1; fi

# ---------------------------------------------------------------- one Pest at a time
others="$(pgrep -f 'vendor/bin/pest|artisan test' | grep -v "^$$\$" || true)"
if [ -n "$others" ]; then
  echo "REFUSED: another Pest / artisan-test process is live (PID(s): $others)."
  echo "Never run two against nondon_test — their migrate:fresh races produce dozens of spurious failures (the 6.9 finding)."
  exit 4
fi

# ---------------------------------------------------------------- runner detection
MODE=""
if has docker && docker compose ps --status running 2>/dev/null | grep -q app; then
  MODE=docker
elif has php && [ -d vendor ]; then
  MODE=local
else
  cat <<'EOF'
== EVIDENCE: NOT RUN ==
No PHP runner in this environment: no running `docker compose` app service, and no
`php` + vendor/ on this machine. Nothing below was executed. Iron rule 8 applies:
  - write "NOT RUN" wherever the suite would be claimed;
  - label every expected number as EXPECTED, never as a result;
  - run static_checks.py (it needs no PHP) and say exactly what it checks and does not;
  - a main-line tracker row cannot become COMPLETE here; use a feature branch + PR
    with the disclosure, and leave the owner-side protocol in CURRENT-STATUS.
EOF
  exit 3
fi

php_cmd() { # the local form needs memory_limit raised (the suite exceeds the 128M CLI default)
  if [ "$MODE" = docker ]; then docker compose exec -T app php "$@"; else php -d memory_limit=1G "$@"; fi
}
suite_cmd() { # $1 = "--filter=..." or empty
  if [ "$MODE" = docker ]; then
    if [ -n "$1" ]; then echo "docker compose exec -T app php artisan test $1"; else echo "docker compose exec -T app php artisan test"; fi
  else
    if [ -n "$1" ]; then echo "php -d memory_limit=1G vendor/bin/pest $1"; else echo "php -d memory_limit=1G vendor/bin/pest"; fi
  fi
}
suite_run() { # $1 = filter flag or empty
  if [ "$MODE" = docker ]; then docker compose exec -T app php artisan test ${1:+"$1"}
  else php -d memory_limit=1G vendor/bin/pest ${1:+"$1"}; fi
}

ts="$(date +%Y%m%d-%H%M%S)"
log="/tmp/nondon-evidence-$ts.log"
head_short="$(git rev-parse --short HEAD)"
rc=0; suite_line=""; suite_rc=""; duration=""; pint_line=""; routes_n=""; build_line=""

section() { printf '\n== %s ==\n' "$1"; }
summary() { # print the lines of a log that matter
  grep -E '^\s*(Tests|Duration|INF|FAIL|Error|ERROR|Showing \[|✓ built|built in)' "$log" | head -40
}

# ---------------------------------------------------------------- suite
if [ $do_full = 1 ] || [ -n "$FILTER" ]; then
  flag=""; [ -n "$FILTER" ] && flag="--filter=$FILTER"
  section "SUITE — $([ -n "$FILTER" ] && echo "targeted: $FILTER" || echo "FULL SUITE, ONE uninterrupted run") · runner: $MODE · HEAD $head_short · $(date '+%Y-%m-%d %H:%M %Z')"
  cmd="$(suite_cmd "$flag")"; echo "command: $cmd"; echo "log    : $log"
  suite_run "$flag" > "$log" 2>&1; suite_rc=$?
  summary
  suite_line="$(grep -E '^\s*Tests:' "$log" | tail -1 | sed 's/^\s*//')"
  duration="$(grep -E '^\s*Duration:' "$log" | tail -1 | sed 's/^\s*Duration:[ ]*//')"
  [ "$suite_rc" = 0 ] || rc=1
fi

# ---------------------------------------------------------------- pint
if [ $do_pint = 1 ]; then
  section "PINT — ./vendor/bin/pint --test"
  php_cmd vendor/bin/pint --test > "$log.pint" 2>&1; prc=$?
  pint_line="$(grep -E '^\s*INF' "$log.pint" | tail -1 | sed 's/^\s*INF[ ]*//')"
  pint_fail="$(grep -cE '^\s*FAIL' "$log.pint" | tr -d ' ')"
  echo "INF: ${pint_line:-?} · FAIL lines: $pint_fail"
  [ "$prc" = 0 ] || rc=1
fi

# ---------------------------------------------------------------- routes
if [ $do_routes = 1 ]; then
  section "ROUTES — php artisan route:list"
  php_cmd artisan route:list > "$log.routes" 2>&1; rrc=$?
  routes_n="$(grep -oE 'Showing \[[0-9]+\] routes' "$log.routes" | head -1)"
  echo "${routes_n:-route:list did not render (exit $rrc) — see $log.routes}"
  [ "$rrc" = 0 ] || rc=1
fi

# ---------------------------------------------------------------- vite build
if [ $do_build = 1 ]; then
  section "ASSETS — npm run build"
  if has npm && [ -d node_modules ]; then
    npm run build > "$log.build" 2>&1; brc=$?
    build_line="$(grep -E 'built in' "$log.build" | tail -1 | sed 's/^[^✓]*✓ //')"
    echo "${build_line:-build finished (exit $brc)}"
    [ "$brc" = 0 ] || rc=1
  else
    echo "SKIPPED: npm or node_modules missing (npm ci first). Asset changes are UNVERIFIED."
    rc=1
  fi
fi

# ---------------------------------------------------------------- evidence block
comma() { if has python3; then python3 -I -c 'import re,sys
for m in re.finditer(r"\d+", sys.stdin.read()): print(f"{int(m.group()):,}", end=" "'; else tr '\n' ' '; fi; }
echo
echo "== EVIDENCE (paste into the commit message / docs; nothing here was produced unless stated) =="
echo "HEAD    : $(git rev-parse --short HEAD) · runner: $MODE · $(date '+%Y-%m-%d %H:%M %Z')"
if [ -n "$FILTER" ]; then
  [ -n "$suite_line" ] && echo "targeted: --filter=$FILTER → $suite_line ($duration) · exit $suite_rc"
elif [ $do_full = 1 ]; then
  if [ -n "$suite_line" ]; then
    nums="$(echo "$suite_line" | grep -oE '[0-9]+ passed \([0-9]+ assertions' | grep -oE '[0-9]+' | tr '\n' ' ')"
    echo "suite   : $(echo "$nums" | comma | sed 's/ $//') → written as <passed>/<assertions> · ONE run · $duration · runner $MODE · exit $suite_rc"
    echo "          rule 12: put before → after (tests AND assertions) in the commit message; coverage only moves stronger"
  else
    echo "suite   : NO Tests: line found — the run crashed or never started (see $log). NOT a green run."
    rc=1
  fi
fi
[ $do_pint = 1 ] && echo "pint    : ${pint_line:-?} (FAIL lines $pint_fail) · exit $prc"
[ $do_routes = 1 ] && echo "routes  : ${routes_n:-not rendered} · exit $rrc"
[ $do_build = 1 ] && echo "build   : ${build_line:-SKIPPED}"
echo "exit    : $rc  (0 = every requested check green)"
exit $rc
