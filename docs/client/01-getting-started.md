# Nondon ERP Client Guide — Part 1 — Getting Started: what to do before the first sale

> Getting started  ·  How each module works  ·  The complete operating manual
> Edition: December 2026  —  system status: Phases 0 to 7 complete. Written for business readers.

## 1.1 What Nondon is, in one page

Nondon is the management system for your women's dress retail and wholesale business. It follows every single piece of clothing from the moment it arrives from a supplier until the day it is sold, returned, transferred to another branch or written off. Each dress, each size, each colour gets its own barcode and its own serial number, so the system always knows exactly which piece is in which branch and whether it can be sold.

The system runs in a normal web browser on the shop computer or tablet. It works for the Main Branch, the three other branches and the Online Sales Channel at the same time, and it keeps the rules of the business in the middle of everything: no sale below the minimum price, no sale of a piece that is reserved, damaged, missing or frozen for a stock count, no closing of the day without explaining a cash difference.

Five kinds of users work with it: the **Main Branch Admin**, who can do everything; the **Branch Supervisor**, who runs one branch, approves returns and handovers and closes the day; the **Salesperson**, who sells and hands over cash; and the **Online Sales Team** and **Online Sales Supervisor**, who run the online orders, courier deliveries and online refunds. Every role can sell — that is a deliberate company rule.

## 1.2 What is ready today and what is still coming

The project is built in stages, and every stage is proven with automated checks before it is called done. More than 2,200 automated tests now protect the business rules. The table below is the honest status at the date of this guide.

**Table 1 — System status by area**

| Area | Status | What it means for you |
|---|---|---|
| Products, sizes, prices (standard and minimum) | Ready | You set prices and the lowest acceptable price per product or size. |
| Purchasing, suppliers, goods receiving, barcode labels | Ready | Every piece receives its identity when it arrives; labels print in 58 mm, 80 mm and A4 formats. |
| Point of Sale (shop counter) | Ready — new dress-wall layout in December 2026 (the previous screen stays available as a fallback) | Scan a tag or tap a dress and a size, discounts with a floor, quick cash with the change due, receipts. |
| Branch transfers (request, approve, dispatch, receive) | Ready | Pieces move between branches with a full paper trail. |
| Online orders, courier dispatch, courier settlement | Ready | Orders are sourced from the branches that hold the pieces; COD money is reconciled against the courier. |
| Returns (in shop and online) | Ready | Returns follow an approval limit; online refunds are released when the parcel is back. |
| Damaged stock, stock counts, stock adjustments, missing pieces | Ready | Counting freezes pieces so they cannot be sold mid-count; every correction is approved and logged. |
| Cash: handover, daily closing, discrepancies, cash accounts, expenses, supplier payments | Ready | Counted cash is compared with expected cash every day; differences must be explained. |
| Customers, users, roles and permissions, audit log, printers, payment methods | Ready | You control who can do what; every important action is written to the audit log. |
| Selling while the internet is down (offline mode) | Planned — Phase 8 | Not available yet. Sales will be stored on the device and synchronised when the connection returns. |
| Reports and automatic emails (for example the daily cash report) | Planned — Phase 9 | Not available yet. The daily closing screen exists; the email summary does not. |
| Final hardening and production deployment | Planned — Phase 10 | Go-live hardening, backups and server setup. |

## 1.3 Decisions to make before setup

A short meeting before installation saves days later. Write down the answers and hand them to the person who sets up the system.

1. **Branches**: confirm the names of the branches and which one is the Main Branch. The Online Sales Channel counts as its own branch.
2. **People and roles**: list every employee and the role they should have. One person can hold one role per account; keep admin accounts to the minimum.
3. **Price floors**: for each product and size, the standard selling price and the lowest price a salesperson may accept. The system refuses anything lower.
4. **Payment methods**: which methods you accept at the counter and online (cash, bKash, Nagad, bank transfer, card). Methods such as bKash and Nagad require a transaction reference by default.
5. **Return policy**: within how many days a customer may return, and the refund amount limit a branch supervisor may approve alone. Returns above the limit go to the admin.
6. **Approvals**: who approves transfers, returns, expenses, stock adjustments and supplier payments.
7. **Cash routine**: at what time the salesperson hands over cash to the supervisor and when the supervisor closes the day.

## 1.4 What you need in the shop

- One computer or tablet per counter with a modern browser (Chrome, Edge, Firefox or Safari) and a stable connection to the server.
- A USB barcode scanner for each counter. Any scanner that types the code and presses Enter works — no special model needed.
- A receipt printer (58 mm or 80 mm thermal) and a label printer for the garment tags. Printer settings are managed inside the system.
- One server computer or cloud server that runs the system for all branches. It must be able to run Docker, the packaging the system ships in, and should have at least 8 GB of memory.
- An internet connection between the branches and the server. (Until offline mode arrives in Phase 8, the counter needs that connection to sell.)
- Your product catalogue with sizes, standard prices and minimum prices, and your supplier list — in a spreadsheet is fine.

## 1.5 Getting the system running

The system is delivered as a package that runs on the server in four pieces: the application itself, the web server that shows the pages, the database that keeps all records, and a one-time step that prepares the page design. The technical steps below are for the person who looks after your computers. They take about fifteen minutes on a fresh server.

**Table 2 — Start-up steps (for your IT helper)**

| Step | What happens | Command or place |
|---|---|---|
| 1. Start the server pieces | The application, web server and database start on the server. | docker compose up -d --build app web db |
| 2. First-time preparation | Installs dependencies, creates the database tables, loads the first branches, roles, payment methods and the admin account. | docker compose exec -T app bash /var/www/html/docker/init.sh |
| 3. Build the page design | Prepares the screens and styles so pages open quickly. | docker compose run --rm --no-deps node |
| 4. Open the system | From any computer in the shop network. | http://localhost:8080 on the server, or http://<server-address>:8080 from the counters |
| 5. First login | Use the starter admin account, then change the password immediately (see 1.6). | Username: admin   Password: Nondon@2025 |

> **Note:** Important: the starter password is public knowledge because it is printed in the project manual. Change it in the Users screen before anyone else logs in.

One performance note for Windows servers: the system reads many files on every page. On a Windows computer, run the server inside the Windows Subsystem for Linux (WSL2) rather than directly on the Windows disk — pages open noticeably faster. Your IT helper will know how; the project notes describe it.

## 1.6 Setting up inside the system — the first-day checklist

Log in as the admin and work through the list below in order. Each item is a screen in the left menu.

1. **Change the admin password** and create a personal admin account for yourself (Users). Keep the starter account disabled or with a new strong password.
2. **Branches**: check the branch names. Add a branch if a name is missing. Each branch has its own stock and its own cash.
3. **Users**: create one account per employee, assign the branch they work in and the role. A salesperson without a branch cannot sell.
4. **Payment Methods** (System menu): add or rename the methods you accept and tick which ones need a transaction reference. You can add a new method at any time.
5. **Printer Settings**: choose the receipt printer and label printer connected to each counter.
6. **Fiscal Year**: check the current fiscal year (the system starts the year on 1 July). Serial numbers and invoice numbers follow this year.
7. **Suppliers**: enter the supplier names and contacts.
8. **Products**: enter each product with its sizes, the standard price and the minimum price. Prices can be changed later; the system keeps the history.
9. **Customers** can be added at the counter on the fly — the salesperson types the phone number and the system finds or creates the customer. No preparation needed.

## 1.7 Loading your first stock

Stock enters the system through a purchase. Create the purchase for the supplier, record the goods receipt when the pieces physically arrive, and the system assigns every piece its barcode and serial number. Print the labels and attach them to the garments. From that moment the pieces are available at the branch where they were received and appear at the counter.

Do a short trial before the official opening: sell one piece to a test customer, print the receipt, return it, and run a handover and a daily closing. Then you know the whole cycle works before a real customer is waiting.

## 1.8 Getting help

**Start with the Shop Guide inside the system.** Sign in as the Main Branch Admin and open **Shop Guide** in the sidebar (or the banner on the dashboard): nine short chapters that explain the whole workflow with pictures and timelines — products, the counter, buying and moving stock, online orders, the two return paths, the fiscal year, the cash day, and the team. Every chapter says who does each step and links the screens it names. The guide is the quickest way to teach a new manager the system in about twenty minutes. It opens in **easy Bangla** (written for the shop floor, not translated word for word); a বাংলা / English pill on every page switches the voice.

For questions about how a rule works, use Part 2 of this guide. For the day-to-day routine, use Part 3. For technical problems (pages not opening, error messages, printers), note what you clicked, what you expected and what happened, take a screenshot, and contact the person who installed the system.
