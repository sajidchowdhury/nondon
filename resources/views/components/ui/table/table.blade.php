{{-- Table kit base table (docs/22 §2.3). --}}
<table {{ $attributes->merge(['class' => 'w-full min-w-full divide-y divide-border text-left text-sm']) }}>
    {{ $slot }}
</table>
