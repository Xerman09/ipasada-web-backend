@extends('layouts.portal')

@section('title', 'Fare setup')
@section('heading', 'Fare setup')
@section('breadcrumb', $currentToda->name)

@section('content')
<form method="POST" action="{{ route('toda.fares.update') }}">
    @csrf @method('PUT')
    <div class="grid gap-6 xl:grid-cols-2">
        @foreach ($rules as $type => $rule)
            <section class="card p-6" x-data="{ base: {{ (float) old("fares.$type.base_fare", $rule->base_fare) }}, dist: {{ (int) old("fares.$type.base_distance_meters", $rule->base_distance_meters) }}, rate: {{ (float) old("fares.$type.per_km_rate", $rule->per_km_rate) }}, km: 3,
                       get sample() { const excess = Math.max(0, this.km * 1000 - this.dist) / 1000; return (Number(this.base) + excess * Number(this.rate)).toFixed(2) } }">
                <div class="flex items-center gap-3">
                    <x-status-badge :status="$type" class="px-3 py-1" />
                    <h2 class="heading-6 flex-1 text-brand-navy">{{ $type === 'IRIDE' ? 'Solo express' : 'Shared ride' }}</h2>
                    <label class="body-6 flex items-center gap-2 text-slate-600">
                        <input type="hidden" name="fares[{{ $type }}][is_active]" value="0">
                        <input type="checkbox" name="fares[{{ $type }}][is_active]" value="1" class="size-4 accent-brand-amber" @checked($rule->is_active ?? true)> Active
                    </label>
                </div>
                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    <x-field :name="'fares['.$type.'][base_fare]'" label="Base fare (₱)" type="number" step="0.25" min="0" :value="$rule->base_fare" x-model="base" required />
                    <x-field :name="'fares['.$type.'][base_distance_meters]'" label="Base distance (m)" type="number" step="50" min="0" :value="$rule->base_distance_meters" x-model="dist" required />
                    <x-field :name="'fares['.$type.'][per_km_rate]'" label="Per km after base (₱)" type="number" step="0.25" min="0" :value="$rule->per_km_rate" x-model="rate" required />
                    <x-field :name="'fares['.$type.'][night_differential_fee]'" label="Night fee 10 PM to 5 AM (₱)" type="number" step="0.25" min="0" :value="$rule->night_differential_fee" required />
                </div>
                <div class="mt-4 flex flex-wrap items-center gap-3 rounded-xl bg-slate-50 p-4">
                    <label for="km_{{ $type }}" class="body-6 text-slate-600">Sample trip</label>
                    <input id="km_{{ $type }}" type="range" min="0.5" max="10" step="0.5" x-model.number="km" class="flex-1 accent-brand-amber">
                    <span class="body-4 font-mono text-brand-navy" x-text="km + ' km → ₱' + sample"></span>
                </div>
                @if ($type === 'WERIDE')
                    <p class="caption-5 mt-3 text-slate-500">Each weRide passenger pays only for their own pickup to drop off distance. Detours for co-passengers are never added.</p>
                @endif
            </section>
        @endforeach
    </div>
    <div class="mt-6 flex flex-wrap items-center gap-3">
        <button class="btn-primary">Save fare rules</button>
        <p class="caption-5 text-slate-500">Verified seniors, PWDs and students automatically get the 20% statutory discount.</p>
    </div>
</form>

<section class="card mt-6 overflow-hidden">
    <div class="p-6">
        <h2 class="heading-6 text-brand-navy">Peak hour windows</h2>
        <p class="caption-5 text-slate-500">Fares inside a window are multiplied by its rate.</p>
    </div>
    @if ($peaks->isEmpty())
        <x-empty-state icon="ph-clock" title="No peak hours set" body="Add morning and evening rush windows below." class="py-8" />
    @else
        <div class="overflow-x-auto">
            <table class="w-full min-w-[480px]">
                <thead class="bg-slate-50"><tr><th class="table-head">Day</th><th class="table-head">Window</th><th class="table-head">Multiplier</th><th class="table-head"></th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($peaks as $p)
                        <tr>
                            <td class="table-cell">{{ $days[$p->day_of_week] }}</td>
                            <td class="table-cell font-mono">{{ \Carbon\Carbon::parse($p->start_time)->format('g:i A') }} to {{ \Carbon\Carbon::parse($p->end_time)->format('g:i A') }}</td>
                            <td class="table-cell font-mono">× {{ number_format($p->multiplier, 2) }}</td>
                            <td class="table-cell text-right">
                                <form method="POST" action="{{ route('toda.fares.peak.destroy', $p) }}">@csrf @method('DELETE')
                                    <button class="btn-ghost px-2 text-brand-crimson" title="Remove window"><i class="ph ph-trash" aria-hidden="true"></i><span class="sr-only">Remove</span></button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <form method="POST" action="{{ route('toda.fares.peak.store') }}" class="grid gap-4 bg-slate-50 p-6 sm:grid-cols-5 sm:items-end">
        @csrf
        <div>
            <label for="day_of_week" class="label">Day</label>
            <select id="day_of_week" name="day_of_week" class="input">
                @foreach ($days as $i => $d)<option value="{{ $i }}" @selected(old('day_of_week', 1) == $i)>{{ $d }}</option>@endforeach
            </select>
        </div>
        <x-field name="start_time" label="Starts" type="time" value="06:00" required />
        <x-field name="end_time" label="Ends" type="time" value="09:00" required />
        <x-field name="multiplier" label="Multiplier" type="number" step="0.05" min="1" max="3" value="1.20" required />
        <button class="btn-navy"><i class="ph ph-plus" aria-hidden="true"></i> Add window</button>
    </form>
</section>
@endsection
