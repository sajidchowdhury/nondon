{{-- Table kit empty state (docs/22 §2.3, §3.2). --}}
@props(['message' => null, 'icon' => 'package'])

<tr>
    <td colspan="100%" {{ $attributes->merge(['class' => 'px-4 py-12 text-center']) }}>
        <x-ui.icon :name="$icon" class="mx-auto size-10 text-gray-300 dark:text-gray-600" />
        <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ $message ?? __('Nothing found') }}</p>
        @isset($actions)
            <div class="mt-4">{{ $actions }}</div>
        @endisset
    </td>
</tr>
