@php
    $column = array_search('Customer #', $headers, true);
    $documentType = array_search('Document type', $headers, true);
    $reference = array_search('Reference', $headers, true);
    $balance = array_search('Current balance CAD', $headers, true);
    $canViewOrders = auth()->user()->hasAdminPermission('orders.view');
    $canViewCustomer = $column !== false && $canViewOrders
        && \App\Services\AdminNavigation::allowed(auth()->user(), \App\Services\AdminNavigation::nodes()['access.admin.customers.index']);
@endphp
<div class="table-responsive">
    <table class="table account-table">
        <thead><tr>@foreach($headers as $header)<th scope="col">{{ $header }}</th>@endforeach</tr></thead>
        <tbody>
            @forelse($rows as $row)
                @php($customerId = $column === false ? null : ($row[$column] ?? null))
                <tr>@foreach($row as $value)
                    <td @class(['report-number' => is_numeric($value) && strlen((string) $value) <= 16])>@if($headers[$loop->index] === 'PDF' && $value)<a href="{{ strtok($value, '?') }}">View document</a> · <a href="{{ $value }}">Download PDF</a>
                        @if(($kind ?? null) === 'documents' && $row[$documentType] === 'Invoice' && auth()->user()->hasAdminPermission('orders.manage'))
                            @if(isset($payableInvoices[$row[$reference]]))
                                <button class="btn btn-sm btn-primary ml-1" type="button" aria-haspopup="dialog"
                                    aria-controls="pay-invoice-{{ $payableInvoices[$row[$reference]]['invoice']->id }}"
                                    data-pay-invoice>Pay invoice</button>
                            @elseif($row[$balance] === '0.00')
                                <span class="ml-1">No balance due</span>
                            @endif
                        @endif
                        @elseif($customerId && $canViewCustomer && in_array($headers[$loop->index], ['Customer #', 'Customer'], true))<a href="{{ route('admin.customers.show', $customerId) }}">{{ $value }}</a>
                        @elseif($headers[$loop->index] === 'Order ID' && $value && $canViewOrders)<a href="{{ route('admin.orders.show', $value) }}">View order #{{ $value }}</a>
                        @else{{ $value === '' || $value === null ? '—' : $value }}@endif</td>
                @endforeach</tr>
            @empty
                <tr><td colspan="{{ count($headers) }}">No records match these filters.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
