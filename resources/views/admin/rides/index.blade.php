@extends('layouts.portal')

@php
    $statuses = ['PENDING' => 'Finding a driver', 'ACCEPTED' => 'Driver on the way', 'BOARDED' => 'On the ride', 'COMPLETED' => 'Completed', 'CANCELLED' => 'Cancelled', 'NO_SHOW' => 'Missed pickup'];
    $types = ['IRIDE' => 'iRide', 'WERIDE' => 'weRide', 'WERIDE_SHARED' => 'weRide shared', 'PABILI' => 'Pabili', 'PADALA' => 'Padala'];
@endphp
@section('title', 'Rides log')
@section('heading', 'Rides log')
@section('breadcrumb', $isAdmin ? 'People' : 'My TODA')

@section('content')
    <form method="GET" action="{{ route($routes.'.index') }}" class="card mb-6 grid gap-4 p-6 md:grid-cols-3 xl:grid-cols-6" role="search">
        <div><label for="from" class="label">From</label><input id="from" name="from" type="date" value="{{ $filters['from'] }}" class="input"></div>
        <div><label for="to" class="label">To</label><input id="to" name="to" type="date" value="{{ $filters['to'] }}" class="input"></div>
        @if ($isAdmin)
        <div>
            <label for="toda" class="label">TODA</label>
            <select id="toda" name="toda" class="input">
                <option value="">All TODAs</option>
                @foreach ($todas as $t)<option value="{{ $t->id }}" @selected($filters['toda'] === $t->id)>{{ $t->code }} · {{ $t->name }}</option>@endforeach
            </select>
        </div>
        @endif
        <div>
            <label for="status" class="label">Status</label>
            <select id="status" name="status" class="input">
                <option value="">Any status</option>
                @foreach ($statuses as $k => $v)<option value="{{ $k }}" @selected($filters['status'] === $k)>{{ $v }}</option>@endforeach
            </select>
        </div>
        <div>
            <label for="type" class="label">Ride type</label>
            <select id="type" name="type" class="input">
                <option value="">iRide and weRide</option>
                @foreach ($types as $k => $v)<option value="{{ $k }}" @selected($filters['type'] === $k)>{{ $v }}</option>@endforeach
            </select>
        </div>
        <div><label for="q" class="label">Search</label><input id="q" name="q" value="{{ $filters['q'] }}" class="input" placeholder="Passenger, driver, plate, place" autocomplete="off"></div>
        <div class="flex gap-2 md:col-span-3 xl:col-span-6">
            <button class="btn-primary"><i class="ph ph-funnel" aria-hidden="true"></i> Show rides</button>
            <a href="{{ route($routes.'.index') }}" class="btn-ghost">Reset</a>
        </div>
    </form>

    <div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
        @foreach ([
            ['Rides', number_format((int) $summary->total), 'ph-path'],
            ['Completed', number_format((int) $summary->completed), 'ph-check-circle'],
            ['Missed pickups', number_format((int) $summary->no_show), 'ph-user-minus'],
            ['Cancelled', number_format((int) $summary->cancelled), 'ph-x-circle'],
            ['Completed fares', '₱'.number_format((float) $summary->fares, 2), 'ph-coins'],
        ] as [$label, $value, $icon])
            <div class="card p-4">
                <p class="caption-4 flex items-center gap-1.5 text-slate-500"><i class="ph {{ $icon }}" aria-hidden="true"></i> {{ $label }}</p>
                <p class="heading-6 mt-1 text-brand-navy">{{ $value }}</p>
            </div>
        @endforeach
    </div>

    <div class="card overflow-hidden">
        @if ($rides->isEmpty())
            <x-empty-state icon="ph-path" title="No rides match" body="Try a wider date range or clear the filters." />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[960px]">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="table-head">Booked</th><th class="table-head">Type</th><th class="table-head">Passenger</th><th class="table-head">Drop-off</th>
                            <th class="table-head">Driver</th><th class="table-head">TODA</th><th class="table-head">Fare</th><th class="table-head">Status</th><th class="table-head"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($rides as $r)
                            <tr class="hover:bg-slate-50">
                                <td class="table-cell caption-5 text-slate-500">{{ $r->created_at->format('M j, Y') }}<span class="block">{{ $r->created_at->format('g:i A') }}</span></td>
                                <td class="table-cell"><x-status-badge :status="$r->errand?->kind ?? $r->trip_type" /></td>
                                <td class="table-cell"><span class="body-5 text-brand-navy">{{ $r->passenger?->full_name ?? 'Deleted passenger' }}</span>@if ($isAdmin)<span class="caption-5 block text-slate-500">{{ $r->passenger?->phone_number }}</span>@endif</td>
                                <td class="table-cell max-w-[220px] truncate">{{ $r->dropoff_address ?? 'Pinned drop-off' }}</td>
                                <td class="table-cell">{{ $r->trip?->driver?->full_name ?? '—' }}<span class="caption-5 block text-slate-500">{{ $r->trip?->vehicle?->plate_number }}</span></td>
                                <td class="table-cell">{{ $r->trip?->toda?->code ?? '—' }}</td>
                                <td class="table-cell font-mono">₱{{ number_format($r->calculated_fare, 2) }}</td>
                                <td class="table-cell"><x-status-badge :status="$r->status" /></td>
                                <td class="table-cell text-right"><a href="{{ route($routes.'.show', $r) }}" class="btn-ghost">Open</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="p-4">{{ $rides->links() }}</div>
        @endif
    </div>
@endsection
