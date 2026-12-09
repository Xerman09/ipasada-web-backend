@extends('layouts.portal')

@section('title', 'Live queue monitor')
@section('heading', $terminals->count() === 1 ? $terminals->first()->name : 'Live queue monitor')
@section('breadcrumb')
    @if ($terminals->count() === 1)<a href="{{ route('toda.queue.index') }}" class="hover:underline">Live queue monitor</a>@else{{ $currentToda->name }}@endif
@endsection

@section('content')
<div x-data="queueManager({ baseUrl: @alpine(url('toda/queue')) })" @keydown.escape.window="close">
    @if ($terminals->isEmpty())
        <div class="card"><x-empty-state icon="ph-map-pin-area" title="Your TODA has no terminals yet" body="Ask an administrator to draw your terminal geofence. The live queue appears here once drivers check in." /></div>
    @else
        <div x-data="queueBoard({ url: @alpine(route('dashboard.queue')), terminalIds: @alpine($terminals->pluck('id')), initial: @alpine($rows) })" class="space-y-6">
            <div class="flex flex-wrap items-center gap-3">
                <span class="caption-4 inline-flex items-center gap-2 rounded-full bg-surface px-3 py-1 text-ink-3 ring-1 ring-line">
                    <span class="size-2 rounded-full" :class="live ? 'bg-brand-emerald' : 'bg-brand-amber'"></span>
                    <span x-text="(live ? 'Live' : 'Polling every 10 s') + ' · updated ' + updatedLabel"></span>
                </span>
                <p class="caption-5 text-muted">Move or remove a driver only with a reason. Every change is written to the audit trail and queue log.</p>
            </div>
            <p x-cloak x-show="error" class="caption-2 rounded-lg bg-red-50 dark:bg-red-400/10 p-3 text-brand-crimson" x-text="error"></p>

            @foreach ($terminals as $terminal)
                <section class="card overflow-hidden">
                    <div class="flex flex-wrap items-center gap-3 p-6">
                        <div class="flex-1">
                            <h2 class="heading-6 text-ink">{{ $terminal->name }}</h2>
                            <p class="caption-5 text-muted">Geofence {{ $terminal->geofence_radius_meters }} m · <span x-text="byTerminal(@alpine($terminal->id)).length + ' in line'"></span></p>
                        </div>
                        @if ($terminals->count() > 1)
                            <a href="{{ route('toda.terminals.show', $terminal) }}" class="btn-ghost"><i class="ph ph-arrows-out-simple" aria-hidden="true"></i> Full screen board</a>
                        @endif
                    </div>
                    @include('partials.queue-table', ['showToda' => false, 'actions' => true, 'rowsExpr' => 'byTerminal('.json_encode($terminal->id).')'])
                </section>
            @endforeach
        </div>

        <section class="card mt-6 overflow-hidden" x-data="overviewMap({ terminals: @alpine($mapTerminals) })">
            <div class="p-6"><h2 class="heading-6 text-ink">Terminal geofences</h2></div>
            <div x-ref="map" class="h-80 w-full bg-surface-3" role="img" aria-label="Map of your terminals"></div>
        </section>
    @endif

    {{-- Manage dialog --}}
    <div x-cloak x-show="manage" x-transition.opacity.duration.300ms class="fixed inset-0 z-50 flex items-center justify-center bg-brand-navy/60 p-4" role="dialog" aria-modal="true" aria-labelledby="manage-title">
        <form method="POST" class="card w-full max-w-md p-6" @click.outside="close" :action="actionUrl">
            @csrf
            <input type="hidden" name="direction" :value="action">
            <h2 id="manage-title" class="heading-6 text-ink"
                x-text="title"></h2>
            <p class="body-6 mt-1 text-muted" x-text="where"></p>
            <label for="reason" class="label mt-4">Reason for the audit trail</label>
            <textarea id="reason" name="reason" x-ref="reason" rows="3" required minlength="5" class="input" placeholder="Driver left the terminal to refuel."></textarea>
            <div class="mt-4 flex gap-2">
                <button type="submit" class="flex-1" :class="action === 'remove' ? 'btn-danger' : 'btn-primary'" x-text="action === 'remove' ? 'Remove driver' : 'Move driver'"></button>
                <button type="button" class="btn-ghost" @click="close">Cancel</button>
            </div>
        </form>
    </div>
</div>
@endsection
