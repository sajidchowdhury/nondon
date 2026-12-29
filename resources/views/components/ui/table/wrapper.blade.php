{{-- Table kit wrapper (docs/22 §2.3): card frame + horizontal scroll
     with the thin scrollbar on overflow. --}}
@props(['title' => null])

<div {{ $attributes->merge(['class' => 'rounded-lg border border-border bg-surface shadow-xs']) }}>
    @if($title)
        <div class="border-b border-border px-5 py-3">
            <h3 class="text-sm font-semibold text-gray-900 dark:text-white">{{ $title }}</h3>
        </div>
    @endif
    <div class="scrollbar-thin overflow-x-auto">
        {{ $slot }}
    </div>
</div>
