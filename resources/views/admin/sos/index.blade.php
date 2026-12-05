@extends('layouts.portal')

@section('title', 'SOS command center')
@section('heading', 'SOS command center')
@section('breadcrumb', 'Overview')

@section('content')
@if ($rideChecks->isNotEmpty())
    <section class="card mb-6 overflow-hidden border-2 border-amber-300" aria-labelledby="ride-checks-title">
        <div class="p-6">
            <h2 id="ride-checks-title" class="heading-6 text-brand-navy"><i class="ph-fill ph-warning text-amber-600" aria-hidden="true"></i> No answer to “Is everything OK?”</h2>
            <p class="caption-5 text-slate-500">The trip stopped or left its route, and a passenger did not answer within 3 minutes. Call them, then mark it checked.</p>
        </div>
        <ul class="divide-y divide-slate-100 border-t border-slate-100">
            @foreach ($rideChecks as $rc)
                <li class="flex flex-wrap items-center gap-3 px-6 py-4">
                    <div class="min-w-0 flex-1">
                        <p class="body-5 text-brand-navy">{{ \App\Models\RideCheck::REASONS[$rc->reason] ?? $rc->reason }} <span class="caption-5 text-slate-500">· asked {{ $rc->asked_at->diffForHumans() }}{{ $rc->trip?->toda ? ' · '.$rc->trip->toda->code : '' }}</span></p>
                        <p class="caption-5 text-slate-600">
                            Driver: {{ $rc->trip?->driver?->full_name }} <a class="underline" href="tel:{{ $rc->trip?->driver?->phone_number }}">{{ $rc->trip?->driver?->phone_number }}</a>
                            @foreach ($rc->trip?->bookings ?? [] as $b)
                                · Passenger: {{ $b->passenger?->full_name }} <a class="underline" href="tel:{{ $b->passenger?->phone_number }}">{{ $b->passenger?->phone_number }}</a>
                            @endforeach
                        </p>
                    </div>
                    @if ($rc->latitude)
                        <a class="btn-ghost" target="_blank" rel="noopener" href="https://www.openstreetmap.org/?mlat={{ $rc->latitude }}&mlon={{ $rc->longitude }}#map=17/{{ $rc->latitude }}/{{ $rc->longitude }}"><i class="ph ph-map-pin" aria-hidden="true"></i> Where</a>
                    @endif
                    <form method="POST" action="{{ route('admin.sos.ride-check', $rc) }}">@csrf<button class="btn-primary">Mark checked</button></form>
                </li>
            @endforeach
        </ul>
    </section>
@endif
<div x-data="sosCenter({ url: @js(route('admin.sos.feed')), initial: @js($incidents) })">
    <section class="card overflow-hidden" x-data="overviewMap({ sos: @js($incidents) })">
        <div class="flex flex-wrap items-center gap-3 p-6">
            <div class="flex-1">
                <h2 class="heading-6 text-brand-navy">Live alert map</h2>
                <p class="caption-5 text-slate-500">New alerts sound a chime. Keep this tab open during operating hours.</p>
            </div>
            <button type="button" class="btn-ghost" @click="toggleSound()" :aria-pressed="soundOn.toString()">
                <i class="ph" :class="soundOn ? 'ph-speaker-high' : 'ph-speaker-slash'" aria-hidden="true"></i>
                <span x-text="soundOn ? 'Sound on' : 'Sound off'"></span>
            </button>
            <button type="button" class="btn-ghost" x-show="soundOn" @click="testSound()"><i class="ph ph-play" aria-hidden="true"></i> Test sound</button>
            <span class="caption-3 inline-flex items-center gap-2 rounded-full px-3 py-1"
                  :class="incidents.length ? 'bg-brand-crimson text-white' : 'bg-emerald-100 text-emerald-800'"
                  x-text="incidents.length ? incidents.length + ' open' : 'All clear'"></span>
        </div>
        <p x-cloak x-show="soundBlocked" class="caption-2 mx-6 mb-4 rounded-lg bg-amber-50 p-3 text-amber-900">
            <i class="ph ph-speaker-simple-x" aria-hidden="true"></i> Your browser is holding the alert sound back. Click anywhere on this page once so new alerts can chime.
        </p>
        <div x-ref="map" class="h-[420px] w-full bg-slate-100" role="img" aria-label="Map of open SOS alerts"></div>
    </section>

    <p x-cloak x-show="error" class="caption-2 mt-4 rounded-lg bg-red-50 p-3 text-brand-crimson" x-text="error"></p>

    <section class="mt-6 grid gap-4 md:grid-cols-2" aria-label="Open alerts">
        <template x-for="i in incidents" :key="i.id">
            <article class="card p-6" :class="i.status === 'TRIGGERED' && 'border-brand-crimson'">
                <div class="flex items-start gap-3">
                    <span class="flex size-10 items-center justify-center rounded-xl" :class="i.status === 'TRIGGERED' ? 'bg-brand-crimson text-white' : 'bg-amber-100 text-amber-800'">
                        <i class="ph-fill ph-siren text-xl" aria-hidden="true"></i>
                    </span>
                    <div class="min-w-0 flex-1">
                        <p class="title-3 text-brand-navy" x-text="i.reporter"></p>
                        <p class="caption-5 text-slate-500" x-text="[i.reporter_role === 'DRIVER' ? 'Driver' : 'Passenger', i.toda, i.age].filter(Boolean).join(' · ')"></p>
                    </div>
                    <span class="caption-3 rounded-full px-2 py-0.5" :class="i.status === 'TRIGGERED' ? 'bg-brand-crimson text-white' : 'bg-amber-100 text-amber-800'" x-text="i.status === 'TRIGGERED' ? 'Triggered' : 'Responding'"></span>
                </div>
                <div class="mt-4 flex flex-wrap gap-2">
                    <button type="button" class="btn-ghost" @click="focus(i)"><i class="ph ph-crosshair" aria-hidden="true"></i> Locate</button>
                    <template x-if="i.status === 'TRIGGERED'">
                        <form method="POST" :action="i.action">@csrf<input type="hidden" name="status" value="RESPONDED"><button class="btn-primary">Mark responding</button></form>
                    </template>
                    <form method="POST" :action="i.action">@csrf<input type="hidden" name="status" value="RESOLVED"><button class="btn-success">Resolve</button></form>
                    <form method="POST" :action="i.action">@csrf<input type="hidden" name="status" value="FALSE_ALARM"><button class="btn-ghost">False alarm</button></form>
                </div>
            </article>
        </template>
    </section>
    <template x-if="incidents.length === 0">
        <div class="card mt-6"><x-empty-state icon="ph-shield-check" title="No open SOS alerts" body="Alerts from passengers and drivers appear here within seconds of the slider being pulled." /></div>
    </template>
</div>
@endsection

@section('inspector')
    <div class="card p-6">
        <h2 class="heading-6 text-brand-navy">Recently closed</h2>
        @forelse ($recent as $r)
            <div class="mt-4 flex items-center gap-3">
                <span class="body-6 flex-1 text-slate-700">{{ $r->reporter?->full_name ?? 'Unknown' }}<span class="caption-5 block text-slate-500">{{ $r->resolved_at?->diffForHumans() ?? $r->updated_at->diffForHumans() }}</span></span>
                <x-status-badge :status="$r->status" />
            </div>
        @empty
            <p class="body-6 mt-2 text-slate-500">Closed alerts are listed here for the shift handover.</p>
        @endforelse
    </div>
@endsection
