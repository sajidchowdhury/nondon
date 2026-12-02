{{-- Slide-over panel (docs/22 §2.3, §3.2): right-side panel with
     backdrop + transition. State lives in the CALLER's Alpine scope —
     the component reads the `open` variable that cascades down, so:
       <div x-data="{ open: false }">
         <button @click="open = true">…</button>
         <x-ui.slide-over title="…">…</x-ui.slide-over>
       </div> --}}
@props(['title' => null])

<div class="contents" x-cloak>
    <div x-show="open" x-transition.opacity class="fixed inset-0 z-40 bg-gray-950/50" @click="open = false" aria-hidden="true"></div>

    <aside
        x-show="open"
        x-transition:enter="transition ease-out duration-200"
        x-transition:enter-start="translate-x-full"
        x-transition:enter-end="translate-x-0"
        x-transition:leave="transition ease-in duration-150"
        x-transition:leave-start="translate-x-0"
        x-transition:leave-end="translate-x-full"
        @keydown.escape.window="open = false"
        class="fixed inset-y-0 right-0 z-50 flex w-full max-w-md flex-col border-l border-border bg-surface shadow-lg"
        role="dialog"
        aria-modal="true"
        :aria-label="{{ Js::from($title ?? __('Details')) }}"
    >
        <div class="flex h-16 shrink-0 items-center justify-between border-b border-border px-4">
            <h3 class="truncate text-sm font-semibold text-gray-900 dark:text-white">{{ $title ?? '' }}</h3>
            <button type="button" @click="open = false"
                class="inline-flex size-9 items-center justify-center rounded-md text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-800"
                aria-label="{{ __('Close') }}">
                <x-ui.icon name="x" class="size-5" />
            </button>
        </div>
        <div class="scrollbar-thin flex-1 overflow-y-auto p-5">
            {{ $slot }}
        </div>
    </aside>
</div>
