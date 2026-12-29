{{-- The Shop Guide's sixty-second journey: where a dress comes from, where
     the money goes, what the shop remembers. A snap-scrolling ribbon on
     small screens, a row on wide ones. --}}
@props(['stops' => [], 'stepLabel' => 'Step :n', 'readLabel' => 'Read the chapter', 'lang' => 'bn'])

@php
    $tones = ['bg-brand-600', 'bg-emerald-600', 'bg-amber-500', 'bg-red-600'];
@endphp

<div class="flex gap-4 overflow-x-auto pb-2 snap-x" role="list">
    @foreach($stops as $i => $stop)
    <a href="{{ route('guide.show', $stop['slug']) }}" wire:navigate role="listitem"
       class="group w-60 shrink-0 snap-start rounded-lg border border-border bg-surface p-4 shadow-xs transition hover:border-brand-400 hover:shadow-md">
        <div class="flex items-center gap-3">
            <span class="flex size-10 shrink-0 items-center justify-center rounded-lg {{ $tones[$i % 4] }} text-white shadow-sm transition group-hover:scale-105" aria-hidden="true">
                <x-ui.icon :name="$stop['icon']" class="size-5" />
            </span>
            <div>
                <p class="text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500">{{ str_replace(':n', \App\Shared\Guide\GuideBook::num((string) ($i + 1), $lang), $stepLabel) }}</p>
                <p class="text-sm font-semibold text-gray-900 dark:text-white">{{ $stop['title'] }}</p>
            </div>
        </div>
        <p class="mt-2 text-xs leading-relaxed text-gray-600 dark:text-gray-400">{{ $stop['text'] }}</p>
        <p class="mt-2 inline-flex items-center gap-1 text-xs font-medium text-brand-600 dark:text-brand-400">{{ $readLabel }} <x-ui.icon name="arrow-right" class="size-3.5 transition group-hover:translate-x-0.5" /></p>
    </a>
    @endforeach
</div>
