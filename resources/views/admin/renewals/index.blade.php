@extends('layouts.portal')

@php
    $tabs = ['PENDING' => 'To check', 'APPROVED' => 'Approved', 'REJECTED' => 'Rejected'];
@endphp
@section('title', 'Renewals to check')
@section('heading', 'Renewals to check')
@section('breadcrumb', 'Compliance')

@section('content')
    <nav class="mb-6 flex gap-2 overflow-x-auto pb-1" aria-label="Filter by status">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('admin.renewals.index', ['status' => $key]) }}" @if ($status === $key) aria-current="page" @endif
               class="button-sm inline-flex shrink-0 items-center gap-2 rounded-lg px-3 py-2 transition duration-300 ease-brand {{ $status === $key ? 'bg-brand-navy text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-100' }}">
                {{ $label }}<span class="caption-3 font-mono {{ $status === $key ? 'text-brand-amber' : 'text-slate-500' }}">{{ $counts[$key] ?? 0 }}</span>
            </a>
        @endforeach
    </nav>

    <div class="card overflow-hidden">
        <div class="p-6">
            <h2 class="heading-6 text-brand-navy">Renewed papers from drivers</h2>
            <p class="caption-5 text-slate-500">Drivers send a renewed license, MTOP or NBI clearance from the rider app. Approving sets the new expiry date and lifts an automatic hold once nothing else has expired.</p>
        </div>
        @if ($renewals->isEmpty())
            <x-empty-state icon="ph-file-arrow-up" title="Nothing here" body="New renewals from drivers show up under “To check”." />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[720px]">
                    <thead class="bg-slate-50"><tr><th class="table-head">Driver</th><th class="table-head">Paper</th><th class="table-head">New expiry</th><th class="table-head">Driver status</th><th class="table-head">{{ $status === 'PENDING' ? 'Sent' : 'Reviewed' }}</th><th class="table-head"></th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($renewals as $r)
                            <tr class="hover:bg-slate-50">
                                <td class="table-cell"><span class="body-5 text-brand-navy">{{ $r->driver?->full_name ?? 'Driver' }}</span><span class="caption-5 block text-slate-500">{{ $r->driver?->driverProfile?->driver_code ?? $r->driver?->phone_number }}</span></td>
                                <td class="table-cell">{{ ucfirst($labels[$r->document_type] ?? $r->document_type) }}</td>
                                <td class="table-cell">{{ $r->expiration_date?->format('M j, Y') ?? '—' }}</td>
                                <td class="table-cell">@if ($r->driver?->driverProfile)<x-status-badge :status="$r->driver->driverProfile->verification_status" />@endif</td>
                                <td class="table-cell caption-5 text-slate-500">{{ ($status === 'PENDING' ? $r->created_at : $r->reviewed_at)?->diffForHumans() }}</td>
                                <td class="table-cell text-right"><a href="{{ route('admin.renewals.show', $r) }}" class="btn-ghost">{{ $status === 'PENDING' ? 'Check' : 'Open' }}</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="p-4">{{ $renewals->links() }}</div>
        @endif
    </div>
@endsection
