{{-- Table kit header cell (docs/22 §2.3). Pass `sort` (a Livewire state
     path / field) to render the sortable affordance; wire the actual
     re-order action via wire:click on the caller side so the kit stays
     decoupled from any component's action name. --}}
@props(['label' => null, 'sort' => null, 'dir' => null, 'numeric' => false])

<th scope="col"
    class="whitespace-nowrap px-4 py-2.5 text-xs font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400 {{ $numeric ? 'text-right' : 'text-left' }}"
    {{ $attributes }}
>
    @if($sort)
        <span class="inline-flex items-center gap-1">
            {{ $label }}
            <span class="inline-block text-gray-400 {{ $dir ? 'text-brand-600 dark:text-brand-400' : '' }}" aria-hidden="true">
                @if($dir === 'asc')
                    <x-ui.icon name="chevrons-left" class="size-3.5 -rotate-90" />
                @elseif($dir === 'desc')
                    <x-ui.icon name="chevrons-left" class="size-3.5 rotate-90" />
                @else
                    <x-ui.icon name="chevrons-left" class="size-3.5 -rotate-90 opacity-30" />
                @endif
            </span>
        </span>
    @else
        {{ $label }}
    @endif
</th>
