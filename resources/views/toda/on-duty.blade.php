@extends('layouts.portal')

@php
    $labels = ['ON_TRIP' => ['On a trip', 'bg-sky-100 text-sky-800'], 'OFFERED' => ['Has a ride offer', 'bg-amber-100 text-amber-800'], 'WAITING' => ['In line', 'bg-emerald-100 text-emerald-800']];
    $count = fn ($s) => $rows->where('status', $s)->count();
@endphp
@section('title', 'On duty now')
@section('heading', 'On duty now')
@section('breadcrumb', 'My TODA')
@section('actions')
    <a href="{{ route('toda.announcements.index') }}" class="btn-primary"><i class="ph ph-megaphone" aria-hidden="true"></i> Message all drivers</a>
@endsection

@section('content')
    <div x-data x-init="setInterval(() => { if (! document.hidden) location.reload() }, 30000)"></div>
    <p class="caption-5 mb-4 text-slate-500">{{ $toda->code }} drivers in a terminal line or on a trip. Updates every 30 seconds.</p>

    <div class="mb-6 grid grid-cols-3 gap-3 sm:max-w-xl">
        @foreach ([['On a trip', $count('ON_TRIP')], ['Ride offer', $count('OFFERED')], ['In line', $count('WAITING')]] as [$label, $value])
            <div class="card p-4"><p class="caption-4 text-slate-500">{{ $label }}</p><p class="heading-5 font-mono text-brand-navy">{{ $value }}</p></div>
        @endforeach
    </div>

    <section class="card overflow-hidden">
        @if ($rows->isEmpty())
            <x-empty-state icon="ph-moon" title="Nobody is on duty" body="Drivers show here when they join a terminal line or start a trip." />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[640px]">
                    <thead class="bg-slate-50"><tr><th class="table-head">Driver</th><th class="table-head">Body no.</th><th class="table-head">Where</th><th class="table-head">Status</th><th class="table-head">Since</th><th class="table-head">Phone</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($rows as $r)
                            <tr>
                                <td class="table-cell body-5 text-brand-navy">{{ $r['name'] }}</td>
                                <td class="table-cell font-mono">{{ $r['body_number'] ?? '—' }}</td>
                                <td class="table-cell body-6">{{ $r['where'] }}{{ $r['position'] ? ' · #'.$r['position'] : '' }}</td>
                                <td class="table-cell">
                                    <span class="caption-3 rounded-full px-2 py-0.5 {{ $labels[$r['status']][1] }}">{{ $labels[$r['status']][0] }}</span>
                                    @if ($r['signal_lost'])<span class="caption-5 block text-amber-700">No signal for 5+ minutes</span>@endif
                                </td>
                                <td class="table-cell caption-5 text-slate-600">{{ $r['since'] ? \Illuminate\Support\Carbon::parse($r['since'])->format('g:i A') : '—' }}</td>
                                <td class="table-cell"><a class="body-6 underline" href="tel:{{ $r['phone'] }}">{{ $r['phone'] }}</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection
