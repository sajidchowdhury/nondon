@props([
    'status' => null,
    'label' => null,
    'size' => 'sm',
])

{{-- Status badge — the SINGLE SOURCE OF TRUTH for every module's status
     rendering (docs/22 §3.1 status badge mapping). Colors: gray = neutral,
     amber = awaiting action, green = healthy/done, red = problem/terminal.
     No indigo/blue anywhere (F-03). Pass `status` and optionally `label`;
     otherwise the status string is humanized. --}}

@php
$__status = trim(mb_strtolower((string) ($status ?? '')));

$__color = match (true) {
    in_array($__status, ['pending', 'awaiting', 'in_progress', 'held', 'refund_held'], true) => 'amber',
    in_array($__status, ['completed', 'approved', 'active', 'received', 'dispatched', 'paid'], true) => 'green',
    in_array($__status, ['rejected', 'cancelled', 'blocked', 'failed', 'overdue'], true) => 'red',
    default => 'zinc',
};

$__label = $label ?? str($__status)->replace('_', ' ')->title();
@endphp

<flux:badge :color="$__color" :size="$size" {{ $attributes }}>
    {{ $__label }}
</flux:badge>
