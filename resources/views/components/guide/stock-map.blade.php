{{-- The Shop Guide's stock map: goods arrive at the main branch, get their
     barcode, travel with a challan, and are received at the other end.
     Hand-built SVG — every stroke uses currentColor so it follows the
     theme (light and dark) with no extra CSS. --}}
@php $ink = 'text-gray-500 dark:text-gray-400'; $soft = 'text-gray-400 dark:text-gray-500'; @endphp

<svg viewBox="0 0 880 320" class="w-full {{ $ink }}" role="img" aria-label="How stock moves: goods arrive at the main branch, get labels, travel by challan, and are received by the other branch">
    <defs>
        <marker id="gm-arrow" markerWidth="9" markerHeight="8" refX="8" refY="4" orient="auto">
            <path d="M0,0 L9,4 L0,8 z" fill="currentColor" />
        </marker>
    </defs>

    {{-- main branch --}}
    <g class="text-brand-600 dark:text-brand-400">
        <rect x="28" y="104" width="210" height="112" rx="12" class="fill-brand-50 dark:fill-transparent" stroke="currentColor" stroke-width="2" />
        <text x="133" y="142" text-anchor="middle" class="fill-current text-[13px]" font-weight="700">Main Branch</text>
        <text x="133" y="164" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">goods arrive · purchase</text>
        <text x="133" y="182" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">barcodes + serials printed</text>
    </g>

    {{-- destinations --}}
    @foreach([['y' => 18, 'label' => 'Branch 2'], ['y' => 130, 'label' => 'Branch 3'], ['y' => 242, 'label' => 'Online channel']] as $dest)
    <g class="text-emerald-600 dark:text-emerald-400">
        <rect x="600" y="{{ $dest['y'] }}" width="220" height="60" rx="12" class="fill-emerald-50 dark:fill-transparent" stroke="currentColor" stroke-width="2" />
        <text x="710" y="{{ $dest['y'] + 26 }}" text-anchor="middle" class="fill-current text-[13px]" font-weight="700">{{ $dest['label'] }}</text>
        <text x="710" y="{{ $dest['y'] + 46 }}" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">receive = the truth</text>
    </g>
    @endforeach

    {{-- the travel arrows --}}
    @foreach([['y' => 48, 'path' => 'M238 128 C 420 128, 460 48, 596 48', 'challanY' => 66], ['y' => 160, 'path' => 'M238 170 L 596 160', 'challanY' => 152], ['y' => 272, 'path' => 'M238 192 C 420 192, 460 272, 596 272', 'challanY' => 258]] as $arrow)
    <g class="text-gray-400 dark:text-gray-500">
        <path d="{{ $arrow['path'] }}" fill="none" stroke="currentColor" stroke-width="2" marker-end="url(#gm-arrow)" />
        <text x="420" y="{{ $arrow['challanY'] }}" text-anchor="middle" class="fill-current text-[11px]" font-weight="600">challan in a new tab</text>
    </g>
    @endforeach

    {{-- the piece's own tag --}}
    <g class="text-amber-600 dark:text-amber-400">
        <rect x="270" y="92" width="132" height="26" rx="13" class="fill-amber-50 dark:fill-transparent" stroke="currentColor" stroke-width="1.5" />
        <text x="336" y="109" text-anchor="middle" class="fill-current text-[11px]" font-weight="600">25-00001 · one barcode</text>
    </g>

    <text x="28" y="306" class="fill-current text-[11px] {{ $soft }}">A piece can live in one branch at a time. In transit it is reserved — it cannot be sold twice.</text>
</svg>
