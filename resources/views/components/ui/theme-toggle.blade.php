{{-- Dark-mode toggle (docs/22 §3.2). Pure class flip on <html> plus a
     localStorage write; the pre-paint bootstrap script in the layout
     head restores the preference on reload. Icon swap is CSS-driven,
     so no Alpine state is needed here. --}}
<button
    type="button"
    x-data
    @click="
        const el = document.documentElement;
        const dark = el.classList.toggle('dark');
        try { localStorage.setItem('theme', dark ? 'dark' : 'light'); } catch (e) {}
    "
    class="inline-flex size-10 items-center justify-center rounded-md text-gray-500 hover:bg-gray-100 hover:text-gray-700 dark:text-gray-400 dark:hover:bg-gray-800 dark:hover:text-gray-200"
    aria-label="{{ __('Toggle theme') }}"
    title="{{ __('Toggle theme') }}"
>
    <x-ui.icon name="sun" class="size-5 dark:hidden" />
    <x-ui.icon name="moon" class="hidden size-5 dark:block" />
</button>
