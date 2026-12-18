@extends('layouts.portal')

@section('title', 'Fare setup')
@section('heading', 'Fare setup')
@section('breadcrumb', $currentToda->name)

@php
    $tripTypes = ['IRIDE' => 'Solo express', 'WERIDE' => 'Shared ride'];
    $describe = fn ($r) => $r->kind === 'FARE_RULES'
        ? collect($r->proposed)->map(fn ($n, $t) => ($tripTypes[$t] ?? $t).': ₱'.number_format((float) $n['base_fare'], 2).' first '.number_format($n['base_distance_meters']).' m, then ₱'.number_format((float) $n['per_km_rate'], 2).'/km, night fee ₱'.number_format((float) $n['night_differential_fee'], 2).($n['is_active'] ? '' : ' (off)'))->implode(' · ')
        : 'Peak window '.($days[$r->proposed['day_of_week']] ?? '').' '.\Carbon\Carbon::parse($r->proposed['start_time'])->format('g:i A').' to '.\Carbon\Carbon::parse($r->proposed['end_time'])->format('g:i A').' × '.number_format((float) $r->proposed['multiplier'], 2);
@endphp
@section('content')
@if ($pending->isNotEmpty())
    <section class="card mb-6 border-l-4 border-brand-amber p-6">
        <h2 class="heading-6 text-ink">Waiting for the admin</h2>
        <p class="caption-5 text-muted">Passengers keep paying the current fares until the admin approves.</p>
        <ul class="mt-3 space-y-3">
            @foreach ($pending as $r)
                <li class="flex flex-wrap items-center gap-3">
                    <p class="body-6 min-w-0 flex-1 text-ink">{{ $describe($r) }}<span class="caption-5 block text-muted">Sent {{ $r->created_at->diffForHumans() }}</span></p>
                    <form method="POST" action="{{ route('toda.fares.withdraw', $r) }}">@csrf<button class="btn-ghost">Withdraw</button></form>
                </li>
            @endforeach
        </ul>
    </section>
@endif
@if (collect($ordinances)->filter()->isNotEmpty())
    <section class="card mb-6 p-6">
        <h2 class="heading-6 text-ink">{{ $currentToda->lgu_municipality }} fare ordinance</h2>
        <p class="caption-5 text-muted">Your fares may not go above these. A request above them is refused.</p>
        <ul class="body-6 mt-3 space-y-1 text-ink-2">
            @foreach ($ordinances as $type => $o)
                @if ($o)
                    <li><span class="font-semibold">{{ $tripTypes[$type] }}</span> (Ord. {{ $o->ordinance_number }}): ₱{{ number_format((float) $o->base_fare, 2) }} for the first {{ number_format($o->base_distance_meters) }} m, then ₱{{ number_format((float) $o->per_km_rate, 2) }}/km, night fee up to ₱{{ number_format((float) $o->night_differential_fee, 2) }}, {{ (float) $o->max_peak_multiplier > 1 ? 'peak pricing up to '.number_format((float) $o->max_peak_multiplier, 2).'×' : 'no peak pricing' }}.</li>
                @endif
            @endforeach
        </ul>
    </section>
@endif
<form method="POST" action="{{ route('toda.fares.update') }}">
    @csrf @method('PUT')
    <div class="grid gap-6 xl:grid-cols-2">
        @foreach ($rules as $type => $rule)
            <section class="card p-6" x-data="fareCard({ base: @alpine((float) old('fares.'.$type.'.base_fare', $rule->base_fare)), dist: @alpine((int) old('fares.'.$type.'.base_distance_meters', $rule->base_distance_meters)), rate: @alpine((float) old('fares.'.$type.'.per_km_rate', $rule->per_km_rate)) })">
                <div class="flex items-center gap-3">
                    <x-status-badge :status="$type" class="px-3 py-1" />
                    <h2 class="heading-6 flex-1 text-ink">{{ $type === 'IRIDE' ? 'Solo express' : 'Shared ride' }}</h2>
                    <label class="body-6 flex items-center gap-2 text-ink-3">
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
                <div class="mt-4 flex flex-wrap items-center gap-3 rounded-xl bg-surface-2 p-4">
                    <label for="km_{{ $type }}" class="body-6 text-ink-3">Sample trip</label>
                    <input id="km_{{ $type }}" type="range" min="0.5" max="10" step="0.5" x-model.number="km" class="flex-1 accent-brand-amber">
                    <span class="body-4 font-mono text-ink" x-text="km + ' km → ₱' + sample"></span>
                </div>
                @if ($type === 'WERIDE')
                    <p class="caption-5 mt-3 text-muted">Each weRide passenger pays only for their own pickup to drop off distance. Detours for co-passengers are never added.</p>
                @endif
            </section>
        @endforeach
    </div>
    <div class="mt-6 flex flex-wrap items-center gap-3">
        <input name="note" maxlength="500" class="input max-w-md flex-1" placeholder="Why the change (optional), e.g. LGU ordinance no. 12" aria-label="Note for the admin">
        <button class="btn-primary">Send for approval</button>
    </div>
    <p class="caption-5 mt-2 text-muted">An admin checks every fare change before passengers see it. Verified seniors, PWDs and students automatically get the 20% statutory discount.</p>
