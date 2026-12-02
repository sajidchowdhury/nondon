{{-- Badge primitive with the status variant mapping (docs/22 §3.1 —
     single source of truth for every module):
       gray    → draft, inactive, archived, info-neutral
       amber   → pending, awaiting, in_progress, held, refund_held
       emerald → completed, approved, active, received, dispatched, paid
       red     → rejected, cancelled, blocked, failed, overdue
     `dot` renders the leading status dot (gray+amber dot pattern for
     info-neutral attention states). --}}
@props(['variant' => 'gray', 'dot' => false])

@php
    $variants = [
        'gray'    => 'bg-gray-100 text-gray-700 ring-gray-600/20 dark:bg-gray-800 dark:text-gray-300 dark:ring-gray-500/30',
        'amber'   => 'bg-amber-50 text-amber-800 ring-amber-600/20 dark:bg-amber-950/50 dark:text-amber-300 dark:ring-amber-500/30',
        'emerald' => 'bg-emerald-50 text-emerald-800 ring-emerald-600/20 dark:bg-emerald-950/50 dark:text-emerald-300 dark:ring-emerald-500/30',
        'red'     => 'bg-red-50 text-red-800 ring-red-600/20 dark:bg-red-950/50 dark:text-red-300 dark:ring-red-500/30',
    ];
    $dots = [
        'gray'    => 'bg-gray-400',
        'amber'   => 'bg-amber-500',
        'emerald' => 'bg-emerald-500',
        'red'     => 'bg-red-500',
    ];
@endphp

<span
    class="inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset {{ $variants[$variant] ?? $variants['gray'] }}"
    {{ $attributes }}
>
    @if($dot)
        <span class="size-1.5 rounded-full {{ $dots[$variant] ?? $dots['gray'] }}" aria-hidden="true"></span>
    @endif
    {{ $slot }}
</span>
