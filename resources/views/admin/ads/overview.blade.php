@extends('layouts.portal')

@php
    $n = fn ($v) => number_format((int) $v);
    $pct = fn ($v) => number_format((float) $v, 1).'%';
@endphp
@section('title', 'Ad results')
@section('heading', 'Ad results')
@section('breadcrumb', 'Advertising')
@section('actions')
    <form method="POST" action="{{ route('admin.ads.refresh') }}">@csrf<button class="btn-ghost"><i class="ph ph-arrows-clockwise" aria-hidden="true"></i> Update now</button></form>
    <a href="{{ route('admin.ads.index') }}" class="btn-ghost"><i class="ph ph-image-square" aria-hidden="true"></i> Ad campaigns</a>
@endsection

@section('content')
    <p class="caption-5 mb-4 text-slate-500">Last 7 days. Updated every hour{{ $last_rollup ? ', last '.$last_rollup->diffForHumans() : '' }}. Repeated taps and views past the daily limit are not counted.</p>

    <div class="mb-6 grid grid-cols-2 gap-3 sm:grid-cols-4">
        @foreach ([['Live campaigns', $n($live->count())], ['Views', $n($week['views'])], ['Taps', $n($week['taps'])], ['Tap rate', $pct($week['ctr'])]] as [$label, $value])
            <div class="card p-4"><p class="caption-4 text-slate-500">{{ $label }}</p><p class="heading-5 font-mono text-brand-navy">{{ $value }}</p></div>
        @endforeach
    </div>

    <div class="grid gap-6 xl:grid-cols-[1fr_360px]">
        <section class="card overflow-hidden">
            <div class="p-6"><h2 class="heading-6 text-brand-navy">Live now</h2></div>
            @if ($live->isEmpty())
                <x-empty-state icon="ph-image-square" title="No live ads" body="Approved ads show here while they run." />
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[640px]">
                        <thead class="bg-slate-50"><tr><th class="table-head">Campaign</th><th class="table-head text-right">Views</th><th class="table-head text-right">Taps</th><th class="table-head text-right">Rate</th><th class="table-head text-right">Hidden</th><th class="table-head">Ends</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($live as $row)
                                @php $c = $row['campaign']; $w = $row['week']; @endphp
                                <tr>
                                    <td class="table-cell"><a class="body-5 text-brand-navy underline-offset-2 hover:underline" href="{{ route('admin.ads.show', $c) }}">{{ $c->name }}</a><span class="caption-5 block text-slate-500">{{ $c->advertiser?->business_name }}</span></td>
                                    <td class="table-cell text-right font-mono">{{ $n($w['views']) }}</td>
                                    <td class="table-cell text-right font-mono">{{ $n($w['taps']) }}</td>
                                    <td class="table-cell text-right font-mono">{{ $pct($w['ctr']) }}</td>
                                    <td class="table-cell text-right font-mono">{{ $n($w['hides']) }}</td>
                                    <td class="table-cell caption-5 whitespace-nowrap text-slate-600">{{ $c->ends_on->format('M j') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <div class="space-y-6">
            @foreach ([['Best tap rate', $best, 'text-emerald-700'], ['Lowest tap rate', $worst, 'text-red-700']] as [$title, $list, $tone])
                <section class="card p-6">
                    <h2 class="heading-6 text-brand-navy">{{ $title }}</h2>
                    <p class="caption-5 text-slate-500">All time, ads with at least {{ \App\Services\AdAnalyticsService::RANK_MIN_VIEWS }} views.</p>
                    <ul class="mt-3 space-y-2">
                        @forelse ($list as $row)
                            <li class="flex items-baseline gap-2">
                                <a class="body-6 flex-1 truncate text-brand-navy underline" href="{{ route('admin.ads.show', $row['campaign']) }}">{{ $row['campaign']->name }}</a>
                                <span class="caption-3 font-mono {{ $tone }}">{{ $pct($row['life']['ctr']) }}</span>
                            </li>
                        @empty
                            <li class="caption-5 text-slate-500">Not enough views yet.</li>
                        @endforelse
                    </ul>
                </section>
            @endforeach

            <section class="card p-6">
                <h2 class="heading-6 text-brand-navy">Ending in 7 days</h2>
                <ul class="mt-3 space-y-2">
                    @forelse ($ending as $c)
                        <li class="flex items-baseline gap-2">
                            <a class="body-6 flex-1 truncate text-brand-navy underline" href="{{ route('admin.ads.show', $c) }}">{{ $c->name }}</a>
                            <span class="caption-5 text-slate-500">{{ $c->ends_on->isToday() ? 'today' : $c->ends_on->format('M j') }}</span>
                        </li>
                    @empty
                        <li class="caption-5 text-slate-500">None.</li>
                    @endforelse
                </ul>
            </section>
        </div>
    </div>
@endsection
