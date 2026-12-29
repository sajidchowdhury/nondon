{{-- Chart wrapper (docs/22 §2.3): card container for an ApexCharts
     target. Actual chart init lands with the Phase 2 dashboard; this
     component fixes the frame so pages can adopt it now. --}}
@props(['title' => null, 'height' => '20rem'])

<div {{ $attributes->merge(['class' => 'rounded-lg border border-border bg-surface shadow-xs']) }}>
    @if($title)
        <div class="border-b border-border px-5 py-3">
            <h3 class="text-sm font-semibold text-gray-900 dark:text-white">{{ $title }}</h3>
        </div>
    @endif
    <div class="p-5">
        <div style="height: {{ $height }}" {{ $attributes }}>
            {{ $slot }}
        </div>
    </div>
</div>
