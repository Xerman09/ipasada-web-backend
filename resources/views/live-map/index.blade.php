@extends('layouts.portal')

@php
    $links = [
        'ride' => route($routes.'.rides.show', '__ID__'),
        'conduct' => route($routes.'.conduct.show', '__ID__'),
        'sos' => $isAdmin ? route('admin.sos.index') : null,
    ];
@endphp
@section('title', 'Live map')
@section('heading', 'Live map')
@section('breadcrumb', $isAdmin ? 'Overview' : 'My TODA')

@section('content')
    <div x-data="liveOpsMap({ feedUrl: @js($feedUrl), initial: @js($initial), links: @js($links) })" class="space-y-4">
        <div class="grid gap-4 sm:grid-cols-3 xl:grid-cols-5">
            @foreach ([
                ['Drivers online', 'online', 'ph-broadcast', 'text-emerald-600'],
                ['On a trip', 'on_trip', 'ph-steering-wheel', 'text-sky-600'],
                ['In a queue', 'in_queue', 'ph-queue', 'text-amber-600'],
                ['Active trips', 'active_trips', 'ph-path', 'text-brand-navy'],
                ['Open SOS', 'open_sos', 'ph-siren', 'text-brand-crimson'],
            ] as [$label, $key, $icon, $color])
                <div class="card p-4">
                    <p class="caption-4 flex items-center gap-1.5 text-slate-500"><i class="ph {{ $icon }} {{ $color }}" aria-hidden="true"></i> {{ $label }}</p>
                    <p class="heading-6 mt-1 text-brand-navy" x-text="data.counts.{{ $key }}">{{ $initial['counts'][$key] }}</p>
                </div>
            @endforeach
        </div>

        <div class="card flex flex-wrap items-center gap-4 p-4">
            @if ($isAdmin)
                <div class="flex items-center gap-2">
                    <label for="toda" class="caption-4 text-slate-500">TODA</label>
                    <select id="toda" x-model="toda" class="input w-56">
                        <option value="">All TODAs</option>
                        @foreach ($todas as $t)<option value="{{ $t->id }}">{{ $t->code }} · {{ $t->name }}</option>@endforeach
                    </select>
                </div>
            @endif
            <fieldset class="flex flex-wrap items-center gap-3">
                <legend class="sr-only">Show on the map</legend>
                <label class="caption-4 flex items-center gap-1.5"><input type="checkbox" x-model="show.drivers"> <span class="inline-block size-2.5 rounded-full bg-emerald-500"></span> Drivers</label>
                <label class="caption-4 flex items-center gap-1.5"><input type="checkbox" x-model="show.trips"> <span class="inline-block size-2.5 rounded-full bg-sky-500"></span> Trip stops</label>
                <label class="caption-4 flex items-center gap-1.5"><input type="checkbox" x-model="show.terminals"> <span class="inline-block size-2.5 rounded-full bg-amber-500"></span> Terminals</label>
                <label class="caption-4 flex items-center gap-1.5"><input type="checkbox" x-model="show.sos"> <span class="inline-block size-2.5 rounded-full bg-red-600"></span> SOS</label>
            </fieldset>
            <p class="caption-5 ml-auto text-slate-500" aria-live="polite">
                <span x-show="!error">Updated <span x-text="updatedAt.toLocaleTimeString()"></span> · refreshes every 10 s</span>
                <span x-show="error" x-text="error" class="text-brand-crimson"></span>
            </p>
        </div>

        <div class="grid gap-4 xl:grid-cols-[1fr_300px]">
            <div class="card overflow-hidden">
                <div x-ref="map" class="h-[620px] w-full" role="application" aria-label="Live map of drivers, trips, terminals and SOS alerts"></div>
            </div>
            <aside class="card overflow-hidden">
                <div class="p-4">
                    <h2 class="title-4 text-brand-navy">Needs attention</h2>
                    <p class="caption-5 text-slate-500">Open SOS alerts, newest first. Click one to fly to it.</p>
                </div>
                <ul class="divide-y divide-slate-100">
                    <template x-for="s in data.sos" :key="s.id">
                        <li>
                            <button type="button" class="flex w-full items-center gap-3 px-4 py-3 text-left hover:bg-slate-50" @click="focus(s.lat, s.lng)">
                                <i class="ph ph-siren text-xl text-brand-crimson" aria-hidden="true"></i>
                                <span class="min-w-0 flex-1">
                                    <span class="body-5 block truncate text-brand-navy" x-text="s.reporter ?? 'Someone'"></span>
                                    <span class="caption-5 text-slate-500" x-text="s.status.toLowerCase() + ' · ' + s.minutes_ago + ' min ago'"></span>
                                </span>
                            </button>
                        </li>
                    </template>
                    <li x-show="!data.sos.length" class="body-6 px-4 py-3 text-slate-500">No open SOS alerts.</li>
                </ul>
                <div class="border-t border-slate-100 p-4">
                    <h2 class="title-4 text-brand-navy">Terminal queues</h2>
                    <ul class="mt-2 space-y-1">
                        <template x-for="t in data.terminals" :key="t.id">
                            <li>
                                <button type="button" class="flex w-full justify-between gap-2 rounded px-1 py-1 text-left hover:bg-slate-50" @click="focus(t.lat, t.lng)">
                                    <span class="body-6 truncate text-brand-navy" x-text="t.name"></span>
                                    <span class="caption-4 font-mono text-slate-500" x-text="t.queue"></span>
                                </button>
                            </li>
                        </template>
                    </ul>
                </div>
            </aside>
        </div>
        <p class="caption-5 text-slate-500">Drivers show while their app sends GPS (the last 10 minutes). Blue: on a trip. Amber: waiting in a terminal queue. Green: online. White dots are pickups, blue dots drop-offs.</p>
    </div>
@endsection
