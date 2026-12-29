{{-- The Shop Guide's step timeline: one numbered row per step, the WHO named
     on each. Pure markup — no JS needed, and it prints the way it renders. --}}
@props(['steps' => [], 'tone' => 'brand'])

@php
    $tones = [
        'brand'   => 'bg-brand-600',
        'emerald' => 'bg-emerald-600',
        'amber'   => 'bg-amber-500',
        'red'     => 'bg-red-600',
        'gray'    => 'bg-gray-500',
    ];
    $dot = $tones[$tone] ?? $tones['brand'];
@endphp

<ol class="relative">
    @foreach($steps as $i => $step)
    <li class="relative flex gap-4 pb-8 {{ $loop->last ? 'pb-0' : '' }}">
        @unless($loop->last)
        <span class="absolute left-[1.35rem] top-11 bottom-0 w-0.5 border-l-2 border-dashed border-border" aria-hidden="true"></span>
        @endunless
        <span class="relative z-10 flex size-11 shrink-0 items-center justify-center rounded-full {{ $dot }} text-sm font-bold text-white shadow-sm" aria-hidden="true">{{ $i + 1 }}</span>
        <div class="min-w-0 flex-1 pt-0.5">
            <div class="flex flex-wrap items-center gap-2">
                <x-ui.icon :name="$step['icon'] ?? 'circle-check'" class="size-4 text-gray-400 dark:text-gray-500" />
                <h4 class="text-sm font-semibold text-gray-900 dark:text-white">{{ $step['title'] }}</h4>
                <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-600 dark:bg-gray-800 dark:text-gray-300">{{ $step['who'] }}</span>
            </div>
            <p class="mt-1.5 text-sm leading-relaxed text-gray-600 dark:text-gray-400">{{ $step['text'] }}</p>
        </div>
    </li>
    @endforeach
</ol>
