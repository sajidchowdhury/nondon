@props([
    'title' => null,
    'subtitle' => null,
])

{{-- Page header — consistent title block with optional trailing actions
     (docs/22 §3.2). Usage:
     <x-page-header title="Products" subtitle="…">
         <x-slot:actions>…buttons…</x-slot:actions>
     </x-page-header> --}}

<header {{ $attributes->merge(['class' => 'mb-6 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between']) }}>
    <div class="min-w-0">
        @if($title)
            <flux:heading size="lg">{{ $title }}</flux:heading>
        @else
            <flux:heading size="lg">{{ $slot }}</flux:heading>
        @endif

        @isset($subtitle)
            <flux:subheading class="mt-1">{{ $subtitle }}</flux:subheading>
        @endisset
    </div>

    @isset($actions)
        <div class="flex flex-wrap items-center gap-3 sm:shrink-0">{{ $actions }}</div>
    @endisset
</header>
