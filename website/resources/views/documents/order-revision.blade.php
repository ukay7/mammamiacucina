<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{{ $doc['title'] }} {{ $doc['number'] }}</title>@include('documents.style')
<style>.revision-heading{font-size:12px;margin:10px 0 5px;page-break-after:avoid}.revision-lines td,.revision-lines th{width:auto!important}.revision-lines td:first-child{width:20%!important}.revision-lines td:nth-child(2){width:38%!important}.revision-lines .money{white-space:nowrap}.doc-revision .doc-totals td{padding:3px 5px}.doc-revision .doc-totals tr:last-child{font-size:12px}.doc-revision .doc-payment-summary{margin-bottom:10px}.revision-delivery{margin-top:12px}@if($pdf)body{background:#fff}.document{margin:0;padding:0;max-width:none}@endif</style></head><body>
@if(!$pdf)<div class="doc-toolbar"><a href="{{ $backUrl }}">Back</a><button onclick="window.print()">Print</button><a href="{{ $downloadUrl }}">Download PDF</a></div>@endif
@php
    $after = $revision->after;
    $before = $revision->before;
    $revisedAmounts = $after['order'];
    $revisedTax = [];
    foreach (\App\Models\Order::taxBreakdownFor($revisedAmounts) as $label => $amount) {
        $revisedTax['Revised '.lcfirst($label)] = $amount;
    }
    if ($revisedAmounts['delivery_cents'] > 0 && isset($revisedAmounts['delivery_tax_cents'], $revisedAmounts['delivery_tax_basis_points'])) {
        $revisedTax['Revised delivery incl. tax'] = $revisedAmounts['delivery_cents'] + $revisedAmounts['delivery_tax_cents'];
    }
@endphp
<main class="document doc-financial doc-revision">@include('documents.header')
<table class="doc-info"><tr><td><h2>Customer</h2><strong>{{ $after['customer']['business_name'] ?? ($after['customer']['name'] ?? $after['order']['first_name']) }}</strong><p>Customer account #{{ $revision->customer_id }}</p><p>{{ trim($after['order']['first_name'].' '.$after['order']['last_name']) }}</p><p>{{ $after['order']['email'] }}</p></td><td><h2>Order / original invoice</h2><strong>{{ mb_strtoupper($after['order']['number']) }}</strong><p>Original invoice: {{ $revision->invoice_number ?: 'Not issued' }}</p><p>Revision {{ $revision->revision }} · {{ ucfirst($after['order']['status']) }}</p><p>Correction recorded after delivery.</p></td></tr></table>
<div class="doc-box"><h2>Reason for adjustment</h2><p style="white-space:pre-line">{{ $revision->reason }}</p></div>
@foreach(['Before this revision'=>$before,'After this revision'=>$after] as $label=>$snapshot)
<h2 class="revision-heading">{{ $label }}</h2><table class="doc-lines revision-lines"><thead><tr><th>Item code</th><th>Product</th><th class="money">Qty</th><th class="money">Unit CAD</th><th class="money">Line CAD</th></tr></thead><tbody>@foreach($snapshot['items'] as $item)<tr><td>{{ $item['product_code'] }}</td><td>{{ $item['name'] }}</td><td class="money">{{ $item['quantity'] }}</td><td class="money">{{ number_format($item['unit_cents']/100,2) }}</td><td class="money">{{ number_format($item['line_cents']/100,2) }}</td></tr>@endforeach</tbody></table>
@endforeach
@component('documents.payment-summary')
@slot('instructions')<div class="doc-box"><h2>Payment / refund instructions</h2><p>This records the agreed order change only. It does not collect or refund money, or confirm replacement delivery. Original invoices and payments remain on record. Pay and record any refund separately.</p><p>Balances shown were saved at this revision; later payments and refunds may change them.</p>
<div class="revision-delivery"><h2>Revised delivery / pickup details</h2><p>{{ $after['order']['fulfillment']==='pickup' ? 'Pickup: '.$after['order']['pickup_address'] : implode(', ',array_filter(\Illuminate\Support\Arr::only($after['order'],['address','city','province','postal_code','country']))) }}</p>@if($after['order']['delivery_scheduled_at'])<p>Scheduled: {{ \App\Support\BusinessTime::format($after['order']['delivery_scheduled_at']) }} (Toronto)</p>@endif</div>
</div>@endslot
<table class="doc-totals">
@if($after['order']['order_discount_cents'])<tr><td>Order discount (included)</td><td class="money">CAD {{ number_format(-$after['order']['order_discount_cents']/100,2) }}</td></tr>@endif
@foreach(['Previous order total'=>$before['total_cents'],'Revised product subtotal'=>$revisedAmounts['subtotal_cents'],'Revised delivery'=>$revisedAmounts['delivery_cents']] + $revisedTax + ['Revised order total'=>$after['total_cents'],'Change to order total'=>$revision->difference_cents,'Tax change (included)'=>$revision->tax_difference_cents,'Existing sales credits'=>-$revisedAmounts['refund_credit_cents'],'Adjusted amount'=>$after['adjusted_total_cents'],'Net received at revision'=>$after['net_received_cents'],'Amount due at revision'=>max(0,$after['balance_cents']),'Refund due at revision'=>max(0,-$after['balance_cents'])] as $label=>$amount)<tr><td>{{ $label }}</td><td class="money">CAD {{ number_format($amount/100,2) }}</td></tr>@endforeach
</table>@endcomponent
@if($revision->stock_returns)<div class="doc-box"><h2>Removed quantities</h2>@foreach($revision->stock_returns as $item)<p>{{ $item['name'] }} × {{ $item['quantity'] }} — {{ $item['restocked'] ? 'Returned and restocked' : 'Not restocked' }}</p>@endforeach</div>@endif
<footer class="doc-footer"><strong>Thank you for choosing Mamma Mia Cucina.</strong><p>Please quote {{ $doc['number'] }} and {{ mb_strtoupper($after['order']['number']) }} with any enquiry. This adjustment is linked to the existing order; it is not an additional order or a refund confirmation.</p>@include('documents.registration')</footer>
</main></body></html>
