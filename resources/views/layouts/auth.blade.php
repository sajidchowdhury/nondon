<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="32x32">
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <title>{{ config('app.name', 'Nondon') }} — {{ __('Login') }}</title>

    {{-- Theme bootstrap (docs/22 §3.1): class-mode dark, applied pre-paint.
         Preference order: localStorage('theme'), else OS prefers-color-scheme. --}}
    <script>
        (function () {
            try {
                var t = localStorage.getItem('theme');
                if (t === 'dark' || (!t && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
                    document.documentElement.classList.add('dark');
                }
            } catch (e) {}
        })();
    </script>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="h-full font-sans antialiased bg-gray-100 text-gray-900 dark:bg-gray-900 dark:text-gray-100">
    <div class="flex min-h-full flex-col justify-center px-4 py-12 sm:px-6 lg:px-8">
        <div class="mx-auto w-full sm:max-w-md">
            <div class="flex flex-col items-center">
                <span class="flex size-12 items-center justify-center rounded-lg bg-brand-600 text-xl font-bold text-white shadow-xs" aria-hidden="true">N</span>
                <h1 class="mt-4 text-2xl font-bold tracking-tight text-gray-900 dark:text-white">
                    {{ config('app.name', 'Nondon') }}
                </h1>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                    {{ __('Multi-Branch Retail & Wholesale ERP') }}
                </p>
            </div>

            <div class="mt-8 rounded-lg border border-border bg-surface p-6 shadow-xs sm:p-8">
                {{ $slot }}
            </div>

            <p class="mt-6 text-center text-xs text-gray-400 dark:text-gray-500">
                {{ config('app.name', 'Nondon') }} ERP &copy; {{ date('Y') }}
            </p>
        </div>
    </div>

    @livewireScripts
</body>
</html>
