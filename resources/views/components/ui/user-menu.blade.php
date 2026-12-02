{{-- User dropdown menu (docs/22 §3.3). Logout is a real POST form to
     route('logout') — the F-08 fix: the old layout's wire:click="logout"
     only worked when the page's own Livewire component happened to
     implement a logout action. --}}
<div class="relative" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.window="open = false">
    <button
        type="button"
        @click="open = ! open"
        class="flex items-center gap-1.5 rounded-md py-1.5 pl-2 pr-1.5 text-sm font-medium text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-800"
        aria-haspopup="true"
        :aria-expanded="open"
    >
        <span class="max-w-[10rem] truncate">{{ auth()->user()?->display_name }}</span>
        <x-ui.icon name="chevron-down" class="size-4 text-gray-400" />
    </button>

    <div
        x-show="open"
        x-transition:enter="transition ease-out duration-100"
        x-transition:enter-start="opacity-0 scale-95"
        x-transition:enter-end="opacity-100 scale-100"
        x-transition:leave="transition ease-in duration-75"
        x-transition:leave-start="opacity-100 scale-100"
        x-transition:leave-end="opacity-0 scale-95"
        x-cloak
        class="absolute right-0 z-30 mt-2 w-56 origin-top-right rounded-lg border border-border bg-surface py-1 shadow-lg"
        role="menu"
    >
        <div class="border-b border-border px-3 py-2">
            <p class="truncate text-sm font-medium text-gray-900 dark:text-white">{{ auth()->user()?->display_name }}</p>
            @if(auth()->user()?->activeRole)
                <p class="mt-0.5 truncate text-xs text-gray-500 dark:text-gray-400">
                    {{ auth()->user()->activeRole->display_name ?? auth()->user()->activeRole->name }}
                </p>
            @endif
        </div>

        <a
            href="{{ route('password.change') }}"
            class="flex items-center gap-2 px-3 py-2 text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-800"
            role="menuitem"
        >
            <x-ui.icon name="key-round" class="size-4 text-gray-400" />
            {{ __('Change Password') }}
        </a>

        @if(auth()->user()?->roles->count() > 1)
            <a
                href="{{ route('role.select') }}"
                class="flex items-center gap-2 px-3 py-2 text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-800"
                role="menuitem"
            >
                <x-ui.icon name="repeat" class="size-4 text-gray-400" />
                {{ __('Switch Role') }}
            </a>
        @endif

        <div class="my-1 border-t border-border"></div>

        <form method="POST" action="{{ route('logout') }}" class="contents">
            @csrf
            <button
                type="submit"
                class="flex w-full items-center gap-2 px-3 py-2 text-sm text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/50"
                role="menuitem"
            >
                <x-ui.icon name="log-out" class="size-4" />
                {{ __('Logout') }}
            </button>
        </form>
    </div>
</div>
