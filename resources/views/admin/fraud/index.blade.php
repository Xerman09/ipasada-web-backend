@extends('layouts.portal')

@php
    $tabs = \App\Http\Controllers\Web\Admin\FraudFlagController::TABS;
    $labels = \App\Models\FraudFlag::LABELS;
    $person = function ($u) {
        if (! $u) return 'Deleted account';
        $role = $u->role?->value ?? $u->role;
        $url = match ($role) { 'DRIVER' => route('admin.conduct.show', $u->id), 'PASSENGER' => route('admin.passengers.show', $u->id), default => null };
        $text = e($u->full_name).' <span class="caption-5 text-slate-500">'.e(ucfirst(strtolower($role))).' · '.e($u->phone_number).'</span>';
        return $url ? '<a class="underline" href="'.e($url).'">'.$text.'</a>' : $text;
    };
    $explain = function ($f) {
        $e = $f->evidence;
        return match ($f->type) {
            'SHARED_DEVICE' => $f->count.' accounts signed in on the same phone'.(($e['driver_and_passenger'] ?? false) ? ', including a driver and a passenger. A driver booking rides for themself can fake trips.' : '.'),
            'FREQUENT_PAIR' => $e['rides'].' finished rides together in '.$e['days'].' days · ₱'.number_format($e['fares'], 2).' in fares'.($e['discounts'] > 0 ? ', ₱'.number_format($e['discounts'], 2).' in discounts' : '').'. Could be a regular passenger, or fake trips.',
            'FAKE_GPS' => $e['mock_gps'].' mock-GPS and '.$e['impossible_jumps'].' impossible-jump attempts in '.$e['days'].' days, last '.\Carbon\Carbon::parse($e['last_at'])->diffForHumans().'.',
            'HIGH_RISK_BOOKINGS' => $e['bookings'].' bookings with a risk score of '.\App\Services\FraudScanService::RISK_SCORE.'+ in '.$e['days'].' days (average '.$e['average_score'].'), '.$e['no_shows'].' missed pickups, '.$e['cancelled'].' cancelled.',
            default => '',
        };
    };
@endphp
@section('title', 'Fraud flags')
@section('heading', 'Fraud flags')
@section('breadcrumb', 'Compliance')
@section('actions')
    <form method="POST" action="{{ route('admin.fraud.scan') }}">@csrf<button class="btn-ghost"><i class="ph ph-arrows-clockwise" aria-hidden="true"></i> Scan now</button></form>
@endsection

@section('content')
    <nav class="mb-4 flex gap-2 overflow-x-auto pb-1" aria-label="Filter by status">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('admin.fraud.index', array_filter(['status' => $key, 'type' => $type])) }}" @if ($status === $key) aria-current="page" @endif
               class="button-sm inline-flex shrink-0 items-center gap-2 rounded-lg px-3 py-2 transition duration-300 ease-brand {{ $status === $key ? 'bg-brand-navy text-white' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-100' }}">
                {{ $label }}<span class="caption-3 font-mono {{ $status === $key ? 'text-brand-amber' : 'text-slate-500' }}">{{ $counts[$key] ?? 0 }}</span>
            </a>
        @endforeach
    </nav>
    <nav class="mb-6 flex flex-wrap gap-2" aria-label="Filter by kind">
        <a href="{{ route('admin.fraud.index', ['status' => $status]) }}" class="caption-3 rounded-full px-3 py-1 {{ $type ? 'bg-slate-100 text-slate-700' : 'bg-brand-amber text-brand-navy' }}">All kinds</a>
        @foreach ($labels as $key => $label)
            <a href="{{ route('admin.fraud.index', ['status' => $status, 'type' => $key]) }}" class="caption-3 rounded-full px-3 py-1 {{ $type === $key ? 'bg-brand-amber text-brand-navy' : 'bg-slate-100 text-slate-700' }}">{{ $label }}</a>
        @endforeach
    </nav>

    <p class="caption-5 mb-4 text-slate-500">The system checks every 15 minutes. A flag is a reason to look, not proof. Act through the driver’s discipline record or the passenger’s page, then record what you did here.</p>

    @forelse ($flags as $f)
        <section class="card mb-4 p-6">
            <div class="flex flex-wrap items-start gap-3">
                <i class="ph {{ ['SHARED_DEVICE' => 'ph-device-mobile', 'FREQUENT_PAIR' => 'ph-users', 'FAKE_GPS' => 'ph-map-pin-line', 'HIGH_RISK_BOOKINGS' => 'ph-warning'][$f->type] }} mt-0.5 text-2xl text-brand-crimson" aria-hidden="true"></i>
                <div class="min-w-0 flex-1">
                    <h2 class="body-4 text-brand-navy">{{ $labels[$f->type] }}</h2>
                    <p class="body-6 mt-1 text-slate-700">{{ $explain($f) }}</p>
                    <div class="body-6 mt-2 space-y-1 text-brand-navy">
                        @if ($f->type === 'SHARED_DEVICE')
                            @foreach ($f->evidence['accounts'] ?? [] as $a)<p>{!! $person($people[$a['id']] ?? null) !!}</p>@endforeach
                        @else
                            <p>{!! $person($f->user) !!}</p>
                            @if ($f->relatedUser)<p>{!! $person($f->relatedUser) !!}</p>@endif
                        @endif
                        @if (! empty($f->evidence['last_booking_id']))<p><a class="underline" href="{{ route('admin.rides.show', $f->evidence['last_booking_id']) }}">One of these rides</a></p>@endif
                    </div>
                    <p class="caption-5 mt-2 text-slate-500">First seen {{ $f->created_at->format('M j, Y') }} · last seen {{ $f->last_seen_at->diffForHumans() }}</p>
                    @if ($f->review_note)
                        <p class="caption-5 mt-2 rounded-lg bg-slate-50 p-3 text-slate-600">{{ $f->status === 'OPEN' ? 'Reopened. Earlier review' : ($f->status === 'DISMISSED' ? 'Dismissed' : 'Acted on') }} by {{ $f->reviewer?->full_name ?? 'an admin' }}{{ $f->reviewed_at ? ' on '.$f->reviewed_at->format('M j, Y') : '' }}: “{{ $f->review_note }}”</p>
                    @endif
                </div>
            </div>
            @if ($f->status === 'OPEN')
                <form method="POST" action="{{ route('admin.fraud.review', $f) }}" class="mt-4 flex flex-wrap items-center gap-3 border-t border-slate-100 pt-4">
                    @csrf
                    <input name="note" required minlength="5" maxlength="500" class="input min-w-[240px] flex-1" placeholder="What you checked or did" aria-label="Review note">
                    <button name="decision" value="ACTIONED" class="btn-navy">Acted on it</button>
                    <button name="decision" value="DISMISSED" class="btn-ghost">Dismiss</button>
                </form>
            @endif
        </section>
    @empty
        <div class="card"><x-empty-state icon="ph-shield-check" title="No flags here" /></div>
    @endforelse
    <div class="mt-4">{{ $flags->links() }}</div>
@endsection
