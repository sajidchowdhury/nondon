{{-- Toggle primitive (docs/22 §3.2). A styled checkbox: the real input
     stays in the DOM (sr-only) so wire:model binding keeps working; the
     track reacts via peer-checked. Optional visible label via slot. --}}
<label {{ $attributes->merge(['class' => 'inline-flex cursor-pointer items-center gap-2']) }}>
    <input type="checkbox" class="peer sr-only" />
    <span
        class="relative h-5 w-9 shrink-0 rounded-full bg-gray-300 transition-colors
            peer-checked:bg-brand-600 dark:bg-gray-600
            peer-focus-visible:ring-2 peer-focus-visible:ring-brand-500 peer-focus-visible:ring-offset-2
            after:absolute after:left-0.5 after:top-0.5 after:size-4 after:rounded-full after:bg-white
            after:transition-transform peer-checked:after:translate-x-4"
        aria-hidden="true"
    ></span>
    @if($slot->isNotEmpty())
        <span class="text-sm text-gray-700 dark:text-gray-300">{{ $slot }}</span>
    @endif
</label>
