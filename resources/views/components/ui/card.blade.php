{{-- Card primitive (docs/22 §3.1, §3.2): rounded-lg, border-first,
     shadow-xs, p-5 default padding. Optional title header. --}}
@props(['title' => null, 'padding' => true])

<div {{ $attributes->merge(['class' => 'rounded-lg border border-border bg-surface shadow-xs']) }}>
    @if($title)
        <div class="border-b border-border px-5 py-3">
            <h3 class="text-sm font-semibold text-gray-900 dark:text-white">{{ $title }}</h3>
        </div>
    @endif
    <div class="@if($padding) p-5 @endif">
        {{ $slot }}
    </div>
</div>
