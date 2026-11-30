@extends('layouts.print')

@section('title', __('Dispatch Slip :number', ['number' => $order->order_number]))

@section('content')
@php
    // ADR-010: no tax/VAT line on the dispatch slip (same rule as the
    // Phase 3 receipts — asserted by test). Purchase cost is structurally
    // absent: the slip renders order/customer/item display fields only.
@endphp
<style>
    @page slip-a4 { size: A4; margin: 15mm; }
    .slip-a4 { page: slip-a4; }
    .slip-a4 { width: 180mm; margin: 0 auto; font-family: Arial, Helvetica, sans-serif; font-size: 12px; line-height: 1.5; color: #000; }
    .slip-a4 .slip-header { text-align: center; margin-bottom: 8mm; border-bottom: 2px solid #000; padding-bottom: 4mm; }
    .slip-a4 .slip-header h1 { font-size: 22px; font-weight: bold; }
    .slip-a4 .slip-header p { font-size: 11px; margin-top: 1mm; }
    .slip-a4 .slip-meta { display: flex; justify-content: space-between; margin-bottom: 6mm; }
    .slip-a4 .slip-meta .slip-meta-block { font-size: 11px; }
    .slip-a4 .slip-meta .slip-meta-block div { margin-bottom: 1mm; }
    .slip-a4 .slip-customer { margin-bottom: 6mm; font-size: 11px; }
    .slip-a4 table.slip-table { width: 100%; border-collapse: collapse; margin-bottom: 6mm; }
    .slip-a4 table.slip-table th { text-align: left; border-bottom: 2px solid #000; padding: 2mm 1mm; font-size: 11px; }
    .slip-a4 table.slip-table td { border-bottom: 1px solid #ccc; padding: 2mm 1mm; font-size: 11px; }
    .slip-a4 .slip-totals { width: 70mm; margin-left: auto; margin-bottom: 6mm; font-size: 11px; }
    .slip-a4 .slip-totals div { display: flex; justify-content: space-between; padding: 1mm 0; }
    .slip-a4 .slip-totals .slip-grand-total { font-weight: bold; font-size: 14px; border-top: 2px solid #000; padding-top: 2mm; margin-top: 2mm; }
    .slip-a4 .slip-cod { margin-bottom: 6mm; font-size: 13px; font-weight: bold; background: #eee; padding: 3mm; text-align: center; }
    .slip-a4 .slip-signature { margin-top: 12mm; font-size: 11px; }
    .slip-a4 .slip-signature .slip-sign-line { border-top: 1px solid #000; width: 70mm; margin-top: 14mm; padding-top: 1mm; text-align: center; }
    .slip-a4 .slip-footer { text-align: center; margin-top: 10mm; border-top: 1px solid #ccc; padding-top: 4mm; font-size: 10px; color: #555; }
</style>
<div class="slip-a4">
    <div class="slip-header">
        <h1>{{ __('Courier Dispatch Slip') }}</h1>
        <p>{{ __('Nondon — Online Order Dispatch') }}</p>
    </div>

    <div class="slip-meta">
        <div class="slip-meta-block">
            <div><strong>{{ __('Order') }}:</strong> {{ $order->order_number }}</div>
            <div><strong>{{ __('Dispatched') }}:</strong> {{ $order->courier_dispatched_at?->format('Y-m-d H:i') }}</div>
            <div><strong>{{ __('Courier') }}:</strong> {{ $order->courier_name }}</div>
            <div><strong>{{ __('Tracking') }}:</strong> {{ $order->courier_tracking_number }}</div>
        </div>
        <div class="slip-meta-block">
            <div><strong>{{ __('Entered by') }}:</strong> {{ $order->staff?->full_name ?? $order->staff?->username }}</div>
            <div><strong>{{ __('Payment') }}:</strong> {{ $order->payment_method === \App\Modules\Online\Models\OnlineOrder::PAYMENT_METHOD_ADVANCE ? __('Full advance (paid)') : __('Cash on delivery') }}</div>
        </div>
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
                <th>{{ __('#') }}</th>
                <th>{{ __('Product') }}</th>
                <th>{{ __('Size') }}</th>
                <th>{{ __('Barcode') }}</th>
                <th style="text-align: right;">{{ __('Price') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($order->items as $index => $item)
            <tr>
                <td>{{ $index + 1 }}</td>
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
