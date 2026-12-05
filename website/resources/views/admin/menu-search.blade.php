<dialog class="mmc-menu-search" id="admin-menu-search" aria-labelledby="admin-menu-search-title">
    <header class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="mb-0" id="admin-menu-search-title">Go to a page</h2>
        <button type="button" class="btn btn-outline-primary" data-menu-search-close aria-label="Close menu search">×</button>
    </header>
    <label class="sr-only" for="admin-menu-query">Search the admin menu</label>
    <input class="form-control" id="admin-menu-query" type="search" placeholder="Search the admin menu" autocomplete="off" autofocus>
    <ul class="mmc-menu-search-results" aria-label="Matching pages"></ul>
    <p class="text-muted mb-0 mt-3" data-menu-search-empty hidden>No matching pages.</p>
</dialog>
<script src="{{ asset('admin-assets/menu-search.js') }}?v={{ filemtime(public_path('admin-assets/menu-search.js')) }}" defer></script>