</form>

<section class="card mt-6 overflow-hidden">
    <div class="p-6">
        <h2 class="heading-6 text-ink">Peak hour windows</h2>
        <p class="caption-5 text-muted">Fares inside a window are multiplied by its rate. New windows need admin approval; removing one is immediate.</p>
    </div>
    @if ($peaks->isEmpty())
        <x-empty-state icon="ph-clock" title="No peak hours set" body="Add morning and evening rush windows below." class="py-8" />
    @else
        <div class="overflow-x-auto">
            <table class="w-full min-w-[480px]">
                <thead class="bg-surface-2"><tr><th class="table-head">Day</th><th class="table-head">Window</th><th class="table-head">Multiplier</th><th class="table-head"></th></tr></thead>
                <tbody class="divide-y divide-line-soft">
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
    <form method="POST" action="{{ route('toda.fares.peak.store') }}" class="grid gap-4 bg-surface-2 p-6 sm:grid-cols-5 sm:items-end">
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
        <button class="btn-navy"><i class="ph ph-plus" aria-hidden="true"></i> Send for approval</button>
    </form>
</section>

<section class="card mt-6 overflow-hidden">
    <div class="p-6">
        <h2 class="heading-6 text-ink">Fare history</h2>
        <p class="caption-5 text-muted">Your last decided requests.</p>
    </div>
    @if ($history->isEmpty())
        <x-empty-state icon="ph-clock-counter-clockwise" title="No fare changes yet" class="py-8" />
    @else
        <ul class="divide-y divide-line-soft">
            @foreach ($history as $r)
                <li class="flex flex-wrap items-start gap-3 px-6 py-3">
                    <p class="body-6 min-w-0 flex-1 text-ink">{{ $describe($r) }}
                        <span class="caption-5 block text-muted">{{ $r->reviewed_at?->format('M j, Y') }}{{ $r->review_note ? ' · '.$r->review_note : '' }}</span></p>
                    <span class="caption-3 rounded-full px-2 py-0.5 {{ $r->status === 'APPROVED' ? 'tone-emerald' : ($r->status === 'REJECTED' ? 'tone-red' : 'tone-slate') }}">{{ ucfirst(strtolower($r->status)) }}</span>
                </li>
            @endforeach
        </ul>
    @endif
</section>

<section class="card mt-6 p-6">
    <h2 class="heading-6 text-ink">Your area</h2>
    <p class="caption-5 mt-1 text-muted">Only {{ $currentToda->name }} picks up passengers inside your TODA's area. Drop-offs can be anywhere.</p>
    <form method="POST" action="{{ route('toda.area.update') }}" class="mt-4 flex flex-wrap items-center gap-4">
        @csrf @method('PUT')
        <label class="flex flex-1 items-start gap-3">
            <input type="hidden" name="neighbors_can_help" value="0">
            <input type="checkbox" name="neighbors_can_help" value="1" class="mt-1 accent-brand-amber" @checked($currentToda->neighbors_can_help)>
            <span>
                <span class="body-5 text-ink">Let neighbouring TODAs help</span>
                <span class="caption-5 block text-muted">When none of your drivers is waiting, a TODA in {{ $currentToda->lgu_municipality }} may take the ride instead of the passenger waiting. Useful at night.</span>
            </span>
        </label>
        <button type="submit" class="btn-primary">Save</button>
    </form>
</section>

<section class="card mt-6 p-6">
    <h2 class="heading-6 text-ink">Pabili limit</h2>
    <p class="caption-5 mt-1 text-muted">Your drivers pay the store first and get the money back at delivery. Set a lower limit if that is too much for them. iPasada's limit is ₱{{ number_format($systemPabiliMax) }}.</p>
    <form method="POST" action="{{ route('toda.pabili-limit.update') }}" class="mt-4 flex flex-wrap items-end gap-4">
        @csrf @method('PUT')
        <div>
            <label for="pabili_max_budget" class="label">Most a passenger can ask your drivers to spend (₱)</label>
            <input id="pabili_max_budget" name="pabili_max_budget" type="number" min="50" max="{{ $systemPabiliMax }}" step="1" class="input w-48" value="{{ old('pabili_max_budget', $currentToda->pabili_max_budget) }}" placeholder="{{ $systemPabiliMax }}">
            @error('pabili_max_budget')<p class="caption-5 mt-1 text-red-700">{{ $message }}</p>@enderror
        </div>
        <button type="submit" class="btn-primary">Save</button>
        <span class="caption-5 text-muted">Leave empty to use iPasada's limit.</span>
    </form>
</section>
@endsection
