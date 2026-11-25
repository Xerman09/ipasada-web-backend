@extends('layouts.portal')

@section('title', 'SOS command center')
@section('heading', 'SOS command center')
@section('breadcrumb', 'Overview')

@section('content')
<div x-data="sosCenter({ url: @js(route('admin.sos.feed')), initial: @js($incidents) })">
    <section class="card overflow-hidden" x-data="overviewMap({ sos: @js($incidents) })">
        <div class="flex flex-wrap items-center gap-3 p-6">
            <div class="flex-1">
                <h2 class="heading-6 text-brand-navy">Live alert map</h2>
                <p class="caption-5 text-slate-500">New alerts sound a chime. Keep this tab open during operating hours.</p>
            </div>
            <span class="caption-3 inline-flex items-center gap-2 rounded-full px-3 py-1"
                  :class="incidents.length ? 'bg-brand-crimson text-white' : 'bg-emerald-100 text-emerald-800'"
                  x-text="incidents.length ? incidents.length + ' open' : 'All clear'"></span>
        </div>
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
