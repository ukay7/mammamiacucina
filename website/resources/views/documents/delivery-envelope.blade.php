<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Delivery Print {{ $doc['number'] }} - {{ $doc['brand']['name'] }}</title>
    @include('documents.style')
    <style>
        @page { size: 241.3mm 104.775mm; margin: 0; }
        .doc-toolbar, .envelope-help { max-width: 241.3mm; margin-left: auto; margin-right: auto; }
        .doc-toolbar { flex-wrap: wrap; }
        .envelope-help { font-size: 12px; color: #645346; }
        .envelope-wrap { position: relative; width: 241.3mm; height: 104mm; margin: 20px auto; overflow: hidden; background: white; }
        /* Preserve the artwork's native proportions and place the recipient inside its cream panel. */
        .envelope-background { position: absolute; top: 4.8mm; left: 0; width: 241.3mm; height: 95.17mm; z-index: 0; }
        .envelope-meta, .envelope-address, .envelope-footer { position: absolute; z-index: 1; }
        .envelope-meta { top: 12mm; right: 13mm; width: 70mm; text-align: right; }
        .envelope-meta h1 { font-size: 10px; letter-spacing: 1px; text-transform: uppercase; }
        .envelope-reference { font-size: 15px; font-weight: bold; text-transform: uppercase; }
        .envelope-date { font-size: 9px; }
        .envelope-address { top: 46.8mm; left: 49.5mm; width: 93mm; font-size: 12px; line-height: 1.25; overflow-wrap: anywhere; word-wrap: break-word; }
        .envelope-address h2 { margin: 0 0 3px; font-size: 10px; font-weight: bold; color: #645346; text-transform: uppercase; letter-spacing: .75px; }
        .envelope-name { font-size: 15px; font-weight: bold; }
        .envelope-account { font-weight: bold; }
        .envelope-schedule { margin-top: 3px; font-size: 10px; }
        .envelope-address-compact { font-size: 10px; line-height: 1.2; }
        .envelope-address-compact .envelope-name { font-size: 13px; }
        .envelope-address-compact .envelope-schedule { font-size: 9px; }
        .envelope-footer { right: 13mm; bottom: 3mm; }
        .envelope-footer .doc-registration { font-size: 8px; margin: 0; }
        @media screen { .envelope-preview { overflow-x: auto; } }
        @media print { .envelope-wrap { margin: 0; } .envelope-help { display: none; } }
        @if(!empty($pdf)) body, .envelope-wrap { background: transparent; } @endif
    </style>
</head>
<body>
    @if(empty($pdf))
        <div class="doc-toolbar"><a href="{{ $backUrl }}">Back to order</a><button type="button" onclick="window.print()">Print envelope</button><a href="{{ $downloadUrl }}">Download PDF</a></div>
        <p class="envelope-help">Envelope #10 / COM10 &middot; 9.5 &times; 4.125 inches &middot; Print at 100% / Actual size. Turn off browser headers and footers.</p>
    @endif
    @php($compact = mb_strlen(implode(' ', array_merge($doc['identity'], $doc['destination'], $doc['contact']))) > 230)
    <div class="envelope-preview">
        <main class="envelope-wrap">
            @if(empty($pdf)) <img class="envelope-background" src="{{ $doc['envelope_background'] }}" alt=""> @endif
            <header class="envelope-meta">
                <h1>{{ $doc['title'] }}</h1>
                <div class="envelope-reference">{{ $doc['number'] }}</div>
                <div class="envelope-date">{{ app(\App\Services\DocumentTheme::class)->dateLabel($doc['date']) }}</div>
            </header>
            <section @class(['envelope-address', 'envelope-address-compact' => $compact])>
                <h2>{{ $doc['destination_label'] }}</h2>
                @foreach($doc['identity'] as $line)
                    <div @class(['envelope-name' => $loop->first, 'envelope-account' => str_starts_with($line, 'Customer account #')])>{{ $line }}@if($loop->first)<x-business-customer-icon :business="$doc['business_customer'] ?? false" :embedded="true" />@endif</div>
                @endforeach
                @forelse($doc['destination'] as $line)
                    <div>{{ $line }}</div>
                @empty
                    <div>Address not recorded</div>
                @endforelse
                @foreach($doc['contact'] as $line)
                    <div>{{ $line }}</div>
                @endforeach
                @if($doc['schedule']) <div class="envelope-schedule">{{ $doc['schedule'] }}</div> @endif
            </section>
            <footer class="envelope-footer">@include('documents.registration')</footer>
        </main>
    </div>
</body>
</html>
