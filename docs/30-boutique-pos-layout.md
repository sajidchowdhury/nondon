# docs/30 — Boutique POS layout: the owner's mockup applied with the Nondon kit (2026-12-28)

> Status: **AUTHORED in the sandbox (no PHP runtime, no browser) — 17 tests written, NOT run.**
> The fallback is one environment variable: `NONDON_POS_LAYOUT=classic` renders the previous screen
> byte-for-byte (no code change, no revert). This is the second attempt at the POS; the first
> (docs/29) broke on the owner's machine and was reverted — read §6 before touching anything.

## 1. What the owner asked
Follow the arrangement of the uploaded mockup (`nondon-boutique-pos-mockup.html`), not its code:
"see how they arrange the page and apply it with our kit. Fast, functional, fun, creative, easy to handle."

## 2. The mockup → Nondon mapping

| Mockup element | What Nondon now does | Why it differs |
|---|---|---|
| Top bar (brand, shop pill, season chip, sync, avatar) | Kept OUT — the app shell already has the sidebar + topbar (branch chip, role chip, user menu). The page header shows the branch + **the day so far** (sales · collected — own sales for a salesperson, branch for supervisor/admin) + the retail/wholesale switch. | One shell for every screen (docs/22). |
| Code search row (one box, dropdown, ↑↓/Enter/Esc, F2) | One box: **Enter with a barcode/serial adds that piece**; anything else searches (branch-scoped in SQL, prices in one batch) and adds **the first hit not already in the cart**; nothing → a named message. Dropdown with keyboard highlight. `F2` focuses. | Nondon's pieces have real barcodes + serials — "tag code in, dress out" is literally true here. |
| Dress wall (pastel tiles, emoji, size chips, stock badges, category chips, fast movers) | **Tiles per product** with the sellable count per size at THIS branch (one aggregate query), pastel gradient by product id, 👗/👰/✨ by category, **size chips — one tap = one piece of that size** (struck-through at 0), pcs / Low / Out badges, client-side category filter, **⚡ fast movers today** from the day's completed invoices. | Products are the dress; each piece is unique — the wall carries counts, the chip resolves the piece on tap (one indexed query per tap). |
| Right panel — tabs Sale / Customer | One sticky panel with the same two tabs (Alpine, no round-trip). | |
| Sale pane: cart rows with qty stepper | Rows **grouped by product + size**; "+" adds another piece of that size (refused when none is left), "−"/✕ removes one; a row discount applies to every piece in the row (floor per piece). | No quantities in Nondon — a "qty 2" is two real pieces. |
| Attached-customer chip, detach | Same, from the Customer tab; carried into the checkout payload. | |
| Hold ⏸ (F4) | **In-memory hold** (max 3), resume/discard from the panel. F4 anywhere on the page. | The repo's rule "no DB draft invoices" holds — nothing is written. |
| Collection method chips + quick amounts + change row | In the collect pane (same Checkout component): chips from the configured payment methods, **Exact + the next 500/1,000/2,000/5,000** for cash, instant change in Alpine, reference field for bKash/Nagad/bank/card, **Enter completes**. | |
| Customer pane: lookup, card (visits, lifetime, fav. size, last visit), attach | Lookup by phone → card; **stats only when the viewer may view the customer** (CustomerPolicy); attach / detach. | PII scoping stays with CustomerService. |
| **Running** payment / khata / "Collect due" | **Not implemented.** Nondon enforces `total_paid ≥ total_amount`; there is no customer credit ledger. | Business rule + WF-3 — adding khata would be a new feature with its own ledger, receipts and reports. |
| "In the shop now", "+ New dress" | Not implemented (device presence / product creation are other screens). | |
| Confetti + toast | Confetti on completion (DOM spans, one keyframe, `prefers-reduced-motion` respected); success toasts through the existing `x-ui.toast-host` (`dispatch('toast')`). | |
| Mobile sticky bar | Bottom bar with count + total → jumps to the panel. | |
| Boutique rose palette | The Nondon brand tokens (emerald `brand-*`, surface, border) — "apply it with our kit". | docs/22 forbids a second palette. |

