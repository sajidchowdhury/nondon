@props([
    'icon' => 'inbox-stack',
    'title' => null,
    'description' => null,
])

{{-- Empty state — consistent no-data presentation with a next-action CTA
     slot (docs/22 §3.2; Phase 3 acceptance requires every listing page to
     use it). Usage:
     <x-empty-state title="No products yet" description="…">
         <x-slot:actions><flux:button …>New product</flux:button></x-slot:actions>
     </x-empty-state> --}}

<div {{ $attributes->merge(['class' => 'flex flex-col items-center justify-center rounded-lg border border-dashed border-gray-300 bg-white px-6 py-12 text-center dark:border-gray-700 dark:bg-gray-800']) }}>
    <div class="grid size-12 place-items-center rounded-full bg-gray-50 text-gray-400 dark:bg-gray-900 dark:text-gray-500">
        <flux:icon :icon="$icon" variant="outline" class="size-6" />
    </div>

    @if($title)
        <flux:heading size="md" class="mt-4">{{ $title }}</flux:heading>
    @endif

    @isset($description)
        <flux:text class="mt-1 max-w-sm">{{ $description }}</flux:text>
    @endisset

    @isset($actions)
        <div class="mt-5">{{ $actions }}</div>
    @endisset
</div>
