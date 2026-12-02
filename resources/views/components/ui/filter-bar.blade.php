{{-- Filter bar (docs/22 §2.3, §3.1): wrapping container for filter
     controls above tables. --}}
<div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:flex-wrap" {{ $attributes }}>
    {{ $slot }}
</div>
