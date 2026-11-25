@extends('layouts.portal')

@php
    $tabs = ['ENDORSED_BY_TODA' => 'Ready for approval', 'SUBMITTED' => 'Awaiting TODA', 'APPROVED' => 'Approved', 'REJECTED' => 'Rejected', 'SUSPENDED' => 'Suspended', 'EXPIRED' => 'Expired', 'ALL' => 'All'];
@endphp
@section('title', 'Driver approvals')
@section('heading', 'Driver approvals')
@section('breadcrumb', 'Compliance')

@section('content')
    <nav class="mb-6 flex gap-2 overflow-x-auto pb-1" aria-label="Filter by status">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('admin.drivers.index', ['status' => $key]) }}" @if ($status === $key) aria-current="page" @endif
               class="button-sm inline-flex shrink-0 items-center gap-2 rounded-lg px-3 py-2 transition duration-300 ease-brand {{ $status === $key ? 'bg-brand-navy text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-100' }}">
                {{ $label }}
                @if ($key !== 'ALL')<span class="caption-3 font-mono {{ $status === $key ? 'text-brand-amber' : 'text-slate-500' }}">{{ $counts[$key] ?? 0 }}</span>@endif
            </a>
        @endforeach
    </nav>

    <div class="card overflow-hidden">
        @if ($drivers->isEmpty())
            <x-empty-state icon="ph-identification-card" title="Nothing in this list" body="Drivers move here as they progress through the six onboarding gates." />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[720px]">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="table-head">Driver</th><th class="table-head">Driver code</th><th class="table-head">TODA</th>
                            <th class="table-head">License expiry</th><th class="table-head">Status</th><th class="table-head">Updated</th><th class="table-head"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($drivers as $driver)
                            @php $m = $driver->user?->todaMemberships->first(); @endphp
                            <tr class="hover:bg-slate-50">
                                <td class="table-cell"><span class="body-5 text-brand-navy">{{ $driver->user?->full_name ?? 'Unnamed' }}</span><span class="caption-5 block text-slate-500">{{ $driver->user?->phone_number }}</span></td>
                                <td class="table-cell font-mono">{{ $driver->driver_code ?? '—' }}</td>
                                <td class="table-cell">{{ $m?->toda?->code ?? '—' }}{{ $m?->body_number ? ' · '.$m->body_number : '' }}</td>
                                <td class="table-cell {{ $driver->license_expiration_date?->isPast() ? 'text-brand-crimson' : '' }}">{{ $driver->license_expiration_date?->format('M j, Y') ?? '—' }}</td>
                                <td class="table-cell"><x-status-badge :status="$driver->verification_status" /></td>
                                <td class="table-cell caption-5 text-slate-500">{{ $driver->updated_at->diffForHumans() }}</td>
                                <td class="table-cell text-right"><a href="{{ route('admin.drivers.show', $driver) }}" class="btn-ghost">Review</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="p-4">{{ $drivers->links() }}</div>
        @endif
    </div>
@endsection
