@extends('layouts.portal')

@section('title', 'Terminals')
@section('heading', 'Terminals and geofences')
@section('breadcrumb', 'Network')
@section('actions')
    <form method="GET" class="flex items-center gap-2">
        <label for="toda" class="sr-only">Filter by TODA</label>
        <select id="toda" name="toda" class="input w-56" onchange="this.form.submit()">
            <option value="">All TODAs</option>
            @foreach ($todas as $t)
                <option value="{{ $t->id }}" @selected($selectedToda === $t->id)>{{ $t->name }}</option>
            @endforeach
        </select>
    </form>
    <a href="{{ route('admin.terminals.create', array_filter(['toda' => $selectedToda])) }}" class="btn-primary"><i class="ph ph-plus" aria-hidden="true"></i> Add terminal</a>
@endsection

@section('content')
    <div class="card overflow-hidden">
        @if ($terminals->isEmpty())
            <x-empty-state icon="ph-map-pin-area" title="No terminals here yet" body="Terminals are the geofenced pick-up points where drivers join the FIFO queue.">
                <a href="{{ route('admin.terminals.create', array_filter(['toda' => $selectedToda])) }}" class="btn-primary">Add terminal</a>
            </x-empty-state>
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[720px]">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="table-head">Terminal</th><th class="table-head">TODA</th><th class="table-head">Centre (lat, lng)</th>
                            <th class="table-head text-right">Radius</th><th class="table-head text-right">In queue</th>
                            <th class="table-head">Status</th><th class="table-head text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($terminals as $terminal)
                            <tr class="hover:bg-slate-50">
                                <td class="table-cell"><span class="body-5 text-brand-navy">{{ $terminal->name }}</span></td>
                                <td class="table-cell font-mono">{{ $terminal->toda?->code }}</td>
                                <td class="table-cell font-mono">{{ number_format($terminal->location->latitude, 5) }}, {{ number_format($terminal->location->longitude, 5) }}</td>
                                <td class="table-cell text-right font-mono">{{ $terminal->geofence_radius_meters }} m</td>
                                <td class="table-cell text-right font-mono">{{ $terminal->queues_count }}</td>
                                <td class="table-cell"><x-status-badge :status="$terminal->is_active ? 'ACTIVE' : 'INACTIVE'" /></td>
                                <td class="table-cell text-right">
                                    <a href="{{ route('admin.terminals.edit', $terminal) }}" class="btn-ghost px-2" title="Edit {{ $terminal->name }}"><i class="ph ph-pencil-simple" aria-hidden="true"></i><span class="sr-only">Edit</span></a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endsection
