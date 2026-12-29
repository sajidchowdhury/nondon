{{-- KPI card (docs/22 §2.3, §3.1): label, value, optional delta note
     and icon. Value renders tabular-nums. --}}
@props(['label', 'value', 'delta' => null, 'icon' => null, 'tone' => 'brand'])

@php
    $tones = [
        'brand'   => 'bg-brand-50 text-brand-700 dark:bg-brand-900/40 dark:text-brand-200',
        'amber'   => 'bg-amber-50 text-amber-700 dark:bg-amber-950/50 dark:text-amber-300',
        'red'     => 'bg-red-50 text-red-700 dark:bg-red-950/50 dark:text-red-300',
        'gray'    => 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-300',
    ];
@endphp

<div {{ $attributes->merge(['class' => 'rounded-lg border border-border bg-surface p-5 shadow-xs']) }}>
    <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="truncate text-sm font-medium text-gray-500 dark:text-gray-400">{{ $label }}</p>
            <p class="mt-1.5 text-2xl font-semibold tabular-nums text-gray-900 dark:text-white">{{ $value }}</p>
            @if($delta)
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $delta }}</p>
            @endif
        </div>
        @if($icon)
            <span class="flex size-10 shrink-0 items-center justify-center rounded-lg {{ $tones[$tone] ?? $tones['brand'] }}" aria-hidden="true">
                <x-ui.icon :name="$icon" class="size-5" />
            </span>
        @endif
    </div>
</div>
