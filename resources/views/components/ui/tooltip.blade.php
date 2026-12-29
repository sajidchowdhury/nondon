{{-- Tooltip (docs/22 §3.2): CSS-only hover tooltip via group/tt — no
     Alpine state, no positioning library. Best for icon affordances. --}}
@props(['text'])

<span {{ $attributes->merge(['class' => 'group/tt relative inline-flex']) }}>
    {{ $slot }}
    <span
        role="tooltip"
        class="pointer-events-none absolute -top-1 left-1/2 z-50 -translate-x-1/2 -translate-y-full whitespace-nowrap rounded-md bg-gray-900 px-2 py-1 text-xs font-medium text-white opacity-0 transition-opacity group-hover/tt:opacity-100 dark:bg-gray-700"
    >{{ $text }}</span>
</span>
