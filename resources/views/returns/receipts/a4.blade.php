@extends('layouts.print')

@section('title', __('Return Receipt :number', ['number' => $r['return_number']]))

@section('content')
@php
    // ADR-010: no tax/VAT line on the customer-facing return receipt
    // (pending legal review).
@endphp
<style>
    @page receipt-a4 { size: A4; margin: 18mm; }
    .receipt-a4 { page: receipt-a4; }

    .receipt-a4 {
        font-family: Arial, Helvetica, sans-serif;
        font-size: 13px;
        color: #000;
        max-width: 100%;
    }
    .receipt-a4 .receipt-header { text-align: center; margin-bottom: 8mm; }
    .receipt-a4 .receipt-header h1 { font-size: 20px; font-weight: bold; }
    .receipt-a4 .receipt-header p { font-size: 12px; }
    .receipt-a4 .receipt-title { text-align: center; font-size: 16px; font-weight: bold; letter-spacing: 2px; margin-bottom: 6mm; }
    .receipt-a4 .receipt-meta { margin-bottom: 6mm; font-size: 12px; }
    .receipt-a4 .receipt-meta div { display: flex; justify-content: space-between; margin-bottom: 1mm; }
    .receipt-a4 .receipt-customer { margin-bottom: 6mm; font-size: 12px; }
    .receipt-a4 table.receipt-items { width: 100%; border-collapse: collapse; margin-bottom: 6mm; }
    .receipt-a4 table.receipt-items th { text-align: left; font-size: 11px; text-transform: uppercase; border-bottom: 1px solid #000; padding: 2mm 1mm; }
    .receipt-a4 table.receipt-items td { padding: 2mm 1mm; border-bottom: 1px solid #ddd; font-size: 12px; }
    .receipt-a4 table.receipt-items th.num, .receipt-a4 table.receipt-items td.num { text-align: right; }
    .receipt-a4 .receipt-totals { display: flex; justify-content: flex-end; margin-bottom: 6mm; }
    .receipt-a4 .receipt-totals-inner { width: 70mm; }
    .receipt-a4 .receipt-totals-inner div { display: flex; justify-content: space-between; margin-bottom: 1mm; font-size: 13px; }
    .receipt-a4 .receipt-totals-inner .receipt-grand-total { font-weight: bold; font-size: 16px; border-top: 1px solid #000; padding-top: 2mm; margin-top: 1mm; }
    .receipt-a4 .receipt-refund { margin-bottom: 6mm; font-size: 12px; }
    .receipt-a4 .receipt-refund div { display: flex; justify-content: space-between; margin-bottom: 1mm; }
    .receipt-a4 .receipt-approval { margin-bottom: 6mm; font-size: 11px; }
    .receipt-a4 .receipt-footer { text-align: center; margin-top: 10mm; font-size: 11px; }
    .receipt-a4 .receipt-policy { font-size: 10px; margin-top: 2mm; }
</style>
<div class="receipt-a4">
    <div class="receipt-header">
        <h1>{{ $r['branch']['name'] }}</h1>
        @if($r['branch']['address'])<p>{{ $r['branch']['address'] }}</p>@endif
        @if($r['branch']['phone'])<p>{{ __('Tel') }}: {{ $r['branch']['phone'] }}</p>@endif
    </div>

    <div class="receipt-title">{{ __('RETURN RECEIPT') }}</div>

    <div class="receipt-meta">
        <div><span>{{ __('Return number') }}</span><span class="font-mono">{{ $r['return_number'] }}</span></div>
        <div><span>{{ __('Original invoice') }}</span><span class="font-mono">{{ $r['original_invoice_number'] }}</span></div>
        <div><span>{{ __('Completed') }}</span><span>{{ $r['completed_at'] }}</span></div>
        <div><span>{{ __('Processed by') }}</span><span>{{ $r['processed_by'] }}</span></div>
    </div>

    @if($r['customer'])
    <div class="receipt-customer">
        <div><span>{{ __('Customer') }}</span><span>{{ $r['customer']['phone'] }}@if($r['customer']['name']) — {{ $r['customer']['name'] }}@endif</span></div>
    </div>
    @endif

    <table class="receipt-items">
        <thead>
            <tr>
                <th>{{ __('Product') }}</th>
                <th>{{ __('Barcode') }}</th>
                <th>{{ __('Disposition') }}</th>
                <th class="num">{{ __('Refund') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($r['items'] as $item)
            <tr>
                <td>{{ $item['product_name'] }}@if($item['size_label']) ({{ $item['size_label'] }})@endif</td>
                <td class="font-mono">{{ $item['barcode'] }}</td>
                <td>{{ ucfirst($item['disposition']) }}</td>
                <td class="num">{{ $item['refund_amount'] }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>

    <div class="receipt-totals">
        <div class="receipt-totals-inner">
            <div class="receipt-grand-total"><span>{{ __('Total refund') }}</span><span>{{ $r['total_refund_amount'] }}</span></div>
        </div>
    </div>

    <div class="receipt-refund">
        <div><span>{{ __('Refund method') }}</span><span>{{ ucfirst($r['refund_method']) }}@if($r['refund_reference']) — {{ $r['refund_reference'] }}@endif</span></div>
        @if($r['reason'])
        <div><span>{{ __('Reason') }}</span><span>{{ $r['reason'] }}</span></div>
        @endif
    </div>

    <div class="receipt-approval">
        <div><span>{{ __('Approved by') }}</span><span>{{ $r['approved_by'] ?: '—' }}@if($r['approval_limit'] !== null) · {{ __('approval limit') }} {{ $r['approval_limit'] }}@endif</span></div>
    </div>

    <div class="receipt-footer">
        <p>{{ __('Thank you — your refund is complete.') }}</p>
        <p class="receipt-policy">{{ __('Returns accepted within :n days at the original selling branch.', ['n' => $r['return_period_days']]) }}</p>
    </div>
</div>
@endsection
