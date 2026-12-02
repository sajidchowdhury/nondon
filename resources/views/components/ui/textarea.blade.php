{{-- Textarea primitive (docs/22 §3.2). --}}
@php
    $statePath = $attributes->whereStartsWith('wire:model')->first();
    $hasError = $statePath !== null && $errors->has($statePath);
@endphp

<textarea
    {{ $attributes->merge(['class' => 'input'.($hasError ? ' border-danger focus:border-danger focus:ring-danger' : '')]) }}
>{{ $slot }}</textarea>
