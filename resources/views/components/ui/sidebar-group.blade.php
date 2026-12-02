{{-- Sidebar nav group (docs/22 §3.3). Title hidden in desktop rail mode
     via the aside[data-rail] .rail-hide rule in app.css. --}}
@props(['title'])

<div class="space-y-1">
    <p class="rail-hide px-2 pb-1 text-xs font-semibold uppercase tracking-wider text-gray-400 dark:text-gray-500">
        {{ $title }}
    </p>
    {{ $slot }}
</div>
