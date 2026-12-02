{{-- Label primitive (docs/22 §3.2). --}}
@props(['for' => null])

<label
    @if($for) for="{{ $for }}" @endif
    {{ $attributes->merge(['class' => 'block text-sm font-medium text-gray-700 dark:text-gray-300']) }}
>
    {{ $slot }}
</label>
