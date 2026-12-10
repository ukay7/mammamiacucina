@extends('admin.layout')
@section('title', 'Invoice Payments')
@include('customer.account-style')
@section('content')
<section class="panel panel-content">
    <form class="account-filters" method="get" action="{{ route('admin.invoice-payments.index') }}">
        <label>Status
            <select name="status" class="form-control">
                <option value="">All payments</option>
                @foreach(\App\Models\InvoicePayment::STATUSES as $key => $label)
                    <option value="{{ $key }}" @selected($filter === $key)>{{ $key === 'paid' && $canViewOrderPayments ? 'Paid / received' : $label }}</option>
                @endforeach
            </select>
        </label>
        <button class="btn btn-primary" type="submit">Filter</button>
    </form>
    <p class="text-muted">
        @if($canViewOrderPayments)Received amounts show the original payment or its allocation to each invoice.@endif
        Card attempts show the amount requested.
    </p>
    <div class="table-responsive">
        <table class="table account-table">
            <thead><tr><th>Customer</th><th>Invoice / Order</th><th>Date</th><th>Method</th><th>Amount</th><th>Status</th><th>Reference</th><th>Action</th></tr></thead>
            <tbody>
                @forelse($payments as $payment)
                    <tr>
                        <td>
                            {{ \App\Services\BusinessReports::customerName($payment) ?: '—' }}
                            @if($payment->customer_id)<small class="d-block text-muted">Customer #{{ $payment->customer_id }}</small>@endif
                        </td>
                        <td>
                            @foreach($payment->invoices as $invoice)<span class="d-block">{{ $invoice }}</span>@endforeach
                            @if($payment->order_number)
                                <small class="d-block text-muted">{{ mb_strtoupper($payment->order_number) }}</small>
                            @elseif(!$payment->invoices)
                                —
                            @endif
                        </td>
                        <td>{{ \App\Services\BusinessReports::movementDate($payment->occurred_at) ?: '—' }}</td>
                        <td>
                            {{ \App\Services\BusinessReports::PAYMENT_METHODS[$payment->method] ?? ucfirst($payment->method ?? '') }}
                            @if($payment->provider !== 'manual')<small class="d-block text-muted">{{ ucfirst($payment->provider) }}</small>@endif
                        </td>
                        <td>CAD ${{ number_format($payment->amount_cents / 100, 2) }}</td>
                        <td>
                            {{ $payment->checkout_reference ? \App\Models\InvoicePayment::STATUSES[$payment->status] : 'Received' }}
                            @if($payment->mode === 'sandbox')<small class="d-block text-muted">Test mode</small>@endif
                            @if($payment->attention && $payment->status === 'paid')<small class="d-block text-danger">Review flagged</small>@endif
                        </td>
                        <td>
                            {{ $payment->transaction_reference ?: '—' }}
                            @if($payment->receipt_number)<small class="d-block text-muted">{{ $payment->receipt_number }}</small>@endif
                        </td>
                        <td>
                            @if($payment->checkout_reference)
                                <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.invoice-payments.show', $payment->checkout_reference) }}">View record</a>
                            @elseif($canViewOrderPayments)
                                <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.orders.payments', $payment->order_id) }}">View payments</a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8">No invoice payments match this filter.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $payments->links() }}
</section>
@endsection
