@if ($paginator->hasPages())
    <div class="mmc-pagination">
        <small>Showing {{ number_format($paginator->firstItem() ?? 0) }} to {{ number_format($paginator->lastItem() ?? 0) }} of {{ number_format($paginator->total()) }} results</small>
        @include('pagination::bootstrap-4')
    </div>
@endif
