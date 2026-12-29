<div class="space-y-6">
    {{-- The Shop Guide banner (2026-12-29) — the Main Branch Admin's only
         (Gate::view-guide): the in-app documentation of the whole workflow. --}}
    @can('view-guide')
    <a href="{{ route('guide.index') }}" wire:navigate
       class="group block overflow-hidden rounded-lg border border-border bg-surface shadow-xs transition hover:border-brand-400 hover:shadow-md">
        <div class="flex flex-col gap-4 p-6 sm:flex-row sm:items-center">
            <span class="flex size-12 shrink-0 items-center justify-center rounded-xl bg-brand-600 text-xl text-white shadow-sm transition group-hover:scale-105" aria-hidden="true">
                <x-ui.icon name="book-open" class="size-6" />
            </span>
            <div class="min-w-0 flex-1">
                <p class="flex flex-wrap items-center gap-2">
                    <span class="text-base font-semibold text-gray-900 dark:text-white">{{ __('The Shop Guide — your whole workflow, explained') }}</span>
                    <x-ui.badge variant="emerald">{{ __('New') }}</x-ui.badge>
                </p>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                    {{ __('Nine short chapters with pictures instead of jargon: products, the counter, buying and moving stock, online, returns, the fiscal year, the cash day, and your team. About 20 minutes for the whole tour.') }}
                    <span class="mt-1 block">নয়টা ছোট অধ্যায়, ছবি আর সহজ বাংলায়: প্রোডাক্ট, কাউন্টার, কেনাকাটা-পাঠানো, অনলাইন, রিটার্ন, ফিস্কাল ইয়ার, টাকার হিসাব আর টিম — পুরো ট্যুরে প্রায় ২০ মিনিট।</span>
                </p>
            </div>
            <span class="inline-flex shrink-0 items-center gap-1.5 rounded-md bg-brand-600 px-4 py-2 text-sm font-medium text-white shadow-sm transition group-hover:bg-brand-700">
                {{ __('Start the guide') }}
                <x-ui.icon name="arrow-right" class="size-4 transition group-hover:translate-x-0.5" />
            </span>
        </div>
    </a>
    @endcan

    {{-- Welcome message --}}
    <div class="rounded-lg border border-border bg-surface p-6 shadow-xs">
        <h2 class="text-2xl font-bold text-gray-900 dark:text-white">
            {{ __('Welcome, :name', ['name' => $this->user?->display_name]) }}
        </h2>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            {{ __('You are signed in to the Nondon ERP system.') }}
        </p>
    </div>

    {{-- Current session info — real component data only (user / activeRole /
         assignedBranch). Gate conditions below are copied verbatim from the
         sidebar groups in layouts/app.blade.php — no new permission semantics. --}}
    <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
        <x-ui.card title="{{ __('Active Role') }}">
            <p class="text-lg font-semibold text-gray-900 dark:text-white">
                {{ $this->activeRole?->display_name ?? $this->activeRole?->name ?? __('No active role') }}
            </p>
            @if($this->user?->roles->count() > 1)
                <a href="{{ route('role.select') }}" class="mt-2 inline-block text-sm font-medium text-brand-600 hover:text-brand-700 dark:text-brand-400 dark:hover:text-brand-300">
                    {{ __('Switch role') }} &rarr;
                </a>
            @endif
        </x-ui.card>

        <x-ui.card title="{{ __('Assigned Branch') }}">
            <p class="text-lg font-semibold text-gray-900 dark:text-white">
                {{ $this->assignedBranch?->name ?? __('No branch assigned') }}
            </p>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ $this->assignedBranch?->code }}
            </p>
        </x-ui.card>

        <x-ui.card title="{{ __('Account Status') }}">
            <p class="text-lg font-semibold text-gray-900 dark:text-white">
                {{ $this->user?->is_active ? __('Active') : __('Inactive') }}
            </p>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                {{ __('Last login') }}: {{ $this->user?->last_login_at?->format('M d, Y H:i') ?? __('N/A') }}
            </p>
        </x-ui.card>
    </div>

    {{-- Quick actions — every tile gated with the identical condition the
         sidebar uses for the same destination (layouts/app.blade.php). --}}
    <section aria-labelledby="quick-actions-heading">
        <h2 id="quick-actions-heading" class="mb-3 text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
            {{ __('Quick actions') }}
        </h2>
        @php($quickActionCount = 0)
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
            @can('create', \App\Modules\Sales\Models\SaleInvoice::class)
                @php($quickActionCount++)
                <a href="{{ route('pos.index') }}" class="flex items-center gap-3 rounded-lg border border-border bg-surface p-4 shadow-xs transition-colors hover:border-brand-500 hover:bg-brand-50/50 dark:hover:border-brand-500 dark:hover:bg-brand-900/20">
                    <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-700 dark:bg-brand-900/40 dark:text-brand-200" aria-hidden="true">
                        <x-ui.icon name="shopping-cart" class="size-5" />
                    </span>
                    <span class="text-sm font-medium text-gray-900 dark:text-white">{{ __('POS') }}</span>
                </a>
            @endcan
            @can('viewAny', \App\Modules\Online\Models\OnlineOrder::class)
                @php($quickActionCount++)
                <a href="{{ route('online.orders.index') }}" class="flex items-center gap-3 rounded-lg border border-border bg-surface p-4 shadow-xs transition-colors hover:border-brand-500 hover:bg-brand-50/50 dark:hover:border-brand-500 dark:hover:bg-brand-900/20">
                    <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-700 dark:bg-brand-900/40 dark:text-brand-200" aria-hidden="true">
                        <x-ui.icon name="globe" class="size-5" />
                    </span>
                    <span class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Online Orders') }}</span>
                </a>
            @endcan
            @can('viewAny', \App\Modules\Inventory\Models\Garment::class)
                @php($quickActionCount++)
                <a href="{{ route('products.index') }}" class="flex items-center gap-3 rounded-lg border border-border bg-surface p-4 shadow-xs transition-colors hover:border-brand-500 hover:bg-brand-50/50 dark:hover:border-brand-500 dark:hover:bg-brand-900/20">
                    <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-700 dark:bg-brand-900/40 dark:text-brand-200" aria-hidden="true">
                        <x-ui.icon name="package" class="size-5" />
                    </span>
                    <span class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Products') }}</span>
                </a>
            @endcan
            @can('viewAny', \App\Modules\Inventory\Models\Garment::class)
                @php($quickActionCount++)
                <a href="{{ route('stock.availability') }}" class="flex items-center gap-3 rounded-lg border border-border bg-surface p-4 shadow-xs transition-colors hover:border-brand-500 hover:bg-brand-50/50 dark:hover:border-brand-500 dark:hover:bg-brand-900/20">
                    <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-700 dark:bg-brand-900/40 dark:text-brand-200" aria-hidden="true">
                        <x-ui.icon name="boxes" class="size-5" />
                    </span>
                    <span class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Stock') }}</span>
                </a>
            @endcan
            @can('viewAny', \App\Modules\Purchasing\Models\Purchase::class)
                @php($quickActionCount++)
                <a href="{{ route('purchases.index') }}" class="flex items-center gap-3 rounded-lg border border-border bg-surface p-4 shadow-xs transition-colors hover:border-brand-500 hover:bg-brand-50/50 dark:hover:border-brand-500 dark:hover:bg-brand-900/20">
                    <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-700 dark:bg-brand-900/40 dark:text-brand-200" aria-hidden="true">
                        <x-ui.icon name="clipboard-list" class="size-5" />
                    </span>
                    <span class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Purchases') }}</span>
                </a>
            @endcan
            @can('viewAny', \App\Modules\Transfers\Models\TransferRequest::class)
                @php($quickActionCount++)
                <a href="{{ route('transfers.index') }}" class="flex items-center gap-3 rounded-lg border border-border bg-surface p-4 shadow-xs transition-colors hover:border-brand-500 hover:bg-brand-50/50 dark:hover:border-brand-500 dark:hover:bg-brand-900/20">
                    <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-700 dark:bg-brand-900/40 dark:text-brand-200" aria-hidden="true">
                        <x-ui.icon name="arrow-right-left" class="size-5" />
                    </span>
                    <span class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Transfers') }}</span>
                </a>
            @endcan
            @can('viewAny', \App\Modules\Returns\Models\SalesReturn::class)
                @php($quickActionCount++)
                <a href="{{ route('returns.index') }}" class="flex items-center gap-3 rounded-lg border border-border bg-surface p-4 shadow-xs transition-colors hover:border-brand-500 hover:bg-brand-50/50 dark:hover:border-brand-500 dark:hover:bg-brand-900/20">
                    <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-700 dark:bg-brand-900/40 dark:text-brand-200" aria-hidden="true">
                        <x-ui.icon name="undo-2" class="size-5" />
                    </span>
                    <span class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Returns') }}</span>
                </a>
            @endcan
            @can('viewAny', \App\Modules\DamagedStock\Models\DamageReport::class)
                @php($quickActionCount++)
                <a href="{{ route('damage-reports.index') }}" class="flex items-center gap-3 rounded-lg border border-border bg-surface p-4 shadow-xs transition-colors hover:border-brand-500 hover:bg-brand-50/50 dark:hover:border-brand-500 dark:hover:bg-brand-900/20">
                    <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-700 dark:bg-brand-900/40 dark:text-brand-200" aria-hidden="true">
                        <x-ui.icon name="triangle-alert" class="size-5" />
                    </span>
                    <span class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Damage Reports') }}</span>
                </a>
            @endcan
            @can('viewAny', \App\Modules\Identity\Models\User::class)
                @php($quickActionCount++)
                <a href="{{ route('users.index') }}" class="flex items-center gap-3 rounded-lg border border-border bg-surface p-4 shadow-xs transition-colors hover:border-brand-500 hover:bg-brand-50/50 dark:hover:border-brand-500 dark:hover:bg-brand-900/20">
                    <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-700 dark:bg-brand-900/40 dark:text-brand-200" aria-hidden="true">
                        <x-ui.icon name="users" class="size-5" />
                    </span>
                    <span class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Users') }}</span>
                </a>
            @endcan
            @if(auth()->user()?->hasRole(['main_branch_admin', 'branch_supervisor', 'online_supervisor']))
                @php($quickActionCount++)
                <a href="{{ route('audit.index') }}" class="flex items-center gap-3 rounded-lg border border-border bg-surface p-4 shadow-xs transition-colors hover:border-brand-500 hover:bg-brand-50/50 dark:hover:border-brand-500 dark:hover:bg-brand-900/20">
                    <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-700 dark:bg-brand-900/40 dark:text-brand-200" aria-hidden="true">
                        <x-ui.icon name="scroll-text" class="size-5" />
                    </span>
                    <span class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Audit Log') }}</span>
                </a>
            @endif
        </div>
        @if($quickActionCount === 0)
            {{-- Honest empty state: this role has no gated destinations. --}}
            <div class="rounded-lg border border-dashed border-border bg-surface p-8 text-center">
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ __('No shortcuts available for your role.') }}
                </p>
            </div>
        @endif
    </section>
</div>
