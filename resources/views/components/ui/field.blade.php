{{-- Field wrapper (docs/22 §3.2): label + control + hint + first error
     for a field name. Pass `name` when the input's error should render
     here (works for both classic POST errors and Livewire state paths). --}}
@props(['label' => null, 'name' => null, 'hint' => null])

<div {{ $attributes }}>
    @if($label)
        <x-ui.label :for="$name">{{ $label }}</x-ui.label>
    @endif
    {{ $slot }}
    @if($hint)
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $hint }}</p>
    @endif
    @if($name && $errors->has($name))
        <x-ui.error :message="$errors->first($name)" />
    @endif
</div>
