<?php

namespace App\Shared\Guide;

/**
 * GuideBook — the Shop Guide's content (the owner's request, 2026-12-29:
 * "i need a proper creative fun, modern documentation for the full process
 * … a website type documentation site … user can select each section and
 * see detailed explanation with graph so a normal non tech person can
 * understand how it works"; the SAME day: "convert this guideline in very
 * easy to understand bangla not just translation, make sure its human
 * friendly and easy to understand").
 *
 * TWO LANGUAGES, ONE BOOK: every page reads from the same structure in
 * Bangla (the default — `bn`) or English (`en`), switched by the pill on
 * the pages and carried in the query string (`?lang=`). The Bangla is NOT
 * a word-for-word translation: it is written the way one person explains
 * the system to another over tea — short sentences, everyday words, the
 * English SCREEN NAMES kept as-is (the buttons say "New product", so the
 * guide says "Products → New product" and explains around them).
 *
 * ONE chapter per workflow the owner listed — products, POS, buying and
 * moving stock, online, the two return paths, the fiscal year, the cash
 * day, and the team. The pages that render this data are GuideHome /
 * GuideChapter; the diagrams are the x-guide.* components (the timeline,
 * the stock map, the cash map — their labels follow the language too).
 *
 * The content names no supplier costs — the sensitive-data rule holds in
 * every language; links only name routes that exist (the guide must never
 * dead-end).
 */
final class GuideBook
{
    /**
     * The nine slugs in the owner's order — the same in both languages
     * (the chapter route validates against this).
     *
     * @return array<int, string>
     */
    public static function slugs(): array
    {
        return ['products', 'pos', 'stock', 'online', 'shop-returns', 'online-returns', 'fiscal', 'money', 'team'];
    }

