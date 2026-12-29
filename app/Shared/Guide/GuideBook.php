<?php

namespace App\Shared\Guide;

/**
 * GuideBook — the Shop Guide's content (the owner's request, 2026-12-29:
 * "i need a proper creative fun, modern documentation for the full process
 * … a website type documentation site … user can select each section and
 * see detailed explanation with graph so a normal non-tech person can
 * understand how it works").
 *
 * ONE chapter per workflow the owner listed — products, POS, buying and
 * moving stock, online, the two return paths, the fiscal year, the cash
 * day, and the team — written for a NON-TECHNICAL reader: plain words, a
 * friendly analogy, a step timeline that names WHO does each step, a
 * "good to know" list, and the real screens the reader will click. The
 * pages that render this data are GuideHome / GuideChapter; the diagrams
 * are the x-guide.* components (the timeline, the stock map, the cash map).
 *
 * PLAIN STRINGS, NOT `__()`: this is long-form documentation (the docs/
 * library in prose), not UI chrome — the app is English-only and these
 * paragraphs have no translation surface. Screen labels in the shell stay
 * translated as everywhere else.
 *
 * Links only name routes that exist (the guide must never dead-end); the
 * content names no supplier costs — the sensitive-data rule holds here too.
 */
final class GuideBook
{
    /**
     * The nine chapters, in the owner's order. Each: slug, title, tagline,
     * icon (a x-ui.icon name), tone (brand|emerald|amber|red), minutes,
     * oneLiner, analogy, who (the roles this chapter is for), steps
     * (title + text + who + icon), remember (the good-to-know list),
     * screens (label + route name), and map (an optional bespoke diagram).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function chapters(): array
    {
        return [
            [
                'slug' => 'products',
                'title' => 'Add products',
                'tagline' => 'Teach the shop what it sells',
                'icon' => 'shirt',
                'tone' => 'brand',
                'minutes' => 3,
                'oneLiner' => 'The catalogue is the shop’s memory: before a dress can be sold, moved or counted, the shop has to know it exists — its design, its sizes, its price and its floor.',
                'analogy' => 'Think of this chapter as filling the shop’s photo album. Every design gets a page, every size gets a line, and every line carries the price the counter is allowed to sell it for.',
                'who' => ['Main Branch Admin'],
                'steps' => [
                    [
                        'title' => 'Create a product',
                        'text' => 'Products → New product: a name, a code, a category and the sizes it comes in. Give it a standard price and a minimum price — the floor the counter can never break, however big the discount.',
                        'who' => 'Admin',
                        'icon' => 'tag',
                    ],
                    [
                        'title' => 'Many designs? Upload them in one go',
                        'text' => 'Download the template, fill it with your designs and prices, upload it — the shop reads the file and creates every product and size for you. No typing one by one.',
                        'who' => 'Admin',
                        'icon' => 'upload',
                    ],
                    [
                        'title' => 'Drop the photos in',
                        'text' => 'Bulk images: select all the photos at once. Each picture finds its product, and the dress wall at the counter starts looking like your actual shop.',
                        'who' => 'Admin',
                        'icon' => 'image',
                    ],
                    [
                        'title' => 'Prices can differ per size',
                        'text' => 'A size can carry its own price and its own floor. Change a price whenever you like — old invoices keep the price they were actually sold at, so history never moves.',
                        'who' => 'Admin',
                        'icon' => 'badge-percent',
                    ],
                ],
                'remember' => [
                    'A product is the design; a size is one row of it.',
                    'The minimum price is a promise: discounts welcome, below the floor never.',
                    'What a piece COST you is admin-only — no other screen ever shows it.',
                ],
                'screens' => [
                    ['label' => 'Products', 'route' => 'products.index'],
                    ['label' => 'New product', 'route' => 'products.create'],
                    ['label' => 'Bulk upload', 'route' => 'products.import'],
                    ['label' => 'Bulk images', 'route' => 'products.images'],
                ],
            ],
            [
                'slug' => 'pos',
                'title' => 'The counter (POS)',
                'tagline' => 'Where the day’s money is born',
                'icon' => 'shopping-cart',
                'tone' => 'emerald',
                'minutes' => 4,
                'oneLiner' => 'One screen to find a dress, add it to the sale, take the money and print the receipt — in under a minute, with every rule enforced quietly in the background.',
                'analogy' => 'The counter is the shop’s front door. Everything the customer touches happens here, and everything the till earns starts here.',
                'who' => ['Salesperson', 'Supervisor', 'Admin'],
                'steps' => [
                    [
                        'title' => 'Find the dress in a second',
                        'text' => 'Scan the tag or type a name — the list shows one line per dress and size with how many pieces are left at your branch. Below it the dress wall shows every piece; sold-out sizes are crossed out.',
                        'who' => 'Anyone at the counter',
                        'icon' => 'scan-barcode',
                    ],
                    [
                        'title' => 'Build the sale',
                        'text' => 'Add and remove pieces, give a discount (never below the floor — the system refuses), park a sale with Hold while you serve someone else, and attach a customer by phone number.',
                        'who' => 'Anyone at the counter',
                        'icon' => 'shopping-bag',
                    ],
                    [
                        'title' => 'Collect the money',
                        'text' => 'Choose how the customer pays — cash, bKash, Nagad, bank transfer, card. The change due is shown while you type; the digital methods ask for the transaction reference.',
                        'who' => 'Anyone at the counter',
                        'icon' => 'banknote',
                    ],
                    [
                        'title' => 'Complete Sale — one clean step',
                        'text' => 'The invoice is written with its INV number, every piece is marked sold, the cash lands in the seller’s own box, the receipt prints in 58 mm, 80 mm or A4. If another cashier sold the same piece a second earlier, the sale is refused and names the piece — nothing is half-done.',
                        'who' => 'Anyone at the counter',
                        'icon' => 'circle-check',
                    ],
                    [
                        'title' => 'Set up “cash mode” once',
                        'text' => 'Settings → Payment methods: switch methods on or off, rename them, and mark which ones count as cash. “Counts as cash” decides which sales fill the till — the money the handovers and the daily closing then account for.',
                        'who' => 'Admin',
                        'icon' => 'wallet',
                    ],
                ],
                'remember' => [
                    'Keyboard shortcuts: F2 search · F4 hold · F6 customer · F9 collect.',
                    'Cash sales go to the SELLER’s cash box, not the branch drawer — chapter 8 explains the hand-over.',
                    'A piece that is reserved, in transit, damaged or frozen cannot be sold — the counter says so by name.',
                ],
                'screens' => [
                    ['label' => 'POS', 'route' => 'pos.index'],
                    ['label' => 'Payment methods', 'route' => 'settings.payment-methods'],
                    ['label' => 'Receipt printers', 'route' => 'settings.printers'],
                ],
            ],
            [
                'slug' => 'stock',
                'title' => 'Buy, print, move',
                'tagline' => 'The delivery diary — from the day a dress arrives to the branch shelf',
                'icon' => 'truck',
                'tone' => 'amber',
                'minutes' => 5,
                'oneLiner' => 'Goods come in through a purchase, get their own barcode and serial, travel between branches with a challan, and are received by a human at the other end — so stock is always truthful.',
                'analogy' => 'Treat every piece like a wedding guest: it arrives with an invitation (the purchase), wears a name badge (the label), and moves between halls with an escort (the transfer challan). Nobody wanders off unrecorded.',
                'who' => ['Main Branch Admin', 'Supervisor'],
                'steps' => [
                    [
                        'title' => 'Buy it at the main branch',
                        'text' => 'Purchases → New purchase: pick the product, the size, the quantity, the cost and the sales price — then Save & Receive. The system creates every garment record, generates its barcode and fiscal-year serial, and puts the pieces into stock the same moment. There is no separate receiving step to visit.',
                        'who' => 'Admin',
                        'icon' => 'shopping-cart',
                    ],
                    [
                        'title' => 'Print the labels',
                        'text' => 'Label printing gives every piece its barcode and its serial (25-00001 style — the year at a glance). Print the sheet, tag the pieces before they leave the shelf.',
                        'who' => 'Admin',
                        'icon' => 'printer',
                    ],
                    [
                        'title' => 'Send it to a branch',
                        'text' => 'Create transfer: search a product, see its sizes with live stock, type how many of each size to send — you cannot send more than exists. The goods are dispatched the moment you create it and the challan opens in a new tab: print it and hand it to the delivery man.',
                        'who' => 'Admin / Supervisor',
                        'icon' => 'truck',
                    ],
                    [
                        'title' => 'The other branch receives',
                        'text' => 'The receiving branch confirms what physically arrived. Anything missing or damaged on the way is a transfer discrepancy — recorded, investigated and resolved with a reason. A piece is never quietly “lost”.',
                        'who' => 'The receiving branch',
                        'icon' => 'package-check',
                    ],
                    [
                        'title' => 'Know where everything is',
                        'text' => 'Stock and All-Branch Stock show one row per dress, size and branch with the pieces by status — available, reserved, in transit, damaged, missing. Type a full tag code to jump straight to that piece’s row and its history.',
                        'who' => 'Anyone',
                        'icon' => 'warehouse',
                    ],
                ],
                'remember' => [
                    'One piece, one barcode, one home branch at a time.',
                    'A piece in transit is reserved — it cannot be sold twice by accident.',
                    'The challan is the delivery man’s paper; the receiving step is the truth.',
                ],
                'screens' => [
                    ['label' => 'Purchases', 'route' => 'purchases.index'],
                    ['label' => 'New purchase', 'route' => 'purchases.create'],
                    ['label' => 'Label printing', 'route' => 'labels.print'],
                    ['label' => 'Create transfer', 'route' => 'transfers.create'],
                    ['label' => 'Stock', 'route' => 'stock.availability'],
                    ['label' => 'All-Branch Stock', 'route' => 'stock.cross-branch'],
                ],
                'map' => 'stock',
            ],
            [
                'slug' => 'online',
                'title' => 'Online orders & the courier',
                'tagline' => 'The parcel pipeline',
                'icon' => 'globe',
                'tone' => 'brand',
                'minutes' => 3,
                'oneLiner' => 'An online order is checked against real stock first, collected piece by piece from the branches that hold them, handed to the courier — and the money is tracked to the last taka.',
                'analogy' => 'The online shop is just another branch with its own drawer. Parcels flow through it like water through a funnel — and the settlement screen is the tap that tells you nothing dripped on the way.',
                'who' => ['Online team', 'Main Branch Admin'],
                'steps' => [
                    [
                        'title' => 'The order arrives',
                        'text' => 'The order is checked against stock before anything is promised: the system finds which branch holds each piece and raises the transfer requests on its own.',
                        'who' => 'The system',
                        'icon' => 'globe',
                    ],
                    [
                        'title' => 'Collect from the branches',
                        'text' => 'The pieces travel to the Online Sales Channel and are received there — the moment the last piece lands, the order is ready for the courier.',
                        'who' => 'Branches → Online team',
                        'icon' => 'package',
                    ],
                    [
                        'title' => 'Hand it to the courier',
                        'text' => 'Dispatch the parcel to the courier. The cash-on-delivery amount is recorded against the courier, so their pocket is a ledger too.',
                        'who' => 'Online team',
                        'icon' => 'truck',
                    ],
                    [
                        'title' => 'Settle with the courier',
                        'text' => 'The settlement screen compares what the courier hands over with what was delivered: parcels delivered, returned or cancelled each have their own status, and the difference is visible immediately.',
                        'who' => 'Admin',
                        'icon' => 'coins',
                    ],
                ],
                'remember' => [
                    'The online channel closes its cash day exactly like a branch.',
                    'A parcel that comes back un-delivered is not lost — it re-enters the pipeline with a reason.',
                ],
                'screens' => [
                    ['label' => 'Online orders', 'route' => 'online.orders.index'],
                    ['label' => 'Courier settlements', 'route' => 'courier.settlements.index'],
                ],
            ],
            [
                'slug' => 'shop-returns',
                'title' => 'Customer returns (shop)',
                'tagline' => 'The way back',
                'icon' => 'undo-2',
                'tone' => 'red',
                'minutes' => 3,
                'oneLiner' => 'A return always starts from the original invoice: pick the pieces the customer brought back, the refund is calculated, a supervisor approves, the money goes back and the pieces become sellable again.',
                'analogy' => 'The invoice is the ticket; the return is the refund window. No ticket, no refund — the paper trail is what protects the shop.',
                'who' => ['Salesperson', 'Supervisor'],
                'steps' => [
                    [
                        'title' => 'Find the invoice',
                        'text' => 'Start a return: search by invoice number, the customer’s phone or a tag code. The system brings up the original sale with its pieces.',
                        'who' => 'Anyone at the counter',
                        'icon' => 'search',
                    ],
                    [
                        'title' => 'Pick the pieces',
                        'text' => 'Tick what the customer actually brought back. Damaged pieces are flagged on the spot — they do not sneak back onto the shelf as fresh.',
                        'who' => 'Anyone at the counter',
                        'icon' => 'check',
                    ],
                    [
                        'title' => 'The approval',
                        'text' => 'A branch supervisor approves refunds up to the company limit; larger refunds go to the Main Branch Admin. The approval is recorded with a name on it.',
                        'who' => 'Supervisor / Admin',
                        'icon' => 'shield-check',
                    ],
                    [
                        'title' => 'The money and the piece',
                        'text' => 'The refund goes back to the customer by the rules of how they paid, the piece becomes available again (or damaged, if it is), and a return receipt prints.',
                        'who' => 'The system',
                        'icon' => 'rotate-ccw',
                    ],
                ],
                'remember' => [
                    'No invoice, no return — the trail is the protection.',
                    'A damaged return goes to the damage board, never straight back to the shelf.',
                ],
                'screens' => [
                    ['label' => 'Returns', 'route' => 'returns.index'],
                    ['label' => 'Start a return', 'route' => 'returns.initiate'],
                ],
            ],
            [
                'slug' => 'online-returns',
                'title' => 'Online returns',
                'tagline' => 'The parcel comes home',
                'icon' => 'package-check',
                'tone' => 'amber',
                'minutes' => 3,
                'oneLiner' => 'The courier brings the parcel back, the online team checks it piece by piece, and only when the piece is physically home does the refund release.',
                'analogy' => 'The refund follows the piece, not the promise: until the parcel is in your hands again, the money stays where it is.',
                'who' => ['Online team'],
                'steps' => [
                    [
                        'title' => 'Receive the parcel',
                        'text' => 'Returned parcels are received by the online team and checked piece by piece against the order.',
                        'who' => 'Online team',
                        'icon' => 'package-check',
                    ],
                    [
                        'title' => 'Two paths, never mixed',
                        'text' => 'Some online returns are processed through the original branch that sold the piece. The system keeps the two paths separate so no refund is ever paid twice.',
                        'who' => 'The system',
                        'icon' => 'repeat',
                    ],
                    [
                        'title' => 'Release the refund',
                        'text' => 'Once the piece is physically back and checked, the refund is released to the customer and the piece re-enters stock (or the damage board).',
                        'who' => 'Online team / Admin',
                        'icon' => 'wallet',
                    ],
                ],
                'remember' => [
                    'Everything a parcel went through is one readable history.',
                    'An un-checked parcel releases nothing — that is the point.',
                ],
                'screens' => [
                    ['label' => 'Online returns', 'route' => 'returns.online.index'],
                    ['label' => 'Start an online return', 'route' => 'returns.online.initiate'],
                ],
            ],
            [
                'slug' => 'fiscal',
                'title' => 'The fiscal year',
                'tagline' => 'The shop’s calendar — and why numbers restart every July',
                'icon' => 'calendar-range',
                'tone' => 'gray',
                'minutes' => 2,
                'oneLiner' => 'The business year runs from 1 July to 30 June. Every July the shop opens a fresh notebook: serial numbers restart, history stays exactly as it was, and a closed year refuses new entries.',
                'analogy' => 'Like school years: each July a new class begins with roll number 1 again — but last year’s register is kept forever, read-only.',
                'who' => ['Main Branch Admin'],
                'steps' => [
                    [
                        'title' => 'The year is in the number',
                        'text' => 'Serials carry the year: INV-26-00142, 25-00001, EXP-26-00007 — you can tell a document’s year at a glance, forever.',
                        'who' => 'Everyone (automatic)',
                        'icon' => 'receipt-text',
                    ],
                    [
                        'title' => 'Create the next year before July',
                        'text' => 'Fiscal years → New: set the start, the end and the serial prefix. The next year’s numbers then continue cleanly from 00001.',
                        'who' => 'Admin',
                        'icon' => 'plus',
                    ],
                    [
                        'title' => 'Close the year',
                        'text' => 'Closing is an admin action. After it, NOTHING new can be booked into that year — an expense, a purchase, a payment dated inside a closed year is refused with a named reason. The data is restricted, not deleted.',
                        'who' => 'Admin',
                        'icon' => 'key-round',
                    ],
                ],
                'remember' => [
                    'Numbers restart every July; history never does.',
                    'A closed year is read-only — that is the “data restriction”.',
                ],
                'screens' => [
                    ['label' => 'Fiscal years', 'route' => 'fiscal-years.index'],
                ],
            ],
            [
                'slug' => 'money',
                'title' => 'Expenses & the cash day',
                'tagline' => 'Where the cash lives — box, drawer, and the day’s count',
                'icon' => 'wallet',
                'tone' => 'emerald',
                'minutes' => 5,
                'oneLiner' => 'Cash is counted at every step: the seller’s box, the branch drawer, the day’s closing — and every difference is explained in writing, never quietly ignored.',
                'analogy' => 'Think of cash as water. It fills the seller’s glass (their cash box), is poured into the branch jug (the drawer), and is measured at the end of the day (the closing). Everyone knows exactly how much water should be where.',
                'who' => ['Salesperson', 'Supervisor', 'Main Branch Admin'],
                'steps' => [
                    [
                        'title' => 'The seller hands over',
                        'text' => 'Hand over cash: the amount is already filled in with everything in the seller’s box — hand it all over. Any colleague counts it in front of them and confirms; the money moves to the branch drawer. The seller’s number is typed once, here.',
                        'who' => 'Salesperson + any colleague',
                        'icon' => 'arrow-right-left',
                    ],
                    [
                        'title' => 'The supervisor closes the day',
                        'text' => 'Close the day: the screen shows who still holds cash, then the one figure the drawer should hold — yesterday’s closing cash, plus what was handed over, minus expenses and refunds. Count the drawer and type that one number. The drawer’s number is typed once, here.',
                        'who' => 'Supervisor',
                        'icon' => 'calculator',
                    ],
                    [
                        'title' => 'Expenses are paid when recorded',
                        'text' => 'An expense is booked under a head (rent, electricity, courier…) and paid the moment it is saved — from the booker’s own cash box when it holds enough, otherwise from the branch drawer. So the cash in hand on screen is always true.',
                        'who' => 'Supervisor / Admin',
                        'icon' => 'receipt-text',
                    ],
                    [
                        'title' => 'Differences become facts, not fights',
                        'text' => 'Any difference — a short drawer, a hand-over that did not match — is recorded for the Main Branch Admin with a written reason. Nothing is auto-adjusted; nothing is ignored, small or large.',
                        'who' => 'Admin',
                        'icon' => 'triangle-alert',
                    ],
                ],
                'remember' => [
                    'A seller’s cash is typed once (hand-over); the drawer’s once (closing) — never the same cash twice.',
                    'Cash still in a seller’s box is not in the drawer — the closing screen says so by name.',
                    'Every taka in and out lives forever on the Cash Accounts ledger.',
                ],
                'screens' => [
                    ['label' => 'Hand over cash', 'route' => 'cash.handovers.index'],
                    ['label' => 'Close the day', 'route' => 'cash.closings.index'],
                    ['label' => 'Expenses', 'route' => 'expenses.index'],
                    ['label' => 'Cash discrepancies', 'route' => 'cash.discrepancies.index'],
                    ['label' => 'Cash accounts & ledger', 'route' => 'cash.accounts.index'],
                ],
                'map' => 'cash',
            ],
            [
                'slug' => 'team',
                'title' => 'Team & truth',
                'tagline' => 'Who can do what — and who did what',
                'icon' => 'users',
                'tone' => 'red',
                'minutes' => 3,
                'oneLiner' => 'Every user gets a branch and a role; the role decides which screens open and which actions are allowed; and the audit log remembers everything important — so the truth is never in doubt.',
                'analogy' => 'Roles are keys on a keyring: the salesperson’s ring opens the counter, the supervisor’s opens the drawer, yours opens everything. The audit log is the CCTV of who used which key, when.',
                'who' => ['Main Branch Admin'],
                'steps' => [
                    [
                        'title' => 'Create the user',
                        'text' => 'Users → New user: a name, a branch, a role and a strong password (they set their own at first login). A user without a branch can sell nowhere — the branch is the boundary.',
                        'who' => 'Admin',
                        'icon' => 'users',
                    ],
                    [
                        'title' => 'The role decides the screens',
                        'text' => 'The Permissions screen shows the whole matrix of roles and abilities. Give a supervisor one more right — or take one away — without calling anyone. The change takes effect the next time they open a screen.',
                        'who' => 'Admin',
                        'icon' => 'key-round',
                    ],
                    [
                        'title' => 'The audit log',
                        'text' => 'Who did what, when, to which record: sales, refunds, price changes, permission changes, cash movements, resolutions. It is append-only — nothing is ever edited away, which is exactly what makes it trustworthy.',
                        'who' => 'Admin',
                        'icon' => 'history',
                    ],
                ],
                'remember' => [
                    'The branch is the boundary: screens and data stop at it.',
                    'Everything important is written down — that is rule four of the whole system.',
                ],
                'screens' => [
                    ['label' => 'Users', 'route' => 'users.index'],
                    ['label' => 'Permissions', 'route' => 'roles.matrix'],
                    ['label' => 'Audit log', 'route' => 'audit.index'],
                    ['label' => 'Branches', 'route' => 'branches.index'],
                ],
            ],
        ];
    }

    /** The nine slugs in order — the chapter route validates against this. */
    public static function slugs(): array
    {
        return array_map(fn (array $chapter) => $chapter['slug'], self::chapters());
    }

