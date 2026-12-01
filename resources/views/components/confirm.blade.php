@props([
    'name' => 'confirm',
    'wireModel' => null,
    'title' => null,
    'icon' => 'exclamation-triangle',
    'tone' => 'danger',           // danger | warning | neutral
    'confirmLabel' => null,       // confirm button slot label (use <x-slot:confirmButton> for custom wiring)
    'cancelLabel' => null,
])

{{-- Confirmation modal (docs/22 §3.2 overlays; wired into destructive
     flows in Phase 4/5). Body slot = message. Default confirm button is a
     plain button — bind it to Livewire yourself via <x-slot:confirmButton>,
     or pass wireModel (a boolean Livewire property) to drive open/close,
     e.g. <x-confirm name="merge-customer" wireModel="confirmingMerge">… --}}

@php
$__tone = match ($tone) {
    'warning' => ['bg-amber-50 text-amber-600 dark:bg-amber-950/50 dark:text-amber-400'],
    'neutral' => ['bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300'],
    default => ['bg-red-50 text-red-600 dark:bg-red-950/50 dark:text-red-400'],
};
@endphp

<flux:modal :name="$name" @if($wireModel) wire:model="{{ $wireModel }}" @endif class="max-w-md">
    <div class="flex flex-col items-start gap-4">
        <div class="grid size-12 shrink-0 place-items-center rounded-full {{ $__tone[0] }}">
            <flux:icon :icon="$icon" variant="outline" class="size-6" />
        </div>

        <div class="min-w-0 space-y-2">
            @if($title)
                <flux:heading size="lg">{{ $title }}</flux:heading>
            @endif

            <div class="text-sm text-gray-500 dark:text-gray-400">
                {{ $slot }}
            </div>
        </div>
    </div>

    <div class="mt-6 flex justify-end gap-3">
        <flux:modal.close>
            <flux:button variant="ghost">{{ $cancelLabel ?? __('Cancel') }}</flux:button>
        </flux:modal.close>

        @isset($confirmButton)
            {{ $confirmButton }}
        @else
            <flux:button variant="danger">
                {{ $confirmLabel ?? __('Confirm') }}
            </flux:button>
        @endisset
    </div>
</flux:modal>
