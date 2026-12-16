@extends('admin.layout')
@section('title', $title)
@include('customer.account-style')
@section('content')
<p><a href="{{ route('admin.accounting.index') }}">← Accounting Reports</a></p>
<section class="panel panel-content">
    <p>{{ $description }}</p>
    <form class="account-filters" method="get" action="{{ route('admin.accounting.report', $kind) }}">
        @foreach($active as $key)
            @php
                $label = match ($key) {
                    'to' => in_array('from', $active) ? 'To' : 'As of', 'customer' => 'Customer #', 'product' => 'Product ID',
                    'method' => 'Payment method', 'document_number' => 'Document or cheque number', 'document_type' => 'Document type', 'invoice_status' => 'Invoice status',
                    'payment_status' => 'Payment status', 'transaction' => 'Transaction type', default => ucfirst($key),
                };
                $choices = match ($key) {
                    'source' => ['auto' => 'Automatic', 'payments' => 'Recorded customer payments', 'ledger' => 'Imported cash and bank journals'],
                    'supplier' => $suppliers, 'category' => $categories,
                    'method' => ['cash' => 'Cash', 'card' => 'Card', 'paypal' => 'PayPal', 'etransfer' => 'E-transfer', 'cheque' => 'Cheque', 'credit' => 'Customer credit'],
                    'document_type' => \App\Services\AccountingDocuments::TYPES,
                    'transaction' => ['payment' => 'Payment', 'refund' => 'Refund', 'reversal' => 'Reversal', 'bounced_cheque' => 'Bounced cheque', 'correction_debit' => 'Method correction debit', 'correction_credit' => 'Method correction credit'],
                    'payment_status' => ['unpaid' => 'Unpaid', 'pending' => 'Pending', 'paid' => 'Paid', 'partially_refunded' => 'Partially refunded', 'refunded' => 'Refunded', 'failed' => 'Failed', 'cancelled' => 'Cancelled', 'review' => 'Under review'],
                    'invoice_status' => ['outstanding' => 'Outstanding', 'settled' => 'No balance due'] + ($kind === 'sales' ? ['issued' => 'Issued', 'not_issued' => 'Not issued'] : []),
                    default => null,
                };
            @endphp
            <label>{{ $label }}
                @if($choices !== null)
                    <select class="form-control" name="{{ $key }}">
                        @unless($key === 'source')<option value="">All</option>@endunless
                        @foreach($choices as $value => $name)<option value="{{ $value }}" @selected((string) ($filters[$key] ?? '') === (string) $value)>{{ $name }}</option>@endforeach
                    </select>
                @elseif($key === 'document_number')
                    <input class="form-control" name="document_number" type="text" maxlength="150" value="{{ $filters[$key] ?? '' }}">
                @else
                    <input class="form-control" name="{{ $key }}" type="{{ in_array($key, ['from', 'to']) ? 'date' : 'number' }}"
                        @if(in_array($key, ['customer', 'product'])) min="1" @endif value="{{ $filters[$key] ?? '' }}">
                @endif
            </label>
        @endforeach
        <button class="btn btn-primary" type="submit">Run report</button>
        <button class="btn btn-outline-primary" type="submit" name="format" value="csv">Export CSV</button>
        <button class="btn btn-outline-primary" type="submit" name="format" value="print" formtarget="_blank">Print / Save PDF</button>
        <a class="btn btn-outline-primary" href="{{ route('admin.accounting.report', $kind) }}">Reset filters</a>
    </form>
    @include('admin.accounting.table', ['rows' => $paginator])
    {{ $paginator->links() }}
</section>
@if($payableInvoices)
    @php($etransferEmail = (\App\Models\GeneralSetting::find(1) ?? new \App\Models\GeneralSetting)->eTransferEmail())
    <style>
        .invoice-payment { width:min(690px,94vw); max-height:90vh; padding:24px; border:1px solid #dec9a8; border-radius:10px; background:#fffaf1; color:inherit }
        .invoice-payment::backdrop { background:rgba(12,28,51,.55) }
        .invoice-payment .fields { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(240px,100%),1fr)); gap:12px }
        .invoice-payment label { display:block }
    </style>
    @foreach($payableInvoices as $payment)
        <dialog class="invoice-payment" id="pay-invoice-{{ $payment['invoice']->id }}" aria-labelledby="invoice-title-{{ $payment['invoice']->id }}">
            <form method="dialog" class="float-right"><button type="submit" class="btn btn-sm btn-outline-primary">Close</button></form>
            @include('admin.orders.settlement-form', $payment)
        </dialog>
    @endforeach
    <script>
        document.querySelectorAll('[data-pay-invoice]').forEach(button => {
            button.addEventListener('click', () => document.getElementById(button.getAttribute('aria-controls')).showModal());
        });
    </script>
@endif
@endsection
