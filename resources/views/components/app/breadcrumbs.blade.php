@props(['class' => ''])

{{-- App-shell breadcrumbs (docs/22 F-09, Phase 1 shell-only scope).
     Derives the trail purely from the current route NAME — no backend
     changes, no queries. The prefix map is keyed by route-name prefixes
     (longest match first); route names are contractually stable
     (docs/22 §6.1). Unmapped routes render nothing. --}}

@php
$routeName = request()->route()?->getName() ?? '';

// Full-name and prefix matches → [label, listRoute|null]
$sections = [
    'password.force-change' => [__('Required Password Change'), null],
    'password.change'       => [__('Change Password'), null],
    'password'              => [__('Password'), null],
    'role.select'           => [__('Switch Role'), null],
    'roles.matrix'          => [__('Permissions'), null],
    'dashboard'             => [__('Dashboard'), null],
    'pos'                   => [__('POS'), null],

    'stock.availability'    => [__('Stock'), 'stock.availability'],
    'stock.overview'        => [__('Stock Overview'), 'stock.overview'],
    'stock.reservations'    => [__('Reservations'), 'stock.reservations'],
    'stock.cross-branch'    => [__('All-Branch Stock'), 'stock.cross-branch'],

    'returns.online'        => [__('Online Returns'), 'returns.online.index'],
    'returns'               => [__('Returns'), 'returns.index'],

    'damage-reports.board'   => [__('Inspection Board'), 'damage-reports.board'],
    'damage-reports.console' => [__('Disposition Console'), 'damage-reports.console'],
    'damage-reports.browser' => [__('Blocked Stock'), 'damage-reports.browser'],
    'damage-reports'         => [__('Damage'), 'damage-reports.index'],

    'customers.merge'       => [__('Merge Customers'), 'customers.merge'],
    'customers'             => [__('Customers'), 'customers.index'],
    'online.orders'         => [__('Online Orders'), 'online.orders.index'],
    'courier.settlements'   => [__('Courier Settlements'), 'courier.settlements.index'],
    'transfers'             => [__('Transfers'), 'transfers.index'],
    'suppliers'             => [__('Suppliers'), 'suppliers.index'],
    'purchases'             => [__('Purchases'), 'purchases.index'],
    'goods-receipts'        => [__('Goods Receipts'), 'goods-receipts.index'],
    'labels'                => [__('Print Labels'), 'labels.print'],
    'settings.printers'     => [__('Printer Settings'), null],
    'products'              => [__('Products'), 'products.index'],
    'garments.history'      => [__('Garment History'), null],
    'garments'              => [__('Garments'), 'garments.index'],
    'users'                 => [__('Users'), 'users.index'],
    'branches'              => [__('Branches'), 'branches.index'],
    'fiscal-years'          => [__('Fiscal Years'), 'fiscal-years.index'],
    'audit'                 => [__('Audit Log'), 'audit.index'],
];

// Action suffixes → label
$actions = [
    'create'       => __('Create'),
    'edit'         => __('Edit'),
    'show'         => __('View'),
    'receive'      => __('Receive'),
    'initiate'     => __('Initiate'),
    'history'      => __('History'),
    'lookup'       => __('Lookup'),
    'print'        => __('Print'),
    'print-sheet'  => __('Print Sheet'),
    'slip'         => __('Dispatch Slip'),
    'receipt'      => __('Receipt'),
];

$matchKey = collect(array_keys($sections))
    ->filter(fn ($key) => $routeName === $key || str_starts_with($routeName, $key.'.'))
    ->sortBy(fn ($key) => -mb_strlen($key))
    ->first();

$trail = null;
$actionLabel = null;

if ($matchKey !== null) {
    [$label, $listRoute] = $sections[$matchKey];

    // Exact match (a list/top-level page) → single crumb, no action.
    if ($routeName === $matchKey) {
        $trail = [[$label, $listRoute]];
    } else {
        $suffix = mb_substr($routeName, mb_strlen($matchKey) + 1);
        $actionLabel = $actions[$suffix] ?? str_replace('-', ' ', ucfirst(str_replace('.', ' — ', $suffix)));

        // Link the crumb to the module's list page only when it is NOT
        // the current page itself and the base route is navigable.
        $trail = [[$label, ($listRoute && $listRoute !== $routeName) ? $listRoute : null]];
    }
}
@endphp

@if($trail)
<div {{ $attributes->merge(['class' => 'min-w-0']) }} aria-label="{{ __('Breadcrumb') }}">
    <flux:breadcrumbs>
        @foreach($trail as [$label, $href])
            <flux:breadcrumbs.item :href="$href">{{ $label }}</flux:breadcrumbs.item>
        @endforeach

        @if($actionLabel)
            <flux:breadcrumbs.item>{{ $actionLabel }}</flux:breadcrumbs.item>
        @endif
    </flux:breadcrumbs>
</div>
@endif
