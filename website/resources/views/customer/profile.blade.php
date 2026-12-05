@extends('admin.layout')
@section('title','My Profile')
@include('customer.account-style')
@section('content')
<div class="panel panel-content" style="max-width:900px">
<h2>{{ $customer->business_name ?: $user->name }} <x-business-customer-icon :customer="$customer" /></h2>
<div class="account-two-col my-3">
    <section aria-labelledby="profile-contact">
        <h3 id="profile-contact">Contact details</h3>
        <dl class="account-key-values">
            <dt>Full name</dt><dd>{{ $user->name }}</dd>
            <dt>Primary email</dt><dd>{{ $user->email }}</dd>
            <dt>Alternate email</dt><dd>{{ $customer->alternate_email ?: '—' }}</dd>
            <dt>Phone number</dt><dd>{{ $user->phone ?: '—' }}</dd>
            <dt>Account type</dt><dd>{{ $user->account_type === 'business' ? 'Business owner' : 'Individual' }}</dd>
        </dl>
    </section>
    <section aria-labelledby="profile-address">
        <h3 id="profile-address">Saved delivery address</h3>
        <dl class="account-key-values">
            @foreach(['address' => 'Street address', 'city' => 'City', 'province' => 'Province / State', 'postal_code' => 'Postal code', 'country' => 'Country'] as $field => $label)
                <dt>{{ $label }}</dt><dd>{{ $customer->$field ?: '—' }}</dd>
            @endforeach
        </dl>
    </section>
</div>
@if($user->account_type === 'business')
    <section class="mb-3" aria-labelledby="profile-business">
        <h3 id="profile-business">Business details</h3>
        <dl class="account-key-values">
            @foreach(['business_bin' => 'BIN number', 'business_name' => 'Business name', 'business_phone' => 'Business contact number', 'business_email' => 'Business email'] as $field => $label)
                <dt>{{ $label }}</dt><dd>{{ $customer->$field ?: '—' }}</dd>
            @endforeach
        </dl>
    </section>
@endif
<a class="btn btn-outline-primary" href="{{ route('customer.orders') }}">My Orders</a>
</div>
@if($changes->isNotEmpty())
<section class="panel panel-content mt-4" id="profile-requests">
    <h2>Recent profile change requests</h2>
    <div class="table-responsive"><table class="table account-table">
        <thead><tr><th scope="col">Request</th><th scope="col">Requested changes</th><th scope="col">Status</th></tr></thead>
        <tbody>@foreach($changes as $change)
            <tr><td>#{{ $change->id }}<small class="d-block">{{ \App\Support\BusinessTime::format($change->created_at) }}</small></td>
                <td>@foreach($change->proposed as $field => $value)<div>{{ \App\Services\CustomerProfileChanges::LABELS[$field] }} <strong>{{ $value ?? 'Clear this field' }}</strong></div>@endforeach</td>
                <td><strong>{{ \App\Models\CustomerProfileRequest::STATUSES[$change->status] }}</strong>
                    @if($change->reviewed_at)<small class="d-block">{{ \App\Support\BusinessTime::format($change->reviewed_at) }}</small>@endif
                    @if($change->review_note)<p class="account-message mb-0">{{ $change->review_note }}</p>@endif</td></tr>
        @endforeach</tbody>
    </table></div>
</section>
@endif
<div class="panel panel-content mt-4" id="customer-documents">@include('partials.customer-documents')</div>
@endsection
