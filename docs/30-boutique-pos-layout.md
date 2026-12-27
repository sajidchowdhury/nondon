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

## 7. The premium skin pass (2026-12-28, later the same day)

The owner viewed the boutique layout, found it plain (screenshot: correct arrangement, gray/emerald
rendering), and asked for the mockup's premium rose boutique LOOK — "check if it's possible with the
existing CSS kit; if not, integrate the style for the POS page only."

**The kit answer: no.** `--color-brand-600` is pinned emerald `#16a34a` system-wide (docs/22 §3.1) and
every primary button, link, focus ring and active nav state in the ERP reads it — retinting the tokens
would repaint all ~76 views and break the F-03 anti-drift rule from the wrong side. The owner's own
suggested escape was taken: a second palette, SCOPED to this page only.

**What landed (commit `feat(pos): the premium boutique skin`):**

- `resources/css/pos.css` — NEW file, plain CSS on purpose (no `@import "tailwindcss"`: it cannot leak
  utilities into the app build and survives a stale Tailwind scan with the skin intact). The mockup's
  tokens — rose `#D81E7B`, dark rose `#A9145E`, deep plum `#4A0E2E`, ink `#2E1220`, muted `#8A6B7B`,
  hairline `#F2D8E4`, blush `#FDF0F6`, page `#FFFAFC`, gold `#D4A24E` — every rule namespaced under
  `.npos` (the boutique wrapper) or `.npos .ncheckout` (the embedded Checkout pane). Includes the six
  pastel tile identity gradients (`.npos-grad-0..5`, 165deg, radius 16), the full `.dark .npos` set
  (deep-plum surfaces, same rose accents), rose focus rings, and the `prefers-reduced-motion` cut.
- Loaded ONLY on the POS screen: `vite.config.js` gained the input; `layouts/app.blade.php` gained an
  (otherwise empty) `@stack('styles')` after `@vite`; the boutique view pushes `@vite(['resources/css/pos.css'])`.
  Every other page builds and loads byte-for-byte as before.
- `point-of-sale-boutique.blade.php` + `checkout-boutique.blade.php` — RE-CLASSED, not rewritten. Every
  `wire:` / `x-` directive, translated string the suite asserts on, `wire:key` and `aria-label` is
  byte-identical to §2's markup (the docs/29 lesson applied before anything shipped). Tailwind keeps only
  structural utilities (flex/grid/truncate); all color, shape, shadow, border and type treatment moved to
  the skin classes.
- `PointOfSale::boutiqueData()` — `$palettes` now emits the skin gradient class names (`npos-grad-*`)
  instead of Tailwind gradient utilities; nothing else in the component changed.
- Confetti recolored to the mockup palette (rose `#D81E7B`, blush, gold, mint, sky, butter).

**Verification in the authoring sandbox (no PHP, no Livewire — iron rule 8 applies):** a real
`npm install && npm run build` (pos.css bundles at 23.67 kB / 4.76 kB gzip, app.css untouched in
behavior); a static checker covering Blade directive + chain balance, HTML tag balance, Alpine brace
balance, ALL `PosBoutiqueLayoutTest`-asserted strings present, all 129 `npos-*` classes used by the
markup defined in pos.css, 31 wiring anchors intact, zero emerald references in the skin; and a static
preview page built from the real bundle CSS screenshot at 1440 px (wall + open dropdown + checkout),
in class-mode dark, and at 390 px — the mockup look confirmed in all three. The owner-side protocol in
§5 is unchanged and now has ONE extra mandatory first step: `vite.config.js` gained an input, so the
asset build MUST be rerun (`docker compose run --rm node`) or the POS renders without the skin. If the
rose look is ever not wanted: `NONDON_POS_LAYOUT=classic` (untouched) — and the skin file can be
deleted with the `@push` block without any other change.
