#!/usr/bin/env bash
cd /home/z/my-project/nondon
OUT=storage/app/public/scope-cash1
ab() { agent-browser "$@" 2>&1 | tail -1; }
login() {
  ab cookies clear >/dev/null; ab storage local clear >/dev/null
  ab open http://127.0.0.1:8099/login >/dev/null; ab wait --load networkidle >/dev/null
  ab find label "Username" fill "$1" >/dev/null
  ab find label "Password" fill "$2" >/dev/null
  ab find role button click --name "Sign in" >/dev/null
  ab wait --url "/dashboard" >/dev/null
  ab get url
}
dark() { ab eval "document.documentElement.classList.add('dark'); localStorage.setItem('theme','dark'); 'ok'" >/dev/null; }
light() { ab eval "document.documentElement.classList.remove('dark'); localStorage.setItem('theme','light'); 'ok'" >/dev/null; }
login cashadmin 'Cash#2026'
ab set viewport 1280 800 >/dev/null
for p in "cash/discrepancies:admin-discrepancies-1280" "cash/discrepancies/closings/2:admin-closing-resolve-1280" "cash/discrepancies/handovers/2:admin-handover-resolve-1280" "cash/accounts:admin-accounts-1280" "cash/accounts/2:admin-ledger-1280"; do
  url=${p%%:*}; name=${p##*:}
  light; ab open "http://127.0.0.1:8099/$url" >/dev/null; ab wait --load networkidle >/dev/null
  ab screenshot --full "$OUT/$name.png" | tail -1
done
dark; ab open "http://127.0.0.1:8099/cash/discrepancies/closings/2" >/dev/null; ab wait --load networkidle >/dev/null; dark
ab screenshot --full "$OUT/admin-closing-resolve-dark-1280.png" | tail -1
ab open "http://127.0.0.1:8099/cash/discrepancies" >/dev/null; ab wait --load networkidle >/dev/null; dark
ab screenshot --full "$OUT/admin-discrepancies-dark-1280.png" | tail -1
ab open "http://127.0.0.1:8099/cash/accounts" >/dev/null; ab wait --load networkidle >/dev/null; dark
ab screenshot --full "$OUT/admin-accounts-dark-1280.png" | tail -1
light
login cashsup 'Cash#2026'
ab set viewport 1280 900 >/dev/null
ab open "http://127.0.0.1:8099/cash/closings/new" >/dev/null; ab wait --load networkidle >/dev/null
ab screenshot --full "$OUT/supervisor-closing-create-1280.png" | tail -1
dark; ab screenshot --full "$OUT/supervisor-closing-create-dark-1280.png" | tail -1; light
ab open "http://127.0.0.1:8099/cash/handovers/3" >/dev/null; ab wait --load networkidle >/dev/null
ab screenshot --full "$OUT/supervisor-handover-receive-1280.png" | tail -1
ab open "http://127.0.0.1:8099/cash/closings" >/dev/null; ab wait --load networkidle >/dev/null
ab screenshot --full "$OUT/supervisor-closings-1280.png" | tail -1
login cashsale 'Cash#2026'
ab set viewport 1280 800 >/dev/null
ab open "http://127.0.0.1:8099/cash/handovers/new" >/dev/null; ab wait --load networkidle >/dev/null
ab screenshot --full "$OUT/salesperson-handover-create-1280.png" | tail -1
dark; ab screenshot --full "$OUT/salesperson-handover-create-dark-1280.png" | tail -1; light
ab set viewport 390 844 >/dev/null
ab open "http://127.0.0.1:8099/cash/handovers" >/dev/null; ab wait --load networkidle >/dev/null
ab screenshot --full "$OUT/salesperson-handover-list-390.png" | tail -1
ab open "http://127.0.0.1:8099/cash/handovers/new" >/dev/null; ab wait --load networkidle >/dev/null
ab screenshot --full "$OUT/salesperson-handover-create-390.png" | tail -1
ab open "http://127.0.0.1:8099/cash/handovers/2" >/dev/null; ab wait --load networkidle >/dev/null
ab screenshot --full "$OUT/salesperson-handover-view-390.png" | tail -1
ab set viewport 1920 1080 >/dev/null
ab open "http://127.0.0.1:8099/cash/handovers" >/dev/null; ab wait --load networkidle >/dev/null
ab screenshot --full "$OUT/salesperson-handover-list-1920.png" | tail -1
ab close >/dev/null
echo DONE
