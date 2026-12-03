@extends('layouts.portal')

@section('title', 'Franchise registry')
@section('heading', 'Franchise registry')
@section('breadcrumb', $currentTown.' · active TODA members and their tricycles')
@section('actions')
    @include('lgu._town')
    <a href="{{ route('lgu.registry.csv', array_filter($filters)) }}" class="btn-ghost"><i class="ph ph-download-simple" aria-hidden="true"></i> Download CSV</a>
@endsection

@php
    $tone = ['EXPIRED' => 'bg-red-100 text-red-800', 'EXPIRING' => 'bg-amber-100 text-amber-800', 'VALID' => 'bg-emerald-100 text-emerald-800', 'NO_TRICYCLE' => 'bg-slate-100 text-slate-700'];
    $date = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('M j, Y') : '—';
    $past = fn ($d) => $d && \Illuminate\Support\Carbon::parse($d)->lt(today());
@endphp

@section('content')
    <nav class="mb-4 flex flex-wrap gap-2" aria-label="Filter by paper status">
        <a href="{{ route('lgu.registry', array_filter([...$filters, 'status' => null])) }}" @if (! $filters['status']) aria-current="page" @endif
           class="button-sm rounded-lg px-3 py-2 {{ ! $filters['status'] ? 'bg-brand-navy text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-100' }}">All ({{ $counts->sum() }})</a>
        @foreach ($statuses as $key => $label)
            <a href="{{ route('lgu.registry', array_filter([...$filters, 'status' => $key])) }}" @if ($filters['status'] === $key) aria-current="page" @endif
               class="button-sm rounded-lg px-3 py-2 {{ $filters['status'] === $key ? 'bg-brand-navy text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-100' }}">{{ $label }} ({{ $counts[$key] ?? 0 }})</a>
        @endforeach
    </nav>

    <form method="GET" class="mb-4 flex flex-wrap items-end gap-2">
        @if ($filters['status'])<input type="hidden" name="status" value="{{ $filters['status'] }}">@endif
        <div>
            <label for="toda" class="label">TODA</label>
            <select id="toda" name="toda" class="input">
                <option value="">All TODAs</option>
                @foreach ($todas as $t)<option value="{{ $t->id }}" @selected($filters['toda'] === $t->id)>{{ $t->code }} · {{ $t->name }}</option>@endforeach
            </select>
        </div>
        <div class="min-w-[220px] flex-1">
            <label for="q" class="label">Search</label>
            <input id="q" name="q" value="{{ $filters['q'] }}" class="input" placeholder="Name, plate, MTOP or body number">
        </div>
        <button class="btn-primary">Filter</button>
    </form>

    <section class="card overflow-hidden">
        @if ($rows->isEmpty())
            <x-empty-state icon="ph-identification-card" title="No tricycles match" body="Change the filters, or check that drivers have joined a TODA in this town." />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[960px]">
                    <thead class="bg-slate-50"><tr>
                        <th class="table-head">TODA / body no.</th><th class="table-head">Driver</th><th class="table-head">Plate</th><th class="table-head">MTOP no.</th>
                        <th class="table-head">MTOP expires</th><th class="table-head">License expires</th><th class="table-head">NBI expires</th><th class="table-head">Status</th>
                    </tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($rows as $r)
                            <tr>
                                <td class="table-cell"><span class="font-mono">{{ $r['toda_code'] }} · {{ $r['body_number'] }}</span></td>
                                <td class="table-cell"><span class="body-6 text-brand-navy">{{ $r['name'] }}</span>@if ($r['driver_status'] && $r['driver_status'] !== 'APPROVED')<span class="caption-5 block text-slate-500">{{ ucfirst(strtolower(str_replace('_', ' ', $r['driver_status']))) }}</span>@endif</td>
                                <td class="table-cell font-mono">{{ $r['plate'] ?? '—' }}</td>
                                <td class="table-cell font-mono">{{ $r['mtop'] ?? '—' }}<span class="caption-5 block font-sans text-slate-500">{{ $r['make_model'] }}</span></td>
                                @foreach (['mtop_expires', 'license_expires', 'nbi_expires'] as $k)
                                    <td class="table-cell caption-4 {{ $past($r[$k]) ? 'font-semibold text-brand-crimson' : 'text-slate-700' }}">{{ $date($r[$k]) }}</td>
                                @endforeach
                                <td class="table-cell"><span class="caption-3 rounded-full px-2 py-0.5 {{ $tone[$r['status']] }}">{{ $statuses[$r['status']] }}</span>
                                    @if (in_array($r['status'], ['EXPIRED', 'EXPIRING'], true))<span class="caption-5 block text-slate-500">{{ $r['earliest_of'] }}</span>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
    <p class="caption-5 mt-3 text-slate-500">A driver with an expired paper is held off work automatically until a renewal is approved. Phone numbers and IDs are not shown here.</p>
@endsection
