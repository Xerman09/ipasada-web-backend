@extends('layouts.portal')

@php
    $discounts = ['NONE' => 'None', 'SENIOR' => 'Senior citizen', 'PWD' => 'PWD', 'STUDENT' => 'Student'];
    $topics = \App\Http\Controllers\Web\Admin\SupportTicketController::CATEGORY_LABELS;
    $address = collect([$profile?->address_street, $profile?->address_barangay, $profile?->address_city])->filter()->join(', ');
    $penalty = (float) ($profile?->unpaid_penalty_balance ?? 0);
@endphp
@section('title', $passenger->full_name ?? 'Passenger')
@section('heading', $passenger->full_name ?? 'Unnamed passenger')
@section('breadcrumb')<a href="{{ route('admin.passengers.index') }}" class="hover:underline">Passengers</a>@endsection
@section('actions')
    @if ($profile?->is_suspended)<x-status-badge status="SUSPENDED" class="px-3 py-1" />@else<x-status-badge status="ACTIVE" class="px-3 py-1" />@endif
@endsection

@section('content')
    <div class="grid gap-6 lg:grid-cols-2">
        <section class="card p-6">
            <h2 class="heading-6 text-brand-navy">Account</h2>
            <dl class="mt-4 grid grid-cols-2 gap-4">
                @foreach ([
                    'Mobile' => $passenger->phone_number,
                    'Email' => $passenger->email ?? '—',
                    'Birthday' => $passenger->birth_date?->format('M j, Y') ?? '—',
                    'Sex' => $passenger->sex ? ucfirst(strtolower($passenger->sex)) : '—',
                    'Home address' => $address ?: '—',
                    'Joined' => $passenger->created_at?->format('M j, Y') ?? '—',
                    'Language' => ($passenger->locale ?? 'en') === 'fil' ? 'Filipino' : 'English',
                    'Default payment' => ['CASH' => 'Cash', 'GCASH' => 'GCash', 'MAYA' => 'Maya'][$passenger->default_payment_method ?? 'CASH'] ?? '—',
                ] as $k => $v)
                    <div><dt class="caption-4 text-slate-500">{{ $k }}</dt><dd class="body-5 mt-1 text-brand-navy">{{ $v }}</dd></div>
                @endforeach
            </dl>
        </section>

        <section class="card p-6">
            <h2 class="heading-6 text-brand-navy">Identity and standing</h2>
            <dl class="mt-4 grid grid-cols-2 gap-4">
                @foreach ([
                    'Identity' => $profile?->kyc_tier === 'TIER_2_VERIFIED' ? 'Verified (Tier 2)' : 'Basic (Tier 1)',
                    'Last ID check' => $kyc ? ucfirst(strtolower(str_replace('_', ' ', $kyc->status))).' · '.$kyc->created_at->format('M j, Y') : 'None',
                    'Fare discount' => ($discounts[$profile?->discount_type ?? 'NONE'] ?? '—').($profile && $profile->discount_type !== 'NONE' ? ($profile->discount_id_verified ? ' (ID checked)' : ' (ID not checked)') : ''),
                    'Missed pickups' => ($profile?->no_show_strike_count ?? 0).' strike(s)',
                    'Unpaid penalty' => '₱'.number_format($penalty, 2),
                    'Booking' => $profile?->is_suspended ? 'Suspended' : 'Allowed',
                ] as $k => $v)
                    <div><dt class="caption-4 text-slate-500">{{ $k }}</dt><dd class="body-5 mt-1 {{ $k === 'Booking' && $profile?->is_suspended ? 'text-brand-crimson' : 'text-brand-navy' }}">{{ $v }}</dd></div>
                @endforeach
            </dl>
        </section>
    </div>

    <section class="card mt-6 overflow-hidden">
        <div class="flex flex-wrap items-center justify-between gap-3 p-6">
            <div>
                <h2 class="heading-6 text-brand-navy">Rides</h2>
                <p class="caption-5 text-slate-500">{{ $stats['total'] }} booked · {{ $stats['completed'] }} completed · {{ $stats['no_show'] }} missed pickups · {{ $stats['cancelled'] }} cancelled. Latest 20 shown.</p>
            </div>
        </div>
        @if ($bookings->isEmpty())
            <x-empty-state icon="ph-steering-wheel" title="No rides yet" />
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[820px]">
                    <thead class="bg-slate-50"><tr><th class="table-head">When</th><th class="table-head">Type</th><th class="table-head">Drop-off</th><th class="table-head">Driver</th><th class="table-head">Fare</th><th class="table-head">Rating</th><th class="table-head">Status</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($bookings as $b)
                            <tr>
                                <td class="table-cell caption-5"><a href="{{ route('admin.rides.show', $b) }}" class="text-brand-navy underline">{{ $b->created_at->format('M j, Y g:i A') }}</a></td>
                                <td class="table-cell"><x-status-badge :status="$b->trip_type" /></td>
                                <td class="table-cell max-w-xs">{{ $b->dropoff_address ?? 'Pinned drop-off' }}</td>
                                <td class="table-cell">{{ $b->trip?->driver?->full_name ?? '—' }}@if ($b->trip?->vehicle)<span class="caption-5 block text-slate-500">{{ $b->trip->vehicle->plate_number }}{{ $b->trip->toda ? ' · '.$b->trip->toda->code : '' }}</span>@endif</td>
                                <td class="table-cell font-mono">₱{{ number_format($b->calculated_fare, 2) }}</td>
                                <td class="table-cell">{{ isset($ratings[$b->id]) ? $ratings[$b->id].' ★' : '—' }}</td>
                                <td class="table-cell"><x-status-badge :status="$b->status" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <div class="mt-6 grid gap-6 lg:grid-cols-2">
        <section class="card overflow-hidden">
            <div class="p-6"><h2 class="heading-6 text-brand-navy">Support requests</h2></div>
            @if ($tickets->isEmpty())
                <p class="body-6 px-6 pb-6 text-slate-500">None.</p>
            @else
                <ul class="divide-y divide-slate-100">
                    @foreach ($tickets as $t)
                        <li class="flex items-center gap-3 px-6 py-3">
                            <div class="min-w-0 flex-1">
                                <p class="title-4 text-brand-navy">{{ $topics[$t->category] ?? $t->category }}</p>
                                <p class="caption-5 truncate text-slate-500">{{ $t->created_at->format('M j, Y') }} · {{ Str::limit($t->message, 60) }}</p>
                            </div>
                            <x-status-badge :status="$t->status" />
                            <a href="{{ route('admin.support.show', $t) }}" class="btn-ghost">Open</a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="card overflow-hidden">
            <div class="p-6"><h2 class="heading-6 text-brand-navy">SOS alerts and emergency contacts</h2></div>
            <ul class="divide-y divide-slate-100">
                @forelse ($sos as $s)
                    <li class="flex items-center gap-3 px-6 py-3">
                        <i class="ph ph-siren text-xl text-brand-crimson" aria-hidden="true"></i>
                        <p class="body-5 flex-1 text-brand-navy">{{ $s->created_at->format('M j, Y g:i A') }}</p>
                        <x-status-badge :status="$s->status" />
                    </li>
                @empty
                    <li class="body-6 px-6 py-3 text-slate-500">No SOS alerts.</li>
                @endforelse
                @foreach ($contacts as $c)
                    <li class="flex items-center gap-3 px-6 py-3">
                        <i class="ph ph-phone text-xl text-slate-500" aria-hidden="true"></i>
                        <p class="body-5 flex-1 text-brand-navy">{{ $c->contact_name }}@if ($c->relationship)<span class="text-slate-500"> · {{ $c->relationship }}</span>@endif</p>
                        <span class="caption-5 font-mono text-slate-500">{{ $c->contact_phone }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    </div>
@endsection

@section('inspector')
    <div class="space-y-6">
        @if ($profile?->is_suspended)
            <form method="POST" action="{{ route('admin.passengers.unsuspend', $passenger) }}" class="card space-y-4 p-6">
                @csrf
                <h2 class="heading-6 text-brand-navy">Lift suspension</h2>
                <p class="caption-5 text-slate-500">The passenger can book again and their missed-pickup strikes start over at 0.</p>
                <div>
                    <label for="unsuspend_reason" class="label">Reason</label>
                    <textarea id="unsuspend_reason" name="reason" rows="3" required minlength="10" class="input" placeholder="Paid the penalty at the TODA office.">{{ old('reason') }}</textarea>
                    @error('reason')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <button class="btn-success w-full"><i class="ph ph-lock-open" aria-hidden="true"></i> Lift suspension</button>
            </form>
        @else
            <form method="POST" action="{{ route('admin.passengers.suspend', $passenger) }}" class="card space-y-4 p-6">
                @csrf
                <h2 class="heading-6 text-brand-navy">Suspend booking</h2>
                <p class="caption-5 text-slate-500">For a safety report or abuse. The passenger can still sign in and contact support.</p>
                <div>
                    <label for="suspend_reason" class="label">Reason</label>
                    <textarea id="suspend_reason" name="reason" rows="3" required minlength="10" class="input" placeholder="Harassed a driver (support request of Nov 29).">{{ old('reason') }}</textarea>
                    @error('reason')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <button class="btn-danger w-full"><i class="ph ph-prohibit" aria-hidden="true"></i> Suspend booking</button>
            </form>
        @endif

        @if ($penalty > 0)
            <form method="POST" action="{{ route('admin.passengers.settle-penalty', $passenger) }}" class="card space-y-4 p-6">
                @csrf
                <h2 class="heading-6 text-brand-navy">Unpaid penalty: ₱{{ number_format($penalty, 2) }}</h2>
                <div>
                    <label for="how" class="label">Settle as</label>
                    <select id="how" name="how" class="input">
                        <option value="PAID">Paid (cash at the TODA office, etc.)</option>
                        <option value="WAIVED">Waived</option>
                    </select>
                </div>
                <div>
                    <label for="penalty_reason" class="label">Note</label>
                    <textarea id="penalty_reason" name="reason" rows="2" required minlength="10" class="input" placeholder="OR no. 1234 at the TODA office."></textarea>
                </div>
                <button class="btn-primary w-full"><i class="ph ph-receipt" aria-hidden="true"></i> Settle penalty</button>
            </form>
        @endif

        <p class="caption-5 px-1 text-slate-500">Opening this page and every action here is written to the audit trail.</p>
    </div>
@endsection
