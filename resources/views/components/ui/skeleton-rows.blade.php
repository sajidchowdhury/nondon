{{-- Loading skeleton rows (docs/22 §3.2): pulse placeholders shown via
     wire:loading on list pages. --}}
@props(['rows' => 3, 'cols' => 4])

<tbody wire:loading.delay aria-hidden="true">
    @for($i = 0; $i < (int) $rows; $i++)
        <tr>
            @for($j = 0; $j < (int) $cols; $j++)
                <td class="px-4 py-3">
                    <div class="h-3.5 animate-pulse rounded bg-gray-200 dark:bg-gray-700 {{ $j === 0 ? 'w-3/4' : 'w-1/2' }}"></div>
                </td>
            @endfor
        </tr>
    @endfor
</tbody>
