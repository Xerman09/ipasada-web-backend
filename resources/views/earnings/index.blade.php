@extends('layouts.portal')

@php
    $peso = fn ($n) => '₱'.number_format((float) $n, 2);
    // Top-ups from before sources were recorded have none.
    $sourceLabels = ['GCASH' => 'GCash', 'MAYA' => 'Maya', 'TODA_CASH' => 'Cash at the TODA', '' => 'Other'];
    $csvQuery = array_filter(['from' => $filters['from'], 'to' => $filters['to'], 'toda' => $isAdmin ? $filters['toda'] : null, 'format' => 'csv']);
@endphp
@section('title', 'Earnings')
@section('heading', 'Earnings')
@section('breadcrumb', $isAdmin ? 'Money' : 'Operations')
@section('actions')
    <a href="{{ route($route, $csvQuery) }}" class="btn-ghost"><i class="ph ph-download-simple" aria-hidden="true"></i> Download CSV</a>
@endsection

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
        <a href="{{ route($route) }}" class="btn-ghost">This month</a>
    </form>

    <div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
        @foreach ([
            ['Completed rides', number_format($totals['rides']), 'ph-check-circle', null],
            ['Fares', $peso($totals['fares']), 'ph-coins', 'What passengers paid, after discounts.'],
            ['Discounts given', $peso($totals['discounts']), 'ph-percent', 'Senior, PWD and student 20% discounts.'],
            ['Commission', $peso($totals['commission']), 'ph-bank', 'Taken from drivers’ prepaid wallets.'],
            ['Wallet top-ups', $peso($totals['topups']), 'ph-wallet', $topupSources->map(fn ($v, $k) => ($sourceLabels[$k] ?? $k).' '.$peso($v))->join(' · ') ?: null],
        ] as [$label, $value, $icon, $hint])
            <div class="card p-4">
                <p class="caption-4 flex items-center gap-1.5 text-slate-500"><i class="ph {{ $icon }}" aria-hidden="true"></i> {{ $label }}</p>
                <p class="heading-6 mt-1 text-brand-navy">{{ $value }}</p>
                @if ($hint)<p class="caption-5 mt-1 text-slate-500">{{ $hint }}</p>@endif
            </div>
        @endforeach
    </div>

    @if ($byToda->isNotEmpty())
        <section class="card mb-6 overflow-hidden">
            <div class="p-6"><h2 class="heading-6 text-brand-navy">By TODA</h2></div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[720px]">
                    <thead class="bg-slate-50"><tr><th class="table-head">TODA</th><th class="table-head">Rides</th><th class="table-head">Fares</th><th class="table-head">Discounts</th><th class="table-head">Commission</th><th class="table-head">Top-ups</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($byToda as $row)
                            <tr>
                                <td class="table-cell body-5 text-brand-navy">{{ $row['code'] }}</td>
                                <td class="table-cell font-mono">{{ number_format($row['rides']) }}</td>
                                <td class="table-cell font-mono">{{ $peso($row['fares']) }}</td>
                                <td class="table-cell font-mono">{{ $peso($row['discounts']) }}</td>
                                <td class="table-cell font-mono">{{ $peso($row['commission']) }}</td>
                                <td class="table-cell font-mono">{{ $peso($row['topups']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <section class="card overflow-hidden">
        <div class="p-6">
            <h2 class="heading-6 text-brand-navy">Day by day</h2>
            <p class="caption-5 text-slate-500">Rides count on the day the passenger was dropped off. “Drivers kept” is fares minus commission. Top-ups are counted under the driver’s current TODA.</p>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[760px]">
                <thead class="bg-slate-50"><tr><th class="table-head">Date</th><th class="table-head">Rides</th><th class="table-head">Fares</th><th class="table-head">Discounts</th><th class="table-head">Commission</th><th class="table-head">Drivers kept</th><th class="table-head">Top-ups</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($days as $d)
                        @php $empty = ! $d['rides'] && ! $d['commission'] && ! $d['topups']; @endphp
                        <tr class="{{ $empty ? 'text-slate-500' : '' }}">
                            <td class="table-cell">{{ \Carbon\Carbon::parse($d['day'])->format('D, M j, Y') }}</td>
                            <td class="table-cell font-mono">{{ $d['rides'] }}</td>
                            <td class="table-cell font-mono">{{ $peso($d['fares']) }}</td>
                            <td class="table-cell font-mono">{{ $peso($d['discounts']) }}</td>
                            <td class="table-cell font-mono">{{ $peso($d['commission']) }}</td>
                            <td class="table-cell font-mono">{{ $peso($d['fares'] - $d['commission']) }}</td>
                            <td class="table-cell font-mono">{{ $peso($d['topups']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endsection