## 3. How it is built (for the next session)
- `config/nondon.php` → `pos.layout` (env `NONDON_POS_LAYOUT`, default `boutique`). `PointOfSale::render()` and
  `Checkout::render()` pick `*-boutique` views; the classic views are untouched.
- `PointOfSale` additions: `lookupSubmit(?string $code, …)`, `addByProductAndSize(productId, sizeId|null)`,
  `addAnother(garmentId)`, `applyDiscountToGroup(garmentId)`, `holdSale/resumeHeld/discardHeld`,
  `customerPhone` + `lookupPosCustomer/attachCustomer/detachCustomer`, the `openCheckout` payload carries
  `customerId/customerName/customerPhone`, `boutiqueData()` builds the wall (counts aggregate → product/size
  rows → ONE `currentPriceMap` → tiles; fast movers; today's numbers; cart groups).
- `Checkout` additions: `$isOpen` (set by `mountFromCart`, cleared by `closeCheckout/backToPos`), `dismiss()`,
  `detachCustomer()`, the customer fields from the payload, `completedSaleTotal/changeToReturn` frozen at
  completion, `quickTenderOptions()`. The classic view ignores `$isOpen` and renders as before.
- `StockQueryService::searchSellableAtBranch()` (branch-scoped search — fixes the "hidden behind 30
  other-branch matches" bug), `::sellableCountsByProductAndSize()`, `PriceService::currentPriceMap()`.
- Per-request query budget of the boutique render: counts 1 + products 1 + sizes 1 + prices 1 + fast movers 1 +
  today 2 = **7 small queries** (was: search 1 + 2×rows on every keystroke). Nothing is cached across requests
  — measure first (docs/06 process) before adding any.

## 4. Tests written (17 — NOT run here): `tests/Feature/Sales/PosBoutiqueLayoutTest.php`
layout switch (boutique default / classic on request) 2 · wall data (tile counts per size, the aggregate,
`currentPriceMap` == `getCurrentPrice`, the 30-other-branch search, fast movers + today) 5 · search row
(exact → first-not-in-cart → named miss) 1 · tiles/chips (one per tap + refusal, sizeless, stepper, group
discount + floor) 4 · hold 1 · customer tab (lookup/attach/hand-off, unknown number) 2 · collect pane
(close keeps cart + reopens clean, change frozen + shown) 2. Expected full suite: **2,244 / 0** (2,227 + 17).

## 5. Owner-side evidence protocol (in order — do not skip step 1)
1. `git pull`, then **`docker compose run --rm node`** (new utilities: `bg-gradient-to-br from-* to-*`,
   `line-clamp-2`, `grid-cols-[minmax(0,1fr)_360px]`, `scroll-into-view`…). A stale build shows the
   boutique layout unstyled — that is the one known way this page can look "broken".
2. Open `/pos`. If anything is off: `.env` → `NONDON_POS_LAYOUT=classic` → `php artisan config:clear` →
   refresh. The previous screen is back without a revert.
3. `php artisan test --filter=PosBoutique` then ONE full suite process — record the `Tests:` line.
4. Browser checklist: scan a tag → piece in the cart + toast; type "rose" + Enter → first piece; type it
   again → the second piece; tap a size chip; "+" on a row; a row discount; F4 hold → chip → resume; F6 →
   phone lookup → card → attach; Collect → chips → 3,000 against 2,500 → "Change due ৳500.00" while typing
   → Complete Sale → confetti + change to return → New sale; Escape / Back to cart keeps the cart; a
   phone-sized viewport shows the bottom bar.

## 6. Why the first attempt broke and what is different now
docs/29 shipped a markup rewrite with no browser and no suite run; the owner saw a broken page and it was
reverted. This attempt (a) keeps the classic markup as a runtime fallback, (b) changes the components only
additively (every pre-existing action and string the suite asserts on is unchanged), (c) avoids new CSS
files (one inline `<style>` for the confetti keyframe), and (d) was statically checked here: PHP
bracket/paren balance on every touched file (which caught a real stray `)` before commit), Alpine expression
syntax via `scripts/check_alpine_syntax.js`, Blade directive balance, HTML tag balance. None of that replaces
step 1–4 above.
