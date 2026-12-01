<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Monthly summary{{ $report ? ' · '.$report['toda']->code.' · '.$month->format('F Y') : '' }} · iPasada</title>
    <link href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600;700&family=Geist+Mono:wght@500;600&display=swap" rel="stylesheet">
    <script src="https://unpkg.com/@phosphor-icons/web@2.1.1"></script>
    @vite(['resources/css/app.css'])
    <style>@media print { .no-print { display: none !important } body { background: #fff } .card { box-shadow: none; break-inside: avoid } }</style>
</head>
@php
    $n = fn ($v) => number_format((int) $v);
    $peso = fn ($v) => '₱'.number_format((float) $v, 2);
@endphp
<body class="bg-brand-canvas font-sans text-slate-900 antialiased">
    <main class="mx-auto max-w-4xl space-y-6 p-6 sm:p-10">
        <form method="GET" action="{{ route($route) }}" class="no-print flex flex-wrap items-end gap-2">
            <a href="{{ route('dashboard') }}" class="btn-ghost"><i class="ph ph-arrow-left" aria-hidden="true"></i> Portal</a>
            <div class="flex-1"></div>
            @if ($isAdmin)
                <div>
                    <label for="toda" class="label">TODA</label>
                    <select id="toda" name="toda" class="input" onchange="this.form.submit()">
                        <option value="">Choose a TODA</option>
                        @foreach ($todas as $t)<option value="{{ $t->id }}" @selected($report && $report['toda']->id === $t->id)>{{ $t->code }} · {{ $t->name }}</option>@endforeach
                    </select>
                </div>
            @endif
            <div>
                <label for="month" class="label">Month</label>
                <select id="month" name="month" class="input" onchange="this.form.submit()">
                    @foreach ($months as $m)<option value="{{ $m->format('Y-m') }}" @selected($m->format('Y-m') === $month->format('Y-m'))>{{ $m->format('F Y') }}{{ $m->isSameMonth(now()) ? ' (so far)' : '' }}</option>@endforeach
                </select>
            </div>
            @if ($report)
                <button type="button" onclick="window.print()" class="btn-primary"><i class="ph ph-printer" aria-hidden="true"></i> Print or save as PDF</button>
            @endif
        </form>

        @if (! $report)
            <section class="card p-10 text-center"><p class="body-5 text-brand-navy">Choose a TODA to see its monthly summary.</p></section>
        @else
            @php $r = $report; $q = $r['quality']; @endphp
            <header>
                <p class="caption-4 uppercase tracking-wider text-slate-500">iPasada monthly summary</p>
                <h1 class="heading-4 text-brand-navy">{{ $r['toda']->name }} ({{ $r['toda']->code }})</h1>
                <p class="body-6 text-slate-600">{{ $month->format('F Y') }}{{ $month->isSameMonth(now()) ? ', up to '.now()->format('M j') : '' }} · {{ $r['toda']->lgu_municipality }}</p>
            </header>

            <section class="card p-6">
                <h2 class="heading-6 text-brand-navy">Rides and money</h2>
                <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
                    @foreach ([['Passengers carried', $n($r['rides']['completed'])], ['Fares collected', $peso($r['money']['fares'])], ['Discounts given', $peso($r['money']['discounts'])], ['iPasada commission', $peso($r['money']['commission'])]] as [$label, $value])
                        <div class="rounded-xl bg-slate-50 p-3"><p class="caption-4 text-slate-500">{{ $label }}</p><p class="heading-6 font-mono text-brand-navy">{{ $value }}</p></div>
                    @endforeach
                </div>
                <p class="body-6 mt-4 text-slate-700">
                    {{ $n($r['rides']['no_show']) }} missed pickups and {{ $n($r['rides']['cancelled']) }} cancelled after a driver accepted.
                    {{ $n($r['money']['discounted_rides']) }} rides had a senior, PWD or student discount.
                    @if ($r['rides']['busiest_day']) Busiest day: {{ $r['rides']['busiest_day'] }}; busiest hour: {{ $r['rides']['busiest_hour'] }}. @endif
                </p>
            </section>

            <section class="card p-6">
                <h2 class="heading-6 text-brand-navy">Service quality</h2>
                <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
                    @foreach ([['Average rating', $q['rating'] ? number_format($q['rating'], 2).' ★' : '—'], ['Complaints', $n($q['complaints'])], ['Lost items', $n($q['lost']).' ('.$n($q['lost_returned']).' returned)'], ['SOS alerts', $n($q['sos'])]] as [$label, $value])
                        <div class="rounded-xl bg-slate-50 p-3"><p class="caption-4 text-slate-500">{{ $label }}</p><p class="heading-6 text-brand-navy">{{ $value }}</p></div>
                    @endforeach
                </div>
                <ul class="body-6 mt-4 list-disc space-y-1 pl-5 text-slate-700">
                    <li>{{ $n($q['ratings']) }} ratings from passengers; {{ $n($q['low_ratings']) }} were 1 or 2 stars.</li>
                    @if ($q['complaints'])
                        <li>Complaints: {{ collect($q['complaints_by'])->map(fn ($v, $k) => $n($v).' '.['RIDE_ISSUE' => 'about a ride', 'SAFETY' => 'about safety', 'PAYMENT' => 'about payment'][$k])->implode(', ') }}.</li>
                    @endif
                    @if ($q['sos'])<li>SOS: {{ $n($q['sos_false_alarms']) }} of {{ $n($q['sos']) }} were false alarms.</li>@endif
                    <li>Conduct: {{ $n($q['warnings']) }} {{ $q['warnings'] === 1 ? 'warning' : 'warnings' }} and {{ $n($q['suspensions']) }} {{ $q['suspensions'] === 1 ? 'suspension' : 'suspensions' }} issued.</li>
                </ul>
            </section>

            <section class="card overflow-hidden">
                <div class="p-6">
                    <h2 class="heading-6 text-brand-navy">Drivers</h2>
                    <p class="body-6 text-slate-700">{{ $n($r['drivers']['drove']) }} of {{ $n($r['drivers']['members']) }} member drivers carried passengers, online {{ number_format($r['drivers']['hours'], 1) }} hours in all.</p>
                </div>
                @if ($r['drivers']['list']->isNotEmpty())
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[600px]">
                            <thead class="bg-slate-50"><tr><th class="table-head">Driver</th><th class="table-head">Body no.</th><th class="table-head text-right">Passengers</th><th class="table-head text-right">Fares</th><th class="table-head text-right">Days / hours online</th><th class="table-head text-right">Rating</th></tr></thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach ($r['drivers']['list'] as $d)
                                    <tr>
                                        <td class="table-cell body-6">{{ $d['name'] }}</td>
                                        <td class="table-cell font-mono">{{ $d['body_number'] }}</td>
                                        <td class="table-cell text-right font-mono">{{ $n($d['passengers']) }}</td>
                                        <td class="table-cell text-right font-mono">{{ $peso($d['fares']) }}</td>
                                        <td class="table-cell text-right font-mono">{{ $d['days'] }} / {{ number_format($d['hours'], 1) }}</td>
                                        <td class="table-cell text-right font-mono">{{ $d['rating'] ? number_format($d['rating'], 2) : '—' }}{{ $d['low_ratings'] ? ' ('.$d['low_ratings'].' low)' : '' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>

            <footer class="caption-5 text-slate-500">
                <p>Made {{ now()->format('M j, Y g:i A') }} from the iPasada portal. Rides count for this TODA when one of its drivers accepted them. Passengers are not named.</p>
            </footer>
        @endif
    </main>
</body>
</html>
