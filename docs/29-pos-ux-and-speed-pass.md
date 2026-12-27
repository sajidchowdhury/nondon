# docs/29 — POS UX & Speed Pass (2026-12-28)

> **REVERTED 2026-12-28 at the owner's request ("the sales page is completely broken — go back to
> the previous stage").** The two POS components, their two views, the two service additions and
> the 13 tests of commit `8a983e5` are restored to their pre-pass state (`75ea0ea`) by the revert
> commit that follows this note; `resources/css/app.css` is restored too. What deliberately STAYS
> because it cannot affect any screen: the `docker/php/php.ini` opcache/realpath settings (invisible
> infrastructure, the only speed change that survived), the `currency_symbol` config entry, and the
> extra Lucide icons in `x-ui.icon` (unused until a view asks for them). The pass had been authored
> without a PHP runtime or a browser in the sandbox — exactly the risk §6 warned about. Any future
> attempt must be made in SMALL steps, each one verified in the owner's browser and suite before the
> next: (1) the opcache ini alone, (2) the SQL-scoped search + batched prices behind the EXISTING
> markup, (3) only then any markup change. The text below is kept as the record of what was tried
> and why; it is NOT the current state of the POS.

> Status (at authoring time): **AUTHORED in the sandbox (no PHP runtime here) — tests written, NOT run.** The owner's
> Docker run + a browser check are the evidence (see §6). Nothing in this document claims a
> suite result. Numbering note: docs/28 stays reserved for the Phase 8 pre-implementation safety
> review (docs/27's gate); this pass is an out-of-phase owner request on the most-used page.

## 1. The owner's observations (verbatim intent)

1. The POS page load is slow.
2. "Scan barcode or serial" and "Search by product or barcode" sit in two stacked cards —
   not creative, too much space. Wanted: a creative **mode switch** (a button, a slide, arrows…).
3. Receiving money must **auto-calculate the change** (bill 2,500, customer hands 3,000 → return 500).
4. This is the page the staff will use most — fast, accurate, user-friendly, responsive; "maximum creativity".

## 2. What the page did before (the facts behind the complaints)

| Observation | Cause found in the code |
|---|---|
| Slow page load | (a) `docker/php/php.ini` had `opcache.revalidate_freq = 0` — a `stat()` on EVERY cached PHP file on EVERY request; Laravel boots hundreds of files and each stat crosses the Docker Desktop VM mount. (b) `<livewire:checkout />` rendered on every POS load — a payment-methods query + a full form under an empty cart. (c) Search paid 2 price queries PER result row (≤ 20 rows). |
| Two stacked cards | `point-of-sale.blade.php` rendered two `<div>`s, one per lookup. |
| No change shown | `Checkout::changeDue()` existed but the summary only updated after a Livewire round-trip (deferred `wire:model`), and the success screen never showed the change to hand back (the cart is cleared on success, so the live value would have read "1,500" against a zero total). |
| Extra: walk-in toggle | `wire:model="walkIn" wire:change="toggleWalkIn"` double-flipped (model update THEN the toggle action) — the UI could never turn walk-in on. |
| Extra: bKash reference | The method `<select>` was a deferred model — the "Reference" field only appeared after the next action (i.e. after a failed submit). |
| Extra: branch search | `searchProducts` ran the all-branch admin search, took 20 rows, THEN filtered in PHP — a branch whose matches sat behind 20 other-branch matches showed NOTHING. |

## 3. What changed

### 3.1 Server / runtime
- `docker/php/php.ini`: `opcache.validate_timestamps = 1`, `opcache.revalidate_freq = 2`,
  `opcache.memory_consumption = 256`, `opcache.max_accelerated_files = 20000`,
  `realpath_cache_size = 8192K`, `realpath_cache_ttl = 600`. Dev behaviour is unchanged in
  practice (an edit shows within 2 s); the per-request file-stat tax is gone. **Needs a
  container restart** (`docker compose restart app`) — the ini is copied into the image.
- `config/app.php`: `currency_symbol` (env `CURRENCY_SYMBOL`, default `৳`) + `.env.example`.
  Glyph only — every amount is still a `decimal:2` string; receipts untouched.
- `StockQueryService::searchSellableAtBranch()` — status + branch scoped in SQL, eager
  display relations, LIKE wildcards escaped, ordered by product name so sizes sit together.
- `PriceService::getCurrentPricesFor()` — ONE query for all rows; same rule as
  `getCurrentPrice()` (size-specific active price wins, else product-level).
- `PointOfSale`: `searchProducts` uses the two above; `updatedSearchTerm()` hook (the field
  is `wire:model.live.debounce.300ms`); `$flashSeq` bumped by `flashError()/flashSuccess()` so
  a repeated identical message re-plays the toast; the "not found" copy points at F2.
- `Checkout`: `$isOpen` state machine — `mountFromCart` opens and RESETS customer/payments/
  notes; `closeCheckout()` closes and keeps the POS cart (no `checkoutClosed`);
  `backToPos()` after a sale clears both; `dismiss()` = Escape/backdrop/X (keeps the cart
  before completion, "new sale" after). `render()` skips the payment-methods query while
  closed. `quickTenderOptions()` (exact + the next 500/1,000/2,000/5,000 round-ups, max 4,
  only for a single cash line). `completedSaleTotal` + `changeToReturn` frozen BEFORE the
  cart is cleared. Walk-in is a `wire:click` switch (no double flip); the method select is
  `wire:model.live` (the reference field appears immediately).

### 3.2 The POS page (`point-of-sale.blade.php`)
- **One lookup bar, two modes.** A segmented control with a sliding thumb (`mode` is a pure
  Alpine state — switching costs no round-trip). Switch by click, **F2** / **Ctrl+K** anywhere
  on the page, or a horizontal **swipe** on the card (touch). Scan mode keeps focus in the
  field and selects its content, so piece-after-piece scanning needs no clicks.
- Flash messages are a **toast** (5 s auto-hide, keyed on `$wire.flashSeq`) instead of a
  layout-shifting banner; the text is still server-rendered (tests `assertSee` it).
- Cart as a touch-sized **list** (not a 5-column table), discount inline, totals + the
  checkout button **pinned to the bottom** of the cart column (no scrolling to find it).
  Checkout button carries count + total.
- Search results: product name, size chip, barcode · serial, price, clearance badge, and
  pieces already in the cart are marked **In cart** (disabled).
- Sale type (retail/wholesale) toggle in the header — a deferred model riding with the next
  action (was never in the UI before).
- Mobile: single column; cart flows under the lookup; sheet is a bottom sheet.

### 3.3 The checkout sheet (`checkout.blade.php`)
- Hidden until opened; rises as a bottom sheet (mobile) / centred modal (desktop); CSS
  `animate-pos-enter` / `animate-pos-backdrop` (new `@theme` keyframes in `app.css`).
- **Instant change**: Alpine sums the tender inputs in integer cents against the bill and
  shows **"Change to return ৳500.00"** (or "Still due") while typing — no round-trip. The
  server-side `totalPaid()/changeDue()` remain the validation truth and render as the
  pre-Alpine fallback.
- **Quick cash** buttons: `Exact 2,500 · 3,000 · 4,000 · 5,000` for a 2,500 bill.
- Amount field is `type=text inputmode=decimal`, right-aligned, **Enter completes** the sale
  (or Enter in the reference field when the method needs one). Focus lands on the phone
  (or the amount for a walk-in) when the sheet opens.
- Success screen: invoice number, bill total, **"Return this change to the customer ৳500.00"**,
  Print receipt, New sale.

## 4. Decisions (numbered, so later sessions can cite them)
- **D1** opcache revalidate window 2 s in dev (not 0, not `validate_timestamps=0` — edits
  must still show without a container restart).
- **D2** the Scan/Search mode is client-side state only — never a Livewire property (a
  round-trip per flip would defeat the purpose on the Docker Desktop mount).
- **D3** POS search is branch-scoped in SQL. Behaviour change: results are ONLY pieces the
  cashier can sell at their branch (the old PHP-after-the-fact filter was a bug, not a feature).
- **D4** closing the sheet before completion KEEPS the cart; only a completed sale (or
  "new sale" after it) clears it. `backToPos` keeps its old contract for callers.
- **D5** change to return is frozen at completion (`changeToReturn`) — the live value is
  meaningless once the cart is cleared.
- **D6** quick tenders only for a single cash line; never more than ৳5,000 over the bill.
- **D7** no `wire:navigate` on the sidebar in this pass (whole-app JS regression risk that the
  Pest suite cannot see). Candidate for its own scoped pass.
- **D8** currency glyph from config; amounts keep the plain `1000.00` format (tests and
  receipts compare it literally — no thousands separators).
- **D9** the walk-in control is an action-only switch (fixes the double flip).
- **D10** the payment-method select is `.live` (one request when a cashier changes a method;
  rare, and it is what makes the reference field appear).

## 5. Tests added (13 — written, NOT run here)
`tests/Feature/Sales/PosCheckoutTest.php` (+7): sheet closed → opened → form renders; close
keeps the cart + no `checkoutClosed`; fresh checkout inherits nothing; quick tenders
2,500 → 2,500/3,000/4,000/5,000 and none for a split; 2,450 → 2,450/2,500/3,000/4,000 (the
float-key trap); change frozen + shown on success + `Complete Sale` gone after success;
dismiss after a sale = new sale.
`tests/Feature/Sales/PosInterfaceTest.php` (+6): B1's single match found behind 30 B2
matches; frozen/other-branch excluded by the query; `getCurrentPricesFor` == `getCurrentPrice`
for size-specific AND product-level; no price → null, [] → []; the POS page renders no
payment form; `flashSeq` bumps on repeated identical errors.

## 6. Evidence protocol (owner-side, in order)
1. Rebuild assets — new Tailwind utilities/animations are used: `docker compose run --rm node`
   (or `npm run build` on the host).
2. Rebuild the app image so the ini applies (the Dockerfile `COPY`s it — a plain restart keeps
   the old file): `docker compose up -d --build app`.
   Verify: `docker compose exec app php -i | grep -E "opcache.revalidate_freq|realpath_cache_size"`.
3. Page-load timing before/after (the login page needs no session): 
   `curl -s -o /dev/null -w "%{time_starttransfer}\n" http://localhost:8080/login` × 5.
   Record both numbers in the tracker — this is the first measured number for this pass.
4. Suite: `docker compose exec app php artisan test --filter=Pos` then the full suite
   (ONE process). Expected **2,240 / 0** if the payment-method tests (2,227) are included;
   record the real `Tests:` line.
5. Browser check (not automatable here): F2 / Ctrl+K flip; swipe on a phone-sized viewport;
   scan → toast → focus still in the field; checkout → type 3000 against 2,500 → "Change to
   return ৳500.00" appears with no network request; quick cash buttons fill the amount; Enter
   completes; success shows the change; Back to cart keeps the cart; Escape closes; the
   console shows no `$persist` or Alpine errors.
