<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Orders &amp; Sales</title>
    <link rel="stylesheet" href="{{ asset('admin-assets/reports.css') }}?v={{ filemtime(public_path('admin-assets/reports.css')) }}">
    <style>
        @page{size:A4 landscape;margin:11mm}
        body{color:#30271e;background:#fff;font:12px/1.35 Arial,sans-serif;margin:20px auto;padding:0 14px;max-width:1350px}
        h1{font-size:21px;margin:12px 0 3px}.sales-print-filters{margin:0 0 8px}
        .report-kpis{grid-template-columns:repeat(7,minmax(0,1fr));margin:8px 0 12px;gap:4px}
        .report-kpi{padding:6px;border-radius:3px;gap:2px;font-size:10px}.report-kpi strong{font-size:14px}.report-kpi small{display:none}
        .report-table{white-space:normal;font-size:10px}.report-table th,.report-table td{padding:5px;text-align:left;vertical-align:top}
        .report-table th{font-size:9px;letter-spacing:0}.report-order-party{min-width:110px}.report-table .report-customer-name{font-size:12px}
        .report-table small{max-width:none;white-space:normal}.report-pill{padding:0;font-size:10px;background:transparent}
        thead{display:table-header-group}tr{break-inside:avoid;page-break-inside:avoid}
        @media print{body{margin:0;padding:0;max-width:none}.sales-print-action{display:none}.report-kpis{break-inside:avoid}body{-webkit-print-color-adjust:exact;print-color-adjust:exact}}
    </style>
</head>
<body>
@php
    $print = true;
    $cash = false;
    $money = fn ($value) => $value === null ? 'Unconfirmed' : ($value < 0 ? '-' : '').'$'.number_format(abs($value) / 100, 2);
    $labels = \App\Services\BusinessReports::PAYMENT_METHODS;
@endphp
<button class="sales-print-action" type="button" onclick="window.print()">Print / Save PDF</button>
<h1>Orders &amp; Sales</h1>
<p class="sales-print-filters">{{ $filters['from'] }} to {{ $filters['to'] }} · {{ $rows->count() }} matching orders
    @if(!empty($filters['method'])) · Order method {{ $labels[$filters['method']] }}@endif
    @if(!empty($filters['source'])) · {{ strtoupper($filters['source']) }}@endif
    @if(!empty($filters['q'])) · Search {{ $filters['q'] }}@endif
</p>
<p>Order dates match the selected filters. Payments and balances are current.</p>
@include('admin.reports.business-totals')
@include('admin.reports.business-table')
</body>
</html>
