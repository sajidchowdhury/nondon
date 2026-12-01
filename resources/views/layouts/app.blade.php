<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name', 'Nondon') }} @yield('title')</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
    {{-- Flux appearance: applies the `.dark` class from the stored/system
         preference before first paint; the topbar toggle drives it via
         window.Flux.applyAppearance() (docs/22 §3.3, dark mode from Phase 1). --}}
    @fluxAppearance
</head>
<body class="h-full bg-gray-100 dark:bg-gray-900">
    <div class="app-shell">

        {{-- ==========================================================
             Application sidebar (docs/22 §3.3 — F-01 fix)

             Every item keeps its EXACT existing @can / hasRole gate,
             copied verbatim from the flat navbar this shell replaces.
             The permission logic is never weakened; UI hides remain
             additive to server-side policy enforcement (docs/22 §6.3).

             The group-level @if(...) booleans below are COSMETIC ONLY:
             they are unions (supersets) of the item gates inside each
             group, so a heading never renders above an empty group.
             The item gates themselves are untouched.
             ========================================================== --}}
        @if(auth()->check())
        @php
            $__user = auth()->user();

            // Cosmetic group-visibility unions (supersets of the gates below).
            $__groupSales = $__user?->can('create', \App\Modules\Sales\Models\SaleInvoice::class)
                || $__user?->can('viewAny', \App\Modules\Online\Models\OnlineOrder::class)
                || $__user?->can('viewAny', \App\Modules\Courier\Models\CourierSettlement::class);
            $__groupReturns = $__user?->can('viewAny', \App\Modules\Returns\Models\SalesReturn::class)
                || $__user?->hasRole('main_branch_admin')
                || $__user?->is_online_channel
                || $__user?->hasRole('branch_supervisor');
            $__groupCatalog = $__user?->can('viewAny', \App\Modules\Catalog\Models\Product::class)
                || $__user?->can('viewAny', \App\Modules\Inventory\Models\Garment::class);
            $__groupPurchasing = $__user?->can('viewAny', \App\Modules\Purchasing\Models\Supplier::class)
                || $__user?->can('viewAny', \App\Modules\Purchasing\Models\Purchase::class)
                || $__user?->can('view-goods-receipts')
                || $__user?->can('print-labels');
            $__groupOperations = $__user?->can('viewAny', \App\Modules\Transfers\Models\TransferRequest::class)
                || $__user?->can('viewAny', \App\Modules\DamagedStock\Models\DamageReport::class);
            $__groupPeople = $__user?->can('create', \App\Modules\Customers\Models\Customer::class)
                || $__user?->can('viewAny', \App\Modules\Identity\Models\User::class);
            $__groupOrganization = $__user?->can('viewAny', \App\Modules\Organization\Models\Branch::class)
                || $__user?->can('viewAny', \App\Modules\Organization\Models\FiscalYear::class);
            $__groupSystem = $__user?->can('assignRoles', \App\Modules\Identity\Models\User::class)
                || $__user?->hasRole(['main_branch_admin', 'branch_supervisor', 'online_supervisor'])
                || $__user?->can('manage-printer-settings');
        @endphp

        <flux:sidebar sticky collapsible="mobile" class="border-e border-gray-200 bg-gray-50 dark:border-gray-700 dark:bg-gray-900">
            <flux:sidebar.header>
                <a href="{{ route('dashboard') }}" wire:navigate class="flex items-center gap-2 px-2 py-1">
                    <span class="grid size-8 place-items-center rounded-lg bg-brand-600 text-white">
                        <flux:icon.cube-transparent class="size-5" />
                    </span>
                    <span class="text-lg font-semibold tracking-tight text-gray-900 dark:text-white">
                        {{ config('app.name', 'Nondon') }}
                    </span>
                </a>
                <flux:sidebar.collapse class="lg:hidden" />
            </flux:sidebar.header>

            <flux:sidebar.nav class="scrollbar-thin">
                <flux:sidebar.group :heading="__('Overview')" class="grid">
                    <flux:sidebar.item icon="home" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>
                        {{ __('Dashboard') }}
                    </flux:sidebar.item>
                </flux:sidebar.group>

                @if($__groupSales)
                <flux:sidebar.group :heading="__('Sales')" class="grid">
                    @can('create', \App\Modules\Sales\Models\SaleInvoice::class)
                    <flux:sidebar.item icon="shopping-bag" :href="route('pos.index')" :current="request()->routeIs('pos.*')" wire:navigate>
                        {{ __('POS') }}
                    </flux:sidebar.item>
                    @endcan
                    @can('viewAny', \App\Modules\Online\Models\OnlineOrder::class)
                    <flux:sidebar.item icon="shopping-cart" :href="route('online.orders.index')" :current="request()->routeIs('online.*')" wire:navigate>
                        {{ __('Online Orders') }}
                    </flux:sidebar.item>
                    @endcan
                    @can('viewAny', \App\Modules\Courier\Models\CourierSettlement::class)
                    <flux:sidebar.item icon="truck" :href="route('courier.settlements.index')" :current="request()->routeIs('courier.*')" wire:navigate>
                        {{ __('Courier Settlements') }}
                    </flux:sidebar.item>
                    @endcan
                </flux:sidebar.group>
                @endif

                @if($__groupReturns)
                <flux:sidebar.group :heading="__('Returns')" class="grid">
                    @can('viewAny', \App\Modules\Returns\Models\SalesReturn::class)
                    <flux:sidebar.item icon="receipt-refund" :href="route('returns.index')" :current="request()->routeIs('returns.*') && ! request()->routeIs('returns.online.*')" wire:navigate>
                        {{ __('Returns') }}
                    </flux:sidebar.item>
                    @endcan
                    {{-- Session 5.7: the dedicated WF-11 list (the recorded
                         nav decision — /returns/online, not a filter on the
                         physical list: the online list carries the path
                         badge, the refund-held state and the Path B
                         original-branch scoping). Visible to the WF-11
                         participants per docs/05 §4.1: admin, the online
                         roles, and the branch supervisor (the Path B refund
                         processor); the salesperson has no online-return
                         participation in the matrix (the route itself stays
                         viewAny-gated, data-scoped by the policy). --}}
                    @if(auth()->user()?->hasRole('main_branch_admin')
                        || auth()->user()?->is_online_channel
                        || auth()->user()?->hasRole('branch_supervisor'))
                    <flux:sidebar.item icon="receipt-percent" :href="route('returns.online.index')" :current="request()->routeIs('returns.online.*')" wire:navigate>
                        {{ __('Online Returns') }}
                    </flux:sidebar.item>
                    @endif
                </flux:sidebar.group>
                @endif

                @if($__groupCatalog)
                <flux:sidebar.group :heading="__('Catalog & Stock')" class="grid">
                    @can('viewAny', \App\Modules\Catalog\Models\Product::class)
                    <flux:sidebar.item icon="rectangle-stack" :href="route('products.index')" :current="request()->routeIs('products.*')" wire:navigate>
                        {{ __('Products') }}
                    </flux:sidebar.item>
                    @endcan
                    @can('viewAny', \App\Modules\Inventory\Models\Garment::class)
                    <flux:sidebar.item icon="tag" :href="route('garments.index')" :current="request()->routeIs('garments.*')" wire:navigate>
                        {{ __('Garments') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="archive-box" :href="route('stock.availability')" :current="request()->routeIs('stock.availability') || request()->routeIs('stock.overview') || request()->routeIs('stock.reservations')" wire:navigate>
                        {{ __('Stock') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="building-office-2" :href="route('stock.cross-branch')" :current="request()->routeIs('stock.cross-branch')" wire:navigate>
                        {{ __('All-Branch Stock') }}
                    </flux:sidebar.item>
                    @endcan
                </flux:sidebar.group>
                @endif

                @if($__groupPurchasing)
                <flux:sidebar.group :heading="__('Purchasing')" class="grid">
                    @can('viewAny', \App\Modules\Purchasing\Models\Supplier::class)
                    <flux:sidebar.item icon="building-storefront" :href="route('suppliers.index')" :current="request()->routeIs('suppliers.*')" wire:navigate>
                        {{ __('Suppliers') }}
                    </flux:sidebar.item>
                    @endcan
                    @can('viewAny', \App\Modules\Purchasing\Models\Purchase::class)
                    <flux:sidebar.item icon="clipboard-document-list" :href="route('purchases.index')" :current="request()->routeIs('purchases.*')" wire:navigate>
                        {{ __('Purchases') }}
                    </flux:sidebar.item>
                    @endcan
                    @can('view-goods-receipts')
                    <flux:sidebar.item icon="inbox-arrow-down" :href="route('goods-receipts.index')" :current="request()->routeIs('goods-receipts.*')" wire:navigate>
                        {{ __('Goods Receipts') }}
                    </flux:sidebar.item>
                    @endcan
                    @can('print-labels')
                    <flux:sidebar.item icon="printer" :href="route('labels.print')" :current="request()->routeIs('labels.*')" wire:navigate>
                        {{ __('Print Labels') }}
                    </flux:sidebar.item>
                    @endcan
                </flux:sidebar.group>
                @endif

                @if($__groupOperations)
                <flux:sidebar.group :heading="__('Operations')" class="grid">
                    @can('viewAny', \App\Modules\Transfers\Models\TransferRequest::class)
                    <flux:sidebar.item icon="arrows-right-left" :href="route('transfers.index')" :current="request()->routeIs('transfers.*')" wire:navigate>
                        {{ __('Transfers') }}
                    </flux:sidebar.item>
                    @endcan
                    {{-- Session 5.8: the WF-12 damage surfaces. Every damage.*
                         token holder (all five roles hold damage.report) gets
                         the Damage link — the list carries the per-role surface
                         buttons (report for everyone; Inspection Board +
                         Disposition Console for the damage.disposition holders;
                         the blocked-garment browser links from the list header). --}}
                    @can('viewAny', \App\Modules\DamagedStock\Models\DamageReport::class)
                    <flux:sidebar.item icon="exclamation-triangle" :href="route('damage-reports.index')" :current="request()->routeIs('damage-reports.*')" wire:navigate>
                        {{ __('Damage') }}
                    </flux:sidebar.item>
                    @endcan
                </flux:sidebar.group>
                @endif

                @if($__groupPeople)
                <flux:sidebar.group :heading="__('People')" class="grid">
                    @can('create', \App\Modules\Customers\Models\Customer::class)
                    <flux:sidebar.item icon="user-group" :href="route('customers.index')" :current="request()->routeIs('customers.*')" wire:navigate>
                        {{ __('Customers') }}
                    </flux:sidebar.item>
                    @endcan
                    @can('viewAny', \App\Modules\Identity\Models\User::class)
                    <flux:sidebar.item icon="users" :href="route('users.index')" :current="request()->routeIs('users.*')" wire:navigate>
                        {{ __('Users') }}
                    </flux:sidebar.item>
                    @endcan
                </flux:sidebar.group>
                @endif

                @if($__groupOrganization)
                <flux:sidebar.group :heading="__('Organization')" class="grid">
                    @can('viewAny', \App\Modules\Organization\Models\Branch::class)
                    <flux:sidebar.item icon="building-office" :href="route('branches.index')" :current="request()->routeIs('branches.*')" wire:navigate>
                        {{ __('Branches') }}
                    </flux:sidebar.item>
                    @endcan
                    @can('viewAny', \App\Modules\Organization\Models\FiscalYear::class)
                    <flux:sidebar.item icon="calendar-days" :href="route('fiscal-years.index')" :current="request()->routeIs('fiscal-years.*')" wire:navigate>
                        {{ __('Fiscal Years') }}
                    </flux:sidebar.item>
                    @endcan
                </flux:sidebar.group>
                @endif

                @if($__groupSystem)
                <flux:sidebar.group :heading="__('System')" class="grid">
                    @can('assignRoles', \App\Modules\Identity\Models\User::class)
                    <flux:sidebar.item icon="shield-check" :href="route('roles.matrix')" :current="request()->routeIs('roles.*')" wire:navigate>
                        {{ __('Permissions') }}
                    </flux:sidebar.item>
                    @endcan
                    @if(auth()->user()?->hasRole(['main_branch_admin', 'branch_supervisor', 'online_supervisor']))
                    <flux:sidebar.item icon="queue-list" :href="route('audit.index')" :current="request()->routeIs('audit.*')" wire:navigate>
                        {{ __('Audit Log') }}
                    </flux:sidebar.item>
                    @endif
                    @can('manage-printer-settings')
                    <flux:sidebar.item icon="cog-6-tooth" :href="route('settings.printers')" :current="request()->routeIs('settings.printers')" wire:navigate>
                        {{ __('Printer Settings') }}
                    </flux:sidebar.item>
                    @endcan
                </flux:sidebar.group>
                @endif
            </flux:sidebar.nav>

            <flux:spacer />
        </flux:sidebar>
        @endif

        {{-- ==========================================================
             Topbar — mobile drawer toggle, breadcrumbs (F-09, shell-only),
             dark-mode toggle (F-07), branch/role context, user dropdown
             with POST /logout (F-08 fix — the wire:click="logout" coupling
             to every full-page component's logout() method is removed).
             ========================================================== --}}
        <flux:header class="border-b border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-3" inset="left" />

            <x-app.breadcrumbs class="hidden md:block" />

            <flux:spacer />

            @if(auth()->check())
                @if(auth()->user()?->assignedBranch)
                <span class="hidden items-center gap-1.5 text-sm text-gray-500 dark:text-gray-400 lg:flex">
                    <flux:icon.building-office class="size-4 text-gray-400 dark:text-gray-500" />
                    {{ auth()->user()->assignedBranch->name }}
                    @if(auth()->user()->assignedBranch->code)
                    <span class="text-xs text-gray-400 dark:text-gray-500">({{ auth()->user()->assignedBranch->code }})</span>
                    @endif
                </span>
                @endif

                <x-app.dark-toggle class="me-1" />

                @if(auth()->user()?->activeRole)
                <flux:badge color="green" size="sm" class="hidden sm:inline-flex">
                    {{ auth()->user()->activeRole->display_name ?? auth()->user()->activeRole->name }}
                </flux:badge>
                @endif

                <flux:dropdown position="bottom" align="end">
                    @php
                        $__display = auth()->user()?->display_name ?? '';
                        $__initials = collect(preg_split('/\s+/', trim($__display)) ?: [])
                            ->filter()
                            ->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))
                            ->take(2)
                            ->implode('');
                    @endphp
                    <flux:profile :initials="$__initials" :name="$__display" />

                    <flux:menu>
                        <div class="px-3 py-2">
                            <p class="text-sm font-medium text-gray-900 dark:text-white">{{ auth()->user()?->display_name }}</p>
                            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                {{ auth()->user()?->activeRole?->display_name ?? auth()->user()?->activeRole?->name }}
                            </p>
                        </div>

                        <flux:menu.separator />

                        @if(auth()->user()?->roles->count() > 1)
                        <flux:menu.item :href="route('role.select')" icon="arrows-right-left" wire:navigate>
                            {{ __('Switch Role') }}
                        </flux:menu.item>
                        @endif

                        <flux:menu.item :href="route('password.change')" icon="lock-closed" wire:navigate>
                            {{ __('Change Password') }}
                        </flux:menu.item>

                        <flux:menu.separator />

                        {{-- F-08 fix: logout is the named POST /logout route in
                             a plain form — no longer a wire:click on the layout
                             (which forced every full-page component to implement
                             a logout() method). The endpoint is unchanged. --}}
                        <form method="POST" action="{{ route('logout') }}" class="w-full">
                            @csrf
                            <flux:menu.item
                                as="button"
                                type="submit"
                                icon="arrow-right-start-on-rectangle"
                                class="w-full cursor-pointer"
                                data-test="logout-button"
                            >
                                {{ __('Logout') }}
                            </flux:menu.item>
                        </form>
                    </flux:menu>
                </flux:dropdown>
            @endif
        </flux:header>

        {{-- Main content --}}
        <flux:main :container="true">
            {{-- Flash messages (session-driven, unchanged behavior) --}}
            @if(session('success'))
            <div class="mb-4 rounded-lg border border-green-200 bg-green-50 p-4 dark:border-green-800 dark:bg-green-950/50" x-data x-on:click="$el.remove()" role="status">
                <p class="text-sm font-medium text-green-800 dark:text-green-200">{{ session('success') }}</p>
            </div>
            @endif

            @if(session('error'))
            <div class="mb-4 rounded-lg border border-red-200 bg-red-50 p-4 dark:border-red-800 dark:bg-red-950/50" x-data x-on:click="$el.remove()" role="alert">
                <p class="text-sm font-medium text-red-800 dark:text-red-200">{{ session('error') }}</p>
            </div>
            @endif

            {{ $slot }}
        </flux:main>

        {{-- Footer — unchanged content; grid area keeps it sticky-bottom on
             short pages and pushed down naturally on long ones. --}}
        <footer class="border-t border-gray-200 bg-white px-4 py-4 text-center text-sm text-gray-500 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400 [grid-area:footer]">
            {{ config('app.name', 'Nondon') }} ERP &copy; {{ date('Y') }}
        </footer>
    </div>

    {{-- Toast host — survives wire:navigate via @persist (F-06 groundwork:
         Livewire dispatch()->toasts land here from Phase 2 onward). --}}
    @persist('toast')
        <flux:toast.group>
            <flux:toast />
        </flux:toast.group>
    @endpersist

    @livewireScripts
    @fluxScripts
</body>
</html>