    /**
     * One chapter by its slug — or NULL when the slug is not one of the
     * book's (the chapter page turns that into a 404, never a leak).
     *
     * @return array<string, mixed>|null
     */
    public static function chapter(string $slug): ?array
    {
        foreach (self::chapters() as $chapter) {
            if ($chapter['slug'] === $slug) {
                return $chapter;
            }
        }

        return null;
    }

    /**
     * The whole shop in sixty seconds — the home page's journey ribbon:
     * where a dress comes from, where the money goes, and what the shop
     * remembers about it. Each stop links the chapter that tells the story.
     *
     * @return array<int, array{icon: string, title: string, text: string, slug: string}>
     */
    public static function journey(): array
    {
        return [
            ['icon' => 'factory', 'title' => 'Buy it', 'text' => 'A purchase brings every piece into stock with its own barcode', 'slug' => 'stock'],
            ['icon' => 'printer', 'title' => 'Tag it', 'text' => 'Labels give each piece its serial — 25-00001, the year at a glance', 'slug' => 'stock'],
            ['icon' => 'shopping-cart', 'title' => 'Sell it', 'text' => 'The counter finds the dress, takes the money, prints the receipt', 'slug' => 'pos'],
            ['icon' => 'truck', 'title' => 'Move it', 'text' => 'Transfers and online orders carry pieces between branches with a challan', 'slug' => 'stock'],
            ['icon' => 'undo-2', 'title' => 'Take it back', 'text' => 'Returns start from the invoice — the refund follows the piece', 'slug' => 'shop-returns'],
            ['icon' => 'calculator', 'title' => 'Count it', 'text' => 'Hand-over and closing count the cash — twice a day, no surprises', 'slug' => 'money'],
            ['icon' => 'history', 'title' => 'Look back', 'text' => 'The audit log remembers who did what, when — nothing is edited away', 'slug' => 'team'],
        ];
    }
}
