{{-- Toast host (docs/22 §2.3). Listens for Livewire `dispatch('toast')`
     events on the window and stacks toasts bottom-right. Session flash
     messages stay as the server-rendered banners inside <main>; this
     host is additive and fires only from dispatched events. --}}
<div
    x-data="{ toasts: [] }"
    @toast.window="
        const d = $event.detail ?? {};
        toasts.push({ id: Date.now() + Math.random(), type: d.type ?? 'info', message: d.message ?? '' });
        setTimeout(() => { toasts = toasts.slice(1); }, 4500);
    "
    class="pointer-events-none fixed bottom-4 right-4 z-50 flex w-80 max-w-[calc(100vw-2rem)] flex-col gap-2"
    aria-live="polite"
>
    <template x-for="t in toasts" :key="t.id">
        <div
            class="pointer-events-auto rounded-lg border border-border bg-surface p-3 shadow-lg"
            :class="t.type === 'success' ? 'border-success/30' : (t.type === 'error' ? 'border-danger/30' : '')"
            role="status"
        >
            <p
                class="text-sm"
                :class="t.type === 'success' ? 'text-success' : (t.type === 'error' ? 'text-danger' : 'text-gray-700 dark:text-gray-300')"
                x-text="t.message"
            ></p>
        </div>
    </template>
</div>
