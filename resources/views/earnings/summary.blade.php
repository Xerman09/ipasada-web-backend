@php
    $t = $summary['totals'];
    $peso = fn ($v) => '₱'.number_format((float) $v, 2);
    $plate = $driver->vehicles->firstWhere('is_active', true)?->plate_number;
    $toda = $driver->todaMemberships->firstWhere('is_active', true)?->toda;
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Earnings summary {{ $summary['year'] }} · iPasada</title>
    @vite(['resources/js/page-actions.js'])
    <style>
        :root { color-scheme: light; }
        body { margin: 0; background: #F1F5F9; color: #0F172A; font: 15px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        main { max-width: 760px; margin: 0 auto; padding: 24px 16px 48px; }
        .sheet { background: #fff; border-radius: 16px; padding: 28px; box-shadow: 0 1px 3px rgba(15,23,42,.08); }
        h1 { font-size: 22px; margin: 0 0 4px; color: #0B1F3A; }
        .muted { color: #64748B; font-size: 13px; }
        .facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(120px, 1fr)); gap: 12px; margin: 20px 0; }
        .fact { background: #F8FAFC; border-radius: 12px; padding: 12px; }
        .fact b { display: block; font-size: 18px; color: #0B1F3A; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        th, td { padding: 8px 6px; text-align: right; border-bottom: 1px solid #E2E8F0; }
        th:first-child, td:first-child { text-align: left; }
        th { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: #64748B; }
        tfoot td { font-weight: 700; border-bottom: 0; }
        .actions { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 20px; }
        .btn { appearance: none; border: 0; border-radius: 999px; padding: 10px 18px; font: inherit; font-weight: 600; cursor: pointer; background: #0B1F3A; color: #fff; text-decoration: none; }
        .btn.alt { background: #E2E8F0; color: #0B1F3A; }
        .scroll { overflow-x: auto; }
        @media print { body { background: #fff; } main { padding: 0; } .sheet { box-shadow: none; padding: 0; } .actions { display: none; } }
    </style>
</head>
<body>
<main>
    <div class="sheet">
        <p class="muted">iPasada · Driver earnings summary</p>
        <h1>{{ $driver->full_name }} · {{ $summary['year'] }}</h1>
        <p class="muted">
            {{ $toda ? $toda->name.' ('.$toda->code.')' : 'No TODA on record' }}@if ($plate) · plate {{ $plate }}@endif
            · generated {{ now()->timezone('Asia/Manila')->format('F j, Y g:i A') }}
        </p>

        <div class="facts">
            <div class="fact"><span class="muted">Passengers</span><b>{{ number_format($t['passengers']) }}</b></div>
            <div class="fact"><span class="muted">Fares</span><b>{{ $peso($t['fares']) }}</b></div>
            <div class="fact"><span class="muted">Commission</span><b>{{ $peso($t['commission']) }}</b></div>
            <div class="fact"><span class="muted">Bonuses</span><b>{{ $peso($t['bonus']) }}</b></div>
            <div class="fact"><span class="muted">Kept</span><b>{{ $peso($t['kept']) }}</b></div>
        </div>

        <div class="scroll">
            <table>
                <thead><tr><th>Month</th><th>Passengers</th><th>Fares</th><th>Commission</th><th>Bonuses</th><th>Kept</th></tr></thead>
                <tbody>
                    @foreach ($summary['by_month'] as $m)
                        <tr><td>{{ $m['label'] }}</td><td>{{ number_format($m['passengers']) }}</td><td>{{ $peso($m['fares']) }}</td><td>{{ $peso($m['commission']) }}</td><td>{{ $peso($m['bonus']) }}</td><td>{{ $peso($m['kept']) }}</td></tr>
                    @endforeach
                </tbody>
                <tfoot><tr><td>Total</td><td>{{ number_format($t['passengers']) }}</td><td>{{ $peso($t['fares']) }}</td><td>{{ $peso($t['commission']) }}</td><td>{{ $peso($t['bonus']) }}</td><td>{{ $peso($t['kept']) }}</td></tr></tfoot>
            </table>
        </div>

        <p class="muted" style="margin-top:16px">
            Fares are what passengers paid for rides completed in the iPasada app, including rides booked for them by the TODA.
            Commission is what iPasada took from the driver’s credit wallet. Bonuses are goals, streaks and boosts earned.
            Kept = fares − commission + bonuses. Fuel, maintenance and boundary payments are not included.
            This is a record of trips in iPasada, not an official BIR form.
        </p>

        <div class="actions">
            <button class="btn" type="button" data-print>Print or save as PDF</button>
            <a class="btn alt" href="{{ $csvUrl }}">Download spreadsheet (CSV)</a>
        </div>
    </div>
</main>
</body>
</html>
