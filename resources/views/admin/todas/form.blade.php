@extends('layouts.portal')

@php $editing = $toda->exists; @endphp
@section('title', $editing ? 'Edit '.$toda->name : 'Add TODA')
@section('heading', $editing ? 'Edit '.$toda->name : 'Add TODA')
@section('breadcrumb')<a href="{{ route('admin.todas.index') }}" class="hover:underline">TODAs</a>@endsection

@section('content')
<form method="POST" action="{{ $editing ? route('admin.todas.update', $toda) : route('admin.todas.store') }}"
      x-data="polygonPicker({ points: @js(old('boundary') ? json_decode(old('boundary'), true) : $points) })" class="grid gap-6 2xl:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)]">
    @csrf
    @if ($editing) @method('PUT') @endif

    <div class="card space-y-4 p-6">
        <h2 class="heading-6 text-brand-navy">Details</h2>
        <x-field name="name" label="TODA name" :value="$toda->name" required maxlength="150" placeholder="Poblacion Public Market TODA" />
        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="code" label="Code" :value="$toda->code" required maxlength="20" placeholder="SPL-POB-01" help="Letters, numbers and dashes." />
            <x-field name="lgu_municipality" label="Town" :value="$toda->lgu_municipality" required maxlength="100" list="town-names" autocomplete="off" help="Pick a town from Towns. A new name is added as an open town." />
            <datalist id="town-names">@foreach (\App\Support\TownScope::names(auth()->user()) as $t)<option value="{{ $t }}"></option>@endforeach</datalist>
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="accreditation_number" label="LGU accreditation no." :value="$toda->accreditation_number" maxlength="60" />
            <x-field name="accreditation_valid_until" label="Accreditation valid until" type="date" :value="$toda->accreditation_valid_until?->toDateString()" help="Update this when the TODA renews." />
        </div>
        <div>
            <label for="president_user_id" class="label">TODA president</label>
            <select id="president_user_id" name="president_user_id" class="input">
                <option value="">Not assigned yet</option>
                @foreach ($presidents as $p)
                    <option value="{{ $p->id }}" @selected(old('president_user_id', $toda->president_user_id) === $p->id)>
                        {{ $p->full_name }} · {{ $p->phone_number }}{{ $p->toda_id && $p->toda_id !== $toda->id ? ' (moves from another TODA)' : '' }}
                    </option>
                @endforeach
            </select>
            <p class="caption-5 mt-1 text-slate-500">Need a new account? <a href="{{ route('admin.users.create') }}" class="text-brand-sky hover:underline">Create a TODA president</a>.</p>
        </div>
        <div class="flex flex-wrap gap-2 pt-2">
            <button type="submit" class="btn-primary">{{ $editing ? 'Save changes' : 'Create TODA' }}</button>
            <a href="{{ route('admin.todas.index') }}" class="btn-ghost">Cancel</a>
        </div>
    </div>

    <div class="card overflow-hidden">
        <div class="flex flex-wrap items-center gap-3 p-6">
            <div class="flex-1">
                <h2 class="heading-6 text-brand-navy">Service boundary</h2>
                <p class="caption-5 text-slate-500">Click the map to add corners in order. Stored as an SRID 4326 polygon.</p>
            </div>
            <span class="caption-4 rounded-full bg-slate-100 px-3 py-1 text-slate-600" x-text="points.length + ' points'"></span>
            <button type="button" class="btn-ghost" @click="undo()" :disabled="!points.length"><i class="ph ph-arrow-counter-clockwise" aria-hidden="true"></i> Undo</button>
            <button type="button" class="btn-ghost" @click="clear()" :disabled="!points.length">Clear</button>
        </div>
        <input type="hidden" name="boundary" :value="json">
        @error('boundary')<p class="field-error mx-6 mb-4">{{ $message }}</p>@enderror
        <div x-ref="map" class="h-[480px] w-full bg-slate-100" role="application" aria-label="Boundary editor map"></div>
    </div>
</form>

@if ($editing)
    <form method="POST" action="{{ route('admin.todas.destroy', $toda) }}" class="card mt-6 flex flex-wrap items-center gap-4 p-6"
          x-data @submit="if (!confirm('Remove {{ addslashes($toda->name) }}? The record is kept in the audit trail.')) $event.preventDefault()">
        @csrf @method('DELETE')
        <div class="flex-1">
            <p class="title-3 text-brand-navy">Remove this TODA</p>
            <p class="caption-5 text-slate-500">Soft deleted and kept for audit. Remove its terminals first.</p>
        </div>
        <button type="submit" class="btn-danger">Remove TODA</button>
    </form>
@endif
@endsection
