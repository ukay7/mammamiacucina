<div @class(['tab-pane fade', 'show active' => $activeTab === 'quotations']) id="customer-quotations" role="tabpanel" aria-labelledby="customer-tab-quotations">
    <div class="d-flex flex-wrap align-items-center justify-content-between mb-3">
        <h3 class="my-1">Quotations</h3>
        @if($canManageQuotations)
            <a class="btn btn-primary my-1" href="{{ route('admin.quotations.create', ['customer_id' => $customer->id]) }}">
                <i class="fas fa-plus mr-1" aria-hidden="true"></i>New quotation
            </a>
        @endif
    </div>

    @if($quotations->total() === 0)
        <p class="text-muted mb-0">No quotations yet.</p>
    @else
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr><th scope="col">Quotation</th><th scope="col">Created</th><th scope="col">Valid until</th><th scope="col" class="text-right">Total (CAD)</th></tr>
                </thead>
                <tbody>
                    @foreach($quotations as $quotation)
                        <tr>
                            <th scope="row"><a href="{{ route('admin.quotations.show', $quotation) }}">{{ $quotation->number }}</a></th>
                            <td>{{ \App\Support\BusinessTime::format($quotation->created_at, 'd M Y') }}</td>
                            <td>{{ $quotation->due_date->format('d M Y') }}</td>
                            <td class="text-right">${{ number_format($quotation->total_cents / 100, 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $quotations->withQueryString()->appends('tab', 'quotations')->fragment('customer-quotations')->links() }}
    @endif
</div>
