@extends('layouts.print')

@section('title', __('Return Receipt :number', ['number' => $r['return_number']]))

@section('content')
@php
    // ADR-010: no tax/VAT line on the customer-facing return receipt
    // (pending legal review).
@endphp
<style>
    @page receipt-58mm { size: 58mm auto; margin: 2mm; }
    .receipt-58mm { page: receipt-58mm; }

    .receipt-58mm {
        width: 54mm;
        font-family: 'Courier New', Courier, monospace;
        font-size: 10px;
        line-height: 1.35;
        color: #000;
    }
    .receipt-58mm .receipt-header { text-align: center; margin-bottom: 2mm; }
    .receipt-58mm .receipt-header h1 { font-size: 12px; font-weight: bold; }
    .receipt-58mm .receipt-header p { font-size: 9px; }
    .receipt-58mm .receipt-meta { margin-bottom: 2mm; font-size: 9px; }
    .receipt-58mm .receipt-meta div { display: flex; justify-content: space-between; }
    .receipt-58mm .receipt-customer { margin-bottom: 2mm; font-size: 9px; }
    .receipt-58mm .receipt-items { border-top: 1px dashed #000; padding-top: 1mm; margin-bottom: 2mm; }
    .receipt-58mm .receipt-item { margin-bottom: 1.5mm; }
    .receipt-58mm .receipt-item-name { font-weight: bold; }
    .receipt-58mm .receipt-item-meta { font-size: 8px; }
    .receipt-58mm .receipt-item-price { display: flex; justify-content: space-between; }
    .receipt-58mm .receipt-totals { border-top: 1px dashed #000; padding-top: 1mm; margin-bottom: 2mm; }
    .receipt-58mm .receipt-totals div { display: flex; justify-content: space-between; }
    .receipt-58mm .receipt-totals .receipt-grand-total { font-weight: bold; font-size: 12px; border-top: 1px solid #000; padding-top: 1mm; margin-top: 1mm; }
    .receipt-58mm .receipt-refund { border-top: 1px dashed #000; padding-top: 1mm; margin-bottom: 2mm; font-size: 9px; }
    .receipt-58mm .receipt-refund div { display: flex; justify-content: space-between; }
    .receipt-58mm .receipt-approval { margin-bottom: 2mm; font-size: 8px; }
    .receipt-58mm .receipt-footer { text-align: center; margin-top: 3mm; font-size: 9px; }
    .receipt-58mm .receipt-policy { font-size: 8px; margin-top: 1mm; }
</style>
<div class="receipt-58mm">
    <div class="receipt-header">
        <h1>{{ $r['branch']['name'] }}</h1>
        @if($r['branch']['phone'])<p>{{ __('Tel') }}: {{ $r['branch']['phone'] }}</p>@endif
    </div>

    <div class="receipt-meta">
        <div><span>{{ __('RETURN') }}</span><span>{{ $r['completed_at'] }}</span></div>
        <div><span>{{ $r['return_number'] }}</span></div>
        <div><span>{{ __('Orig') }}: {{ $r['original_invoice_number'] }}</span></div>
    </div>

    @if($r['customer'])
    <div class="receipt-customer">
        <div>{{ $r['customer']['phone'] }}@if($r['customer']['name']) — {{ $r['customer']['name'] }}@endif</div>
    </div>
    @endif

    <div class="receipt-items">
        @include('returns.receipts._line-items')
    </div>

    <div class="receipt-totals">
        <div class="receipt-grand-total"><span>{{ __('Total refund') }}</span><span>{{ $r['total_refund_amount'] }}</span></div>
    </div>

    <div class="receipt-refund">
        <div><span>{{ ucfirst($r['refund_method']) }}@if($r['refund_reference']) ({{ $r['refund_reference'] }})@endif</span></div>
        @if($r['reason'])
        <div><span>{{ $r['reason'] }}</span></div>
        @endif
    </div>

    <div class="receipt-approval">
        <div>{{ __('Approved') }}: {{ $r['approved_by'] ?: '—' }}@if($r['approval_limit'] !== null) · {{ __('limit') }} {{ $r['approval_limit'] }}@endif</div>
    </div>

    <div class="receipt-footer">
        <p>{{ __('Thank you — your refund is complete.') }}</p>
        <p class="receipt-policy">{{ __('Returns accepted within :n days at the original selling branch.', ['n' => $r['return_period_days']]) }}</p>
    </div>
</div>
@endsection
