@php
$money = fn($value) => $value===null?'Unconfirmed':($value<0?'−':'').'$'.number_format(abs($value)/100,2);
$total = $order->final_total_cents;
@endphp
<h2>{{ $order->customer_display_name }} <x-business-customer-icon :customer="$order->customer" /></h2>
<p>{{ $order->number }}@if(filled($order->customer?->business_name)) · Contact: {{ $order->first_name }} {{ $order->last_name }}@endif</p>
@if(auth()->user()->hasAdminPermission('payments.manage'))
@include('admin.orders.payment')
@endif
<p>{{ $order->status_label }} · {{ $order->email }}</p>
<p><strong>Order payment method:</strong> {{ $order->payment_label }}<br>
<strong>{{ $recordedMethods && $order->payment_status === 'paid' && $order->balance_cents !== null && $order->balance_cents <= 0 ? 'Paid by' : 'Recorded payments' }}:</strong>
    {{ $recordedMethods ? implode(' / ', $recordedMethods) : 'No net payments' }}</p>
<div class="report-kpis">@foreach(['Order total'=>$total,'Net received'=>$order->net_received_cents,'Amount due'=>$total===null?null:max(0,$order->balance_cents),'Refund due'=>$total===null?null:max(0,-$order->balance_cents)] as $label=>$amount)<div class="report-kpi"><span>{{ $label }}</span><strong>{{ $money($amount) }}</strong><small>CAD</small></div>@endforeach</div>
<div class="report-detail-grid"><div><h3>Order amounts</h3><p>Products: {{ $money($order->subtotal_cents) }}<br>Delivery: {{ $money($order->delivery_cents) }}@foreach($order->tax_breakdown as $label => $tax)<br>{{ $label }}: {{ $money($tax) }}@endforeach @if($order->delivery_tax_basis_points !== null)<br>Delivery incl. tax: {{ $money($order->delivery_total_cents) }}@endif</p></div><div><h3>{{ ucfirst($order->fulfillment) }}</h3><p>Planned: {{ $order->fulfillment_date?:'Unscheduled' }}<br>{{ $order->address }}<br>{{ $order->city }} {{ $order->postal_code }}<br>{{ $order->phone }}</p></div></div>
@if(auth()->user()->hasAdminPermission('orders.manage') && !in_array($order->status,['cancelled','completed','delivered']))
<form class="report-schedule" action="{{ route('admin.reports.schedule',$order) }}" method="post">@csrf<input type="hidden" name="revision" value="{{ $order->revision }}"><label>Planned delivery / pickup date<input class="form-control" type="date" name="fulfillment_date" value="{{ $order->fulfillment_date }}"></label><button class="btn btn-primary">Save planned date</button><small>Leave blank to mark unscheduled. This does not change payment or dispatch status.</small></form>
@endif
<h3>Order items</h3><div style="overflow-x:auto"><table class="report-table"><thead><tr><th>Product</th><th>Quantity</th><th>Line total CAD</th></tr></thead><tbody>@foreach($order->items as $item)<tr><td>{{ $item->name }}</td><td>{{ \App\Support\NumberDisplay::quantity($item->quantity) }}</td><td>{{ $money($item->line_cents) }}</td></tr>@endforeach</tbody></table></div>
<h3>Recorded payment history</h3><p class="report-note">Up to 100 most recent entries. Historic entries without a recorded date appear as “Date unavailable”. Refund dates are entry dates, not bank settlement dates.</p>
<div style="overflow-x:auto"><table class="report-table"><thead><tr><th>Recorded date</th><th>Entry / method</th><th>Reference</th><th>Amount CAD</th></tr></thead><tbody>@forelse($movements as $entry)<tr><td>{{ \App\Services\BusinessReports::movementDate($entry->occurred_at)?:'Date unavailable' }}</td><td>{{ $entry->entry_type }}<small>{{ $entry->method }} · {{ $entry->provider }}</small></td><td>{{ $entry->reference?:'—' }}</td><td>{{ $entry->amount_cents>0?'+':'' }}{{ $money($entry->amount_cents) }}</td></tr>@empty<tr><td colspan="4">No recorded payments. A receipt awaiting approval is not a received payment.</td></tr>@endforelse</tbody></table></div>
<p class="mt-4"><a class="btn btn-outline-primary" href="{{ route('admin.orders.show',$order) }}">Open full order</a> <a class="btn btn-outline-primary" href="{{ route('admin.orders.payments',$order) }}">Payments & receipts</a></p>
