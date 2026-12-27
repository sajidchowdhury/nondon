# Nondon ERP Client Guide — Part 3 — The complete operating manual: from setup to full operation

> Getting started  ·  How each module works  ·  The complete operating manual
> Edition: December 2026  —  system status: Phases 0 to 7 complete. Written for business readers.

## 3.1 The journey in eight stages

This part turns the business logic of Part 2 into a sequence your team can follow. Each stage has an owner and a "done when" line, so you always know where you are.

**Table 3 — From an empty system to everyday operation**

| Stage | What happens | Owner | Done when |
|---|---|---|---|
| 1. Decisions | Branches, people and roles, price floors, payment methods, return limits, approvals. | Owner with admin | The list in Part 1, section 1.3 is filled in. |
| 2. Installation | The system runs on the server; the admin can log in. | IT helper | The login page opens on every counter. |
| 3. Master data | Branches, users, payment methods, printers, suppliers, products and prices. | Admin | Every employee has an account; every product has a price and a floor. |
| 4. Stock loading | Purchases, goods receipts, labels, pieces placed on the floor. | Admin with store manager | Every physical piece has a label and appears as available at its branch. |
| 5. Trial run | A test sale, receipt, return, handover and closing. | Supervisor and salesperson | The whole cycle completed once with no errors. |
| 6. Go-live | Real sales begin; the daily routine starts. | All staff | First real day closed with a cash closing. |
| 7. Daily and weekly rhythm | Sales, handovers, closings, transfers, online orders, counts. | Each role | Checklists in 3.4 and 3.5 followed every day. |
| 8. Review and growth | Monthly checks, backups, new products, new staff, Phase 8 to 10 features. | Owner with admin | Monthly review meeting held (3.7). |

## 3.2 Stage 1 — Decisions to write down

Use Part 1, section 1.3 as the agenda. Keep the answers in one page signed by the owner; it becomes the reference whenever a rule is questioned ("Can we go lower on this one?" — the answer is the minimum price on file).

## 3.3 Stage 2 to 4 — Installation, master data and stock

Follow Part 1, sections 1.5 to 1.7. Two habits make everything easier later: enter products before receiving stock (receiving needs the product and price), and receive stock on the day it physically arrives so that the counter never sells a piece the system does not know about. Print labels at receiving time, not later.

## 3.4 Stage 6 and 7 — The daily rhythm by role

**Salesperson (every day).** Log in with your own account. Open the Point of Sale and keep the scan field ready. Greet the customer, scan or search the pieces, apply a discount only within the floor, press Proceed to Checkout, take the phone number or mark a walk-in, enter the amount received, read the change due in the summary, press Complete Sale, hand over the receipt and the change. At handover time, count the till and start the handover to the supervisor; confirm the amount the supervisor counts. Never sell a piece the system refuses — read the reason (reserved, damaged, frozen, at another branch) and call the supervisor.

**Branch supervisor (every day).** Check that every salesperson has a branch and can log in. Receive and confirm the handovers; a mismatch is recorded, not corrected quietly. Approve returns within your limit and send larger ones to the admin. Approve transfer requests for your branch and make sure dispatches and receipts are recorded the same day. At closing time, count the drawer, open Daily Cash Closing, enter the counted amount and submit. If the system reports a difference, do not adjust the numbers — write down the reason and send it to the admin.

**Online sales team and supervisor (every day).** Confirm new online orders after checking stock; follow the transfer requests from the branches and receive the pieces at the Online Sales Channel. Dispatch to the courier and keep the courier settlement up to date: when the courier pays, reconcile delivered, returned and cancelled parcels against the money received. Receive online returns when the parcels come back and release the refund only after the piece is checked.

**Main branch admin (every day and week).** Approve stock adjustments, resolve cash discrepancies with a written reason, approve expenses and record supplier payments. Review the audit log for anything unusual. Once a week, run or schedule a selective stock count on fast-moving products and check that no piece has stayed "in transit" or "reserved" for too long.

## 3.5 Stage 7 — Weekly and monthly checklist

