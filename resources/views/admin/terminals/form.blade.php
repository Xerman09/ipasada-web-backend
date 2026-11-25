@extends('layouts.portal')

@php
    $editing = $terminal->exists;
    $lat = old('latitude', $terminal->location?->latitude);
    $lng = old('longitude', $terminal->location?->longitude);
    $selected = old('toda_id', $terminal->toda_id) ?? $todas->first()['id'] ?? null;
@endphp
@section('title', $editing ? 'Edit '.$terminal->name : 'Add terminal')
@section('heading', $editing ? 'Edit '.$terminal->name : 'Add terminal')
@section('breadcrumb')<a href="{{ route('admin.terminals.index') }}" class="hover:underline">Terminals</a>@endsection

@section('content')
@if ($todas->isEmpty())
    <div class="card">
        <x-empty-state icon="ph-users-three" title="Create a TODA first" body="Every terminal belongs to a TODA.">
            <a href="{{ route('admin.todas.create') }}" class="btn-primary">Add TODA</a>
        </x-empty-state>
    </div>
@else
<form method="POST" action="{{ $editing ? route('admin.terminals.update', $terminal) : route('admin.terminals.store') }}"
      x-data="pointPicker({ lat: @js($lat !== null ? (float) $lat : null), lng: @js($lng !== null ? (float) $lng : null), radius: @js((int) old('geofence_radius_meters', $terminal->geofence_radius_meters ?? 50)),
               context: @js($todas->firstWhere('id', $selected)['boundary'] ?? []) })"
      class="grid gap-6 2xl:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)]">
    @csrf
    @if ($editing) @method('PUT') @endif

    <div class="card space-y-4 p-6">
        <h2 class="heading-6 text-brand-navy">Details</h2>
        <div>
            <label for="toda_id" class="label">TODA</label>
            <select id="toda_id" name="toda_id" class="input" required>
                @foreach ($todas as $t)
                    <option value="{{ $t['id'] }}" @selected($selected === $t['id'])>{{ $t['label'] }}</option>
                @endforeach
            </select>
        </div>
        <x-field name="name" label="Terminal name" :value="$terminal->name" required maxlength="100" placeholder="Public Market Terminal" />

        <div>
            <label for="geofence_radius_meters" class="label">Geofence radius <span class="caption-4 text-slate-500" x-text="'· ' + radius + ' m'"></span></label>
            <input id="geofence_radius_meters" name="geofence_radius_meters" type="range" min="10" max="300" step="5" x-model.number="radius" class="w-full accent-brand-amber">
            <p class="caption-5 mt-1 text-slate-500">Drivers must be inside this circle to join the queue. 50 m is the default.</p>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label for="latitude" class="label">Latitude</label>
                <input id="latitude" name="latitude" x-model.number="lat" class="input font-mono" inputmode="decimal" required>
            </div>
            <div>
                <label for="longitude" class="label">Longitude</label>
                <input id="longitude" name="longitude" x-model.number="lng" class="input font-mono" inputmode="decimal" required @change="draw()">
            </div>
        </div>
        @error('latitude')<p class="field-error">{{ $message }}</p>@enderror

        <label class="body-6 flex items-center gap-2 text-slate-700">
            <input type="hidden" name="is_active" value="0">
            <input type="checkbox" name="is_active" value="1" class="size-4 accent-brand-amber" @checked(old('is_active', $terminal->is_active ?? true))> Terminal is open for queueing
        </label>

        <div class="flex flex-wrap gap-2 pt-2">
            <button type="submit" class="btn-primary">{{ $editing ? 'Save changes' : 'Create terminal' }}</button>
            <a href="{{ route('admin.terminals.index') }}" class="btn-ghost">Cancel</a>
        </div>
    </div>

    <div class="card overflow-hidden">
        <div class="p-6">
            <h2 class="heading-6 text-brand-navy">Terminal centre</h2>
            <p class="caption-5 text-slate-500">Click the map to place the centre. The dashed outline is the TODA boundary.</p>
        </div>
        <div x-ref="map" class="h-[480px] w-full bg-slate-100" role="application" aria-label="Terminal location editor map"></div>
    </div>
</form>

@if ($editing)
    <form method="POST" action="{{ route('admin.terminals.destroy', $terminal) }}" class="card mt-6 flex flex-wrap items-center gap-4 p-6"
          x-data @submit="if (!confirm('Remove this terminal?')) $event.preventDefault()">
        @csrf @method('DELETE')
        <div class="flex-1">
            <p class="title-3 text-brand-navy">Remove this terminal</p>
            <p class="caption-5 text-slate-500">Only possible when nobody is queued here.</p>
        </div>
        <button type="submit" class="btn-danger">Remove terminal</button>
    </form>
@endif
@endif
@endsection
