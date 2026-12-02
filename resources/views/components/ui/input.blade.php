{{-- Input primitive (docs/22 §3.2). Renders on the .input compat shim
     (§2.2.4) so it is visually identical to today's hand-rolled inputs;
     picks up a danger border when the bound wire:model state has errors. --}}
@props(['type' => 'text'])

@php
    $statePath = $attributes->whereStartsWith('wire:model')->first();
    $hasError = $statePath !== null && $errors->has($statePath);
@endphp

<input
    type="{{ $type }}"
    {{ $attributes->merge(['class' => 'input'.($hasError ? ' border-danger focus:border-danger focus:ring-danger' : '')]) }}
/>
