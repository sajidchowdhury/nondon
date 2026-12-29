#!/usr/bin/env bash
# Shared helpers for the nondon-phase-driver scripts. Sourced, never executed.
#
# Everything here is read-only with respect to the repository.

# nondon_find_repo <dir> — walk upward from <dir> until a directory (or its nondon/ child) holding
# both docs/CURRENT-STATUS.md and composer.json is found; print it. Fails quietly.
nondon_find_repo() {
  local dir="$1"
  while [ -n "$dir" ] && [ "$dir" != "/" ] && [ "$dir" != "." ]; do
    local cand
    for cand in "$dir" "$dir/nondon"; do   # the repo itself, or a clone in a nondon/ child (z.ai project layout)
      if [ -f "$cand/docs/CURRENT-STATUS.md" ] && [ -f "$cand/composer.json" ]; then
        printf '%s\n' "$cand"
        return 0
      fi
    done
    dir="$(dirname "$dir")"
  done
  return 1
}

# nondon_repo — print the repo root. Search order: $NONDON_REPO, upward from the
# script's own directory (the in-repo copy lives under .claude/skills/), upward
# from the PWD, then ./nondon (a sibling clone).
nondon_repo() {
  local script_dir candidate
  script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
  for candidate in "${NONDON_REPO:-}" \
                   "$(nondon_find_repo "$script_dir" || true)" \
                   "$(nondon_find_repo "$PWD" || true)" \
                   "$PWD/nondon"; do
    [ -n "$candidate" ] || continue
    if [ -f "$candidate/docs/CURRENT-STATUS.md" ] && [ -f "$candidate/composer.json" ]; then
      printf '%s\n' "$candidate"
      return 0
    fi
  done
  echo "ERROR: nondon repo not found (looked upward from the script dir and from the PWD, then \$NONDON_REPO and ./nondon)." >&2
  echo "       cd into the repo, or: export NONDON_REPO=/path/to/nondon" >&2
  return 1
}

# trunc <n> — stdin → first <n> CHARACTERS (not bytes). The docs are full of
# →, ✓ and em dashes; byte-based cutting would leave broken characters behind.
trunc() {
  if command -v python3 >/dev/null 2>&1; then
    python3 -I -c 'import sys
sys.stdin.reconfigure(errors="replace"); sys.stdout.reconfigure(errors="replace")
n = int(sys.argv[1])
for l in sys.stdin:
    s = l.rstrip("\n")
    sys.stdout.write(s[:n] + ("\n" if l.endswith("\n") else ""))' "$1"
  else
    awk -v n="$1" '{ print substr($0, 1, n) }'
  fi
}

# has <command> — silent boolean.
has() { command -v "$1" >/dev/null 2>&1; }
