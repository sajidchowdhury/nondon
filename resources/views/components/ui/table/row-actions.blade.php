{{-- Table kit row action group (docs/22 §2.3): right-aligned flex of
     icon buttons; pair each child with wire:click / confirm on the
     caller side. --}}
<td {{ $attributes->merge(['class' => 'whitespace-nowrap px-4 py-2.5 text-right']) }}>
    <div class="inline-flex items-center justify-end gap-1">
        {{ $slot }}
    </div>
</td>
