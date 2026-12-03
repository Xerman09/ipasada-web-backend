@extends('layouts.portal')

@section('title', 'Fares and ordinance')
@section('heading', 'Fares and the ordinance')
@section('breadcrumb', $currentTown)
@section('actions')
    @include('lgu._town')
@endsection

@php
    $peso = fn ($v) => '₱'.number_format((float) $v, 2);
    $types = ['IRIDE' => 'iRide (solo)', 'WERIDE' => 'weRide (shared)'];
    $days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
@endphp

@section('content')
    <section class="card p-6">
        <h2 class="heading-6 text-brand-navy">Ordinance in effect</h2>
        @if (collect($ordinances)->filter()->isEmpty())
            <p class="body-6 mt-2 text-slate-600">No fare ordinance is recorded for {{ $currentTown }} yet. Send the ordinance to iPasada and an admin will record it; TODA fares are then checked against it.</p>
        @else
            <div class="mt-4 grid gap-4 md:grid-cols-2">
                @foreach ($ordinances as $type => $o)
                    <div class="rounded-xl bg-slate-50 p-4">
                        <p class="caption-4 text-slate-500">{{ $types[$type] }}</p>
                        @if ($o)
                            <p class="body-5 text-brand-navy">{{ $peso($o->base_fare) }} for the first {{ number_format($o->base_distance_meters / 1000, 1) }} km, then {{ $peso($o->per_km_rate) }} per km</p>
                            <p class="caption-5 text-slate-600">Night fee up to {{ $peso($o->night_differential_fee) }} · {{ (float) $o->max_peak_multiplier > 1 ? 'peak pricing up to '.number_format((float) $o->max_peak_multiplier, 2).'×' : 'no peak pricing' }}</p>
                            <p class="caption-5 text-slate-500">Ord. {{ $o->ordinance_number }}, effective {{ $o->effective_from->format('M j, Y') }}</p>
                        @else
                            <p class="body-6 text-slate-500">Not set by the ordinance.</p>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    <section class="card mt-6 overflow-hidden">
        <div class="p-6">
            <h2 class="heading-6 text-brand-navy">Each TODA's fares</h2>
            <p class="caption-5 text-slate-500">What passengers pay in the app today. New fare requests above the ordinance are refused; fares set before it are flagged here.</p>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[820px]">
                <thead class="bg-slate-50"><tr><th class="table-head">TODA</th><th class="table-head">Ride</th><th class="table-head">Flag-down</th><th class="table-head">Per km</th><th class="table-head">Night fee</th><th class="table-head">Peak windows</th><th class="table-head">Ordinance</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($matrix as $m)
                        @foreach ($m['rules'] as $type => $rule)
                            <tr>
                                @if ($loop->first)<td class="table-cell" rowspan="2"><span class="body-5 text-brand-navy">{{ $m['toda']->code }}</span><span class="caption-5 block text-slate-500">{{ $m['toda']->name }}</span></td>@endif
                                <td class="table-cell caption-4">{{ $types[$type] }}</td>
                                @if ($rule)
                                    <td class="table-cell font-mono">{{ $peso($rule->base_fare) }} / {{ number_format($rule->base_distance_meters / 1000, 1) }} km</td>
                                    <td class="table-cell font-mono">{{ $peso($rule->per_km_rate) }}</td>
                                    <td class="table-cell font-mono">{{ $peso($rule->night_differential_fee) }}</td>
                                @else
                                    <td class="table-cell caption-4 text-slate-500" colspan="3">Not offered</td>
                                @endif
                                @if ($loop->first)
                                    <td class="table-cell caption-4" rowspan="2">
                                        @forelse ($m['peaks'] as $p)
                                            <span class="block {{ $m['peak_above']->contains('id', $p->id) ? 'font-semibold text-brand-crimson' : '' }}">{{ $days[$p->day_of_week] }} {{ \Illuminate\Support\Carbon::parse($p->start_time)->format('g:i A') }}–{{ \Illuminate\Support\Carbon::parse($p->end_time)->format('g:i A') }} × {{ number_format((float) $p->multiplier, 2) }}</span>
                                        @empty
                                            <span class="text-slate-500">None</span>
                                        @endforelse
                                    </td>
                                @endif
                                <td class="table-cell caption-4">
                                    @if ($m['problems'][$type])
                                        <span class="font-semibold text-brand-crimson">Above:</span> {{ implode('; ', $m['problems'][$type]) }}
                                    @elseif ($rule)
                                        <span class="text-emerald-700">Within</span>
                                    @endif
                                    @if ($loop->last && $m['peak_above']->isNotEmpty())
                                        <span class="block font-semibold text-brand-crimson">Peak pricing above the {{ $maxPeak <= 1 ? 'ordinance (none allowed)' : number_format($maxPeak, 2).'× limit' }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    @if ($history->count() > 1)
        <section class="card mt-6 p-6">
            <h2 class="heading-6 text-brand-navy">Ordinance history</h2>
            <ul class="body-6 mt-3 space-y-1 text-slate-700">
                @foreach ($history as $o)
                    <li>Ord. {{ $o->ordinance_number }} · {{ $types[$o->trip_type] }} · {{ $peso($o->base_fare) }} + {{ $peso($o->per_km_rate) }}/km · from {{ $o->effective_from->format('M j, Y') }}</li>
                @endforeach
            </ul>
        </section>
    @endif
@endsection
