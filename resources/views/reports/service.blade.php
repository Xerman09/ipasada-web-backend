@extends('layouts.portal')

@php
    $days = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
    $max = max(1, collect($heat)->flatten()->max());
    $total = collect($heat)->flatten()->sum();
    $csv = fn ($table) => route($route, array_filter(['from' => $filters['from'], 'to' => $filters['to'], 'toda' => $isAdmin ? $filters['toda'] : null, 'format' => 'csv', 'table' => $table]));
    $mins = fn ($v) => $v === null ? '—' : $v.' min';
@endphp
@section('title', 'Service reports')
@section('heading', 'Demand and service')
@section('breadcrumb', $isAdmin ? 'Money' : 'Operations')

@section('content')
    <form method="GET" action="{{ route($route) }}" class="card mb-6 flex flex-wrap items-end gap-4 p-6">
        <div><label for="from" class="label">From</label><input id="from" name="from" type="date" value="{{ $filters['from'] }}" class="input"></div>
        <div><label for="to" class="label">To</label><input id="to" name="to" type="date" value="{{ $filters['to'] }}" class="input"></div>
        @if ($isAdmin)
            <div class="min-w-[220px]">
                <label for="toda" class="label">TODA</label>
                <select id="toda" name="toda" class="input">
                    <option value="">All TODAs</option>
                    @foreach ($todas as $t)<option value="{{ $t->id }}" @selected($filters['toda'] === $t->id)>{{ $t->code }} · {{ $t->name }}</option>@endforeach
                </select>
            </div>
        @endif
        <button class="btn-primary"><i class="ph ph-funnel" aria-hidden="true"></i> Show</button>
        <a href="{{ route($route) }}" class="btn-ghost">Last 30 days</a>
    </form>

    <section class="card mb-6 overflow-hidden">
        <div class="p-6">
            <h2 class="heading-6 text-ink">When people book</h2>
            <p class="caption-5 text-muted">{{ number_format($total) }} bookings by day and hour (Philippine time). Darker means busier. Use it to plan how many drivers to have on duty.</p>
        </div>
        <div class="overflow-x-auto px-6 pb-6">
            <table class="w-full min-w-[760px] border-separate" style="border-spacing:2px">
                <thead><tr><th class="caption-4 w-12 text-left text-muted"></th>@for ($h = 0; $h < 24; $h++)<th class="caption-5 text-center font-normal text-muted">{{ $h % 3 === 0 ? date('ga', mktime($h, 0)) : '' }}</th>@endfor</tr></thead>
                <tbody>
                    @foreach ($days as $d => $label)
                        <tr>
                            <th class="caption-4 text-left text-ink-3">{{ $label }}</th>
                            @for ($h = 0; $h < 24; $h++)
                                @php $n = $heat[$d][$h]; @endphp
                                <td class="h-7 rounded text-center {{ $n ? '' : 'bg-surface-3' }}" @if ($n) style="background: rgba(245,158,11,{{ round(0.15 + 0.85 * $n / $max, 2) }})" @endif title="{{ $label }} {{ date('ga', mktime($h, 0)) }}: {{ $n }} booking{{ $n === 1 ? '' : 's' }}">
                                    @if ($n)<span class="caption-5 {{ $n / $max > 0.6 ? 'text-brand-navy font-semibold' : 'text-ink-2' }}">{{ $n }}</span>@endif
                                </td>
                            @endfor
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="card mb-6 overflow-hidden">
        <div class="p-6">
            <h2 class="heading-6 text-ink">Busiest pickup spots</h2>
            <p class="caption-5 text-muted">Where bookings start, grouped to about 100 m. Good places for a terminal or a QR poster.</p>
        </div>
        @if ($spots->isEmpty())
            <x-empty-state icon="ph-map-pin" title="No bookings in this period" />
        @else
            <div class="grid gap-4 px-6 pb-6 lg:grid-cols-[1fr_320px]">
                <div x-data="spotsMap({ spots: @alpine($spots) })"><div x-ref="map" class="h-[320px] w-full rounded-lg" role="img" aria-label="Map of the busiest pickup spots"></div></div>
                <ol class="space-y-2">
                    @foreach ($spots as $i => $s)
                        <li class="flex items-start gap-3"><span class="caption-3 mt-0.5 w-6 text-muted">#{{ $i + 1 }}</span><span class="body-6 min-w-0 flex-1 truncate text-ink" title="{{ $s['label'] }}">{{ $s['label'] }}</span><span class="caption-4 font-mono text-muted">{{ $s['total'] }}</span></li>
                    @endforeach
                </ol>
            </div>
        @endif
    </section>

    <section class="card mb-6 overflow-hidden">
        <div class="flex flex-wrap items-center justify-between gap-3 p-6">
            <div>
                <h2 class="heading-6 text-ink">Service by TODA</h2>
                <p class="caption-5 text-muted">Bookings a driver accepted, how they ended, and how long passengers waited.
                    @if ($unassigned !== null) {{ number_format($unassigned) }} more booking{{ $unassigned === 1 ? '' : 's' }} never got a driver. @endif
                </p>
            </div>
            <a href="{{ $csv('service') }}" class="btn-ghost"><i class="ph ph-download-simple" aria-hidden="true"></i> CSV</a>
        </div>
        @if ($service->isEmpty())
            <x-empty-state icon="ph-chart-bar" title="No rides in this period" />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[860px]">
                    <thead class="bg-surface-2"><tr><th class="table-head">TODA</th><th class="table-head">Bookings</th><th class="table-head">Completed</th><th class="table-head">Cancelled</th><th class="table-head">Missed pickups</th><th class="table-head">Completion</th><th class="table-head">Wait for driver</th><th class="table-head">Wait to board</th><th class="table-head">Ride time</th></tr></thead>
                    <tbody class="divide-y divide-line-soft">
                        @foreach ($service as $r)
                            <tr>
                                <td class="table-cell body-5 text-ink">{{ $r['toda'] }}</td>
                                <td class="table-cell font-mono">{{ $r['bookings'] }}</td>
                                <td class="table-cell font-mono">{{ $r['completed'] }}</td>
                                <td class="table-cell font-mono">{{ $r['cancelled'] }}</td>
                                <td class="table-cell font-mono">{{ $r['no_show'] }}</td>
                                <td class="table-cell font-mono {{ $r['completion_rate'] < 70 ? 'text-brand-crimson' : '' }}">{{ $r['completion_rate'] }}%</td>
                                <td class="table-cell font-mono">{{ $mins($r['wait_arrive']) }}</td>
                                <td class="table-cell font-mono">{{ $mins($r['wait_board']) }}</td>
                                <td class="table-cell font-mono">{{ $mins($r['ride_minutes']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section class="card overflow-hidden">
        <div class="flex flex-wrap items-center justify-between gap-3 p-6">
            <div>
                <h2 class="heading-6 text-ink">Driver activity</h2>
                <p class="caption-5 text-muted">
                    Hours online come from the app’s GPS and queue check-ins{{ $trackingSince ? ', counted since '.\Carbon\Carbon::parse($trackingSince)->format('M j, Y') : ' (not counted yet: it starts with the next driver check-in)' }}.
                    “Busy” is the share of online time spent on trips.
                </p>
            </div>
            <a href="{{ $csv('drivers') }}" class="btn-ghost"><i class="ph ph-download-simple" aria-hidden="true"></i> CSV</a>
        </div>
        @if ($drivers->isEmpty())
            <x-empty-state icon="ph-steering-wheel" title="No driver activity in this period" />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[640px]">
                    <thead class="bg-surface-2"><tr><th class="table-head">Driver</th><th class="table-head">Hours online</th><th class="table-head">Trips</th><th class="table-head">Passengers</th><th class="table-head">Hours on trips</th><th class="table-head">Busy</th></tr></thead>
                    <tbody class="divide-y divide-line-soft">
                        @foreach ($drivers as $d)
                            <tr>
                                <td class="table-cell body-5 text-ink">{{ $d['driver'] }}</td>
                                <td class="table-cell font-mono">{{ $d['online_hours'] }}</td>
                                <td class="table-cell font-mono">{{ $d['trips'] }}</td>
                                <td class="table-cell font-mono">{{ $d['passengers'] }}</td>
                                <td class="table-cell font-mono">{{ $d['trip_hours'] }}</td>
                                <td class="table-cell font-mono">{{ $d['busy_share'] !== null ? $d['busy_share'].'%' : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection
