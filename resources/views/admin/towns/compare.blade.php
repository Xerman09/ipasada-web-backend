@extends('layouts.portal')

@section('title', 'Compare towns')
@section('heading', 'Compare towns')
@section('breadcrumb')<a href="{{ route('admin.towns.index') }}" class="hover:underline">Towns</a> <span> · this month so far</span>@endsection

@php
    $peso = fn ($v) => '₱'.number_format((float) $v, 2);
    $tone = ['ACTIVE' => 'bg-emerald-100 text-emerald-800', 'SETUP' => 'bg-sky-100 text-sky-800', 'PAUSED' => 'bg-amber-100 text-amber-800'];
    // label => [value, "bad" test or null]
    $lines = [
        'Size' => [
            'TODAs' => fn ($r) => [number_format($r['todas']), null],
            'Active terminals' => fn ($r) => [number_format($r['terminals']), null],
            'Drivers' => fn ($r) => [number_format($r['drivers']), null],
        ],
        'Rides and money' => [
            'Completed rides' => fn ($r) => [number_format($r['rides']), null],
            'Fares' => fn ($r) => [$peso($r['gross']), null],
            'Commission' => fn ($r) => [$peso($r['commission']), null],
            'Commission rate' => fn ($r) => [rtrim(rtrim(number_format($r['commission_rate'] * 100, 1), '0'), '.').'%', null],
        ],
        'Service' => [
            'Average rating' => fn ($r) => [$r['rating'] !== null ? number_format($r['rating'], 2) : '—', $r['rating'] !== null && $r['rating'] < 4.5],
            'Open complaints' => fn ($r) => [number_format($r['open_complaints']), $r['open_complaints'] > 0],
            'SOS alerts' => fn ($r) => [number_format($r['sos']), $r['sos'] > 0],
        ],
        'Compliance' => [
            'Fare ordinance' => fn ($r) => [$r['has_ordinance'] ? 'Recorded' : 'Missing', ! $r['has_ordinance']],
            'TODAs above the ordinance' => fn ($r) => [number_format($r['fares_above']), $r['fares_above'] > 0],
            'Expired driver papers' => fn ($r) => [number_format($r['papers_expired']), $r['papers_expired'] > 0],
        ],
    ];
@endphp

@section('content')
<form method="GET" class="card mb-6 p-4">
    <fieldset>
        <legend class="caption-4 text-slate-500">Towns to compare (up to {{ $max }})</legend>
        <div class="mt-2 flex flex-wrap gap-x-4 gap-y-2">
            @foreach ($all as $t)
                <label class="body-6 flex items-center gap-1.5">
                    <input type="checkbox" name="towns[]" value="{{ $t->id }}" @checked($chosen->contains('id', $t->id))> {{ $t->name }}
                </label>
            @endforeach
            <button type="submit" class="btn-ghost py-1">Compare</button>
        </div>
    </fieldset>
</form>

@if ($rows->isEmpty())
    <div class="card"><x-empty-state icon="ph-city" title="No towns to compare" body="Add a town first." /></div>
@else
    <div class="card overflow-x-auto">
        <table class="w-full" style="min-width: {{ 220 + 170 * $rows->count() }}px">
            <thead class="bg-slate-50">
                <tr>
                    <th class="table-head w-56"></th>
                    @foreach ($rows as $r)
                        <th class="table-head text-right" scope="col">
                            <span class="body-5 block normal-case text-brand-navy">{{ $r['town']->name }}</span>
                            <span class="caption-3 rounded-full px-2 py-0.5 normal-case {{ $tone[$r['town']->status] }}">{{ \App\Models\Town::STATUSES[$r['town']->status] }}</span>
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @foreach ($lines as $group => $items)
                    <tr><th colspan="{{ 1 + $rows->count() }}" class="caption-3 bg-slate-50/60 px-4 py-2 text-left uppercase tracking-wide text-slate-500" scope="colgroup">{{ $group }}</th></tr>
                    @foreach ($items as $label => $fn)
                        <tr>
                            <th class="table-cell body-6 text-left font-normal text-slate-600" scope="row">{{ $label }}</th>
                            @foreach ($rows as $r)
                                @php [$value, $bad] = $fn($r); @endphp
                                <td class="table-cell text-right font-mono {{ $bad ? 'text-brand-crimson' : 'text-brand-navy' }}">{{ $value }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </table>
    </div>
    <p class="caption-5 mt-3 text-slate-500">Rides, money, ratings and SOS alerts count from the 1st of this month. Complaints are those still open. Red marks something to look at.</p>
@endif
@endsection
