@extends('layouts.print')

@section('title', __('Dispatch Slip :number', ['number' => $order->order_number]))

@section('content')
@php
    // ADR-010: no tax/VAT line on the dispatch slip (same rule as the
    // Phase 3 receipts — asserted by test). Purchase cost is structurally
    // absent: the slip renders order/customer/item display fields only.
@endphp
<style>
    @page slip-80mm { size: 80mm auto; margin: 2mm; }
    .slip-80mm { page: slip-80mm; }
    .slip-80mm { width: 76mm; margin: 0 auto; font-family: Arial, Helvetica, sans-serif; font-size: 10px; line-height: 1.4; color: #000; }
    .slip-80mm .slip-header { text-align: center; margin-bottom: 3mm; border-bottom: 1px solid #000; padding-bottom: 2mm; }
    .slip-80mm .slip-header h1 { font-size: 14px; font-weight: bold; }
    .slip-80mm .slip-meta { margin-bottom: 3mm; font-size: 9px; }
    .slip-80mm .slip-meta div { margin-bottom: 0.5mm; }
    .slip-80mm .slip-customer { margin-bottom: 3mm; font-size: 9px; }
    .slip-80mm table.slip-table { width: 100%; border-collapse: collapse; margin-bottom: 3mm; }
    .slip-80mm table.slip-table th { text-align: left; border-bottom: 1px solid #000; padding: 1mm 0.5mm; font-size: 9px; }
    .slip-80mm table.slip-table td { border-bottom: 1px dotted #bbb; padding: 1mm 0.5mm; font-size: 9px; }
    .slip-80mm .slip-totals { margin-bottom: 3mm; font-size: 10px; }
    .slip-80mm .slip-totals div { display: flex; justify-content: space-between; padding: 0.5mm 0; }
    .slip-80mm .slip-totals .slip-grand-total { font-weight: bold; font-size: 12px; border-top: 1px solid #000; padding-top: 1mm; margin-top: 1mm; }
    .slip-80mm .slip-cod { margin-bottom: 3mm; font-size: 11px; font-weight: bold; background: #eee; padding: 2mm; text-align: center; }
    .slip-80mm .slip-signature { margin-top: 8mm; font-size: 9px; }
    .slip-80mm .slip-signature .slip-sign-line { border-top: 1px solid #000; width: 50mm; margin-top: 10mm; padding-top: 1mm; text-align: center; }
    .slip-80mm .slip-footer { text-align: center; margin-top: 5mm; border-top: 1px solid #ccc; padding-top: 2mm; font-size: 8px; color: #555; }
</style>
<div class="slip-80mm">
    <div class="slip-header">
        <h1>{{ __('Courier Dispatch Slip') }}</h1>
        <p>{{ __('Nondon — Online Order Dispatch') }}</p>
    </div>

    <div class="slip-meta">
        <div><strong>{{ __('Order') }}:</strong> {{ $order->order_number }}</div>
        <div><strong>{{ __('Dispatched') }}:</strong> {{ $order->courier_dispatched_at?->format('Y-m-d H:i') }}</div>
        <div><strong>{{ __('Courier') }}:</strong> {{ $order->courier_name }}</div>
        <div><strong>{{ __('Tracking') }}:</strong> {{ $order->courier_tracking_number }}</div>
        <div><strong>{{ __('Entered by') }}:</strong> {{ $order->staff?->full_name ?? $order->staff?->username }}</div>
        <div><strong>{{ __('Payment') }}:</strong> {{ $order->payment_method === \App\Modules\Online\Models\OnlineOrder::PAYMENT_METHOD_ADVANCE ? __('Full advance (paid)') : __('Cash on delivery') }}</div>
    </div>

    <div class="slip-customer">
        <strong>{{ __('Deliver to') }}:</strong> {{ $order->customer?->name ?? '' }}<br>
        <strong>{{ __('Phone') }}:</strong> {{ $order->customer?->phone }}<br>
        @if($order->customer?->address)
        <strong>{{ __('Address') }}:</strong> {{ $order->customer->address }}
        @endif
    </div>

    <table class="slip-table">
        <thead>
            <tr>
                <th>{{ __('Product') }}</th>
                <th>{{ __('Size') }}</th>
                <th>{{ __('Barcode') }}</th>
                <th style="text-align: right;">{{ __('Price') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($order->items as $item)
            <tr>
                <td>{{ $item->product?->name ?? $item->product?->code ?? ('#'.$item->product_id) }}</td>
                <td>{{ $item->productSize?->size_label ?? '—' }}</td>
                <td>{{ $item->garment?->barcode ?? '' }}</td>
                <td style="text-align: right;">{{ number_format((float) $item->final_price, 2) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>

    <div class="slip-totals">
        <div class="slip-grand-total">
            <span>{{ __('Total') }}</span>
            <span>Tk {{ number_format((float) $order->total_amount, 2) }}</span>
        </div>
    </div>

    {{-- WF-9 / deliverable 4: the COD collection line — the courier
         collects this amount at the door (settlement is WF-16 / 4.8). --}}
    @if($order->payment_method === \App\Modules\Online\Models\OnlineOrder::PAYMENT_METHOD_COD)
    <div class="slip-cod">
        {{ __('Collect Tk :amount from customer on delivery', ['amount' => number_format((float) $order->total_amount, 2)]) }}
    </div>
    @endif

    <div class="slip-signature">
        <div class="slip-sign-line">{{ __('Received by (customer signature)') }}</div>
    </div>

    <div class="slip-footer">
        <p>{{ __('Nondon ERP — Dispatch Slip :number', ['number' => $order->order_number]) }}</p>
    </div>
</div>
@endsection
