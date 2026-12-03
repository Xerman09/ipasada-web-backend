@extends('layouts.portal')

@section('title', 'SOS and complaints')
@section('heading', 'SOS and complaints')
@section('breadcrumb', $currentTown.' · last '.$days.' days')
@section('actions')
    @include('lgu._town')
@endsection

@php
    $categories = ['RIDE_ISSUE' => 'About a ride', 'SAFETY' => 'Safety', 'PAYMENT' => 'Payment'];
    $when = fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('M j, Y g:i A');
@endphp

@section('content')
    <p class="body-6 mb-6 text-slate-600">Passengers are not named and messages are not shown, to protect their privacy. iPasada and the TODA handle each case; this page shows how many there are and whether they are closed.</p>
    <div class="grid gap-6 xl:grid-cols-2">
        <section class="card overflow-hidden">
            <div class="p-6"><h2 class="heading-6 text-brand-navy">SOS alerts ({{ $sos->count() }})</h2></div>
            @if ($sos->isEmpty())
                <x-empty-state icon="ph-siren" title="No SOS alerts" />
            @else
                <table class="w-full">
                    <thead class="bg-slate-50"><tr><th class="table-head">When</th><th class="table-head">Tricycle</th><th class="table-head">Status</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($sos as $s)
                            <tr>
                                <td class="table-cell caption-4">{{ $when($s->created_at) }}</td>
                                <td class="table-cell font-mono">{{ $s->toda_code }}{{ $s->body_number ? ' · '.$s->body_number : '' }}</td>
                                <td class="table-cell"><x-status-badge :status="$s->status" />@if ($s->resolved_at)<span class="caption-5 block text-slate-500">Closed {{ $when($s->resolved_at) }}</span>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>
        <section class="card overflow-hidden">
            <div class="p-6"><h2 class="heading-6 text-brand-navy">Complaints ({{ $complaints->count() }})</h2></div>
            @if ($complaints->isEmpty())
                <x-empty-state icon="ph-chats-circle" title="No complaints" />
            @else
                <table class="w-full">
                    <thead class="bg-slate-50"><tr><th class="table-head">When</th><th class="table-head">Tricycle</th><th class="table-head">About</th><th class="table-head">Status</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($complaints as $c)
                            <tr>
                                <td class="table-cell caption-4">{{ $when($c->created_at) }}</td>
                                <td class="table-cell font-mono">{{ $c->toda_code }}{{ $c->body_number ? ' · '.$c->body_number : '' }}</td>
                                <td class="table-cell caption-4">{{ $categories[$c->category] ?? $c->category }}</td>
                                <td class="table-cell"><x-status-badge :status="$c->status" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>
    </div>
@endsection
