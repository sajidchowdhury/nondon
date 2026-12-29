{{-- The Shop Guide's cash map: sales fill the seller's box, the hand-over
     pours it into the branch drawer, expenses and refunds leave the drawer,
     and the day's closing counts it — once. Hand-built SVG on currentColor;
     the labels follow the guide's language. --}}
@props(['lang' => 'bn'])

@php
    $bn = $lang !== 'en';
    $t = [
        'box' => $bn ? 'বিক্রেতার ক্যাশ বাক্স' : 'Seller’s cash box',
        'boxA' => $bn ? 'ক্যাশ বিক্রি এখানে জমা হয়' : 'cash sales land here',
        'boxB' => $bn ? '“হাতের টাকা”' : '“Your cash in hand”',
        'handover' => $bn ? 'হাতবদল — সহকর্মী গুনে নেয়' : 'hand-over — a colleague counts it',
        'drawer' => $bn ? 'শাখার টিল' : 'Branch drawer',
        'drawerA' => $bn ? 'সুপারভাইজরের জগ' : 'the supervisor’s jug',
        'drawerB' => $bn ? 'হাতবদল ঢোকে · খরচ বেরোয়' : 'hand-overs in · expenses out',
        'out' => $bn ? 'খরচ ও রিফান্ড' : 'Expenses & refunds',
        'outA' => $bn ? 'লেখার মুহূর্তেই পেমেন্ট' : 'paid the moment they are recorded',
        'close' => $bn ? 'দিন বন্ধ' : 'Close the day',
        'closeA' => $bn ? 'গতকাল + হাতবদল − খরচ' : 'yesterday + handed over − paid out',
        'closeB' => $bn ? '= টিলে যত থাকা উচিত' : '= what the drawer should hold',
        'counted' => $bn ? 'একবারই গোনা হয়' : 'counted once',
        'dashA' => $bn ? 'এখনো বাক্সে?' : 'still in the box?',
        'dashB' => $bn ? 'টিলে গোনা হয় না —' : 'not counted in the drawer —',
        'dashC' => $bn ? 'কাউন্টিং নাম ধরে বলে' : 'the closing names it',
        'foot' => $bn
            ? 'জনপ্রতি দিনে একটা নম্বর: বিক্রেতা লেখে হাতবদল, সুপারভাইজর লেখে টিল। একই টাকা কখনো দুবার নয়।'
            : 'One number per person, per day: the seller types the hand-over, the supervisor types the drawer. Never the same cash twice.',
    ];
@endphp

<svg viewBox="0 0 880 330" class="w-full text-gray-500 dark:text-gray-400" role="img" aria-label="{{ $bn ? 'টাকা কোথায় থাকে: বিক্রির টাকা বিক্রেতার বাক্সে, হাতবদলে শাখার টিলে, খরচ টিল থেকে বেরোয়, আর দিন বন্ধে একবার গোনা হয়' : 'Where cash lives: sales fill the seller\'s cash box, hand-overs pour it into the branch drawer, expenses leave it, and the closing counts it once a day' }}">
    <defs>
        <marker id="gm-cash" markerWidth="9" markerHeight="8" refX="8" refY="4" orient="auto">
            <path d="M0,0 L9,4 L0,8 z" fill="currentColor" />
        </marker>
    </defs>

    {{-- sales fill the box --}}
    <g class="text-emerald-600 dark:text-emerald-400">
        <rect x="28" y="40" width="200" height="104" rx="12" class="fill-emerald-50 dark:fill-transparent" stroke="currentColor" stroke-width="2" />
        <text x="128" y="74" text-anchor="middle" class="fill-current text-[13px]" font-weight="700">{{ $t['box'] }}</text>
        <text x="128" y="96" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">{{ $t['boxA'] }}</text>
        <text x="128" y="114" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">{{ $t['boxB'] }}</text>
    </g>

    {{-- handover arrow --}}
    <g class="text-gray-400 dark:text-gray-500">
        <path d="M232 92 L 388 92" fill="none" stroke="currentColor" stroke-width="2" marker-end="url(#gm-cash)" />
        <text x="310" y="30" text-anchor="middle" class="fill-current text-[11px]" font-weight="600">{{ $t['handover'] }}</text>
    </g>

    {{-- the drawer --}}
    <g class="text-brand-600 dark:text-brand-400">
        <rect x="392" y="40" width="200" height="104" rx="12" class="fill-brand-50 dark:fill-transparent" stroke="currentColor" stroke-width="2" />
        <text x="492" y="74" text-anchor="middle" class="fill-current text-[13px]" font-weight="700">{{ $t['drawer'] }}</text>
        <text x="492" y="96" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">{{ $t['drawerA'] }}</text>
        <text x="492" y="114" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">{{ $t['drawerB'] }}</text>
    </g>

    {{-- expenses leave --}}
    <g class="text-red-600 dark:text-red-400">
        <rect x="660" y="16" width="192" height="54" rx="12" class="fill-red-50 dark:fill-transparent" stroke="currentColor" stroke-width="2" />
        <text x="756" y="38" text-anchor="middle" class="fill-current text-[12px]" font-weight="700">{{ $t['out'] }}</text>
        <text x="756" y="56" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">{{ $t['outA'] }}</text>
        <path d="M596 78 C 630 60, 640 46, 656 44" fill="none" stroke="currentColor" stroke-width="2" marker-end="url(#gm-cash)" />
    </g>

    {{-- the closing --}}
    <g class="text-amber-600 dark:text-amber-400">
        <rect x="392" y="212" width="200" height="96" rx="12" class="fill-amber-50 dark:fill-transparent" stroke="currentColor" stroke-width="2" />
        <text x="492" y="240" text-anchor="middle" class="fill-current text-[13px]" font-weight="700">{{ $t['close'] }}</text>
        <text x="492" y="262" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">{{ $t['closeA'] }}</text>
        <text x="492" y="280" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">{{ $t['closeB'] }}</text>
        <path d="M492 148 L 492 208" fill="none" stroke="currentColor" stroke-width="2" marker-end="url(#gm-cash)" />
        <text x="500" y="182" class="fill-current text-[11px]" font-weight="600">{{ $t['counted'] }}</text>
    </g>

    {{-- un-handed cash --}}
    <g class="text-gray-400 dark:text-gray-500">
        <path d="M128 148 C 128 250, 320 262, 388 262" fill="none" stroke="currentColor" stroke-width="2" stroke-dasharray="6 5" marker-end="url(#gm-cash)" />
        <text x="196" y="196" class="fill-current text-[11px]" font-weight="600">{{ $t['dashA'] }}</text>
        <text x="196" y="212" class="fill-current text-[11px]" font-weight="400">{{ $t['dashB'] }}</text>
        <text x="196" y="228" class="fill-current text-[11px]" font-weight="400">{{ $t['dashC'] }}</text>
    </g>

    <text x="28" y="322" class="fill-current text-[11px]">{{ $t['foot'] }}</text>
</svg>
