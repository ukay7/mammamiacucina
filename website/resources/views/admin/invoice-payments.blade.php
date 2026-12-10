@extends('admin.layout')
@section('title', 'Invoice Payments')
@include('customer.account-style')
@section('content')
<section class="panel panel-content">
    @php($query = $filter ? ['status' => $filter] : [])
    <div class="d-flex flex-wrap align-items-end justify-content-between mb-3">
        <form class="account-filters mb-0" method="get" action="{{ route('admin.invoice-payments.index') }}">
            <label>Show
                <select name="status" class="form-control">
                    <option value="">All payments</option>
                    @if($canViewOrderPayments)
                        @foreach(\App\Services\InvoicePaymentHistory::FILTERS as $key => $label)
                            <option value="{{ $key }}" @selected($filter === $key)>{{ $label }}</option>
                        @endforeach
                    @endif
                    <optgroup label="Card checkout status">
                        @foreach(\App\Models\InvoicePayment::STATUSES as $key => $label)
                            <option value="{{ $key }}" @selected($filter === $key)>{{ $key === 'paid' && $canViewOrderPayments ? 'Paid / received' : $label }}</option>
                        @endforeach
                    </optgroup>
                </select>
            </label>
            <button class="btn btn-primary" type="submit">Filter</button>
        </form>
        <div class="account-actions">
            <a class="btn btn-outline-primary" href="{{ route('admin.invoice-payments.index', $query + ['format' => 'pdf']) }}">Export PDF</a>
            <a class="btn btn-outline-primary" href="{{ route('admin.invoice-payments.index', $query + ['format' => 'print']) }}" target="_blank" rel="noopener">Print</a>
        </div>
    </div>
    <p class="text-muted">{{ $description }}</p>
    @include('admin.invoice-payment-table', ['interactive' => true])
    {{ $payments->links() }}
</section>
@endsection
