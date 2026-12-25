{{-- Branch/role context chip (docs/22 §3.3 topbar). Replaces the old
     indigo badge — brand tokens per the no-indigo rule (§3.1). For
     multi-role users the chip links to the existing role.select screen. --}}
{{-- Scope G: hidden below sm — at 360 px the topbar's fixed-width
     items squeeze the chip to a one-letter ellipsis; role context
     stays reachable via the user dropdown (Switch Role) and the
     dashboard's Active Role card. --}}
@php
    $user = auth()->user();
    $role = $user?->activeRole;
    $multi = ($user?->roles->count() ?? 0) > 1;
    $classes = 'hidden sm:inline-flex max-w-[9rem] items-center gap-1.5 overflow-hidden rounded-full bg-brand-50 px-2.5 py-0.5 text-xs font-medium text-brand-800 ring-1 ring-inset ring-brand-600/20 hover:bg-brand-100 sm:max-w-none dark:bg-brand-900/40 dark:text-brand-200 dark:ring-brand-400/30 dark:hover:bg-brand-900/60';
@endphp
@if($role)
    @if($multi)
        <a href="{{ route('role.select') }}" title="{{ __('Switch Role') }}" class="{{ $classes }}">
            <span class="truncate">{{ $role->display_name ?? $role->name }}</span>
        </a>
    @else
        <span class="{{ $classes }}">
            <span class="truncate">{{ $role->display_name ?? $role->name }}</span>
        </span>
    @endif
@endif
