@extends('layouts.portal')

@section('title', 'Driver vetting')
@section('heading', 'Driver vetting')
@section('breadcrumb', $currentToda->name)

@section('content')
    <section class="card overflow-hidden">
        <div class="p-6">
            <h2 class="heading-6 text-brand-navy">Waiting for your endorsement</h2>
            <p class="caption-5 text-slate-500">Check the tricycle in person, confirm its body number, then endorse. An administrator gives the final approval.</p>
        </div>
        @forelse ($pending as $m)
            @php $vehicle = $m->driver?->vehicles->first(); @endphp
            <article class="grid gap-4 p-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]" x-data="{ rejecting: false }">
                <div class="flex items-start gap-4">
                    <span class="flex size-12 shrink-0 items-center justify-center rounded-xl bg-slate-100 text-slate-600"><i class="ph ph-user text-2xl" aria-hidden="true"></i></span>
                    <div class="min-w-0">
                        <p class="title-3 text-brand-navy">{{ $m->driver?->full_name ?? 'Unnamed driver' }}</p>
                        <p class="caption-5 text-slate-500">Applied {{ $m->created_at->diffForHumans() }} · {{ $documentCounts[$m->driver_id] ?? 0 }} documents uploaded</p>
                        <dl class="caption-5 mt-2 grid grid-cols-2 gap-x-4 gap-y-1 text-slate-600">
                            <dt>License</dt><dd class="font-mono">{{ $m->driver?->driverProfile?->license_number ?? '—' }}</dd>
                            <dt>Plate</dt><dd class="font-mono">{{ $vehicle?->plate_number ?? '—' }}</dd>
                            <dt>MTOP expiry</dt><dd>{{ $vehicle?->mtop_expiration_date?->format('M j, Y') ?? '—' }}</dd>
                            <dt>Requested body no.</dt><dd class="font-mono">{{ $m->body_number }}</dd>
                        </dl>
                    </div>
                </div>
                <div>
                    <form method="POST" action="{{ route('toda.vetting.endorse', $m) }}" class="flex flex-wrap items-end gap-2" x-show="!rejecting">
                        @csrf
                        <div class="min-w-40 flex-1">
                            <label for="body_{{ $m->id }}" class="label">Physical body number</label>
                            <input id="body_{{ $m->id }}" name="body_number" value="{{ old('body_number', $m->body_number) }}" required maxlength="30" class="input font-mono uppercase">
                        </div>
                        <button class="btn-success"><i class="ph ph-seal-check" aria-hidden="true"></i> Endorse</button>
                        <button type="button" class="btn-ghost text-brand-crimson" @click="rejecting = true">Reject</button>
                    </form>
                    <form x-cloak x-show="rejecting" method="POST" action="{{ route('toda.vetting.reject', $m) }}" class="space-y-2">
                        @csrf
                        <label for="reason_{{ $m->id }}" class="label">Reason for rejection</label>
                        <textarea id="reason_{{ $m->id }}" name="reason" rows="2" required minlength="10" class="input" placeholder="Tricycle failed the physical inspection."></textarea>
                        <div class="flex gap-2"><button class="btn-danger">Reject application</button><button type="button" class="btn-ghost" @click="rejecting = false">Cancel</button></div>
                    </form>
                </div>
            </article>
            @unless ($loop->last)<hr class="mx-6 border-slate-100">@endunless
        @empty
            <x-empty-state icon="ph-seal-check" title="No pending applications" body="Drivers who pick your TODA in the iTrike Rider app appear here." />
        @endforelse
    </section>

    <section class="card mt-6 overflow-hidden">
        <div class="p-6"><h2 class="heading-6 text-brand-navy">Active members</h2></div>
        @if ($members->isEmpty())
            <x-empty-state icon="ph-users-three" title="No endorsed members yet" />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[560px]">
                    <thead class="bg-slate-50"><tr><th class="table-head">Body no.</th><th class="table-head">Driver</th><th class="table-head">Endorsed</th><th class="table-head">Status</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($members as $m)
                            <tr>
                                <td class="table-cell font-mono">{{ $m->body_number }}</td>
                                <td class="table-cell">{{ $m->driver?->full_name }}</td>
                                <td class="table-cell caption-5 text-slate-500">{{ $m->endorsed_at?->format('M j, Y') }}</td>
                                <td class="table-cell"><x-status-badge :status="$m->driver?->driverProfile?->verification_status ?? 'DRAFT'" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection
