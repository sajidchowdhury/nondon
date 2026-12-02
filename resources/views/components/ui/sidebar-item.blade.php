{{-- Sidebar nav item (docs/22 §3.3). The permission gates live in the
     layout; this component only renders state. In desktop rail mode the
     label is hidden by the aside[data-rail] rule and the link centers.
     `title` provides a native tooltip for the rail. --}}
@props(['href', 'label', 'icon' => '', 'active' => false])

<a
    href="{{ $href }}"
    title="{{ $label }}"
    @if($active) aria-current="page" @endif
    class="flex items-center gap-3 rounded-md px-2 py-2 text-sm font-medium transition-colors
        {{ $active
            ? 'bg-brand-50 text-brand-700 dark:bg-brand-900/40 dark:text-brand-200'
            : 'text-gray-700 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-800 dark:hover:text-white' }}"
    :class="sidebarCollapsed ? 'lg:justify-center lg:px-0' : ''"
    {{ $attributes }}
>
    <x-ui.icon :name="$icon" class="size-5 shrink-0" />
    <span class="rail-hide truncate">{{ $label }}</span>
</a>
