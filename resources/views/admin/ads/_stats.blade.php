@php
    $t = $stats['totals'];
    $days = collect($stats['by_day'])->take(-31)->values();
    $max = max(1, $days->max('views'));
    $n = fn ($v) => number_format((int) $v);
    $pct = fn ($v) => number_format((float) $v, 1).'%';
    $report = $report ?? false;
@endphp

<div class="grid grid-cols-2 gap-3 sm:grid-cols-5">
    @foreach ([['Views', $n($t['views'])], ['Passengers reached', $n($t['reach'])], ['Taps', $n($t['taps'])], ['Tap rate', $pct($t['ctr'])], ['Hidden', $n($t['hides'])]] as [$label, $value])
        <div class="rounded-xl bg-surface-2 p-3">
            <p class="caption-4 text-muted">{{ $label }}</p>
            <p class="heading-6 font-mono text-ink">{{ $value }}</p>
        </div>
    @endforeach
</div>

@if (! $report && $stats['today'])
    <p class="body-6 mt-3 text-ink-2">
        Today: {{ $n($stats['today']['views']) }} views, {{ $n($stats['today']['taps']) }} taps, {{ $n($stats['today']['reach']) }} passengers.
        @if ($stats['today']['capped'] > 0)
            <span class="text-amber-800 dark:text-amber-300">{{ $n($stats['today']['capped']) }} {{ $stats['today']['capped'] === 1 ? 'passenger has' : 'passengers have' }} seen it {{ $campaign->daily_cap }} {{ $campaign->daily_cap === 1 ? 'time' : 'times' }} today (the daily limit).</span>
        @endif
    </p>
@endif

@if ($days->isEmpty())
    <p class="body-6 mt-4 text-muted">No views yet. Numbers show here once passengers see the ad{{ $report ? '' : ' (updated every hour)' }}.</p>
@else
    <div class="mt-5">
        <p class="caption-4 mb-2 text-muted">Views per day{{ $days->count() < count($stats['by_day']) ? ' (last 31 days)' : '' }}</p>
        <div class="flex h-28 items-end gap-1" role="img" aria-label="Views per day">
            @foreach ($days as $d)
                <div class="flex flex-1 flex-col items-center justify-end" title="{{ \Illuminate\Support\Carbon::parse($d['day'])->format('M j') }}: {{ $n($d['views']) }} views, {{ $n($d['taps']) }} taps">
                    <div class="w-full rounded-t bg-brand-amber" style="height: {{ max(2, round($d['views'] / $max * 100)) }}%"></div>
                </div>
            @endforeach
        </div>
        <div class="caption-5 mt-1 flex justify-between text-muted">
            <span>{{ \Illuminate\Support\Carbon::parse($days->first()['day'])->format('M j') }}</span>
            <span>{{ \Illuminate\Support\Carbon::parse($days->last()['day'])->format('M j') }}</span>
        </div>
    </div>

    <div class="mt-6 grid gap-6 lg:grid-cols-2">
        <div class="overflow-x-auto">
            <p class="body-5 mb-2 text-ink">By spot in the app</p>
            <table class="w-full">
                <thead class="bg-surface-2"><tr><th class="table-head">Spot</th><th class="table-head text-right">Views</th><th class="table-head text-right">Taps</th><th class="table-head text-right">Rate</th></tr></thead>
                <tbody class="divide-y divide-line-soft">
                    @foreach ($stats['by_placement'] as $p)
                        <tr><td class="table-cell body-6">{{ \Illuminate\Support\Str::before($p['label'], ',') }}</td><td class="table-cell text-right font-mono">{{ $n($p['views']) }}</td><td class="table-cell text-right font-mono">{{ $n($p['taps']) }}</td><td class="table-cell text-right font-mono">{{ $pct($p['ctr']) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="overflow-x-auto">
            <p class="body-5 mb-2 text-ink">By area</p>
            <table class="w-full">
                <thead class="bg-surface-2"><tr><th class="table-head">TODA</th><th class="table-head">Town</th><th class="table-head text-right">Views</th><th class="table-head text-right">Taps</th></tr></thead>
                <tbody class="divide-y divide-line-soft">
                    @foreach ($stats['by_area'] as $a)
                        <tr><td class="table-cell body-6">{{ $a['toda'] }}</td><td class="table-cell body-6">{{ $a['town'] }}</td><td class="table-cell text-right font-mono">{{ $n($a['views']) }}</td><td class="table-cell text-right font-mono">{{ $n($a['taps']) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    @if ($report)
        <div class="mt-6 overflow-x-auto">
            <p class="body-5 mb-2 text-ink">By day</p>
            <table class="w-full">
                <thead class="bg-surface-2"><tr><th class="table-head">Day</th><th class="table-head text-right">Views</th><th class="table-head text-right">Passengers</th><th class="table-head text-right">Taps</th><th class="table-head text-right">Rate</th><th class="table-head text-right">Hidden</th></tr></thead>
                <tbody class="divide-y divide-line-soft">
                    @foreach ($stats['by_day'] as $d)
                        <tr><td class="table-cell body-6">{{ \Illuminate\Support\Carbon::parse($d['day'])->format('D, M j, Y') }}</td><td class="table-cell text-right font-mono">{{ $n($d['views']) }}</td><td class="table-cell text-right font-mono">{{ $n($d['reach']) }}</td><td class="table-cell text-right font-mono">{{ $n($d['taps']) }}</td><td class="table-cell text-right font-mono">{{ $pct($d['ctr']) }}</td><td class="table-cell text-right font-mono">{{ $n($d['hides']) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endif

@if (! $report && ($stats['spikes']->isNotEmpty() || $t['blocked_taps'] > 0))
    <div class="mt-6 rounded-xl border border-amber-200 dark:border-amber-400/30 bg-amber-50 dark:bg-amber-400/10 p-4 text-amber-900 dark:text-amber-300">
        <p class="body-5"><i class="ph-fill ph-warning" aria-hidden="true"></i> Check for click fraud</p>
        @if ($t['blocked_taps'] > 0)
            <p class="body-6 mt-1">{{ $n($t['blocked_taps']) }} repeated {{ $t['blocked_taps'] === 1 ? 'tap was' : 'taps were' }} not counted (the same phone within {{ \App\Services\AdAnalyticsService::TAP_REPEAT_MINUTES }} minutes).</p>
        @endif
        @foreach ($stats['spikes'] as $s)
            <p class="body-6 mt-1">{{ \Illuminate\Support\Carbon::parse($s['day'])->format('M j') }}: {{ $n($s['taps']) }} taps, against about {{ $n($s['usual']) }} on a usual day{{ $s['blocked_taps'] ? ', '.$n($s['blocked_taps']).' repeated taps blocked' : '' }}.</p>
        @endforeach
    </div>
@endif
