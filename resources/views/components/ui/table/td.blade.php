{{-- Table kit body cell (docs/22 §2.3). `numeric` applies tabular-nums
     (§2.4: numeric columns for all money/qty values). --}}
@props(['numeric' => false])

<td
    class="whitespace-nowrap px-4 py-2.5 text-gray-700 dark:text-gray-300 {{ $numeric ? 'text-right tabular-nums' : '' }}"
    {{ $attributes }}
>
    {{ $slot }}
</td>
