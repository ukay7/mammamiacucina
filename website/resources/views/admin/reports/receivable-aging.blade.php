@extends('admin.layout')
@section('title', 'Accounts Receivable Aging')
@section('content')
<section class="panel panel-content">
    @if(\App\Services\AdminNavigation::allowed(auth()->user(), \App\Services\AdminNavigation::nodes()['access.admin.accounting.index']))
        <a class="btn btn-outline-primary mb-3" href="{{ route('admin.accounting.statements.index') }}">Print Customer Statements</a>
    @endif
    @include('admin.reports.receivable-aging-table')
</section>
@endsection
