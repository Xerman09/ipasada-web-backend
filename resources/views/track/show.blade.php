@extends('layouts.guest')

@php
    $labels = ['PENDING' => 'Finding a tricycle', 'ACCEPTED' => 'Tricycle on the way', 'BOARDED' => 'On the road', 'COMPLETED' => 'Arrived', 'CANCELLED' => 'Trip cancelled', 'NO_SHOW' => 'Trip closed'];
@endphp
@section('title', 'Live trip · iTrike')
@section('description', 'Follow a shared iTrike tricycle trip in real time.')
@push('meta')<meta name="robots" content="noindex, nofollow">@endpush
{{-- A full-screen map for the people following the ride; no site navigation. --}}
@section('no_site_nav', true)

@section('content')
<div x-data="trackingMap({ url: @js(route('track.status', $token)), initial: @js($data) })" class="flex min-h-screen flex-col lg:flex-row">
    <div x-ref="map" class="h-[55vh] w-full bg-slate-200 lg:h-screen lg:flex-1" role="img" aria-label="Live trip map"></div>

    <aside class="w-full p-4 sm:p-8 lg:w-[380px]">
        <div class="flex items-center gap-3">
            <span class="flex size-10 items-center justify-center rounded-xl bg-brand-navy text-brand-amber"><i class="ph-bold ph-moped text-2xl" aria-hidden="true"></i></span>
            <div>
                <p class="title-2 text-brand-navy">iTrike live trip</p>
                <p class="caption-5 text-slate-500">Shared with you by the passenger</p>
            </div>
        </div>

        <div class="card mt-6 p-6">
            <div class="flex items-center gap-2">
                <span class="caption-3 rounded-full px-2 py-0.5" :class="data.trip_type === 'WERIDE' ? 'bg-brand-sky text-white' : 'bg-brand-amber text-brand-navy'" x-text="data.trip_type === 'WERIDE' ? 'weRide' : 'iRide'"></span>
                <span class="caption-5 text-slate-500" x-show="data.last_update" x-text="'Updated ' + data.last_update"></span>
            </div>
            <h1 class="heading-5 mt-3 text-brand-navy" x-text="@js($labels)[data.status] ?? data.status"></h1>

            <ol class="mt-6 space-y-4">
                <li class="flex gap-3">
                    <span class="mt-1 size-3 shrink-0 rounded-full bg-brand-amber"></span>
                    <div><p class="caption-4 text-slate-500">Pickup</p><p class="body-5 text-brand-navy" x-text="data.pickup.address ?? 'Pinned location'"></p></div>
                </li>
                <li class="flex gap-3">
                    <span class="mt-1 size-3 shrink-0 rounded-full bg-brand-sky"></span>
                    <div><p class="caption-4 text-slate-500">Drop off</p><p class="body-5 text-brand-navy" x-text="data.dropoff.address ?? 'Pinned location'"></p></div>
                </li>
            </ol>
        </div>

        <div class="card mt-4 p-6" x-show="data.body_number || data.plate_number">
            <p class="caption-4 text-slate-500">Tricycle</p>
            <div class="mt-2 grid grid-cols-2 gap-4">
                <div><p class="caption-5 text-slate-500">Body no.</p><p class="heading-6 font-mono text-brand-navy" x-text="data.body_number ?? '—'"></p></div>
                <div><p class="caption-5 text-slate-500">Plate</p><p class="heading-6 font-mono text-brand-navy" x-text="data.plate_number ?? '—'"></p></div>
            </div>
            <p class="body-6 mt-3 text-slate-600" x-text="[data.driver_first_name, data.toda].filter(Boolean).join(' · ')"></p>
        </div>

        <p class="caption-5 mt-6 text-slate-500">Location updates every 10 seconds while the trip is active. In an emergency call 911.</p>
    </aside>
</div>
@endsection
