@extends('admin.layout')
@section('title', 'Review Statement Emails')
@section('content')
<p><a href="{{ route('admin.accounting.statements.index') }}">← Customer Statements</a></p>
<section class="panel panel-content">
    <h2>Recipients</h2>
    <p>Each recipient will receive a separate email with their own Statement of Account PDF.</p>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th scope="col">Account</th><th scope="col">Customer</th><th scope="col">Email address</th><th scope="col">Balance owing</th></tr></thead>
            <tbody>
            @foreach($statements as $statement)
                @php($customer = $statement['customer'])
                <tr>
                    <td>#{{ $customer->id }}</td>
                    <td><strong>{{ $customer->business_name ?: $customer->name }}</strong> <x-business-customer-icon :customer="$customer" /></td>
                    <td>@if($statement['recipient']){{ $statement['recipient'] }}@else<span class="text-danger">Skipped · No valid email address</span>@endif</td>
                    <td>CAD {{ number_format($statement['total'] / 100, 2) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @if($example)
        <div class="mt-3">
            <h2>Email preview</h2>
            <p><strong>{{ $example['subject'] }}</strong></p>
            <div class="text-break" style="white-space:pre-wrap">{{ $example['body'] }}</div>
        </div>
        <form class="mt-4" method="post" action="{{ route('admin.accounting.statements.email') }}">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <button type="submit" class="btn btn-primary">Queue {{ count($recipients) }} {{ \Illuminate\Support\Str::plural('statement email', count($recipients)) }}</button>
        </form>
    @else
        <p class="alert alert-warning mb-0">No selected customer has a valid email address.</p>
    @endif
</section>
@endsection
