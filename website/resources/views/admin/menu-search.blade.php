@php
    $canFindDocuments = auth()->user()->hasAdminPermission('accounting.view')
        && \App\Services\AdminNavigation::allowed(auth()->user(), \App\Services\AdminNavigation::nodes()['access.admin.accounting.index']);
    $canFindCustomers = auth()->user()->hasAdminPermission('orders.view')
        && \App\Services\AdminNavigation::allowed(auth()->user(), \App\Services\AdminNavigation::nodes()['access.admin.customers.index']);
    $searchLabel = $canFindDocuments ? 'Search by document number or page name' : 'Search the admin menu';
    if ($canFindCustomers) $searchLabel = $canFindDocuments ? 'Search customers, documents or pages' : 'Search customers or pages';
@endphp
<dialog class="mmc-menu-search" id="admin-menu-search" aria-labelledby="admin-menu-search-title"
        @if($canFindCustomers) data-customer-search="{{ route('admin.customers.suggestions') }}" @endif
        @if($canFindDocuments) data-document-report="{{ route('admin.accounting.report', 'documents') }}" @endif>
    <header class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="mb-0" id="admin-menu-search-title">{{ $canFindDocuments ? 'Find a document or page' : 'Go to a page' }}</h2>
        <button type="button" class="btn btn-outline-primary" data-menu-search-close aria-label="Close menu search">×</button>
    </header>
    <label class="sr-only" for="admin-menu-query">{{ $searchLabel }}</label>
    <input class="form-control" id="admin-menu-query" type="search" placeholder="{{ $searchLabel }}" autocomplete="off" maxlength="150" autofocus>
    <ul class="mmc-menu-search-results" aria-label="Search results"></ul>
    <p class="text-muted mb-0 mt-3" data-menu-search-empty hidden>No matching pages.</p>
</dialog>
<script src="{{ asset('admin-assets/menu-search.js') }}?v={{ filemtime(public_path('admin-assets/menu-search.js')) }}" defer></script>
