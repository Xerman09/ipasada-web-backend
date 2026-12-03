@extends('layouts.portal')

@php $editing = $restriction->exists; @endphp
@section('title', $editing ? 'Edit '.$restriction->name : 'Draw a road restriction')
@section('heading', $editing ? 'Edit '.$restriction->name : 'Draw a road restriction')
@section('breadcrumb')<a href="{{ route('admin.restrictions.index') }}" class="hover:underline">Road restrictions</a>@endsection

@section('content')
<form method="POST" action="{{ $editing ? route('admin.restrictions.update', $restriction) : route('admin.restrictions.store') }}"
      x-data="polygonPicker({ points: @js(old('area') ? json_decode(old('area'), true) : $points), others: @js($others) })" class="grid gap-6 2xl:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)]">
    @csrf
    @if ($editing) @method('PUT') @endif

    <div class="card space-y-4 p-6">
        <h2 class="heading-6 text-brand-navy">Details</h2>
        <x-field name="name" label="Road or area" :value="$restriction->name" required maxlength="150" placeholder="National highway, Poblacion stretch" />
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label for="lgu_municipality" class="label">Town</label>
                <select id="lgu_municipality" name="lgu_municipality" class="input" required>
                    @foreach ($towns as $t)<option value="{{ $t }}" @selected(old('lgu_municipality', $restriction->lgu_municipality) === $t)>{{ $t }}</option>@endforeach
                </select>
            </div>
            <x-field name="ordinance_number" label="Ordinance or notice no." :value="$restriction->ordinance_number" maxlength="60" />
        </div>
        <x-field name="reason" label="Reason passengers see" :value="$restriction->reason" maxlength="500" placeholder="tricycles are not allowed on the national highway" />
        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="starts_at" label="Starts (optional)" type="datetime-local" :value="$restriction->starts_at?->format('Y-m-d\TH:i')" help="Empty means now." />
            <x-field name="ends_at" label="Ends (optional)" type="datetime-local" :value="$restriction->ends_at?->format('Y-m-d\TH:i')" help="Empty means until removed. Use it for a fiesta or road works." />
        </div>
        <label class="body-6 flex items-center gap-2 text-slate-700">
            <input type="checkbox" name="is_active" value="1" class="size-4 accent-brand-amber" @checked(old('is_active', $restriction->is_active ?? true))> In use
        </label>
        <div class="flex flex-wrap gap-2 pt-2">
            <button type="submit" class="btn-primary">{{ $editing ? 'Save changes' : 'Save restriction' }}</button>
            <a href="{{ route('admin.restrictions.index') }}" class="btn-ghost">Cancel</a>
        </div>
    </div>

    <div class="card overflow-hidden">
        <div class="flex flex-wrap items-center gap-3 p-6">
            <div class="flex-1">
                <h2 class="heading-6 text-brand-navy">Area on the map</h2>
                <p class="caption-5 text-slate-500">Click around the road to draw a thin shape along it. Grey shapes are the other restrictions.</p>
            </div>
            <span class="caption-4 rounded-full bg-slate-100 px-3 py-1 text-slate-600" x-text="points.length + ' points'"></span>
            <button type="button" class="btn-ghost" @click="undo()" :disabled="!points.length"><i class="ph ph-arrow-counter-clockwise" aria-hidden="true"></i> Undo</button>
            <button type="button" class="btn-ghost" @click="clear()" :disabled="!points.length">Clear</button>
        </div>
        <input type="hidden" name="area" :value="json">
        @error('area')<p class="field-error mx-6 mb-4">{{ $message }}</p>@enderror
        <div x-ref="map" class="h-[480px] w-full bg-slate-100" role="application" aria-label="Restriction editor map"></div>
    </div>
</form>

@if ($editing)
    <form method="POST" action="{{ route('admin.restrictions.destroy', $restriction) }}" class="card mt-6 flex flex-wrap items-center gap-4 p-6"
          x-data @submit="if (!confirm('Remove {{ addslashes($restriction->name) }}?')) $event.preventDefault()">
        @csrf @method('DELETE')
        <div class="flex-1">
            <p class="title-3 text-brand-navy">Remove this restriction</p>
            <p class="caption-5 text-slate-500">Pickups and drop-offs there are allowed again. Kept in the audit trail.</p>
        </div>
        <button type="submit" class="btn-danger">Remove</button>
    </form>
@endif
@endsection
