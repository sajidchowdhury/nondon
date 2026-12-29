<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    {{-- Both files are physical files in public/ — nginx serves them without
         waking Laravel (a missing icon costs a full framework 404 render per
         new tab). --}}
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="32x32">
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <title>{{ config('app.name', 'Nondon') }} @yield('title')</title>

    {{-- Theme bootstrap (docs/22 §3.1): class-mode dark, applied pre-paint.
         Preference order: localStorage('theme'), else OS prefers-color-scheme. --}}
    <script>
        (function () {
            try {
                var t = localStorage.getItem('theme');
                if (t === 'dark' || (!t && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
                    document.documentElement.classList.add('dark');
                }
            } catch (e) {}
        })();
    </script>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @stack('styles')
    @livewireStyles
</head>
<body class="h-full font-sans antialiased bg-gray-100 text-gray-900 dark:bg-gray-900 dark:text-gray-100"
      x-data="{ sidebarOpen: false, sidebarCollapsed: $persist(false) }">
    <div class="min-h-full">

        {{-- Mobile backdrop --}}
        @if(auth()->check())
        <div x-show="sidebarOpen" x-transition.opacity x-cloak @click="sidebarOpen = false"
             class="fixed inset-0 z-30 bg-gray-950/50 lg:hidden" aria-hidden="true"></div>
        @endif

        @if(auth()->check())
        {{-- Application shell (docs/22 §3.3): collapsible sidebar + slim topbar,
             replacing the flat navbar (F-01). Every sidebar item keeps its exact
             existing @can / hasRole gate copied verbatim from the old navbar —
             the permission logic is never weakened. Sidebar state is persisted
             via Alpine $persist. --}}
        <aside
            class="fixed inset-y-0 left-0 z-40 flex w-64 flex-col border-r border-border bg-surface transition-transform duration-200 -translate-x-full lg:translate-x-0"
            {{-- Scope G: the drawer binding was MISSING — the backdrop opened
                 but the aside never slid in on <lg viewports (the shell was
                 only ever exercised at 1440). Alpine array syntax: both
                 reactive classes merge with the static ones. --}}
            :class="[
                sidebarOpen ? 'translate-x-0' : '',
                sidebarCollapsed ? 'lg:w-14' : '',
            ]"
            :data-rail="sidebarCollapsed ? '1' : null"
        >
            <div class="flex h-16 shrink-0 items-center gap-2 border-b border-border px-3">
                <span class="flex size-8 shrink-0 items-center justify-center rounded-md bg-brand-600 text-sm font-bold text-white" aria-hidden="true">N</span>
                <span class="rail-hide truncate text-lg font-bold text-gray-900 dark:text-white">{{ config('app.name', 'Nondon') }}</span>
                <button type="button" class="ml-auto inline-flex size-9 items-center justify-center rounded-md text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-800 lg:hidden"
                        @click="sidebarOpen = false" aria-label="{{ __('Close menu') }}">
                    <x-ui.icon name="x" class="size-5" />
                </button>
            </div>

            <nav class="scrollbar-thin flex-1 space-y-6 overflow-y-auto px-2 py-3" aria-label="{{ __('Main navigation') }}">
                <x-ui.sidebar-group title="{{ __('Overview') }}">
                    <x-ui.sidebar-item href="{{ route('dashboard') }}" icon="layout-dashboard" label="{{ __('Dashboard') }}" :active="request()->routeIs('dashboard')" />
                    {{-- The Shop Guide (2026-12-29): the owner's in-app documentation —
                         the Main Branch Admin's alone (Gate::view-guide). --}}
                    @can('view-guide')
                    <x-ui.sidebar-item href="{{ route('guide.index') }}" icon="book-open" label="{{ __('Shop Guide') }}" :active="request()->routeIs('guide.*')" />
                    @endcan
                </x-ui.sidebar-group>

                <x-ui.sidebar-group title="{{ __('Sales') }}">
                    @can('create', \App\Modules\Sales\Models\SaleInvoice::class)
                    <x-ui.sidebar-item href="{{ route('pos.index') }}" icon="shopping-cart" label="{{ __('POS') }}" :active="request()->routeIs('pos.*')" />
                    @endcan
                    @can('viewAny', \App\Modules\Online\Models\OnlineOrder::class)
                    <x-ui.sidebar-item href="{{ route('online.orders.index') }}" icon="globe" label="{{ __('Online Orders') }}" :active="request()->routeIs('online.*')" />
                    @endcan
                    @can('viewAny', \App\Modules\Courier\Models\CourierSettlement::class)
                    <x-ui.sidebar-item href="{{ route('courier.settlements.index') }}" icon="truck" label="{{ __('Courier Settlements') }}" :active="request()->routeIs('courier.*')" />
                    @endcan
                </x-ui.sidebar-group>

                {{-- Cash (Session 6.7): the WF-13/14/15 surfaces. Each item is
                     gated by the policy viewAny it serves — a salesperson
                     sees Handovers only, a supervisor adds Closings +
                     Accounts, the admin adds Discrepancies (§3.5). --}}
                <x-ui.sidebar-group title="{{ __('Cash') }}">
                    @can('viewAny', \App\Modules\Cash\Models\CashHandover::class)
                    <x-ui.sidebar-item href="{{ route('cash.handovers.index') }}" icon="arrow-right-left" label="{{ __('Hand over cash') }}" :active="request()->routeIs('cash.handovers.*')" />
                    @endcan
                    @can('viewAny', \App\Modules\Cash\Models\CashClosing::class)
                    <x-ui.sidebar-item href="{{ route('cash.closings.index') }}" icon="calendar-range" label="{{ __('Close the day') }}" :active="request()->routeIs('cash.closings.*')" />
                    @endcan
                    @can('resolveDiscrepancy', \App\Modules\Cash\Models\CashClosing::class)
                    <x-ui.sidebar-item href="{{ route('cash.discrepancies.index') }}" icon="triangle-alert" label="{{ __('Cash Discrepancies') }}" :active="request()->routeIs('cash.discrepancies.*')" />
                    @endcan
                    @can('viewAny', \App\Modules\Cash\Models\CashAccount::class)
                    <x-ui.sidebar-item href="{{ route('cash.accounts.index') }}" icon="scroll-text" :label="__('Cash Accounts & Ledger')" :active="request()->routeIs('cash.accounts.*')" />
                    @endcan
                    {{-- Session 6.8: the expense surfaces (expense.submit / approve holders). --}}
                    @can('viewAny', \App\Modules\Expenses\Models\Expense::class)
                    <x-ui.sidebar-item href="{{ route('expenses.index') }}" icon="package" label="{{ __('Expenses') }}" :active="request()->routeIs('expenses.*')" />
                    @endcan
                </x-ui.sidebar-group>

                <x-ui.sidebar-group title="{{ __('Returns') }}">
                    @can('viewAny', \App\Modules\Returns\Models\SalesReturn::class)
                    <x-ui.sidebar-item href="{{ route('returns.index') }}" icon="undo-2" label="{{ __('Returns') }}" :active="request()->routeIs('returns.*') && ! request()->routeIs('returns.online.*')" />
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
                    <x-ui.sidebar-item href="{{ route('returns.online.index') }}" icon="rotate-ccw" label="{{ __('Online Returns') }}" :active="request()->routeIs('returns.online.*')" />
                    @endif
                </x-ui.sidebar-group>

                <x-ui.sidebar-group :title="__('Catalog & Stock')">
                    @can('viewAny', \App\Modules\Inventory\Models\Garment::class)
                    <x-ui.sidebar-item href="{{ route('products.index') }}" icon="package" label="{{ __('Products') }}" :active="request()->routeIs('products.index') || request()->routeIs('products.create') || request()->routeIs('products.show') || request()->routeIs('products.edit')" />
                    @can('import', \App\Modules\Catalog\Models\Product::class)
                    <x-ui.sidebar-item href="{{ route('products.import') }}" icon="upload" label="{{ __('Bulk Import') }}" :active="request()->routeIs('products.import') || request()->routeIs('products.import.template')" />
                    <x-ui.sidebar-item href="{{ route('products.images') }}" icon="image" label="{{ __('Product Images') }}" :active="request()->routeIs('products.images')" />
                    @endcan
                    <x-ui.sidebar-item href="{{ route('garments.index') }}" icon="shirt" label="{{ __('Garments') }}" :active="request()->routeIs('garments.*')" />
                    <x-ui.sidebar-item href="{{ route('stock.availability') }}" icon="boxes" label="{{ __('Stock') }}" :active="request()->routeIs('stock.availability') || request()->routeIs('stock.overview') || request()->routeIs('stock.reservations')" />
                    <x-ui.sidebar-item href="{{ route('stock.cross-branch') }}" icon="warehouse" label="{{ __('All-Branch Stock') }}" :active="request()->routeIs('stock.cross-branch')" />
                    @endcan
                </x-ui.sidebar-group>

                {{-- Stock Control (Session 7.8): the WF-17/18/19/20/21 surfaces.
                     Each item is gated by the policy surface it serves — a
                     salesperson sees the Counts list only (their counting
                     sheets), a supervisor adds the Transfer Discrepancies
                     queue (the receiving branch's investigate surface), the
                     admin adds the Approvals console (inventory.adjust.approve).
                     The garment lookup's recovery/misplaced hooks live ON the
                     garment pages, not here. --}}
                <x-ui.sidebar-group title="{{ __('Stock Control') }}">
                    @can('viewAny', \App\Modules\StockCount\Models\StockCount::class)
                    <x-ui.sidebar-item href="{{ route('stock-counts.index') }}" icon="clipboard-list" label="{{ __('Stock Counts') }}" :active="request()->routeIs('stock-counts.*') && ! request()->routeIs('stock-counts.approvals')" />
                    @endcan
                    @can('approve', \App\Modules\StockCount\Models\StockCount::class)
                    <x-ui.sidebar-item href="{{ route('stock-counts.approvals') }}" icon="shield-check" label="{{ __('Stock Approvals') }}" :active="request()->routeIs('stock-counts.approvals')" />
                    @endcan
                    @can('viewAny', \App\Modules\Transfers\Models\TransferDiscrepancy::class)
                    <x-ui.sidebar-item href="{{ route('transfers.discrepancies.index') }}" icon="triangle-alert" label="{{ __('Transfer Discrepancies') }}" :active="request()->routeIs('transfers.discrepancies.*')" />
                    @endcan
                </x-ui.sidebar-group>

                <x-ui.sidebar-group title="{{ __('Purchasing') }}">
                    @can('viewAny', \App\Modules\Purchasing\Models\Supplier::class)
                    <x-ui.sidebar-item href="{{ route('suppliers.index') }}" icon="factory" label="{{ __('Suppliers') }}" :active="request()->routeIs('suppliers.*')" />
                    @endcan
                    @can('viewAny', \App\Modules\Purchasing\Models\Purchase::class)
                    <x-ui.sidebar-item href="{{ route('purchases.index') }}" icon="clipboard-list" label="{{ __('Purchases') }}" :active="request()->routeIs('purchases.*')" />
                    @endcan
                    @can('view-goods-receipts')
                    <x-ui.sidebar-item href="{{ route('goods-receipts.index') }}" icon="package-check" label="{{ __('Goods Receipts') }}" :active="request()->routeIs('goods-receipts.*')" />
                    @endcan
                    @can('print-labels')
                    <x-ui.sidebar-item href="{{ route('labels.print') }}" icon="tag" label="{{ __('Print Labels') }}" :active="request()->routeIs('labels.*')" />
                    @endcan
                </x-ui.sidebar-group>

                <x-ui.sidebar-group title="{{ __('Operations') }}">
                    @can('viewAny', \App\Modules\Transfers\Models\TransferRequest::class)
                    <x-ui.sidebar-item href="{{ route('transfers.index') }}" icon="arrow-right-left" label="{{ __('Transfers') }}" :active="request()->routeIs('transfers.*')" />
                    @endcan
                    {{-- Session 5.8: the WF-12 damage surfaces. Every damage.*
                         token holder (all five roles hold damage.report) gets
                         the Damage link — the list carries the per-role surface
                         buttons (report for everyone; Inspection Board +
                         Disposition Console for the damage.disposition holders;
                         the blocked-garment browser links from the list header). --}}
                    @can('viewAny', \App\Modules\DamagedStock\Models\DamageReport::class)
                    <x-ui.sidebar-item href="{{ route('damage-reports.index') }}" icon="triangle-alert" label="{{ __('Damage Reports') }}" :active="request()->routeIs('damage-reports.*')" />
                    @endcan
                </x-ui.sidebar-group>

                <x-ui.sidebar-group title="{{ __('People') }}">
                    @can('create', \App\Modules\Customers\Models\Customer::class)
                    <x-ui.sidebar-item href="{{ route('customers.index') }}" icon="contact" label="{{ __('Customers') }}" :active="request()->routeIs('customers.*')" />
                    @endcan
                    @can('viewAny', \App\Modules\Identity\Models\User::class)
                    <x-ui.sidebar-item href="{{ route('users.index') }}" icon="users" label="{{ __('Users') }}" :active="request()->routeIs('users.*')" />
                    @endcan
                </x-ui.sidebar-group>

                <x-ui.sidebar-group title="{{ __('Organization') }}">
                    @can('viewAny', \App\Modules\Organization\Models\Branch::class)
                    <x-ui.sidebar-item href="{{ route('branches.index') }}" icon="building-2" label="{{ __('Branches') }}" :active="request()->routeIs('branches.*')" />
                    @endcan
                    @can('viewAny', \App\Modules\Organization\Models\FiscalYear::class)
                    <x-ui.sidebar-item href="{{ route('fiscal-years.index') }}" icon="calendar-range" label="{{ __('Fiscal Years') }}" :active="request()->routeIs('fiscal-years.*')" />
                    @endcan
                </x-ui.sidebar-group>

                <x-ui.sidebar-group title="{{ __('System') }}">
                    @can('assignRoles', \App\Modules\Identity\Models\User::class)
                    <x-ui.sidebar-item href="{{ route('roles.matrix') }}" icon="shield-check" label="{{ __('Permissions') }}" :active="request()->routeIs('roles.*')" />
                    @endcan
                    @if(auth()->user()?->hasRole(['main_branch_admin', 'branch_supervisor', 'online_supervisor']))
                    <x-ui.sidebar-item href="{{ route('audit.index') }}" icon="scroll-text" label="{{ __('Audit Log') }}" :active="request()->routeIs('audit.*')" />
                    @endif
                    @can('manage-printer-settings')
                    <x-ui.sidebar-item href="{{ route('settings.printers') }}" icon="printer" label="{{ __('Printer Settings') }}" :active="request()->routeIs('settings.printers')" />
                    @endcan
                    {{-- Session 6.8: the POS payment catalog (system_settings.manage holders). --}}
                    @can('manage', \App\Modules\Sales\Models\PaymentMethod::class)
                    <x-ui.sidebar-item href="{{ route('settings.payment-methods') }}" icon="repeat" label="{{ __('Payment Methods') }}" :active="request()->routeIs('settings.payment-methods')" />
                    @endcan
                </x-ui.sidebar-group>
            </nav>

            <div class="shrink-0 border-t border-border p-2">
                <button type="button"
                        class="hidden w-full items-center gap-2 rounded-md px-2 py-1.5 text-xs font-medium text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-800 lg:flex"
                        @click="sidebarCollapsed = ! sidebarCollapsed"
                        :title="sidebarCollapsed ? '{{ __('Expand sidebar') }}' : '{{ __('Collapse sidebar') }}'"
                        aria-label="{{ __('Toggle sidebar') }}">
                    {{-- Alpine-reactive rotate lives on a PLAIN span: a colon binding on a component
                         tag is captured by Blade as a PHP expression attribute, not Alpine. --}}
                    <span class="inline-flex" :class="sidebarCollapsed ? 'rotate-180' : ''">
                        <x-ui.icon name="chevrons-left" class="size-4" />
                    </span>
                    <span class="rail-hide">{{ __('Collapse') }}</span>
                </button>
            </div>
        </aside>
        @endif

        {{-- Content column: shifts with the sidebar rail width (docs/22 §3.3);
             min-h-screen flex column keeps the footer sticky-bottom via mt-auto. --}}
        <div class="flex min-h-screen flex-col transition-[padding] duration-200 lg:pl-64"
             :class="sidebarCollapsed ? 'lg:pl-14!' : ''">

        @if(auth()->check())
        {{-- Topbar (docs/22 §3.3): mobile menu button, breadcrumb slot, global
             search slot (shell-only, §7.4), dark-mode toggle, notification
             placeholder, branch/role chip, user dropdown with the F-08 fix
             (logout via POST /logout). --}}
        {{-- gap-2 below sm: at 360 px the fixed-width topbar items (menu,
             bell, theme toggle, role chip, user menu) overflow by ~17 px
             with gap-3 — scope G measured, PR #15. --}}
        <header class="sticky top-0 z-20 flex h-16 shrink-0 items-center gap-2 border-b border-border bg-surface px-4 sm:gap-3 sm:px-6 lg:px-8">
            <button type="button" class="inline-flex size-10 items-center justify-center rounded-md text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-800 lg:hidden"
                    @click="sidebarOpen = true" aria-label="{{ __('Open menu') }}">
                <x-ui.icon name="menu" class="size-5" />
            </button>

            @hasSection('breadcrumb')
                <nav class="min-w-0 flex-1" aria-label="{{ __('Breadcrumb') }}">@yield('breadcrumb')</nav>
            @else
                <div class="min-w-0 flex-1"></div>
            @endif

            <div class="hidden items-center gap-2 rounded-md border border-border bg-gray-100 px-2.5 py-1.5 text-sm text-gray-400 dark:bg-gray-800 md:flex"
                 title="{{ __('Global search is coming soon') }}">
                <x-ui.icon name="search" class="size-4" />
                <span>{{ __('Search') }}</span>
            </div>

            <button type="button" class="relative inline-flex size-10 items-center justify-center rounded-md text-gray-500 hover:bg-gray-100 dark:text-gray-400 dark:hover:bg-gray-800"
                    title="{{ __('Notifications') }}" aria-label="{{ __('Notifications') }}">
                <x-ui.icon name="bell" class="size-5" />
                <span class="absolute right-2.5 top-2.5 size-1.5 rounded-full bg-brand-500" aria-hidden="true"></span>
            </button>

            <x-ui.theme-toggle />
            <x-ui.role-chip />
            <x-ui.user-menu />
        </header>
        @endif

        {{-- Main content --}}
        <main class="flex-1 px-4 py-4 sm:px-6 lg:px-8 lg:py-6">
            {{-- Flash messages (server-rendered; classes swept to the emerald tokens in scope H, same family as the E-swept flash banners) --}}
            @if(session('success'))
            <div class="mb-4 rounded-md bg-emerald-50 dark:bg-emerald-950/50 p-4">
                <p class="text-sm text-emerald-800 dark:text-emerald-300">{{ session('success') }}</p>
            </div>
            @endif

            @if(session('error'))
            <div class="mb-4 rounded-md bg-red-50 dark:bg-red-900 p-4">
                <p class="text-sm text-red-800 dark:text-red-200">{{ session('error') }}</p>
            </div>
            @endif

            {{ $slot }}
        </main>

        {{-- Footer: content unchanged (docs/22 §3.3); mt-auto sticky-bottom --}}
        <footer class="mt-auto border-t border-border bg-surface">
            <div class="px-4 py-4 text-center text-sm text-gray-500 dark:text-gray-400 sm:px-6 lg:px-8">
                {{ config('app.name', 'Nondon') }} ERP &copy; {{ date('Y') }}
            </div>
        </footer>
        </div>{{-- /content column --}}
    </div>

    @livewireScripts
    <x-ui.toast-host />
</body>
</html>
