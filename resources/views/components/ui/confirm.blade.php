{{-- Confirmation modal (docs/22 §2.3, §3.2). Generic event-based design:
     open it from anywhere with dispatch('confirm', { id, title, message,
     confirmText, tone }) (Livewire $this->dispatch or Alpine $dispatch), and
     listen for the affirmative with @confirm-yes.window — the event
     carries the same `id`. The destructive variant turns the confirm
     button red per §3.1. `tone` in the dispatched payload overrides the
     component-level default for that single dialog (scope E: one shared
     instance can serve both a brand-toned and a danger-toned action on
     the same page; two instances would double-open on the window event). --}}
@props(['tone' => 'danger'])

<div
    x-data="{ open: false, ctx: {} }"
    @confirm.window="
        ctx = $event.detail ?? {};
        open = true;
    "
    @keydown.escape.window="open = false"
    class="contents"
    x-cloak
>
    <div
        x-show="open"
        x-transition.opacity
        class="fixed inset-0 z-40 bg-gray-950/50"
        @click="open = false"
        aria-hidden="true"
    ></div>

    <div
        x-show="open"
        x-transition
        class="fixed inset-0 z-50 flex items-center justify-center p-4"
        role="dialog"
        aria-modal="true"
        :aria-label="ctx.title ?? {{ Js::from(__('Confirm action')) }}"
    >
        <div class="w-full max-w-sm rounded-lg border border-border bg-surface p-5 shadow-lg">
            <h3 class="text-base font-semibold text-gray-900 dark:text-white" x-text="ctx.title ?? {{ Js::from(__('Are you sure?')) }}"></h3>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-400" x-text="ctx.message ?? {{ Js::from('') }}"></p>

            <div class="mt-5 flex justify-end gap-2">
                <button type="button" @click="open = false"
                    class="inline-flex items-center justify-center rounded-md border border-border bg-surface px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-gray-800">
                    {{ __('Cancel') }}
                </button>
                <button type="button" @click="open = false; $dispatch('confirm-yes', { id: ctx.id })"
                    class="inline-flex items-center justify-center rounded-md px-4 py-2 text-sm font-medium text-white shadow-sm"
                    :class="(ctx.tone ?? {{ Js::from($tone) }}) === 'brand' ? 'bg-brand-600 hover:bg-brand-700' : 'bg-red-600 hover:bg-red-700'"
                    x-text="ctx.confirmText ?? {{ Js::from(__('Confirm')) }}">
                </button>
            </div>
        </div>
    </div>
</div>
