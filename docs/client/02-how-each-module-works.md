# Nondon ERP Client Guide — Part 2 — How each part of the business works in the system

> Getting started  ·  How each module works  ·  The complete operating manual
> Edition: December 2026  —  system status: Phases 0 to 7 complete. Written for business readers.

## 2.1 The four ideas behind everything

1. **Every piece is an individual.** A dress is not a quantity; it is one garment with its own barcode and a serial number in the form 25-00001 (year 25, piece 00001). The system therefore knows the exact piece a customer is buying or returning.
2. **Every branch is a boundary.** A piece belongs to one branch at a time. Moving it to another branch is a transfer with a request, an approval, a dispatch and a receiving step. The online shop is treated as its own branch.
3. **Rules are enforced, not remembered.** The system refuses a sale below the minimum price, a sale of a piece that is reserved, damaged, missing, in transit or frozen for a stock count, and a sale for a branch the user does not belong to.
4. **Everything important is written down.** Sales, returns, cash closings, approvals, price changes and permission changes go to the audit log with who, when and what.

## 2.2 Products, sizes and prices

A product is the design — for example a kurti in a certain colour. Each product has sizes. For each product, or for each size if sizes are priced differently, you record a standard price and a minimum price. The minimum price is the floor: a discount is welcome, but the counter cannot accept less than the floor. Price changes do not erase history — the old price stays with the invoices that used it.

## 2.3 Purchasing, receiving and labels

A purchase records what you bought from a supplier and at what cost. Buying is one step: pick the product, enter the sales price, the purchase price, the size and the quantity, add it to the list, and press **Save & Receive** — the purchase is final and the goods are received at that same moment. The system creates every garment record, generates its barcode and fiscal-year serial, books the goods receipt, and puts the pieces into stock automatically; there is no separate receiving step to visit afterwards. The purchase cost is confidential: only the admin sees it; the other screens show the selling price only. Supplier payments are recorded against the supplier so that you always know what is owed.

## 2.4 Stock: what is where, and whether it can be sold

Each piece has a status. **Available** means it can be sold. **Reserved** means it is promised to a transfer or an online order. **In transit** means it is travelling between branches. **Sold** means a customer owns it. **Damaged**, **missing** and **frozen** mean it cannot be sold until the situation is resolved. **Clearance** pieces can still be sold at the counter. The **Stock** screen and the **All-Branch Stock** screen show the same grid: one row per dress, size and branch with the pieces by status — available, reserved, in transit, frozen, missing — so staff can tell a customer where to find a size. Filter by branch, size or status, or type a product name or code; typing or scanning a full tag code jumps straight to that piece's row. Per-piece detail (every barcode and serial, with its history) stays on the **Garments** screen. The Garments screen lists stock grouped by product, branch and status — one line such as *DD · 34, 36, 38 · B1 · Available · 6 pcs*; click the line to see each piece with its barcode and serial, or switch the View to **Pieces** for the full per-piece list.

## 2.5 The Point of Sale — the counter

The salesperson opens the POS screen. The search box at the top takes the tag: scan the barcode (or type the serial such as 25-00001) and press Enter — that exact piece goes into the sale. Typing a dress name, a product code or part of a tag opens a short list of the matches at this branch with **one line per dress and size, and how many pieces are left** — “Rose Bloom · 34 · 10 pcs” — never the same dress repeated once per piece; ↑ ↓ moves through the list, Enter adds the highlighted line (one piece), and the box is emptied ready for the next scan. The list is fetched on its own, so a search never redraws the dress wall below it. Below it, the **dress wall** shows every product with the pieces available at this branch per size: tap a size chip to add one piece of that size (sold-out sizes are crossed out), filter with the category chips, or use the **fast movers today** chips for the bestsellers. Adding the same piece twice is refused with a reason.

In the **Sale** panel on the right the pieces are grouped by dress and size: “+” adds another piece of that size when one is left, “−” removes one. A discount typed on a row applies to every piece in that row and is blocked below the minimum price. **Hold** parks the whole sale (up to three) while another customer is served; resume it from the panel. The **Customer** tab looks up an existing customer by phone — her visits, favourite size and last visit appear when the staff member is allowed to see them — and attaches her to the sale with one tap. Keyboard shortcuts: F2 search, F4 hold, F6 customer, F9 collect, Esc close.

