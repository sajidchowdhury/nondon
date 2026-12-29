{{-- The Shop Guide's cash map: sales fill the seller's box, the hand-over
     pours it into the branch drawer, expenses and refunds leave the drawer,
     and the day's closing counts it — once. Hand-built SVG on currentColor. --}}
<svg viewBox="0 0 880 330" class="w-full text-gray-500 dark:text-gray-400" role="img" aria-label="Where cash lives: sales fill the seller's cash box, hand-overs pour it into the branch drawer, expenses leave it, and the closing counts it once a day">
    <defs>
        <marker id="gm-cash" markerWidth="9" markerHeight="8" refX="8" refY="4" orient="auto">
            <path d="M0,0 L9,4 L0,8 z" fill="currentColor" />
        </marker>
    </defs>

    {{-- sales fill the box --}}
    <g class="text-emerald-600 dark:text-emerald-400">
        <rect x="28" y="40" width="200" height="104" rx="12" class="fill-emerald-50 dark:fill-transparent" stroke="currentColor" stroke-width="2" />
        <text x="128" y="74" text-anchor="middle" class="fill-current text-[13px]" font-weight="700">Seller’s cash box</text>
        <text x="128" y="96" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">cash sales land here</text>
        <text x="128" y="114" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">“Your cash in hand”</text>
    </g>

    {{-- handover arrow --}}
    <g class="text-gray-400 dark:text-gray-500">
        <path d="M232 92 L 388 92" fill="none" stroke="currentColor" stroke-width="2" marker-end="url(#gm-cash)" />
        <text x="310" y="30" text-anchor="middle" class="fill-current text-[11px]" font-weight="600">hand-over — a colleague counts it</text>
    </g>

    {{-- the drawer --}}
    <g class="text-brand-600 dark:text-brand-400">
        <rect x="392" y="40" width="200" height="104" rx="12" class="fill-brand-50 dark:fill-transparent" stroke="currentColor" stroke-width="2" />
        <text x="492" y="74" text-anchor="middle" class="fill-current text-[13px]" font-weight="700">Branch drawer</text>
        <text x="492" y="96" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">the supervisor’s jug</text>
        <text x="492" y="114" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">hand-overs in · expenses out</text>
    </g>

    {{-- expenses leave --}}
    <g class="text-red-600 dark:text-red-400">
        <rect x="660" y="16" width="192" height="54" rx="12" class="fill-red-50 dark:fill-transparent" stroke="currentColor" stroke-width="2" />
        <text x="756" y="38" text-anchor="middle" class="fill-current text-[12px]" font-weight="700">Expenses & refunds</text>
        <text x="756" y="56" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">paid the moment they are recorded</text>
        <path d="M596 78 C 630 60, 640 46, 656 44" fill="none" stroke="currentColor" stroke-width="2" marker-end="url(#gm-cash)" />
    </g>

    {{-- the closing --}}
    <g class="text-amber-600 dark:text-amber-400">
        <rect x="392" y="212" width="200" height="96" rx="12" class="fill-amber-50 dark:fill-transparent" stroke="currentColor" stroke-width="2" />
        <text x="492" y="240" text-anchor="middle" class="fill-current text-[13px]" font-weight="700">Close the day</text>
        <text x="492" y="262" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">yesterday + handed over − paid out</text>
        <text x="492" y="280" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">= what the drawer should hold</text>
        <path d="M492 148 L 492 208" fill="none" stroke="currentColor" stroke-width="2" marker-end="url(#gm-cash)" />
        <text x="500" y="182" class="fill-current text-[11px]" font-weight="600">counted once</text>
    </g>

    {{-- un-handed cash --}}
    <g class="text-gray-400 dark:text-gray-500">
        <path d="M128 148 C 128 250, 320 262, 388 262" fill="none" stroke="currentColor" stroke-width="2" stroke-dasharray="6 5" marker-end="url(#gm-cash)" />
        <text x="196" y="196" class="fill-current text-[11px]" font-weight="600">still in the box?</text>
        <text x="196" y="212" class="fill-current text-[11px]" font-weight="400">not counted in the drawer —</text>
        <text x="196" y="228" class="fill-current text-[11px]" font-weight="400">the closing names it</text>
    </g>

    <text x="28" y="322" class="fill-current text-[11px]">One number per person, per day: the seller types the hand-over, the supervisor types the drawer. Never the same cash twice.</text>
</svg>
