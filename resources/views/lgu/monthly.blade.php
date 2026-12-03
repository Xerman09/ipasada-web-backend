<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Monthly tricycle report · {{ $report['town'] }} · {{ $month->format('F Y') }} · iPasada</title>
    @vite(['resources/css/app.css'])
    <style>@media print { .no-print { display: none !important } body { background: #fff } .card { box-shadow: none; break-inside: avoid } }</style>
</head>
@php
    $n = fn ($v) => number_format((int) $v);
    $peso = fn ($v) => '₱'.number_format((float) $v, 2);
    $r = $report;
    $t = $r['totals'];
    $above = $r['fares']->where('compliant', false);
@endphp
<body class="bg-brand-canvas font-sans text-slate-900 antialiased">
    <main class="mx-auto max-w-5xl space-y-6 p-6 sm:p-10">
        <form method="GET" action="{{ route('lgu.reports.monthly') }}" class="no-print flex flex-wrap items-end gap-2">
            <a href="{{ route('lgu.overview') }}" class="btn-ghost"><i class="ph ph-arrow-left" aria-hidden="true"></i> Portal</a>
            <div class="flex-1"></div>
            @if (auth()->user()->isAdmin() && $towns->count() > 1)
                <div>
                    <label for="town" class="label">Town</label>
                    <select id="town" name="town" class="input" onchange="this.form.submit()">
                        @foreach ($towns as $tw)<option value="{{ $tw }}" @selected($tw === $currentTown)>{{ $tw }}</option>@endforeach
                    </select>
                </div>
            @endif
            <div>
                <label for="month" class="label">Month</label>
                <select id="month" name="month" class="input" onchange="this.form.submit()">
                    @foreach ($months as $m)<option value="{{ $m->format('Y-m') }}" @selected($m->format('Y-m') === $month->format('Y-m'))>{{ $m->format('F Y') }}{{ $m->isSameMonth(now()) ? ' (so far)' : '' }}</option>@endforeach
                </select>
            </div>
            <a href="{{ route('lgu.reports.monthly.csv', ['month' => $month->format('Y-m')]) }}" class="btn-ghost"><i class="ph ph-download-simple" aria-hidden="true"></i> CSV</a>
            <button type="button" onclick="window.print()" class="btn-primary"><i class="ph ph-printer" aria-hidden="true"></i> Print or save as PDF</button>
        </form>

        <header>
            <p class="caption-4 uppercase tracking-wider text-slate-500">Report to the Sangguniang Bayan</p>
            <h1 class="heading-4 text-brand-navy">Tricycle service in {{ $r['town'] }}</h1>
            <p class="body-6 text-slate-600">{{ $month->format('F Y') }}{{ $month->isSameMonth(now()) ? ', up to '.now()->format('M j') : '' }} · {{ $r['todas']->count() }} {{ Str::plural('TODA', $r['todas']->count()) }} on iPasada</p>
        </header>

        <section class="card p-6">
            <h2 class="heading-6 text-brand-navy">Summary</h2>
            <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
                @foreach ([['Passengers carried', $n($t['completed'])], ['Fares paid', $peso($t['fares'])], ['Discounts given', $peso($t['discounts'])], ['Average rating', $t['rating'] ? number_format($t['rating'], 2).' ★' : '—']] as [$label, $value])
                    <div class="rounded-xl bg-slate-50 p-3"><p class="caption-4 text-slate-500">{{ $label }}</p><p class="heading-6 font-mono text-brand-navy">{{ $value }}</p></div>
                @endforeach
            </div>
            <ul class="body-6 mt-4 list-disc space-y-1 pl-5 text-slate-700">
                <li>{{ $n($t['discounted_rides']) }} rides had the senior, PWD or student discount. {{ $n($t['no_show']) }} missed pickups and {{ $n($t['cancelled']) }} cancellations after a driver accepted.</li>
                <li>{{ $n($t['drove']) }} of {{ $n($t['members']) }} member drivers carried passengers, online {{ number_format($t['hours'], 1) }} hours in all. {{ $n($t['new_drivers']) }} new {{ Str::plural('driver', $t['new_drivers']) }} joined.</li>
                <li>{{ $n($t['complaints']) }} complaints and {{ $n($t['sos']) }} SOS alerts ({{ $n($t['sos_false_alarms']) }} false alarms). {{ $n($t['lost']) }} lost items reported, {{ $n($t['lost_returned']) }} returned.</li>
                <li>TODAs issued {{ $n($t['warnings']) }} {{ Str::plural('warning', $t['warnings']) }} and {{ $n($t['suspensions']) }} {{ Str::plural('suspension', $t['suspensions']) }} to drivers.</li>
            </ul>
        </section>

        <section class="card p-6">
            <h2 class="heading-6 text-brand-navy">Compliance today</h2>
            <ul class="body-6 mt-3 list-disc space-y-1 pl-5 text-slate-700">
                <li>{{ $n($r['papers']['expired']) }} drivers have an expired license, NBI clearance or MTOP (held off work until renewed); {{ $n($r['papers']['expiring']) }} more expire within 30 days.</li>
                <li>
                    @if (! $r['has_ordinance'])
                        No fare ordinance is recorded, so fares were not checked.
                    @elseif ($above->isEmpty())
                        Every TODA's fares are within the fare ordinance.
                    @else
                        {{ $above->count() }} {{ Str::plural('TODA', $above->count()) }} charge above the fare ordinance: {{ $above->map(fn ($m) => $m['toda']->code)->implode(', ') }}.
                    @endif
                </li>
                <li>{{ $n($r['restrictions']) }} road {{ Str::plural('restriction', $r['restrictions']) }} in force in the app.</li>
            </ul>
        </section>

        <section class="card overflow-hidden">
            <div class="p-6"><h2 class="heading-6 text-brand-navy">By TODA</h2></div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[760px]">
                    <thead class="bg-slate-50"><tr><th class="table-head">TODA</th><th class="table-head text-right">Passengers</th><th class="table-head text-right">Fares</th><th class="table-head text-right">Discounts</th><th class="table-head text-right">Drivers (drove / members)</th><th class="table-head text-right">Rating</th><th class="table-head text-right">Complaints</th><th class="table-head text-right">SOS</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($r['todas'] as $row)
                            <tr>
                                <td class="table-cell"><span class="body-5 text-brand-navy">{{ $row['toda']->code }}</span><span class="caption-5 block text-slate-500">{{ $row['toda']->name }}</span></td>
                                <td class="table-cell text-right font-mono">{{ $n($row['rides']['completed']) }}</td>
                                <td class="table-cell text-right font-mono">{{ $peso($row['money']['fares']) }}</td>
                                <td class="table-cell text-right font-mono">{{ $peso($row['money']['discounts']) }}</td>
                                <td class="table-cell text-right font-mono">{{ $n($row['drivers']['drove']) }} / {{ $n($row['drivers']['members']) }}</td>
                                <td class="table-cell text-right font-mono">{{ $row['quality']['rating'] ? number_format($row['quality']['rating'], 2) : '—' }}</td>
                                <td class="table-cell text-right font-mono">{{ $n($row['quality']['complaints']) }}</td>
                                <td class="table-cell text-right font-mono">{{ $n($row['quality']['sos']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <footer class="caption-5 text-slate-500">
            <p>Made {{ now()->format('M j, Y g:i A') }} from the iPasada portal. A ride counts for a TODA when one of its drivers accepted it. Passengers are not named.</p>
        </footer>
    </main>
</body>
</html>
