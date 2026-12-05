@extends('layouts.portal')

@section('title', 'Fare ordinances')
@section('heading', 'Fare ordinances')
@section('breadcrumb', 'The town\'s tricycle fare is the ceiling for every TODA in it')

@php
    $peso = fn ($v) => '₱'.number_format((float) $v, 2);
    $types = ['IRIDE' => 'iRide (solo)', 'WERIDE' => 'weRide (shared)'];
@endphp

@section('actions')
    @if ($towns->count() > 1)
        <form method="GET" class="flex items-center gap-2">
            <label for="town-pick" class="caption-4 text-muted">Town</label>
            <select id="town-pick" name="town" class="input py-2" onchange="this.form.submit()">
                @foreach ($towns as $t)<option value="{{ $t }}" @selected($t === $town)>{{ $t }}</option>@endforeach
            </select>
        </form>
    @endif
@endsection

@section('content')
<div class="grid gap-6 2xl:grid-cols-[minmax(0,1fr)_420px]">
    <div class="space-y-6">
        <section class="card overflow-hidden">
            <div class="p-6">
                <h2 class="heading-6 text-ink">{{ $town ?? 'No town yet' }}: ordinances</h2>
                <p class="caption-5 text-muted">The newest one already in effect counts. Older ones stay as history.</p>
            </div>
            @if ($list->isEmpty())
                <x-empty-state icon="ph-scales" title="No ordinance recorded" body="Until one is recorded, TODA fares are only checked by the admin who approves them." />
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[720px]">
                        <thead class="bg-surface-2"><tr><th class="table-head">Ordinance</th><th class="table-head">Ride</th><th class="table-head">Fare</th><th class="table-head">Night / peak</th><th class="table-head">Effective</th><th class="table-head"></th></tr></thead>
                        <tbody class="divide-y divide-line-soft">
                            @foreach ($list as $o)
                                @php $inEffect = ($current[$o->trip_type] ?? null)?->id === $o->id; @endphp
                                <tr>
                                    <td class="table-cell"><span class="body-5 text-ink">{{ $o->ordinance_number }}</span>@if ($o->notes)<span class="caption-5 block text-muted">{{ $o->notes }}</span>@endif</td>
                                    <td class="table-cell caption-4">{{ $types[$o->trip_type] }}</td>
                                    <td class="table-cell font-mono">{{ $peso($o->base_fare) }} / {{ number_format($o->base_distance_meters) }} m + {{ $peso($o->per_km_rate) }}/km</td>
                                    <td class="table-cell caption-4">{{ $peso($o->night_differential_fee) }} · {{ (float) $o->max_peak_multiplier > 1 ? number_format((float) $o->max_peak_multiplier, 2).'×' : 'no peak' }}</td>
                                    <td class="table-cell caption-4">{{ $o->effective_from->format('M j, Y') }}@if ($inEffect)<span class="caption-3 ml-1 rounded-full bg-emerald-100 dark:bg-emerald-400/15 px-2 text-emerald-800 dark:text-emerald-300">In effect</span>@elseif ($o->effective_from->isFuture())<span class="caption-3 ml-1 rounded-full bg-sky-100 dark:bg-sky-400/15 px-2 text-sky-800 dark:text-sky-300">Upcoming</span>@endif
                                        <span class="caption-5 block text-muted">by {{ $o->creator?->full_name ?? '—' }}</span></td>
                                    <td class="table-cell text-right">
                                        <form method="POST" action="{{ route('admin.ordinances.destroy', $o) }}" x-data @submit="if (!confirm('Remove ordinance {{ addslashes($o->ordinance_number) }}?')) $event.preventDefault()">
                                            @csrf @method('DELETE')
                                            <button class="btn-ghost text-brand-crimson">Remove</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        @if ($matrix->isNotEmpty())
            <section class="card p-6">
                <h2 class="heading-6 text-ink">TODAs against it</h2>
                <ul class="body-6 mt-3 space-y-2">
                    @foreach ($matrix as $m)
                        <li>
                            <span class="font-semibold text-ink">{{ $m['toda']->code }}</span>:
                            @if ($m['compliant'])
                                <span class="text-emerald-700 dark:text-emerald-300">within the ordinance</span>
                            @else
                                <span class="text-brand-crimson">{{ collect($m['problems'])->map(fn ($p, $type) => $p ? $types[$type].': '.implode('; ', $p) : null)->filter()->push($m['peak_above']->isNotEmpty() ? 'peak pricing above the limit' : null)->filter()->implode(' · ') }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
                <p class="caption-5 mt-3 text-muted">Fares set before the ordinance are not changed automatically. Ask the TODA to send new fares; requests above the ordinance are refused.</p>
            </section>
        @endif
    </div>

    <form method="POST" action="{{ route('admin.ordinances.store') }}" class="card h-fit space-y-4 p-6">
        @csrf
        <h2 class="heading-6 text-ink">Record an ordinance</h2>
        <div>
            <label for="lgu_municipality" class="label">Town</label>
            <select id="lgu_municipality" name="lgu_municipality" class="input" required>
                @foreach ($towns as $t)<option value="{{ $t }}" @selected(old('lgu_municipality', $town) === $t)>{{ $t }}</option>@endforeach
            </select>
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
            <x-field name="ordinance_number" label="Ordinance no." required maxlength="60" placeholder="2026-014" />
            <div>
                <label for="trip_type" class="label">Ride</label>
                <select id="trip_type" name="trip_type" class="input" required>
                    @foreach ($types as $k => $label)<option value="{{ $k }}" @selected(old('trip_type') === $k)>{{ $label }}</option>@endforeach
                </select>
            </div>
            <x-field name="base_fare" label="Flag-down (₱)" type="number" step="0.25" min="0" required />
            <x-field name="base_distance_meters" label="Covers first (m)" type="number" step="50" min="0" value="1000" required />
            <x-field name="per_km_rate" label="Per km after (₱)" type="number" step="0.25" min="0" required />
            <x-field name="night_differential_fee" label="Night fee up to (₱)" type="number" step="0.25" min="0" value="0" required />
            <x-field name="max_peak_multiplier" label="Peak up to (×)" type="number" step="0.05" min="1" max="3" value="1" required help="1 means no peak pricing." />
            <x-field name="effective_from" label="Effective from" type="date" :value="today()->toDateString()" required />
        </div>
        <x-field name="notes" label="Notes (optional)" maxlength="500" placeholder="Approved by the SB on ..." />
        <button type="submit" class="btn-primary w-full">Record ordinance</button>
    </form>
</div>
@endsection
