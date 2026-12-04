@extends('layouts.portal')

@section('title', 'Towns')
@section('heading', 'Towns')
@section('breadcrumb', 'Each town has its own TODAs, fares, ads and reports')
@section('actions')
    <a href="{{ route('admin.towns.compare') }}" class="btn-ghost"><i class="ph ph-columns" aria-hidden="true"></i> Compare towns</a>
    @if ($canAdd)<a href="{{ route('admin.towns.create') }}" class="btn-primary"><i class="ph ph-plus" aria-hidden="true"></i> Add town</a>@endif
@endsection

@php
    $tone = ['ACTIVE' => 'bg-emerald-100 text-emerald-800', 'SETUP' => 'bg-sky-100 text-sky-800', 'PAUSED' => 'bg-amber-100 text-amber-800'];
@endphp

@section('content')
    <div class="card overflow-hidden">
        @if ($towns->isEmpty())
            <x-empty-state icon="ph-city" title="No towns yet" body="Add the first town, then its TODAs, fare ordinance and LGU account.">
                @if ($canAdd)<a href="{{ route('admin.towns.create') }}" class="btn-primary">Add town</a>@endif
            </x-empty-state>
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[820px]">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="table-head">Town</th><th class="table-head">Status</th><th class="table-head text-right">TODAs</th>
                            <th class="table-head">Own settings</th><th class="table-head">Contact</th><th class="table-head text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($towns as $town)
                            <tr class="hover:bg-slate-50">
                                <td class="table-cell">
                                    <span class="body-5 text-brand-navy">{{ $town->name }}</span>
                                    <span class="caption-5 block text-slate-500">
                                        {{ $town->province ?? 'Province not set' }}@if ($town->copiedFrom) · started from {{ $town->copiedFrom->name }}@endif
                                    </span>
                                </td>
                                <td class="table-cell">
                                    <span class="caption-3 rounded-full px-2 py-0.5 {{ $tone[$town->status] }}">{{ \App\Models\Town::STATUSES[$town->status] }}</span>
                                    @if ($town->launched_on)<span class="caption-5 block text-slate-500">since {{ $town->launched_on->format('M j, Y') }}</span>@endif
                                </td>
                                <td class="table-cell text-right font-mono">{{ $town->todas_count }}</td>
                                <td class="table-cell caption-4">
                                    @php $own = collect($town->settings ?? [])->filter(fn ($v) => $v !== null && $v !== ''); @endphp
                                    @if ($own->isEmpty())
                                        <span class="text-slate-500">Uses the system settings</span>
                                    @else
                                        {{ $own->map(fn ($v, $k) => (\App\Models\Town::SETTINGS[$k][0] ?? $k).': '.$v)->implode(' · ') }}
                                    @endif
                                </td>
                                <td class="table-cell caption-4">{{ collect([$town->hotline_phone, $town->support_email])->filter()->implode(' · ') ?: '—' }}</td>
                                <td class="table-cell text-right whitespace-nowrap">
                                    <a href="{{ route('admin.towns.edit', $town) }}" class="btn-ghost">Edit</a>
                                    @if ($canAdd)<a href="{{ route('admin.towns.create', ['from' => $town->id]) }}" class="btn-ghost">Copy setup</a>@endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
    <p class="caption-5 mt-3 text-slate-500">Passengers can book only in open towns. A town being set up can already have TODAs, drivers, fares and an LGU account.</p>
@endsection
