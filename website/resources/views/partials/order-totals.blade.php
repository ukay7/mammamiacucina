@include('partials.order-commercial')
@include('partials.order-delivery')
<div class="mmc-order-totals"><p><strong>Product subtotal (CAD): ${{ number_format($order->subtotal_cents/100,2) }}</strong></p>
<p>{{ $order->fulfillment==='pickup'?'Pick up':'Delivery' }}: {{ $order->delivery_cents===null?'To be confirmed':'$'.number_format($order->delivery_cents/100,2) }}
    @foreach($order->tax_breakdown as $label => $tax)
        <br>{{ $label }}: {{ $tax===null?'To be confirmed':'$'.number_format($tax/100,2) }}
    @endforeach
    @if($order->delivery_tax_basis_points !== null)
        <br>Delivery incl. tax: ${{ number_format($order->delivery_total_cents/100,2) }}
    @endif
</p>
@if($order->final_total_cents!==null)<p><strong>Final total (CAD): ${{ number_format($order->final_total_cents/100,2) }}</strong></p>@else<p>Delivery charges and tax will be confirmed separately.</p>@endif
<p>Payment: {{ $order->payment_method }} · {{ $order->payment_status_label }}</p>
@if($order->status==='cancelled')<p><strong>Order cancelled — no payment due.</strong></p>@elseif($order->final_total_cents!==null)<p><strong>Amount due: ${{ number_format(max(0,$order->balance_cents)/100,2) }}</strong></p>@endif @if($order->balance_cents<0)<p><strong>Refund due: ${{ number_format(-$order->balance_cents/100,2) }}</strong></p>@endif</div>
