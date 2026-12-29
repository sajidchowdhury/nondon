#!/usr/bin/env bash
# section.sh — print exactly ONE session section of a phase breakdown document.
#
# Why this exists: the breakdown docs are 57–145 KB and CLAUDE.md's iron rule 1
# says read ONLY the current session's section. Loading a whole breakdown costs
# context, breaks the cache prefix, and hides the one section that matters. This
# script makes the rule mechanical: it prints the `## Session N.M` heading and
# its sub-sections (Goal, Prerequisites, Deliverables, Acceptance criteria,
# Execution notes) and stops at the next `## ` heading.
#
# usage:
#   section.sh <breakdown.md> <session-id>      e.g. section.sh docs/27-phase-8-session-breakdown.md 8.1
#   section.sh <session-id>                      the breakdown is taken from the active phase on the board
#   section.sh <breakdown.md> --list             list every session heading with its line number + size
#   section.sh <breakdown.md> rules              the §2 "Session Execution Rules" section only
#   section.sh <breakdown.md> overview           §3.1–§3.8 (the overview) — still ~10–20 KB, read it once per phase
set -uo pipefail

. "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/_lib.sh"
REPO="$(nondon_repo)" || exit 2
cd "$REPO" || exit 2

usage() { sed -n '/^# usage:/,/^set -/p' "$0" | sed 's/^# \{0,1\}//' | sed '$d'; }

doc=""; id=""
if [ "${1:-}" = "--help" ] || [ $# -eq 0 ]; then usage; exit 0; fi
if [ $# -ge 2 ]; then doc="$1"; id="$2"; else id="$1"; fi

if [ -z "$doc" ]; then
  phase="$(awk '/^## ERP phase board/{f=1;next} /^## /{f=0} f' docs/CURRENT-STATUS.md \
    | awk -F'|' '/^\| [0-9]+ \|/ { if ($4 !~ /DONE/) { gsub(/[ \t]/, "", $2); print $2; exit } }')"
  [ -n "$phase" ] || { echo "no active phase on the board" >&2; exit 2; }
  doc="$(ls docs/*-phase-"${phase}"-session-breakdown.md 2>/dev/null | head -1)"
  [ -n "$doc" ] || { echo "Phase $phase has no session breakdown yet — plan it first" >&2; exit 2; }
fi
[ -f "$doc" ] || { echo "no such document: $doc" >&2; exit 2; }

bytes() { wc -c | tr -d ' '; }
lines() { wc -l | tr -d ' '; }

tmp_heads=""; out="$(mktemp)"; trap 'rm -f "$out" "$tmp_heads" 2>/dev/null' EXIT
print_range() { # $1 doc, $2 start regex (heading), $3 stop regex (next heading) → prints, then size to stderr
  awk -v start="$2" -v stop="$3" '
    $0 ~ start { f = 1 }
    f && NR > 1 && $0 ~ stop && $0 !~ start { exit }
    f { print }' "$1"
}

case "$id" in
  --list)
    tmp_heads="$(mktemp)"
    echo "$doc — $(bytes < "$doc" | awk '{ printf "%.0f KB", $1 / 1024 }'), $(lines < "$doc") lines"
    echo; echo "Top-level sections:"
    grep -nE '^## ' "$doc" | while IFS=: read -r ln rest; do printf '  %5s  %s\n' "$ln" "$(printf '%s' "$rest" | cut -c1-110)"; done
    echo; echo "Sessions (heading line · section bytes · title):"
    total="$(lines < "$doc")"
    grep -nE '^## ' "$doc" | awk -F: '{ print $1 }' > "$tmp_heads"
    grep -nE '^## Session [0-9]+\.[0-9]+:' "$doc" | while IFS=: read -r ln rest; do
      next="$(awk -v l="$ln" '$1 > l { print $1; exit }' "$tmp_heads")"
      [ -n "$next" ] || next="$((total + 1))"
      printf '  line %-4s %6s bytes  %s\n' "$ln" "$(sed -n "$((ln + 1)),$((next - 1))p" "$doc" | bytes)" "$(printf '%s' "$rest" | cut -c1-96)"
    done
    rm -f "$tmp_heads"
    exit 0;;
  rules)    range='^## 2\. Session Execution Rules'; stop='^## 3\. Session Overview';;
  overview) range='^## 3\. Session Overview';          stop='^## Session [0-9]+\.[0-9]+:';;
  purpose)  range='^## 1\. Purpose';                    stop='^## 2\. Session Execution Rules';;
  appendices) range='^## Appendix A';                   stop='^## Session [0-9]+\.[0-9]+:';;
  *)        case "$id" in
              [0-9]|[0-9].[0-9]|[0-9][0-9].[0-9]) ;;
              *) echo "unknown section '$id' — use a session id like 8.1, or rules | overview | purpose | appendices | --list" >&2; exit 2;;
            esac
            esc="$(printf '%s' "$id" | sed 's/\./\\./g')"
            range="^## Session ${esc}:"; stop='^## ';;
esac

print_range "$doc" "$range" "$stop" > "$out" || { rm -f "$out"; exit 1; }
if [ ! -s "$out" ]; then
  rm -f "$out"
  echo "section '$id' not found in $doc — existing sessions:" >&2
  grep -oE '^## Session [0-9]+\.[0-9]+' "$doc" | sed 's/^## /  /' >&2
  exit 1
fi
cat "$out"
printf '\n[section %s of %s — %s bytes; the whole doc is %s bytes — do not Read it whole]\n' \
  "$id" "$doc" "$(bytes < "$out")" "$(bytes < "$doc")" >&2
rm -f "$out"