    /**
     * The chapters, in the owner's order, in the requested language.
     * Each: slug, title, tagline, icon (a x-ui.icon name), tone
     * (brand|emerald|amber|red), minutes, oneLiner, analogy, who, steps
     * (title + text + who + icon), remember, screens (label + route name),
     * and map (an optional bespoke diagram).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function chapters(string $lang = 'bn'): array
    {
        return $lang === 'en' ? self::en() : self::bn();
    }

    /**
     * One chapter by its slug in the requested language — or NULL when the
     * slug is not one of the book's (the chapter page turns that into a
     * 404, never a leak).
     *
     * @return array<string, mixed>|null
     */
    public static function chapter(string $slug, string $lang = 'bn'): ?array
    {
        foreach (self::chapters($lang) as $chapter) {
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
    public static function journey(string $lang = 'bn'): array
    {
        if ($lang === 'en') {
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

        return [
            ['icon' => 'factory', 'title' => 'কিনুন', 'text' => 'কেনাকাটার মাধ্যমে প্রতিটা পিস স্টকে ঢোকে, প্রত্যেকটার নিজের বারকোড হয়', 'slug' => 'stock'],
            ['icon' => 'printer', 'title' => 'ট্যাগ লাগান', 'text' => 'প্রতিটা পিস পায় নিজের সিরিয়াল — ২৫-০০০০১ ধরনের, সাল দেখেই বোঝা যায়', 'slug' => 'stock'],
            ['icon' => 'shopping-cart', 'title' => 'বিক্রি করুন', 'text' => 'কাউন্টারে জামা খোঁজা, টাকা নেওয়া, রসিদ ছাপানো — সব এক স্ক্রিনে', 'slug' => 'pos'],
            ['icon' => 'truck', 'title' => 'পাঠান', 'text' => 'ট্রান্সফার আর অনলাইন অর্ডারে মালামাল শাখা থেকে শাখায় যায়, সাথে চ্যালান', 'slug' => 'stock'],
            ['icon' => 'undo-2', 'title' => 'ফেরত নিন', 'text' => 'রিটার্ন সবসময় আসল ইনভয়েস থেকে শুরু — পিস ফিরে আসলে তবেই টাকা ফেরত', 'slug' => 'shop-returns'],
            ['icon' => 'calculator', 'title' => 'হিসাব মেলান', 'text' => 'হাতবদল আর দিনশেষের কাউন্টিংয়ে টাকা দুই ধাপে মেলে — কোনো ধাঁধা নেই', 'slug' => 'money'],
            ['icon' => 'history', 'title' => 'পিছনে তাকান', 'text' => 'অডিট লগে কে কী করল কখন করল — সব লেখা থাকে, কিছুই মোছে না', 'slug' => 'team'],
        ];
    }

    /**
     * The page furniture in the requested language — the headings and
     * helpers around the content (the content itself carries its own
     * language). The views read ONLY these + the chapter arrays, so no
     * copy is ever duplicated between the two pages.
     *
     * @return array<string, string>
     */
    public static function labels(string $lang = 'bn'): array
    {
        if ($lang === 'en') {
            return [
                'guide' => 'The Shop Guide',
                'heroTitle' => 'Your whole workflow, explained with pictures',
                'heroText' => 'Nine short chapters — products, the counter, buying and moving stock, online, returns, the fiscal year, the cash day, and your team. Plain words, friendly diagrams, and every step says WHO does it. Written for you, not for a manual shelf.',
                'chipTime' => 'About 20 minutes for the whole tour',
                'chipArt' => 'Pictures instead of jargon',
                'journeyTitle' => 'The whole shop in 60 seconds',
                'journeyText' => 'Follow one dress through the business — from the day a dress arrives to the audit log. Every stop links the chapter that tells the story.',
                'journeyHint' => 'Scroll →',
                'stepLabel' => 'Step :n',
                'readChapter' => 'Read the chapter',
                'pickTitle' => 'Pick a chapter',
                'pickText' => 'Each one stands alone — read what you need today and come back for the rest.',
                'readThis' => 'Read this chapter',
                'minLabel' => ':n min',
                'allChapters' => 'All chapters',
                'chapterOf' => 'Chapter :n of :total',
                'minRead' => ':n min read',
                'whoFor' => 'For: :who',
                'oneSentence' => 'In one sentence: ',
                'analogyTitle' => 'A way to think about it',
                'stepsTitle' => 'How it works, step by step',
                'stepsText' => 'Every step names who does it — that is usually all the confusion was.',
                'mapStockTitle' => 'The picture: how stock moves',
                'mapStockText' => 'Goods arrive at the main branch, get their name badge, travel with a challan, and are received by a human at the other end.',
                'mapCashTitle' => 'The picture: where the cash lives',
                'mapCashText' => 'The seller’s box, the branch drawer, and the day’s count — one number per person, per day.',
                'rememberTitle' => 'Good to know',
                'screensTitle' => 'The screens you will use',
                'screensText' => 'Everything named in this chapter, one click away.',
                'prev' => '← Previous chapter',
                'next' => 'Next chapter →',
                'theEnd' => 'The end — back to',
                'cover' => 'The Shop Guide’s cover',
            ];
        }

        return [
            'guide' => 'শপ গাইড',
            'heroTitle' => 'আপনার পুরো কাজের ধারা — ছবি দিয়ে সহজ ব্যাখ্যা',
            'heroText' => 'নয়টা ছোট অধ্যায় — প্রোডাক্ট, কাউন্টার, কেনাকাটা আর মালামাল পাঠানো, অনলাইন, রিটার্ন, ফিস্কাল ইয়ার, টাকার হিসাব, আর আপনার টিম। সহজ বাংলা, বন্ধুত্বপূর্ণ ছবি, আর প্রতিটা ধাপে লেখা আছে কে করবে। কাগজের ম্যানুয়াল নয় — আপনার জন্যই লেখা।',
            'chipTime' => 'পুরো ট্যুরে প্রায় ২০ মিনিট',
            'chipArt' => 'ইংরেজি জানার দরকার নেই — ছবি আর সহজ বাংলা',
            'journeyTitle' => '৬০ সেকেন্ডে পুরো দোকান',
            'journeyText' => 'একটা জামাকে ধরে পুরো ব্যবসাটা দেখুন — জামা যেদিন ঢোকে সেদিন থেকে অডিট লগ পর্যন্ত। প্রতিটা স্টপে ক্লিক করলে সেই অধ্যায়টাই খুলবে।',
            'journeyHint' => 'পাশে স্লাইড করুন →',
            'stepLabel' => 'ধাপ :n',
            'readChapter' => 'অধ্যায় পড়ুন',
            'pickTitle' => 'আপনার অধ্যায় বাছুন',
            'pickText' => 'প্রতিটা নিজে সম্পূর্ণ — আজ যেটা দরকার সেটাই পড়ুন, বাকিগুলো পরে।',
            'readThis' => 'অধ্যায়টা পড়ুন',
            'minLabel' => ':n মিনিট',
            'allChapters' => 'সব অধ্যায়',
            'chapterOf' => 'অধ্যায় :n / :total',
            'minRead' => ':n মিনিটের পড়া',
            'whoFor' => 'যাদের জন্য: :who',
            'oneSentence' => 'এক বাক্যে: ',
            'analogyTitle' => 'এভাবে ভাবুন',
            'stepsTitle' => 'কীভাবে কাজ করে — ধাপে ধাপে',
            'stepsText' => 'প্রতিটা ধাপে লেখা কে করবে — বেশিরভাগ গোলমাল এখানেই ঝরে যায়।',
            'mapStockTitle' => 'ছবিতে: মালামাল কীভাবে চলে',
            'mapStockText' => 'মাল আসে মেইন ব্রাঞ্চে, পায় নামের ব্যাজ, যায় চ্যালান নিয়ে, আর অন্য প্রান্তে একজন মানুষ গুনে নেয়।',
            'mapCashTitle' => 'ছবিতে: টাকা কোথায় থাকে',
            'mapCashText' => 'বিক্রেতার বাক্স, শাখার টিল, দিনশেষের গুনতি — জনপ্রতি দিনে একটা নম্বর।',
            'rememberTitle' => 'মনে রাখার মতো',
            'screensTitle' => 'যে স্ক্রিনগুলো ব্যবহার করবেন',
            'screensText' => 'এই অধ্যায়ে যা যা নাম এসেছে — এক ক্লিকে সব।',
            'prev' => '← আগের অধ্যায়',
            'next' => 'পরের অধ্যায় →',
            'theEnd' => 'শেষ — ফিরে যান',
            'cover' => 'শপ গাইডের প্রচ্ছদ',
        ];
    }

    /**
     * Digits in the reader's numerals — "অধ্যায় ৮ / ৯" reads better than
     * "অধ্যায় 8 / 9", while serials like INV-26-00142 stay Latin because
     * that is what the screens literally show.
     */
    public static function num(string $digits, string $lang = 'bn'): string
    {
        return $lang === 'en' ? $digits : strtr($digits, [
            '0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪',
            '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯',
        ]);
    }

    /**
     * The ENGLISH book — the structure every language shares.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function en(): array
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

    /**
     * The BANGLA book — written, not translated: short sentences, everyday
     * words, and the English screen names kept as the buttons say them.
     * Same slugs, icons, tones, minutes, maps and routes as the English.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function bn(): array
    {
        return [
            [
                'slug' => 'products',
                'title' => 'প্রোডাক্ট যোগ করা',
                'tagline' => 'দোকানকে শেখান, সে কী বিক্রি করে',
                'icon' => 'shirt',
                'tone' => 'brand',
                'minutes' => 3,
                'oneLiner' => 'ক্যাটালগ মানে দোকানের স্মৃতি: কোনো জামা বিক্রি, পাঠানো বা গোনা হোক — তার আগে সিস্টেমকে জানতে হবে জামাটা আছে, কোন কোন সাইজে আছে, দাম কত, আর সর্বনিম্ন দাম কত।',
                'analogy' => 'এটা যেন দোকানের অ্যালবাম সাজানো। প্রতিটা ডিজাইন পায় একটা পাতা, প্রতিটা সাইজ পায় এক লাইন, আর প্রতিটা লাইনে লেখা থাকে কাউন্টারে কত দামে বিক্রি করা যাবে।',
                'who' => ['মেইন ব্রাঞ্চ অ্যাডমিন'],
                'steps' => [
                    [
                        'title' => 'একটা একটা করে প্রোডাক্ট বানান',
                        'text' => 'Products → New product: নাম, কোড, ক্যাটাগরি আর সাইজগুলো দিন। সাথে দিন স্ট্যান্ডার্ড দাম আর সর্বনিম্ন দাম — এই ফ্লোরের নিচে কাউন্টার কখনো বিক্রি করতে পারবে না, যত বড় ছাড়ই দিন।',
                        'who' => 'অ্যাডমিন',
                        'icon' => 'tag',
                    ],
                    [
                        'title' => 'অনেক ডিজাইন? একবারেই আপলোড',
                        'text' => 'আগে টেমপ্লেট ফাইলটা ডাউনলোড করুন, তাতে আপনার সব ডিজাইন আর দাম লিখে আপলোড করুন — সিস্টেম এক ক্লিকে সব প্রোডাক্ট আর সাইজ বানিয়ে নেবে। একটা একটা করে টাইপ করতে হবে না।',
                        'who' => 'অ্যাডমিন',
                        'icon' => 'upload',
                    ],
                    [
                        'title' => 'ছবিগুলো ঢোকান',
                        'text' => 'Bulk images: সব ছবি একসাথে সিলেক্ট করুন। প্রতিটা ছবি নিজের প্রোডাক্ট খুঁজে নেয়, আর কাউন্টারের জামার দেয়াল তখন দেখতে হুবহু আপনার দোকানের মতো।',
                        'who' => 'অ্যাডমিন',
                        'icon' => 'image',
                    ],
                    [
                        'title' => 'সাইজ অনুযায়ী দাম আলাদা হতে পারে',
                        'text' => 'কোনো সাইজের নিজের দাম আর নিজের ফ্লোর থাকতে পারে। যখন খুশি দাম বদলান — পুরনো ইনভয়েস সেদিনের আসল দামেই থেকে যায়, ইতিহাস কখনো বদলায় না।',
                        'who' => 'অ্যাডমিন',
                        'icon' => 'badge-percent',
                    ],
                ],
                'remember' => [
                    'প্রোডাক্ট মানে ডিজাইন; সাইজ মানে তার এক লাইন।',
                    'সর্বনিম্ন দাম একটা প্রতিশ্রুতি: ছাড় স্বাগতম, ফ্লোরের নিচে কখনো না।',
                    'কিনতে কত লেগেছে শুধু অ্যাডমিন দেখতে পায় — আর কোনো স্ক্রিনে সেটা আসে না।',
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
                'title' => 'কাউন্টার (POS)',
                'tagline' => 'দিনের টাকার জন্মস্থান',
                'icon' => 'shopping-cart',
                'tone' => 'emerald',
                'minutes' => 4,
                'oneLiner' => 'এক স্ক্রিনেই জামা খোঁজা, সেলে ভরা, টাকা নেওয়া আর রসিদ ছাপানো — এক মিনিটের কমে, আর সব নিয়ম পেছনে চুপচাপ খেয়াল রাখে।',
                'analogy' => 'কাউন্টার হলো দোকানের সামনের দরজা। কাস্টমার যা ছুঁয়ে দেখেন সব এখানে হয়, আর দিনের সব টাকার যাত্রা এখান থেকেই শুরু।',
                'who' => ['সেলসম্যান', 'সুপারভাইজর', 'অ্যাডমিন'],
                'steps' => [
                    [
                        'title' => 'এক সেকেন্ডে জামা খুঁজুন',
                        'text' => 'ট্যাগ স্ক্যান করুন বা নাম লিখুন — লিস্টে প্রতি ড্রেস আর সাইজে একটাই লাইন, সাথে আপনার শাখায় কয়টা আছে। নিচের জামার দেয়ালে সব পিস দেখা যায়; যে সাইজ শেষ, সেটা কাটা দেখায়।',
                        'who' => 'কাউন্টারে যে কেউ',
                        'icon' => 'scan-barcode',
                    ],
                    [
                        'title' => 'সেল সাজান',
                        'text' => 'পিস যোগ করুন-বাদ দিন, ছাড় দিন (ফ্লোরের নিচে গেলে সিস্টেম রাজি হবে না), অন্য কাস্টমার এলে Hold চেপে সেলটা রেখে দিন, ফোন নম্বর দিয়ে কাস্টমার জুড়ে দিন।',
                        'who' => 'কাউন্টারে যে কেউ',
                        'icon' => 'shopping-bag',
                    ],
                    [
                        'title' => 'টাকা নিন',
                        'text' => 'কাস্টমার কীভাবে দেবে বেছে নিন — ক্যাশ, বিকাশ, নগদ, ব্যাংক, কার্ড। যতটা নিচ্ছেন লিখলেই সামনে দেখা যায় ফেরত কত দিতে হবে; ডিজিটাল পেমেন্টে ট্রানজেকশন নম্বর চাইবে।',
                        'who' => 'কাউন্টারে যে কেউ',
                        'icon' => 'banknote',
                    ],
                    [
                        'title' => 'Complete Sale — এক ধাপে শেষ',
                        'text' => 'ইনভয়েস তৈরি হয় INV নম্বর নিয়ে, প্রতিটা পিস “বিক্রি হয়েছে” হয়ে যায়, টাকা বিক্রেতার নিজের বাক্সে ঢোকে, রসিদ ছাপা হয়। আর এক সেকেন্ড আগে অন্য কেউ সেই পিস বিক্রি করলে সেলটা বাতিল হবে আর পিসটার নাম ধরে বলবে — অর্ধেক কাজ কখনো থাকবে না।',
                        'who' => 'কাউন্টারে যে কেউ',
                        'icon' => 'circle-check',
                    ],
                    [
                        'title' => 'একবার সেট করুন: কোনটা “ক্যাশ”',
                        'text' => 'Settings → Payment methods: কোন পেমেন্ট মেথড চালু থাকবে, নাম কী দেখাবে, আর কোনগুলো গোনা হবে “ক্যাশ” হিসেবে। এই সেটিং ঠিক করে দেয় কোন বিক্রির টাকা টিলে জমা হবে — যে টাকার হিসাব পরে হাতবদল আর দিনশেষের কাউন্টিং করে।',
                        'who' => 'অ্যাডমিন',
                        'icon' => 'wallet',
                    ],
                ],
                'remember' => [
                    'কীবোর্ড: F2 খোঁজা · F4 hold · F6 কাস্টমার · F9 collect।',
                    'ক্যাশ বিক্রির টাকা যায় বিক্রেতার নিজের বাক্সে, শাখার টিলে নয় — ৮ নম্বর অধ্যায়ে সেই হাতবদলের গল্প।',
                    'রিজার্ভ, চলমান, নষ্ট বা ফ্রিজ পিস বিক্রি হবে না — কাউন্টার নাম ধরে বলে দেবে কেন না।',
                ],
                'screens' => [
                    ['label' => 'POS', 'route' => 'pos.index'],
                    ['label' => 'Payment methods', 'route' => 'settings.payment-methods'],
                    ['label' => 'Receipt printers', 'route' => 'settings.printers'],
                ],
            ],
            [
                'slug' => 'stock',
                'title' => 'কিনুন, ছাপান, পাঠান',
                'tagline' => 'মালামালের ডায়েরি — জামা ঢোকার দিন থেকে শাখার শেল্ফ পর্যন্ত',
                'icon' => 'truck',
                'tone' => 'amber',
                'minutes' => 5,
                'oneLiner' => 'মালামাল ঢোকে কেনাকাটা দিয়ে, পায় নিজের বারকোড আর সিরিয়াল, শাখা থেকে শাখায় যায় চ্যালান নিয়ে, আর অন্য প্রান্তে একজন মানুষ গুনে বুঝে নেয় — তাই স্টকের হিসাব সবসময় সত্যি থাকে।',
                'analogy' => 'প্রতিটা পিসকে ভাবুন বিয়েবাড়ির অতিথি: আসে কার্ড নিয়ে (কেনাকাটা), পায় নামের ব্যাজ (লেবেল), আর এক হল থেকে আরেক হলে যায় এসকর্ট নিয়ে (ট্রান্সফার চ্যালান)। কেউ কারো না জানিয়ে হাওয়া হয়ে যায় না।',
                'who' => ['মেইন ব্রাঞ্চ অ্যাডমিন', 'সুপারভাইজর'],
                'steps' => [
                    [
                        'title' => 'মেইন ব্রাঞ্চে কিনুন',
                        'text' => 'Purchases → New purchase: প্রোডাক্ট, সাইজ, পরিমাণ, কেনা দাম আর বিক্রির দাম দিন — তারপর Save & Receive। সিস্টেম প্রতিটা পিসের রেকর্ড বানায়, বারকোড আর সিরিয়াল দেয়, আর পিসগুলো তখনই স্টকে ঢুকে যায়। আলাদা কোনো receive ধাপে যেতে হয় না।',
                        'who' => 'অ্যাডমিন',
                        'icon' => 'shopping-cart',
                    ],
                    [
                        'title' => 'লেবেল ছাপুন',
                        'text' => 'Label printing প্রতিটা পিসকে দেয় বারকোড আর সিরিয়াল (২৫-০০০০১ ধরনের — সাল এক নজরে)। শিট ছাপুন, শেল্ফ ছাড়ার আগেই ট্যাগ লাগিয়ে দিন।',
                        'who' => 'অ্যাডমিন',
                        'icon' => 'printer',
                    ],
                    [
                        'title' => 'শাখায় পাঠান',
                        'text' => 'Create transfer: প্রোডাক্ট খুঁজুন, সাইজ অনুযায়ী লাইভ স্টক দেখুন, লিখুন কোন সাইজে কয়টা পাঠাবেন — যতটা আছে তার বেশি পাঠানো যাবে না। Create করার মুহূর্তেই মাল পাঠানো হয়ে যায় আর চ্যালান নতুন ট্যাবে খোলে: ছাপুন, ডেলিভারি ম্যানকে ধরিয়ে দিন।',
                        'who' => 'অ্যাডমিন / সুপারভাইজর',
                        'icon' => 'truck',
                    ],
                    [
                        'title' => 'অন্য শাখা গুনে নেয়',
                        'text' => 'গন্তব্য শাখা বুঝে নেয় আসলে কী এলো। পথে কিছু কম বা নষ্ট হলে সেটা হয় ট্রান্সফার ডিসক্রেপেন্সি — লেখা হয়, খোঁজা হয়, কারণসহ মেটানো হয়। কোনো পিস চুপচাপ “হারিয়ে গেছে” বলা হয় না।',
                        'who' => 'যে শাখা পাচ্ছে',
                        'icon' => 'package-check',
                    ],
                    [
                        'title' => 'জানুন কোথায় কী আছে',
                        'text' => 'Stock আর All-Branch Stock স্ক্রিনে প্রতি ড্রেস, সাইজ আর শাখায় একটাই লাইন — কয়টা available, reserved, চলমান, নষ্ট, হারানো। পুরো ট্যাগ কোড লিখলে সোজা সেই পিসে চলে যাবেন, তার পুরো ইতিহাসসহ।',
                        'who' => 'সবাই',
                        'icon' => 'warehouse',
                    ],
                ],
                'remember' => [
                    'এক পিস, এক বারকোড, এক সময়ে এক শাখা।',
                    'পথে থাকা পিস রিজার্ভড — ভুল করেও দ্বিতীয়বার বিক্রি হয় না।',
                    'চ্যালান ডেলিভারি ম্যানের কাগজ; আসল সত্যি হলো গ্রহণের গুনতি।',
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
                'title' => 'অনলাইন অর্ডার আর কুরিয়ার',
                'tagline' => 'পার্সেল পাইপলাইন',
                'icon' => 'globe',
                'tone' => 'brand',
                'minutes' => 3,
                'oneLiner' => 'অনলাইন অর্ডার আগে আসল স্টকের সাথে মেলানো হয়, তারপর যে শাখায় যে পিস আছে সেখান থেকে সংগ্রহ করে কুরিয়ারকে দেওয়া হয় — আর প্রতি টাকার হিসাব থাকে।',
                'analogy' => 'অনলাইন শপ আসলে আরেকটা শাখা — নিজের টিলসহ। পার্সেল পাইপের মতো এর ভেতর দিয়ে যায়, আর settlement স্ক্রিন সেই নলের মাথায় বসা ট্যাপ — রাস্তায় এক ফোঁটাও পড়েনি, এক নজরে বোঝা যায়।',
                'who' => ['অনলাইন টিম', 'মেইন ব্রাঞ্চ অ্যাডমিন'],
                'steps' => [
                    [
                        'title' => 'অর্ডার ঢোকে',
                        'text' => 'কাস্টমারকে কিছু প্রতিশ্রুতি দেওয়ার আগেই অর্ডারটা স্টকের সাথে মিলিয়ে দেখা হয়: কোন শাখায় কোন পিস আছে সিস্টেম নিজেই বের করে, আর নিজেই ট্রান্সফার রিকোয়েস্ট তুলে দেয়।',
                        'who' => 'সিস্টেম',
                        'icon' => 'globe',
                    ],
                    [
                        'title' => 'শাখা থেকে সংগ্রহ',
                        'text' => 'পিসগুলো Online Sales Channel-এ যায় আর সেখানে গ্রহণ হয় — শেষ পিস নামার মুহূর্তে অর্ডার কুরিয়ারের জন্য তৈরি।',
                        'who' => 'শাখা → অনলাইন টিম',
                        'icon' => 'package',
                    ],
                    [
                        'title' => 'কুরিয়ারের হাতে দিন',
                        'text' => 'পার্সেল কুরিয়ারকে দেওয়া হয়। ক্যাশ অন ডেলিভারির টাকা কুরিয়ারের নামে লেখা হয় — তার পকেটও একটা হিসাবের খাতা।',
                        'who' => 'অনলাইন টিম',
                        'icon' => 'truck',
                    ],
                    [
                        'title' => 'কুরিয়ারের সাথে মেটান',
                        'text' => 'Settlement স্ক্রিনে মেলানো হয় কুরিয়ার যা জমা দিল আর কী ডেলিভারি হলো: ডেলিভারি, ফেরত, বাতিল — প্রত্যেকটার আলাদা স্ট্যাটাস, আর তফাত তখনই চোখে পড়ে।',
                        'who' => 'অ্যাডমিন',
                        'icon' => 'coins',
                    ],
                ],
                'remember' => [
                    'অনলাইন চ্যানেলেরও দিনশেষে টাকার হিসাব হয়, ঠিক শাখার মতো।',
                    'না পৌঁছে ফেরত আসা পার্সেল হারায় না — কারণসহ আবার পাইপলাইনে ঢোকে।',
                ],
                'screens' => [
                    ['label' => 'Online orders', 'route' => 'online.orders.index'],
                    ['label' => 'Courier settlements', 'route' => 'courier.settlements.index'],
                ],
            ],
            [
                'slug' => 'shop-returns',
                'title' => 'কাস্টমার রিটার্ন (দোকান)',
                'tagline' => 'ফেরার পথ',
                'icon' => 'undo-2',
                'tone' => 'red',
                'minutes' => 3,
                'oneLiner' => 'রিটার্ন সবসময় আসল ইনভয়েস থেকে শুরু হয়: কাস্টমার যা ফিরিয়ে দিয়েছে সেটা বাছুন, ফেরত টাকা সিস্টেম হিসাব করে, সুপারভাইজর অনুমোদন দেয়, টাকা ফেরত যায় আর পিস আবার বিক্রিযোগ্য হয়।',
                'analogy' => 'ইনভয়েস হলো টিকিট; রিটার্ন হলো রিফান্ড কাউন্টার। টিকিট নেই মানে ফেরত নেই — কাগজের ধারাটাই দোকানের বিমা।',
                'who' => ['সেলসম্যান', 'সুপারভাইজর'],
                'steps' => [
                    [
                        'title' => 'ইনভয়েস খুঁজুন',
                        'text' => 'Start a return: ইনভয়েস নম্বর, কাস্টমারের ফোন বা ট্যাগ কোড দিয়ে খুঁজুন। আসল বিক্রিটা তার পিসসহ চলে আসবে।',
                        'who' => 'কাউন্টারে যে কেউ',
                        'icon' => 'search',
                    ],
                    [
                        'title' => 'পিস বাছুন',
                        'text' => 'কাস্টমার আসলে যা ফিরিয়ে এনেছে সেগুলো টিক দিন। নষ্ট পিস সেখানেই ধরা পড়ে — মিলিয়ে নতুন বলে শেল্ফে ঢুকতে পারে না।',
                        'who' => 'কাউন্টারে যে কেউ',
                        'icon' => 'check',
                    ],
                    [
                        'title' => 'অনুমোদন',
                        'text' => 'কোম্পানির সীমার ভেতরের রিফান্ড শাখার সুপারভাইজর অনুমোদন করেন; বড় টাকা যায় মেইন ব্রাঞ্চ অ্যাডমিনের কাছে। অনুমোদনের সাথে নাম লেখা থাকে।',
                        'who' => 'সুপারভাইজর / অ্যাডমিন',
                        'icon' => 'shield-check',
                    ],
                    [
                        'title' => 'টাকা আর পিস',
                        'text' => 'কাস্টমার যেভাবে দিয়েছিলেন সেভাবেই ফেরতের নিয়ম; পিস আবার available হয়ে যায় (নষ্ট হলে নয়), আর একটা রিটার্ন রসিদ ছাপা হয়।',
                        'who' => 'সিস্টেম',
                        'icon' => 'rotate-ccw',
                    ],
                ],
                'remember' => [
                    'ইনভয়েস ছাড়া রিটার্ন নেই — ধারাটাই সুরক্ষা।',
                    'নষ্ট ফেরত যায় ড্যামেজ বোর্ডে, সরাসরি শেল্ফে নয়।',
                ],
                'screens' => [
                    ['label' => 'Returns', 'route' => 'returns.index'],
                    ['label' => 'Start a return', 'route' => 'returns.initiate'],
                ],
            ],
            [
                'slug' => 'online-returns',
                'title' => 'অনলাইন রিটার্ন',
                'tagline' => 'পার্সেল ঘরে ফিরে আসে',
                'icon' => 'package-check',
                'tone' => 'amber',
                'minutes' => 3,
                'oneLiner' => 'কুরিয়ার পার্সেল ফিরিয়ে আনে, অনলাইন টিম পিসে পিসে চেক করে, আর পিস সত্যিই হাতে না আসা পর্যন্ত রিফান্ড ছাড়া হয় না।',
                'analogy' => 'রিফান্ড পিসের পিছু পিছু যায়, কথার পিছু নয়: পার্সেল হাতে না আসা পর্যন্ত টাকা যেখানে আছে সেখানেই থাকে।',
                'who' => ['অনলাইন টিম'],
                'steps' => [
                    [
                        'title' => 'পার্সেল গ্রহণ করুন',
                        'text' => 'ফেরত আসা পার্সেল অনলাইন টিম গ্রহণ করে আর অর্ডারের সাথে মিলিয়ে পিসে পিসে চেক করে।',
                        'who' => 'অনলাইন টিম',
                        'icon' => 'package-check',
                    ],
                    [
                        'title' => 'দুই পথ, কখনো মেশে না',
                        'text' => 'কিছু অনলাইন রিটার্ন যে শাখা বিক্রি করেছিল সেই শাখা দিয়ে হয়। সিস্টেম দুই পথ আলাদা রাখে — তাই এক রিফান্ড দুবার দেওয়া অসম্ভব।',
                        'who' => 'সিস্টেম',
                        'icon' => 'repeat',
                    ],
                    [
                        'title' => 'রিফান্ড ছাড়ুন',
                        'text' => 'পিস হাতে এসে চেক হয়ে গেলে কাস্টমারকে রিফান্ড ছাড়া হয়, আর পিস ঢোকে স্টকে (নষ্ট হলে ড্যামেজ বোর্ডে)।',
                        'who' => 'অনলাইন টিম / অ্যাডমিন',
                        'icon' => 'wallet',
                    ],
                ],
                'remember' => [
                    'পার্সেলের পুরো যাত্রা একটাই পাঠযোগ্য ইতিহাস।',
                    'চেক না হওয়া পার্সেলে এক টাকাও ছাড়া হয় না — এটাই তো নিয়মের মর্ম।',
                ],
                'screens' => [
                    ['label' => 'Online returns', 'route' => 'returns.online.index'],
                    ['label' => 'Start an online return', 'route' => 'returns.online.initiate'],
                ],
            ],
            [
                'slug' => 'fiscal',
                'title' => 'ফিস্কাল ইয়ার',
                'tagline' => 'দোকানের ক্যালেন্ডার — আর প্রতি জুলাইয়ে নম্বর কেন নতুন করে শুরু হয়',
                'icon' => 'calendar-range',
                'tone' => 'gray',
                'minutes' => 2,
                'oneLiner' => 'ব্যবসার বছর চলে ১ জুলাই থেকে ৩০ জুন। প্রতি জুলাইয়ে দোকান খোলে এক নতুন খাতা: সিরিয়াল নম্বর নতুন করে শুরু হয়, পুরোনো ইতিহাস হুবহু থেকে যায়, আর বন্ধ হয়ে যাওয়া বছরে নতুন কিছু ঢোকার রাস্তা বন্ধ।',
                'analogy' => 'স্কুলের বছরের মতো: প্রতি জুলাইয়ে নতুন ক্লাস শুরু হয় রোল নম্বর ১ থেকে — কিন্তু গত বছরের খাতা চিরকালের জন্য জমা থাকে, শুধু পড়া যায়, বদলানো যায় না।',
                'who' => ['মেইন ব্রাঞ্চ অ্যাডমিন'],
                'steps' => [
                    [
                        'title' => 'নম্বরের ভেতরেই বছর',
                        'text' => 'সিরিয়াল বছর বহন করে: INV-26-00142, 25-00001, EXP-26-00007 — এক নজরেই বোঝা যায় কোন বছরের কাগজ, চিরকালের জন্য।',
                        'who' => 'সবাই (স্বয়ংক্রিয়)',
                        'icon' => 'receipt-text',
                    ],
                    [
                        'title' => 'জুলাইয়ের আগেই পরের বছর খুলুন',
                        'text' => 'Fiscal years → New: শুরু, শেষ আর সিরিয়াল প্রিফিক্স দিন। তাহলে পরের বছরের নম্বর পরিষ্কারভাবে ০০০০১ থেকে শুরু হবে।',
                        'who' => 'অ্যাডমিন',
                        'icon' => 'plus',
                    ],
                    [
                        'title' => 'বছর বন্ধ করুন',
                        'text' => 'বন্ধ করা অ্যাডমিনের কাজ। এরপর সেই বছরে নতুন কিছু ঢোকানো যাবে না — ওই তারিখের খরচ, কেনাকাটা, পেমেন্ট সব নাম ধরে না মানা হবে। তথ্য সীমিত হয়, মুছে ফেলা হয় না।',
                        'who' => 'অ্যাডমিন',
                        'icon' => 'key-round',
                    ],
                ],
                'remember' => [
                    'নম্বর প্রতি জুলাইয়ে নতুন হয়; ইতিহাস কখনো নয়।',
                    'বন্ধ বছর শুধু পড়ার জন্য — এটাই “ডেটা রেস্ট্রিকশন”।',
                ],
                'screens' => [
                    ['label' => 'Fiscal years', 'route' => 'fiscal-years.index'],
                ],
            ],
            [
                'slug' => 'money',
                'title' => 'খরচ ও টাকার দিন',
                'tagline' => 'টাকা কোথায় থাকে — বাক্স, টিল আর দিনশেষের গুনতি',
                'icon' => 'wallet',
                'tone' => 'emerald',
                'minutes' => 5,
                'oneLiner' => 'প্রতিটা ধাপে টাকা গোনা হয়: বিক্রেতার বাক্স, শাখার টিল, দিনশেষের কাউন্টিং — আর যত তফাতই হোক, সব লেখায় ধরা হয়, কোনোটা চুপচাপ চাপা পড়ে না।',
                'analogy' => 'টাকাকে পানি ভাবুন। আগে ভরে বিক্রেতার গ্লাস (তার ক্যাশ বাক্স), তারপর ঢেলে সাজানো হয় শাখার জগে (টিল), আর দিনশেষে মাপা হয় (কাউন্টিং)। কোথায় কত পানি থাকা উচিত — সবাই জানে।',
                'who' => ['সেলসম্যান', 'সুপারভাইজর', 'মেইন ব্রাঞ্চ অ্যাডমিন'],
                'steps' => [
                    [
                        'title' => 'বিক্রেতা হাতবদল করে',
                        'text' => 'Hand over cash: অ্যামাউন্ট আগে থেকেই ভরা থাকে বিক্রেতার বাক্সে যা আছে তা দিয়ে — সব দিয়ে দিন। যে কোনো সহকর্মী সামনে গুনে নিশ্চিত করে; টাকা চলে যায় শাখার টিলে। বিক্রেতার নম্বর লেখা হয় একবারই, এখানে।',
                        'who' => 'বিক্রেতা + যে কোনো সহকর্মী',
                        'icon' => 'arrow-right-left',
                    ],
                    [
                        'title' => 'সুপারভাইজর দিন বন্ধ করেন',
                        'text' => 'Close the day: স্ক্রিন আগে দেখায় কার কাছে কত টাকা আছে, তারপর দেখায় একটাই সংখ্যা — টিলে কত থাকা উচিত (গতকালের কাউন্ট + আজ যা হাতবদল হলো − যা খরচ হলো)। টিল গুনে সেই একটা নম্বর লিখুন। টিলের নম্বর লেখা হয় একবারই, এখানে।',
                        'who' => 'সুপারভাইজর',
                        'icon' => 'calculator',
                    ],
                    [
                        'title' => 'খরচ লিখলেই পেমেন্ট হয়',
                        'text' => 'খরচ হয় একটা হেডের নিচে (ভাড়া, বিদ্যুৎ, কুরিয়ার…) আর লেখার মুহূর্তেই পেমেন্ট হয়ে যায় — লেখকের নিজের ক্যাশ বাক্সে যতটা আছে তা থেকে, নাহলে শাখার টিল থেকে। তাই স্ক্রিনে দেখানো “হাতের টাকা” সবসময় সত্যি।',
                        'who' => 'সুপারভাইজর / অ্যাডমিন',
                        'icon' => 'receipt-text',
                    ],
                    [
                        'title' => 'তফাত মানে লেখা তথ্য, ঝগড়া নয়',
                        'text' => 'যেকোনো তফাত — টিল কম, হাতবদল না মেলা — লেখা হয় মেইন ব্রাঞ্চ অ্যাডমিনের জন্য, লিখিত কারণসহ। কিছুই নিজে থেকে ঠিক করা হয় না; ছোট হোক বা বড়, কিছুই বাদ যায় না।',
                        'who' => 'অ্যাডমিন',
                        'icon' => 'triangle-alert',
                    ],
                ],
                'remember' => [
                    'বিক্রেতার টাকা লেখা হয় একবার (হাতবদল), টিলের একবার (কাউন্টিং) — একই টাকা কখনো দুবার নয়।',
                    'বিক্রেতার বাক্সে থাকা টাকা টিলে নেই — কাউন্টিং স্ক্রিন নাম ধরে বলে দেয়।',
                    'প্রতি টাকার আনা-গেনা চিরকাল থাকে Cash Accounts লেজারে।',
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
                'title' => 'টিম আর সত্যি',
                'tagline' => 'কে কী করতে পারে — আর কে কী করল',
                'icon' => 'users',
                'tone' => 'red',
                'minutes' => 3,
                'oneLiner' => 'প্রত্যেক ইউজার পায় একটা শাখা আর একটা রোল; রোল ঠিক করে কোন স্ক্রিন খুলবে কোন কাজ চলবে; আর অডিট লগ সবকিছু মনে রাখে — তাই সত্যি নিয়ে সন্দেহের জায়গা থাকে না।',
                'analogy' => 'রোল মানে চাবির গোছা: সেলসম্যানের গোছা খোলে কাউন্টার, সুপারভাইজরের গোছা খোলে টিল, আপনার গোছা খোলে সব। অডিট লগ হলো সিসিটি ক্যামেরা — কে কোন চাবি কখন ব্যবহার করল, সব লেখা।',
                'who' => ['মেইন ব্রাঞ্চ অ্যাডমিন'],
                'steps' => [
                    [
                        'title' => 'ইউজার বানান',
                        'text' => 'Users → New user: নাম, শাখা, রোল আর শক্ত পাসওয়ার্ড (প্রথম লগইনে নিজেই বদলাবে)। শাখা ছাড়া ইউজার কোথাও বিক্রি করতে পারে না — শাখাই সীমানা।',
                        'who' => 'অ্যাডমিন',
                        'icon' => 'users',
                    ],
                    [
                        'title' => 'রোলই ঠিক করে স্ক্রিন',
                        'text' => 'Permissions স্ক্রিনে রোল আর ক্ষমতার পুরো ছক দেখা যায়। সুপারভাইজরকে একটা অধিকার আরও দিন — বা একটা কমান — কাউকে ফোন করার দরকার নেই। পরের বার স্ক্রিন খুললেই কাজে লাগবে।',
                        'who' => 'অ্যাডমিন',
                        'icon' => 'key-round',
                    ],
                    [
                        'title' => 'অডিট লগ',
                        'text' => 'কে কী করল, কখন, কোন রেকর্ডে: বিক্রি, রিফান্ড, দাম বদল, অনুমতি বদল, টাকার চালাচালি, মিটমাট — সব। এটা শুধু লেখা হয়, কোনোদিন সম্পাদনা হয় না — তাই এত ভরসাযোগ্য।',
                        'who' => 'অ্যাডমিন',
                        'icon' => 'history',
                    ],
                ],
                'remember' => [
                    'শাখাই সীমানা: স্ক্রিন আর তথ্য সেখানেই থামে।',
                    'দরকারি সবকিছু লেখা হয় — এটাই পুরো সিস্টেমের চতুর্থ নিয়ম।',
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
}
