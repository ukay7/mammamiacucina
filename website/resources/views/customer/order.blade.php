@extends('admin.layout')
@section('title','Order '.$order->number)
@include('customer.account-style')
@section('content')
<div class="customer-order-actions account-actions">
    <a href="{{ route('customer.orders') }}">← My Orders</a>
    <a class="btn btn-outline-primary" href="{{ route('customer.documents',['document_search'=>$order->number]) }}">Documents for this order</a>
    <a class="btn btn-outline-primary" href="{{ route('customer.order.print',$order) }}" target="_blank" rel="noopener">Print / Save PDF</a>
    <form method="post" action="{{ route('customer.order.reorder', $order) }}" data-catalogue-reorder>@csrf<button type="submit" class="btn btn-primary">Reorder</button></form>
</div>
<section class="panel panel-content account-order-history" aria-labelledby="order-history-title">
    <div class="account-section-heading"><h2 id="order-history-title">Order status history</h2><strong>{{ $statusLabel }}</strong></div>
    @if($timeline)
        <ol class="account-timeline">
            @foreach($timeline as $entry)
                <li><strong>{{ $entry['label'] }}</strong><time datetime="{{ $entry['date']->toIso8601String() }}">{{ $entry['date']->format('d M Y, g:i A T') }}</time></li>
            @endforeach
        </ol>
    @else
        <p class="mb-0">No dated updates are available for this order yet.</p>
    @endif
</section>
@if($order->payment && !$order->payment->paid_at && !$order->payment->released_at)<p><a class="btn btn-primary" href="{{ route('payment.show',$order->payment->reference) }}">Complete / check card payment</a></p>@endif
@include('partials.transfer-receipt')
<article class="customer-receipt">
<header class="customer-receipt-brand"><img src="{{ $siteSettings?->logoUrl() ?? asset('logo.png') }}" alt="Mamma Mia Cucina"><div><h2>Mamma Mia Cucina</h2><p>ITALIAN TRADITION. MOMENTS TO SAVOUR.</p><small>mammamiacucina.ca</small></div></header>
<div class="customer-receipt-title"><div><p class="receipt-eyebrow">YOUR ITALIAN FAVOURITES</p><h2>Order Confirmation</h2></div><div class="receipt-meta"><strong>{{ $order->number }}</strong><span>{{ \App\Support\BusinessTime::format($order->ordered_at,'d F Y, H:i T') }}</span><span class="receipt-status">{{ $statusLabel }}</span></div></div>
<div class="customer-receipt-details"><section><h3>Customer & {{ $order->fulfillment==='pickup'?'Pick up':'Delivery' }}</h3><strong>{{ $order->first_name }} {{ $order->last_name }} <x-business-customer-icon :customer="$order->customer" /></strong>@if($order->fulfillment!=='pickup')<address>{{ $order->address }}<br>{{ $order->city }}, {{ $order->province }} {{ $order->postal_code }}<br>{{ $order->country }}</address>@endif<p>{{ $order->email }}<br>{{ $order->phone }}</p></section><section><h3>Payment Details</h3><strong>{{ $order->payment_label }}</strong><p>Payment status: {{ $order->payment_status_label }}<br>Currency: CAD
@if($order->payment)<br>Transaction: {{ $order->payment->transaction_id ?: 'Awaiting confirmation' }}@endif</p><p class="receipt-muted">Payment collection is shown by the payment status above.</p></section></div>
<div class="receipt-table-wrap"><table><thead><tr><th>Product</th><th>Qty</th><th>Unit price</th><th>Amount</th></tr></thead><tbody>@foreach($order->items as $item)<tr><td>{{ $item->name }}</td><td>{{ $item->quantity }}</td><td>${{ number_format($item->unit_cents/100,2) }}</td><td>${{ number_format($item->line_cents/100,2) }}</td></tr>@endforeach</tbody></table></div>
@if($order->fulfillment === 'pickup' && $order->pickup_address)<p style="white-space:pre-line"><strong>Pickup address</strong><br>{{ $order->pickup_address }}</p>@endif
@include('partials.order-delivery')
<div class="receipt-totals"><div><span>Subtotal</span><strong>${{ number_format($order->subtotal_cents/100,2) }}</strong></div><div><span>{{ $order->fulfillment==='pickup'?'Pick up':'Delivery' }} @if($order->delivery_service) · {{ ucwords(str_replace("_", " ", $order->delivery_service)) }}@endif</span><span>{{ $order->delivery_cents===null?'To be confirmed':'$'.number_format($order->delivery_cents/100,2) }}</span></div>@foreach($order->tax_breakdown as $label => $tax)<div><span>{{ $label }}</span><span>{{ $tax===null?'To be confirmed':'$'.number_format($tax/100,2) }}</span></div>@endforeach @if($order->delivery_tax_basis_points !== null)<div><span>Delivery incl. tax</span><span>${{ number_format($order->delivery_total_cents/100,2) }}</span></div>@endif<div class="receipt-grand-total"><strong>Total (CAD)</strong><strong>{{ $order->final_total_cents===null?'To be confirmed':'$'.number_format($order->final_total_cents/100,2) }}</strong></div>@if($order->final_total_cents!==null)<div><span>{{ $order->balance_cents<0?'Refund due':'Amount due' }}</span><strong>${{ number_format(abs($order->balance_cents)/100,2) }}</strong></div>@endif</div>
@if($order->notes)<section class="receipt-notes"><h3>Order Notes</h3><p>{{ $order->notes }}</p></section>@endif
<footer class="customer-receipt-footer"><h3>Thank you for choosing Mamma Mia Cucina.</h3><p>A little Italy, a lot of love.<br>Please keep your order number for any enquiries.</p></footer>
</article>
@endsection
