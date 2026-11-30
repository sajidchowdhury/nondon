{{-- Return receipt line items (the sales-receipt partial pattern; ADR-010 — no tax line, the refund amount IS the item's original final price). --}}
@foreach($r['items'] as $item)
<div class="receipt-item">
    <div class="receipt-item-name">{{ $item['product_name'] }}@if($item['size_label']) ({{ $item['size_label'] }})@endif</div>
    <div class="receipt-item-meta">{{ $item['barcode'] }}@if($item['disposition'] === 'damaged') — {{ __('defective') }}@endif</div>
    <div class="receipt-item-price"><span>{{ __('Refund') }}</span><span>{{ $item['refund_amount'] }}</span></div>
</div>
@endforeach
