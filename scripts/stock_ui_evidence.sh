#!/usr/bin/env bash
# Session 7.8 — Stock Control UI evidence (the 6.7/6.8 pattern): screenshots
# of the stock-control surfaces at the pinned widths, light + dark, into
# storage/app/public/scope-stock1/, plus the five-width overflow probe.
#
# Run: seed first (scripts/seed_stock_ui_evidence.php), serve the app on
# 127.0.0.1:8099 (php artisan serve --port=8099 or php -S), then this script.
# COUNT_IDS / GARMENT_IDS are read from the seeder's output.
cd /home/z/my-project/nondon
OUT=storage/app/public/scope-stock1
BASE=http://127.0.0.1:8099
mkdir -p "$OUT"

# The fixture ids: `php scripts/seed_stock_ui_evidence.php | tee /tmp/stockseed.txt`
IN_PROGRESS=${IN_PROGRESS:-$(grep -oP 'in_progress=\K[^ ]+' /tmp/stockseed.txt | cut -d'#' -f2)}
COUNTED=${COUNTED:-$(grep -oP 'counted=\K[^ ]+' /tmp/stockseed.txt | cut -d'#' -f2)}
SUBMITTED=${SUBMITTED:-$(grep -oP 'submitted=\K[^ ]+' /tmp/stockseed.txt | cut -d'#' -f2)}
MISSING_GARMENT=${MISSING_GARMENT:-$(grep -oP 'garment=\K[0-9]+' /tmp/stockseed.txt)}
MISPLACED_TARGET=${MISPLACED_TARGET:-$(grep -oP 'target=\K[0-9]+' /tmp/stockseed.txt)}

ab() { agent-browser "$@" 2>&1 | tail -1; }
probe() { ab eval "document.documentElement.scrollWidth - document.documentElement.clientWidth"; }
dark() { ab eval "document.documentElement.classList.add('dark'); localStorage.setItem('theme','dark'); 'ok'" >/dev/null; }
light() { ab eval "document.documentElement.classList.remove('dark'); localStorage.setItem('theme','light'); 'ok'" >/dev/null; }
shot() { ab wait 300 >/dev/null; ab screenshot --full "$OUT/$1" | grep -q "Screenshot saved" && echo "shot $1"; }
login() {
  ab cookies clear >/dev/null; ab storage local clear >/dev/null
  ab open "$BASE/login" >/dev/null; ab wait --load networkidle >/dev/null
  ab find label "Username" fill "$1" >/dev/null
  ab find label "Password" fill "$2" >/dev/null
  ab find role button click --name "Sign in" >/dev/null
  ab wait --url "/dashboard" >/dev/null
}

echo "== OVERFLOW PROBE (the five widths, the 6.7 rule) =="
login stockadmin 'Stock#2026'
for w in 390 768 1024 1280 1920; do
  ab set viewport $w 900 >/dev/null
  for p in "stock-counts" "stock-counts/new" "stock-counts/approvals" "stock-counts/$IN_PROGRESS" "stock-counts/$SUBMITTED/review" "transfers/discrepancies"; do
    ab open "$BASE/$p" >/dev/null; ab wait --load networkidle >/dev/null
    o=$(probe); [ "$o" != "0" ] && echo "OVERFLOW $p @$w = $o"
  done
done
echo "probe done"

echo "== ADMIN SCREENSHOTS =="
light; ab set viewport 1280 800 >/dev/null
ab open "$BASE/stock-counts" >/dev/null; ab wait --load networkidle >/dev/null; shot admin-count-list-1280.png
dark; shot admin-count-list-dark-1280.png; light
ab open "$BASE/stock-counts/approvals" >/dev/null; ab wait --load networkidle >/dev/null; shot admin-approval-queue-1280.png
dark; shot admin-approval-queue-dark-1280.png; light
ab open "$BASE/stock-counts/$SUBMITTED/review" >/dev/null; ab wait --load networkidle >/dev/null; shot admin-count-review-decisions-1280.png
dark; shot admin-count-review-decisions-dark-1280.png; light
ab open "$BASE/transfers/discrepancies" >/dev/null; ab wait --load networkidle >/dev/null; shot admin-transfer-discrepancy-queue-1280.png
dark; shot admin-transfer-discrepancy-queue-dark-1280.png; light

echo "== SUPERVISOR SCREENSHOTS =="
login stocksup1 'Stock#2026'
ab set viewport 1280 800 >/dev/null
ab open "$BASE/stock-counts/new" >/dev/null; ab wait --load networkidle >/dev/null; shot supervisor-count-initiate-1280.png
dark; shot supervisor-count-initiate-dark-1280.png; light
ab open "$BASE/stock-counts/$IN_PROGRESS" >/dev/null; ab wait --load networkidle >/dev/null; shot supervisor-count-sheet-scan-1280.png
dark; shot supervisor-count-sheet-scan-dark-1280.png; light
ab open "$BASE/stock-counts/$COUNTED/review" >/dev/null; ab wait --load networkidle >/dev/null; shot supervisor-count-review-submit-1280.png
dark; shot supervisor-count-review-submit-dark-1280.png; light

echo "== GARMENT HOOKS (the B2 supervisor) =="
login stocksup2 'Stock#2026'
ab set viewport 1280 800 >/dev/null
ab open "$BASE/garments/$MISSING_GARMENT" >/dev/null; ab wait --load networkidle >/dev/null; shot supervisor-garment-recovery-1280.png
dark; shot supervisor-garment-recovery-dark-1280.png; light
ab open "$BASE/garments/$MISPLACED_TARGET" >/dev/null; ab wait --load networkidle >/dev/null; shot supervisor-garment-misplaced-1280.png

echo "== NARROW + WIDE =="
ab set viewport 390 844 >/dev/null
ab open "$BASE/stock-counts/$IN_PROGRESS" >/dev/null; ab wait --load networkidle >/dev/null; shot supervisor-count-sheet-390.png
ab open "$BASE/stock-counts" >/dev/null; ab wait --load networkidle >/dev/null; shot supervisor-count-list-390.png
ab set viewport 1920 1080 >/dev/null
ab open "$BASE/stock-counts/approvals" >/dev/null; ab wait --load networkidle >/dev/null; shot admin-approval-queue-1920.png
ab close >/dev/null
echo DONE
