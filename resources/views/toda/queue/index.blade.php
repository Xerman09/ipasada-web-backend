@extends('layouts.portal')

@section('title', 'Live queue monitor')
@section('heading', $terminals->count() === 1 ? $terminals->first()->name : 'Live queue monitor')
@section('breadcrumb')
    @if ($terminals->count() === 1)<a href="{{ route('toda.queue.index') }}" class="hover:underline">Live queue monitor</a>@else{{ $currentToda->name }}@endif
@endsection

@section('content')
<div x-data="{ manage: null, openManage(row, action) { this.manage = { row, action }; this.$nextTick(() => this.$refs.reason?.focus()) } }"
     @keydown.escape.window="manage = null">
    @if ($terminals->isEmpty())
        <div class="card"><x-empty-state icon="ph-map-pin-area" title="Your TODA has no terminals yet" body="Ask an administrator to draw your terminal geofence. The live queue appears here once drivers check in." /></div>
    @else
        <div x-data="queueBoard({ url: @js(route('dashboard.queue')), terminalIds: @js($terminals->pluck('id')), initial: @js($rows) })" class="space-y-6">
            <div class="flex flex-wrap items-center gap-3">
                <span class="caption-4 inline-flex items-center gap-2 rounded-full bg-white px-3 py-1 text-slate-600 ring-1 ring-slate-200">
                    <span class="size-2 rounded-full" :class="live ? 'bg-brand-emerald' : 'bg-brand-amber'"></span>
                    <span x-text="(live ? 'Live' : 'Polling every 10 s') + ' · updated ' + updatedLabel"></span>
                </span>
                <p class="caption-5 text-slate-500">Move or remove a driver only with a reason. Every change is written to the audit trail and queue log.</p>
            </div>
            <p x-cloak x-show="error" class="caption-2 rounded-lg bg-red-50 p-3 text-brand-crimson" x-text="error"></p>

            @foreach ($terminals as $terminal)
                <section class="card overflow-hidden">
                    <div class="flex flex-wrap items-center gap-3 p-6">
                        <div class="flex-1">
                            <h2 class="heading-6 text-brand-navy">{{ $terminal->name }}</h2>
                            <p class="caption-5 text-slate-500">Geofence {{ $terminal->geofence_radius_meters }} m · <span x-text="byTerminal(@js($terminal->id)).length + ' in line'"></span></p>
                        </div>
                        @if ($terminals->count() > 1)
                            <a href="{{ route('toda.terminals.show', $terminal) }}" class="btn-ghost"><i class="ph ph-arrows-out-simple" aria-hidden="true"></i> Full screen board</a>
                        @endif
                    </div>
                    @include('partials.queue-table', ['showToda' => false, 'actions' => true, 'rowsExpr' => 'byTerminal('.json_encode($terminal->id).')'])
                </section>
            @endforeach
        </div>

        <section class="card mt-6 overflow-hidden" x-data="overviewMap({ terminals: @js($mapTerminals) })">
            <div class="p-6"><h2 class="heading-6 text-brand-navy">Terminal geofences</h2></div>
            <div x-ref="map" class="h-80 w-full bg-slate-100" role="img" aria-label="Map of your terminals"></div>
        </section>
    @endif

    {{-- Manage dialog --}}
    <div x-cloak x-show="manage" x-transition.opacity.duration.300ms class="fixed inset-0 z-50 flex items-center justify-center bg-brand-navy/60 p-4" role="dialog" aria-modal="true" aria-labelledby="manage-title">
        <form method="POST" class="card w-full max-w-md p-6" @click.outside="manage = null"
              :action="manage && (manage.action === 'remove' ? @js(url('toda/queue')) + '/' + manage.row.id + '/remove' : @js(url('toda/queue')) + '/' + manage.row.id + '/move')">
            @csrf
            <input type="hidden" name="direction" :value="manage?.action">
            <h2 id="manage-title" class="heading-6 text-brand-navy"
                x-text="manage && (manage.action === 'remove' ? 'Remove ' + manage.row.driver_name + ' from the queue' : 'Move ' + manage.row.driver_name + ' ' + manage.action)"></h2>
            <p class="body-6 mt-1 text-slate-500" x-text="manage && ('Currently #' + manage.row.position + ' at ' + manage.row.terminal_name + '.')"></p>
            <label for="reason" class="label mt-4">Reason for the audit trail</label>
            <textarea id="reason" name="reason" x-ref="reason" rows="3" required minlength="5" class="input" placeholder="Driver left the terminal to refuel."></textarea>
            <div class="mt-4 flex gap-2">
                <button type="submit" class="flex-1" :class="manage?.action === 'remove' ? 'btn-danger' : 'btn-primary'" x-text="manage?.action === 'remove' ? 'Remove driver' : 'Move driver'"></button>
                <button type="button" class="btn-ghost" @click="manage = null">Cancel</button>
            </div>
        </form>
    </div>
</div>
@endsection
