@extends('layouts.portal')

@section('title', 'Road restrictions')
@section('heading', 'Road restrictions')
@section('breadcrumb', $currentTown.' · where tricycles may not pick up or drop off')
@section('actions')
    @include('lgu._town')
@endsection

@section('content')
    <section class="card overflow-hidden" x-data="areasMap({ restrictions: @js($restrictions->map->toMap()->values()), boundaries: @js($boundaries) })">
        <div class="flex flex-wrap items-center gap-3 p-6">
            <p class="caption-5 flex-1 text-slate-500">The app refuses a pickup or drop-off pin inside a red area while it is in force. Blue lines are the TODA service areas.</p>
            <div class="caption-4 flex flex-wrap gap-4 text-slate-600">
                <span class="inline-flex items-center gap-2"><span class="size-3 rounded-sm bg-brand-crimson"></span>In force</span>
                <span class="inline-flex items-center gap-2"><span class="size-3 rounded-sm bg-slate-400"></span>Not in force</span>
                <span class="inline-flex items-center gap-2"><span class="size-3 rounded-sm border-2 border-brand-sky"></span>TODA area</span>
            </div>
        </div>
        <div x-ref="map" class="h-[480px] w-full bg-slate-100" role="img" aria-label="Map of road restrictions and TODA areas"></div>
    </section>

    <section class="card mt-6 overflow-hidden">
        @if ($restrictions->isEmpty())
            <x-empty-state icon="ph-traffic-cone" title="No road restrictions yet" body="Send iPasada the ordinance or closure notice and an admin will draw it on the map." />
        @else
            <table class="w-full">
                <thead class="bg-slate-50"><tr><th class="table-head">Road or area</th><th class="table-head">Why</th><th class="table-head">When</th><th class="table-head">Status</th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($restrictions as $r)
                        <tr>
                            <td class="table-cell body-5 text-brand-navy">{{ $r->name }}@if ($r->ordinance_number)<span class="caption-5 block text-slate-500">Ord. {{ $r->ordinance_number }}</span>@endif</td>
                            <td class="table-cell caption-4">{{ $r->reason ?? '—' }}</td>
                            <td class="table-cell caption-4">{{ $r->starts_at ? $r->starts_at->format('M j, Y g:i A') : 'Now' }} to {{ $r->ends_at ? $r->ends_at->format('M j, Y g:i A') : 'until removed' }}</td>
                            <td class="table-cell caption-4">{!! $r->inForce() ? '<span class="font-semibold text-brand-crimson">In force</span>' : '<span class="text-slate-500">Not in force</span>' !!}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </section>
@endsection