- Weekly: a selective stock count on the best-selling products; review of open transfer discrepancies; review of damaged pieces on the inspection board.
- Weekly: courier settlement for the week — every parcel delivered, returned or cancelled has a status and the money matches.
- Monthly: a full stock count per branch (freeze, count, review, approve); supplier statement against recorded purchases and payments; expense approvals complete.
- Monthly: user review — disable accounts of people who left; confirm roles still match duties; change the admin password.
- Monthly: a backup of the server, kept in a second place. The system keeps all records in one database; a backup is the only protection against a disk failure.
- Yearly, before 1 July: close the fiscal year as admin so that serial and invoice numbers continue in the new year.

## 3.6 Stage 8 — Controls that keep the numbers true

**Table 4 — The controls and what they protect**

| Control | Rule in the system | Protects against |
|---|---|---|
| Minimum price | No discount below the floor set per product or size. | Under-price selling and unauthorised "friendship" discounts. |
| Status lock | Reserved, in-transit, damaged, missing and frozen pieces cannot be sold; the counter names the reason. | Selling a piece promised to another branch or a stock count. |
| One piece, one sale | Two cashiers selling the same piece at the same moment: one succeeds, the other is refused with no charge. | Double-selling the same garment. |
| Atomic sale | Invoice, stock, payments, customer and cash are written together or not at all. | Half-recorded sales and stock that does not match money. |
| Dual handover | Salesperson and supervisor count separately; a difference is recorded. | Till shortages discovered too late. |
| Daily closing | Counted cash compared with expected cash; differences resolved by the admin with a reason. | Unexplained cash gaps. |
| Approval limits | Returns above the supervisor limit, stock adjustments and discrepancies need the admin. | Unauthorised refunds and stock corrections. |
| Audit log | Every important action stores who, when and what. | Disputes about who changed a price or approved a refund. |
| Sensitive data | Purchase cost and supplier terms are admin-only; the counter never shows them. | Leak of cost information. |

## 3.7 The monthly review meeting

Once a month the owner and the admin sit down for an hour with the system open: sales per branch, cash discrepancies and their reasons, returns and refunds, pieces written off, stock count differences, open transfers, courier settlements, expenses and supplier payments. The point is not the numbers themselves but the explanations — every difference in the system carries a reason, and reading them together shows where training or a rule change is needed.

## 3.8 What comes next and how to prepare

Three stages remain. **Phase 8 — offline selling**: the counter will keep selling when the internet drops and synchronise when it returns; conflicts (for example the same piece sold offline and online) will be queued for a supervisor to resolve. Prepare by keeping stock counts accurate — offline mode trusts the stock picture it takes with it. **Phase 9 — reports and notifications**: automatic daily cash reports by email and management reports; prepare by deciding who should receive which report. **Phase 10 — hardening and deployment**: the final production setup with backups and monitoring; prepare by naming the person responsible for the server.

## 3.9 Quick reference — who does what

**Table 5 — Role and task matrix**

| Task | Salesperson | Branch supervisor | Admin | Online team / supervisor |
|---|---|---|---|---|
| Sell at the counter | Yes | Yes | Yes | Online channel only |
| Apply a discount | Within the floor | Within the floor | Within the floor | Within the floor |
| Return | Initiate | Initiate; approve up to the limit | Initiate; approve any amount | Online returns |
| Hand over cash | Hands over | Receives and confirms | Receives and confirms | Hands over and receives at the online channel |
| Daily cash closing | No | Yes | Yes | Online supervisor |
| Resolve a cash discrepancy | No | No | Yes | No |
| Raise a transfer request | No | Yes (own branch) and approve | Yes | Created by the system for online orders |
| Stock count | Counts | Counts, reviews, submits | Approves adjustments | Counts; the online supervisor initiates |
| Expenses | No | Submit | Approve | Submit (online supervisor) |
| Record supplier payments | No | No | Yes | No |
| Manage users and permissions | No | No | Yes | No |

> **Note:** This guide describes the system as delivered in December 2026 (Phases 0 to 7). Screens and rules for Phases 8 to 10 will be added to this guide as they are delivered.
