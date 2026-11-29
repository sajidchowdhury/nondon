{{-- Session 4.1 PLACEHOLDER list (GET /online/orders). The full management
     UI — Livewire page with create/confirm/cancel/track — is Session 4.4
     (docs/17 §4.4) and will replace this file. Self-contained on purpose:
     layouts.app is a component layout ($slot) driven by Livewire full-page
     components, which this route deliberately is not yet. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ config('app.name', 'Nondon') }} — {{ __('Online Orders') }}</title>
    @vite(['resources/css/app.css'])
</head>
<body class="bg-gray-100">
    <main class="py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h1 class="text-2xl font-semibold text-gray-900 mb-4">{{ __('Online Orders') }}</h1>

            <div class="bg-white shadow rounded-lg overflow-hidden">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead>
                        <tr>
                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">{{ __('Order No.') }}</th>
                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">{{ __('Customer') }}</th>
                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">{{ __('Status') }}</th>
                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">{{ __('Payment') }}</th>
                            <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">{{ __('Total') }}</th>
                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">{{ __('Entered By') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        @forelse ($orders as $order)
                            <tr>
                                <td class="px-4 py-3 text-sm text-gray-900">{{ $order->order_number }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ $order->customer?->display_name }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ $order->status }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ $order->payment_method ?? '—' }} / {{ $order->payment_status }}</td>
                                <td class="px-4 py-3 text-sm text-right text-gray-900">{{ number_format((float) $order->total_amount, 2) }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ $order->staff?->username }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-4 py-6 text-sm text-gray-500 text-center">
                                    {{ __('No online orders yet.') }}
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="mt-4">{{ $orders->links() }}</div>
        </div>
    </main>
</body>
</html>
