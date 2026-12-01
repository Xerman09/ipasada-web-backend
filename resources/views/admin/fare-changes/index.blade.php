@extends('layouts.portal')

@php
    $types = ['IRIDE' => 'Solo express', 'WERIDE' => 'Shared ride'];
    $fields = ['base_fare' => ['Base fare', '₱'], 'base_distance_meters' => ['Base distance', 'm'], 'per_km_rate' => ['Per km', '₱'], 'night_differential_fee' => ['Night fee', '₱'], 'is_active' => ['Active', '']];
    $fmt = function ($field, $v) use ($fields) {
        if ($v === null) return '—';
        if ($field === 'is_active') return $v ? 'Yes' : 'No';
        return $fields[$field][1] === '₱' ? '₱'.number_format((float) $v, 2) : number_format((int) $v).' m';
    };
    $statusLabel = ['APPROVED' => 'Approved', 'REJECTED' => 'Rejected', 'WITHDRAWN' => 'Withdrawn'];
@endphp
@section('title', 'Fare changes')
@section('heading', 'Fare changes')
@section('breadcrumb', 'Money')

@section('content')
    <section class="card mb-6 overflow-hidden">
        <div class="p-6">
            <h2 class="heading-6 text-brand-navy">Waiting for you</h2>
            <p class="caption-5 text-slate-500">TODA presidents send fare changes and new peak-hour windows here. Nothing changes for passengers until you approve.</p>
        </div>
        @forelse ($pending as $r)
            <div class="border-t border-slate-100 p-6">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <p class="body-4 text-brand-navy">{{ $r->toda?->code }} · {{ $r->toda?->name }}</p>
                        <p class="caption-5 text-slate-500">{{ $r->kind === 'FARE_RULES' ? 'New fare rules' : 'New peak-hour window' }} from {{ $r->requester?->full_name ?? 'the president' }} · {{ $r->created_at->diffForHumans() }}</p>
                        @if ($r->note)<p class="body-6 mt-2 text-brand-navy">“{{ $r->note }}”</p>@endif
                    </div>
                </div>

                @if ($r->kind === 'FARE_RULES')
                    <div class="mt-4 grid gap-4 lg:grid-cols-2">
                        @foreach ($r->proposed as $type => $new)
                            <div class="rounded-xl bg-slate-50 p-4">
                                <p class="caption-3 text-slate-600">{{ $types[$type] ?? $type }}</p>
                                <dl class="mt-2 space-y-1">
                                    @foreach ($fields as $field => [$label])
                                        @php $old = $r->previous[$type][$field] ?? null; $changed = $old === null || $old != $new[$field]; @endphp
                                        <div class="flex items-center gap-2">
                                            <dt class="caption-4 w-28 text-slate-500">{{ $label }}</dt>
                                            <dd class="body-6 font-mono {{ $changed ? 'text-brand-navy' : 'text-slate-400' }}">
                                                @if ($changed && $old !== null)<span class="text-slate-400 line-through">{{ $fmt($field, $old) }}</span> → @endif{{ $fmt($field, $new[$field]) }}
                                            </dd>
                                        </div>
                                    @endforeach
                                </dl>
                            </div>
                        @endforeach
                    </div>
                @else
                    <p class="body-5 mt-4 rounded-xl bg-slate-50 p-4 font-mono text-brand-navy">
                        {{ $days[$r->proposed['day_of_week']] ?? '?' }} · {{ \Carbon\Carbon::parse($r->proposed['start_time'])->format('g:i A') }} to {{ \Carbon\Carbon::parse($r->proposed['end_time'])->format('g:i A') }} · fares × {{ number_format((float) $r->proposed['multiplier'], 2) }}
                    </p>
                @endif

                <div class="mt-4 grid gap-3 md:grid-cols-2">
                    <form method="POST" action="{{ route('admin.fare-changes.approve', $r) }}" class="flex gap-2">
                        @csrf
                        <input name="note" maxlength="500" class="input flex-1" placeholder="Note (optional)" aria-label="Approval note">
                        <button class="btn-success"><i class="ph ph-check" aria-hidden="true"></i> Approve</button>
                    </form>
                    <form method="POST" action="{{ route('admin.fare-changes.reject', $r) }}" class="flex gap-2">
                        @csrf
                        <input name="note" required minlength="5" maxlength="500" class="input flex-1" placeholder="Why it is rejected" aria-label="Rejection reason">
                        <button class="btn-danger"><i class="ph ph-x" aria-hidden="true"></i> Reject</button>
                    </form>
                </div>
            </div>
        @empty
            <x-empty-state icon="ph-currency-circle-dollar" title="No fare changes waiting" />
        @endforelse
    </section>

    <section class="card overflow-hidden">
        <div class="flex flex-wrap items-end justify-between gap-3 p-6">
            <div>
                <h2 class="heading-6 text-brand-navy">Fare history</h2>
                <p class="caption-5 text-slate-500">Every decided request, newest first.</p>
            </div>
            <form method="GET" class="flex gap-2">
                <select name="toda" class="input" aria-label="TODA" onchange="this.form.submit()">
                    <option value="">All TODAs</option>
                    @foreach ($todas as $t)<option value="{{ $t->id }}" @selected($toda === $t->id)>{{ $t->code }} · {{ $t->name }}</option>@endforeach
                </select>
            </form>
        </div>
        @if ($history->isEmpty())
            <x-empty-state icon="ph-clock-counter-clockwise" title="No history yet" />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[760px]">
                    <thead class="bg-slate-50"><tr><th class="table-head">Decided</th><th class="table-head">TODA</th><th class="table-head">Change</th><th class="table-head">Outcome</th><th class="table-head">By</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($history as $r)
                            <tr>
                                <td class="table-cell caption-5 text-slate-500">{{ $r->reviewed_at?->format('M j, Y g:i A') }}</td>
                                <td class="table-cell">{{ $r->toda?->code }}</td>
                                <td class="table-cell body-6">
                                    @if ($r->kind === 'FARE_RULES')
                                        @foreach ($r->proposed as $type => $new)
                                            <span class="block">{{ $types[$type] ?? $type }}: ₱{{ number_format((float) $new['base_fare'], 2) }} first {{ number_format($new['base_distance_meters']) }} m, then ₱{{ number_format((float) $new['per_km_rate'], 2) }}/km</span>
                                        @endforeach
                                    @else
                                        Peak window {{ $days[$r->proposed['day_of_week']] ?? '' }} × {{ number_format((float) $r->proposed['multiplier'], 2) }}
                                    @endif
                                </td>
                                <td class="table-cell"><span class="caption-3 rounded-full px-2 py-0.5 {{ $r->status === 'APPROVED' ? 'bg-emerald-50 text-emerald-800' : ($r->status === 'REJECTED' ? 'bg-red-50 text-red-800' : 'bg-slate-100 text-slate-700') }}">{{ $statusLabel[$r->status] ?? $r->status }}</span>
                                    @if ($r->review_note)<span class="caption-5 block text-slate-500">{{ $r->review_note }}</span>@endif</td>
                                <td class="table-cell caption-5 text-slate-500">{{ $r->reviewer?->full_name ?? $r->requester?->full_name }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="p-4">{{ $history->links() }}</div>
        @endif
    </section>
@endsection
