{{-- The Shop Guide's stock map: goods arrive at the main branch, get their
     barcode, travel with a challan, and are received at the other end.
     Hand-built SVG — every stroke uses currentColor so it follows the
     theme (light and dark) with no extra CSS; the labels follow the
     guide's language. --}}
@props(['lang' => 'bn'])

@php
    $bn = $lang !== 'en';
    $t = [
        'main' => $bn ? 'মেইন ব্রাঞ্চ' : 'Main Branch',
        'mainA' => $bn ? 'মাল আসে · কেনাকাটা' : 'goods arrive · purchase',
        'mainB' => $bn ? 'বারকোড + সিরিয়াল ছাপা হয়' : 'barcodes + serials printed',
        'receive' => $bn ? 'গ্রহণই সত্যি' : 'receive = the truth',
        'challan' => $bn ? 'চ্যালান — নতুন ট্যাবে' : 'challan in a new tab',
        'tag' => $bn ? '২৫-০০০০১ · এক বারকোড' : '25-00001 · one barcode',
        'foot' => $bn
            ? 'এক পিস এক সময়ে এক শাখায়। পথে থাকা পিস রিজার্ভড — দুবার বিক্রি হয় না।'
            : 'A piece can live in one branch at a time. In transit it is reserved — it cannot be sold twice.',
        'branches' => $bn ? ['ব্রাঞ্চ ২', 'ব্রাঞ্চ ৩', 'অনলাইন চ্যানেল'] : ['Branch 2', 'Branch 3', 'Online channel'],
    ];
@endphp

<svg viewBox="0 0 880 320" class="w-full text-gray-500 dark:text-gray-400" role="img" aria-label="{{ $bn ? 'কীভাবে মালামাল চলে: মাল আসে মেইন ব্রাঞ্চে, লেবেল পায়, চ্যালান নিয়ে যায়, অন্য শাখায় গুনে নেয়' : 'How stock moves: goods arrive at the main branch, get labels, travel by challan, and are received by the other branch' }}">
    <defs>
        <marker id="gm-arrow" markerWidth="9" markerHeight="8" refX="8" refY="4" orient="auto">
            <path d="M0,0 L9,4 L0,8 z" fill="currentColor" />
        </marker>
    </defs>

    {{-- main branch --}}
    <g class="text-brand-600 dark:text-brand-400">
        <rect x="28" y="104" width="210" height="112" rx="12" class="fill-brand-50 dark:fill-transparent" stroke="currentColor" stroke-width="2" />
        <text x="133" y="142" text-anchor="middle" class="fill-current text-[13px]" font-weight="700">{{ $t['main'] }}</text>
        <text x="133" y="164" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">{{ $t['mainA'] }}</text>
        <text x="133" y="182" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">{{ $t['mainB'] }}</text>
    </g>

    {{-- destinations --}}
    @foreach([['y' => 18], ['y' => 130], ['y' => 242]] as $i => $dest)
    <g class="text-emerald-600 dark:text-emerald-400">
        <rect x="600" y="{{ $dest['y'] }}" width="220" height="60" rx="12" class="fill-emerald-50 dark:fill-transparent" stroke="currentColor" stroke-width="2" />
        <text x="710" y="{{ $dest['y'] + 26 }}" text-anchor="middle" class="fill-current text-[13px]" font-weight="700">{{ $t['branches'][$i] }}</text>
        <text x="710" y="{{ $dest['y'] + 46 }}" text-anchor="middle" class="fill-current text-[11px]" font-weight="400">{{ $t['receive'] }}</text>
    </g>
    @endforeach

    {{-- the travel arrows --}}
    @foreach([['path' => 'M238 128 C 420 128, 460 48, 596 48', 'challanY' => 66], ['path' => 'M238 170 L 596 160', 'challanY' => 152], ['path' => 'M238 192 C 420 192, 460 272, 596 272', 'challanY' => 258]] as $arrow)
    <g class="text-gray-400 dark:text-gray-500">
        <path d="{{ $arrow['path'] }}" fill="none" stroke="currentColor" stroke-width="2" marker-end="url(#gm-arrow)" />
        <text x="420" y="{{ $arrow['challanY'] }}" text-anchor="middle" class="fill-current text-[11px]" font-weight="600">{{ $t['challan'] }}</text>
    </g>
    @endforeach

    {{-- the piece's own tag --}}
    <g class="text-amber-600 dark:text-amber-400">
        <rect x="270" y="92" width="132" height="26" rx="13" class="fill-amber-50 dark:fill-transparent" stroke="currentColor" stroke-width="1.5" />
        <text x="336" y="109" text-anchor="middle" class="fill-current text-[11px]" font-weight="600">{{ $t['tag'] }}</text>
    </g>

    <text x="28" y="306" class="fill-current text-[11px] text-gray-400 dark:text-gray-500">{{ $t['foot'] }}</text>
</svg>
