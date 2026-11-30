@extends('admin.layout')
@section('title', 'Customer Statements')
@section('content')
<p><a href="{{ route('admin.accounting.index') }}">← Accounting Reports</a></p>
<section class="panel panel-content">
    <p>Select customers with outstanding invoices. Each statement starts on a separate page and shows that customer’s open invoices and current balance.</p>
    @error('customers')<p class="alert alert-danger" role="alert">{{ $message }}</p>@enderror
    @if($rows->isEmpty())
        <p>There are no customer accounts with outstanding invoices.</p>
    @else
        <form method="post" action="{{ route('admin.accounting.statements.print') }}" target="_blank" rel="noopener">
            @csrf
            <div class="mb-3 d-flex flex-wrap" style="gap:8px">
                <button class="btn btn-primary" type="submit" name="selection" value="selected">Print Selected</button>
                <button class="btn btn-outline-primary" type="submit" name="selection" value="all">Print All with a Balance</button>
            </div>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th scope="col">Select</th><th scope="col">Account</th><th scope="col">Customer</th><th scope="col">Balance owing</th><th scope="col">Statement</th></tr></thead>
                    <tbody>
                    @foreach($rows as $row)
                        <tr>
                            <td><input type="checkbox" name="customers[]" value="{{ $row['customer_id'] }}" aria-label="Select {{ $row['name'] }}"></td>
                            <td>#{{ $row['customer_id'] }}</td>
                            <td><strong>{{ $row['name'] }}</strong> <x-business-customer-icon :business="$row['business']" /></td>
                            <td>CAD {{ number_format($row['amounts']['total'] / 100, 2) }}</td>
                            <td><a href="{{ route('admin.accounting.statements.show', $row['customer_id']) }}" target="_blank" rel="noopener">View</a> · <a href="{{ route('admin.accounting.statements.show', [$row['customer_id'], 'download' => 1]) }}">Download PDF</a></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </form>
    @endif
</section>
@endsection
