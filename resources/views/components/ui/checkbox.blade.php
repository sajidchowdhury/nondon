{{-- Checkbox primitive (docs/22 §3.2). Native accent-color styling —
     no @tailwindcss/forms dependency. --}}
<input
    type="checkbox"
    {{ $attributes->merge(['class' => 'size-4 accent-brand-600 dark:accent-brand-500']) }}
/>