**Collect** opens the payment step in the same panel: the attached customer (or a phone number, or Walk-in), the payment method chips (cash, bKash, Nagad, bank transfer, card), the amount received with quick buttons (exact, the next round notes) and the **change due** shown while you type — a bill of Tk 2,500 paid with Tk 3,000 shows Tk 500 to hand back. bKash, Nagad, bank transfer and card ask for the transaction reference. **Complete Sale** then, in one atomic step: writes the invoice with its INV-YY-NNNNN number, marks each piece as sold, records the payments, updates the customer record and the cash account, and writes the audit entry; a small confetti marks the moment and the screen shows the change to return. The receipt prints in 58 mm, 80 mm or A4. If another cashier sold one of the pieces a second earlier, the sale is refused and names the piece — nothing is charged, nothing is half-done.

## 2.6 Branch transfers

When Branch 2 needs a size that Branch 1 holds, Branch 2 raises a transfer request naming the pieces. The source branch's supervisor approves it; the pieces become reserved. At dispatch the pieces are marked in transit; at receiving the destination branch confirms what arrived. With the size-board transfer screen the goods are dispatched the moment the transfer is created and the printable **challan** opens in a new tab — print it and hand it to the delivery man; the transfer screen stays open, reset for the next one. If something is missing or damaged on the way, the shortage is recorded as a transfer discrepancy, investigated and resolved with a reason — the piece is never simply "lost".

## 2.7 Online orders and the courier

An online order is checked against stock first. The system finds which branch holds each piece and raises the transfer requests from those branches; the pieces travel to the Online Sales Channel, are received there and the order becomes ready for the courier. When the courier collects the parcel, the order is dispatched and the cash-on-delivery amount is recorded against the courier. The courier settlement screen reconciles the money the courier actually hands over with the deliveries: parcels delivered, returned or cancelled each have their own status, and the difference is visible immediately.

## 2.8 Returns — in the shop and online

A return starts from the original invoice. The salesperson picks the pieces the customer brings back, the system calculates the refund and asks for an approval. A branch supervisor can approve refunds up to the company limit; larger refunds go to the admin. After approval the money is refunded, the pieces become available again (unless they are damaged) and a return receipt is printed. Online returns arrive back through the courier: the online team receives the parcel, checks it, and the refund is released once the piece is physically back. Some online returns are processed through the original branch — the system keeps the two paths separate so that no refund is paid twice.

## 2.9 Damaged pieces

Anyone who finds a damaged piece reports it. The piece is blocked immediately — it cannot be sold while the report is open. A supervisor verifies the damage and the admin decides the outcome — repair, return to the supplier, sell at clearance, keep as damaged, or dispose. Until then the piece sits on the inspection board as a reminder.

## 2.10 Cash: handover, daily closing, discrepancies

Cash is checked three times a day. At the **handover** the salesperson counts the till and hands it to any colleague at the branch — no designation is needed; the colleague named on the handover counts it in front of them and confirms the count. If the two amounts match, the handover is complete. If they differ, the difference is recorded and must be explained. At the **daily closing** the supervisor enters the cash counted in the drawer; the system compares it with the cash it expected from the day's sales, refunds and expenses. A perfect match closes the day. Any difference opens a discrepancy that only the admin can resolve with a written reason — small or large, nothing is ignored. The **cash accounts and ledger** screens show, for each account, every rupee in and out. **Expenses** are submitted by supervisors and approved by the admin; the approval is the moment the money leaves the account. Every expense is booked under a **head** (a category such as Shop rent or Electricity) picked from a searchable list; a head that does not exist yet is added with the **+ New head** button on the same form and is selectable at once.

## 2.11 Stock counts and corrections

A stock count can cover the whole branch or only chosen products. Starting a count **freezes** the pieces being counted: while the count is open, the counter refuses to sell a frozen piece and says so by name. The staff count the pieces piece by piece; every difference between expected and counted needs a reason. The supervisor reviews, the admin approves, and only then does the stock change — as an adjustment with a type, a reason and a reference to the count. A piece that cannot be found is reported missing; if it turns up later, the recovery is recorded. A piece found in the wrong branch or without a readable identity is handled through the misplaced-garment procedure so that the inventory stays truthful.

## 2.12 Customers, users and permissions

Customers are recognised by phone number. A salesperson can look up a customer at the counter, and a new customer is created with one tap while the sale is completed. Users are your employees. Each user has a branch and a role; the role decides which screens open and which actions are allowed. The **Permissions** screen shows the whole matrix of roles and abilities so that the admin can give a supervisor one more right — or take one away — without calling anyone. The **audit log** records who did what, when, to which record.

## 2.13 Fiscal year and numbering

The fiscal year runs from 1 July to 30 June. Garment serial numbers, invoice numbers, return numbers and transfer numbers all follow the year, so a number such as INV-25-00142 tells you the fiscal year at a glance. Closing a fiscal year is an admin action; the year must be closed before the next one's numbers continue cleanly.
