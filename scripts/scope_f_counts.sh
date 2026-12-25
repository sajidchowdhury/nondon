#!/usr/bin/env bash
# Scope F — directive-count baseline/compare for the auth-surface files.
# Usage: scope_f_counts.sh            (baseline snapshot -> scripts/scope_f_baseline.txt)
#        scope_f_counts.sh compare    (diff current counts vs baseline)
set -euo pipefail
cd /home/z/my-project/nondon

FILES=(
  resources/views/layouts/auth.blade.php
  resources/views/livewire/auth/login.blade.php
  resources/views/livewire/identity/password/change.blade.php
  resources/views/livewire/identity/password/force-change.blade.php
  resources/views/livewire/auth/role-switcher.blade.php
)

counts() {
  local f="$1"
  printf '%s\n' "file: $f"
  printf '  wire=%s\n' "$(grep -oE 'wire:[a-z.]+' "$f" | wc -l)"
  printf '  error=%s\n' "$(grep -c '@error' "$f" || true)"
  printf '  gate=%s\n' "$(grep -cE '@can|hasRole|@unless|@switch' "$f" || true)"
  printf '  xdata=%s\n' "$(grep -c 'x-data' "$f" || true)"
  printf '  onclick=%s\n' "$(grep -c 'onclick' "$f" || true)"
  printf '  kit=%s\n' "$(grep -oE '<x-ui\.[a-z.-]+' "$f" | wc -l)"
  printf '  offbrand=%s\n' "$(grep -cE '(indigo|blue|purple|teal|orange|slate|green|emerald|yellow)-[0-9]' "$f" || true)"
}

if [ "${1:-}" = "compare" ]; then
  TMP=$(mktemp)
  for f in "${FILES[@]}"; do counts "$f"; done > "$TMP"
  echo "=== DELTA vs baseline (only offbrand should drop) ==="
  diff scripts/scope_f_baseline.txt "$TMP" || true
  rm -f "$TMP"
else
  for f in "${FILES[@]}"; do counts "$f"; done > scripts/scope_f_baseline.txt
  echo "=== BASELINE RECORDED ==="
  cat scripts/scope_f_baseline.txt
fi
