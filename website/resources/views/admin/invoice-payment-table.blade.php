@php
    $outstanding = $filter === 'outstanding';
    $money = static fn ($cents) => ($cents < 0 ? '-' : '').'CAD $'.number_format(abs($cents) / 100, 2);
@endphp
<div class="table-responsive">
    <table class="table account-table{{ $outstanding ? ' invoice-outstanding-table' : '' }}">
        <thead>
            <tr>
                <th scope="col">Customer</th>
                <th scope="col">Invoice / Order</th>
                <th scope="col">{{ $outstanding ? 'Invoice date' : 'Date' }}</th>
                <th scope="col">{{ $outstanding ? 'Due date' : 'Method' }}</th>
                <th scope="col" class="invoice-amount">{{ $outstanding ? 'Balance owing' : 'Amount' }}</th>
                @unless($outstanding)
                    <th scope="col">Status</th>
                    <th scope="col">Reference</th>
                @endunless
                @if($interactive)<th scope="col">Action</th>@endif
            </tr>
        </thead>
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
                    @if($outstanding)
                        <td>{{ $payment->due_on ?: '—' }}</td>
                    @else
                        <td>
                            {{ \App\Services\BusinessReports::PAYMENT_METHODS[$payment->method] ?? ucfirst($payment->method ?? '') }}
                            @if($payment->provider !== 'manual')<small class="d-block text-muted">{{ ucfirst($payment->provider) }}</small>@endif
                        </td>
                    @endif
                    <td class="invoice-amount">{{ $money($payment->amount_cents) }}</td>
                    @unless($outstanding)
                        <td>
                            @if($payment->entry_kind === 'attempt')
                                {{ \App\Models\InvoicePayment::STATUSES[$payment->status] }}
                            @else
                                {{ $payment->entry_kind === 'payment' ? 'Received' : $payment->entry_label }}
                            @endif
                            @if($payment->mode === 'sandbox')<small class="d-block text-muted">Test mode</small>@endif
                            @if($payment->attention && $payment->status === 'paid')<small class="d-block text-danger">Review flagged</small>@endif
                        </td>
                        <td>
                            {{ $payment->transaction_reference ?: '—' }}
                            @if($payment->receipt_number)<small class="d-block text-muted">{{ $payment->receipt_number }}</small>@endif
                        </td>
                    @endunless
                    @if($interactive)
                        <td>
                            @if($payment->checkout_reference)
                                <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.invoice-payments.show', $payment->checkout_reference) }}">View record</a>
                            @elseif($canViewOrderPayments)
                                <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.orders.payments', $payment->order_id) }}">View payments</a>
                            @endif
                        </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ ($outstanding ? 5 : 7) + (int) $interactive }}">No invoice payments match this filter.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@foreach($totals as $label => $amount)
    <p class="invoice-report-total text-right font-weight-bold"><span>{{ $label }}</span> <strong>{{ $money($amount) }}</strong></p>
@endforeach
