{{-- Button primitive (docs/22 §3.2): primary/secondary/ghost/danger/icon
     × sm/md, loading + disabled states. Rounded-md controls per §3.1.
     wire:click etc. flow through via attribute merging. --}}
@props([
    'variant' => 'primary',
    'size' => 'md',
    'type' => 'button',
    'loading' => false,
    'disabled' => false,
])

@php
    $base = 'inline-flex items-center justify-center gap-2 rounded-md text-sm font-medium
        transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2
        disabled:opacity-50 disabled:pointer-events-none dark:focus-visible:ring-offset-gray-900';
    $variants = [
        'primary'   => 'bg-brand-600 hover:bg-brand-700 text-white focus-visible:ring-brand-500',
        'secondary' => 'border border-border bg-surface text-gray-700 hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-gray-800 focus-visible:ring-brand-500',
        'ghost'     => 'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-800 focus-visible:ring-brand-500',
        'danger'    => 'bg-red-600 hover:bg-red-700 text-white focus-visible:ring-red-500',
        'icon'      => 'text-gray-500 hover:bg-gray-100 hover:text-gray-700 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-gray-200 focus-visible:ring-brand-500',
    ];
    $sizes = [
        'sm'   => 'px-2.5 py-1.5 text-xs',
        'md'   => 'px-4 py-2',
        'icon' => 'size-8',
    ];
    $classes = trim($base.' '.($variants[$variant] ?? $variants['primary']).' '.($sizes[$size] ?? $sizes['md']));
@endphp

<button
    {{ $attributes->merge(['type' => $type, 'class' => $classes]) }}
    @if($disabled || $loading) disabled @endif
>
    @if($loading)
        <svg class="size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z" />
        </svg>
    @endif
    {{ $slot }}
</button>
