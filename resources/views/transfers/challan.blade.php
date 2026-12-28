@extends('layouts.print')

@section('title', __('Transfer Challan :number', ['number' => $transfer->request_number]))

@section('content')
<style>
    @page challan { size: A4; margin: 12mm; }
    .challan { page: challan; }
    .challan { width: 186mm; margin: 0 auto; font-family: Arial, Helvetica, sans-serif; font-size: 12px; color: #000; }
    .challan .print-btn { position: fixed; top: 10px; right: 10px; padding: 8px 18px; background: #111; color: #fff; border: none; border-radius: 6px; font-size: 13px; cursor: pointer; }
    .challan .doc-head { display: flex; justify-content: space-between; align-items: flex-end; border-bottom: 3px double #000; padding-bottom: 4mm; margin-bottom: 5mm; }
    .challan .doc-head h1 { font-size: 22px; letter-spacing: 2px; margin: 0 0 2mm 0; text-transform: uppercase; }
    .challan .doc-head .challan-no { font-size: 15px; font-weight: bold; }
    .challan .doc-head .brand { text-align: right; font-size: 11px; color: #333; }
    .challan .doc-head .copy-tag { display: inline-block; border: 1.5px solid #000; border-radius: 3px; padding: 1mm 3mm; font-size: 10px; font-weight: bold; letter-spacing: 1px; margin-top: 2mm; }
    .challan .parties { display: flex; gap: 4mm; margin-bottom: 5mm; }
    .challan .party { flex: 1; border: 1px solid #999; border-radius: 4px; padding: 3mm 3.5mm; }
    .challan .party .party-label { font-size: 10px; font-weight: bold; letter-spacing: 1px; text-transform: uppercase; color: #555; margin-bottom: 1.5mm; }
    .challan .party .party-name { font-size: 14px; font-weight: bold; margin-bottom: 1mm; }
    .challan .party .party-line { font-size: 11px; color: #222; line-height: 1.5; }
    .challan .party.to { background: #f5f5f5; }
    .challan .meta { display: flex; justify-content: space-between; font-size: 11px; margin-bottom: 4mm; color: #222; }
    .challan table { width: 100%; border-collapse: collapse; margin-bottom: 4mm; }
    .challan th { background: #000; color: #fff; text-align: left; padding: 2.5mm 2mm; font-size: 11px; letter-spacing: 0.5px; }
    .challan th.num, .challan td.num { text-align: center; }
    .challan td { border-bottom: 1px solid #bbb; padding: 2.5mm 2mm; font-size: 12px; }
    .challan td.size { font-weight: bold; }
    .challan tr.total td { border-bottom: none; border-top: 2px solid #000; font-weight: bold; font-size: 13px; padding-top: 3mm; }
    .challan .challan-notes { font-size: 11px; color: #222; margin-bottom: 6mm; }
    .challan .signatures { display: flex; gap: 6mm; margin-top: 10mm; page-break-inside: avoid; }
    .challan .signature { flex: 1; text-align: center; }
    .challan .signature .sig-line { border-top: 1px solid #000; margin-top: 14mm; padding-top: 2mm; font-size: 11px; font-weight: bold; }
    .challan .signature .sig-sub { font-size: 10px; color: #444; margin-top: 1mm; }
    .challan .footnote { margin-top: 8mm; font-size: 10px; color: #444; border-top: 1px solid #bbb; padding-top: 2.5mm; line-height: 1.6; }

    @media print {
        .challan .print-btn { display: none; }
    }
</style>

<div class="challan">
    <button type="button" class="print-btn" onclick="window.print()">{{ __('Print challan') }}</button>

    <div class="doc-head">
        <div>
            <h1>{{ __('Transfer Challan') }}</h1>
            <div class="challan-no">{{ $transfer->request_number }}</div>
        </div>
        <div class="brand">
            <strong>{{ config('app.name') }}</strong><br>
            {{ __('Printed') }}: {{ now()->format('Y-m-d H:i') }}<br>
            <span class="copy-tag">{{ __('ORIGINAL COPY') }}</span>
        </div>
    </div>

    <div class="parties">
        <div class="party">
            <div class="party-label">{{ __('Transfer From') }}</div>
            <div class="party-name">{{ $transfer->fromBranch?->name }}</div>
            <div class="party-line">
                @if($transfer->fromBranch?->code){{ __('Branch code') }}: {{ $transfer->fromBranch->code }}<br>@endif
                @if($transfer->fromBranch?->address){{ $transfer->fromBranch->address }}<br>@endif
                @if($transfer->fromBranch?->phone){{ __('Phone') }}: {{ $transfer->fromBranch->phone }}@endif
            </div>
        </div>
        <div class="party to">
            <div class="party-label">{{ __('Transfer To') }}</div>
            <div class="party-name">{{ $transfer->toBranch?->name }}</div>
            <div class="party-line">
                @if($transfer->toBranch?->code){{ __('Branch code') }}: {{ $transfer->toBranch->code }}<br>@endif
                @if($transfer->toBranch?->address){{ $transfer->toBranch->address }}<br>@endif
                @if($transfer->toBranch?->phone){{ __('Phone') }}: {{ $transfer->toBranch->phone }}@endif
            </div>
        </div>
    </div>

    <div class="meta">
        <span><strong>{{ __('Prepared by') }}:</strong> {{ $transfer->requestedBy?->full_name ?? '' }}</span>
        <span><strong>{{ __('Created at') }}:</strong> {{ $transfer->requested_at?->format('Y-m-d H:i') }}</span>
        <span><strong>{{ __('Status') }}:</strong> {{ __('Pending receipt at destination') }}</span>
    </div>

    <table>
        <thead>
            <tr>
                <th class="num" style="width: 10mm;">{{ __('#') }}</th>
                <th>{{ __('Product') }}</th>
                <th class="num" style="width: 34mm;">{{ __('Size') }}</th>
                <th class="num" style="width: 24mm;">{{ __('Qty') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($rows as $row)
            <tr>
                <td class="num">{{ $row['sl'] }}</td>
                <td>{{ $row['product'] }}</td>
                <td class="num size">{{ $row['size'] ?? __('—') }}</td>
                <td class="num">{{ $row['qty'] }}</td>
            </tr>
            @endforeach
            <tr class="total">
                <td colspan="3">{{ __('Total pieces') }}</td>
                <td class="num">{{ $totalPieces }}</td>
            </tr>
        </tbody>
    </table>

    @if($transfer->notes)
    <div class="challan-notes"><strong>{{ __('Notes') }}:</strong> {{ $transfer->notes }}</div>
    @endif

    <div class="signatures">
        <div class="signature">
            <div class="sig-line">{{ __('Prepared & sent by (From Branch)') }}</div>
            <div class="sig-sub">{{ __('Signature') }} · {{ __('Date') }}</div>
        </div>
        <div class="signature">
            <div class="sig-line">{{ __('Delivery man') }}</div>
            <div class="sig-sub">{{ __('Signature') }} · {{ __('Date') }}</div>
        </div>
        <div class="signature">
            <div class="sig-line">{{ __('Received by (To Branch)') }}</div>
            <div class="sig-sub">{{ __('Signature') }} · {{ __('Date') }}</div>
        </div>
    </div>

    <div class="footnote">
        {{ __('The from-branch responsible person prints and signs this challan and hands it to the delivery man. The receiving branch signs the same copy and keeps it in its physical file. Quantities on this challan must match the goods received.') }}
    </div>
</div>
@endsection
