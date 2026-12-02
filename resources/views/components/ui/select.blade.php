{{-- Select primitive (docs/22 §3.2). Options come via the slot. --}}
@php
    $statePath = $attributes->whereStartsWith('wire:model')->first();
    $hasError = $statePath !== null && $errors->has($statePath);
@endphp

<select
    {{ $attributes->merge(['class' => 'input'.($hasError ? ' border-danger focus:border-danger focus:ring-danger' : '')]) }}
>
    {{ $slot }}
</select>
