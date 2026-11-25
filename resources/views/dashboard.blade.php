@extends('layouts.portal')

@section('title', 'Overview')
@section('heading', $isPresident ? 'My TODA overview' : 'Command center')
@section('breadcrumb', now()->format('l, F j · g:i A'))

@section('actions')
    @if ($isPresident)
        <a href="{{ route('toda.queue.index') }}" class="btn-navy"><i class="ph ph-queue" aria-hidden="true"></i> Open queue monitor</a>
    @else
        <a href="{{ route('admin.sos.index') }}" class="btn-danger"><i class="ph ph-siren" aria-hidden="true"></i> SOS command center</a>
    @endif
@endsection

@section('content')
    <section class="grid gap-4 sm:grid-cols-2 2xl:grid-cols-4" aria-label="Key metrics">
        @foreach ($kpis as $kpi)
            <x-kpi-card :label="$kpi['label']" :value="$kpi['value']" :icon="$kpi['icon']" :tone="$kpi['tone']" :hint="$kpi['hint']" />
        @endforeach
    </section>

    <section class="card mt-6 overflow-hidden"
             x-data="queueBoard({ url: @js(route('dashboard.queue')), terminalIds: @js($terminals->pluck('id')), initial: @js($rows) })">
        <div class="flex flex-wrap items-center gap-3 p-6">
            <div class="flex-1">
                <h2 class="heading-6 text-brand-navy">Live terminal queue</h2>
                <p class="caption-5 text-slate-500">FIFO order across {{ $terminals->count() }} {{ Str::plural('terminal', $terminals->count()) }}. Stale heartbeats are flagged in red.</p>
            </div>
            <span class="caption-4 inline-flex items-center gap-2 rounded-full bg-slate-100 px-3 py-1 text-slate-600">
                <span class="size-2 rounded-full" :class="live ? 'bg-brand-emerald' : 'bg-brand-amber'"></span>
                <span x-text="(live ? 'Live' : 'Polling') + ' · updated ' + updatedLabel"></span>
            </span>
        </div>
        <p x-cloak x-show="error" class="caption-2 mx-6 mb-4 rounded-lg bg-red-50 p-3 text-brand-crimson" x-text="error"></p>
        @include('partials.queue-table', ['showToda' => ! $isPresident])
    </section>

    <section class="card mt-6 overflow-hidden" x-data="overviewMap({ terminals: @js($terminals), sos: @js($sos) })">
        <div class="flex flex-wrap items-center gap-3 p-6">
            <div class="flex-1">
                <h2 class="heading-6 text-brand-navy">Geofence map</h2>
                <p class="caption-5 text-slate-500">Terminal centres with their check-in radius. Red pins are open SOS alerts.</p>
            </div>
            <div class="caption-4 flex flex-wrap gap-4 text-slate-600">
                <span class="inline-flex items-center gap-2"><span class="size-3 rounded-full bg-brand-amber"></span>Terminal</span>
                <span class="inline-flex items-center gap-2"><span class="size-3 rounded-full bg-brand-crimson"></span>SOS</span>
            </div>
        </div>
        <div x-ref="map" class="h-96 w-full bg-slate-100" role="img" aria-label="Map of terminals and SOS alerts"></div>
    </section>
@endsection

@section('inspector')
    <div class="card p-6">
        <div class="flex items-center justify-between gap-3">
            <h2 class="heading-6 text-brand-navy">Compliance queue</h2>
            <a href="{{ $isPresident ? route('toda.vetting.index') : route('admin.drivers.index') }}" class="caption-3 text-brand-sky hover:underline">See all</a>
        </div>
        <p class="caption-5 mt-1 text-slate-500">{{ $isPresident ? 'Applicants waiting for your endorsement.' : 'Gate 6 final approvals and new submissions.' }}</p>

        @forelse ($pending as $item)
            <a href="{{ $item['url'] }}" class="mt-4 flex items-center gap-3 rounded-xl border border-slate-200 p-3 transition duration-300 ease-brand hover:bg-slate-50 focus-visible:outline-2 focus-visible:outline-brand-amber">
                <span class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-slate-100 text-slate-600"><i class="ph ph-user" aria-hidden="true"></i></span>
                <span class="min-w-0 flex-1">
                    <span class="title-4 block truncate text-brand-navy">{{ $item['name'] }}</span>
                    <span class="caption-5 text-slate-500">{{ $item['submitted'] }}</span>
                </span>
                <x-status-badge :status="$item['status']" />
            </a>
        @empty
            <x-empty-state icon="ph-seal-check" title="All caught up" body="No driver applications are waiting right now." class="py-8" />
        @endforelse
    </div>

    <div class="card mt-4 p-6">
        <h2 class="heading-6 text-brand-navy">Open SOS alerts</h2>
        @forelse ($sos as $alert)
            <div class="mt-4 flex items-center gap-3 rounded-xl bg-red-50 p-3">
                <i class="ph-fill ph-siren text-xl text-brand-crimson" aria-hidden="true"></i>
                <span class="body-5 flex-1 text-red-900">{{ $alert['reporter'] ?? 'Unknown reporter' }}</span>
                <x-status-badge :status="$alert['status']" />
            </div>
        @empty
            <p class="body-6 mt-2 text-slate-500">No open alerts. You will hear a chime when one comes in on the SOS command center.</p>
        @endforelse
        @unless ($isPresident)
            <a href="{{ route('admin.sos.index') }}" class="btn-ghost mt-4 w-full">Open command center</a>
        @endunless
    </div>
@endsection
