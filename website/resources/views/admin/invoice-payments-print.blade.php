<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Invoice Payments — {{ $filterLabel }}</title>
    <style>
        body{max-width:1200px;margin:30px auto;padding:0 20px;color:#30271e;font:11px/1.4 'DejaVu Sans',Arial,sans-serif}
        h1{border-bottom:2px solid #b98c45;padding-bottom:8px;margin:0 0 8px;font-size:22px}
        h2{font-size:15px;margin:0 0 4px}
        .report-toolbar{margin:0 0 12px}
        .report-meta{color:#645346;margin:0 0 12px}
        table{width:100%;border-collapse:collapse;table-layout:fixed}
        thead{display:table-header-group}
        th,td{padding:5px 6px;text-align:left;border-bottom:1px solid #e0ccb1;vertical-align:top;word-wrap:break-word}
        th{background:#f7f0e6}
        tr{page-break-inside:avoid}
        th:first-child{width:20%}
        th:nth-child(2){width:18%}
        th:nth-child(3){width:15%}
        th:nth-child(4){width:10%}
        th:nth-child(5){width:14%}
        th:nth-child(6){width:11%}
        .invoice-outstanding-table th{width:20%}
        .d-block{display:block}
        small{font-size:9px;color:#645346}
        .invoice-amount{text-align:right;white-space:nowrap}
        .invoice-report-total{margin:10px 0 0;text-align:right;page-break-inside:avoid}
        .invoice-report-total strong{display:inline-block;min-width:115px}
        @page{size:A4 landscape;margin:12mm}
        @media print{body{margin:0;padding:0}.report-toolbar{display:none}}
    </style>
</head>
<body>
    @unless($isPdf)
        <div class="report-toolbar"><button type="button" onclick="window.print()">Print</button></div>
    @endunless
    <h1>Invoice Payments</h1>
    <h2>{{ $filterLabel }}</h2>
    <p class="report-meta">{{ $description }}<br>As of {{ \App\Support\BusinessTime::format(now()) }}</p>
    @include('admin.invoice-payment-table', ['interactive' => false])
</body>
</html>
