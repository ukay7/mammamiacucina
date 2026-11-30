<table class="report-table">
    <thead><tr>
        @if($kind === 'customers')
            <th>Customer</th><th>Orders</th><th>Order value</th><th>Net received</th><th>Amount due</th><th>Refund due</th>
        @elseif($kind === 'methods')
            <th>Method / provider</th><th>Transactions</th><th>Orders</th><th>Received</th><th>Refunded</th><th>Reversed</th><th>Method adjustments</th><th>Net collected</th>
        @elseif($kind === 'payments')
            <th>Recorded date</th><th>Order / customer</th><th>Method / provider</th><th>Entry</th><th>Amount CAD</th><th>Reference</th>
        @else
            <th>Customer / order</th><th>{{ $kind === 'fulfilment' ? 'Planned date' : 'Order date' }}</th><th>Status</th><th>Order method / source</th>
            @if($kind === 'sales')<th>Recorded payments</th>@endif
            <th>Order total</th><th>Net received</th><th>Amount due</th><th>Refund due</th>
        @endif
    </tr></thead>
    <tbody>
    @forelse($rows as $row)
        <tr>
        @if($kind === 'customers')
            <td>
                <a href="{{ route('admin.reports.business', ['kind' => 'sales'] + array_replace($linkFilters, ['customer' => $row->customer_id ? 'id:'.$row->customer_id : 'email:'.$row->guest_email])) }}">
                    @if($row->customer_id)<strong class="d-block">#{{ $row->customer_id }}</strong>@endif
                    @include('admin.reports.customer-identity')
                </a>
                <small>{{ $row->email }}</small>
                @if($row->unpriced)<small>{{ $row->unpriced }} unconfirmed totals</small>@endif
            </td>
            <td>{{ $row->orders }}</td><td>{{ $money($row->value) }}
                @if($row->credits)<small>Credits: {{ $money($row->credits) }}</small><small>Adjusted: {{ $money($row->value - $row->credits) }}</small>@endif
            </td>
            <td>{{ $money($row->received) }}</td><td>{{ $money($row->due) }}</td><td>{{ $money($row->refund_due) }}</td>
        @elseif($kind === 'methods')
            <td><a href="{{ route('admin.reports.business', ['kind' => 'payments'] + array_replace($linkFilters, ['method' => $row->method, 'provider' => $row->provider])) }}">{{ $labels[$row->method] ?? $row->method }}</a><small>{{ ucfirst($row->provider) }}</small></td>
            <td>{{ $row->transactions }}</td><td>{{ $row->orders }}</td><td>{{ $money($row->received) }}</td><td>{{ $money($row->refunded) }}</td><td>{{ $money($row->reversed) }}</td><td>{{ $money($row->adjustments) }}</td><td>{{ $money($row->net) }}</td>
        @elseif($kind === 'payments')
            <td>{{ \App\Services\BusinessReports::movementDate($row->occurred_at) }}</td>
            <td>@include('admin.reports.customer-identity')<button type="button" class="report-link" data-report-order="{{ route('admin.reports.order', $row->order_id) }}">{{ $row->number }}</button></td>
            <td>{{ $labels[$row->method] ?? $row->method }}<small>{{ ucfirst($row->provider) }}</small></td>
            <td>{{ $row->entry_type }}</td><td>{{ $row->amount_cents > 0 ? '+' : '' }}{{ $money($row->amount_cents) }}</td><td>{{ $row->reference ?: '—' }}</td>
        @else
            <td class="report-order-party">
                @include('admin.reports.customer-identity')
                @if(empty($print))
                    <button type="button" class="report-link" data-report-order="{{ route('admin.reports.order', $row->id) }}">{{ $row->number }}</button>
                @else
                    <small>{{ $row->number }}@if(filled($row->business_name ?? null)) · Contact: {{ trim($row->first_name.' '.$row->last_name) }}@endif</small>
                @endif
            </td>
            <td>{{ $kind === 'fulfilment' ? ($row->fulfillment_date ?: 'Unscheduled') : \App\Support\BusinessTime::format($row->ordered_at, 'Y-m-d') }}
                @if($kind === 'fulfilment')<small>{{ ucfirst($row->fulfillment) }}</small>@endif
            </td>
            <td><span class="report-pill">{{ \App\Models\Order::STATUSES[$row->status] ?? $row->status }}</span><small>{{ ucfirst(str_replace('_', ' ', $row->payment_status)) }}</small></td>
            <td>{{ $labels[$row->payment_method] ?? $row->payment_method }}<small>{{ strtoupper($row->source) }}</small></td>
            @if($kind === 'sales')
                <td>
                    @forelse($recordedMethods[$row->id] ?? [] as $payment)
                        <div>{{ $row->payment_status === 'paid' && $row->balance_cents !== null && $row->balance_cents <= 0 ? 'Paid by ' : '' }}{{ $payment }}</div>
                    @empty
                        <span aria-label="No net payments">—</span>
                    @endforelse
                </td>
            @endif
            <td>{{ $money($row->total_cents) }}
                @if($row->credit_cents)<small>Credits: {{ $money($row->credit_cents) }}</small><small>Adjusted: {{ $money($row->adjusted_total_cents) }}</small>@endif
            </td>
            @foreach([1, -1] as $sign)
                @if($loop->first)<td>{{ $money($row->net_cents) }}</td>@endif
                @php($balance = $money($row->balance_cents === null ? null : max(0, $sign * $row->balance_cents)))
                <td>@if(empty($print))<button type="button" class="report-link" data-report-order="{{ route('admin.reports.order', $row->id) }}">{{ $balance }}</button>@else{{ $balance }}@endif</td>
            @endforeach
        @endif
        </tr>
    @empty
        <tr><td colspan="{{ $kind === 'sales' ? 9 : (in_array($kind, ['payments', 'customers']) ? 6 : 8) }}" class="report-empty">No matching records. Try another date range or reset the filters.@if($kind === 'fulfilment') Start with Unscheduled to assign planned dates.@endif</td></tr>
    @endforelse
    </tbody>
</table>
