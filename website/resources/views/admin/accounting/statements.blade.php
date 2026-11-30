@extends('admin.layout')
@section('title', 'Customer Statements')
@section('content')
<p><a href="{{ route('admin.accounting.index') }}">← Accounting Reports</a></p>
<section class="panel panel-content">
    <p>Select one or more customers with outstanding invoices to print, download, or email their statements.</p>
    @error('customers')<p class="alert alert-danger" role="alert">{{ $message }}</p>@enderror
    @if($rows->isEmpty())
        <p>There are no customer accounts with outstanding invoices.</p>
    @else
        <form method="post" action="{{ route('admin.accounting.statements.print') }}" rel="noopener" data-statement-selection>
            @csrf
            <div class="mb-3 d-flex align-items-center flex-wrap" style="gap:8px">
                <span class="mr-2" aria-live="polite" data-selection-count hidden></span>
                <button class="btn btn-outline-primary" type="submit" name="selection" value="selected" formtarget="_blank" data-needs-selection>Print Selected</button>
                <button class="btn btn-outline-primary" type="submit" name="selection" value="all" formtarget="_blank">Print All with a Balance</button>
                <button class="btn btn-outline-primary" type="submit" name="selection" value="selected" formaction="{{ route('admin.accounting.statements.export', 'pdf') }}" data-needs-selection>Export PDF</button>
                <button class="btn btn-outline-primary" type="submit" name="selection" value="selected" formaction="{{ route('admin.accounting.statements.export', 'xlsx') }}" data-needs-selection>Export Excel</button>
                @if(auth()->user()->hasAdminPermission('customers.invoice-email'))
                    <button class="btn btn-primary" type="submit" name="selection" value="selected" formaction="{{ route('admin.accounting.statements.review-email') }}" data-needs-selection>Email Statements</button>
                @endif
            </div>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th scope="col"><label class="mb-0" data-select-all-label hidden><input type="checkbox" data-select-all> Select all</label><noscript>Select</noscript></th><th scope="col">Account</th><th scope="col">Customer</th><th scope="col">Balance owing</th><th scope="col">Statement</th></tr></thead>
                    <tbody>
                    @foreach($rows as $row)
                        <tr>
                            <td><input type="checkbox" name="customers[]" value="{{ $row['customer_id'] }}" aria-label="Select {{ $row['name'] }}" @checked(in_array($row['customer_id'], (array) old('customers', [])))></td>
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
@if($rows->isNotEmpty())
    <script defer src="{{ asset('admin-assets/customer-statements.js') }}?v={{ filemtime(public_path('admin-assets/customer-statements.js')) }}"></script>
@endif
@endsection
