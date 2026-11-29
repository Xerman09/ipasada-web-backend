@extends('layouts.portal')

@php
    $labels = \App\Models\DiscountApplication::LABELS;
    $user = $application->user;
    $age = $user?->birth_date?->age;
    $expired = $application->id_expires_on?->isPast();
@endphp
@section('title', 'Fare discount check')
@section('heading', $labels[$application->discount_type] ?? 'Fare discount')
@section('breadcrumb')<a href="{{ route('admin.discounts.index') }}" class="hover:underline">Fare discount checks</a>@endsection
@section('actions')<x-status-badge :status="$application->status" class="px-3 py-1" />@endsection

@section('content')
    @error('application')<div class="card mb-6 border-brand-crimson p-4 text-brand-crimson">{{ $message }}</div>@enderror

    <div class="grid gap-6 lg:grid-cols-2">
        <section class="card p-6">
            <h2 class="heading-6 text-brand-navy">ID photo</h2>
            <p class="caption-5 text-slate-500">Opens a link that works for 5 minutes. Each opening is written to the audit trail.</p>
            <a href="{{ route('admin.discounts.image', $application) }}" target="_blank" rel="noopener" class="btn-primary mt-4"><i class="ph ph-eye" aria-hidden="true"></i> View ID photo</a>
            <ul class="body-6 mt-6 list-disc space-y-1 pl-5 text-slate-600">
                <li>The name and photo match the passenger.</li>
                <li>The ID number ends in <span class="font-mono text-brand-navy">{{ $application->id_number_last4 }}</span>.</li>
                @if ($application->discount_type === 'SENIOR')<li>It is an OSCA senior citizen ID or another ID showing they are 60 or older.</li>@endif
                @if ($application->discount_type === 'PWD')<li>It is a PWD ID issued by the city or municipality (PDAO).</li>@endif
                @if ($application->discount_type === 'STUDENT')<li>It is a school ID for this school year (with a validation sticker or date).</li>@endif
                <li>It is not expired, cut or edited.</li>
            </ul>
        </section>

        <section class="card p-6">
            <h2 class="heading-6 text-brand-navy">Passenger</h2>
            <dl class="mt-4 grid grid-cols-2 gap-4">
                @foreach ([
                    'Name' => $user?->full_name ?? 'Deleted passenger',
                    'Mobile' => $user?->phone_number ?? '—',
                    'Birthday' => $user?->birth_date ? $user->birth_date->format('M j, Y').' (age '.$age.')' : '—',
                    'Identity' => $user?->passengerProfile?->kyc_tier === 'TIER_2_VERIFIED' ? 'Verified (Tier 2)' : 'Basic',
                    'ID valid until' => $application->id_expires_on?->format('M j, Y') ?? 'No expiry given',
                    'Sent' => $application->created_at->format('M j, Y g:i A'),
                ] as $k => $v)
                    <div><dt class="caption-4 text-slate-500">{{ $k }}</dt><dd class="body-5 mt-1 {{ ($k === 'ID valid until' && $expired) || ($k === 'Birthday' && $application->discount_type === 'SENIOR' && $age !== null && $age < 60) ? 'text-brand-crimson' : 'text-brand-navy' }}">{{ $v }}</dd></div>
                @endforeach
            </dl>
            @if ($user)<a href="{{ route('admin.passengers.show', $user) }}" class="btn-ghost mt-4">Open passenger page</a>@endif
        </section>
    </div>

    @if ($application->status !== 'PENDING')
        <section class="card mt-6 p-6">
            <h2 class="heading-6 text-brand-navy">Review</h2>
            <p class="body-5 mt-2 text-brand-navy">{{ $application->status === 'APPROVED' ? 'Approved' : 'Rejected' }} by {{ $application->reviewer?->full_name ?? 'admin' }}, {{ $application->reviewed_at?->format('M j, Y g:i A') }}.</p>
            @if ($application->rejection_reason)<p class="body-6 mt-1 text-slate-600">Reason: {{ $application->rejection_reason }}</p>@endif
        </section>
    @endif

    @if ($history->isNotEmpty())
        <section class="card mt-6 overflow-hidden">
            <div class="p-6"><h2 class="heading-6 text-brand-navy">Earlier requests</h2></div>
            <ul class="divide-y divide-slate-100">
                @foreach ($history as $h)
                    <li class="flex items-center gap-3 px-6 py-3">
                        <p class="body-5 flex-1 text-brand-navy">{{ $labels[$h->discount_type] ?? $h->discount_type }}<span class="caption-5 block text-slate-500">{{ $h->created_at->format('M j, Y') }}{{ $h->rejection_reason ? ' · '.$h->rejection_reason : '' }}</span></p>
                        <x-status-badge :status="$h->status" />
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
@endsection

@section('inspector')
    @if ($application->status === 'PENDING')
        <div class="space-y-6">
            <form method="POST" action="{{ route('admin.discounts.approve', $application) }}" class="card space-y-4 p-6">
                @csrf
                <h2 class="heading-6 text-brand-navy">Approve</h2>
                <p class="caption-5 text-slate-500">The 20% discount applies from the passenger’s next booking{{ $application->id_expires_on ? ' until '.$application->id_expires_on->format('M j, Y') : '' }}.</p>
                <button class="btn-success w-full" @disabled($expired)><i class="ph ph-check" aria-hidden="true"></i> Approve discount</button>
            </form>
            <form method="POST" action="{{ route('admin.discounts.reject', $application) }}" class="card space-y-4 p-6">
                @csrf
                <h2 class="heading-6 text-brand-navy">Reject</h2>
                <div>
                    <label for="reason" class="label">Reason (the passenger sees this)</label>
                    <textarea id="reason" name="reason" rows="3" required minlength="10" class="input" placeholder="The photo is blurry. Please take it again in good light.">{{ old('reason') }}</textarea>
                    @error('reason')<p class="field-error">{{ $message }}</p>@enderror
                </div>
                <button class="btn-danger w-full"><i class="ph ph-x" aria-hidden="true"></i> Reject</button>
            </form>
        </div>
    @endif
@endsection
