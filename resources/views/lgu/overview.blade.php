@extends('layouts.portal')

@section('title', 'Town overview')
@section('heading', $currentTown.' overview')
@section('breadcrumb', 'Read-only view of every TODA in the town · '.now()->format('F Y').' so far')
@section('actions')
    @include('lgu._town')
    <a href="{{ route('lgu.reports.monthly') }}" class="btn-navy"><i class="ph ph-file-text" aria-hidden="true"></i> Monthly report</a>
@endsection

@section('content')
    <section class="grid gap-4 sm:grid-cols-2 2xl:grid-cols-4" aria-label="Key figures">
        <x-kpi-card label="TODAs" :value="$kpis['todas']" icon="ph-users-three" tone="sky" :hint="number_format($kpis['drivers']).' member drivers'" />
        <x-kpi-card label="Rides this month" :value="$kpis['rides']" icon="ph-flag-checkered" tone="emerald" hint="Completed, all TODAs" />
        <x-kpi-card label="Papers expired" :value="$kpis['papers_expired']" icon="ph-identification-card" :tone="$kpis['papers_expired'] ? 'crimson' : 'emerald'" :hint="number_format($kpis['papers_expiring']).' more expire within 30 days'" />
        <x-kpi-card label="Open complaints" :value="$kpis['open_complaints']" icon="ph-chats-circle" tone="amber" :hint="number_format($kpis['sos']).' SOS alerts this month'" />
    </section>

    @if (! $has_ordinance)
        <p class="body-6 mt-6 rounded-xl border border-amber-200 dark:border-amber-400/30 bg-amber-50 dark:bg-amber-400/10 p-4 text-amber-900 dark:text-amber-300">No fare ordinance is recorded for {{ $currentTown }} yet, so TODA fares are not checked against one. An iPasada admin records it from the ordinance number and rates.</p>
    @elseif ($kpis['fares_above'])
        <p class="body-6 mt-6 rounded-xl border border-red-200 dark:border-red-400/30 bg-red-50 dark:bg-red-400/10 p-4 text-red-900 dark:text-red-300">{{ $kpis['fares_above'] }} {{ Str::plural('TODA', $kpis['fares_above']) }} charge above the fare ordinance. <a href="{{ route('lgu.fares') }}" class="font-semibold underline">See fares</a>.</p>
    @endif

    <section class="card mt-6 overflow-hidden">
        <div class="p-6">
            <h2 class="heading-6 text-ink">TODAs</h2>
            <p class="caption-5 text-muted">This month so far. Ratings are from passengers; papers are the driver's license, NBI clearance and MTOP.</p>
        </div>
        @if ($rows->isEmpty())
            <x-empty-state icon="ph-users-three" title="No TODAs in this town yet" />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[820px]">
                    <thead class="bg-surface-2"><tr>
                        <th class="table-head">TODA</th><th class="table-head text-right">Drivers</th><th class="table-head text-right">Rides</th><th class="table-head text-right">Rating</th>
                        <th class="table-head text-right">Open complaints</th><th class="table-head text-right">SOS</th><th class="table-head text-right">Papers expired</th><th class="table-head">Accreditation</th><th class="table-head">Fares</th>
                    </tr></thead>
                    <tbody class="divide-y divide-line-soft">
                        @foreach ($rows as $r)
                            <tr>
                                <td class="table-cell"><span class="body-5 text-ink">{{ $r['toda']->code }}</span><span class="caption-5 block text-muted">{{ $r['toda']->name }}</span></td>
                                <td class="table-cell text-right font-mono">{{ number_format($r['members']) }}</td>
                                <td class="table-cell text-right font-mono">{{ number_format($r['rides']) }}</td>
                                <td class="table-cell text-right font-mono">{{ $r['rating'] ? number_format($r['rating'], 2) : '—' }}</td>
                                <td class="table-cell text-right font-mono">{{ number_format($r['open_complaints']) }}</td>
                                <td class="table-cell text-right font-mono">{{ number_format($r['sos']) }}</td>
                                <td class="table-cell text-right font-mono {{ $r['papers_expired'] ? 'text-brand-crimson' : '' }}">
                                    @if ($r['papers_expired'])<a href="{{ route('lgu.registry', ['toda' => $r['toda']->id, 'status' => 'EXPIRED']) }}" class="underline">{{ $r['papers_expired'] }}</a>@else 0 @endif
                                </td>
                                <td class="table-cell caption-4">
                                    @if (! $r['toda']->accreditation_valid_until)<span class="text-muted">Not on file</span>
                                    @elseif ($r['accreditation_ok'])<span class="text-emerald-700 dark:text-emerald-300">Until {{ $r['toda']->accreditation_valid_until->format('M j, Y') }}</span>
                                    @else<span class="font-semibold text-brand-crimson">Expired {{ $r['toda']->accreditation_valid_until->format('M j, Y') }}</span>@endif
                                </td>
                                <td class="table-cell caption-4">{!! $r['fares_ok'] ? '<span class="text-emerald-700 dark:text-emerald-300">Within ordinance</span>' : '<span class="font-semibold text-brand-crimson">Above ordinance</span>' !!}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection
