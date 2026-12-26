#!/usr/bin/env bash
# Session 6.8 — browser evidence for the expense / supplier-payment /
# payment-method surfaces (the scope-G/H pattern, continuing
# cash_ui_evidence.sh): screenshots at 1280 light + dark, the salesperson
# surfaces at 390, and the scrollWidth overflow probe at the pinned widths.
set -u
cd /home/z/my-project/nondon
OUT=storage/app/public/scope-cash2
mkdir -p "$OUT"
BASE=http://127.0.0.1:8099
ab() { agent-browser "$@" 2>&1 | tail -1; }
login() {
  ab cookies clear >/dev/null; ab storage local clear >/dev/null
  ab open "$BASE/login" >/dev/null; ab wait --load networkidle >/dev/null
  ab find label "Username" fill "$1" >/dev/null
  ab find label "Password" fill "$2" >/dev/null
  ab find role button click --name "Sign in" >/dev/null
  ab wait --url "/dashboard" >/dev/null
}
probe() { ab eval "document.documentElement.scrollWidth - document.documentElement.clientWidth"; }
dark() { ab eval "document.documentElement.classList.add('dark'); localStorage.setItem('theme','dark'); 'ok'" >/dev/null; }
light() { ab eval "document.documentElement.classList.remove('dark'); localStorage.setItem('theme','light'); 'ok'" >/dev/null; }
shot() { ab set viewport 1280 800 >/dev/null; ab wait 300 >/dev/null; ab screenshot --full "$OUT/$1" | grep -q "Screenshot saved" && echo "shot $1"; }

echo "== OVERFLOW PROBE (admin screens) =="
login cashadmin 'Cash#2026'
for w in 390 768 1024 1280 1920; do
  ab set viewport $w 900 >/dev/null
  for p in expenses expenses/new expenses/2 suppliers/1 suppliers/1/payments/new "suppliers/1/payments/new?credit=1" supplier-payments/1 supplier-payments/2 supplier-payments/3 settings/payment-methods; do
    ab open "$BASE/$p" >/dev/null; ab wait --load networkidle >/dev/null
    o=$(probe); [ "$o" != "0" ] && echo "OVERFLOW $p @$w = $o"
  done
done
echo "probe done"

echo "== ADMIN SCREENSHOTS =="
light; ab open "$BASE/expenses" >/dev/null; ab wait --load networkidle >/dev/null; shot admin-expenses-1280.png
dark; shot admin-expenses-dark-1280.png; light
ab open "$BASE/expenses/2" >/dev/null; ab wait --load networkidle >/dev/null; shot admin-expense-view-pending-1280.png
ab open "$BASE/expenses/3" >/dev/null; ab wait --load networkidle >/dev/null; shot admin-expense-view-approved-1280.png
dark; shot admin-expense-view-approved-dark-1280.png; light
ab open "$BASE/suppliers/1" >/dev/null; ab wait --load networkidle >/dev/null; shot admin-supplier-view-1280.png
dark; shot admin-supplier-view-dark-1280.png; light
ab open "$BASE/suppliers/1/payments/new" >/dev/null; ab wait --load networkidle >/dev/null; shot admin-payment-create-1280.png
ab open "$BASE/suppliers/1/payments/new?credit=1" >/dev/null; ab wait --load networkidle >/dev/null; shot admin-credit-note-create-1280.png
ab open "$BASE/supplier-payments/2" >/dev/null; ab wait --load networkidle >/dev/null; shot admin-payment-flagged-draft-1280.png
dark; shot admin-payment-flagged-draft-dark-1280.png; light
ab open "$BASE/supplier-payments/1" >/dev/null; ab wait --load networkidle >/dev/null; shot admin-payment-confirmed-1280.png
ab open "$BASE/settings/payment-methods" >/dev/null; ab wait --load networkidle >/dev/null; shot admin-payment-methods-1280.png
ab find role button click --name "Edit" >/dev/null; ab wait 300 >/dev/null; shot admin-payment-methods-edit-1280.png
dark; shot admin-payment-methods-dark-1280.png; light
ab cookies clear >/dev/null

echo "== SUPERVISOR =="
login cashsup 'Cash#2026'
ab open "$BASE/expenses/new" >/dev/null; ab wait --load networkidle >/dev/null; shot supervisor-expense-create-1280.png
dark; shot supervisor-expense-create-dark-1280.png; light
ab open "$BASE/expenses" >/dev/null; ab wait --load networkidle >/dev/null; shot supervisor-expenses-1280.png
ab set viewport 390 844 >/dev/null
ab open "$BASE/expenses" >/dev/null; ab wait --load networkidle >/dev/null; shot supervisor-expenses-390.png
ab open "$BASE/expenses/new" >/dev/null; ab wait --load networkidle >/dev/null; shot supervisor-expense-create-390.png
echo "== 403 WALL (supervisor on a supplier surface) =="
ab set viewport 1280 800 >/dev/null
ab open "$BASE/suppliers/1" >/dev/null; ab wait --load networkidle >/dev/null
ab get text "h1" 2>/dev/null | head -1
ab cookies clear >/dev/null; ab storage local clear >/dev/null
ab close >/dev/null
echo "== DONE =="
ls -1 "$OUT"
