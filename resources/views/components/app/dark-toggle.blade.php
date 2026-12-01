@props(['class' => ''])

{{-- Dark-mode toggle (docs/22 F-07 fix — dark mode from Phase 1).
     The icon swap is pure CSS (dark:hidden), so it works under
     wire:navigate without any JS state. It drives Flux's appearance
     system (window.Flux.applyAppearance from @fluxAppearance), which
     toggles `.dark` on <html> and persists the choice to
     localStorage["flux.appearance"]. --}}

<flux:button
    variant="ghost"
    square
    icon="sun"
    class="hidden dark:inline-flex {{ $class }}"
    @click="window.Flux.applyAppearance('light')"
    :aria-label="__('Switch to light mode')"
    :title="__('Switch to light mode')"
/>
<flux:button
    variant="ghost"
    square
    icon="moon"
    class="dark:hidden {{ $class }}"
    @click="window.Flux.applyAppearance('dark')"
    :aria-label="__('Switch to dark mode')"
    :title="__('Switch to dark mode')"
/>
